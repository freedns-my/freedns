<?php
declare(strict_types=1);

/**
 * freedns.my - plain text HTML rendering.
 *
 * Every user visible string of the public pages comes from the language files through t();
 * the back office uses the same helpers with the English catalogue.
 */

function is_admin_area(): bool
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));

    return str_contains($script, '/admin/');
}

function nav_public(): array
{
    /* The front page menu, deliberately four entries: the registry asked for exactly this shape.
     * Everything else lives one click deeper - the console groups the per-holder pages, and the
     * domain page carries the request/WHOIS links in its own sub-bar. */
    return [
        url('index.php')        => t('nav.home'),
        url('domains.php')      => (function_exists('lang') && is_zh() ? '域名' : 'Domains'),
        url('abuse.php')        => (function_exists('lang') && is_zh() ? '举报' : 'Report'),
        url('account/index.php') => (function_exists('lang') && is_zh() ? '控制台' : 'Console'),
    ];
}

function nav_admin(): array
{
    // A reviewer only ever sees what it may use; everything else is hidden and answers 403.
    if (!is_owner()) {
        return [
            'index.php'   => 'Dashboard',
            'domains.php' => 'Domains',
        ];
    }

    // This array is the flat source of truth: nav_admin_groups() only says which group each key
    // belongs to, and a key that is not here is skipped no matter what the groups say. Adding a
    // page therefore means adding it HERE first.
    return [
        'index.php'            => 'Dashboard',
        'health.php'           => 'Health',
        'maintenance.php'      => 'Maintenance',
        'api-maintenance.php'  => 'API maintenance',
        'cron-key.php'         => 'Cron key',

        'domains.php'          => 'Domains',
        'stats.php'            => 'Registration charts',
        'home-stats.php'       => 'Home page counters',
        'demo-data.php'        => 'Demo names',
        'dnshe-bind.php'       => 'DNSHE name binding',
        'batch-requests.php'   => 'Name submissions',
        'email-names.php'      => 'Names by e-mail',
        'safety.php'           => 'Safety interstitial',
        'request-alerts.php'   => 'Registration alerts',
        'names-import.php'     => 'Import names',
        'zones.php'            => 'Zones',
        'reserved.php'         => 'Reserved',
        'nameservers.php'      => 'Name servers',
        'dns.php'              => 'DNS',
        'dns-providers.php'    => 'DNS providers (Spaceship, ANYNS)',
        'bulk.php'             => 'Bulk records',
        'verify.php'           => 'Published records',
        'limits.php'           => 'Rate limits',

        'users.php'            => 'Users',
        'merchants.php'        => 'Merchant accounts',
        'invites.php'          => 'Invite codes',
        'invite-send.php'      => 'Send an invitation',
        'verify-users.php'     => 'Unverified users',
        'emails.php'           => 'E-mail export',
        'admins.php'           => 'Administrators',
        'tickets.php'          => 'Tickets',
        'abuse.php'            => 'Abuse',
        'abuse-scan.php'       => 'Abuse scan',
        'blocklist.php'        => 'Blocklist',
        'chat.php'             => 'Chat',

        'mail.php'             => 'Mail',
        'mail-accounts.php'    => 'Sending mailboxes',

        'servers.php'          => 'Cloud servers',
        'holds.php'            => 'Holding page',

        'finance.php'          => 'About us and the money',
        'shop.php'             => 'STAR shop',
        'redeem-codes.php'     => 'Redeem codes',
        'messages.php'         => 'Site messages',
        'market.php'           => 'Market',
        'partners.php'         => 'Other registries',
        'reviews.php'          => 'Reviews',

        'openplatform.php'     => 'Open platform',
        'settings.php'         => 'Settings',
        'logs.php'             => 'Audit log',
        'export.php'           => 'Export',
        'ui-browser.php'       => 'Interface and browsers',

        'vcci.php'             => 'vc.ci sign-in',
        'cloudflare-login.php' => 'Cloudflare sign-in',
        'zerexa.php'           => 'Zerexa domains',
        'zerexa-login.php'     => 'Zerexa sign-in',
        'developers.php'       => 'Developer requests',
        'faq.php'              => 'FAQ',
        'faq-i18n.php'         => 'FAQ translations',

        'pr-comments.php'          => 'PR comments',
    ];
}

/**
 * The back-office menu, grouped so 47 entries do not read as one long line.
 *
 * nav_admin() stays the flat source of truth: this function only says which group each key
 * belongs to, and anything it does not mention is appended to "Other" at the end. That fallback
 * is deliberate - adding a page must never make it disappear from the menu because nobody
 * remembered to add it here too.
 */
function nav_admin_groups(): array
{
    $groups = [
        'Overview' => ['index.php', 'health.php', 'maintenance.php', 'api-maintenance.php', 'cron-key.php'],
        'Domains'  => ['domains.php', 'safety.php', 'request-alerts.php', 'email-names.php', 'names-import.php', 'batch-requests.php', 'dnshe-bind.php', 'stats.php', 'home-stats.php', 'demo-data.php', 'zones.php', 'reserved.php', 'nameservers.php', 'dns.php',
                       'bulk.php', 'verify.php', 'limits.php'],
        'People'   => ['users.php', 'merchants.php', 'verify-users.php', 'emails.php', 'invites.php', 'invite-send.php', 'blocklist.php', 'abuse-scan.php', 'admins.php', 'tickets.php', 'abuse.php', 'chat.php'],
        'Mail'     => ['mail.php', 'mail-accounts.php'],
        'Servers'  => ['servers.php', 'holds.php'],
        'Money'    => ['finance.php', 'shop.php', 'redeem-codes.php', 'market.php', 'partners.php', 'reviews.php'],
        'Platform' => ['openplatform.php', 'messages.php', 'settings.php', 'logs.php', 'export.php', 'ui-browser.php'],
        'Extras'   => ['dns-providers.php', 'vcci.php', 'cloudflare-login.php',
                       'zerexa.php', 'zerexa-login.php', 'developers.php', 'faq.php', 'faq-i18n.php'],
        'Community' => ['pr-comments.php'],
    ];

    $flat   = nav_admin();
    $byKey  = [];
    foreach ($flat as $href => $label) {
        $byKey[(string)$href] = (string)$label;
    }

    $out  = [];
    $used = [];
    foreach ($groups as $name => $keys) {
        $links = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $byKey)) {
                continue;                       // reviewer: the page is not in his menu at all
            }
            $links[$key] = $byKey[$key];
            $used[$key]  = true;
        }
        if ($links !== []) {
            $out[$name] = $links;
        }
    }

    $rest = [];
    foreach ($byKey as $key => $label) {
        if (empty($used[$key])) {
            $rest[$key] = $label;
        }
    }
    if ($rest !== []) {
        $out['Other'] = $rest;
    }

    return $out;
}

/** "Language: English · 中文" with the language in use shown as plain text. */
function language_switcher(): string
{
    $current = lang();

    /*
     * The line reads "English - 简体中文 - 其它語言": the two complete languages stay in it, the language in use is
     * shown in bold, and every other language lives behind one link to language.php, which lists them with how
     * far each translation has got. lang_switcher_html() (all six in one line) is kept for anything that still
     * wants the long form.
     */
    $others = function_exists('lang_line_html') ? lang_line_html()
        : (function_exists('lang_switcher_html') ? lang_switcher_html() : '');

    return '<span class="small">' . h(t('nav.lang_title')) . ': ' . $others . '</span>';
}

/**
 * The short navigation: home, the site map, and then the console and sign-out which render_nav() appends.
 * This is what a visitor sees by default - four links instead of eighteen.
 */
function nav_public_min(): array
{
    /* Same five entries as nav_public(): two menu styles, one shape. Kept as a separate function
     * because the renderer picks by nav_style() and other code may call either name. */
    return nav_public();
}

/**
 * Which navigation to show.
 *
 *   * a visitor who is not signed in always gets the short one - it is the default the registry asked for;
 *   * a signed-in holder may switch, and the choice is kept for the session.
 *
 * Nothing is written to the session for a visitor, so an ordinary page view still sets no cookie.
 */
function nav_style(): string
{
    $user = current_user();
    if ($user === null) {
        return 'new';
    }

    $wanted = strtolower(trim((string)($_GET['nav'] ?? '')));
    if (in_array($wanted, ['new', 'old'], true)) {
        $_SESSION['fd_nav_style'] = $wanted;

        return $wanted;
    }

    $kept = strtolower((string)($_SESSION['fd_nav_style'] ?? ''));

    return in_array($kept, ['new', 'old'], true) ? $kept : 'new';
}

