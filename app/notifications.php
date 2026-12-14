<?php
declare(strict_types=1);

/**
 * Notifications sortantes par e-mail.
 *
 * Principe : la base de données est la source de vérité. Un événement métier
 * (urgence ou résolution) empile des messages dans `notifications` ; un
 * processus séparé (`php bin/console.php notify:send`) les transmet au relais
 * SMTP. Un SMTP injoignable ne bloque donc jamais l'utilisateur et aucune
 * alerte n'est perdue.
 */

const NOTIFY_MAX_ATTEMPTS = 5;
const NOTIFY_BODY_MAX = 20000;

/** Paramètres SMTP issus de l'environnement. Tableau vide = notifications désactivées. */
function smtp_settings(): array
{
    $host = trim(env('SMTP_HOST'));
    $from = trim(env('SMTP_FROM'));
    if ($host === '' || $from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return [];
    }
    $secure = strtolower(trim(env('SMTP_SECURE', 'tls')));
    if (!in_array($secure, ['tls', 'ssl', 'none'], true)) {
        $secure = 'tls';
    }
    $port = (int) env('SMTP_PORT', $secure === 'ssl' ? '465' : '587');
    $name = mb_substr(trim(env('SMTP_FROM_NAME', 'GMISPF BEAC Bafoussam')), 0, 80);
    return [
        'host' => mb_substr($host, 0, 253),
        'port' => $port > 0 && $port <= 65535 ? $port : 587,
        'secure' => $secure,
        'user' => env('SMTP_USER'),
        'pass' => env('SMTP_PASS'),
        'from' => $from,
        'from_name' => $name === '' ? 'GMISPF' : str_replace(["\r", "\n"], '', $name),
        'timeout' => max(3, min(60, (int) env('SMTP_TIMEOUT', '10'))),
    ];
}

function smtp_enabled(): bool
{
    return smtp_settings() !== [];
}

/** Destinataires d'un événement : ni l'auteur de l'action, ni les comptes désactivés. */
function notification_recipients(string $event, array $report, ?int $actorId): array
{
    if ($event === 'resolved') {
        $rows = query("SELECT email FROM users WHERE id = ? AND active = 1 AND notify = 1", [(int) $report['owner_id']])->fetchAll();
    } else {
        $rows = query("SELECT email FROM users WHERE role IN ('admin','agent') AND active = 1 AND notify = 1 ORDER BY id")->fetchAll();
    }
    $emails = [];
    foreach ($rows as $row) {
        $email = strtolower(trim((string) $row['email']));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && ($actorId === null || $email !== '')) {
            $emails[$email] = true;
        }
    }
    if ($actorId !== null) {
        $actorEmail = query('SELECT email FROM users WHERE id = ?', [$actorId])->fetchColumn();
        if (is_string($actorEmail)) {
            unset($emails[strtolower(trim($actorEmail))]);
        }
    }
    return array_keys($emails);
}

function notification_message(string $event, array $report): array
{
    $ref = report_ref($report['id']);
    $lines = [
        $event === 'urgent'
            ? "Une intervention urgente vient d'être enregistrée."
            : "Une intervention urgente vient d'être résolue.",
        '',
        'Référence : ' . $ref,
        'Intervention : ' . $report['title'],
        'Emplacement : ' . $report['location'],
        'Installation : ' . $report['category'],
        'Priorité : ' . $report['priority'],
        'Statut : ' . $report['status'],
        'Pièce concernée : ' . ($report['part'] !== '' ? $report['part'] : 'non renseignée'),
        '',
        'Ce message est généré automatiquement par GMISPF. Ne pas répondre.',
    ];
    $subject = $event === 'urgent'
        ? '[GMISPF] Urgence ' . $ref . ' — ' . $report['title']
        : '[GMISPF] Résolue ' . $ref . ' — ' . $report['title'];
    return [
        'subject' => mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 200),
        'body' => mb_substr(implode("\n", $lines), 0, NOTIFY_BODY_MAX),
    ];
}

/**
 * Empile les notifications d'un événement. Ne lève jamais d'exception métier :
 * une erreur d'envoi différé ne doit pas annuler l'écriture du rapport.
 */
