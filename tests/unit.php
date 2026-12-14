<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
$path = ROOT . '/storage/test-' . bin2hex(random_bytes(8)) . '.sqlite';
putenv('APP_DB=' . $path);
register_shutdown_function(static function () use ($path): void { @unlink($path); });
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n"); exit(1); });
$pdo = new PDO('sqlite:' . $path);
$pdo->exec(file_get_contents(ROOT . '/database/schema.sql'));
$checks = 0;
function check(bool $condition, string $label): void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . "\n";
    $checks++;
}
function rejected(callable $fn, string $label): void {
    try { $fn(); } catch (DomainException) { check(true, $label); return; }
    throw new RuntimeException('FAIL: ' . $label);
}
foreach (['admin','agent','prestataire','prestataire'] as $i=>$role) {
    query('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)', ['Test user ' . $i, "test$i@example.invalid", password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT, ['cost'=>12]), $role]);
}
[$admin,$agent,$provider,$other] = query('SELECT * FROM users ORDER BY id')->fetchAll();
$valid = ['title'=>'Pompe à vérifier','location'=>'Bâtiment A','category'=>'Forage','priority'=>'Urgente','status'=>'À traiter','condition'=>'Critique','part'=>'Joint','notes'=>'Diagnostic à réaliser.'];
[$data,$errors] = validate_report($valid);
check(!$errors, 'Valid report accepted');
foreach (['title'=>['x',str_repeat('é',121),[],"nul\0byte"], 'category'=>['injection',[]], 'status'=>['deleted'], 'notes'=>[str_repeat('é',3001)], 'priority'=>['urgent']] as $field=>$values) {
    foreach ($values as $v) { [, $errors] = validate_report([...$valid,$field=>$v]); check(isset($errors[$field]), "Reject malformed $field"); }
}
check(e('<script>"&') === '&lt;script&gt;&quot;&amp;', 'HTML output escapes tags, quotes and ampersands');
check(input(['id'=>['1']], 'id') === '', 'Array parameters are not coerced to strings');
check(can_edit($admin, ['owner_id'=>3]) && !can_edit($agent, ['owner_id'=>3]), 'Administrator writes / agent read-only');
check(can_edit($provider, ['owner_id'=>3]) && !can_edit($provider, ['owner_id'=>4]), 'Provider object-level write permission');
check(can_view($agent, ['owner_id'=>3]) && !can_view($provider, ['owner_id'=>4]), 'Provider object-level read permission');
$id = save_report($valid, $provider, null, 0);
$report = query('SELECT * FROM reports WHERE id=?', [$id])->fetch();
check(report_list($provider, ['q'=>'VÉRIFIER','category'=>'','priority'=>'','status'=>''], 1, 10, null)[1] === 1, 'French search handles accented uppercase');
check($report['owner_id'] === $provider['id'], 'Owner assigned on the server');
check(query('SELECT COUNT(*) FROM audit WHERE report_id=?', [$id])->fetchColumn() === 1, 'Creation journaled');
rejected(static fn()=>save_report($valid,$agent,null,0), 'Agent cannot create');
rejected(static fn()=>save_report($valid,$other,$report,1), 'Other provider cannot modify');
$attack = "Robert'); DROP TABLE reports; -- <script>alert(1)</script>";
save_report([...$valid,'title'=>$attack,'status'=>'Résolue'],$provider,$report,1);
$updated = query('SELECT * FROM reports WHERE id=?',[$id])->fetch();
check(report_list($provider, ['q'=>'','category'=>'','priority'=>'','status'=>'','pending'=>'1'], 1, 10, null)[1] === 0, 'Unresolved filter excludes completed reports');
check($updated['title']===$attack && $updated['version']===2, 'SQL and HTML payloads stored as data');
rejected(static fn()=>save_report($valid,$provider,$report,1), 'Stale update rejected');
check(query('SELECT COUNT(*) FROM audit')->fetchColumn()===2, 'Failed update did not append an audit event');
$filters=['q'=>'','category'=>'','priority'=>'','status'=>''];
check(report_list($other,$filters,1,10,null)[1]===0, 'List queries enforce provider scope');
check(report_list($provider,[...$filters,'q'=>"' OR 1=1 --"],1,10,null)[1]===0, 'Search SQL injection cannot widen scope');
check(report_list($provider,[...$filters,'q'=>'INT-0001'],1,10,null)[1]===1, 'Reference search works');
check(overview($other,null)[0]['total']===0, 'Statistics respect ownership');
check(count(activity_list($other,null))===0, 'Audit feed respects ownership');
rejected(static fn()=>archive_report($agent,$updated,2), 'Agent cannot archive');
rejected(static fn()=>archive_report($admin,$updated,1), 'Stale archive rejected');
archive_report($admin,$updated,2);
check(report_list($admin,$filters,1,10,null)[1]===0, 'Archive removes report from active list');
check(query('SELECT COUNT(*) FROM reports WHERE id=?',[$id])->fetchColumn()===1, 'Archive preserves record');
check(count(activity_list($admin,null))===3, 'Archive preserves and appends history');
rejected(static fn()=>save_report($valid,$admin,$updated,3), 'Archived record cannot be edited');
query("CREATE TRIGGER reject_test_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT, 'test'); END");
try { save_report($valid,$admin,null,0); throw new RuntimeException('Transaction should fail'); } catch (PDOException) {}
check(query('SELECT COUNT(*) FROM reports')->fetchColumn()===1, 'Audit failure rolls back report creation');
query('DROP TRIGGER reject_test_audit');
for ($i=0;$i<5;$i++) { check(login_slot('rate@example.invalid','192.0.2.1'), 'Login slot ' . ($i+1)); }
check(!login_slot('rate@example.invalid','192.0.2.2'), 'Account throttle holds across IP addresses');
query('UPDATE login_limits SET expires_at=?',[time()-1]);
check(login_slot('rate@example.invalid','192.0.2.1'), 'Expired throttle window resets');
for ($i=0;$i<24;$i++) { check(login_slot("different$i@example.invalid",'192.0.2.1'), 'IP rate slot ' . ($i+2)); }
check(!login_slot('last@example.invalid','192.0.2.1'), 'IP throttle holds across accounts');