function render_nav(): string
{
    $links = [];

    if (!empty($GLOBALS['FD_ADMIN_GATE_PROMPT'])) {        // Before the hidden entry is opened, not even the menu of the back office is shown.
        return '';
    }

    if (is_admin_area()) {
        $fdGroups = function_exists('nav_admin_groups') ? nav_admin_groups() : ['All' => nav_admin()];
        foreach ($fdGroups as $fdGroupName => $fdGroupLinks) {
        if (function_exists('is_zh') && is_zh() && function_exists('admin_group_zh')) { $fdGroupName = admin_group_zh($fdGroupName); }
            $fdGroupLinks2 = [];
            foreach ($fdGroupLinks as $href => $label) {
                $navHref = str_starts_with((string)$href, '/') ? (string)$href : url('admin/' . $href);
                if (function_exists('is_zh') && is_zh() && function_exists('admin_nav_zh')) {
                    $fdZhMap = admin_nav_zh();
                    if (isset($fdZhMap[(string)$href])) { $label = $fdZhMap[(string)$href]; }
                }
                $fdGroupLinks2[] = '<a href="' . h($navHref) . '">' . h($label) . '</a>';
            }
            if ($fdGroupLinks2 !== []) {
                $links[] = '<details class="adnav-grp" name="fd-adnav"><summary>' . h($fdGroupName) . '</summary><div class="adnav-panel">' . implode('', $fdGroupLinks2) . '</div></details>';
            }
        }
        if (function_exists('admin_lang_switcher')) { $links[] = admin_lang_switcher(); }
        $links[] = '<a href="' . h(url('index.php')) . '">Public site</a>';
        if (is_admin()) {
            $links[] = '<a href="' . h('logout.php?t=' . urlencode(logout_token())) . '">Sign out</a>';
        }
    } else {
        $navStyle = nav_style();
        $items    = $navStyle === 'old' ? nav_public() : nav_public_min();
        foreach ($items as $href => $label) {
            $links[] = '<a href="' . h($href) . '">' . h($label) . '</a>';
        }

        // The user console. The back office has no link on purpose: it is opened by typing its
        // secret address (Settings -> Admin entry) and answers 404 otherwise.
        $user = current_user();
        $fdMUser = $user !== null && function_exists('user_is_merchant') && user_is_merchant($user);
        if ($fdMUser) {
            $fdMZh   = function_exists('lang') && is_zh();
            $links[] = '<a href="' . h(url('account/index.php')) . '">'
                . h($fdMZh ? '商户中心' : 'Merchant console') . '</a>';
        }
        if ($user === null) {
            $links[] = '<a href="' . h(url('account/login.php')) . '">' . h(t('nav.signin')) . '</a>';
            $links[] = '<a href="' . h(url('account/register.php')) . '">' . h(t('nav.register')) . '</a>';
        } else {
            $links[] = '<a href="' . h(url('account/index.php')) . '">'
                . h(t('nav.console', (string)$user['username'])) . '</a>';

            // Signed in only: the switch between the short navigation and the full list of pages.
            $zhHome  = function_exists('lang') && is_zh();
            $links[] = $navStyle === 'old'
                ? '<a href="?nav=new">' . h($zhHome ? '新版导航' : 'New menu') . '</a>'
                : '<a href="?nav=old">' . h($zhHome ? '旧版导航' : 'Full menu') . '</a>';

            $links[] = '<a href="' . h(url('account/logout.php')) . '">' . h(t('nav.signout')) . '</a>';
        }
    }

    return implode(' &middot; ', $links);
}

/* ------------------------------------------------------------------ *
 * Colour theme                                                        *
 *                                                                     *
 * The public pages can be shown dark. The visitor chooses with a plain *
 * link (no JavaScript): ?theme=dark stores the choice in a cookie and  *
 * redirects back to the same page. Without a choice the system setting *
 * decides, through the CSS media query. The back office always stays   *
 * light, exactly as before.                                            *
 * ------------------------------------------------------------------ */

const FD_THEME_COOKIE = 'fdtheme';
const FD_THEME_YEAR   = 31536000;

/** 'dark', 'light' or 'auto' (the visitor has not chosen yet). */
function theme(): string
{
    $value = strtolower(trim((string)($_COOKIE[FD_THEME_COOKIE] ?? '')));

    return in_array($value, ['dark', 'light'], true) ? $value : 'auto';
}

/** Do not turn a credential-bearing address into navigation. Keep the form usable on this page. */
function fd_private_action_view(): bool
{
    if (!empty($GLOBALS['FD_ACCOUNT_CONFIRM_VIEW']) || !empty($GLOBALS['FD_PRIVATE_PROVIDER_CALLBACK'])
        || !empty($GLOBALS['FD_ADMIN_GATE_PROMPT'])) {
        return true;
    }
    $path = function_exists('fd_relative_request_path') ? fd_relative_request_path() : '';
    return (isset($_GET['token']) && in_array($path, ['/account/reset.php', '/account/verify.php', '/account/password.php'], true))
        || (isset($_GET['k']) && is_admin_area());
}

/** Current address with the theme parameter replaced. */
function theme_switch_url(string $value): string
{
    $query = !fd_private_action_view() && is_array($_GET) ? $_GET : [];
    // The handler needs an explicit "auto" to clear a previously chosen light/dark cookie.
    $query['theme'] = $value;

    $path = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $path = str_replace(["\r", "\n", "\0", '\\'], '', $path);

    return $query === [] ? $path : $path . '?' . http_build_query($query);
}

/** "Theme: Light · Dark · System" with the current choice shown as plain text. */
function theme_switcher(): string
{
    if (fd_private_action_view()) {
        return '';
    }
    $current = theme();
    $parts   = [];

    foreach (['light', 'dark', 'auto'] as $value) {
        $label = h(t('nav.theme_' . $value));
        $parts[] = $value === $current
            ? '<strong>' . $label . '</strong>'
            : '<a href="' . h(theme_switch_url($value)) . '">' . $label . '</a>';
    }

    return '<span class="small">' . h(t('nav.theme_title')) . ': ' . implode(' &middot; ', $parts) . '</span>';
}

/**
 * Handles ?theme=dark|light|auto: stores the choice and returns to the same page without the
 * parameter. Called from the bootstrap, before any output.
 */
function fd_apply_theme_switch(): void
{
    if (is_admin_area()) {
        // The back office has no theme switch and always stays light.
        return;
    }
    if (!isset($_GET['theme'])) {
        return;
    }

    $value = strtolower(trim((string)$_GET['theme']));
    if (!in_array($value, ['dark', 'light', 'auto'], true)) {
        return;
    }

    $options = [
        'expires'  => $value === 'auto' ? time() - 3600 : time() + FD_THEME_YEAR,
        'path'     => '/',
        'httponly' => true,
        'secure'   => request_is_https(),
        'samesite' => 'Lax',
    ];
    setcookie(FD_THEME_COOKIE, $value === 'auto' ? '' : $value, $options);

    // Back to the same address, with the parameter removed and the rest of the query kept.
    $path  = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $parts = parse_url($path);
    $query = [];
    if (isset($parts['query'])) {
        parse_str((string)$parts['query'], $query);
        unset($query['theme']);
    }
    $target = (string)($parts['path'] ?? '/');
    if ($query !== []) {
        $target .= '?' . http_build_query($query);
    }

    header('Location: ' . safe_relative_url($target, '/'), true, 303);
    exit;
}

function page_css(): string
{
    // One source of truth for both palettes; dark is the same list with other values.
    $light = [
        'bg' => '#ffffff', 'fg' => '#111111', 'link' => '#0000EE', 'visited' => '#551A8B',
        'active' => '#EE0000', 'muted' => '#444444', 'hint' => '#555555', 'border' => '#bbbbbb',
        'softline' => '#eeeeee', 'panel' => '#fafafa', 'code' => '#f2f2f2', 'field' => '#ffffff',
        'fieldborder' => '#999999', 'button' => '#f2f2f2', 'buttonhover' => '#e4e4e4',
        'error' => '#990000', 'ok' => '#006600', 'infoline' => '#666666', 'scheme' => 'light',
    ];
    $dark = [
        'bg' => '#111111', 'fg' => '#e8e8e8', 'link' => '#7ab7ff', 'visited' => '#c9a0ff',
        'active' => '#ff8a8a', 'muted' => '#b0b0b0', 'hint' => '#a0a0a0', 'border' => '#444444',
        'softline' => '#2a2a2a', 'panel' => '#1a1a1a', 'code' => '#1f1f1f', 'field' => '#1a1a1a',
        'fieldborder' => '#555555', 'button' => '#2a2a2a', 'buttonhover' => '#333333',
        'error' => '#ff8080', 'ok' => '#6fdc6f', 'infoline' => '#9a9a9a', 'scheme' => 'dark',
    ];

    $variables = static function (array $set): string {
        $out = '';
        foreach ($set as $name => $value) {
            $out .= $name === 'scheme'
                ? '  color-scheme: ' . $value . ";\n"
                : '  --' . $name . ': ' . $value . ";\n";
        }

        return $out;
    };

    $theme = ":root {\n" . $variables($light) . "}\n"
        . ".theme-dark {\n" . $variables($dark) . "}\n"
        // No choice yet: follow the system setting.
        . "@media (prefers-color-scheme: dark) {\n  .theme-auto {\n"
        . preg_replace('/^/m', '  ', rtrim($variables($dark))) . "\n  }\n}\n";

    return $theme . <<<CSS
body { font-family: ui-monospace, "DejaVu Sans Mono", Menlo, Consolas, "Courier New", monospace;
       font-size: 15px; line-height: 1.55; color: var(--fg); background: var(--bg); margin: 0; padding: 0; }
.wrap { max-width: 54em; margin: 0 auto; padding: 1.5em 1em 3em 1em; }
/* Links keep the classic browser colours, like nic.eu.org: blue, purple once visited. */
a:link { color: var(--link); text-decoration: underline; }
a:visited { color: var(--visited); text-decoration: underline; }
a:hover { color: var(--link); text-decoration: underline; }
a:active { color: var(--active); }
h1 { font-size: 1.35em; margin: 0 0 .2em 0; letter-spacing: .02em; }
h2 { font-size: 1em; margin: 1.6em 0 .5em 0; text-transform: uppercase; letter-spacing: .08em; }
h3 { font-size: 1em; margin: 1.2em 0 .3em 0; }
p.sub { margin: 0 0 .5em 0; color: var(--muted); }
hr { border: 0; border-top: 1px solid var(--border); margin: 1em 0; }
p { margin: .5em 0; }
ul, ol { margin: .5em 0 .5em 1.4em; padding: 0; }
li { margin: .15em 0; }
table { border-collapse: collapse; width: 100%; margin: .6em 0; }
th, td { text-align: left; vertical-align: top; padding: .25em .8em .25em 0; }
th { border-bottom: 1px solid var(--border); font-weight: normal; text-transform: uppercase; font-size: .85em; letter-spacing: .05em; }
td { border-bottom: 1px solid var(--softline); }
input[type=text], input[type=password], input[type=email], input[type=number], select, textarea {
       font-family: inherit; font-size: inherit; color: var(--fg); background: var(--field);
       border: 1px solid var(--fieldborder); padding: .3em .4em; max-width: 100%; box-sizing: border-box; }
input[type=text], input[type=password], input[type=email], input[type=number] { width: 100%; max-width: 32em; }
textarea { width: 100%; }
input[type=submit], button { font-family: inherit; font-size: inherit; padding: .35em .9em;
       border: 1px solid var(--fieldborder); background: var(--button); color: var(--fg); cursor: pointer; }
input[type=submit]:hover, button:hover { background: var(--buttonhover); }
label { display: block; margin: .9em 0 .15em 0; }
label.inline { display: inline; margin: 0; }
.hint { color: var(--hint); font-size: .85em; }
.msg { border: 1px solid var(--fieldborder); border-left-width: 4px; padding: .5em .8em; margin: 1em 0; }
.msg.error { border-color: var(--error); }
.msg.info { border-color: var(--infoline); }
.msg.ok { border-color: var(--ok); }
.err { color: var(--error); }
.ok { color: var(--ok); }
.small { font-size: .88em; color: var(--muted); }
.mono-box { border: 1px solid var(--fieldborder); padding: .6em .8em; margin: 1em 0; background: var(--panel); }
pre.wrap { white-space: pre-wrap; word-wrap: break-word; margin: .6em 0; font-family: inherit; }
code { background: var(--code); padding: 0 .2em; }
.code-block { border: 1px solid var(--border); background: var(--panel); padding: .6em .8em; overflow-x: auto; }
.field-error { color: var(--error); font-size: .88em; }
td.actions { white-space: nowrap; }
form.inline { display: inline; }
.pill { border: 1px solid var(--fieldborder); padding: 0 .35em; font-size: .85em; }
CSS;
}