function queue_report_notifications(array $report, string $event, ?int $actorId): int
{
    if (!smtp_enabled() || !in_array($event, ['urgent', 'resolved'], true)) {
        return 0;
    }
    $recipients = notification_recipients($event, $report, $actorId);
    if (!$recipients) {
        return 0;
    }
    ['subject' => $subject, 'body' => $body] = notification_message($event, $report);
    $queued = 0;
    foreach ($recipients as $email) {
        query(
            'INSERT INTO notifications (report_id, event, recipient, subject, body) VALUES (?, ?, ?, ?, ?)',
            [(int) $report['id'], $event, $email, $subject, $body]
        );
        $queued++;
    }
    return $queued;
}

/** Valide une réponse SMTP multi-lignes et renvoie son code numérique. */
function smtp_check_reply(string $raw, array $expected, string $step): int
{
    $code = (int) substr(trim($raw), 0, 3);
    if ($code === 0 || !in_array($code, $expected, true)) {
        // Le texte du serveur peut contenir des détails internes : on ne garde que le code.
        throw new RuntimeException($code === 0 ? "Aucune réponse du serveur SMTP ($step)." : "Étape SMTP $step refusée (code $code).");
    }
    return $code;
}

/** Lit une réponse (lignes « 250-… » jusqu'à la finale « 250 … ») via un lecteur fourni. */
function smtp_read_reply(callable $readLine, array $expected, string $step): int
{
    $raw = '';
    for ($guard = 0; $guard < 200; $guard++) {
        $line = $readLine();
        if (!is_string($line) || $line === '') {
            throw new RuntimeException("Connexion SMTP interrompue ($step).");
        }
        $raw .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') {
            return smtp_check_reply($raw, $expected, $step);
        }
    }
    throw new RuntimeException("Réponse SMTP trop longue ($step).");
}

/**
 * Déroule un dialogue SMTP complet (EHLO, STARTTLS, AUTH LOGIN, MAIL/RCPT/DATA).
 *
 * @param callable $write  Envoie une ligne de commande (terminée par CRLF).
 * @param callable $read   Renvoie une ligne de réponse ou la chaîne vide.
 * @param callable|null $upgrade  Négociation TLS (socket réel uniquement).
 */
function smtp_dialog(array $settings, string $recipient, string $subject, string $body, callable $write, callable $read, ?callable $upgrade = null): void
{
    smtp_read_reply($read, [220], 'accueil');
    $hostname = preg_replace('/[^a-z0-9.\-]/i', '', (string) (gethostname() ?: 'gmispf.local')) ?: 'gmispf.local';
    $send = static function (string $command, array $expected, string $step) use ($write, $read): void {
        $write($command);
        smtp_read_reply($read, $expected, $step);
    };
    $send('EHLO ' . $hostname, [250], 'EHLO');
    if ($settings['secure'] === 'tls') {
        if ($upgrade === null) {
            throw new RuntimeException('STARTTLS indisponible pour ce transport.');
        }
        $send('STARTTLS', [220], 'STARTTLS');
        $upgrade();
        $send('EHLO ' . $hostname, [250], 'EHLO après TLS');
    }
    if ($settings['user'] !== '') {
        $send('AUTH LOGIN', [334], 'AUTH');
        $send(base64_encode($settings['user']), [334], 'AUTH utilisateur');
        $send(base64_encode($settings['pass']), [235], 'AUTH mot de passe');
    }
    $send('MAIL FROM:<' . $settings['from'] . '>', [250], 'MAIL FROM');
    $send('RCPT TO:<' . $recipient . '>', [250, 251], 'RCPT TO');
    $send('DATA', [354], 'DATA');
    $message = smtp_build_message($settings, $recipient, $subject, $body);
    // Point-stuffing RFC 5321 : une ligne réduite à « . » doit être doublée.
    $write(preg_replace('/^\.$/m', '..', $message) . "\r\n.");
    smtp_read_reply($read, [250], 'fin de DATA');
    try {
        $send('QUIT', [221], 'QUIT');
    } catch (RuntimeException) {
        // Le message est déjà accepté : une erreur sur QUIT n'invalide pas l'envoi.
    }
}

