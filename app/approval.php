<?php
declare(strict_types=1);

/**
 * Circuit d'approbation hiérarchique et signature électronique (V2.2).
 *
 * Cycle : Brouillon → Soumise (prestataire/administrateur) → Vérifiée par un
 * agent technique → Validée et signée par un administrateur, ou Rejetée avec
 * motif. La table `report_approvals` est la source de vérité : l'état courant
 * est la dernière décision, ou « draft » si le rapport n'a jamais été soumis.
 *
 * Chaque décision est horodatée, tracée dans `audit` et scellée par un HMAC
 * SHA-256 qui lie l'identifiant du rapport, la version du rapport, l'état,
 * l'auteur et l'empreinte du contenu soumis. Toute altération de l'historique
 * en base invalide la vérification (`approval_chain_valid`).
 */

const APPROVAL_STATES = ['pending', 'verified', 'approved', 'rejected'];

function approval_label(string $state): string
{
    return match ($state) {
        'pending' => 'À vérifier',
        'verified' => 'Vérifiée — en attente de validation',
        'approved' => 'Validée et signée',
        'rejected' => 'Rejetée',
        default => 'Brouillon',
    };
}

function approval_latest(int $reportId): ?array
{
    $row = query('SELECT a.*, u.name AS actor_name, u.role AS actor_role FROM report_approvals a JOIN users u ON u.id = a.actor_id WHERE a.report_id = ? ORDER BY a.id DESC LIMIT 1', [$reportId])->fetch();
    return $row ?: null;
}

function approval_history(int $reportId): array
{
    return query('SELECT a.*, u.name AS actor_name, u.role AS actor_role FROM report_approvals a JOIN users u ON u.id = a.actor_id WHERE a.report_id = ? ORDER BY a.id', [$reportId])->fetchAll();
}

/** État courant d'un rapport : la dernière décision, ou 'draft'. */
function approval_state(array $report): string
{
    $latest = approval_latest((int) $report['id']);
    return $latest ? (string) $latest['state'] : 'draft';
}

/**
 * Ce que l'utilisateur peut faire maintenant, selon son rôle et l'état courant.
 *  - prestataire propriétaire ou administrateur : soumettre (brouillon ou rejet) ;
 *  - agent technique : vérifier une demande en attente ;
 *  - administrateur : valider/signer une demande vérifiée, rejeter une demande
 *    en attente ou vérifiée, ou rouvrir une intervention déjà signée.
 * Un rapport signé est verrouillé : plus aucune modification n'est possible
 * tant qu'un administrateur ne l'a pas rouvert avec un motif.
 */
function approval_actions(array $user, array $report): array
{
    if (!empty($report['archived'])) {
        return [];
    }
    $state = approval_state($report);
    $role = $user['role'] ?? '';
    $actions = [];
    if ($role === 'admin' && $state === 'approved') {
        return ['reopen'];
    }
    if ($report['status'] !== 'Résolue') {
        return [];
    }
    if (in_array($state, ['draft', 'rejected'], true)
        && ($role === 'admin' || ($role === 'prestataire' && (int) $report['owner_id'] === (int) $user['id']))) {
        $actions[] = 'submit';
    }
    if ($state === 'pending' && $role === 'agent') {
        $actions[] = 'verify';
    }
    if ($state === 'pending' && $role === 'admin') {
        $actions[] = 'reject';
    }
    if ($state === 'verified' && $role === 'admin') {
        $actions[] = 'approve';
        $actions[] = 'reject';
    }
    return $actions;
}

/** Un rapport signé est verrouillé : ni édition ni archivage sans réouverture. */
function report_locked(array $report): bool
{
    return approval_state($report) === 'approved';
}

/** Empreinte du contenu figé d'un rapport (ce qui est réellement signé). */
function report_snapshot(array $report): string
{
    $fields = [$report['title'], $report['location'], $report['category'], $report['part'],
        $report['condition'], $report['priority'], $report['status'], $report['notes'], (string) $report['version']];
    return hash('sha256', implode("\x1F", array_map('strval', $fields)));
}

/** Clé de signature : `APP_SIGNING_KEY` ou clé locale générée une seule fois (0600). */
function signing_key(): string
{
    $configured = env('APP_SIGNING_KEY');
    if ($configured !== '') {
        return $configured;
    }
    $file = ROOT . '/storage/signing.key';
    if (is_file($file)) {
        $key = trim((string) file_get_contents($file));
        if (strlen($key) >= 32) {
            return $key;
        }
    }
    $key = bin2hex(random_bytes(32));
    if (@file_put_contents($file, $key, LOCK_EX) !== false) {
        @chmod($file, 0600);
        return $key;
    }
    error_log('GMISPF: signing key file is not writable; configure APP_SIGNING_KEY.');
    return hash('sha256', __FILE__ . (string) getenv('APP_ENV'));
}

/** Scellé HMAC d'une décision, chaîné au rapport, à sa version, à l'état et à l'auteur. */
function approval_digest(int $reportId, int $reportVersion, string $state, int $actorId, string $snapshotHash): string
{
    $payload = implode('|', [$reportId, $reportVersion, $state, $actorId, $snapshotHash]);
    return hash_hmac('sha256', $payload, signing_key());
}