/**
 * The tab icon of every page: whatever the operator uploaded to the site root, or a built-in
 * text icon so browsers stop asking for a missing /favicon.ico.
 *
 * Every address carries the modification time of the file, so replacing an icon takes effect at
 * once: browsers (and a CDN in front of the site) cache a favicon for a very long time, and a
 * changed address is the only reliable way to make them fetch the new one.
 */
function favicon_links(): string
{
    $base  = app_base_url();
    $links = [];

    /* One brand for every interface: the registry logo, in the sizes browsers and phones ask for.
     * Every address carries the file's modification time, so replacing an icon takes effect at once:
     * browsers (and a CDN in front of the site) cache a favicon for a very long time. */
    $icons = [
        'favicon.ico'          => ['icon', 'image/x-icon'],
        'favicon.svg'          => ['icon', 'image/svg+xml'],
        'favicon-192.png'      => ['icon', 'image/png'],
        'apple-touch-icon.png' => ['apple-touch-icon', ''],
    ];
    foreach ($icons as $file => [$rel, $type]) {
        $path = FD_ROOT . '/' . $file;
        if (!is_file($path)) {
            continue;
        }
        $suffix = '?v=' . (int)filemtime($path);
        $links[] = '<link rel="' . $rel . '"' . ($type === '' ? '' : ' type="' . $type . '"')
            . ' href="' . h($base . '/' . $file . $suffix) . '">';
    }

    if ($links === []) {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
            . '<rect width="32" height="32" fill="#ffffff"/>'
            . '<text x="16" y="24" text-anchor="middle" font-family="monospace" font-size="21"'
            . ' font-weight="bold" fill="#0000EE">fd</text></svg>';
        $links[] = '<link rel="icon" href="data:image/svg+xml,' . rawurlencode($svg) . '">';
    }

    return implode("\n", $links);
}

/**
 * The console menu: shown beside every page of /account/ for a signed-in holder, so the pages of the console are
 * one click apart instead of one trip back to the overview. Only the links - every page keeps its own content
 * and its own logic. Used by the Modern UI console shell (vc_app_open()).
 */
function vc_console_rail(string $navClass = 'vc-rail-list', string $headingClass = 'vc-rail-h'): string
{
    $zh = function_exists('lang') && is_zh();
    $fdRailUser = function_exists('current_user') ? current_user() : null;
    $merchant = $fdRailUser !== null && function_exists('user_is_merchant') && user_is_merchant($fdRailUser);
    $groups = fd_panel_menu_groups($zh, $merchant);
    $here = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php');
    if ($here === 'manage') {
        $here = 'index';            // the record editor belongs to "my names"
    }

    $out = '<nav class="' . h($navClass) . '" aria-label="' . h($zh ? '控制台' : 'Console') . '">';
    foreach ($groups as [$title, $items]) {
        $out .= '<p class="' . h($headingClass) . '">' . h($title) . '</p>';
        foreach ($items as $item) {
            $page = (string)($item[0] ?? '');
            $label = (string)($item[1] ?? '');
            $external = !empty($item[2]);
            $icon = (string)($item[3] ?? '');
            $rootLink = !empty($item[4]);
            if ($external) {
                $out .= '<a href="' . h($page) . '" target="_blank" rel="noopener noreferrer"'
                    . ' class="vc-rail-ext"' . ($icon !== '' ? ' data-icon="' . h($icon) . '"' : '') . '>'
                    . h($label) . '</a>';
            } else {
                $href = $rootLink ? url($page) : url('account/' . $page . '.php');
                $isCurrent = $rootLink ? ($here === basename($page, '.php')) : ($page === $here);
                $out .= '<a href="' . h($href) . '"'
                    . ($isCurrent ? ' aria-current="page"' : '')
                    . ($rootLink && $icon !== '' ? ' data-icon="' . h($icon) . '"' : '')
                    . '>' . h($label) . '</a>';
            }
        }
    }

    return $out . "</nav>\n";
}

