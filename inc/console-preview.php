<?php
declare(strict_types=1);

/**
 * freedns.my - the Preview console: a lighter shell that keeps only the everyday pages, plus the
 * standalone "NEW UI" visual prototype (a Cloudflare-style test interface, currently hidden from
 * Preview and limited to an internal allow-list).
 *
 * The full Modern UI console stays exactly as it is. A holder can switch to Preview from the
 * "Preview" pill in the top bar (and back again). The simple console keeps: the domain overview
 * (registration, record changes and name servers), DDNS, transfers, account details + password,
 * site messages and the AI partner link. Everything else remains in the full console.
 *
 * The choice is a browser cookie (`fd_console_mode=preview|new`) so one click persists across pages;
 * `?console=preview|full` stores it and redirects back to the same address. Only the console
 * (/account/) reads it. `new` is the hidden Cloudflare-style test UI at /account/new-ui.php.
 */

const FD_CONSOLE_MODE_COOKIE = 'fd_console_mode';

/** The console pages that exist in Preview; every other /account/ page is full-console only. */
function fd_console_preview_allowed_pages(): array
{
    return ['index', 'domains', 'new-domain', 'manage', 'nameservers', 'ddns', 'transfers', 'profile', 'password', 'messages', 'logout'];
}

/**
 * Who may open the hidden NEW UI prototype?
 *
 * It is deliberately NOT in the Preview menu at the moment. Only administrators (admin session),
 * the operator's current accounts, and any ids added to the `new_ui_users` setting (comma separated)
 * may open /account/new-ui.php directly. Everybody else is sent back to the normal console.
 */
function fd_console_new_allowed(?array $user = null): bool
{
    if (function_exists('is_admin') && is_admin()) {
        return true;
    }
    if ($user === null && function_exists('current_user')) {
        $user = current_user();
    }
    if (!is_array($user) || (int)($user['id'] ?? 0) <= 0) {
        return false;
    }

    /* 2 = peng, 15521 = user94, 16031 = alex913069. Keep this list in sync with the operator's accounts. */
    $ids = [2, 15521, 16031];
    if (function_exists('setting')) {
        $extra = trim((string)setting('new_ui_users', ''));
        if ($extra !== '') {
            foreach (preg_split('/[\s,]+/', $extra) ?: [] as $one) {
                if (ctype_digit($one)) {
                    $ids[] = (int)$one;
                }
            }
        }
    }

    return in_array((int)$user['id'], $ids, true);
}