/** Transmet un message par le relais SMTP configuré (socket réel, vérification TLS). */
function smtp_send_message(array $settings, string $recipient, string $subject, string $body): void
{
    $target = ($settings['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $settings['host'] . ':' . $settings['port'];
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $handle = @stream_socket_client($target, $errno, $errstr, $settings['timeout'], STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($handle)) {
        // $errstr peut révéler la topologie réseau : seul le code est conservé.
        throw new RuntimeException("Connexion SMTP impossible (code $errno).");
    }
    try {
        stream_set_timeout($handle, $settings['timeout']);
        $read = static function () use ($handle): string {
            $line = fgets($handle, 2048);
            return is_string($line) ? $line : '';
        };
        $write = static function (string $payload) use ($handle): void {
            if (fwrite($handle, $payload . "\r\n") === false) {
                throw new RuntimeException('Écriture impossible vers le serveur SMTP.');
            }
        };
        smtp_dialog($settings, $recipient, $subject, $body, $write, $read, static function () use ($handle): void {
            if (!@stream_socket_enable_crypto($handle, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Négociation TLS impossible.');
            }
        });
    } finally {
        @fclose($handle);
    }
}

function smtp_encode_header(string $value): string
{
    return preg_match('/[\x80-\xFF]/', $value)
        ? '=?UTF-8?B?' . base64_encode($value) . '?='
        : $value;
}

/** Construit le message MIME complet (en-têtes + corps base64). */
function smtp_build_message(array $settings, string $recipient, string $subject, string $body): string
{
    $domain = substr(strrchr($settings['from'], '@') ?: '@gmispf.local', 1) ?: 'gmispf.local';
    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . smtp_encode_header($settings['from_name']) . ' <' . $settings['from'] . '>',
        'To: <' . $recipient . '>',
        'Subject: ' . smtp_encode_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . preg_replace('/[^a-z0-9.\-]/i', '', $domain) . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    $payload = chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body)), 76, "\r\n");
    return implode("\r\n", $headers) . "\r\n\r\n" . $payload . "\r\n";
}

/**
 * Vide la file d'attente. À appeler depuis le cron, jamais dans une requête web.
 *
 * `failed` compte les tentatives refusées pendant cet appel ; `abandoned` celles
 * qui ont atteint le plafond et que l'exploitant devra traiter (notify:status).
 *
 * @return array{attempted:int,sent:int,failed:int,abandoned:int,errors:string[]}
 */
function notifications_flush(int $limit = 25): array
{
    $settings = smtp_settings();
    $result = ['attempted' => 0, 'sent' => 0, 'failed' => 0, 'abandoned' => 0, 'errors' => []];
    if ($settings === []) {
        $result['errors'][] = 'SMTP non configuré : définissez SMTP_HOST et SMTP_FROM.';
        return $result;
    }
    $limit = max(1, min(200, $limit));
    // Messages already past the ceiling: reported once, then left for notify:status.
    $result['abandoned'] = (int) query("SELECT COUNT(*) FROM notifications WHERE status = 'pending' AND attempts >= ?", [NOTIFY_MAX_ATTEMPTS])->fetchColumn();
    $rows = query(
        "SELECT * FROM notifications WHERE status = 'pending' AND attempts < ? ORDER BY id LIMIT $limit",
        [NOTIFY_MAX_ATTEMPTS]
    )->fetchAll();
    foreach ($rows as $row) {
        $result['attempted']++;
        try {
            smtp_send_message($settings, (string) $row['recipient'], (string) $row['subject'], (string) $row['body']);
            query("UPDATE notifications SET status='sent', sent_at=CURRENT_TIMESTAMP, attempts=attempts+1, last_error='' WHERE id=?", [(int) $row['id']]);
            $result['sent']++;
        } catch (Throwable $e) {
            $attempts = (int) $row['attempts'] + 1;
            $message = mb_substr(preg_replace('/[^\P{C}\n]/u', '', $e->getMessage()) ?? 'Erreur inconnue', 0, 300);
            query(
                "UPDATE notifications SET attempts=?, last_error=?, status=CASE WHEN ? >= ? THEN 'failed' ELSE 'pending' END WHERE id=?",
                [$attempts, $message, $attempts, NOTIFY_MAX_ATTEMPTS, (int) $row['id']]
            );
            $result['failed']++;
            if ($attempts >= NOTIFY_MAX_ATTEMPTS) {
                $result['abandoned']++;
            }
            $result['errors'][] = 'Notification #' . $row['id'] . ' : ' . $message;
        }
    }
    return $result;
}

/** Statistiques de la file pour l'exploitation CLI. */
function notifications_stats(): array
{
    $stats = ['pending' => 0, 'sent' => 0, 'failed' => 0];
    foreach (query('SELECT status, COUNT(*) AS n FROM notifications GROUP BY status')->fetchAll() as $row) {
        $stats[$row['status']] = (int) $row['n'];
    }
    return $stats;
}