/** Does this request get the console menu? Signed-in holder, a page of /account/, and not the sign-in forms. */
function vc_console_shell(): bool
{
    if (!empty($GLOBALS['FD_ACCOUNT_CONFIRM_VIEW'])) {
        return false;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (!str_contains($script, '/account/') || !function_exists('current_user') || current_user() === null) {
        return false;
    }

    return !in_array(basename($script, '.php'), ['login', 'register', 'forgot', 'reset', 'verify', 'logout'], true);
}

/**
 * The header register.vc.ci wears, for the vc skin: logo on the left, a short menu in the middle, the two
 * calls to action on the right. It replaces the long link line the other skins print, which is the main
 * reason the site did not look like its sibling.
 */
function vc_site_header(string $siteTitle): string
{
    $zh   = function_exists('lang') && is_zh();
    $user = function_exists('current_user') ? current_user() : null;

    $links = [
        url('index.php')   => $zh ? '首页' : 'Home',
        url('domains.php') => $zh ? '域名' : 'Domains',
        url('account/new-domain.php') => $zh ? '申请' : 'Request',
        url('doc.php')     => $zh ? '帮助' : 'Help',
        url('whois.php')   => 'WHOIS',
    ];

    $menu = '';
    foreach ($links as $href => $text) {
        $menu .= '<a href="' . h($href) . '">' . h($text) . '</a>';
    }

    $back = '<a class="btn btn-outline btn-sm vc-back" href="' . h(url('index.php?ui=classic')) . '">'
        . h($zh ? '经典界面' : 'Classic') . '</a>';

    $actions = $back . ($user !== null
        ? ' <a class="btn btn-outline btn-sm" href="' . h(url('account/index.php')) . '">'
            . h($zh ? '控制台' : 'Console') . '</a>'
        : ' <a class="btn btn-outline btn-sm" href="' . h(url('account/login.php')) . '">'
            . h($zh ? '登录' : 'Sign in') . '</a>');

    return '<header class="site-header"><div class="container vc-bar">'
        . '<a class="logo" href="' . h(url('index.php')) . '">' . h($siteTitle) . '</a>'
        . '<nav class="site-nav">' . $menu . '</nav>'
        . '<div class="site-actions">' . $actions . '</div>'
        . "</div></header>\n";
}

/** The hero block of the home page, in the shapes register.vc.ci uses. */
function vc_hero(string $siteTitle, int $domains, int $zones): string
{
    $zh = function_exists('lang') && is_zh();

    $stats = [
        [$domains, $zh ? '个域名' : 'names issued'],
        [$zones,   $zh ? '个后缀' : 'open suffixes'],
        ['0',      $zh ? '元 · 永久免费' : 'cost, forever'],
        ['1',      $zh ? '位运营者' : 'operator, no ads'],
    ];
    $cells = '';
    foreach ($stats as [$value, $label]) {
        $cells .= '<div class="stat-item"><strong>' . h((string)$value) . '</strong><span>' . h($label) . '</span></div>';
    }

    return '<section class="hero"><div class="container">'
        . '<h1>' . h($zh ? '属于你自己的名字。免费，长期。' : 'A name of your own. Free, for good.') . '</h1>'
        . '<p class="hero-lead">' . h($zh
            ? '在本站注册你的二级域名，立刻生效，直接在控制台管理解析记录。没有广告，没有付费墙。'
            : 'Register a second-level name, live in seconds, and manage its records from the console. '
              . 'No advertising, no paywall.') . '</p>'
        . '<p class="hero-cta">'
        . '<a class="btn btn-primary" href="' . h(url('request.php')) . '">'
        . h($zh ? '申请一个域名' : 'Request a name') . '</a> '
        . '<a class="btn btn-outline" href="' . h(url('domains.php')) . '">'
        . h($zh ? '看看已注册的' : 'Browse the list') . '</a></p>'
        . '<div class="stats">' . $cells . '</div>'
        . "</div></section>\n";
}

/** The footer the vc skin uses: one quiet line, no switch strip. */
function vc_site_footer(string $siteTitle): string
{
    $zh = function_exists('lang') && is_zh();
    $contact = trim((string)setting('contact_email', ''));

    return '<footer class="site-footer"><div class="container">'
        . '<span>' . h($siteTitle) . ' &middot; ' . h($zh ? '免费二级域名注册局' : 'free registry for second-level names')
        . '</span>'
        . ($contact !== ''
            ? '<span><a href="mailto:' . h($contact) . '">' . h($contact) . '</a></span>'
            : '')
        . '<span><a href="' . h(url('legal.php')) . '">' . h($zh ? '服务条款' : 'Terms') . '</a> '
        . '<a href="' . h(url('legal.php?doc=privacy')) . '">' . h($zh ? '隐私' : 'Privacy') . '</a> '
        . '<a href="' . h(url('abuse.php')) . '">' . h($zh ? '举报' : 'Abuse') . '</a> '
        . '<a href="' . h(url('prs.php')) . '">' . h($zh ? 'PR 讨论' : 'PRs') . '</a></span>'
        . "</div></footer>\n";
}

/**
 * One small inline icon per console page. Drawn as SVG paths rather than an icon font: nothing has to be
 * downloaded, the icon inherits the link colour, and a page that is not in the map simply gets none.
 */
function vc_rail_icon(string $page): string
{
    $paths = [
        'index'       => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'domains'     => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 2.5 15.4 0 18M12 3c-2.5 2.6-2.5 15.4 0 18"/>',
        'nameservers' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 2.5 15.4 0 18M12 3c-2.5 2.6-2.5 15.4 0 18"/>',
        'ddns'        => '<path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 3v6h-6"/>',
        'shared'      => '<path d="M16 3h5v5"/><path d="M21 3l-7 7"/><path d="M8 21H3v-5"/><path d="M3 21l7-7"/>',
        'transfers'   => '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
        'email'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'forwarding'  => '<path d="M4 6h16v12H4z"/><path d="M4 8l8 5 8-5"/>',
        'notify'      => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10 21h4"/>',
        'profile'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/>',
        'security'    => '<path d="M12 3l8 3v6c0 5-3.4 8.2-8 9-4.6-.8-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
        'api'         => '<circle cx="8" cy="15" r="3"/><path d="M11 13l8-8 2 2-2 2 2 2-3 3-2-2-2 2"/>',
        'apps'        => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><circle cx="17.5" cy="6.5" r="3.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'theme'       => '<path d="M12 3a9 9 0 1 0 0 18h1.5a2 2 0 0 0 0-4H13a2 2 0 0 1 0-4h4A4 4 0 0 0 21 9c0-3.3-4-6-9-6z"/><circle cx="8" cy="10" r="1"/><circle cx="12" cy="7.5" r="1"/>',
        'close'       => '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>',
        'shop'        => '<path d="M6 7h12l1.5 13h-15z"/><path d="M9 7a3 3 0 0 1 6 0"/>',
        'redeem'      => '<path d="M4 7h16v3a2 2 0 0 0 0 4v3H4v-3a2 2 0 0 0 0-4z"/><path d="M9 7v10" stroke-dasharray="2 2"/>',
        'password'    => '<rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><path d="M12 14v2"/>',
        'messages'    => '<path d="M4 5h16v12H7l-3 3z"/><path d="M8 9h8M8 13h5"/>',
        'bonus'       => '<path d="M12 3l2.6 5.6L21 9.4l-4.5 4.3 1.1 6.3L12 17l-5.6 3 1.1-6.3L3 9.4l6.4-.8z"/>',
        'servers'     => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'market'      => '<path d="M4 7h16l-1.5 13H5.5z"/><path d="M8 7V5a4 4 0 0 1 8 0v2"/>',
        'connections' => '<path d="M10 13a5 5 0 0 0 7.5.5l2-2a5 5 0 0 0-7-7l-1.5 1.5"/><path d="M14 11a5 5 0 0 0-7.5-.5l-2 2a5 5 0 0 0 7 7l1.5-1.5"/>',
        'developer'   => '<path d="M8 8l-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14"/>',
        'upgrade'     => '<path d="M12 3l2.6 5.6L21 9.4l-4.5 4.3 1.1 6.3L12 17l-5.6 3 1.1-6.3L3 9.4l6.4-.8z"/>',
        'prs'         => '<circle cx="6" cy="6" r="2.5"/><circle cx="6" cy="18" r="2.5"/><circle cx="18" cy="6" r="2.5"/><path d="M6 8.5v7M18 8.5c0 3.2-2.2 4.5-5.2 4.5H9"/>',
    ];

    if (!isset($paths[$page])) {
        return '';
    }

    return '<svg class="vc-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$page] . '</svg>';
}

/**
 * The console shell the vc skin wears: dark sidebar on the left, a thin white top bar, then the page.
 *
 * The menu itself is vc_console_rail(), which already knows every page and which one is current; only the
 * frame around it is new, so a link added to the console appears here without a second list to maintain.
 */
function vc_app_open(string $siteTitle, string $title): string
{
    /* Preview mode swaps the dark sidebar shell for the light top-navigation shell. */
    if (function_exists('fd_console_preview_active') && fd_console_preview_active()
        && function_exists('fd_console_preview_open')) {
        return fd_console_preview_open($siteTitle, $title);
    }

    $zh   = function_exists('lang') && is_zh();
    $user = function_exists('current_user') ? current_user() : null;
    $name = $user !== null ? (string)($user['username'] ?? '') : '';
    $merchant = $user !== null && function_exists('user_is_merchant') && user_is_merchant($user);

    $out = '<div class="vc-app"><a class="fd-skip-workspace" href="#fd-member-main">' . h(t('member.skip_workspace')) . '</a>';
    $out .= '<input type="checkbox" id="vc-nav-state" class="vc-nav-state" aria-hidden="true">';
    $out .= '<aside class="vc-side">';
    $out .= '<a class="vc-logo" href="' . h(url('account/index.php')) . '">'
        . '<span class="vc-logo-mark"><img class="vc-logo-img" src="' . h(app_base_url() . '/assets/logo.png' . (is_file(FD_ROOT . '/assets/logo.png') ? '?v=' . (int)filemtime(FD_ROOT . '/assets/logo.png') : '')) . '" width="26" height="26" alt="" decoding="async"></span>'
        . '<span class="vc-logo-text">' . h($siteTitle) . '</span></a>';
    $rail = vc_console_rail();
    // put an icon in front of every link, keyed by the page it points at
    $rail = (string)preg_replace_callback(
        '/<a href="([^"]*account\/([a-z0-9_-]+)\.php[^"]*)"([^>]*)>/i',
        static function (array $m): string {
            return '<a href="' . $m[1] . '"' . $m[3] . '>' . vc_rail_icon(strtolower($m[2]));
        },
        $rail
    );
    // External partner links carry a data-icon name; give them the same rail icon as internal links.
    $rail = (string)preg_replace_callback(
        '/<a href="([^"]+)"([^>]*data-icon="([a-z0-9_-]+)"[^>]*)>/i',
        static function (array $m): string {
            return '<a href="' . $m[1] . '"' . $m[2] . '>' . vc_rail_icon(strtolower($m[3]));
        },
        $rail
    );
    $newDomain = is_file(FD_ROOT . '/account/new-domain.php')
        ? url('account/new-domain.php')
        : url('request.php');
    $out .= '<a class="vc-new" href="' . h($newDomain) . '">'
        . '<span aria-hidden="true">+</span> ' . h($zh ? '新域名' : 'New domain') . '</a>';
    $out .= '<div class="vc-rail">' . $rail . '</div>';
    $out .= '<a class="vc-signout" href="' . h(url('account/logout.php')) . '">'
        . h($zh ? '退出登录' : 'Sign out') . '</a>';
    $out .= '</aside>';
    $out .= '<label for="vc-nav-state" class="vc-nav-overlay" aria-hidden="true"></label>';

    /* The console language menu: one link per language, the current one in bold. The public footer's
     * "English · 简体中文" line is inline text and looks broken inside a menu, so the list is built here. */
    $fdLangMenu = '';
    [$fdPage, $fdFilters] = lang_destination();
    foreach (fd_languages() as $fdCode => $fdNames) {
        $fdHref = lang_destination_url($fdCode, $fdPage, $fdFilters);
        if ($fdHref !== '') {
            $fdLabel = h((string)$fdNames[0]);
            $fdLangMenu .= $fdCode === lang()
                ? '<strong lang="' . h($fdCode) . '">' . $fdLabel . '</strong>'
                : '<a href="' . h($fdHref) . '" lang="' . h($fdCode) . '" hreflang="' . h($fdCode) . '">' . $fdLabel . '</a>';
        }
    }

    $out .= '<div class="vc-main">';
    $out .= '<div class="vc-topbar">'
        . '<label for="vc-nav-state" class="vc-menu-btn" aria-label="' . h($zh ? '打开菜单' : 'Open menu') . '">&#9776;</label>'
        . '<span class="vc-topbar-title">' . h($title) . '</span>'
        . '<span class="vc-topbar-right">'
        . (function_exists('site_message_bell_html') ? site_message_bell_html() : '')
        . '<a href="' . h(url('index.php')) . '">' . h($zh ? '注册局首页' : 'Registry home') . '</a>'
        . '<a href="' . h(url('doc.php')) . '">' . h($zh ? '文档' : 'Docs') . '</a>'
        . '<details class="site-lang vc-topbar-lang"><summary aria-label="' . h($zh ? '语言' : 'Language') . '">'
        . (function_exists('vcs_icon') ? vcs_icon('globe', 'vc-topbar-lang-ico') : '')
        . '<span>' . h(function_exists('lang_label') ? lang_label(lang()) : strtoupper(lang())) . '</span></summary>'
        . '<div class="site-lang-menu">' . $fdLangMenu . '</div></details>'
        . '<a class="vc-topbar-theme" href="' . h(theme_switch_url(theme() === 'dark' ? 'light' : 'dark')) . '">'
        . h(theme() === 'dark' ? ($zh ? '浅色' : 'Light') : ($zh ? '深色' : 'Dark')) . '</a>'
        . ($merchant
            ? ''
            : '<a class="vc-topbar-back" href="' . h(url('account/theme.php')) . '">'
                . h($zh ? '切换界面' : 'Interface') . '</a>')
        . (function_exists('fd_preview_switcher_html') ? fd_preview_switcher_html() : '')
        . ($name !== '' ? '<span class="vc-avatar">' . h(account_avatar_initial($name)) . '</span>' : '')
        . '</span></div>';
    $out .= '<div class="vc-body" id="fd-member-main" role="main" tabindex="-1">';

    return $out;
}

function vc_app_close(): string
{
    if (function_exists('fd_console_preview_active') && fd_console_preview_active()
        && function_exists('fd_console_preview_close')) {
        return fd_console_preview_close();
    }

    return "</div></div></div>\n";
}

/** Is this request one of the sign-in forms of the console? Those wear the centred vc auth card. */
function vc_is_auth_page(): bool
{
    if (!empty($GLOBALS['FD_ACCOUNT_CONFIRM_VIEW'])) {
        return true;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));

    return str_contains($script, '/account/')
        && in_array(basename($script, '.php'), ['login', 'register', 'forgot', 'reset', 'verify'], true);
}

