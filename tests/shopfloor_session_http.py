"""Regression tests for shared terminals on a disposable PHP 7.0.33 installation."""
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

source = Path(__file__).resolve().parents[1]
php = shutil.which(os.environ.get('PHP70_BIN', 'php'))
assert subprocess.check_output([php, '-r', 'echo PHP_VERSION;']) == b'7.0.33'


def token(body, name='_token'):
    return re.search('name="' + name + '" value="([^"]+)"', body).group(1)


with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    files = subprocess.check_output(['git', 'ls-files', '-z'], cwd=source).decode()
    for name in filter(None, files.split('\0')):
        if name.startswith(('storage/', 'vendor/', 'work/')) or name.endswith(('.sqlite', '.mdb')):
            continue
        (root/name).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source/name, root/name)
    (root/'vendor').symlink_to(source/'vendor', target_is_directory=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        address = '127.0.0.1:' + str(sock.getsockname()[1])
    env = dict(os.environ, APP_ENV='development', GESTISSER_DB_PATH=str(root/'database.sqlite'))
    cookies = http.cookiejar.CookieJar()
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))

    def request(path, data=None, expected=200):
        encoded = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            response = client.open('http://' + address + '/' + path, encoded, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode()
        assert response.status == expected and 'Erro interno (500)' not in body, (path, response.status)
        return body

    with (root/'server.log').open('w') as log:
        server = subprocess.Popen([php, '-d', 'session.save_path='+tmp, '-S', address],
                                  env=env, cwd=root, stdout=log, stderr=log)
        try:
            for attempt in range(50):
                try:
                    setup = request('install.php')
                    break
                except urllib.error.URLError:
                    if attempt == 49:
                        raise
                    time.sleep(.1)
            password = secrets.token_hex(18)
            email = 'session@example.invalid'
            request('install.php', dict(action='new', environment='development', name='Admin',
                                        email=email, password=password, csrf=token(setup, 'csrf')))
            initial = token(request('login.php'))
            request('login.php', dict(action='login_password', email=email, password=password, _token=initial))
            db = sqlite3.connect(root/'database.sqlite')
            db.execute("INSERT INTO users(name,email,password,pin_only_login,pin_code,is_admin,access_profile) "
                       "VALUES('Operator','operator@example.invalid','unused',1,'654321',0,'Utilizador')")
            center = db.execute("INSERT INTO erp_work_centers(code,name) VALUES('CT','Posto')").lastrowid
            reason = db.execute("INSERT INTO shopfloor_break_reasons(code,label) VALUES('BRK','Teste')").lastrowid
            db.commit()
            page = request('shopfloor.php')
            first = token(page)
            assert first != initial
            for form in re.findall(r'<form method="post".*?</form>', page, re.S):
                assert token(form) == first
            print('PASS: authenticated forms use the new session token')
            clock = dict(action='clock_entry', entry_type='entrada')
            for invalid in [{}, {'_token': ''}, {'_token[]': first}, {'_token': initial}]:
                request('shopfloor.php', dict(clock, **invalid), 419)
            assert db.execute('SELECT COUNT(*) FROM shopfloor_time_entries').fetchone()[0] == 0
            print('PASS: missing, empty, malformed and stale tokens cannot clock in')
            request('shopfloor.php', dict(action='select_work_center', work_center_id=center, _token=first))
            request('shopfloor.php', dict(action='ack_of_document', document_id=999, _token=first))
            assert not db.execute('SELECT * FROM erp_production_order_document_acknowledgements').fetchall()
            request('shopfloor.php', dict(action='submit_vacation', start_date='2026-02-31', end_date='2026-99-99', _token=first))
            assert not db.execute('SELECT * FROM shopfloor_vacation_requests').fetchall()
            print('PASS: removed document and invalid dates cause no writes or 500')
            request('shopfloor.php', dict(clock, _token=first))
            request('shopfloor.php', dict(action='start_break', break_reason_id=reason, _token=first))
            keypad = request('logout.php?next=pin')
            request('login.php?mode=pin', dict(action='login_pin', pin_entry=1, pin='654321', _token=token(keypad)))
            second = token(request('shopfloor.php'))
            assert first != second
            request('shopfloor.php', dict(clock, _token=first), 419)
            request('shopfloor.php', dict(action='stop_break', _token=first), 419)
            assert db.execute('SELECT COUNT(*) FROM shopfloor_break_entries WHERE ended_at IS NULL').fetchone()[0] == 1
            assert db.execute('SELECT COUNT(*) FROM shopfloor_time_entries').fetchone()[0] == 1
            assert 'presence' in json.loads(request('shopfloor_daily_indicators.php'))
            print('PASS: previous operator cannot affect the new session and PIN indicators return JSON')
            db.execute("CREATE TRIGGER reject_audit BEFORE INSERT ON csrf_failures BEGIN SELECT RAISE(ABORT,'audit unavailable'); END")
            db.commit()
            request('shopfloor.php', dict(clock, _token='wrong'), 419)
            assert db.execute('SELECT COUNT(*) FROM shopfloor_time_entries').fetchone()[0] == 1
            print('PASS: failed CSRF audit write still rejects the action with 419')
            cookies.clear()
            assert 'name="email"' in request('shopfloor.php', dict(clock, _token=second))
            assert db.execute('SELECT COUNT(*) FROM shopfloor_time_entries').fetchone()[0] == 1
            request('login.php?mode=pin', dict(action='login_pin', pin_entry=1, pin='654321', _token=second), 419)
            assert db.execute('PRAGMA integrity_check').fetchone()[0] == 'ok'
            print('PASS: expired session does not replay a form and database integrity passes')
            db.close()
        finally:
            server.terminate()
            server.wait()