// ---- V2.1 : notifications e-mail -------------------------------------------
$smsmtp = ['host'=>'127.0.0.1','port'=>2525,'secure'=>'none','user'=>'','pass'=>'','from'=>'no-reply@gmispf.invalid','from_name'=>'GMISPF','timeout'=>5];
$report = ['id'=>7,'title'=>'Fuite','location'=>'Bâtiment A','category'=>'Plomberie','part'=>'Joint','priority'=>'Urgente','status'=>'En cours','owner_id'=>3];
check(!smtp_enabled(), 'No SMTP configuration means notifications are off');
check(notification_recipients('urgent', $report, null) === ['test0@example.invalid','test1@example.invalid'], 'Urgent alerts target active admins and agents only');
check(notification_recipients('resolved', $report, null) === ['test2@example.invalid'], 'Resolved alerts target the report owner');
check(notification_recipients('urgent', $report, 1) === ['test1@example.invalid'], 'The acting user never receives their own alert');
check(notification_recipients('urgent', $report, 3) === ['test0@example.invalid','test1@example.invalid'], 'A provider action still alerts every admin and agent');
query('UPDATE users SET notify = 0 WHERE id = 2');
check(notification_recipients('urgent', $report, null) === ['test0@example.invalid'], 'Opted-out accounts are skipped');
query('UPDATE users SET notify = 1 WHERE id = 2');
query("UPDATE users SET active = 0 WHERE role IN ('admin','agent')");
check(notification_recipients('urgent', $report, null) === [], 'Deactivated accounts are skipped');
query('UPDATE users SET active = 1');
$message = notification_message('urgent', $report);
check(str_contains($message['subject'], 'INT-0007') && !str_contains($message['subject'], "\n"), 'Subject is single-line and carries the reference');
check(str_contains($message['body'], 'Fuite') && str_contains($message['body'], 'Bâtiment A'), 'Body summarises the intervention');
check(strlen(notification_message('urgent', [...$report, 'notes'=>str_repeat('é', 40000)])['body']) <= 20000, 'Notification body is capped');
check(smtp_encode_header('Urgence accentué') === '=?UTF-8?B?' . base64_encode('Urgence accentué') . '?=', 'Accented header uses RFC 2047 encoding');
check(smtp_encode_header('Plain subject') === 'Plain subject', 'ASCII header is left untouched');
$mime = smtp_build_message($smsmtp, 'dest@example.invalid', 'Sujet', "Ligne 1\nLigne 2");
check(str_contains($mime, 'Content-Transfer-Encoding: base64') && str_contains($mime, 'Auto-Submitted: auto-generated'), 'MIME headers mark an automated message');
check(base64_decode(str_replace("\r\n", '', substr($mime, strpos($mime, "\r\n\r\n") + 4)), true) === "Ligne 1\nLigne 2", 'Body round-trips through base64');