/** Share the Modern rendering between the normal route and the historical home.php entry point. */
function registry_render_modern_home(): bool
{
    if (!function_exists('theme_active') || theme_active() !== 'vc' || !function_exists('vcs_landing')) {
        return false;
    }

    page_header(t('index.heading'));
    $title = (string)setting_lang('site_title');
    echo vcs_landing($title === '' ? 'freedns.my' : $title);
    page_footer();
    return true;
}

/** HTML form limits apply to pasted URLs too. Arrays are not search text. */
function registry_query_text(string $key, int $maxLength): string
{
    $value = $_GET[$key] ?? null;
    if (!is_string($value) || $maxLength <= 0) {
        return '';
    }
    $value = trim($value);
    // PCRE's UTF-8 mode is available even on plain PHP installs without mbstring.
    if (!preg_match('/^.{0,' . $maxLength . '}/us', $value, $part)) {
        return '';
    }
    return $part[0];
}

/** Case-insensitive UTF-8 text matching without an optional extension. */
function registry_text_contains(string $text, string $needle): bool
{
    return $needle === '' || preg_match('~' . preg_quote($needle, '~') . '~iu', $text) === 1;
}

/** Request-local, shared by the homepage total and the per-suffix cards. Null is not a zero count. */
function registry_active_counts(): ?array
{
    static $loaded = false;
    static $counts = null;
    if (!$loaded) {
        $loaded = true;
        try {
            $rows = db_all("SELECT zone, COUNT(*) AS n FROM domains WHERE status = 'active' GROUP BY zone");
            $counts = [];
            foreach ($rows as $row) {
                $counts[(string)$row['zone']] = (int)$row['n'];
            }
        } catch (Throwable $e) {
            $counts = null;
        }
    }
    return $counts;
}

/** Certain suffixes deliberately use a separate registration service, not the local finder. */
function registry_offsite_registration(string $name): ?string
{
    return strtolower($name) === 'vc.ci' ? 'https://yunamo.com/' : null;
}

/** The homepage directory is searchable with an ordinary GET, including without JavaScript. */
function vc_directory(): string
{
    $zh = is_zh();
    $query = registry_query_text('suffix', 80);
    $zones = zone_list();
    // zone_list is already cached by the hero. Keep the configured sort order within each group.
    usort($zones, static fn(array $a, array $b): int => (int)$b['is_open'] <=> (int)$a['is_open']);
    $counts = registry_active_counts();
    $available = $counts !== null;
    $cards = '';
    foreach ($zones as $zone) {
        $name = (string)$zone['name'];
        // Apply the visitor/holder and partner publication policy before matching or rendering.
        if (zone_hidden_from_home($name)) {
            continue;
        }
        $open = (int)$zone['is_open'] === 1;
        $ns = (int)($zone['allow_ns'] ?? 0) === 1;
        $perPerson = (int)($zone['max_domains_per_email'] ?? 0);
        $thirdParty = (int)($zone['third_party'] ?? 0) === 1;
        $title = zone_title_text($zone);
        $zoneDesc = zone_description_text($zone);
        $ownerKind = zone_public_owner($name);
        [$dnsLabel, $dnsClass] = match ($ownerKind) {
            'third_party' => [$zh ? 'DNSHE 第三方' : 'DNSHE third-party', 'is-thirdparty'],
            'dnshe' => ['DNSHE', 'is-dnshe'],
            'zerexa' => ['Zerexa Domains', 'is-zerexa'],
            default => ['FreeDNS', 'is-freedns'],
        };
        if ($query !== '' && !registry_text_contains($name . ' ' . $title . ' ' . $dnsLabel, $query)) {
            continue;
        }
        $thirdDesc = $zh
            ? '该后缀疑似由个人向 DNSHE 平台托管并开放注册；DNSHE 和 FreeDns 不对该域名进行任何保证。'
            : 'Likely a personal domain hosted on the DNSHE platform and opened for registration; neither DNSHE nor FreeDns makes any guarantee for it.';

        $pills = '<span class="vc-pill ' . ($open ? 'vc-pill-ok' : 'vc-pill-muted') . '">'
            . h(t($open ? 'index.open' : 'index.closed')) . '</span>';
        if ($ns) {
            $pills .= ' <span class="vc-pill vc-pill-ns">' . h(t('public.change_ns')) . '</span>';
        }

        $description = $thirdParty ? $thirdDesc : ($zoneDesc !== '' ? $zoneDesc : $title);
        $cards .= '<article class="vc-dir-card" data-suffix="' . h($name) . '">'
            . '<div class="vc-dir-head"><h3>.' . h($name) . '</h3>' . $pills . '</div>'
            . ($description !== '' ? '<p class="vc-dir-desc">' . h($description) . '</p>' : '')
            . '<p class="vc-dir-provider-line"><span class="vc-dir-provider ' . h($dnsClass) . '">'
            . h($dnsLabel) . '</span></p><div class="vc-dir-meta">'
            . '<span>' . h(t('index.active_names')) . ': '
            . ($available ? h(number_format($counts[$name] ?? 0)) : '—') . '</span>'
            . ($perPerson > 0 ? '<span>' . h(zerexa_root_is_once($name)
                ? t('public.once') : t('public.limit', $perPerson)) . '</span>' : '')
            . '</div>';
        $offsite = registry_offsite_registration($name);
        if ($offsite !== null) {
            $cards .= '<a class="vc-dir-link" href="' . h($offsite) . '" target="_blank" rel="noopener noreferrer">'
                . h(t('public.yunamo')) . ' ↗</a>';
        } elseif ($open) {
            $cards .= '<a class="vc-dir-link" href="' . h(url('account/new-domain.php?zone=' . rawurlencode($name)))
                . '">' . h(t('public.apply')) . '<span aria-hidden="true"> →</span></a>';
        }
        $cards .= '</article>';
    }

    $directoryUrl = url('index.php') . '#suffixes';
    $emptyKey = !$available ? 'public.dir_unavailable' : ($query !== '' ? 'public.no_match' : 'public.dir_empty');
    return '<section class="vc-directory" id="suffixes" aria-labelledby="suffixes-title"><div class="container">'
        . '<div class="vc-dir-head-row"><div><h2 id="suffixes-title">' . h(t('public.directory')) . '</h2>'
        . '<p class="sub">' . h(t('public.dir_hint')) . '</p></div>'
        . '<form class="registry-filter" method="get" action="' . h($directoryUrl) . '">'
        . '<label for="vc-dir-search">' . h(t('public.filter')) . '</label><div>'
        . '<input type="search" id="vc-dir-search" name="suffix" value="' . h($query) . '" maxlength="80">'
        . '<button class="btn btn-outline" type="submit">' . h(t('list.search_btn')) . '</button></div></form></div>'
        . ($query !== '' ? '<a class="registry-reset" href="' . h($directoryUrl) . '">' . h(t('list.reset')) . '</a>' : '')
        . ($cards !== '' ? '<div class="vc-dir-grid">' . $cards . '</div>'
            : '<p class="registry-empty">' . h(t($emptyKey)) . '</p>')
        . "</div></section>\n";
}

/** The machine-assisted English-to-Chinese dictionary used only by the back office. */
function admin_zh_map(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $file = FD_ROOT . '/inc/lang/admin-zh.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                // Workspace copy is kept small and reviewable beside the legacy catalogue.
                $map = (require FD_ROOT . '/inc/lang/admin-workspace-zh.php') + $loaded;
            }
        }
    }

    return $map;
}

/** Escape registry data and keep it out of operator UI translation (including browser translators).
 * This span contains text only, so an operator's name or report can never turn into interface copy. */
function admin_literal(string $value, bool $multiline = false): string
{
    $text = h($value);
    return '<span translate="no">' . ($multiline ? nl2br($text) : $text) . '</span>';
}

/** Translate one complete text node (never a substring, so a short word cannot damage a sentence). */
function admin_zh_text(string $text): string
{
    if (!function_exists('admin_lang') || admin_lang() !== 'zh') {
        return $text;
    }
    $map = admin_zh_map();
    $trim = trim($text);
    if ($trim === '') {
        return $text;
    }
    $lead = substr($text, 0, strlen($text) - strlen(ltrim($text)));
    $trail = substr($text, strlen(rtrim($text)));
    $norm = (string)preg_replace('/\s+/u', ' ', $trim);
    $translation = '';
    if (isset($map[$norm])) {
        $translation = (string)$map[$norm];
    } else {
        $decoded = html_entity_decode($norm, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded !== $norm && isset($map[$decoded])) {
            $translation = (string)$map[$decoded];
        }
    }
    if ($translation === '') {
        // Raw HTML prose is split differently between the crawler and the live page (newlines, inline
        // tags). Translate long complete phrases that are safely unique inside the node.
        static $long = null;
        if ($long === null) {
            $long = [];
            foreach ($map as $key => $value) {
                if (strlen((string)$key) >= 24 && str_contains((string)$key, ' ')) {
                    $long[(string)$key] = (string)$value;
                }
            }
            uksort($long, static fn($a, $b): int => strlen((string)$b) <=> strlen((string)$a));
        }
        if ($long !== []) {
            $translation = strtr($norm, $long);
        }
    }

    return $translation !== '' && $translation !== $norm ? $lead . $translation . $trail : $text;
}

/**
 * Translate the rendered back-office HTML: complete text nodes plus the safe attributes that carry labels.
 * Script/style/code/pre, editable fields and explicitly literal registry values are copied untouched.
 */