/** The stored console mode: 'preview', 'new' (the Cloudflare-style test UI), or 'full'. */
function fd_console_mode(): string
{
    if (($GLOBALS['FD_CONSOLE_MODE_OVERRIDE'] ?? '') === 'new') {
        return fd_console_new_allowed() ? 'new' : 'full';
    }

    $stored = strtolower(trim((string)($_COOKIE[FD_CONSOLE_MODE_COOKIE] ?? '')));
    if (!in_array($stored, ['preview', 'new'], true)) {
        return 'full';
    }
    if (function_exists('is_admin_area') && is_admin_area()) {
        return 'full';
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (!str_contains($script, '/account/')) {
        return 'full';
    }
    $base = basename($script, '.php');
    /* NEW UI is a standalone hidden page now: a stale `new` cookie must not hijack the normal console. */
    if ($stored === 'new') {
        return ($base === 'new-ui' && fd_console_new_allowed()) ? 'new' : 'full';
    }
    /* Sign-in and callback pages belong to the public / auth shell, never to Preview or NEW UI. */
    if (in_array($base, ['login', 'register', 'forgot', 'reset', 'verify', 'logout',
        'vcci-callback', 'nodeloc-callback', 'github', 'cloudflare-callback', 'zerexa-callback'], true)) {
        return 'full';
    }

    return $stored === 'preview' ? 'preview' : 'full';
}

/** True while the holder is viewing the simple Preview console. */
function fd_console_preview_active(): bool
{
    return fd_console_mode() === 'preview';
}

/** True while the holder is viewing the standalone NEW UI test interface. */
function fd_console_new_active(): bool
{
    return fd_console_mode() === 'new';
}

/** Store a mode cookie without redirecting (used by new-ui.php so direct links stay in NEW UI). */
function fd_console_store_mode(string $mode): void
{
    $cookieValue = $mode === 'preview' ? 'preview' : ($mode === 'new' ? 'new' : '');
    $options = [
        'expires'  => $cookieValue !== '' ? time() + 60 * 60 * 24 * 30 : time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'secure'   => function_exists('request_is_https') ? request_is_https() : false,
        'samesite' => 'Lax',
    ];
    setcookie(FD_CONSOLE_MODE_COOKIE, $cookieValue, $options);
    $_COOKIE[FD_CONSOLE_MODE_COOKIE] = $cookieValue;
}

/** Make this request (and subsequent ones) use NEW UI. Called before require_user() on new-ui.php. */
function fd_console_force_new_mode(): void
{
    if (!fd_console_new_allowed()) {
        return;
    }
    $GLOBALS['FD_CONSOLE_MODE_OVERRIDE'] = 'new';
    fd_console_store_mode('new');
}

/**
 * Stores ?console=preview|full and returns to the same page without the parameter.
 * Called from the bootstrap, before any output.
 */
function fd_apply_console_mode_switch(): void
{
    if (!isset($_GET['console'])) {
        return;
    }
    $value = strtolower(trim((string)$_GET['console']));
    if (!in_array($value, ['preview', 'new', 'full'], true)) {
        return;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (!str_contains($script, '/account/') || (function_exists('is_admin_area') && is_admin_area())) {
        return;
    }
    if ($value === 'new' && !fd_console_new_allowed()) {
        return;   // the prototype is hidden; ignore stale or hand-made ?console=new links
    }

    fd_console_store_mode($value);

    $path  = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $parts = parse_url($path);
    $query = [];
    if (isset($parts['query'])) {
        parse_str((string)$parts['query'], $query);
        unset($query['console']);
    }
    $target = (string)($parts['path'] ?? '/');
    $pathOf = static fn(string $href): string => (string)(parse_url($href, PHP_URL_PATH) ?? '/');
    if ($value === 'new') {
        $target = $pathOf(url('account/new-ui.php'));
    }
    /* Leaving NEW UI for the full dashboard always goes to the console index; new-ui.php would
     * otherwise re-enter NEW UI mode on the next request. */
    if ($value === 'full' && basename($target) === 'new-ui.php') {
        $target = $pathOf(url('account/index.php'));
    }
    if ($query !== []) {
        $target .= '?' . http_build_query($query);
    }
    header('Location: ' . safe_relative_url($target, '/'), true, 303);
    exit;
}

/** Keeps full-console pages out of the simple console, with a hint about the switch. */
function fd_console_preview_guard(array $user): void
{
    if (!fd_console_preview_active()) {
        return;
    }
    $base = basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '.php');
    if (in_array($base, fd_console_preview_allowed_pages(), true)) {
        return;
    }
    if (function_exists('flash')) {
        flash(function_exists('is_zh') && is_zh()
            ? '这个功能只在完整版控制台中提供。点击右上角 Preview，选择「返回完整版」即可。'
            : 'That page lives in the full console. Open Preview in the top bar and choose "Back to full dashboard".', 'info');
    }
    redirect(url('account/index.php'));
}

/** The mailto link behind "Give feedback". */
function fd_preview_feedback_url(): string
{
    $email = trim((string)setting('contact_email', 'hostmaster@freedns.my'));
    if ($email === '') {
        $email = 'hostmaster@freedns.my';
    }
    $zh = function_exists('is_zh') && is_zh();
    $mode = fd_console_mode();
    $label = $mode === 'new' ? 'NEW UI' : 'Preview';
    $subject = $zh ? $label . ' 反馈' : $label . ' feedback';
    $body = $zh ? "我在使用 {$label}，想反馈：\n\n页面：\n" : "I am using {$label} and would like to give feedback:\n\nPage:\n";

    return 'mailto:' . $email . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode($body);
}

/**
 * The "Preview" pill and its dropdown, shared by the full top bar and the Preview header.
 * The label stays "Preview" like the reference; the first item enters or leaves the simple console.
 */
function fd_preview_switcher_html(): string
{
    $zh = function_exists('is_zh') && is_zh();
    $mode = fd_console_mode();
    $active = $mode !== 'full';
    $isNew = $mode === 'new';
    $enterPreview = url('account/index.php?console=preview');
    $exitFull     = url('account/index.php?console=full');
    $caret = function_exists('vcs_icon') ? vcs_icon('chevron', 'fd-preview-caret') : '<span class="fd-preview-caret" aria-hidden="true">▾</span>';
    $summary = $isNew ? 'NEW UI' : 'Preview';

    $items = [];
    if ($mode === 'full') {
        $items[] = [$enterPreview, $zh ? '试用新版简洁界面' : 'Try the new dashboard'];
    } else {
        $items[] = [$exitFull, $zh ? '返回完整版' : 'Back to full dashboard'];
    }
    if ($mode === 'new') {
        $items[] = [$enterPreview, $zh ? '返回 Preview 简洁版' : 'Back to the Preview console'];
    }
    $items[] = [fd_preview_feedback_url(), $zh ? '提供反馈' : 'Give feedback'];

    $menu = '';
    foreach ($items as [$href, $labelText]) {
        $menu .= '<a role="menuitem" href="' . h($href) . '">' . h($labelText) . '</a>';
    }

    return '<details class="fd-preview-switch' . ($active ? ' is-on' : '') . '">'
        . '<summary aria-label="' . h($zh ? '切换 Preview / NEW UI' : 'Switch Preview / NEW UI') . '">'
        . '<span>' . h($summary) . '</span>' . $caret . '</summary>'
        . '<div class="fd-preview-menu" role="menu">' . $menu . '</div></details>'
        . '<script>(function(){var s=document.currentScript,d=s&&s.previousElementSibling;'
        . 'if(!d||!d.classList||!d.classList.contains("fd-preview-switch"))return;'
        . 'document.addEventListener("click",function(e){if(d.open&&!d.contains(e.target))d.open=false;});})();</script>';
}

/** The Preview page heading, for pages whose full-console title only lives in the top bar. */
function fd_console_preview_page_head(string $title, string $subtitle = ''): string
{
    return '<div class="vc-page-head fd-preview-page-head"><div><h1>' . h($title) . '</h1>'
        . ($subtitle !== '' ? '<p class="sub">' . h($subtitle) . '</p>' : '')
        . '</div></div>';
}

/** Small tabs that keep account details and the password page one click apart in Preview. */
function fd_console_preview_account_tabs(string $active): string
{
    $zh = function_exists('is_zh') && is_zh();
    $items = [
        'profile'  => [$zh ? '账户详情' : 'Account details', url('account/profile.php')],
        'password' => [$zh ? '密码更改' : 'Password', url('account/password.php')],
    ];
    $out = '<nav class="fd-preview-tabs" aria-label="' . h($zh ? '账户' : 'Account') . '">';
    foreach ($items as $key => [$label, $href]) {
        $out .= '<a href="' . h($href) . '"' . ($key === $active ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }

    return $out . '</nav>';
}

/** Opens the Preview shell (header + main). Content and flashes then render inside .vc-body. */
function fd_console_preview_open(string $siteTitle, string $title): string
{
    $zh   = function_exists('is_zh') && is_zh();
    $user = function_exists('current_user') ? current_user() : null;
    $name = $user !== null ? (string)($user['username'] ?? '') : '';
    $here = basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '.php');
    $group = match ($here) {
        'ddns' => 'ddns',
        'transfers' => 'transfers',
        'profile', 'password' => 'account',
        'messages' => 'messages',
        default => 'overview',
    };

    $unread = 0;
    if ($user !== null && function_exists('site_message_counts')) {
        $counts = site_message_counts((int)$user['id']);
        $unread = (int)($counts['unread'] ?? 0);
    }

    $logo = app_base_url() . '/assets/logo.png'
        . (is_file(FD_ROOT . '/assets/logo.png') ? '?v=' . (int)filemtime(FD_ROOT . '/assets/logo.png') : '');

    $nav = [
        ['overview', url('account/index.php'), $zh ? '域名概览' : 'Overview'],
        ['ddns', url('account/ddns.php'), 'DDNS'],
        ['transfers', url('account/transfers.php'), $zh ? '转移域名' : 'Transfers'],
        ['prs', url('prs.php'), $zh ? 'PR 讨论' : 'PRs'],
        ['account', url('account/profile.php'), $zh ? '账户详情' : 'Account'],
        ['messages', url('account/messages.php'), $zh ? '站内信' : 'Messages'],
    ];

    $out = '<div class="fd-preview">';
    $out .= '<header class="fd-preview-header"><div class="fd-preview-header-inner">';
    $out .= '<a class="fd-preview-brand" href="' . h(url('account/index.php')) . '">'
        . '<span class="vc-logo-mark"><img src="' . h($logo) . '" width="26" height="26" alt="" decoding="async"></span>'
        . '<span class="fd-preview-brand-text">' . h($siteTitle) . '</span></a>';

    $out .= '<nav class="fd-preview-nav" aria-label="' . h($zh ? '简洁版控制台' : 'Preview console') . '">';
    foreach ($nav as [$key, $href, $label]) {
        $out .= '<a href="' . h($href) . '"' . ($group === $key ? ' class="is-active" aria-current="page"' : '') . '>'
            . h($label);
        if ($key === 'messages' && $unread > 0) {
            $out .= '<span class="fd-preview-nav-count">' . ($unread > 99 ? '99+' : (string)$unread) . '</span>';
        }
        $out .= '</a>';
    }
    $out .= '<a class="fd-preview-nav-ext" href="https://nun.loc.cc" target="_blank" rel="noopener noreferrer"'
        . ' title="' . h($zh ? 'AI 中转站（合作）· 在新标签页打开' : 'AI Gateway (partner) - opens in a new tab') . '">AI'
        . (function_exists('vcs_icon') ? vcs_icon('arrow', 'fd-preview-nav-arrow') : '') . '</a>';
    $out .= '</nav>';

    $themeNow = function_exists('theme') ? theme() : 'auto';
    $themeHref = function_exists('theme_switch_url') ? theme_switch_url($themeNow === 'dark' ? 'light' : 'dark') : '#';
    $themeLabel = $themeNow === 'dark' ? ($zh ? '切换到浅色' : 'Switch to light') : ($zh ? '切换到深色' : 'Switch to dark');
    $themeIcon = function_exists('vcs_icon') ? vcs_icon($themeNow === 'dark' ? 'sun' : 'moon') : '';

    $out .= '<div class="fd-preview-actions">'
        . (function_exists('site_message_bell_html') ? site_message_bell_html() : '')
        . fd_preview_switcher_html()
        . '<a class="fd-preview-iconbtn" href="' . h($themeHref) . '" title="' . h($themeLabel) . '" aria-label="' . h($themeLabel) . '">' . $themeIcon . '</a>'
        . ($name !== ''
            ? '<a class="fd-preview-avatar" href="' . h(url('account/profile.php')) . '" title="' . h($name) . '">'
                . h(mb_strtoupper(mb_substr($name, 0, 1))) . '</a>'
            : '')
        . '<a class="fd-preview-signout" href="' . h(url('account/logout.php')) . '">' . h($zh ? '退出' : 'Sign out') . '</a>'
        . '</div>';
    $out .= '</div></header>';
    $out .= '<main class="fd-preview-main"><div class="vc-body fd-preview-body">';

    return $out;
}

/** Closes the Preview shell and adds the small reminder about the full console. */
function fd_console_preview_close(): string
{
    $zh = function_exists('is_zh') && is_zh();
    $full = url('account/index.php?console=full');

    return '</div>'
        . '<footer class="fd-preview-foot">'
        . '<span>' . h($zh ? 'Preview 简洁版' : 'Preview console') . ' &middot; '
        . '<a href="' . h(url('account/logout.php')) . '">' . h($zh ? '退出登录' : 'Sign out') . '</a></span>'
        . '<span>' . h($zh ? '需要 API、开放平台、两步验证等更多功能？' : 'Need API tokens, the open platform, two-factor and more?')
        . ' <a href="' . h($full) . '">' . h($zh ? '返回完整版' : 'Back to full dashboard') . '</a></span>'
        . '</footer></main></div>' . "\n";
}

/**
 * The simplified overview: registration, pending record changes, name servers and the names
 * themselves. Built from the same rows the full dashboard uses, so nothing is a second truth.
 */
function fd_console_preview_overview(array $user, array $domains, array $counts = []): string
{
    $zh = function_exists('is_zh') && is_zh();
    $all = 0;
    $active = 0;
    $pending = 0;
    $suspended = 0;
    $changes = 0;
    $records = 0;
    $delegated = 0;
    $defaultNs = 0;
    $changedDomains = [];
    $delegatedDomains = [];
    foreach ($domains as $d) {
        $all++;
        $status = (string)($d['status'] ?? '');
        $records += (int)($d['record_count'] ?? 0);
        $changes += (int)($d['change_count'] ?? 0);
        if ($status === 'active') {
            $active++;
            if (!empty($d['delegated'])) {
                $delegated++;
                $delegatedDomains[] = $d;
            } else {
                $defaultNs++;
            }
        } elseif ($status === 'pending') {
            $pending++;
        } elseif ($status === 'suspended') {
            $suspended++;
        }
        if ((int)($d['change_count'] ?? 0) > 0) {
            $changedDomains[] = $d;
        }
    }
    usort($changedDomains, static fn(array $a, array $b): int => (int)$b['change_count'] <=> (int)$a['change_count']);

    $pillClass = static function (string $status): string {
        return match ($status) {
            'active' => 'vc-pill-ok',
            'pending' => 'vc-pill-warn',
            'rejected' => 'vc-pill-err',
            default => 'vc-pill-muted',
        };
    };

    $username = (string)($user['username'] ?? '');
    $out = '<div class="vc-dashboard fd-preview-dashboard">';
    $out .= '<div class="vc-page-head fd-preview-page-head"><div>'
        . '<div class="fd-preview-kicker"><span class="fd-preview-badge">Preview</span>'
        . '<span>' . h($zh ? '简洁版控制台' : 'Simple console') . '</span></div>'
        . '<h1>' . h($zh ? '域名概览' : 'Overview') . '</h1>'
        . '<p class="sub">' . h($zh
            ? '欢迎回来' . ($username !== '' ? '，' . $username : '') . '。注册、记录更改和 NS 更改，都集中在这里。'
            : 'Welcome back' . ($username !== '' ? ', ' . $username : '') . '. Registration, record changes and name servers in one place.') . '</p>'
        . '</div>'
        . '<a class="btn btn-primary" href="' . h(url('account/new-domain.php')) . '">'
        . h($zh ? '+ 注册域名' : '+ Register a domain') . '</a></div>';

    /* ---- three quick cards: register / changes / name servers ------------------------------ */
    $out .= '<div class="fd-preview-quick-grid">';

    $out .= '<section class="fd-preview-quick">'
        . '<div class="fd-preview-quick-top"><span class="fd-preview-quick-icon">'
        . (function_exists('vcs_icon') ? vcs_icon('globe') : '#') . '</span>'
        . '<span class="fd-preview-quick-kicker">' . h($zh ? '注册' : 'Register') . '</span></div>'
        . '<div class="fd-preview-quick-num">' . $all . '<small>' . h($zh ? '个域名' : 'domain(s)') . '</small></div>'
        . '<p class="fd-preview-quick-meta">' . h($zh
            ? $active . ' 个已生效 · ' . $pending . ' 个审核中' . ($suspended > 0 ? ' · ' . $suspended . ' 个暂停' : '')
            : $active . ' active · ' . $pending . ' pending' . ($suspended > 0 ? ' · ' . $suspended . ' suspended' : '')) . '</p>'
        . '<div class="fd-preview-quick-actions">'
        . '<a class="btn btn-primary btn-sm" href="' . h(url('account/new-domain.php')) . '">'
        . h($zh ? '注册新域名' : 'Register a domain') . '</a>'
        . (((int)($counts['pending'] ?? 0) > 0)
            ? '<a class="btn btn-outline btn-sm" href="' . h(url('account/domains.php')) . '">'
                . h($zh ? '查看审核中' : 'View pending') . '</a>'
            : '')
        . '</div></section>';

    $changeChips = '';
    foreach (array_slice($changedDomains, 0, 4) as $d) {
        $changeChips .= '<a class="fd-preview-chip" href="' . h(url('account/manage.php?id=' . (int)$d['id'])) . '">'
            . h((string)$d['name']) . ' <b>' . (int)$d['change_count'] . '</b></a>';
    }
    if (count($changedDomains) > 4) {
        $changeChips .= '<span class="fd-preview-chip fd-preview-chip-muted">+' . (count($changedDomains) - 4) . '</span>';
    }
    $out .= '<section class="fd-preview-quick">'
        . '<div class="fd-preview-quick-top"><span class="fd-preview-quick-icon">'
        . (function_exists('vcs_icon') ? vcs_icon('dns') : '#') . '</span>'
        . '<span class="fd-preview-quick-kicker">' . h($zh ? '更改' : 'Changes') . '</span></div>'
        . '<div class="fd-preview-quick-num">' . $changes . '<small>' . h($zh ? '项待处理' : 'pending') . '</small></div>'
        . '<p class="fd-preview-quick-meta">' . h($changes > 0
            ? ($zh ? '这些域名的解析更改正在等待发布：' : 'Record changes waiting to go live:')
            : ($zh ? '没有待处理的解析更改。' : 'No pending record changes.')) . '</p>'
        . ($changeChips !== '' ? '<div class="fd-preview-quick-list">' . $changeChips . '</div>' : '')
        . '<div class="fd-preview-quick-actions">'
        . '<a class="btn btn-outline btn-sm" href="' . h(url('account/domains.php')) . '">'
        . h($zh ? '管理解析' : 'Manage records') . '</a></div></section>';

    $nsChips = '';
    foreach (array_slice($delegatedDomains, 0, 4) as $d) {
        $nsChips .= '<a class="fd-preview-chip" href="' . h(url('account/nameservers.php?domain=' . (int)$d['id'])) . '">'
            . h((string)$d['name']) . '</a>';
    }
    if (count($delegatedDomains) > 4) {
        $nsChips .= '<span class="fd-preview-chip fd-preview-chip-muted">+' . (count($delegatedDomains) - 4) . '</span>';
    }
    $out .= '<section class="fd-preview-quick">'
        . '<div class="fd-preview-quick-top"><span class="fd-preview-quick-icon">'
        . (function_exists('vcs_icon') ? vcs_icon('shield') : '#') . '</span>'
        . '<span class="fd-preview-quick-kicker">' . h($zh ? 'NS 更改' : 'Name servers') . '</span></div>'
        . '<div class="fd-preview-quick-num">' . $delegated . '<small>' . h($zh ? '个自定义 NS' : 'custom NS') . '</small></div>'
        . '<p class="fd-preview-quick-meta">' . h($zh
            ? $defaultNs . ' 个使用注册局默认解析'
            : $defaultNs . ' on registry DNS') . '</p>'
        . ($nsChips !== '' ? '<div class="fd-preview-quick-list">' . $nsChips . '</div>' : '')
        . '<div class="fd-preview-quick-actions">'
        . '<a class="btn btn-outline btn-sm" href="' . h(url('account/nameservers.php')) . '">'
        . h($zh ? '更改 NS' : 'Change NS') . '</a></div></section>';

    $out .= '</div>';

    /* ---- domain table ---------------------------------------------------------------------- */
    $visible = array_slice($domains, 0, 10);
    $more = $all > count($visible);
    $out .= '<div class="vc-card fd-preview-table-card"><div class="vc-card-head">'
        . '<h2>' . h($zh ? '我的域名' : 'My domains') . '</h2>'
        . '<span class="fd-preview-card-tools"><span class="small">' . $all . ' ' . h($zh ? '个域名' : 'name(s)')
        . ' · ' . $records . ' ' . h($zh ? '条记录' : 'record(s)') . '</span>'
        . '<a class="btn btn-outline btn-sm" href="' . h(url('account/domains.php')) . '">'
        . h($zh ? '全部域名' : 'All domains') . '</a></span></div>';

    if ($domains === []) {
        $out .= '<div class="vc-card-body"><div class="vc-empty">'
            . '<strong>' . h($zh ? '还没有域名' : 'No domains yet') . '</strong>'
            . '<p>' . h($zh ? '选一个后缀，填个名字，几秒钟就能用。' : 'Pick a suffix, choose a name, and it is live in seconds.') . '</p>'
            . '<p><a class="btn btn-primary btn-sm" href="' . h(url('account/new-domain.php')) . '">'
            . h($zh ? '注册一个' : 'Register one') . '</a></p></div></div>';
    } else {
        $out .= '<div class="fd-preview-table-wrap"><table class="fd-preview-table"><thead><tr>'
            . '<th>' . h($zh ? '域名' : 'Domain') . '</th>'
            . '<th>' . h($zh ? '记录' : 'Records') . '</th>'
            . '<th>' . h($zh ? '待处理更改' : 'Pending changes') . '</th>'
            . '<th>' . h($zh ? '名称服务器' : 'Name servers') . '</th>'
            . '<th></th></tr></thead><tbody>';
        foreach ($visible as $d) {
            $status = (string)($d['status'] ?? '');
            $id = (int)$d['id'];
            $name = (string)($d['name'] ?? '');
            $zone = (string)($d['zone'] ?? '');
            $isActive = $status === 'active';
            $isPending = $status === 'pending';
            $chg = (int)($d['change_count'] ?? 0);
            $rec = (int)($d['record_count'] ?? 0);
            $canNs = $isActive && function_exists('ns_zone_allows') && ns_zone_allows($zone)
                && !(function_exists('zone_dns_frozen') && zone_dns_frozen($zone));

            $out .= '<tr><td><div class="fd-preview-domain"><strong>' . h($name) . '</strong>'
                . '<span class="vc-pill ' . $pillClass($status) . '">' . h(function_exists('status_text') ? status_text($status) : $status) . '</span></div>'
                . '<div class="small">' . h($zh ? '注册于 ' : 'Registered ') . h(format_date((string)($d['created_at'] ?? ''))) . '</div></td>';
            $out .= '<td data-label="' . h($zh ? '记录' : 'Records') . '">' . $rec . '</td>';
            $out .= '<td data-label="' . h($zh ? '待处理更改' : 'Pending changes') . '">' . ($chg > 0
                ? '<span class="vc-pill vc-pill-warn">' . $chg . '</span>'
                : '<span class="fd-preview-dash">—</span>') . '</td>';
            if ($isActive && !empty($d['delegated'])) {
                $firstNs = trim((string)strtok((string)($d['nameservers'] ?? ''), "\r\n"));
                $out .= '<td data-label="' . h($zh ? '名称服务器' : 'Name servers') . '"><span class="vc-pill vc-pill-warn">' . h($zh ? '自定义' : 'Custom') . '</span>'
                    . ($firstNs !== '' ? '<div class="small fd-preview-ns">' . h($firstNs) . '</div>' : '') . '</td>';
            } elseif ($isActive) {
                $out .= '<td data-label="' . h($zh ? '名称服务器' : 'Name servers') . '"><span class="vc-pill vc-pill-muted">' . h($zh ? '注册局默认' : 'Registry DNS') . '</span></td>';
            } else {
                $out .= '<td data-label="' . h($zh ? '名称服务器' : 'Name servers') . '"><span class="fd-preview-dash">—</span></td>';
            }
            $actions = '';
            if ($isActive || $isPending) {
                $actions .= '<a class="btn btn-outline btn-sm" href="' . h(url('account/manage.php?id=' . $id)) . '">'
                    . h($zh ? '解析 / 更改' : 'Records') . '</a>';
            }
            if ($canNs) {
                $actions .= '<a class="btn btn-outline btn-sm" href="' . h(url('account/nameservers.php?domain=' . $id)) . '">NS</a>';
            }
            $out .= '<td class="actions">' . ($actions !== '' ? $actions : '<span class="fd-preview-dash">—</span>') . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
        if ($more && !empty($visible)) {
            $out .= '<div class="vc-card-body fd-preview-more"><a href="' . h(url('account/domains.php')) . '">'
                . h($zh ? '查看全部 ' . $all . ' 个域名' : 'View all ' . $all . ' domains') . ' →</a></div>';
        }
    }
    $out .= '</div></div>';

    return $out;
}
