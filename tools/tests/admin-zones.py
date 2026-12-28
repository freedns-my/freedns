#!/usr/bin/env python3
"""Stock/optional zone settings via the real admin HTTP/CSRF flow, in a fresh standalone loopback DB.

Use only a disposable, initially empty installation of schema.sql. The test adds optional columns
to that fixture only. It copies tracked site files and never reads a working site's inc/config.php.
"""
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request


class Form(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.inputs = {}
        self.feed(body)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'input' and attrs.get('name'):
            self.inputs.setdefault(attrs['name'], []).append(attrs)

    def value(self, name):
        return self.inputs[name][0]['value']


def main():
    root = Path(__file__).resolve().parents[2]
    db = os.environ.get('FD_TEST_DB', '')
    port = os.environ.get('FD_TEST_PORT', '')
    if (not re.fullmatch(r'(?:fd_test_|fd_astra_|freedns_test_)[a-z0-9_]+', db)
            or os.environ.get('FD_TEST_HOST') != '127.0.0.1'
            or not port.isdigit() or not 0 < int(port) < 65536):
        raise SystemExit('Requires an empty loopback test DB and FD_TEST_DB/HOST/PORT/DB_USER/DB_PASS.')
    php = os.environ.get('FD_TEST_PHP', 'php')
    pw = secrets.token_urlsafe(24)
    def sql(code):
        connection = """$db=new PDO('mysql:host=127.0.0.1;port='.getenv('FD_TEST_PORT').';dbname='.getenv('FD_TEST_DB').';charset=utf8mb4',
        getenv('FD_TEST_DB_USER'),getenv('FD_TEST_DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"""
        return subprocess.check_output([php, '-r', connection + code], cwd=root, text=True,
                                       env=dict(os.environ, FD_FIXTURE_PASSWORD=pw)).strip()
    sql("""
        foreach (['admins','users','domains','zones','settings','audit_log'] as $table) {
            if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                fwrite(STDERR, 'Refused a populated fixture DB.'); exit(2);
            }
        }
        $cols=$db->query('SHOW COLUMNS FROM zones')->fetchAll(PDO::FETCH_COLUMN);
        if(in_array('third_party',$cols,true)||in_array('dns_frozen',$cols,true)) {
            fwrite(STDERR, 'Start with stock schema.sql, without the two optional zone columns.'); exit(2);
        }
        $db->prepare("INSERT INTO admins (username,password_hash,is_owner,created_at) VALUES ('fixture-owner',?,1,NOW())")
            ->execute([password_hash(getenv('FD_FIXTURE_PASSWORD'), PASSWORD_DEFAULT)]);
    """)
    count = 0
    def check(condition, label):
        nonlocal count
        if not condition:
            raise AssertionError(label)
        count += 1

    with tempfile.TemporaryDirectory(prefix='freedns-zone-test-') as tmp:
        temp = Path(tmp)
        site = temp/'registry'
        for rel in subprocess.check_output(['git', 'ls-files', '-z'], cwd=root).decode().split('\0'):
            if not rel or rel.startswith(('.', 'storage/', 'uploads/', 'tools/')) or rel == 'inc/config.php':
                continue
            src = root / rel
            if src.is_file() and not src.is_symlink():
                dest = site / rel
                dest.parent.mkdir(exist_ok=True, parents=True)
                shutil.copyfile(src, dest)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            webport = sock.getsockname()[1]
        base = f'http://127.0.0.1:{webport}/registry/'
        (site/'inc/config.php').write_text("""<?php return [
        'db'=>['host'=>'127.0.0.1','port'=>(int)getenv('FD_TEST_PORT'),'name'=>getenv('FD_TEST_DB'),'user'=>getenv('FD_TEST_DB_USER'),'pass'=>getenv('FD_TEST_DB_PASS')],
        'site'=>['base_url'=>getenv('FD_ZONE_BASE'),'timezone'=>'UTC','session_name'=>'fdzonefixture'],
        'security'=>['cookie_secure'=>false]];""")
        (temp/'sessions').mkdir()
        args = [php, '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0',
                '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client',
                '-d', 'session.save_path='+str(temp/'sessions'), '-S', f'127.0.0.1:{webport}', '-t', str(temp)]
        class LocalOnly(HTTPRedirectHandler):
            def redirect_request(self, req, fp, code, msg, hdrs, newurl):
                if not newurl.startswith(base):
                    raise AssertionError('Refused redirect outside the disposable installation')
                return super().redirect_request(req, fp, code, msg, hdrs, newurl)
        opener = build_opener(ProxyHandler({}), LocalOnly(), HTTPCookieProcessor(http.cookiejar.CookieJar()))
        def visit(rel, data=None):
            request = Request(base+'admin/'+rel, data=None if data is None else urlencode(data).encode())
            with opener.open(request, timeout=6) as res:
                return res.geturl(), res.read().decode()
        with (temp/'php.log').open('wb') as log, subprocess.Popen(
                args, env=dict(os.environ, FD_ZONE_BASE=base.rstrip('/')), stdout=log, stderr=log) as server:
            try:
                for _ in range(140):
                    if server.poll() is not None:
                        raise RuntimeError('Local server failed to start')
                    try:
                        with socket.create_connection(('127.0.0.1', webport), timeout=.2):
                            break
                    except OSError:
                        time.sleep(.025)
                _, body = visit('login.php?lang=en')
                final, _ = visit('login.php?lang=en', {'csrf':Form(body).value('csrf'), 'username':'fixture-owner','password':pw})
                check(urlsplit(final).path == '/registry/admin/index.php', 'actual localized operator session')
                _, body = visit('zones.php?lang=en')
                fields = Form(body)
                token = fields.value('csrf')
                check(not ({'third_party','dns_frozen'} & fields.inputs.keys()), 'unsupported optional controls absent')
                check('DNS freeze is unavailable on this schema.' in body, 'optional status explained')
                form = dict(csrf=token, action='save', id='0', name='sample.example.test', title='Original',
                            title_zh='测试', description='Fixture', is_open='1', allow_subdomains='1', sort_order='3')
                visit('zones.php', form)
                row = lambda: json.loads(sql("echo json_encode($db->query(\"SELECT * FROM zones WHERE name='sample.example.test'\")->fetch(PDO::FETCH_ASSOC));"))
                r = row()
                check(r['title']=='Original' and int(r['sort_order'])==3, 'stock schema persisted exact fields')
                zid = int(r['id'])
                check(int(sql('echo $db->query("SELECT target_id FROM audit_log WHERE action=\'zone_added\'")->fetchColumn();'))==zid,'new-zone audit uses its real id')
                form.update(id=str(zid), title='Revised')
                _, body = visit('zones.php', form)
                check(row()['title']=='Revised' and 'Database not up to date' not in body, 'stock schema update')
                _, body = visit('zones.php', dict(form, title='Unapplied', offered_dns_frozen='1', dns_frozen='1'))
                check('requested optional setting is unavailable' in body and row()['title']=='Revised', 'unavailable option rejected atomically')
                sql("$db->exec('ALTER TABLE zones ADD COLUMN dns_frozen TINYINT(1) NOT NULL DEFAULT 0');")
                _, body = visit(f'zones.php?edit={zid}')
                fields = Form(body)
                check('dns_frozen' in fields.inputs and 'third_party' not in fields.inputs, 'independent migrated option')
                visit('zones.php', dict(form, offered_dns_frozen='1', dns_frozen='1'))
                check(int(row()['dns_frozen'])==1,'freeze setting persisted')
                visit('zones.php', dict(form, title='Older form'))
                check(int(row()['dns_frozen'])==1 and row()['title']=='Older form','unoffered stored flag preserved')
                sql("$db->exec('ALTER TABLE zones ADD COLUMN third_party TINYINT(1) NOT NULL DEFAULT 0');")
                _, body = visit(f'zones.php?edit={zid}')
                fields = Form(body)
                check({'third_party','dns_frozen','offered_third_party','offered_dns_frozen'} <= fields.inputs.keys(), 'both optional flags offered')
                form.update(offered_dns_frozen='1', offered_third_party='1', third_party='1')
                visit('zones.php', form)
                r = row()
                check(int(r['dns_frozen'])==0 and int(r['third_party'])==1,'unchecked switch clears only offered setting')
                assign = dict(form, max_domains_per_email='2000', dns_frozen='1')
                _, body = visit('zones.php', assign)
                fields = Form(body)
                check('checked' in fields.inputs['dns_frozen'][0] and int(row()['dns_frozen'])==0,'invalid field keeps checked value in draft but not DB')
                _, body = visit('zones.php', dict(csrf=token,action='delete',id=str(zid)))
                check('Confirm the zone removal' in body and bool(row()), 'no removal by an unconfirmed form')
                visit('zones.php', dict(form,title='Excluded',id=str(zid+100)))
                check(row()['title']=='Revised' and int(sql("echo $db->query('SELECT COUNT(*) FROM zones')->fetchColumn();"))==1,
                      'a disappeared edit target cannot be silently recreated')
            finally:
                server.terminate()
                server.wait(timeout=5)
    print(f'Zone editor HTTP/database checks: {count} passed; local fixture only.')


if __name__ == '__main__':
    main()