function admin_zh_translate_html(string $html): string
{
    if (!function_exists('admin_lang') || admin_lang() !== 'zh') {
        return $html;
    }
    $blocks = [];
    $html = (string)preg_replace_callback(
        '#<(script|style|code|pre|textarea)\b[^>]*>.*?</\1>|<span translate="no">(?:[^<]++|<br\s*/?>)*</span>#is',
        static function (array $m) use (&$blocks): string {
            $key = "\x01FDADMINBLOCK" . count($blocks) . "\x02";
            $blocks[$key] = $m[0];
            return $key;
        },
        $html
    );
    $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }
    foreach ($parts as $i => $part) {
        if ($part === '' || str_starts_with($part, '<')) {
            $parts[$i] = (string)preg_replace_callback(
                '/<[^>]*>/',
                static function (array $m): string {
                    $tag = $m[0];
                    // Labels that are safe to translate on any tag.
                    $tag = (string)preg_replace_callback(
                        '/(\b(?:placeholder|title|alt|aria-label)\s*=\s*")([^"]*)(")/i',
                        static fn(array $x): string => $x[1] . admin_zh_text($x[2]) . $x[3],
                        $tag
                    );
                    // A submit/button caption only; never translate identifiers carried by hidden
                    // inputs or option values, which would break the form being submitted.
                    if (preg_match('/^<input\b/i', $tag)
                        && !preg_match('/\sname\s*=\s*["\']?action(?:["\']|\s|>)/i', $tag)
                        && preg_match('/\btype\s*=\s*["\']?(?:submit|button|reset)\b/i', $tag)) {
                        $tag = (string)preg_replace_callback(
                            '/(\bvalue\s*=\s*")([^"]*)(")/i',
                            static fn(array $x): string => $x[1] . admin_zh_text($x[2]) . $x[3],
                            $tag
                        );
                    }

                    return $tag;
                },
                $part
            );
            continue;
        }
        $parts[$i] = admin_zh_text($part);
    }
    $html = implode('', $parts);
    foreach ($blocks as $key => $block) {
        $html = str_replace($key, $block, $html);
    }

    return $html;
}

/** Role-filtered section directory. Closed sections are unfocusable without any script. */
function vc_admin_nav(): string
{
    $zh = is_zh();
    $zhNames = $zh ? admin_nav_zh() : [];
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $out = '<nav class="adw-directory-grid" aria-label="' . h($zh ? '所有管理栏目' : 'All administration sections') . '">';
    foreach (nav_admin_groups() as $group => $links) {
        $groupCurrent = false;
        foreach (array_keys($links) as $groupKey) {
            $groupPath = str_starts_with((string)$groupKey, '/') ? ltrim((string)$groupKey, '/') : 'admin/' . $groupKey;
            if (str_ends_with($script, '/' . $groupPath)) {
                $groupCurrent = true;
                break;
            }
        }
        $out .= '<details class="adw-nav-group"' . ($groupCurrent ? ' open' : '') . '><summary>'
            . h($zh ? admin_group_zh($group) : $group) . '</summary><ul>';
        foreach ($links as $key => $label) {
            $path = str_starts_with($key, '/') ? ltrim($key, '/') : 'admin/' . $key;
            $current = str_ends_with($script, '/' . $path);
            $out .= '<li><a href="' . h(app_base_url() . '/' . $path) . '"' . ($current ? ' aria-current="page"' : '') . '>'
                . h((string)($zhNames[$key] ?? $label)) . '</a></li>';
        }
        $out .= '</ul></details>';
    }
    return $out . '</nav>';
}

/** Left-menu operator shell: grouped sidebar navigation, thin top bar, workspace content. */
function vc_admin_open(string $siteTitle, string $title): string
{
    $zh = is_zh();
    $admin = current_admin();
    $logo = '<a class="vc-logo" href="' . h(app_base_url() . '/admin/index.php') . '">'
        . '<span class="vc-logo-mark"><img class="vc-logo-img" src="' . h(app_base_url() . '/assets/logo.png'
        . (is_file(FD_ROOT . '/assets/logo.png') ? '?v=' . (int)filemtime(FD_ROOT . '/assets/logo.png') : ''))
        . '" width="26" height="26" alt="" decoding="async"></span>'
        . '<span class="vc-logo-text">' . h($siteTitle) . '</span></a>';

    if ($admin === null) {
        return '<div class="vc-app vc-admin-auth"><main class="vc-main"><div class="vc-body vc-admin-body">'
            . $logo . '<h1>' . h($title) . '</h1>'
            . '<p class="sub">' . h($zh ? '注册局后台，仅限运营者使用。' : 'Registry back office; operators only.') . '</p>';
    }

    $owner = (int)$admin['is_owner'] === 1;
    $out = '<div class="vc-app vc-admin-app adw-shell adw-side-shell"><a class="adw-skip" href="#adw-content">'
        . h($zh ? '跳至正文' : 'Skip to content') . '</a>'
        . '<input type="checkbox" id="vc-nav-state" class="vc-nav-state" aria-hidden="true">'
        . '<aside class="vc-side adw-side">' . $logo
        . '<p class="adw-side-role">' . h($zh ? '注册局后台' : 'Registry operations') . '</p>'
        . '<div class="adw-search-nav" hidden><label for="adw-find">'
        . h($zh ? '查找管理栏目' : 'Find a section') . '</label><input type="search" id="adw-find" autocomplete="off"'
        . ' aria-controls="adw-nav-results"></div>'
        . '<div class="vc-rail" id="adw-nav-results">' . vc_admin_nav() . '</div>'
        . '<p class="adw-nav-empty" role="status" hidden>' . h($zh ? '没有匹配的栏目。' : 'No matching sections.') . '</p>'
        . '<a class="vc-signout" href="' . h(app_base_url() . '/admin/logout.php?t=' . rawurlencode(logout_token())) . '">'
        . h($zh ? '退出后台' : 'Sign out') . '</a></aside>'
        . '<label for="vc-nav-state" class="vc-nav-overlay" aria-hidden="true"></label>'
        . '<div class="vc-main"><div class="vc-topbar">'
        . '<label for="vc-nav-state" class="vc-menu-btn" aria-label="' . h($zh ? '打开菜单' : 'Open menu') . '">&#9776;</label>'
        . '<span class="vc-topbar-title">' . h($title) . '</span>'
        . '<span class="vc-topbar-right"><span class="vc-admin-badge">' . h($zh ? '后台' : 'Admin') . '</span>'
        . '<details class="adw-account"><summary><span class="adw-account-icon" aria-hidden="true">'
        . vc_rail_icon('profile') . '</span><span>' . h((string)$admin['username']) . '</span></summary>'
        . '<div class="adw-account-panel"><p><strong>' . admin_literal((string)$admin['username']) . '</strong><br>'
        . h($owner ? ($zh ? '所有者' : 'Owner') : ($zh ? '审核员' : 'Reviewer')) . '</p>'
        . admin_lang_switcher() . '<a href="' . h(url('account/index.php')) . '">' . h($zh ? '用户控制台' : 'User console') . '</a>'
        . '<a href="' . h(url('index.php')) . '">' . h($zh ? '站点首页' : 'Public site') . '</a>'
        . '<a href="' . h(app_base_url() . '/admin/logout.php?t=' . rawurlencode(logout_token())) . '">' . h($zh ? '退出后台' : 'Sign out') . '</a>'
        . '</div></details></span></div>'
        . '<script defer src="' . h(app_base_url() . '/assets/admin-workspace.js?v=' . (int)filemtime(FD_ROOT . '/assets/admin-workspace.js')) . '"></script>'
        . '<main id="adw-content" class="adw-main" tabindex="-1"><div class="vc-body vc-admin-body adw-content">'
        . '<div class="adw-pagehead"><p>' . h($zh ? '管理工作台' : 'Operator workspace') . '</p>'
        . '<h1>' . h($title) . '</h1></div>';

    return $out;
}

function vc_admin_close(): string
{
    return "</div></main></div></div>\n";
}

/* ------------------------------------------------------------------ *
 * UI 2.0 (modern2)                                                    *
 *                                                                     *
 * Only called when theme_is_modern2() is true; the classic and vc      *
 * outputs never reach these. Named ui2_* so they cannot collide with  *
 * theme() (light/dark) or the theme_*() functions of inc/theme.php.   *
 * ------------------------------------------------------------------ */

/** UI2 brand image; root-relative to the installation, not to the current language. */
function ui2_logo(): string
{
    $path = FD_ROOT . '/assets/logo.png';
    $src  = 'assets/logo.png';
    if (!is_file($path)) {
        $path = FD_ROOT . '/icon.jpg';
        $src  = 'icon.jpg';
    }
    if (!is_file($path)) {
        return '';
    }
    $stamp = '?v=' . (int)filemtime($path);

    return '<img class="ui2-logo" src="' . h(app_base_url() . '/' . $src . $stamp)
        . '" width="32" height="32" alt="" aria-hidden="true" decoding="async">';
}

/**
 * The home-page decoration: a name and the records it carries. Pure decoration (aria-hidden), no text that
 * needs translating - record types and example values only.
 */
function ui2_hero(): string
{
    $rows = [[26, 'A', '192.0.2.1'], [68, 'AAAA', '2001:db8::1'], [110, 'CNAME', 'target.example'], [152, 'TXT', 'v=spf1 -all']];
    $svg  = '<svg viewBox="0 0 800 180" role="presentation" aria-hidden="true" focusable="false">';
    foreach ($rows as $i => [$y, $type, $value]) {
        $d    = 'M208 90H300V' . $y . 'H420';
        $svg .= '<path class="w" d="' . $d . '"/><path class="w" d="M540 ' . $y . 'H640"/>'
            . '<path class="p d' . ($i + 1) . '" pathLength="100" d="' . $d . '"/>'
            . '<rect class="n" x="420" y="' . ($y - 15) . '" width="120" height="30"/>'
            . '<text x="480" y="' . ($y + 5) . '" text-anchor="middle">' . $type . '</text>'
            . '<rect class="e e' . ($i + 1) . '" x="640" y="' . ($y - 6) . '" width="12" height="12"/>'
            . '<text x="664" y="' . ($y + 5) . '">' . h($value) . '</text>';
    }
    $svg .= '<rect class="root" x="24" y="64" width="184" height="52"/>'
        . '<text class="rt" x="116" y="95" text-anchor="middle">yourname.freedns.my</text></svg>';

    $cta = '<p class="ui2-cta"><a class="ui2-filled" href="' . h(url('account/new-domain.php')) . '">' . h(t('nav.request')) . '</a>'
        . '<a class="ui2-tonal" href="' . h(url('status.php')) . '">' . h(t('nav.status')) . "</a></p>\n";

    return '<div class="ui2-hero"><div aria-hidden="true">' . $svg . '</div>' . $cta . "</div>\n";
}

