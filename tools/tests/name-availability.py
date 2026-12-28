#!/usr/bin/env python3
"""HTTP smoke test with PHP CLI, mysql client, and a freshly installed loopback test DB.
See FD_TEST_HOST/PORT/DB/DB_USER/DB_PASS and optional FD_TEST_PHP. No provider traffic."""
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
db = os.environ.get('FD_TEST_DB', '')
if not re.fullmatch(r'fd_(?:test|astra)_[a-z0-9_]+', db) or os.environ.get('FD_TEST_HOST') != '127.0.0.1':
    raise SystemExit('Use an empty, disposable fd_test_* (or fd_astra_*) database on 127.0.0.1.')
env = {**os.environ, 'MYSQL_PWD': os.environ.get('FD_TEST_DB_PASS', '')}
def sql(statement):
    args = ['mysql', '--protocol=TCP', '-h127.0.0.1', '-P', env['FD_TEST_PORT'], '-u', env['FD_TEST_DB_USER'], '-BN', db]
    return subprocess.check_output(args, input=statement, text=True, env=env).strip()

if sql('SELECT (SELECT COUNT(*) FROM zones)+(SELECT COUNT(*) FROM domains)+(SELECT COUNT(*) FROM users)+(SELECT COUNT(*) FROM settings)') != '0':
    raise SystemExit('This fixture expects only the empty schema.sql tables.')
zone, label = 'fixture.test', 'sundial'
name = f'{label}.{zone}'
sql("INSERT INTO settings(setting_key,setting_value) VALUES('cf_enabled','1')")
sql(f"INSERT INTO zones(name,provider,is_open,cf_zone_id,cf_token,created_at,updated_at) VALUES ('{zone}','cloudflare',1,'fixture','fixture',NOW(),NOW())")
sql("""INSERT INTO users(username,username_lower,email,email_lower,password_hash,status,created_at)
       VALUES('viewer','viewer','viewer@example.test','viewer@example.test','!','active',NOW())""")
def cache(fact):
    key = 'namecheck2:' + hashlib.sha256(('cloudflare:' + name).encode()).hexdigest()
    sql(f"INSERT INTO whois_cache(domain,source,payload,fetched_at) VALUES('{key}','namecheck','{fact}',NOW()) "
        "ON DUPLICATE KEY UPDATE payload=VALUES(payload), fetched_at=NOW()")

with tempfile.TemporaryDirectory(prefix='fd-availability-') as directory:
    temp = Path(directory)
    # Fresh server config, no access to development/production credentials.
    shutil.copytree(ROOT/'inc', temp/'inc', ignore=shutil.ignore_patterns('config.php', 'config.*.php', '.env*', '*.log'))
    (temp/'ajax').mkdir()
    shutil.copy(ROOT/'ajax/check-name.php', temp/'ajax/check-name.php')
    (temp/'inc/config.php').write_text("""<?php return ['db'=>['host'=>'127.0.0.1','port'=>getenv('FD_TEST_PORT'),
        'name'=>getenv('FD_TEST_DB'),'user'=>getenv('FD_TEST_DB_USER'),'pass'=>getenv('FD_TEST_DB_PASS')],
        'site'=>['base_url'=>'','timezone'=>'UTC','session_name'=>'fixture']];""")
    session = secrets.token_hex(16)
    (temp / ('sess_' + session)).write_text('fd_user_id|i:1;')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    with (temp/'server.log').open('w') as log:
        server = subprocess.Popen([env.get('FD_TEST_PHP', 'php'), '-d', f'session.save_path={temp}',
            '-d', 'allow_url_fopen=0', '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,mail',
            '-S', f'127.0.0.1:{port}', '-t', directory], stdout=log, stderr=log, env=env)
        try:
            for attempt in range(100):
                try:
                    with socket.create_connection(('127.0.0.1', port), .2): break
                except OSError: time.sleep(.025)
            def read(locale, member=False, prefix=label):
                qs = urllib.parse.urlencode({'zone': zone, 'label': prefix, 'lang': locale})
                req = urllib.request.Request(f'http://127.0.0.1:{port}/ajax/check-name.php?{qs}',
                    headers={'Cookie': 'fixture=' + session} if member else {})
                with urllib.request.urlopen(req, timeout=5) as response:
                    assert response.status == 200 and 'no-store' in response.headers['Cache-Control']
                    return json.load(response)
            cache('yes')
            messages = set()
            for lang in ['en','zh','zh-hant','ja','ko','ms']:
                guest, member = read(lang), read(lang, True)
                assert guest['available'] is True and guest['lang'] == lang and member['lang'] == lang
                base = '/' + (lang+'/' if lang != 'en' else '')
                assert guest['register_url'].endswith(base+'account/register.php')
                assert member['register_url'].endswith(base+'account/new-domain.php?zone='+zone+'&label='+label)
                assert guest['whois_url'].endswith(base+'whois.php?domain='+name)
                messages.add(guest['detail'])
            assert len(messages) == 6
            cache('no')
            assert read('ja')['available'] is False and read('ms')['via'] == 'provider'
            cache('unknown')
            assert read('ko')['available'] is None
            cache('yes')
            sql("UPDATE zones SET is_open=0")
            paused = read('zh-hant')
            assert paused['available'] is None and paused['register_url'] == ''
            sql("UPDATE zones SET is_open=1")
            sql("INSERT INTO domains(name,label,zone,registrant_name,registrant_email,request_code,status,created_at,updated_at) "
                f"VALUES('{name}','{label}','{zone}','Fixture','holder@example.test','fixture-private-code','pending',NOW(),NOW())")
            sql("INSERT INTO records(domain_id,sub,type,value,created_at,updated_at) VALUES(1,'','A','192.0.2.1',NOW(),NOW())")
            for status in ['pending','suspended','active']:
                sql(f"UPDATE domains SET status='{status}' WHERE id=1")
                answer = read('ms')
                assert answer['available'] is False and answer['via'] == 'freedns'
                if status == 'active':
                    assert answer['whois']['records'] == 1 and answer['whois']['types'] == ['A']
                else:
                    assert answer['whois'] is None
                assert 'holder@example.test' not in str(answer) and 'fixture-private-code' not in str(answer)
            assert read('ko', prefix='a'*64)['ok'] is False
            print('All six locales and guest/member links; fresh gates and reservations override cached provider hints. No external services used.')
        finally:
            server.terminate()
            server.wait(timeout=5)
