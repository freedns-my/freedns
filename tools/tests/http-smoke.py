#!/usr/bin/env python3
"""Offline smoke test: clean loopback DB from schema.sql; working site and config live only in a temporary directory."""
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from html.parser import HTMLParser
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request

ROOT = Path(__file__).resolve().parents[2]
LOCALES = ('en', 'zh', 'zh-hant', 'ja', 'ko', 'ms')
PHP = os.environ.get('FD_TEST_PHP', 'php')


class Document(HTMLParser):
    def __init__(self, data):
        super().__init__()
        self.nodes = []
        self.feed(data)

    def handle_starttag(self, tag, attributes):
        self.nodes.append((tag, dict(attributes)))

    def attrs(self, tag):
        return [a for t, a in self.nodes if t == tag]


class LocalRedirects(HTTPRedirectHandler):
    def __init__(self, origin):
        self.origin = origin

    def redirect_request(self, req, fp, code, msg, hdrs, newurl):
        if not newurl.startswith(self.origin + '/'):
            raise RuntimeError('Test refused a redirect outside its loopback server')
        return super().redirect_request(req, fp, code, msg, hdrs, newurl)


def main():
    db = os.environ.get('FD_TEST_DB', '')
    port = os.environ.get('FD_TEST_PORT', '')
    if (not re.fullmatch(r'(?:fd_test_|fd_astra_|freedns_test_)[a-z0-9_]+', db)
            or os.environ.get('FD_TEST_HOST') != '127.0.0.1'
            or not port.isdigit() or not 0 < int(port) < 65536):
        sys.exit('Use a fresh loopback test database (see CONTRIBUTING.md); no site configuration is read.')
    labels = json.loads(subprocess.check_output([PHP, '-r', """
    $keys=['redeem.title','redeem.enter_first','langpicker.title'];
    foreach (['en','zh','zh-hant','ja','ko','ms'] as $locale) {
        $catalogue = require 'inc/lang/' . $locale . '.php';
        $out[$locale] = array_intersect_key($catalogue, array_flip($keys));
    }
    echo json_encode($out);
    """], cwd=ROOT))
    sql = r"""
    $dsn = 'mysql:host=127.0.0.1;port=' . getenv('FD_TEST_PORT') . ';dbname=' . getenv('FD_TEST_DB') . ';charset=utf8mb4';
    $db = new PDO($dsn, getenv('FD_TEST_DB_USER'), getenv('FD_TEST_DB_PASS'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach (['admins','users','zones','domains','settings'] as $table) {
        if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
            fwrite(STDERR, "Refusing a populated database; initialize an empty one with schema.sql.\n");
            exit(2);
        }
    }
    $db->beginTransaction();
    $hash = password_hash(getenv('FD_SMOKE_PASSWORD'), PASSWORD_DEFAULT);
    $db->prepare("INSERT INTO admins (username,password_hash,is_owner,created_at) VALUES ('fixture-admin',?,1,NOW())")
        ->execute([$hash]);
    $db->prepare("INSERT INTO users (username,username_lower,email,email_lower,password_hash,status,created_at)
        VALUES ('fixture-user','fixture-user','reader@example.invalid','reader@example.invalid',?,'active',NOW())")
        ->execute([$hash]);
    $db->exec("INSERT INTO zones (name,provider,created_at,updated_at) VALUES ('example.invalid',NULL,NOW(),NOW())");
    $db->exec("INSERT INTO domains (name,label,zone,status,request_code,registrant_name,registrant_email,created_at,updated_at)
        VALUES ('smoke.example.invalid','smoke','example.invalid','active','fixture-smoke-code','Fixture',
        'reader@example.invalid',NOW(),NOW())");
    $db->commit();
    """
    password = secrets.token_urlsafe(24)
    subprocess.run([PHP, '-r', sql], env=dict(os.environ, FD_SMOKE_PASSWORD=password), check=True)
    checks = 0

    def check(ok, msg):
        nonlocal checks
        checks += 1
        if not ok:
            raise AssertionError(msg)

    with tempfile.TemporaryDirectory(prefix='freedns-http-') as tmp:
        temp = Path(tmp)
        # Do not copy runtime data, a working installation's config, ignored credentials or test fixtures.
        app = temp / 'site'
        app.mkdir()
        for file in subprocess.check_output(['git', 'ls-files', '-z'], cwd=ROOT).decode().split('\0'):
            if not file or file.startswith(('.','tools/','storage/','uploads/')) or file == 'inc/config.php':
                continue
            src = ROOT / file
            if src.is_file() and not src.is_symlink():
                dst = app / file
                dst.parent.mkdir(exist_ok=True, parents=True)
                shutil.copyfile(src, dst)
        (app / 'inc/config.php').write_text("""<?php
return [
    'db' => ['host'=>'127.0.0.1','port'=>(int)getenv('FD_TEST_PORT'),'name'=>getenv('FD_TEST_DB'),
        'user'=>getenv('FD_TEST_DB_USER'),'pass'=>getenv('FD_TEST_DB_PASS'),'charset'=>'utf8mb4'],
    'site'=>['base_url'=>'','debug'=>false,'timezone'=>'UTC','session_name'=>'freednsfixture'],
    'security'=>['cookie_secure'=>false]
];""", encoding='utf-8')
        sessions = temp / 'sessions'
        sessions.mkdir()
        for mount in ('', '/registry'):
            docroot = app if not mount else temp / 'nested'
            if mount:
                docroot.mkdir()
                (docroot / 'registry').symlink_to(app, target_is_directory=True)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0))
                http_port = sock.getsockname()[1]
            origin = f'http://127.0.0.1:{http_port}'
            base = origin + mount
            # A future optional widget must not contact DNS, OAuth, mail or providers during a test.
            # PDO's connection to the designated loopback database is unaffected.
            offline_only = ','.join((
                'curl_init', 'curl_exec', 'curl_multi_init', 'curl_multi_exec', 'fsockopen', 'pfsockopen',
                'stream_socket_client', 'socket_connect', 'socket_sendto', 'dns_get_record', 'getmxrr',
                'dns_get_mx', 'checkdnsrr', 'dns_check_record', 'gethostbyname', 'gethostbynamel', 'gethostbyaddr',
                'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open',
            ))
            args = [PHP, '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0',
                    '-d', 'disable_functions=' + offline_only,
                    '-d', f'session.save_path={sessions}', '-S', f'127.0.0.1:{http_port}', '-t', str(docroot)]
            with open(temp / 'php.log', 'ab') as log, subprocess.Popen(args, stdout=log, stderr=log) as server:
                try:
                    for _ in range(150):
                        if server.poll() is not None:
                            raise RuntimeError('PHP server failed to start')
                        try:
                            with socket.create_connection(('127.0.0.1', http_port), timeout=.2):
                                break
                        except OSError:
                            time.sleep(.02)
                    def client():
                        return build_opener(ProxyHandler({}), LocalRedirects(origin), HTTPCookieProcessor(http.cookiejar.CookieJar()))

                    read = client()
                    def get(opener, path, post=None):
                        data = None if post is None else urlencode(post).encode()
                        with opener.open(Request(base + '/' + path, data=data), timeout=10) as res:
                            return res.geturl(), res.headers, res.read().decode('utf-8')

                    for lang in LOCALES:
                        prefix = '' if lang == 'en' else lang + '/'
                        for page in ('index.php','domains.php','doc.php','whois.php'):
                            route = prefix + page
                            _, headers, html = get(read, route)
                            doc = Document(html)
                            check(not headers.get_all('Set-Cookie'), f'{mount}/{route} set a cookie')
                            check(any(a.get('lang','').lower() == lang for a in doc.attrs('html')), f'{route}: HTML language')
                            targets = {a.get('hreflang'):a.get('href') for a in doc.attrs('link') if a.get('rel') == 'alternate'}
                            for code in LOCALES + ('x-default',):
                                lp = '' if code in ('en','x-default') else code + '/'
                                check(targets.get(code) == base + '/' + lp + page, f'{route}: {code} alternate')
                        filters = {'from':'domains.php','q':'smoke','page':'1','token':'discard-this-value'}
                        _, headers, html = get(read, prefix + 'language.php?' + urlencode(filters))
                        check(not headers.get_all('Set-Cookie'), f'{lang} chooser set a cookie')
                        check(labels[lang]['langpicker.title'] in html, f'{lang} chooser heading')
                        _, _, invalid = get(read, prefix + 'language.php?' + urlencode({'from':'account/reset.php','code':'unused'}))
                        check(all('/reset.php' not in a.get('href','') and 'code=' not in a.get('href','')
                                  for a in Document(invalid).attrs('a') if a.get('hreflang')), f'{lang} invalid return address')
                        # Only inspect chooser content; the footer may have other equivalent links.
                        catalog = Document(html)
                        links = [a for a in catalog.attrs('a') if a.get('hreflang') and '/domains.php?' in a.get('href','')]
                        for code in set(LOCALES) - {lang}:
                            matching = [urlsplit(a['href']) for a in links if a['hreflang'] == code]
                            check(any(parse_qs(u.query) == {'q':['smoke'],'page':['1']} for u in matching), f'{lang} => {code} filters')
                        check(not any('discard-this-value' in a.get('href','') for a in catalog.attrs('a')
                                      if a.get('hreflang')), f'{lang} chooser retained private query')
                    for login, account_field, account, target in [
                        ('ja/account/login.php','login','reader@example.invalid','ja/account/index.php'),
                        ('admin/login.php?lang=en','username','fixture-admin','admin/index.php'),
                        ('admin/login.php?lang=zh','username','fixture-admin','zh/admin/index.php')
                    ]:
                        session = client()
                        _, _, html = get(session, login)
                        form = Document(html)
                        token = next(a['value'] for a in form.attrs('input') if a.get('name') == 'csrf')
                        final, _, html = get(session, login, {'csrf':token,account_field:account,'password':password})
                        check(final == base + '/' + target, f'Expected signed-in landing {target}; got {urlsplit(final).path}')
                        check('name="password"' not in html, f'{target} returned the login form')
                        listing = target.replace('index.php', 'domains.php')
                        _, _, html = get(session, listing)
                        check('smoke.example.invalid' in html, f'{listing}: fixture domain missing')
                        if account_field == 'login':
                            for lang in LOCALES:
                                lp = '' if lang == 'en' else lang + '/'
                                route = lp + 'account/redeem.php'
                                _, _, body = get(session, route)
                                check(labels[lang]['redeem.title'] in body, f'{lang} redemption title')
                                inputs = Document(body).attrs('input')
                                csrf = next(a['value'] for a in inputs if a.get('name') == 'csrf')
                                _, _, body = get(session, route, {'csrf':csrf,'action':'redeem','code':''})
                                check(labels[lang]['redeem.enter_first'] in body, f'{lang} validation did not stay localized')
                    if os.environ.get('FD_TEST_CHROMIUM'):
                        from browser_smoke import browser_smoke
                        browser_smoke(origin, mount, password, labels, os.environ['FD_TEST_CHROMIUM'])
                    print(f'{mount or "/"}: anonymous pages, six-language chooser, member and admin sign-in passed')
                finally:
                    server.terminate()
                    server.wait(timeout=5)
    print(f'{checks} offline HTTP assertions passed; no live provider, DNS or mail configuration used.')


if __name__ == '__main__':
    main()
