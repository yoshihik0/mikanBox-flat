#!/usr/bin/env python3
"""Disposable real-HTTP regression for the flat edition's sign-in methods (password or
registered devices): python3 shared/tests/flat_device_auth_test.py"""
import http.client, json, re, secrets, shutil, socket, subprocess, tempfile, time, urllib.parse
from pathlib import Path

HERE = Path(__file__).resolve()
REPO = HERE.parents[1] if (HERE.parents[1] / 'mikanBox/config.php').exists() else HERE.parents[2] / 'mikanBox-flat'
PHP = shutil.which('php')
checks = 0


def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)


class Client:
    def __init__(self, port, host):
        self.port, self.host, self.cookies = port, host, {}

    def request(self, path, data=None):
        conn = http.client.HTTPConnection('127.0.0.1', self.port, timeout=15)
        headers = {'Host': self.host, 'Cookie': '; '.join(f'{k}={v}' for k, v in self.cookies.items())}
        body = None
        if data is not None:
            body = urllib.parse.urlencode(data)
            headers['Content-Type'] = 'application/x-www-form-urlencoded'
        conn.request('POST' if data is not None else 'GET', path, body, headers)
        response = conn.getresponse()
        text = response.read().decode()
        for key, value in response.getheaders():
            if key.lower() == 'set-cookie':
                name, _, rest = value.partition('=')
                value = rest.split(';')[0]
                if value in ('', 'deleted'):
                    self.cookies.pop(name, None)
                else:
                    self.cookies[name] = value
        conn.close()
        return response.status, text

    def csrf(self, path):
        return re.search(r'name="csrf_token" value="([^"]+)"', self.request(path)[1]).group(1)

    def post(self, data, path='/mikanBox/admin.php?view=site'):
        return self.request(path, {**data, 'csrf_token': self.csrf(path)})

    def ajax(self, data):
        status, text = self.post({**data, 'ajax_request': '1'})
        return status, json.loads(text)

    def signed_in(self):
        return 'class="page-top-links"' in self.request('/mikanBox/admin.php?view=site')[1]


def php(site, code):
    run = subprocess.run([PHP, '-r', "require $argv[1].'/mikanBox/config.php'; require_once $argv[1].'/mikanBox/lib/functions.php'; " + code, str(site)],
                         capture_output=True, text=True)
    if run.returncode or 'Warning' in run.stdout:
        raise AssertionError(run.stderr + run.stdout)
    return run.stdout


def settings(site):
    return json.loads((site / 'mikanData/settings.json').read_text())


def store(site):
    raw = (site / 'mikanData/security/devices.json.php').read_text()
    return json.loads(raw.split('\n', 1)[1])


def serve(root, name):
    site = root / name
    shutil.copytree(REPO / 'mikanBox', site / 'mikanBox')
    shutil.copy2(REPO / 'index.php', site / 'index.php')
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        port = s.getsockname()[1]
    log = open(root / f'{name}.log', 'w')
    proc = subprocess.Popen([PHP, '-d', 'display_errors=1', '-S', f'127.0.0.1:{port}', '-t', str(site), str(site / 'index.php')], stdout=log, stderr=log)
    for _ in range(100):
        try:
            socket.create_connection(('127.0.0.1', port), timeout=1).close()
            break
        except OSError:
            time.sleep(.03)
    return site, port, proc, log


def token_file(site):
    token = secrets.token_urlsafe(32)
    (site / 'setup-token').mkdir(exist_ok=True)
    (site / 'setup-token/setup-token.txt').write_text(token + '\n')
    return token