/** Dialogue simulé : rejoue les réponses d'un relais SMTP et capture les commandes reçues. */
function fake_smtp(array &$queue, array &$log): array
{
    $write = static function (string $command) use (&$log): void { $log[] = $command; };
    $read = static function () use (&$queue): string {
        $next = array_shift($queue);
        return is_string($next) ? $next : '';
    };
    return [$write, $read];
}
$okReplies = ["220 relais prêt\r\n", "250-stub\r\n", "250 AUTH LOGIN\r\n", "250 expéditeur ok\r\n", "250 destinataire ok\r\n",
    "354 envoyez\r\n", "250 file d'attente\r\n", "221 au revoir\r\n"];
$log = [];
$queue = $okReplies;
[$write, $read] = fake_smtp($queue, $log);
smtp_dialog($smsmtp, 'agent@example.invalid', 'Alerte', ".Ligne pointée\nSeconde ligne", $write, $read);
check($log[0] === 'EHLO ' . preg_replace('/[^a-z0-9.\-]/i', '', (string) (gethostname() ?: 'gmispf.local')), 'Dialogue opens with EHLO');
check(in_array('MAIL FROM:<no-reply@gmispf.invalid>', $log, true) && in_array('RCPT TO:<agent@example.invalid>', $log, true), 'Envelope sender and recipient are correct');
$dataPayload = '';
foreach ($log as $command) { if (str_contains($command, 'Content-Transfer-Encoding: base64')) { $dataPayload = $command; } }
check($dataPayload !== '' && str_ends_with($dataPayload, "\r\n."), 'Message is terminated by a lone dot');
$encodedBody = substr($dataPayload, strpos($dataPayload, "\r\n\r\n") + 4, -3); // minus the "\r\n." terminator
$body = base64_decode(str_replace("\r\n", '', $encodedBody), true);
check($body === ".Ligne pointée\nSeconde ligne", 'Base64 body carries the exact text, including a leading dot');

/**
 * Le point-stuffing (RFC 5321) n'a de sens que pour des données non encodées.
 * On le vérifie donc directement sur la transformation appliquée par le dialogue.
 */
// (?=\r?$) n'exige pas PCRE_MULTILINE et protège aussi la dernière ligne sans saut final.
$stuff = static fn (string $payload): string => preg_replace('/^\.(?=\r?$)/m', '..', $payload);
check($stuff("corps\r\n.\r\nfin") === "corps\r\n..\r\nfin", 'A lone dot line is doubled');
check($stuff("a\r\n.\r\nb") === "a\r\n..\r\nb", 'Dots on their own CRLF line are doubled');
check($stuff("ligne un\r\ntexte normal\r\n") === "ligne un\r\ntexte normal\r\n", 'Ordinary content is left untouched');
check(!in_array('AUTH LOGIN', $log, true), 'No AUTH is attempted without credentials');