/** The top bar: brand, the same navigation links as ever, and a way back to the classic look. */
function ui2_topbar(string $siteTitle, string $nav): string
{
    $zh   = function_exists('lang') && is_zh();
    $menu = $zh ? '菜单' : 'Menu';
    $classic = function_exists('current_user') && current_user() !== null
        ? url('account/theme.php?back=1')
        : (function_exists('lang_url') ? lang_url(lang(), 'index.php?ui=classic') : url('index.php?ui=classic'));
    $nav .= ' &middot; <a href="' . h($classic) . '">' . h($zh ? '经典界面' : 'Classic look') . '</a>';

    return '<header class="ui2-top"><div class="ui2-top-in">'
        . '<a class="ui2-brand" href="' . h(url('index.php')) . '">' . ui2_logo() . '<span>' . h($siteTitle) . '</span></a>'
        . '<input type="checkbox" id="ui2-nav-toggle" class="ui2-toggle" aria-label="' . h($menu) . '">'
        . '<label for="ui2-nav-toggle" class="ui2-burger" aria-hidden="true">' . h($menu) . '</label>'
        . '<label for="ui2-nav-toggle" class="ui2-scrim" aria-hidden="true"></label>'
        . '<nav class="ui2-nav" aria-label="' . h($menu) . '">' . $nav . "</nav>\n"
        . '</div></header>' . "\n"
        // Reading progress for browsers that cannot do it in CSS (scroll-driven animations). Nothing depends on it.
        . "<script>(function(){if(window.CSS&&CSS.supports&&CSS.supports('animation-timeline','scroll()'))return;"
        . "var b=document.querySelector('.ui2-top');if(!b)return;function u(){var d=document.documentElement,"
        . "m=d.scrollHeight-d.clientHeight;b.style.setProperty('--ui2-p',m>0?Math.min(1,d.scrollTop/m):0)}"
        . "addEventListener('scroll',u,{passive:true});addEventListener('resize',u);u()})()</script>\n";
}

/** What the top of a UI 2.0 page says to a signed-in holder: interface switch and a feedback link. */
function ui2_banner(): string
{
    if (!function_exists('current_user') || current_user() === null) {
        return '';
    }
    $zh = function_exists('lang') && is_zh();

    return '<p class="ui2-flag">' . h($zh ? 'UI 2.0 界面' : 'UI 2.0 interface')
        . ' &middot; <a href="' . h(url('account/theme.php')) . '">' . h($zh ? '切换界面' : 'switch interface') . '</a>'
        . ' &middot; <a href="' . h(url('prs.php')) . '">' . h($zh ? '反馈问题' : 'report a problem') . "</a></p>\n";
}

/** UI 2.0's console sidebar: the same menu as the other consoles, with the class names theme-modern2.css uses. */
function ui2_console_rail(): string
{
    return vc_console_rail('ui2-rail', 'ui2-rail-h');
}

function page_header(string $title): void
{
    /* Suspended holders keep read access, and every page carries the red notice with the reason. */
    $fdSuspBanner = '';
    $fdSecurityBanner = '';
    if (!is_admin_area() && function_exists('suspension_banner_html') && function_exists('current_user')) {
        $fdSuspUser = current_user();
        if ($fdSuspUser !== null && function_exists('user_is_suspended') && user_is_suspended($fdSuspUser)) {
            $fdSuspBanner = suspension_banner_html($fdSuspUser);
        }
        if ($fdSuspUser !== null && function_exists('fd_relative_request_path')
            && str_starts_with(fd_relative_request_path(), '/account/')
            && function_exists('fd_security_rotation_notice_html')) {
            $fdSecurityBanner = fd_security_rotation_notice_html($fdSuspUser);
        }
    }

    // Resolved before the first byte of output: the navigation asks whether somebody is signed in
    // to the console, and starting a session after output would not work.
    // The admin shell builds its own role-filtered menu; do not build a second copy of it.
    $nav = is_admin_area() ? '' : render_nav();

    // Mail links and private staff entries carry credentials. Do not forward them in a Referer,
    // including when the next request is for an image or page on this same origin.
    $fdAccountMailPage = function_exists('fd_relative_request_path')
        && in_array(fd_relative_request_path(), ['/account/verify.php', '/account/reset.php', '/account/password.php'], true);
    $fdPrivateEntry = $fdAccountMailPage || !empty($GLOBALS['FD_PRIVATE_PROVIDER_CALLBACK']) || !empty($GLOBALS['FD_ADMIN_GATE_PROMPT'])
        || (is_admin_area() && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'login.php');
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: ' . ($fdPrivateEntry ? 'no-referrer' : 'same-origin'));
        if ($fdPrivateEntry) {
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }
    }

    $siteTitle = setting_lang('site_title');
    if ($siteTitle === '') {
        $siteTitle = 'freedns.my';
    }
    $subtitle = setting_lang('site_subtitle');
    $fdPrivate = $fdAccountMailPage || is_admin_area() || (function_exists('fd_merchant_host') && fd_merchant_host());

    echo "<!DOCTYPE html>\n<html lang=\"" . h(lang()) . '"'
        . (is_admin_area() ? '' : ' class="theme-' . h(theme()) . '"') . ">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n";
    echo "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n";
    echo favicon_links() . "\n";
    echo '<meta name="robots" content="' . ($fdPrivate ? 'noindex,nofollow' : 'index,follow') . "\">\n";

    /*
     * A description for search engines. The back office and other private areas get none - they are noindex
     * anyway. For a public page it is built as "<page title> - <site description>", so interior pages do not
     * all carry exactly the same sentence; the site description itself is a setting, so it can be reworded
     * without touching code, and it follows the language of the page.
     */
    if (!$fdPrivate) {
        $fdDesc = trim((string)setting_lang('meta_description'));
        if ($fdDesc === '') {
            $fdDesc = function_exists('lang') && is_zh()
                ? 'freedns.my 免费二级域名注册局：免费申请域名、免费 DNS 解析，注册即可使用。'
                : 'freedns.my is a free second level domain registry: free names and free DNS hosting, ready as soon as you register.';
        }
        $fdTitle = trim((string)$title);
        if ($fdTitle !== '') {
            $fdDesc = $fdTitle . ' — ' . $fdDesc;
        }
        $fdDesc = function_exists('mb_substr') ? mb_substr($fdDesc, 0, 300) : substr($fdDesc, 0, 300);
        echo '<meta name="description" content="' . h($fdDesc) . "\">\n";

        // Only advertise equivalent pages, never a nonexistent wrapper or a chooser return URL.
        [$fdPage, $fdFilters] = lang_destination();
        if ($fdPage === lang_request_page()) {
            foreach (array_keys(fd_languages()) as $fdCode) {
                $fdHref = lang_destination_url($fdCode, $fdPage, $fdFilters);
                if ($fdHref !== '') {
                    echo '<link rel="alternate" hreflang="' . h($fdCode) . '" href="' . h($fdHref) . "\">\n";
                    if ($fdCode === 'en') {
                        echo '<link rel="alternate" hreflang="x-default" href="' . h($fdHref) . "\">\n";
                    }
                }
            }
        }
    }
    $fdDocTitle = $title;
    if (is_admin_area() && function_exists('admin_zh_text') && function_exists('admin_lang')
        && admin_lang() === 'zh') {
        $fdDocTitle = admin_zh_text((string)$title);
    }
    echo '<title>' . h($fdDocTitle) . ' &mdash; ' . h($siteTitle) . "</title>\n";
    echo "<style>\n" . page_css() . "</style>\n";
    // A page may attach a stylesheet of its own before the theme sheet.
    foreach ((array)($GLOBALS["FD_EXTRA_CSS"] ?? []) as $fdCssFile) {
        $fdCssPath = (defined("FD_ROOT") ? FD_ROOT : dirname(__DIR__)) . "/" . ltrim((string)$fdCssFile, "/");
        if (is_readable($fdCssPath)) {
            echo "<style>\n/* " . h((string)$fdCssFile) . ", inlined */\n" . (string)@file_get_contents($fdCssPath) . "\n</style>\n";
        } else {
            echo '<link rel="stylesheet" href="' . h(url((string)$fdCssFile)) . '">' . "\n";
        }
    }
    /* Which skin frames this page. Each skin owns its shell:
     *   modern2 - a full-width top bar, an optional console sidebar, then the card;
     *   vc      - the public site header and footer, a centred auth card, or the dark console shell;
     *   classic - the plain header the site has always printed.
     * The standalone 极简UI pages print their own frame and never reach page_header(). */
    $fdIsHome = trim($title) === '' || in_array(fd_relative_request_path(), ['/', '/index.php', '/home.php'], true);
    $fdVcSkin = function_exists('theme_active') && theme_active() === 'vc';
    $fdVcAdmin = $fdVcSkin && is_admin_area();
    $fdVcHome = $fdVcSkin && !$fdVcAdmin && $fdIsHome;
    $fdVcApp      = $fdVcSkin && !is_admin_area() && function_exists('vc_console_shell') && vc_console_shell();
    $fdVcAuth     = $fdVcSkin && !is_admin_area() && function_exists('vc_is_auth_page') && vc_is_auth_page();
    $fdUi2        = function_exists('theme_is_modern2') && theme_is_modern2();

    $publicShell = $fdVcSkin && !$fdVcAdmin && !$fdVcApp && !$fdVcAuth;
    // Merchant hosts or unknown routes retain all legacy components.
    $publicRoute = $publicShell ? ($fdPrivate ? '' : fd_relative_request_path()) : null;
    echo theme_head($publicRoute);
    if ($fdVcAdmin) {
        $workspaceCss = 'assets/admin-workspace.css';
        $version = (int)filemtime(FD_ROOT . '/' . $workspaceCss);
        echo '<link rel="stylesheet" href="' . h(app_base_url() . '/' . $workspaceCss . '?v=' . $version) . '">' . "\n";
    }
    echo theme_marker();
    echo "</head>\n<body class=\"" . h(theme_body_class()) . "\">\n";

    if ($fdVcAdmin) {
        ob_start();
        echo vc_admin_open($siteTitle, (string)$title);
        foreach (take_flashes() as $flash) {
            $type = in_array($flash['type'], ['info', 'ok', 'error'], true) ? $flash['type'] : 'info';
            echo '<div class="msg ' . $type . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">'
                . h((string)$flash['message']) . "</div>\n";
        }
        return;
    }
    if ($fdVcApp) {
        $GLOBALS['FD_VC_SHELL'] = true;
        echo vc_app_open($siteTitle, (string)$title);
    } elseif ($fdVcAuth && function_exists('vcs_auth_open')) {
        echo vcs_auth_open((string)$title);
    } elseif ($fdVcSkin && function_exists('vcs_site_header')) {
        echo '<a class="skip-link" href="#registry-main">' . h(t('public.skip')) . '</a>';
        if (function_exists('vcs_announcement')) {
            echo vcs_announcement();
        }
        echo vcs_site_header($siteTitle);
        echo '<main class="site-main" id="registry-main" tabindex="-1">' . "\n";
        echo '<div class="vc-container">' . "\n";
        if (!$fdVcHome && function_exists('vcs_page_head')) {
            echo vcs_page_head((string)$title, (string)$subtitle);
        }
        if (function_exists('maintenance_active') && maintenance_active()) {
            echo '<p class="msg error">'
                . h(function_exists('lang') && is_zh() ? '维护中：' : 'Maintenance: ')
                . nl2br(h(function_exists('maintenance_note') ? maintenance_note() : ''))
                . "</p>\n";
        }
        $fdScript = str_replace('\\\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (function_exists('api_maint_on') && api_maint_on() && str_contains($fdScript, '/account/api.php')) {
            echo '<div class="msg info"><strong>'
                . h(is_zh() ? '接口维护中' : 'The API is down for maintenance')
                . '</strong><br>' . nl2br(h(api_maint_note()))
                . (api_maint_until() !== ''
                    ? '<br><span class="small">' . h((is_zh() ? '预计恢复：' : 'Expected back: ') . api_maint_until()) . '</span>'
                    : '')
                . "</div>\n";
        }
    } else {
        /* UI 2.0: a full-width top bar, then the console sidebar (signed-in console pages only), then the card. */
        if ($fdUi2 && !is_admin_area()) {
            echo ui2_topbar($siteTitle, $nav);
            if (function_exists('vc_console_shell') && vc_console_shell()) {
                $GLOBALS['FD_UI2_SHELL'] = true;
                echo '<div class="ui2-shell">' . ui2_console_rail();
            }
        }
        echo "<div class=\"wrap\">\n";
        if ($fdUi2 && !is_admin_area()) {
            echo ui2_banner();
            if ($fdIsHome) {
                echo ui2_hero();
            }
        }

        /*
         * One <h1> per page, and it says what the page is about. On the home page that is the site name; on every
         * other page the page title becomes the h1 and the site name moves to the line underneath.
         */
        if ($fdIsHome) {
            echo '<h1><a href="' . h(url('index.php')) . '">' . h($siteTitle) . "</a></h1>\n";
        } else {
            echo '<h1>' . h($title) . "</h1>\n";
            echo '<p class="sub"><a href="' . h(url('index.php')) . '">' . h($siteTitle) . "</a></p>\n";
        }

        if (function_exists('lang_incomplete') && lang_incomplete()) {
            $fdNotice = [
                'zh'      => '本页面的部分内容尚未翻译，未翻译处显示英文。我们正在补全，欢迎帮忙。',
                'zh-hant' => '本頁面的部分內容尚未翻譯，未翻譯處顯示英文。我們正在補全，歡迎幫忙。',
                'ja'      => 'このページには未翻訳の部分があり、その部分は英語で表示されます。順次翻訳を進めています。',
                'ko'      => '이 페이지의 일부는 아직 번역되지 않아 영어로 표시됩니다. 번역을 진행 중입니다.',
                'ms'      => 'Sebahagian halaman ini belum diterjemah dan dipaparkan dalam bahasa Inggeris. '
                           . 'Terjemahan sedang diusahakan.',
            ][lang()] ?? '';
            if ($fdNotice !== '') {
                echo '<div class="msg info">' . h($fdNotice) . "</div>\n";
            }
        }

        // A notice while maintenance mode is on: visitors should know what is closed before they run into it.
        $fdScript = str_replace('\\\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (function_exists('api_maint_on') && api_maint_on() && str_contains($fdScript, '/account/api.php')) {
            echo '<div class="msg info"><strong>'
                . h(is_zh() ? '接口维护中' : 'The API is down for maintenance')
                . '</strong><br>' . nl2br(h(api_maint_note()))
                . (api_maint_until() !== ''
                    ? '<br><span class="small">' . h((is_zh() ? '预计恢复：' : 'Expected back: ') . api_maint_until()) . '</span>'
                    : '')
                . "</div>\n";
        }
        if (function_exists('maintenance_active') && maintenance_active()) {
            echo '<p class="msg error">'
                . h(function_exists('lang') && is_zh() ? '维护中：' : 'Maintenance: ')
                . nl2br(h(function_exists('maintenance_note') ? maintenance_note() : ''))
                . "</p>\n";
        }
        if ($subtitle !== '') {
            echo '<p class="sub">' . h($subtitle) . "</p>\n";
        }
        if ($fdUi2 && !is_admin_area()) {
            // The navigation is in the top bar; only the language and light/dark switches remain here.
            echo '<p class="nav">' . language_switcher() . ' &middot; ' . theme_switcher() . "</p>\n";
        } else {
            echo "<hr>\n<p class=\"nav\">" . $nav . "</p>\n";
            if (!is_admin_area()) {
                echo '<p class="nav">' . language_switcher() . ' &middot; ' . theme_switcher() . "</p>\n";
            }
            echo "<hr>\n";
        }

        if (is_admin_area()) {
            $admin = current_admin();
            if ($admin !== null) {
                echo '<p class="small">Signed in as <strong>' . h((string)$admin['username']) . '</strong>'
                    . ' &middot; last sign-in ' . h(format_date((string)($admin['last_login_at'] ?? ''))) . "</p>\n";
            }
        }

        // In UI 2.0 the <h1> already carries the page title, so interior pages do not repeat it as an <h2>.
        if (!$fdUi2 || $fdIsHome) {
            echo '<h2>' . h($title) . "</h2>\n";
        }
    }

    if ($fdSecurityBanner !== '') {
        echo $fdSecurityBanner;
    }
    if ($fdSuspBanner !== '') {
        echo $fdSuspBanner;
    }

    foreach (take_flashes() as $flash) {
        $type = in_array($flash['type'], ['info', 'ok', 'error'], true) ? $flash['type'] : 'info';
        echo '<div class="msg ' . $type . '">' . h((string)$flash['message']) . "</div>\n";
    }
}

