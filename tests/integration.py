#!/usr/bin/env python3
"""HTTP regression suite (Python stdlib + PHP). Only uses throwaway databases.
Run: PHP_BIN=/path/to/php python3 tests/integration.py
"""
import csv
import http.cookiejar
import io
import os
from pathlib import Path
import re
import secrets
import signal
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')


def runtime_reports_exit_codes():
    """Some PHP builds (e.g. WASM) always exit 0; skip only that assertion there."""
    try:
        return subprocess.run([PHP, '-r', 'exit(3);'], capture_output=True, timeout=120).returncode == 3
    except (OSError, subprocess.SubprocessError):
        return False


EXIT_CODES = runtime_reports_exit_codes()
PASSWORD = secrets.token_urlsafe(25)
checks = 0


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1
    print('PASS:', label, flush=True)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Client:
    def __init__(self, base):
        self.base = base
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path='/', data=None, method=None, raw=None, content_type=None):
        body = raw if raw is not None else (urllib.parse.urlencode(data).encode() if data is not None else None)
        req = urllib.request.Request(self.base + path, data=body, method=method)
        if content_type:
            req.add_header('Content-Type', content_type)
        try:
            response = self.opener.open(req, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read()
        try:
            text = body.decode('utf-8-sig')
        except UnicodeDecodeError:
            # Binary attachments (images) are not text: keep the raw bytes.
            text = body
        return response.status, response.headers, text

    def token(self, path='/?page=login'):
        status, _, text = self.request(path)
        check(status == 200, f'Form loads: {path}')
        return re.search(r'name="csrf" value="([a-f0-9]{64})"', text).group(1)

    def login(self, index):
        token = self.token()
        before = [(c.name, c.value) for c in self.cookies]
        status, headers, _ = self.request('/?page=login',
            {'action': 'login', 'email': f'user{index}@example.invalid', 'password': PASSWORD, 'csrf': token})
        check(status == 303 and headers['Location'] == '/', f'Login succeeds for fixture {index}')
        check(before != [(c.name, c.value) for c in self.cookies], 'Session ID rotated on authentication')


PNG_1PX = bytes.fromhex(
    '89504e470d0a1a0a0000000d49484452000000200000002008060000007fa7d9'
    '4a0000001549444154789c637cc0c0f09f818181e13f030303c301a2b9a0a3'
    '0000000049454e44ae426082')


def multipart(fields, files):
    """Build a multipart/form-data body; files are (field, filename, mime, bytes)."""
    boundary = '----gmispf' + secrets.token_hex(12)
    parts = []
    for name, value in fields.items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    for field, filename, mime, payload in files:
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\n'
                     f'Content-Type: {mime}\r\n\r\n'.encode() + payload + b'\r\n')
    parts.append(f'--{boundary}--\r\n'.encode())
    return b''.join(parts), f'multipart/form-data; boundary={boundary}'


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


def console(env, *args):
    """Run the CLI against the same test database and return (status, stdout)."""
    result = subprocess.run([PHP, 'bin/console.php', *args], cwd=ROOT, env=env, capture_output=True, text=True)
    return result.returncode, result.stdout + result.stderr


def start_server(env):
    with socket.socket() as sock:
        sock.bind(('0.0.0.0', 0))
        port = sock.getsockname()[1]
    log = tempfile.TemporaryFile()
    process = subprocess.Popen([PHP, '-S', f'0.0.0.0:{port}', '-t', 'public', 'public/router.php'],
        cwd=ROOT, env=env, stdout=log, stderr=log, start_new_session=True)
    base = f'http://127.0.0.1:{port}'
    # A bounded readiness wait, internal to this self-contained test process.
    for _ in range(100):
        if process.poll() is not None:
            log.seek(0)
            raise RuntimeError(log.read().decode())
        try:
            Client(base).request('/?page=login')
            return process, log, base
        except (OSError, urllib.error.URLError):
            time.sleep(.1)
    os.killpg(process.pid, signal.SIGTERM)
    raise RuntimeError('Test server did not start')


def stop_server(process, log):
    if process.poll() is None:
        os.killpg(process.pid, signal.SIGTERM)
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait()
    log.close()