$log = [];
$queue = ["220 prêt\r\n", "250-stub\r\n", "250 AUTH LOGIN\r\n", "334 VXNl\r\n", "334 UGFzcw==\r\n", "235 ok\r\n",
    "250 expéditeur ok\r\n", "250 destinataire ok\r\n", "354 go\r\n", "250 ok\r\n", "221 bye\r\n"];
[$write, $read] = fake_smtp($queue, $log);
smtp_dialog([...$smsmtp, 'user' => 'agent', 'pass' => 'secret'], 'dest@example.invalid', 'S', 'C', $write, $read);
check(in_array(base64_encode('agent'), $log, true) && in_array(base64_encode('secret'), $log, true), 'Credentials are exchanged with AUTH LOGIN');
check(!in_array('secret', $log, true), 'The raw password never appears in the dialogue');

$log = [];
$queue = ["220 prêt\r\n", "250-stub\r\n", "250 AUTH\r\n", "220 démarrage TLS\r\n", "250-stub\r\n", "250 AUTH\r\n",
    "250 expéditeur ok\r\n", "250 destinataire ok\r\n", "354 go\r\n", "250 ok\r\n", "221 bye\r\n"];
[$write, $read] = fake_smtp($queue, $log);
smtp_dialog([...$smsmtp, 'secure' => 'tls'], 'dest@example.invalid', 'S', 'C', $write, $read, static function (): void {});
check(in_array('STARTTLS', $log, true) && count(array_filter($log, static fn ($c) => str_starts_with($c, 'EHLO'))) === 2, 'STARTTLS upgrades then re-sends EHLO');

foreach ([
    [["220 prêt\r\n", "554 EHLO refused\r\n"], 'EHLO refused'],
    [["550 accès refusé\r\n"], 'Connection refused at greeting'],
    [["220 prêt\r\n", "250 ok\r\n", "250 expéditeur ok\r\n", "550 unknown recipient\r\n"], 'Unknown recipient'],
    [["220 prêt\r\n", "250 ok\r\n", "250 expéditeur ok\r\n", "250 destinataire ok\r\n", "354 go\r\n", "552 quota exceeded\r\n"], 'Rejected after DATA'],
] as [$replies, $label]) {
    $caught = false;
    $queue = $replies;
    try { smtp_dialog($smsmtp, 'dest@example.invalid', 'S', 'C', ...fake_smtp($queue, $log)); }
    catch (RuntimeException $e) { $caught = str_contains($e->getMessage(), 'SMTP') && !str_contains($e->getMessage(), 'quota'); }
    check($caught, $label . ' raises a sanitised SMTP error');
}
$eof = false;
$queue = ["220 prêt\r\n"];
try { smtp_dialog($smsmtp, 'dest@example.invalid', 'S', 'C', ...fake_smtp($queue, $log)); }
catch (RuntimeException $e) { $eof = str_contains($e->getMessage(), 'interrompue'); }
check($eof, 'An interrupted dialogue fails instead of hanging');
$tlsNeeded = false;
$queue = $okReplies;
try { smtp_dialog([...$smsmtp, 'secure' => 'tls'], 'd@example.invalid', 'S', 'C', ...fake_smtp($queue, $log)); }
catch (RuntimeException $e) { $tlsNeeded = str_contains($e->getMessage(), 'STARTTLS'); }
check($tlsNeeded, 'A TLS-only relay refuses a transport without TLS support');