with tempfile.TemporaryDirectory(prefix='mikanbox-flat-device-') as td:
    root = Path(td)
    procs = []
    try:
        # ---- A server (non-local host): password first, then switch ----
        site, port, proc, log = serve(root, 'server')
        procs.append((proc, log))
        a, b, c = (Client(port, 'www.example.test') for _ in range(3))
        password, password2 = secrets.token_hex(12), secrets.token_hex(12)
        token_file(site)
        page = a.request('/mikanBox/admin.php')[1]
        check('value="set_initial_password"' in page and 'value="setup_device"' in page, 'first setup offers both methods')
        check(re.search(r'id="choose-password"[^>]*checked', page), 'password is the default')
        a.post({'login_action': 'set_initial_password', 'setup_token': (site / 'setup-token/setup-token.txt').read_text().strip(), 'new_password': password})
        check(a.signed_in(), 'password setup signs in')
        key_hash = 'sha256:' + secrets.token_hex(32)
        php(site, f'$s=loadSettings();$s["mcp_api_key"]="{key_hash}";saveSettings($s);')

        _, result = a.ajax({'save_action': 'switch_to_device', 'current_password': 'wrong-password', 'device_name': 'A'})
        check(not result['success'] and settings(site)['password_hash'], 'wrong password does not switch')
        _, result = a.ajax({'save_action': 'switch_to_device', 'current_password': password})
        check(result['success'], 'the move starts: ' + result['message'])
        check(settings(site)['password_hash'], 'the password is kept during the move')
        days = (store(site)['migrate_until'] - time.time()) / 86400
        check(6.9 < days <= 7, 'the move lasts seven days')
        h = Client(port, 'www.example.test')
        h.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password})
        check(h.signed_in(), 'the password still signs in during the move')
        check(store(site)['enabled'] and len(store(site)['devices']) == 1, 'password sign-in keeps the move')
        page = h.request('/mikanBox/admin.php?view=site')[1]
        check('value="register_device"' in page and 'value="finish_migration"' not in page, 'unregistered browser: register only')
        _, result = h.ajax({'save_action': 'finish_migration'})
        check(not result['success'] and settings(site)['password_hash'], 'an unregistered browser cannot finish')
        _, result = h.ajax({'save_action': 'register_device'})
        check(result['success'] and len(store(site)['devices']) == 2, 'register with the password session')
        page = h.request('/mikanBox/admin.php?view=site')[1]
        check('value="finish_migration"' not in page and 'value="cancel_migration"' in page and 'value="device_code_create"' not in page, 'an added device: list only')
        for action in ('finish_migration', 'cancel_migration'):
            _, result = h.ajax({'save_action': action})
            check(not result['success'] and settings(site)['password_hash'] and len(store(site)['devices']) == 2, f'an added device cannot {action}')
        check('value="finish_migration"' in a.request('/mikanBox/admin.php?view=site')[1], 'the first device can finish')
        # Past its 3 days an added device still cannot stop the device that started the move.
        first = next(i for i, d in store(site)['devices'].items() if d['via'] == 'setup')
        php(site, 'mikanBoxDeviceUpdate(function(&$s){foreach($s["devices"] as &$d) if($d["via"]==="password") $d["created_at"]-=4*86400;});')
        _, result = h.ajax({'save_action': 'device_revoke', 'device_id': first})
        check(not result['success'] and first in store(site)['devices'], 'the starting device cannot be stopped by others')
        _, result = h.ajax({'save_action': 'cancel_migration', 'current_password': 'wrong-password'})
        check(not result['success'] and len(store(site)['devices']) == 2, 'cancel from another device needs the right password')
        before = settings(site)['password_hash']
        h.ajax({'save_action': 'save_settings', 'current_password': password, 'new_password': password2})
        check(settings(site)['password_hash'] == before, 'no password change during the move')
        h.cookies = {k: v for k, v in h.cookies.items() if k.startswith('mikanBoxDevice')}
        check(h.signed_in(), 'a registered browser signs in by its cookie during the move')
        _, result = a.ajax({'save_action': 'device_revoke', 'device_id': next(i for i, d in store(site)['devices'].items() if d['via'] == 'password')})
        check(result['success'] and not h.signed_in(), 'a stopped device is out during the move')
        _, result = a.ajax({'save_action': 'finish_migration'})
        check(result['success'], 'finish early: ' + result['message'])
        check(settings(site)['password_hash'] == '' and store(site)['migrate_until'] == 0, 'password removed on finishing')
        check(settings(site)['mcp_api_key'] == key_hash, 'MCP key kept by switching')
        check(a.signed_in(), 'the switching browser stays signed in')
        a.cookies = {k: v for k, v in a.cookies.items() if k.startswith('mikanBoxDevice')}
        check(a.signed_in(), 'the device cookie alone signs in after the session is gone')
        check(not b.signed_in(), 'another browser is out')
        page = b.request('/mikanBox/admin.php')[1]
        check('value="claim"' in page and 'value="login"' not in page and 'value="set_initial_password"' not in page, 'device sign-in screen only')
        b.post({'login_action': 'login', 'password': password})
        check(not b.signed_in(), 'the old password no longer works')
        b.post({'login_action': 'set_initial_password', 'setup_token': token_file(site), 'new_password': password})
        check(not b.signed_in() and settings(site)['password_hash'] == '', 'no new password while devices are in force')
        check(b.request('/mikanBox/admin.php', {'ajax_request': '1', 'save_action': 'save_memo'})[0] == 401, 'ajax without a device is 401')
        check(a.request('/mikanBox/visual.php')[0] != 302, 'visual editor accepts a device sign-in')
        check(a.request('/mikanBox/admin.php', {'save_action': 'save_memo', 'memo': 'device memo', 'csrf_token': a.csrf('/mikanBox/admin.php?view=site'), 'ajax_request': '1'})[0] == 200, 'save works')
        check(settings(site)['memo'] == 'device memo' and settings(site).get('password_hash', '') == '', 'memo saved without a password')
        check('token_hash' not in (site / 'mikanData/settings.json').read_text(), 'tokens stay out of settings')

        # Add a second browser with a one-time code.
        _, result = a.ajax({'save_action': 'device_code_create'})
        check(result['success'], 'code issued')
        code = re.search(r'issued-code-value">([0-9A-Z]{5}-[0-9A-Z]{5})<', a.request('/mikanBox/admin.php?view=site')[1]).group(1)
        b.post({'login_action': 'claim', 'code': '00000-00000', 'device_name': 'Browser B'})
        check(not b.signed_in(), 'wrong code rejected')
        b.post({'login_action': 'claim', 'code': code.lower(), 'device_name': 'Browser B'})
        check(b.signed_in(), 'code registers the browser')
        c.post({'login_action': 'claim', 'code': code, 'device_name': 'Browser C'})
        check(not c.signed_in(), 'a code works once')
        ids = {d['name']: i for i, d in store(site)['devices'].items()}
        auto_name = next(n for n in ids if n != 'Browser B')
        check(auto_name, 'the switching browser is named automatically')
        check('Browser B' in a.request('/mikanBox/admin.php?view=pages')[1], 'the owner is told about the new device')

        # A fresh code device cannot lock the owner out.
        _, result = b.ajax({'save_action': 'device_revoke', 'device_id': ids[auto_name]})
        check(not result['success'] and a.signed_in(), 'probation: cannot stop others')
        _, result = b.ajax({'save_action': 'switch_to_password', 'new_password': password2})
        check(not result['success'] and settings(site)['password_hash'] == '', 'probation: cannot switch to a password')
        _, result = a.ajax({'save_action': 'device_revoke', 'device_id': ids['Browser B']})
        check(result['success'] and not b.signed_in(), 'stopped device is out at once')

        # Recovery with a new setup token; a token works once; MCP keys go.
        token = token_file(site)
        b.post({'login_action': 'recover', 'setup_token': token, 'device_name': 'Recovered'})
        check(b.signed_in() and not a.signed_in(), 'recovery replaces every device')
        check(not settings(site)['mcp_api_key'], 'recovery retires MCP keys')
        (site / 'setup-token/setup-token.txt').write_text(token + '\n')
        c.post({'login_action': 'recover', 'setup_token': token, 'device_name': 'Again'}) if 'value="recover"' in c.request('/mikanBox/admin.php')[1] else None
        check(not c.signed_in() and b.signed_in(), 'a used token does not work again')

        # Back to a password.
        php(site, f'$s=loadSettings();$s["mcp_api_key"]="{key_hash}";saveSettings($s);')
        _, result = b.ajax({'save_action': 'switch_to_password', 'new_password': 'short'})
        check(not result['success'], 'short password refused')
        _, result = b.ajax({'save_action': 'switch_to_password', 'new_password': password2})
        check(result['success'] and settings(site)['password_hash'], 'switched back: ' + result['message'])
        check(settings(site)['mcp_api_key'] == key_hash, 'MCP key kept')
        check(b.signed_in(), 'still signed in after switching back')
        check(store(site)['devices'] == [] and not store(site)['enabled'], 'devices removed')
        c.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password2})
        check(c.signed_in(), 'password sign-in works again')

        # A password-mode settings.json copied over a device-mode site wins.
        copied = (site / 'mikanData/settings.json').read_text()
        _, result = c.ajax({'save_action': 'switch_to_device', 'current_password': password2})
        check(result['success'], 'switch again')
        _, result = c.ajax({'save_action': 'finish_migration'})
        check(result['success'], 'finish again')
        (site / 'mikanData/settings.json').write_text(copied)
        d = Client(port, 'www.example.test')
        d.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password2})
        check(d.signed_in(), 'password in settings.json wins')
        check(store(site)['devices'] == [], 'the old device list is dropped at password sign-in')

        # An unreadable device list fails closed.
        # Cancel from a browser that never registered, proving the password (starting device lost).
        d.ajax({'save_action': 'switch_to_device', 'current_password': password2})
        j = Client(port, 'www.example.test')
        j.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password2})
        _, result = j.ajax({'save_action': 'cancel_migration', 'current_password': password2})
        check(result['success'] and store(site)['devices'] == [] and settings(site)['password_hash'], 'cancel with the password')

        # Cancel a move: password only again.
        _, result = d.ajax({'save_action': 'switch_to_device', 'current_password': password2})
        _, result = d.ajax({'save_action': 'cancel_migration'})
        check(result['success'] and store(site)['devices'] == [] and not store(site)['enabled'], 'cancel drops the devices')
        check(d.signed_in() and settings(site)['password_hash'], 'cancel keeps the password')

        def expire():
            path = site / 'mikanData/security/devices.json.php'
            text = path.read_text()
            path.write_text(re.sub(r'"migrate_until":\d+', f'"migrate_until":{int(time.time()) - 1}', text))

        # Deadline with no working device: the password stays.
        d.ajax({'save_action': 'switch_to_device', 'current_password': password2})
        only = next(iter(store(site)['devices']))
        d.cookies = {k: v for k, v in d.cookies.items() if not k.startswith('mikanBoxDevice')}
        php(site, f'mikanBoxDeviceUpdate(function(&$s){{$s["devices"]=[];}});')
        expire()
        d.request('/mikanBox/admin.php')
        check(settings(site)['password_hash'] and not store(site)['enabled'], 'no device at the deadline: password kept')

        # Deadline: the password goes by itself.
        d = Client(port, 'www.example.test')
        d.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password2})
        d.ajax({'save_action': 'switch_to_device', 'current_password': password2})
        expire()
        i = Client(port, 'www.example.test')
        i.request('/mikanBox/admin.php', {'login_action': 'login', 'password': password2})
        check(not i.signed_in() and settings(site)['password_hash'] == '', 'past the deadline the password is removed')
        check(d.signed_in() and store(site)['migrate_until'] == 0, 'the registered browser stays')

        (site / 'mikanData/security/devices.json.php').write_text('broken')
        check(not d.signed_in(), 'broken store: signed out')
        page = d.request('/mikanBox/admin.php')[1]
        check('value="set_initial_password"' not in page and 'value="setup_device"' not in page, 'broken store: no first setup')

        # ---- A server, device sign-in chosen at first setup ----
        site, port, proc, log = serve(root, 'fresh')
        procs.append((proc, log))
        e, f = Client(port, 'www.example.test'), Client(port, 'www.example.test')
        token = token_file(site)
        e.post({'login_action': 'setup_device', 'setup_token': 'x' * 30, 'device_name': 'E'})
        check(not e.signed_in(), 'wrong token rejected')
        e.post({'login_action': 'setup_device', 'setup_token': token, 'device_name': 'E'})
        check(e.signed_in(), 'device chosen at first setup')
        check(settings(site)['site_name'] == '🍊mikanBox flat' and not settings(site).get('password_hash'), 'defaults written without a password')
        check((site / '.htaccess').is_file(), '.htaccess created')
        check(token not in (site / 'setup-token/setup-token.txt').read_text(), 'token spent')
        check(not f.signed_in(), 'others are out')

        # ---- This computer itself: no token ----
        site, port, proc, log = serve(root, 'local')
        procs.append((proc, log))
        g = Client(port, f'localhost:{port}')
        g.post({'login_action': 'setup_device', 'device_name': ''})
        check(g.signed_in(), 'local first setup needs no token or name')
        for name in ('server', 'fresh', 'local'):
            text = (root / f'{name}.log').read_text()
            check(not re.search(r'PHP (Warning|Fatal|Notice|Deprecated)', text), f'{name}: PHP errors\n' + text[-2000:])
    finally:
        for proc, log in procs:
            proc.terminate()
            proc.wait()
            log.close()

print(f'flat device sign-in: {checks} checks passed')