function page_footer(): void
{
    if (is_admin_area() && function_exists('theme_active') && theme_active() === 'vc') {
        echo vc_admin_close();
        echo "</body>\n</html>\n";
        $fdAdminHtml = ob_get_clean();
        echo admin_zh_translate_html(is_string($fdAdminHtml) ? $fdAdminHtml : '');
        return;
    }

    $contact   = trim((string)setting('contact_email', ''));
    $siteTitle = setting_lang('site_title');
    if ($siteTitle === '') {
        $siteTitle = 'freedns.my';
    }
    $fdVcSkin = function_exists('theme_active') && theme_active() === 'vc' && !is_admin_area();
    $fdVcAuth = $fdVcSkin && function_exists('vc_is_auth_page') && vc_is_auth_page();

    if (!empty($GLOBALS['FD_VC_SHELL'])) {
        echo vc_app_close();             // .vc-body, .vc-main, .vc-app
    } elseif ($fdVcSkin) {
        if ($fdVcAuth && function_exists('vcs_auth_close')) {
            echo vcs_auth_close();
        } else {
            echo "</div>\n</main>\n";
            if (function_exists('vcs_footer')) {
                echo vcs_footer($siteTitle);
            }
        }
    } else {
        echo "<hr>\n<p class=\"small\">";
        echo t('footer.tagline', h($siteTitle));
        if ($contact !== '') {
            echo ' ' . t('footer.contact') . ' <a href="mailto:' . h($contact) . '">' . h($contact) . '</a>.';
        }
        echo ' ' . t('footer.generated', h(date('Y-m-d H:i')), h(date_default_timezone_get()));
        echo "</p>\n";
        if (!is_admin_area()) {
            // A second switch at the bottom, so a long page does not have to be scrolled back up.
            $fdUiLinks = function_exists('vcs_interface_links') ? vcs_interface_links() : '';
            echo '<p class="nav"><a href="' . h(url('prs.php')) . '">' . h(is_zh() ? 'PR 讨论' : 'PR discussions') . '</a> &middot; '
                . ($fdUiLinks !== '' ? $fdUiLinks . ' &middot; ' : '') . theme_switcher() . "</p>\n";
        }
        echo "</div>\n";          // .wrap
        if (!empty($GLOBALS['FD_UI2_SHELL'])) {
            echo "</div>\n";          // .ui2-shell: the console menu plus the page
            $GLOBALS['FD_UI2_SHELL'] = false;
        }
    }
    if (!is_admin_area()
        && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'chat.php'
        && function_exists('chat_widget_html')) {
        // On credential forms, support must not obscure controls or load a chat script
        // next to a mail token. Keep the ordinary, script-free support route available.
        $fdEntry = vc_is_auth_page() || (function_exists('fd_relative_request_path')
            && in_array(fd_relative_request_path(), ['/totp.php', '/account/password.php'], true));
        if (!$fdEntry) {
            echo chat_widget_html();
        } elseif (!$fdVcAuth && !fd_merchant_host() && chat_enabled() && fd_relative_request_path() !== '/totp.php') {
            echo '<p class="af-support"><a href="' . h(url('chat.php')) . '">' . h(t('chat.heading')) . '</a></p>';
        }
    }
    echo "</body>\n</html>\n";
}

/** Renders administrator-editable plain text without interpreting any markup. */
function text_block(string $text): string
{
    return '<pre class="wrap">' . h($text) . '</pre>';
}

function error_list(array $errors): string
{
    if ($errors === []) {
        return '';
    }
    $html = '<div class="msg error"><strong>' . h(t('error.list_title')) . '</strong><ul>';
    foreach ($errors as $error) {
        $html .= '<li>' . h((string)$error) . '</li>';
    }

    return $html . '</ul></div>';
}