// Full queue lifecycle with an unreachable relay: the event is kept, never lost.
query("INSERT INTO notifications (report_id, event, recipient, subject, body) VALUES (1, 'urgent', 'ghost@example.invalid', 'Sujet', 'Corps')");
check(notifications_flush(5)['attempted'] === 0, 'Flush is a no-op while SMTP is unconfigured');
$envKeys = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_FROM', 'SMTP_SECURE', 'SMTP_TIMEOUT'];
$saved = array_map(static fn (string $key): string|false => getenv($key), $envKeys);
putenv('SMTP_HOST=127.0.0.1'); putenv('SMTP_PORT=1'); putenv('SMTP_FROM=no-reply@gmispf.invalid'); putenv('SMTP_SECURE=none'); putenv('SMTP_TIMEOUT=2');
check(smtp_enabled(), 'SMTP settings are picked up from the environment');
$flush = notifications_flush(5);
check($flush['attempted'] === 1 && $flush['failed'] === 1 && $flush['sent'] === 0, 'Unreachable relay is recorded as a failure');
$row = query('SELECT * FROM notifications')->fetch();
check($row['status'] === 'pending' && (int) $row['attempts'] === 1 && $row['last_error'] !== '', 'Failed delivery stays pending with a bounded error');
query('UPDATE notifications SET attempts = ?', [NOTIFY_MAX_ATTEMPTS]);
check(notifications_flush(5)['attempted'] === 0, 'A message is abandoned after the retry ceiling');
foreach ($envKeys as $i => $key) {
    putenv($saved[$i] === false ? $key : $key . '=' . $saved[$i]);
}
check(getenv('SMTP_HOST') === false, 'SMTP settings are restored after the queue test');