def check_signature_state(env, report_id):
    """Ask the application itself whether the signature chain is intact."""
    code = f"require 'app/bootstrap.php'; exit(approval_chain_valid({int(report_id)}) ? 0 : 1);"
    result = subprocess.run([PHP, '-r', code], cwd=ROOT, env=env, capture_output=True, text=True)
    return result.returncode == 0 if EXIT_CODES else 'Fatal' not in result.stderr


def run():
    with tempfile.TemporaryDirectory(prefix='test-gmispf-', dir=ROOT / 'storage') as temp:
        database = str(Path(temp) / 'test-app.sqlite')
        smtp_port = free_port()
        env = {**os.environ, 'APP_ENV': 'test', 'APP_DEMO': '0', 'APP_HTTPS': '0',
            'APP_DB': database, 'TEST_PASSWORD': PASSWORD,
            # A relay that is configured but unreachable: alerts must still be queued.
            'SMTP_HOST': '127.0.0.1', 'SMTP_PORT': str(smtp_port),
            'SMTP_SECURE': 'none', 'SMTP_FROM': 'no-reply@gmispf.invalid', 'SMTP_TIMEOUT': '2',
            'APP_ATTACH': str(Path(temp) / 'attachments')}
        subprocess.run([PHP, 'tests/fixture.php'], cwd=ROOT, env=env, check=True)
        process, log, base = start_server(env)
        try:
            guest = Client(base)
            # APP_ENV=test relaxes frame-ancestors so a sandbox preview can embed
            # the app; production (checked below) must keep 'none'.
            check('https://arena.ai' in guest.request('/?page=login')[1]['Content-Security-Policy'], 'Test environment allows the sandbox preview frame origin')
            status, headers, _ = guest.request('/?page=reports')
            check(status == 303 and headers['Location'] == '/?page=login', 'Guest cannot read reports')
            check(guest.request('/?page=export')[0] == 303, 'Guest cannot export')
            check(guest.request('/?page=login', {'action': 'login'})[0] == 403, 'Login requires CSRF')
            fresh = Client(base)
            _, headers, _ = fresh.request('/?page=login')
            cookie = headers.get('Set-Cookie', '')
            check('HttpOnly' in cookie and 'SameSite=Lax' in cookie, 'Development session cookie protections')
            check('arena.ai' in headers['Content-Security-Policy'], 'The test environment allows the sandbox preview origin')
            check(headers['X-Content-Type-Options'] == 'nosniff', 'MIME sniffing disabled')
            check('no-store' in headers['Cache-Control'], 'Private pages cannot be cached')
            check('X-Powered-By' not in headers, 'Runtime signature removed')
            check(guest.request('/?page=login', method='DELETE')[0] == 405, 'Unexpected methods rejected')
            for path in ['/../app/bootstrap.php','/app/bootstrap.php','/storage/app.sqlite','/database/schema.sql',
                         '/.env','/.git/config','/gmispf.sql','/fonction.zip','/delete.php?idrapport=1','/public/router.php']:
                check(guest.request(path)[0] == 404, 'Private/legacy path blocked: ' + path)
            check(guest.request('/?page=login', {'x':'a'*17000})[0] == 413, 'Oversized forms rejected')
            admin, agent, provider, other = [Client(base) for _ in range(4)]
            for index, client in enumerate([admin, agent, provider, other]):
                client.login(index)
            form = {'action':'save','title':'Fuite de test','location':'Bâtiment A','category':'Plomberie',
                'priority':'Urgente','status':'À traiter','condition':'Critique','part':'Joint','notes':'Rapport de test',
                'owner_id':'4','version':'0'}
            token = provider.token('/?page=new')
            check(provider.request('/?page=new', form)[0] == 403, 'Write without CSRF rejected')
            check(provider.request('/?page=new', {**form,'csrf':'0'*64})[0] == 403, 'Wrong CSRF rejected')
            check(provider.request('/?page=new', {**form,'csrf':token,'title':'a'})[0] == 422, 'Server validates text length')
            check(provider.request('/?page=new', {**form,'csrf':token,'priority':'critical'})[0] == 422, 'Server validates enum')
            status, headers, _ = provider.request('/?page=new', {**form,'csrf':token})
            check(status == 303, 'Provider creates report')
            report_path = headers['Location']
            report_id = int(urllib.parse.parse_qs(urllib.parse.urlparse(report_path).query)['id'][0])
            con = sqlite3.connect(database)
            check(con.execute('SELECT owner_id FROM reports WHERE id=?',[report_id]).fetchone()[0] == 3, 'Posted owner ignored')
            queued = con.execute("SELECT recipient FROM notifications WHERE report_id=? AND event='urgent' ORDER BY id", [report_id]).fetchall()
            check([r[0] for r in queued] == ['user0@example.invalid','user1@example.invalid'], 'Urgent report queues one alert per active admin and agent, not the author')
            check(con.execute("SELECT COUNT(*) FROM notifications WHERE recipient='user2@example.invalid'").fetchone()[0] == 0, 'The author receives no alert for their own action')
            check(other.request(report_path)[0] == 404, 'Other provider cannot read guessed ID')
            check(other.request(f'/?page=edit&id={report_id}')[0] == 404, 'Other provider cannot edit guessed ID')
            for page in ['reports','export','history']:
                check('Fuite de test' not in other.request('/?page='+page)[2], 'Other provider cannot see report in '+page)
            check(agent.request(report_path)[0] == 200, 'Agent may read report')
            check(agent.request('/?page=new')[0] == 403, 'Agent cannot access creation form')
            check(agent.request(f'/?page=edit&id={report_id}')[0] == 403, 'Agent cannot access edit form')
            agent_csrf = agent.token('/?page=account')
            check(agent.request(report_path, {'action':'archive','csrf':agent_csrf,'version':'1'})[0] == 403, 'Agent cannot archive')
            check(agent.request('/?page=new', {**form,'csrf':agent_csrf})[0] == 403, 'Agent cannot create by forged POST')
            edit_path = f'/?page=edit&id={report_id}'
            edit_token = provider.token(edit_path)
            attack = "<script>alert(1)</script>'); DROP TABLE reports; --"
            status, _, _ = provider.request(edit_path, {**form,'csrf':edit_token,'version':'1','title':attack})
            check(status == 303, 'SQL and XSS payload submitted as inert content')
            html = provider.request(report_path)[2]
            check('&lt;script&gt;' in html and '<script>alert(1)</script>' not in html, 'Stored XSS escaped in detail')
            check('<script>alert(1)</script>' not in provider.request(edit_path)[2], 'Stored XSS escaped in edit inputs')
            check(provider.request(edit_path, {**form,'csrf':edit_token,'version':'1'})[0] == 409, 'Stale update returns 409')
            search = '/?page=reports&q=' + urllib.parse.quote("' OR 1=1 --")
            check('Aucune intervention trouvée' in admin.request(search)[2], 'SQL injection in search returns no extra data')
            check(provider.request('/?page=reports&status=oops')[0] == 400, 'Invalid filter rejected')
            check(provider.request('/?page=report&id[]=1')[0] == 404, 'Array ID rejected without PHP error')
            # --- V2.1 : pièces jointes -------------------------------------------
            attach_path = report_path
            attach_token = provider.token(attach_path)
            body, ctype = multipart({'action': 'attach', 'csrf': attach_token},
                                    [('attachments[]', 'constat.png', 'image/png', PNG_1PX)])
            status, headers, _ = provider.request(attach_path, raw=body, content_type=ctype)
            check(status == 303, 'Provider attaches a PNG to their own report')
            stored = con.execute('SELECT id, stored_name, mime_type, original_name, sha256 FROM report_attachments WHERE report_id=?', [report_id]).fetchall()
            check(len(stored) == 1 and stored[0][2] == 'image/png', 'Attachment metadata is stored with the real MIME type')
            check(re.fullmatch(r'[a-f0-9]{32}\.png', stored[0][1]) is not None, 'The on-disk name is random, never the uploaded filename')
            check(stored[0][3] == 'constat.png' and len(stored[0][4]) == 64, 'Original label and SHA-256 are kept')
            attachment_id = stored[0][0]
            status, headers, payload = provider.request(f'/?page=attachment&id={attachment_id}')
            check(status == 200 and headers['Content-Type'] == 'image/png', 'Owner downloads the attachment with its real type')
            check(headers['X-Content-Type-Options'] == 'nosniff' and 'no-store' in headers['Cache-Control'], 'Attachment responses are hardened')
            check(headers['Content-Disposition'].startswith('inline'), 'Images are displayed inline')
            check(other.request(f'/?page=attachment&id={attachment_id}')[0] == 404, 'Another provider cannot read the attachment by guessed ID')
            check(guest.request(f'/?page=attachment&id={attachment_id}')[0] == 303, 'A guest cannot read an attachment')
            check(agent.request(f'/?page=attachment&id={attachment_id}')[0] == 200, 'An agent may consult the attachment')
            check(provider.request('/?page=attachment&id=999999')[0] == 404, 'Unknown attachment returns 404')

            body, ctype = multipart({'action': 'attach', 'csrf': attach_token},
                                    [('attachments[]', 'shell.php', 'image/png', b'<?php system($_GET["c"]); ?>')])
            status, _, page = provider.request(attach_path, raw=body, content_type=ctype)
            check(status == 422 and 'Format non autorisé' in page, 'A PHP payload disguised as PNG is refused')
            body, ctype = multipart({'action': 'attach', 'csrf': attach_token},
                                    [('attachments[]', 'piege.pdf', 'application/pdf', b'%PDF-1.4\n/JavaScript (alert(1))\n')])
            status, _, page = provider.request(attach_path, raw=body, content_type=ctype)
            check(status == 422 and 'contenu actif' in page, 'A PDF with JavaScript is refused')
            body, ctype = multipart({'action': 'attach'},
                                    [('attachments[]', 'constat.png', 'image/png', PNG_1PX)])
            status, _, _ = provider.request(attach_path, raw=body, content_type=ctype)
            check(status == 403, 'Attachment upload without CSRF is refused')
            body, ctype = multipart({'action': 'attach', 'csrf': agent.token('/?page=account')},
                                    [('attachments[]', 'constat.png', 'image/png', PNG_1PX)])
            check(agent.request(attach_path, raw=body, content_type=ctype)[0] == 403, 'An agent cannot attach files')
            check(con.execute('SELECT COUNT(*) FROM report_attachments WHERE report_id=?', [report_id]).fetchone()[0] == 1, 'Refused uploads store nothing')
            body, ctype = multipart({'action': 'detach', 'csrf': other.token('/?page=account'), 'attachment': str(attachment_id)}, [])
            # Object-level scoping hides a report the requester does not own: 404, not 403.
            check(other.request(attach_path, raw=body, content_type=ctype)[0] == 404, 'Another provider cannot even reach the report or its attachment')
            body, ctype = multipart({'action': 'detach', 'csrf': attach_token, 'attachment': str(attachment_id)}, [])
            status, _, _ = provider.request(attach_path, raw=body, content_type=ctype)
            check(status == 303 and con.execute('SELECT COUNT(*) FROM report_attachments').fetchone()[0] == 0, 'Owner deletes the attachment')
            leftovers = list(Path(f"{Path(temp)/'attachments'}/{report_id}").glob('*')) if Path(f"{Path(temp)/'attachments'}/{report_id}").exists() else []
            check(leftovers == [], 'The file is removed from disk too')
            check(provider.request(f'/?page=attachment&id={attachment_id}')[0] == 404, 'A deleted attachment is no longer served')

            admin_edit_token = admin.token(edit_path)
            status, _, _ = admin.request(edit_path, {**form,'csrf':admin_edit_token,'version':'2','status':'Résolue'})
            check(status == 303, 'Admin resolves the urgent report')
            resolved = con.execute("SELECT recipient, subject FROM notifications WHERE event='resolved' ORDER BY id").fetchall()
            check([r[0] for r in resolved] == ['user2@example.invalid'], 'Resolution notifies the report owner')
            check('Résolue' in resolved[0][1] and 'INT-' in resolved[0][1], 'Resolution alert carries reference and status')
            code, output = console(env, 'notify:status')
            check(code == 0 and '3 en attente' in output and 'SMTP configuré' in output, 'CLI reports the pending queue and the relay status')
            code, output = console(env, 'notify:send')
            check(code == (1 if EXIT_CODES else code) and '3 traitées, 0 envoyées, 3 en échec' in output, 'CLI delivery reports every failed attempt')
            check(con.execute("SELECT COUNT(*) FROM notifications WHERE status='pending' AND attempts=1 AND last_error!=''").fetchone()[0] == 3, 'Every alert stays queued with an error, never lost')
            check(con.execute('SELECT COUNT(*) FROM reports WHERE id=?', [report_id]).fetchone()[0] == 1, 'A failed e-mail never deletes the report')
            con.execute('UPDATE notifications SET attempts = 5')
            con.commit()
            code, output = console(env, 'notify:send')
            check('abandonnée' in output and code == (1 if EXIT_CODES else code), 'Cron reports abandoned messages (non-zero exit where the runtime supports it)')
            # --- V2.2 : circuit d'approbation et signature électronique ----------
            appr_path = report_path
            state = con.execute('SELECT approval_state FROM reports WHERE id=?', [report_id]).fetchone()
            check(state is not None and state[0] == 'draft', 'Approval columns exist on the report row')
            check('Validation institutionnelle' in provider.request(appr_path)[2], 'The approval panel is rendered on the detail page')
            # Only a resolved, non-archived report can enter the circuit: it is resolved at this point.
            version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            provider_csrf = provider.token(appr_path)
            check(provider.request(appr_path, {'action': 'approve', 'csrf': provider_csrf, 'version': str(version)})[0] == 403,
                  'A provider cannot sign their own report')
            check(agent.request(appr_path, {'action': 'approve', 'csrf': agent_csrf, 'version': str(version)})[0] == 403,
                  'An agent cannot sign a report')
            check(provider.request(appr_path, {'action': 'submit', 'csrf': provider_csrf, 'version': str(version - 1)})[0] == 409,
                  'A stale submission is refused')
            status, _, _ = provider.request(appr_path, {'action': 'submit', 'csrf': provider_csrf, 'version': str(version)})
            check(status == 303, 'The owner submits the resolved report for validation')
            row = con.execute('SELECT version, approval_state FROM reports WHERE id=?', [report_id]).fetchone()
            pending_version = row[0]
            check(row[1] == 'pending', 'The report enters the pending state')
            entry = con.execute('SELECT state, actor_id, report_version, length(digest), snapshot_hash FROM report_approvals WHERE report_id=? ORDER BY id DESC LIMIT 1', [report_id]).fetchone()
            check(entry[0] == 'pending' and entry[1] == 3 and entry[2] == pending_version and entry[3] == 64 and len(entry[4]) == 64,
                  'Submission is signed with a 64-hex HMAC bound to the report version and author')
            check('Soumise pour validation' in (con.execute("SELECT action FROM audit WHERE report_id=? ORDER BY id DESC LIMIT 1", [report_id]).fetchone() or [''])[0],
                  'Submission is written to the audit trail')
            check(provider.request(appr_path, {'action': 'submit', 'csrf': provider_csrf, 'version': str(pending_version)})[0] == 403,
                  'A pending report cannot be submitted twice')
            # Agent verification.
            agent_csrf = agent.token(appr_path)
            check(provider.request(appr_path, {'action': 'verify', 'csrf': provider_csrf, 'version': str(pending_version)})[0] == 403,
                  'The owner cannot verify their own submission')
            check(admin.request(appr_path, {'action': 'verify', 'csrf': admin_edit_token, 'version': str(pending_version)})[0] == 403,
                  'An administrator cannot perform the technical verification')
            check(agent.request(appr_path, {'action': 'verify', 'csrf': agent_csrf, 'version': str(pending_version - 1)})[0] == 409,
                  'A stale verification is refused')
            status, _, _ = agent.request(appr_path, {'action': 'verify', 'csrf': agent_csrf, 'version': str(pending_version), 'note': 'Conforme au constat.'})
            check(status == 303, 'The agent records the technical verification')
            verified_version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            check(con.execute('SELECT approval_state FROM reports WHERE id=?', [report_id]).fetchone()[0] == 'verified'
                  and con.execute('SELECT state FROM report_approvals WHERE report_id=? ORDER BY id DESC LIMIT 1', [report_id]).fetchone()[0] == 'verified',
                  'The latest decision is the verification')
            # Admin approval / rejection.
            check(agent.request(appr_path, {'action': 'approve', 'csrf': agent_csrf, 'version': str(verified_version)})[0] == 403,
                  'An agent cannot approve')
            check(provider.request(appr_path, {'action': 'approve', 'csrf': provider_csrf, 'version': str(verified_version)})[0] == 403,
                  'The author cannot approve')
            status, _, page = admin.request(appr_path, {'action': 'reject', 'csrf': admin_edit_token, 'version': str(verified_version), 'note': '   '})
            check(status == 409 and 'motif est obligatoire' in page, 'Rejecting without a reason is refused')
            status, _, _ = admin.request(appr_path, {'action': 'approve', 'csrf': admin_edit_token, 'version': str(verified_version), 'note': 'Bon pour clôture.'})
            check(status == 303, 'The administrator signs the report')
            signed = con.execute('SELECT version, approval_state FROM reports WHERE id=?', [report_id]).fetchone()
            signed_version = signed[0]
            decisions = con.execute('SELECT state, actor_id FROM report_approvals WHERE report_id=? ORDER BY id', [report_id]).fetchall()
            check([d[0] for d in decisions] == ['pending', 'verified', 'approved'] and [d[1] for d in decisions] == [3, 2, 1],
                  'The full timeline is kept in order with its authors')
            check('Validée et signée' in provider.request(appr_path)[2], 'The signed state is shown to the team')
            # A signed report is frozen in write mode.
            check(provider.request(edit_path)[0] == 403, 'A signed report is no longer editable')
            check(provider.request(edit_path, {**form, 'csrf': edit_token, 'version': str(signed_version)})[0] == 403, 'A forged edit after signature is refused')
            check(provider.request(edit_path, {**form, 'csrf': edit_token, 'version': str(signed_version), 'action': 'save'})[0] == 403, 'No direct save survives the signature lock')
            check(admin.request(report_path, {'action': 'archive', 'csrf': admin_edit_token, 'version': str(signed_version)})[0] == 409, 'A signed report cannot be archived')
            body, ctype = multipart({'action': 'attach', 'csrf': provider.token('/?page=account')}, [('attachments[]', 'apres.png', 'image/png', PNG_1PX)])
            check(provider.request(attach_path, raw=body, content_type=ctype)[0] == 403, 'No attachment can be added after signature')
            check(con.execute('SELECT COUNT(*) FROM report_attachments WHERE report_id=?', [report_id]).fetchone()[0] == 0, 'The refused attachment stores nothing')
            # Tampering with the stored history is detected, then restored.
            signed_digest = con.execute("SELECT digest FROM report_approvals WHERE report_id=? AND state='approved'", [report_id]).fetchone()[0]
            con.execute("UPDATE report_approvals SET digest=? WHERE report_id=? AND state='approved'", ['0' * 64, report_id])
            con.commit()
            check('Signature altérée' in admin.request(appr_path)[2], 'A tampered digest raises a visible warning')
            con.execute("UPDATE report_approvals SET digest=? WHERE report_id=? AND state='approved'", [signed_digest, report_id])
            con.commit()
            check('Signature altérée' not in admin.request(appr_path)[2], 'Restoring the authentic digest clears the warning')
            check(check_signature_state(env, report_id), 'Every stored decision verifies against the signing key')
            check(admin.request(appr_path, {'action': 'reopen', 'csrf': admin_edit_token, 'version': str(signed_version - 1), 'note': 'Erreur de saisie.'})[0] == 409,
                  'A stale reopening is refused')
            check(admin.request(appr_path, {'action': 'reopen', 'csrf': admin_edit_token, 'version': str(signed_version), 'note': 'Erreur de saisie.'})[0] == 303,
                  'The administrator can reopen a signed report')
            reopened_version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            check(con.execute('SELECT state FROM report_approvals WHERE report_id=? ORDER BY id DESC LIMIT 1', [report_id]).fetchone()[0] == 'rejected',
                  'Reopening records a revocation decision')
            check('Signature révoquée' in (con.execute("SELECT action FROM audit WHERE report_id=? ORDER BY id DESC LIMIT 1", [report_id]).fetchone() or [''])[0],
                  'Reopening is traced in the audit trail')
            check(provider.request(edit_path, {**form, 'csrf': edit_token, 'version': str(reopened_version), 'status': 'Résolue'})[0] == 303,
                  'After reopening the author can edit again')
            # An edit while pending invalidates the submission.
            after_edit = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            provider.request(appr_path, {'action': 'submit', 'csrf': provider.token(appr_path), 'version': str(after_edit)})
            pending_version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            check(provider.request(edit_path, {**form, 'csrf': edit_token, 'version': str(pending_version), 'status': 'Résolue', 'notes': 'Précision ajoutée.'})[0] == 303,
                  'The author may still correct a pending report')
            last = con.execute('SELECT state, note FROM report_approvals WHERE report_id=? ORDER BY id DESC LIMIT 1', [report_id]).fetchone()
            check(last[0] == 'rejected' and 'invalidée' in last[1], 'Editing a pending report invalidates its submission')
            # A report that is not resolved cannot be submitted.
            new_page_status, _, new_page_html = provider.request('/?page=new')
            check(new_page_status == 200 and 'name="csrf"' in new_page_html, 'The creation form still exposes a CSRF token after the circuit checks')
            opened = provider.request('/?page=new', {**form, 'csrf': re.search(r'name="csrf" value="([a-f0-9]{64})"', new_page_html).group(1), 'title': 'Brouillon non résolu', 'status': 'En cours'})
            check(opened[0] == 303, 'A second report is created in progress')
            draft_id = int(urllib.parse.parse_qs(urllib.parse.urlparse(opened[1]['Location']).query)['id'][0])
            draft_path = f'/?page=report&id={draft_id}'
            check('Le circuit d’approbation s’ouvre' in provider.request(draft_path)[2], 'An unresolved report explains why the circuit is closed')
            check(provider.request(draft_path, {'action': 'submit', 'csrf': provider.token(draft_path), 'version': '1'})[0] == 409,
                  'An unresolved report cannot be submitted server-side')
            check(con.execute('SELECT COUNT(*) FROM report_approvals WHERE report_id=?', [draft_id]).fetchone()[0] == 0, 'No decision is recorded for an invalid submission')
            con.execute('DELETE FROM notifications WHERE report_id=?', [draft_id])
            con.execute('DELETE FROM audit WHERE report_id=?', [draft_id])
            con.execute('DELETE FROM reports WHERE id=?', [draft_id])
            con.commit()
            # Others cannot touch the circuit of a report they do not own.
            check(other.request(appr_path, {'action': 'submit', 'csrf': other.token('/?page=account'), 'version': str(pending_version)})[0] == 404,
                  'Another provider cannot reach the approval circuit by guessed ID')
            # The report is left editable (rejected after invalidation) for the export/archive checks below.
            export_version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            status, _, _ = provider.request(edit_path, {**form, 'csrf': edit_token, 'version': str(export_version), 'status': 'Résolue', 'title': '=SUM(1+1)'})
            check(status == 303, 'The report is back in a freely editable state')
            status, headers, text = provider.request('/?page=export')
            rows = list(csv.reader(io.StringIO(text), delimiter=';'))
            check(status==200 and 'text/csv' in headers['Content-Type'] and any(row[1].startswith("'=") for row in rows[1:]), 'CSV neutralizes formula')
            admin_token = admin.token('/?page=account')
            check(admin.request(report_path + '&action=archive')[0] == 200, 'GET never performs archive')
            check(con.execute('SELECT archived FROM reports WHERE id=?',[report_id]).fetchone()[0] == 0, 'GET left report intact')
            check(admin.request(report_path, {'action':'archive','csrf':admin_token,'version':'1'})[0] == 409, 'Stale archive returns 409')
            archive_version = con.execute('SELECT version FROM reports WHERE id=?', [report_id]).fetchone()[0]
            check(admin.request(report_path, {'action':'archive','csrf':admin_token,'version':str(archive_version)})[0] == 303, 'Admin archive succeeds')
            check('Aucune intervention trouvée' in admin.request('/?page=reports')[2], 'Archive removed from active listing')
            check(admin.request(report_path)[0] == 200, 'Archived record remains readable')
            check('Intervention archivée' in admin.request('/?page=history')[2], 'Archive remains in audit history')
            check(provider.request(edit_path)[0] == 403, 'Archived record is not editable')
            con.execute('UPDATE users SET active=0 WHERE id=4')
            con.commit()
            check(other.request('/?page=reports')[0] == 303, 'Deactivation revokes existing session')
            con.execute('UPDATE users SET auth_version=auth_version+1 WHERE id=3')
            con.commit()
            check(provider.request('/?page=reports')[0] == 303, 'Password rotation revokes existing session')
            old_session = [(c.name,c.value) for c in admin.cookies]
            check(admin.request('/?page=account', {'action':'logout','csrf':admin_token})[0] == 303, 'Logout via protected POST')
            check(admin.request('/?page=reports')[0] == 303, 'Logged-out session cannot read')
            replay = Client(base)
            replay.opener.addheaders = [('Cookie', '; '.join(f'{k}={v}' for k,v in old_session))]
            check(replay.request('/?page=reports')[0] == 303, 'Old session cookie cannot be replayed')
            token = guest.token()
            for _ in range(5):
                check(guest.request('/?page=login', {'action':'login','csrf':token,'email':'unknown@example.invalid','password':'wrong'})[0] == 422, 'Generic failed login response')
            status, headers, _ = guest.request('/?page=login', {'action':'login','csrf':token,'email':'unknown@example.invalid','password':'wrong'})
            check(status==429 and headers['Retry-After']=='900', 'Brute-force rate limit persists')
            check(all(row[0].startswith('$2y$12$') for row in con.execute('SELECT password_hash FROM users')), 'Only adaptive password hashes stored')
            con.close()
        finally:
            stop_server(process, log)
        demo_env = {**env,'APP_DEMO':'1','APP_DB':str(Path(temp)/'missing.sqlite')}
        process, log, base = start_server(demo_env)
        try:
            demo = Client(base)
            for path in ['/', '/?page=reports','/?page=installations','/?page=history','/?page=help','/?page=account',
                         '/?page=report&id=128','/?page=edit&id=128','/?page=reports&p=2','/?page=login']:
                check(demo.request(path)[0] == 200, 'Demo works without database: '+path)
            token = demo.token('/?page=new')
            check(demo.request('/?page=new',{'action':'save','csrf':token})[0] == 403, 'Demo writes refused server-side')
            check(demo.request('/?page=report&id=128',{'action':'archive','csrf':token})[0] == 403, 'Demo archive refused server-side')
            token = demo.token('/?page=login')
            check(demo.request('/?page=login',{'action':'login','csrf':token,'email':'x@example.invalid','password':'any'})[0] == 403, 'Demo login cannot touch real users')
            check(not Path(demo_env['APP_DB']).exists(), 'Demo never created a database')
        finally:
            stop_server(process, log)
        process, log, base = start_server({**demo_env,'APP_ENV':'production'})
        try:
            status, headers, _ = Client(base).request('/')
            check(status==303, 'Demo switch cannot bypass production authentication')
            cookie = headers.get('Set-Cookie','')
            check('__Host-gmispf=' in cookie and 'secure' in cookie.lower() and 'HttpOnly' in cookie, 'Production cookie is host-only, Secure and HttpOnly')
            check(headers['Strict-Transport-Security']=='max-age=31536000', 'Production HSTS enabled')
            check("frame-ancestors 'none'" in headers['Content-Security-Policy'], 'Production forbids framing')
        finally:
            stop_server(process, log)
    print(f'\n{checks} HTTP assertions passed. Test servers and databases cleaned up.')


if __name__ == '__main__':
    run()
