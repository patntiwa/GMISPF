<?php
declare(strict_types=1);

/**
 * Pièces jointes des interventions (photos avant/après, devis PDF).
 *
 * Règles de sûreté :
 *  - liste blanche stricte de types (JPEG, PNG, PDF) vérifiée par contenu réel ;
 *  - aucun nom de fichier fourni par l'utilisateur n'est utilisé sur le disque ;
 *  - stockage hors du DocumentRoot (storage/attachments), permissions 0640/0700 ;
 *  - toute lecture passe par ?page=attachment&id=N, avec contrôle d'accès objet.
 */

const ATTACHMENT_MAX_BYTES = 5 * 1024 * 1024;   // 5 Mo par fichier
const ATTACHMENT_MAX_PER_REPORT = 8;            // plafond anti-saturation
const ATTACHMENT_TYPES = [
    'image/jpeg' => ['ext' => 'jpg', 'magic' => ["\xFF\xD8\xFF"]],
    'image/png' => ['ext' => 'png', 'magic' => ["\x89PNG\r\n\x1A\n"]],
    'application/pdf' => ['ext' => 'pdf', 'magic' => ['%PDF-']],
];

function attachment_root(): string
{
    return env('APP_ATTACH', ROOT . '/storage/attachments');
}

/** Dossier d'un rapport, créé à la demande avec des droits restrictifs. */
function attachment_dir(int $reportId): string
{
    $dir = attachment_root() . '/' . $reportId;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Impossible de créer le dossier des pièces jointes.');
    }
    @chmod($dir, 0750);
    return $dir;
}

/** Nettoie un nom d'affichage : jamais utilisé comme chemin. */
function attachment_label(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
    if ($name === '' || $name === '.' || $name === '..') {
        return 'Fichier';
    }
    return mb_substr($name, 0, 100);
}

/**
 * Valide le contenu d'un fichier et renvoie ses métadonnées.
 * Partie pure : ne dépend pas de $_FILES, donc testable hors HTTP.
 * @return array{mime:string,ext:string,size:int,sha256:string,label:string}
 */
function validate_attachment(string $path, string $originalName): array
{
    if ($path === '' || !is_file($path)) {
        throw new DomainException('Fichier introuvable.');
    }
    $size = (int) (filesize($path) ?: 0);
    if ($size <= 0) {
        throw new DomainException('Le fichier est vide.');
    }
    if ($size > ATTACHMENT_MAX_BYTES) {
        throw new DomainException('Le fichier dépasse la taille autorisée (5 Mo).');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($path);
    if (!isset(ATTACHMENT_TYPES[$mime])) {
        throw new DomainException('Format non autorisé. Utilisez une photo JPEG/PNG ou un document PDF.');
    }
    // The declared type is ignored: only the real content counts.
    $head = (string) file_get_contents($path, false, null, 0, 16);
    $magicOk = false;
    foreach (ATTACHMENT_TYPES[$mime]['magic'] as $signature) {
        if (str_starts_with($head, $signature)) {
            $magicOk = true;
        }
    }
    if (!$magicOk) {
        throw new DomainException('Le contenu du fichier ne correspond pas à un format autorisé.');
    }
    if ($mime !== 'application/pdf') {
        $info = @getimagesize($path);
        $expected = $mime === 'image/png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        if (!is_array($info) || ($info[2] ?? 0) !== $expected) {
            throw new DomainException('Image illisible ou corrompue.');
        }
        if ((int) $info[0] < 16 || (int) $info[1] < 16 || (int) $info[0] > 12000 || (int) $info[1] > 12000) {
            throw new DomainException('Dimensions d’image non acceptées (16 px à 12 000 px).');
        }
    } else {
        // A PDF can embed active content: refuse these constructs outright.
        $content = (string) file_get_contents($path);
        foreach (['/JavaScript', '/JS', '/Launch', '/OpenAction', '/EmbeddedFile', '/RichMedia'] as $marker) {
            if (stripos($content, $marker) !== false) {
                throw new DomainException('Ce PDF contient du contenu actif et ne peut pas être joint.');
            }
        }
    }
    return [
        'mime' => $mime,
        'ext' => ATTACHMENT_TYPES[$mime]['ext'],
        'size' => $size,
        'sha256' => hash_file('sha256', $path) ?: '',
        'label' => attachment_label($originalName),
    ];
}

/**
 * Valide un fichier réellement téléversé via HTTP, puis son contenu.
 * @return array{mime:string,ext:string,size:int,sha256:string,label:string}
 */
