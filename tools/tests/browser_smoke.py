"""Optional rendering checks for http-smoke.py. Runs only on its temporary loopback site."""
from urllib.parse import parse_qs, urlencode, urlsplit


def browser_smoke(origin, mount, password, headings, chromium):
    from playwright.sync_api import sync_playwright  # Optional developer tool, not a site dependency.

    locales = ('en', 'zh', 'zh-hant', 'ja', 'ko', 'ms')
    base = origin + mount
    with sync_playwright() as driver:
        browser = driver.chromium.launch(executable_path=chromium, args=['--disable-background-networking'])
        try:
            for width in (320, 768, 1440):
                context = browser.new_context(
                    java_script_enabled=False, reduced_motion='reduce', has_touch=(width == 320),
                    viewport={'width': width, 'height': 900},
                    user_agent='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                )
                context.route('**/*', lambda r: r.continue_() if r.request.url.startswith(origin + '/') else r.abort())
                page = context.new_page()
                styles = []
                page.on('response', lambda r: styles.append((r.url, r.status, r.headers.get('content-type', '')))
                        if r.request.resource_type == 'stylesheet' else None)
                count = 0

                def visit(path):
                    nonlocal count
                    res = page.goto(base + '/' + path, wait_until='load', timeout=12000)
                    if res is None or res.status != 200:
                        raise AssertionError(f'{path}: expected an HTTP 200')
                    # Measure the document, not wide tables inside their own scroll containers.
                    available, actual = page.evaluate('''() => [
                        document.documentElement.clientWidth, document.documentElement.scrollWidth
                    ]''')
                    if actual > available + 1:
                        raise AssertionError(f'{mount}/{path}: {actual}px document in a {available}px viewport')
                    count += 1

                for lang in locales:
                    prefix = '' if lang == 'en' else lang + '/'
                    for route in ('index.php', 'domains.php', 'doc.php', 'whois.php', 'language.php'):
                        visit(prefix + route)
                    if headings[lang]['langpicker.title'] not in page.locator('body').inner_text():
                        raise AssertionError(f'{lang}: missing chooser heading')
                if context.cookies():
                    raise AssertionError('Reading the public pages created a cookie')

                filters = {'from': 'domains.php', 'q': 'smoke', 'page': '1', 'token': 'must-not-travel'}
                visit('ja/language.php?' + urlencode(filters))
                page.locator('.language-list a[hreflang="ko"]').click()
                dest = urlsplit(page.url)
                if dest.path != mount + '/ko/domains.php' or parse_qs(dest.query) != {'q': ['smoke'], 'page': ['1']}:
                    raise AssertionError('Switching language lost the search or forwarded a private parameter')

                visit('ko/account/login.php')
                form = page.locator('form:has(input[name=password])')
                form.locator('input[name=login]').fill('reader@example.invalid')
                form.locator('input[name=password]').fill(password)
                form.locator('[type=submit]').first.click()
                if urlsplit(page.url).path != mount + '/ko/account/index.php':
                    raise AssertionError('No-script login lost its language')
                for lang in ('en', 'ja', 'ko', 'ms'):
                    prefix = '' if lang == 'en' else lang + '/'
                    visit(prefix + 'account/redeem.php')
                    if headings[lang]['redeem.title'] not in page.locator('body').inner_text():
                        raise AssertionError(f'{lang}: untranslated redemption heading')
                for path in ('ko/account/domains.php', 'ko/account/manage.php?id=1',
                             'ko/account/nameservers.php?id=1', 'ko/account/new-domain.php'):
                    visit(path)
                broken = [urlsplit(url).path for url, status, mime in styles if status != 200 or 'text/css' not in mime]
                if broken:
                    raise AssertionError(f'Missing stylesheets or HTML returned for CSS: {broken}')
                print(f'Chromium, scripts off: {mount or "/"} at {width}px, {count} pages passed.')
                context.close()
        finally:
            browser.close()