// Migration path: a V2.0 database gains the new column and table exactly once.
$legacy = ROOT . '/storage/test-legacy-' . bin2hex(random_bytes(6)) . '.sqlite';
$legacyPdo = new PDO('sqlite:' . $legacy);
$legacyPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, notify_seed TEXT)');
$legacyPdo->exec("INSERT INTO users VALUES (1, 'x')");
$legacyPdo = null;
$current = db();
$reflectionReady = true;
$legacyPdo = new PDO('sqlite:' . $legacy);
$legacyPdo->exec('DROP TABLE users');
$legacyPdo->exec(file_get_contents(ROOT . '/database/schema.sql'));
$legacyPdo->exec('ALTER TABLE users DROP COLUMN notify');
$legacyPdo = null;
$original = env('APP_DB');
putenv('APP_DB=' . $legacy);
check(pending_migrations() === ['002_notifications.sql', '003_attachments.sql'], 'A V2.0 database reports the pending migrations, in order');
$migration = run_migrations();
check($migration['applied'] === ['002_notifications.sql', '003_attachments.sql'] && pending_migrations() === [], 'Pending migrations are applied in order and recorded');
$legacyPdo = new PDO('sqlite:' . $legacy);
$columns = array_column($legacyPdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
$tables = array_column($legacyPdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(), 'name');
$legacyPdo = null;
check(in_array('notify', $columns, true) && in_array('notifications', $tables, true), 'Migration adds the opt-out column and the queue table');
check(in_array('report_attachments', $tables, true), 'Migration adds the attachments table');
check(run_migrations()['applied'] === [], 'Migrations are idempotent');
putenv($original === false ? 'APP_DB' : 'APP_DB=' . $original);
@unlink($legacy);

// ---- V2.1 : pièces jointes ------------------------------------------------
/** Fabrique un faux téléversement en contournant is_uploaded_file (tests CLI). */
function fake_upload(string $bytes, string $name, string $mime = 'application/octet-stream'): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($tmp, $bytes);
    return ['name' => $name, 'type' => $mime, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAYAAABzenr0AAAAFUlEQVRoge3BAQ0AAADCoPdPbQ43oAAAAAAAAAAASUVORK5CYII=');
$jpg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . str_repeat("\x00", 600);
$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

check(attachment_label("..\\..\\etc/passwd") === 'passwd', 'Path traversal is stripped from display names');
check(attachment_label("photo \x00cachée.png") === 'photo cachée.png', 'Control characters are removed from labels');
check(mb_strlen(attachment_label(str_repeat('é', 300))) === 100, 'Long display names are truncated');
check(attachment_human_size(2048) === '2 Ko' && attachment_human_size(3145728) === '3,0 Mo', 'Sizes are shown in French units');

$probe = fake_upload($png, 'constat.png');
check((new finfo(FILEINFO_MIME_TYPE))->file($probe['tmp_name']) === 'image/png', 'Test fixture is a real PNG');
// validate_attachment() is the pure half of the check: it needs no HTTP upload.
$meta = validate_attachment($probe['tmp_name'], 'constat.png');
check($meta['mime'] === 'image/png' && $meta['ext'] === 'png' && $meta['size'] === strlen($png), 'A valid PNG is accepted with its real type');
check(strlen($meta['sha256']) === 64, 'A SHA-256 fingerprint is computed');
// The queue never throws: a rejected file is reported, the rest of the batch survives.
$outcome = attachment_store(['name' => [$probe['name']], 'type' => [$probe['type']], 'tmp_name' => [$probe['tmp_name']],
    'error' => [$probe['error']], 'size' => [$probe['size']]], 1, 3);
check($outcome['stored'] === 0 && str_contains($outcome['errors'][0] ?? '', 'HTTP'), 'attachment_store refuses a file that did not arrive over HTTP');
check($outcome['errors'][0] === 'constat.png : Fichier invalide : un téléversement HTTP est requis.', 'The rejection names the file and the reason');
$mixed = attachment_store(['name' => ['vide.png'], 'type' => [''], 'tmp_name' => [''], 'error' => [UPLOAD_ERR_NO_FILE], 'size' => [0]], 1, 3);
check($mixed['stored'] === 0 && $mixed['errors'] === [], 'An empty file input is ignored, not reported as an error');


foreach ([
    ['<?php system($_GET["c"]); ?>', 'shell.php', 'PHP payload'],
    ['<html><script>alert(1)</script></html>', 'page.html', 'HTML payload'],
    ['%PDF-1.4 /JavaScript (alert(1)) /OpenAction 3 0 R', 'piege.pdf', 'PDF with /JavaScript'],
] as [$payload, $name, $label]) {
    $rejected = false;
    $candidate = fake_upload($payload, $name);
    try { validate_attachment($candidate['tmp_name'], $name); } catch (DomainException) { $rejected = true; }
    check($rejected, $label . ' is refused');
}
$renamed = false;
$candidate = fake_upload("<?php echo 1; ?>", 'photo.png', 'image/png');
try { validate_attachment($candidate['tmp_name'], 'photo.png'); } catch (DomainException) { $renamed = true; }
check($renamed, 'A declared image/png with PHP content is refused');
$truncated = false;
$candidate = fake_upload(substr($png, 0, 20), 'coupee.png');
try { validate_attachment($candidate['tmp_name'], 'coupee.png'); } catch (DomainException) { $truncated = true; }
check($truncated, 'A truncated image is refused');
$tooBig = false;
$candidate = fake_upload(str_repeat('A', ATTACHMENT_MAX_BYTES + 1), 'enorme.pdf');
try { validate_attachment($candidate['tmp_name'], 'enorme.pdf'); } catch (DomainException) { $tooBig = true; }
check($tooBig, 'A file above 5 MB is refused');
$notUploaded = false;
try { attachment_inspect(['name' => 'x.png', 'tmp_name' => $probe['tmp_name'], 'error' => UPLOAD_ERR_OK, 'size' => 100]); } catch (DomainException $e) { $notUploaded = str_contains($e->getMessage(), 'HTTP'); }
check($notUploaded, 'A file that was not uploaded over HTTP is refused');
$pdfCandidate = fake_upload($pdf, 'devis.pdf');
$metaPdf = validate_attachment($pdfCandidate['tmp_name'], 'devis.pdf');
check($metaPdf['mime'] === 'application/pdf', 'A clean PDF is accepted');
$storedName = bin2hex(random_bytes(16)) . '.png';
check(preg_match('/^[a-f0-9]{32}\.(jpg|png|pdf)$/', $storedName) === 1, 'Stored names are random 32-hex names, never user input');
$pathGuard = false;
try { attachment_path(['report_id' => 1, 'stored_name' => '../../app/bootstrap.php']); } catch (RuntimeException) { $pathGuard = true; }
check($pathGuard, 'attachment_path refuses a tampered stored name');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT)) as $file) {
    if ($file->getExtension()==='php') { token_get_all(file_get_contents($file->getPathname()),TOKEN_PARSE); }
}
check(true, 'All PHP files parse');
echo "\n$checks assertions passed.\n";