function attachment_inspect(array $file): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        throw new DomainException(match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Le fichier dépasse la taille autorisée (5 Mo).',
            UPLOAD_ERR_NO_FILE => 'Aucun fichier sélectionné.',
            UPLOAD_ERR_PARTIAL => 'Le téléversement a été interrompu. Réessayez.',
            default => 'Le téléversement a échoué. Réessayez.',
        });
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new DomainException('Fichier invalide : un téléversement HTTP est requis.');
    }
    return validate_attachment($tmp, (string) ($file['name'] ?? ''));
}

/** Enregistre les fichiers d'un téléversement pour un rapport. @return array{stored:int,errors:string[]} */
function attachment_store(array $files, int $reportId, int $uploaderId): array
{
    $result = ['stored' => 0, 'errors' => []];
    $existing = (int) query('SELECT COUNT(*) FROM report_attachments WHERE report_id = ?', [$reportId])->fetchColumn();
    if ($existing >= ATTACHMENT_MAX_PER_REPORT) {
        return ['stored' => 0, 'errors' => ['Ce rapport a atteint le maximum de ' . ATTACHMENT_MAX_PER_REPORT . ' pièces jointes.']];
    }
    $count = is_array($files['name'] ?? null) ? count($files['name']) : 0;
    for ($i = 0; $i < $count; $i++) {
        if ((int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($existing + $result['stored'] >= ATTACHMENT_MAX_PER_REPORT) {
            $result['errors'][] = 'Limite de ' . ATTACHMENT_MAX_PER_REPORT . ' pièces jointes atteinte : fichiers suivants ignorés.';
            break;
        }
        $file = [
            'name' => $files['name'][$i] ?? '',
            'type' => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$i] ?? 0,
        ];
        try {
            $meta = attachment_inspect($file);
            $dir = attachment_dir($reportId);
            $stored = bin2hex(random_bytes(16)) . '.' . $meta['ext'];
            $target = $dir . '/' . $stored;
            if (!@move_uploaded_file($file['tmp_name'], $target)) {
                throw new RuntimeException('Écriture impossible sur le disque.');
            }
            @chmod($target, 0640);
            query(
                'INSERT INTO report_attachments (report_id, uploader_id, stored_name, original_name, mime_type, size, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$reportId, $uploaderId, $stored, $meta['label'], $meta['mime'], $meta['size'], $meta['sha256']]
            );
            audit($uploaderId, $reportId, 'Pièce jointe ajoutée');
            $result['stored']++;
        } catch (DomainException $e) {
            $result['errors'][] = $meta['label'] ?? attachment_label((string) ($file['name'] ?? '')) . ' : ' . $e->getMessage();
        } catch (Throwable $e) {
            error_log('GMISPF attachment failure: ' . get_class($e));
            $result['errors'][] = 'Un fichier n’a pas pu être enregistré. Réessayez.';
        }
    }
    return $result;
}

function attachment_list(int $reportId): array
{
    return query('SELECT * FROM report_attachments WHERE report_id = ? ORDER BY id', [$reportId])->fetchAll();
}

function attachment_find(int $id): ?array
{
    $row = query('SELECT * FROM report_attachments WHERE id = ?', [$id])->fetch();
    return $row ?: null;
}

/** Chemin absolu d'un fichier, reconstruit depuis la base (jamais depuis l'URL). */
function attachment_path(array $attachment): string
{
    $name = (string) $attachment['stored_name'];
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|pdf)$/', $name)) {
        throw new RuntimeException('Référence de pièce jointe invalide.');
    }
    return attachment_root() . '/' . (int) $attachment['report_id'] . '/' . $name;
}

/** Supprime une pièce jointe. Seuls l'administrateur et le propriétaire peuvent le faire. */
function attachment_delete(array $user, array $attachment, array $report): void
{
    if ($user['role'] !== 'admin' && !($user['role'] === 'prestataire' && (int) $report['owner_id'] === (int) $user['id'])) {
        throw new DomainException('Accès refusé.');
    }
    $path = attachment_path($attachment);
    db()->beginTransaction();
    try {
        query('DELETE FROM report_attachments WHERE id = ?', [(int) $attachment['id']]);
        audit((int) $user['id'], (int) $attachment['report_id'], 'Pièce jointe supprimée');
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    if (is_file($path)) {
        @unlink($path);
    }
}

function attachment_human_size(int $bytes): string
{
    return $bytes >= 1048576
        ? number_format($bytes / 1048576, 1, ',', ' ') . ' Mo'
        : max(1, (int) round($bytes / 1024)) . ' Ko';
}