/** Recalcule l'empreinte d'une ligne historique et la compare à celle stockée. */
function approval_signature_valid(array $row): bool
{
    $expected = approval_digest((int) $row['report_id'], (int) $row['report_version'], (string) $row['state'], (int) $row['actor_id'], (string) $row['snapshot_hash']);
    return hash_equals($expected, (string) $row['digest']);
}

/** Vérifie que toutes les signatures d'un rapport sont intactes. */
function approval_chain_valid(int $reportId): bool
{
    foreach (approval_history($reportId) as $row) {
        if (!approval_signature_valid($row)) {
            return false;
        }
    }
    return true;
}

/**
 * Enregistre une décision dans la transaction du rapport.
 * @return array{id:int,state:string,digest:string}
 */
function approval_record(int $reportId, int $reportVersion, string $state, int $actorId, string $snapshotHash, string $note): array
{
    $digest = approval_digest($reportId, $reportVersion, $state, $actorId, $snapshotHash);
    query('INSERT INTO report_approvals (report_id, state, actor_id, report_version, snapshot_hash, digest, note) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$reportId, $state, $actorId, $reportVersion, $snapshotHash, $digest, $note]);
    // Denormalised mirror for listings and SQL filters; the ledger above stays authoritative.
    query('UPDATE reports SET approval_state = ?, approval_version = approval_version + 1 WHERE id = ?', [$state, $reportId]);
    return ['id' => (int) db()->lastInsertId(), 'state' => $state, 'digest' => $digest];
}

/** Soumet un rapport résolu au circuit d'approbation (version optimiste obligatoire). */
function approval_submit(array $user, array $report, int $version): array
{
    if ($report['status'] !== 'Résolue') {
        throw new DomainException('Seule une intervention résolue peut être soumise pour validation.');
    }
    if (!in_array('submit', approval_actions($user, $report), true)) {
        throw new DomainException('Accès refusé.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $updated = query('UPDATE reports SET version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND version = ? AND archived = 0', [(int) $report['id'], $version]);
        if ($updated->rowCount() !== 1) {
            throw new DomainException('Cette intervention a été modifiée. Rechargez la page avant de réessayer.');
        }
        $fresh = [...$report, 'version' => $version + 1];
        $result = approval_record((int) $report['id'], $version + 1, 'pending', (int) $user['id'], report_snapshot($fresh), '');
        audit((int) $user['id'], (int) $report['id'], 'Soumise pour validation');
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Applique une décision sur une demande en attente : verify, approve ou reject.
 * @return array{id:int,state:string,digest:string}
 */
function approval_decide(array $user, array $report, string $decision, string $note, int $version): array
{
    $target = match ($decision) { 'verify' => 'verified', 'approve' => 'approved', 'reject' => 'rejected', 'reopen' => 'rejected', default => '' };
    if ($target === '' || !in_array($decision, approval_actions($user, $report), true)) {
        throw new DomainException('Accès refusé.');
    }
    $note = trim(str_replace(["\r\n", "\r"], "\n", $note));
    if (in_array($decision, ['reject', 'reopen'], true) && $note === '') {
        throw new DomainException($decision === 'reopen' ? 'Un motif est obligatoire pour rouvrir une intervention signée.' : 'Un motif est obligatoire pour rejeter une intervention.');
    }
    if (mb_strlen($note) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note)) {
        throw new DomainException('Le commentaire doit faire au maximum 500 caractères valides.');
    }
    $latest = approval_latest((int) $report['id']);
    $snapshotHash = (string) ($latest['snapshot_hash'] ?? report_snapshot($report));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $updated = query('UPDATE reports SET version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND version = ? AND archived = 0', [(int) $report['id'], $version]);
        if ($updated->rowCount() !== 1) {
            throw new DomainException('Cette intervention a été modifiée. Rechargez la page avant de réessayer.');
        }
        $result = approval_record((int) $report['id'], $version + 1, $target, (int) $user['id'], $snapshotHash, $note);
        audit((int) $user['id'], (int) $report['id'], match (true) {
            $decision === 'reopen' => 'Signature révoquée, intervention rouverte : ' . mb_substr($note, 0, 120),
            $target === 'verified' => 'Vérifiée par l’agent technique',
            $target === 'approved' => 'Validée et signée par l’administrateur',
            $target === 'rejected' => 'Rejetée : ' . ($note !== '' ? mb_substr($note, 0, 120) : 'sans motif'),
            default => 'Décision enregistrée',
        });
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Une modification d'un rapport engagé invalide la soumission en cours. */
function approval_invalidate_on_edit(array $user, array $report, int $newVersion): void
{
    if (!in_array(approval_state($report), ['pending', 'verified'], true)) {
        return;
    }
    $latest = approval_latest((int) $report['id']);
    approval_record((int) $report['id'], $newVersion, 'rejected', (int) $user['id'],
        (string) ($latest['snapshot_hash'] ?? report_snapshot($report)),
        'Soumission invalidée par une modification du rapport');
}
