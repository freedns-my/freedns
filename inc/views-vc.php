<?php
declare(strict_types=1);

/**
 * freedns.my - the vc skin's page builders (register.vc.ci visual language).
 *
 * WHAT THIS FILE IS
 *   A pure string-building library. Every function returns HTML as a string and prints nothing: no
 *   <!doctype>, no <head>, no echo, no redirect, no session start, no database write. The page scripts
 *   and inc/views.php stay in charge of the document, the headers and the page-specific content.
 *   The markup uses the class names of register.vc.ci (see _recon/vc_ci_report.md sections 2.6 and 4.6);
 *   assets/theme-vc-site.css owns the styling. No JavaScript, no external fonts, no images: icons are
 *   inline 24x24 SVG stroke paths, and <details> carries every disclosure.
 *
 * FUNCTIONS
 *   vcs_announcement()                       collapsible site announcement bar (setting "announcement")
 *   vcs_site_header($siteTitle)              white sticky public header: logo, menu, language, theme, sign in
 *   vcs_hero($siteTitle, $domains, $zones)   home hero: eyebrow, two-line H1, lede, availability form,
 *                                            name counter, three checkmarks and four statistics
 *   vcs_features()                           "why freedns.my" - three feature cards
 *   vcs_steps()                              "how it works" - three numbered steps
 *   vcs_dns_band()                           copy on the left, pseudo terminal with a dig example on the right
 *   vcs_faq($limit = 6)                      FAQ accordions, database rows first, six built-in answers as fallback
 *   vcs_cta()                                blue call-to-action band with the registration button
 *   vcs_landing($siteTitle)                  the whole home page body: hero + features + steps + dns band +
 *                                            suffix directory (vc_directory() when it exists) + FAQ + CTA
 *   vcs_footer($siteTitle)                   four-column footer, contact line, three-interface switch, theme
 *                                            and language links
 *   vcs_auth_open($title, $subtitle, $kicker)  opening of the auth card layout (login/register/forgot/...)
 *   vcs_auth_close()                         closed auth card, auth-foot line; used with vcs_auth_open()
 *   vcs_page_head($title, $sub, $kicker)     shared .section-head for public interior pages
 *   vcs_console_page_head($title, $sub, $actionsHtml)  .vc-page-head for console pages
 *   vcs_tokens_help()                        optional collapsible token cheat sheet for the operator (no UI)
 *
 * HOW inc/views.php WIRES IT (done by the integrator, not here)
 *   1. require_once FD_INC . '/views-vc.php';   after inc/views.php (or from the bootstrap), so the
 *      h()/url()/is_zh()/setting_lang()/zone_list()/db_value() helpers are already defined.
 *   2. page_footer() of the vc skin echoes vcs_footer($siteTitle); page_header() echoes
 *      vcs_announcement() + vcs_site_header($siteTitle) for public pages. Both replace their current
 *      vc_site_header()/vc_site_footer() output without touching any other skin.
 *   3. index.php / home.php: after page_header(), echo vcs_landing(setting_lang('site_title')).
 *   4. account/login.php, register.php, forgot.php, reset.php, verify.php: after page_header() echo
 *      vcs_auth_open(...); then the existing form; then echo vcs_auth_close(). The builders print no
 *      document tags, so the classic page frame stays valid around them.
 *   5. Public interior pages (whois/status/doc/domains/faq/about/legal/...): echo vcs_page_head(...)
 *      before the content. Console pages: echo vcs_console_page_head(...) in place of the old heading.
 *
 * SAFETY RULES FOLLOWED HERE
 *   - every project helper that may not be loaded is called behind function_exists(), every query is
 *     wrapped in try/catch, and an empty array / missing table degrades to a sensible fallback;
 *   - every generated URL goes through url() (or the existing theme/language switches); external
 *     links (Telegram, QQ) are the only literals, escaped with h();
 *   - every dynamic value is escaped with h(); only markup built in this file (or passed as
 *     $actionsHtml by the caller) is printed raw;
 *   - all wording is original bilingual copy, chosen with is_zh(); other languages fall back to English
 *     and no inc/lang key is added or required in this round.
 *
 * The footer offers the two interfaces that remain: the Modern UI and the classic interface.
 */

/* ------------------------------------------------------------------ *
 * Small shared helpers (internal to this file, still vcs_ prefixed)   *
 * ------------------------------------------------------------------ */

/** Is the page being read in Chinese? Traditional Chinese counts as Chinese, as on the rest of the site. */
function vcs_zh(): bool
{
    return function_exists('is_zh') && is_zh();
}

/** Absolute URL of a site page, with a guard for the unlikely case that url() is not loaded yet. */
function vcs_url(string $path = ''): string
{
    if (function_exists('url')) {
        return url($path);
    }

    return '/' . ltrim($path, '/');
}

/** The escaped HTML of a translated pair: Chinese when the page is Chinese, English for every other language. */
function vcs_t(string $zh, string $en): string
{
    return h(vcs_zh() ? $zh : $en);
}

/** Truncate a plain-text string without breaking UTF-8; an ellipsis marks the cut. */
function vcs_clip(string $text, int $limit): string
{
    $flat  = preg_replace('/\s+/u', ' ', $text);
    $text  = trim($flat === null ? $text : $flat);
    $limit = max(1, $limit);
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $limit, 'UTF-8')) . '…';
    }
    if (strlen($text) <= $limit) {
        return $text;
    }

    return rtrim(substr($text, 0, $limit)) . '...';
}

/**
 * One inline 24x24 stroke icon. The path data lives here, so no page downloads anything and the icon
 * inherits the colour of the link or button it sits in.
 */
function vcs_icon(string $name, string $class = 'vcs-ico'): string
{
    $paths = [
        'check'   => '<path d="M20 6 9 17l-5-5"/>',
        'arrow'   => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'chevron' => '<path d="m6 9 6 6 6-6"/>',
        'globe'   => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.6 2.7 2.6 15.3 0 18M12 3c-2.6 2.7-2.6 15.3 0 18"/>',
        'sun'     => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'moon'    => '<path d="M21 12.8A8.5 8.5 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'menu'    => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'shield'  => '<path d="M12 3l8 3v6c0 5-3.4 8.2-8 9-4.6-.8-8-4-8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'dns'     => '<rect x="3" y="4" width="18" height="6" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 7h.01M7 17h.01"/>',
        'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'user'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/>',
    ];

    $inner = $paths[$name] ?? '';
    if ($inner === '') {
        return '';
    }

    return '<svg class="' . h($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $inner . '</svg>';
}

/** The site title as a string, with the setting read only when it is available. */
function vcs_site_title(): string
{
    $title = '';
    if (function_exists('setting_lang')) {
        try {
            $title = trim((string)setting_lang('site_title'));
        } catch (Throwable $e) {
            $title = '';
        }
    }

    return $title !== '' ? $title : 'freedns.my';
}

/** The contact address from the settings, or '' when none is configured. */
function vcs_contact_email(): string
{
    $email = '';
    if (function_exists('setting')) {
        try {
            $email = trim((string)setting('contact_email', ''));
        } catch (Throwable $e) {
            $email = '';
        }
    }

    return $email;
}

/** One suffix to use in examples; never empty, so no example in this file renders as "yourname.". */
function vcs_zone_example(): string
{
    if (function_exists('default_zone')) {
        try {
            $zone = default_zone();
            if (is_array($zone) && !empty($zone['name'])) {
                return (string)$zone['name'];
            }
        } catch (Throwable $e) {
            // fall through to the literal below
        }
    }

    return 'freedns.my';
}

/**
 * The roundel logo: a 40px blue mark ("FD" over "NIC") plus the word mark freedns.my, with the
 * extension tinted the way register.vc.ci tints .ci. A link back to the home page unless $asLink is false.
 */
function vcs_logo(string $siteTitle = '', bool $asLink = true): string
{
    $raw = trim($siteTitle);
    if ($raw === '') {
        $raw = vcs_site_title();
    }
    if (preg_match('/^([^.\s]{1,40})\.([^.\s]{1,40})$/u', $raw, $match)) {
        $word = h($match[1]) . '<span>.' . h($match[2]) . '</span>';
    } else {
        $word = h($raw);
    }

    $logoFile = FD_ROOT . '/assets/logo.png';
    $logoUrl  = app_base_url() . '/assets/logo.png' . (is_file($logoFile) ? '?v=' . (int)filemtime($logoFile) : '');
    $inner = '<span class="logo-mark"><img class="logo-img" src="' . h($logoUrl) . '" width="30" height="30" alt="" aria-hidden="true" decoding="async"></span>'
        . '<span class="logo-word">' . $word . '</span>';

    if (!$asLink) {
        return '<span class="logo">' . $inner . '</span>';
    }

    return '<a class="logo" href="' . h(vcs_url('index.php')) . '">' . $inner . '</a>';
}

/** Language links for the header menu and the footer, built from the site's own switcher. */
function vcs_language_links(bool $withSeparators = true): string
{
    $links = '';
    if (function_exists('lang_switcher_html')) {
        try {
            $links = (string)lang_switcher_html();
        } catch (Throwable $e) {
            $links = '';
        }
    }
    if ($links === '' && function_exists('other_lang_url')) {
        try {
            $links = '<a href="' . h(other_lang_url()) . '">'
                . vcs_t('简体中文', 'English') . '</a>';
        } catch (Throwable $e) {
            $links = '';
        }
    }

    /*
     * The footer shows the links on one line, so it needs the middle dots. The header menu is a
     * vertical list: there every dot would become its own line (the server output has text nodes
     * between the <a> elements), so the caller asks for the separator-free form.
     */
    if (!$withSeparators) {
        $links = (string)preg_replace('/\s*&middot;\s*/', '', $links);
    }

    $all = '<a href="' . h(vcs_url('language.php')) . '">'
        . vcs_t('更多语言', 'All languages') . '</a>';

    return $links === ''
        ? $all
        : $links . ($withSeparators ? ' &middot; ' : '') . $all;
}

/** Light / dark / system links, the current choice shown as plain text. */
function vcs_theme_links(bool $withSeparators = true): string
{
    $current = 'auto';
    if (function_exists('theme')) {
        try {
            $current = (string)theme();
        } catch (Throwable $e) {
            $current = 'auto';
        }
    }

    $labels = [
        'light' => vcs_t('浅色', 'Light'),
        'dark'  => vcs_t('深色', 'Dark'),
        'auto'  => vcs_t('跟随系统', 'System'),
    ];

    $parts = [];
    foreach ($labels as $value => $label) {
        if ($value === $current) {
            $parts[] = '<strong>' . $label . '</strong>';
            continue;
        }
        $href = '?theme=' . $value;
        if (function_exists('theme_switch_url')) {
            try {
                $href = (string)theme_switch_url($value);
            } catch (Throwable $e) {
                $href = '?theme=' . $value;
            }
        }
        $parts[] = '<a href="' . h($href) . '">' . $label . '</a>';
    }

    // Same reason as vcs_language_links(): the footer wants dots, the header menu is vertical.
    return implode($withSeparators ? ' &middot; ' : '', $parts);
}

/**
 * The two interfaces as footer links: Modern UI (?ui=vc) and classic (?ui=classic). Both stay
 * clickable and the interface in force carries the "(current)" marker.
 */
function vcs_interface_links(): string
{
    $active = 'classic';
    if (function_exists('theme_active')) {
        try {
            $active = (string)theme_active();
        } catch (Throwable $e) {
            $active = 'classic';
        }
    }

    $items = [
        ['key' => 'vc',      'href' => '?ui=vc',      'zh' => '现代界面', 'en' => 'Modern UI'],
        ['key' => 'classic', 'href' => '?ui=classic', 'zh' => '经典界面', 'en' => 'Classic'],
    ];

    $zh    = vcs_zh();
    $parts = [];
    foreach ($items as $item) {
        $label    = h($zh ? $item['zh'] : $item['en']);
        $isActive = $active === $item['key'];
        if ($isActive) {
            $parts[] = '<a href="' . h($item['href']) . '" class="is-current" aria-current="true">'
                . $label . h($zh ? '（当前）' : ' (current)') . '</a>';
            continue;
        }
        $parts[] = '<a href="' . h($item['href']) . '">' . $label . '</a>';
    }

    return implode(' &middot; ', $parts);
}

/* ------------------------------------------------------------------ *
 * 1. Announcement bar                                                 *
 * ------------------------------------------------------------------ */

/**
 * The collapsible notice at the top of the public pages: <details class="site-announcement">, no script.
 *
 * The text is the first paragraph of the operator's announcement setting, cut at 220 characters; the
 * whole notice is one line in the bar until the reader opens it. No setting or no text means no bar at
 * all, not an empty one.
 */
function vcs_announcement(): string
{
    $raw = '';
    if (function_exists('setting_lang')) {
        try {
            $raw = trim((string)setting_lang('announcement'));
        } catch (Throwable $e) {
            $raw = '';
        }
    }
    if ($raw === '') {
        return '';
    }

    $parts = preg_split('/\R\s*\R/u', $raw);
    if (!is_array($parts) || $parts === []) {
        $parts = [$raw];
    }

    $first = '';
    foreach ($parts as $one) {
        $one = trim((string)$one);
        if ($one !== '') {
            $first = $one;
            break;
        }
    }
    if ($first === '') {
        return '';
    }

    /* The expanded body shows the whole first paragraph; only the closed bar hides it. */
    $body = $first;
    $zh   = vcs_zh();

    return '<details class="site-announcement">'
        . '<summary class="site-announcement-summary">'
        . '<span class="site-announcement-tag">' . h($zh ? '公告' : 'Notice') . '</span>'
        . '<strong class="site-announcement-title">' . h($zh ? '站点公告' : 'Service notice') . '</strong>'
        . '<span class="site-announcement-hint">'
        . '<span class="when-closed">' . h($zh ? '展开' : 'Expand') . '</span>'
        . '<span class="when-open">' . h($zh ? '收起' : 'Collapse') . '</span>'
        . '</span>'
        . vcs_icon('chevron', 'site-announcement-chevron')
        . '</summary>'
        . '<div class="site-announcement-body">'
        . '<p>' . nl2br(h($body)) . '</p>'
        . '<div class="site-announcement-actions">'
        . '<a class="site-announcement-cta" href="' . h(vcs_url('doc.php')) . '">'
        . vcs_t('了解详情', 'Learn more') . '</a>'
        . '</div></div></details>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 2. Public site header                                               *
 * ------------------------------------------------------------------ */

/**
 * The white sticky public header: roundel logo, five links, then the language menu, the theme menu,
 * the sign-in (or console) button and the registration button. On a phone the navigation moves into
 * a <details> ("Menu") and the whole bar is laid out by CSS alone.
 */
function vcs_site_header(string $siteTitle): string
{
    $zh   = vcs_zh();
    $here = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $user = function_exists('current_user') ? current_user() : null;
    $merchantUser = $user !== null && function_exists('user_is_merchant') && user_is_merchant($user);

    $items = [
        ['href' => vcs_url('index.php'),   'label' => $zh ? '首页' : 'Home',     'match' => ['index.php', 'home.php']],
        ['href' => vcs_url('domains.php'), 'label' => $zh ? '域名' : 'Domains',  'match' => ['domains.php']],
        ['href' => vcs_url('account/new-domain.php'), 'label' => $zh ? '新域名' : 'New name',  'match' => ['new-domain.php', 'request.php']],
        ['href' => vcs_url('doc.php'),     'label' => $zh ? '说明' : 'Docs',     'match' => ['doc.php']],
        ['href' => vcs_url('whois.php'),   'label' => 'WHOIS',                   'match' => ['whois.php']],
    ];
    if (function_exists('fd_merchant_url')) {
        $items[] = [
            'href' => fd_merchant_url($merchantUser ? 'account/index.php' : ''),
            'label' => $zh ? ($merchantUser ? '商户中心' : '商户登录') : ($merchantUser ? 'Merchant console' : 'Merchant sign-in'),
            'match' => [],
        ];
    }

    $desktop = '';
    $mobile  = '';
    foreach ($items as $item) {
        $current = in_array($here, $item['match'], true) ? ' aria-current="page"' : '';
        $link    = '<a href="' . h($item['href']) . '"' . $current . '>' . h($item['label']) . '</a>';
        $desktop .= $link;
        $mobile  .= $link;
    }

    if ($user !== null) {
        $accountHref = ($merchantUser && function_exists('fd_merchant_url'))
            ? fd_merchant_url('account/index.php')
            : vcs_url('account/index.php');
        $account = '<a class="btn btn-outline btn-sm" href="' . h($accountHref) . '">'
            . vcs_t('控制台', 'Console') . '</a>';
    } else {
        $account = '<a class="btn btn-ghost btn-sm" href="' . h(vcs_url('account/login.php')) . '">'
            . vcs_t('登录', 'Sign in') . '</a>';
    }

    $langLabel = $zh ? '中文' : 'English';
    if (function_exists('lang') && function_exists('lang_label')) {
        try {
            $langLabel = (string)lang_label((string)lang());
        } catch (Throwable $e) {
            $langLabel = $zh ? '中文' : 'English';
        }
    }

    $themeNow = 'auto';
    if (function_exists('theme')) {
        try {
            $themeNow = (string)theme();
        } catch (Throwable $e) {
            $themeNow = 'auto';
        }
    }
    $themeLabel = [
        'light' => $zh ? '浅色' : 'Light',
        'dark'  => $zh ? '深色' : 'Dark',
        'auto'  => $zh ? '跟随系统' : 'System',
    ][$themeNow] ?? ($zh ? '跟随系统' : 'System');

    return '<header class="site-header"><div class="container vc-bar">'
        . vcs_logo($siteTitle)
        . '<details class="site-menu"><summary aria-label="' . h($zh ? '菜单' : 'Menu') . '">'
        . vcs_icon('menu') . '<span>' . h($zh ? '菜单' : 'Menu') . '</span></summary>'
        . '<nav class="site-nav" aria-label="' . h($zh ? '主导航' : 'Main navigation') . '">'
        . $mobile . '</nav></details>'
        . '<nav class="site-nav" aria-label="' . h($zh ? '主导航' : 'Main navigation') . '">' . $desktop . '</nav>'
        . '<div class="site-actions">'
        . '<details class="site-lang"><summary aria-label="' . h($zh ? '语言' : 'Language') . '">'
        . vcs_icon('globe') . '<span>' . h($langLabel) . '</span></summary>'
        . '<div class="site-lang-menu">' . vcs_language_links(false) . '</div></details>'
        . '<details class="site-theme"><summary aria-label="' . h($zh ? '主题' : 'Theme') . '">'
        . vcs_icon($themeNow === 'dark' ? 'moon' : 'sun') . '<span>' . h($themeLabel) . '</span></summary>'
        . '<div class="site-theme-menu">' . vcs_theme_links(false) . '</div></details>'
        . $account
        . '<a class="btn btn-primary btn-sm" href="' . h(vcs_url('account/register.php')) . '">'
        . h($zh ? '开始使用' : 'Get started') . '</a>'
        . '</div></div></header>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 3. Home hero                                                        *
 * ------------------------------------------------------------------ */

/**
 * The "Onboard your agent to nun.loc.cc" pill on the home page.
 *
 * It is a plain external link (no script, no tracking): a white capsule with the advertising line,
 * the nun.loc.cc coin logo and the domain. On hover/focus a tooltip says where the link goes,
 * matching the onboarding-pill look the operator asked for.
 */
function vcs_ai_service_badge(): string
{
    $zh  = vcs_zh();
    $lead = $zh ? '把你的 Agent 接入' : 'Onboard your agent to';
    $tip = $zh
        ? 'A simple service.（AI） — 在新标签页打开 nun.loc.cc'
        : 'A simple service.（AI） — open nun.loc.cc in a new tab';

    $logoPath = (defined('FD_ROOT') ? FD_ROOT : dirname(__DIR__)) . '/assets/nun-loc-cc-logo.svg';
    $logoSrc  = (function_exists('app_base_url') ? app_base_url() : '') . '/assets/nun-loc-cc-logo.svg'
        . (is_file($logoPath) ? '?v=' . (int)filemtime($logoPath) : '');

    $arrow = '<svg class="ai-pill-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"'
        . ' focusable="false"><path d="M7 17 17 7M9 7h8v8"/></svg>';

    return '<a class="ai-pill" href="https://nun.loc.cc/" target="_blank" rel="noopener noreferrer"'
        . ' data-tip="' . h($tip) . '" aria-label="' . h($tip) . '">'
        . '<span class="ai-pill-lead">' . h($lead) . '</span>'
        . '<span class="ai-pill-brand">'
        . '<img class="ai-pill-logo" src="' . h($logoSrc) . '" width="24" height="24" alt=""'
        . ' aria-hidden="true" loading="lazy" decoding="async">'
        . '<span class="ai-pill-domain">nun.loc.cc</span>'
        . '</span>'
        . $arrow
        . '</a>';
}

/**
 * The home page hero in the register.vc.ci rhythm: eyebrow, two-line H1 with the second line in .grad,
 * a lead paragraph, the availability form (name + suffix + button), the number of registered names,
 * three checkmarks and the four-stat strip.
 *
 * @param int                 $domainCount names with status "active" (the caller counts them)
 * @param array<int,mixed>    $zones       suffix rows from zone_list(true); plain strings are accepted too
 */
function vcs_hero(string $siteTitle, int $domainCount, array $zones): string
{
    $zh        = vcs_zh();
    $domainCount = max(0, $domainCount);
    $siteTitle = trim($siteTitle) !== '' ? trim($siteTitle) : vcs_site_title();

    // The suffix offered first: the first open one, otherwise the first one in the list.
    $zoneNames   = [];
    $zoneMeta    = [];
    $firstOpen   = '';
    foreach ($zones as $zone) {
        if (is_array($zone)) {
            $name = trim((string)($zone['name'] ?? ''));
            $open = (int)($zone['is_open'] ?? 0) === 1;
            $zoneMeta[$name] = function_exists('zone_public_owner')
                ? zone_public_owner($name)
                : ((int)($zone['third_party'] ?? 0) === 1 ? 'third_party' : 'freedns');
        } else {
            $name = trim((string)$zone);
            $open = true;
            $zoneMeta[$name] = function_exists('zone_public_owner') ? zone_public_owner($name) : 'freedns';
        }
        if ($name === '') {
            continue;
        }
        $zoneNames[] = $name;
        if ($firstOpen === '' && $open) {
            $firstOpen = $name;
        }
    }
    if ($firstOpen === '' && $zoneNames !== []) {
        $firstOpen = $zoneNames[0];
    }

    /* Group the suffix list by the service that publishes it.  With the Zerexa roots on board the
     * raw list is long; groups keep kz.ci at the top and put the partner suffixes together. */
    $zoneGroups = ['freedns' => '', 'dnshe' => '', 'zerexa' => ''];
    foreach ($zoneNames as $name) {
        $selected = $name === $firstOpen ? ' selected' : '';
        $suffixLabel = '.' . $name;
        $meta = $zoneMeta[$name] ?? 'freedns';
        /* Option values stay as short as ".awa.bz": the optgroup already names the provider, and
         * the Zerexa rule (fj.kg once per account / allowance) is shown in the helper line below
         * the bar, so nothing lengthens or clutters the selected value. */
        $zoneNote = ($meta === 'zerexa' && function_exists('zerexa_zone_ui_note')) ? zerexa_zone_ui_note($name) : '';
        $groupKey = $meta === 'zerexa' ? 'zerexa' : (($meta === 'dnshe' || $meta === 'third_party') ? 'dnshe' : 'freedns');
        $zoneGroups[$groupKey] .= '<option value="' . h($name) . '"' . $selected
            . ($zoneNote !== '' ? ' data-note="' . h($zoneNote) . '"' : '') . '>' . h($suffixLabel) . '</option>';
    }
    $groupTitles = [
        'freedns' => $zh ? 'FreeDNS 后缀' : 'FreeDNS',
        'dnshe'   => $zh ? 'DNSHE 后缀' : 'DNSHE',
        'zerexa'  => $zh ? 'Zerexa Domains 后缀' : 'Zerexa Domains',
    ];
    $zoneOptions = '';
    foreach ($zoneGroups as $groupKey => $optionsHtml) {
        if ($optionsHtml !== '') {
            $zoneOptions .= '<optgroup label="' . h($groupTitles[$groupKey]) . '">' . $optionsHtml . '</optgroup>';
        }
    }
    $zoneSelect = $zoneOptions === ''
        ? ''
        : '<select class="zone-select" name="zone" aria-label="' . h($zh ? '选择后缀' : 'Choose a suffix') . '">'
            . $zoneOptions . '</select>';

    // The example in the lede uses the suffix the form is going to select.
    $example = 'yourname.' . ($firstOpen !== '' ? $firstOpen : vcs_zone_example());
    $exampleHtml = '<span class="mono" data-example-prefix="yourname.">' . h($example) . '</span>';
    $lede = $zh
        ? '两分钟就能拿到 ' . $exampleHtml . '：不用银行卡，没有试用期，也不排长队。免费的名字、自己能改的解析面板，云服务器也能接上来。'
        : 'Grab ' . $exampleHtml . ' in a couple of minutes: no card, no trial, no queue. A free name, a DNS panel you drive yourself, and a place to point a server.';

    $check = vcs_icon('check');
    $meta  = [
        $zh ? '只要在用，就一直免费' : 'Free for as long as you use it',
        $zh ? '解析记录自己管' : 'DNS records you manage',
        $zh ? '提交即开通，不用排队' : 'Live as soon as you submit',
    ];
    $metaHtml = '';
    foreach ($meta as $line) {
        $metaHtml .= '<span>' . $check . h($line) . '</span>';
    }

    $stats = [
        [number_format($domainCount), $zh ? '个已注册域名' : 'names registered'],
        [number_format(count($zoneNames)), $zh ? '个开放后缀' : 'open suffixes'],
        ['$0', $zh ? '费用，永久' : 'cost, forever'],
        ['1', $zh ? '位运营者' : 'operator'],
    ];
    $statsHtml = '';
    foreach ($stats as [$value, $label]) {
        $statsHtml .= '<div class="stat-item"><b class="mono">' . h((string)$value) . '</b><span>'
            . h($label) . '</span></div>';
    }

    $emptyNote = $zoneNames === []
        ? '<p class="hint hero-hint">' . vcs_t(
            '目前没有开放申请的后缀，请留意公告。',
            'No suffix is open for applications right now; watch the announcement.'
        ) . '</p>'
        : '';

    /* The availability panel under the search box: the JSON payload drives assets/vc-check.js. */
    $checkI18n = [
        'checking'     => $zh ? '检查中…' : 'Checking…',
        'error'        => $zh ? '检查失败，请稍后再试。' : 'The check could not be completed. Try again.',
        'need_name'    => $zh ? '请先输入名字。' : 'Type a name first.',
        'free'         => $zh ? '可用 · 免费注册' : 'Available · free to register',
        'register'     => $zh ? '免费注册' : 'Register free',
        'whois'        => $zh ? '查看 WHOIS' : 'WHOIS',
        'whois_full'   => $zh ? '查看完整 WHOIS' : 'Full WHOIS',
        'dnshe'        => $zh ? '打开 dnshe.com' : 'Open dnshe.com',
        'source'       => $zh ? '来源' : 'Source',
        'status'       => $zh ? '状态' : 'Status',
        'registered'   => $zh ? '注册时间' : 'Registered',
        'records'      => $zh ? '解析记录' : 'Records',
        'domain'       => $zh ? '域名' : 'Domain',
        'continue'     => $zh ? '继续注册' : 'Continue to registration',
    ];
    $checkConfig = [
        /* The endpoint lives at the site root, never under a language directory: /zh/ajax/... is not a page. */
        'endpoint'    => (function_exists('app_base_url') ? rtrim(app_base_url(), '/') : '') . '/ajax/check-name.php',
        'defaultZone' => $firstOpen,
        'lang'        => $zh ? 'zh' : 'en',
        'i18n'        => $checkI18n,
    ];
    $checkDataJson = json_encode($checkConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $checkDataTag  = '<script type="application/json" id="vcs-check-data">' . $checkDataJson . '</script>';
    $checkJsPath   = defined('FD_ROOT') ? FD_ROOT . '/assets/vc-check.js' : '';
    $checkJsUrl    = app_base_url() . '/assets/vc-check.js'
        . ($checkJsPath !== '' && is_file($checkJsPath) ? '?v=' . (int)filemtime($checkJsPath) : '');
    $checkScript   = '<script src="' . h($checkJsUrl) . '" defer></script>';

    return '<section class="hero"><div class="container">'
        . '<span class="eyebrow"><i></i>' . h(($zh ? '免费二级域名 · ' : 'Free subdomains on ') . $siteTitle) . '</span>'
        . '<h1>' . h($zh ? '一个真正属于你的名字。' : 'A name of your own.') . '<br>'
        . '<span class="grad">' . h($zh ? '永久免费。' : 'Free for good.') . '</span></h1>'
        . '<p class="lede">' . $lede . '</p>'
        . '<form class="searchbar" action="' . h(vcs_url('account/new-domain.php')) . '" method="get">'
        . '<label class="sr-only" for="vcs-name">' . h($zh ? '输入你想要的名字' : 'Choose your name') . '</label>'
        . '<input id="vcs-name" name="label" type="text" placeholder="' . h($zh ? '你的名字' : 'yourname') . '"'
        . ' autocomplete="off" spellcheck="false" maxlength="63" pattern="[A-Za-z0-9-]+">'
        . $zoneSelect
        . '<button class="btn btn-primary" type="submit">'
        . h($zh ? '检查是否可用' : 'Check availability') . '</button>'
        . '</form>'
        . '<p class="hero-zone-note" id="vcs-zone-note" hidden></p>'
        . '<div class="hero-check" id="vcs-check" hidden></div>'
        . $checkDataTag
        . $emptyNote
        . '<div class="hero-count"><b class="mono">' . h(number_format($domainCount))
        . '</b> ' . h($zh ? '个名字已注册' : 'names registered so far') . '</div>'
        . '<div class="hero-meta">' . $metaHtml . '</div>'
        . '<div class="hero-ai">' . vcs_ai_service_badge() . '</div>'
        . '<div class="stats">' . $statsHtml . '</div>'
        . $checkScript
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 4. Feature cards                                                    *
 * ------------------------------------------------------------------ */

/** "Why freedns.my": three cards - free names, a DNS panel of one's own, and cloud servers. */
function vcs_features(): string
{
    $zh = vcs_zh();

    $cards = [
        [
            'icon'  => 'shield',
            'title' => $zh ? '免费，没有隐藏条件' : 'Free, with no catch',
            'body'  => $zh
                ? '没有付费版，没有试用倒计时，也不会在某个早晨弹出续费账单。按公开的规则使用，名字会一直属于你。'
                : 'No paid tier, no trial countdown, no renewal bill one morning. Follow the documented rules and the name stays yours.',
            'micro' => $zh ? '0 元 · 没有付费墙' : '$0 · no paywall',
        ],
        [
            'icon'  => 'dns',
            'title' => $zh ? '解析面板，自己说了算' : 'A DNS panel that is yours',
            'body'  => $zh
                ? 'A、AAAA、CNAME、TXT、MX、SRV、CAA 都在控制台维护，改了什么、什么时候发布，一眼就能看到，不必等客服回信。'
                : 'A, AAAA, CNAME, TXT, MX, SRV and CAA are all edited in the console. You can see what changed and when it was published instead of waiting on a support queue.',
            'micro' => $zh ? '多种记录类型 · 自己改' : 'record types, edited by you',
        ],
        [
            'icon'  => 'dns',
            'title' => $zh ? '云服务器与解析' : 'Cloud servers and DNS',
            'body'  => $zh
                ? '把 A 记录指向我们的云服务器，或你自己的 VPS、隧道和静态托管；解析记录随时自己改。'
                : 'Point an A record at our cloud server, your own VPS, a tunnel or static hosting; the DNS panel is yours.',
            'micro' => $zh ? '云服务器 · 自由解析' : 'cloud servers · your DNS',
        ],
    ];

    $cardsHtml = '';
    foreach ($cards as $card) {
        $cardsHtml .= '<article class="feature">'
            . '<div class="icon-tile">' . vcs_icon($card['icon']) . '</div>'
            . '<h3>' . h($card['title']) . '</h3>'
            . '<p>' . h($card['body']) . '</p>'
            . '<div class="micro">' . h($card['micro']) . '</div>'
            . '</article>';
    }

    return '<section class="section" id="features"><div class="container">'
        . '<div class="section-head">'
        . '<span class="kicker">' . h($zh ? '为什么选择 freedns.my' : 'Why freedns.my') . '</span>'
        . '<h2>' . h($zh ? '名字给你，管理它的工具也一起给你。' : 'The name is yours. So is the panel behind it.') . '</h2>'
        . '<p>' . h($zh
            ? '不少免费域名只给两条 NS 记录，剩下全靠自己。我们把控制台也做出来了：改解析、看状态、管域名，都在一个账号里。'
            : 'Plenty of free registries hand you two name servers and wish you luck. We also give you the console: edit records, check status and look after your domains from one account.') . '</p>'
        . '</div>'
        . '<div class="features">' . $cardsHtml . '</div>'
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 5. How it works                                                     *
 * ------------------------------------------------------------------ */

/** Three numbered steps: create an account, check a name and register it, let the records go live. */
function vcs_steps(): string
{
    $zh = vcs_zh();

    $steps = [
        [
            'title' => $zh ? '创建账号' : 'Open an account',
            'body'  => $zh
                ? '一个能收信的邮箱就够。点一下验证邮件里的链接，账号就有了，全过程不花一分钱。'
                : 'A mailbox that can receive mail is all it takes. Click the link in the verification mail and the account exists; nothing is charged at any point.',
            'aside' => $zh ? '不到半分钟' : 'under half a minute',
        ],
        [
            'title' => $zh ? '检查可用性并注册' : 'Check a name and register it',
            'body'  => $zh
                ? '挑后缀、填名字，系统会先告诉你它是否被占用。通过校验的名字提交后立即开通，解析记录马上就能发布。'
                : 'Pick a suffix and a label; the check tells you whether the name is taken. Once it passes the checks the name is issued immediately and its records can go live right away.',
            'aside' => $zh ? '状态随时可查' : 'status visible at any time',
        ],
        [
            'title' => $zh ? '记录发布，即时生效' : 'Records go live',
            'body'  => $zh
                ? '在控制台添加 A、AAAA、CNAME、TXT 等记录，发布后按你设置的 TTL 生效；写错了随时再改。'
                : 'Add A, AAAA, CNAME, TXT and other records in the console. Once published they resolve under the TTL you set, and a mistake can be changed again at any time.',
            'aside' => $zh ? '按 TTL 生效' : 'within your TTL',
        ],
    ];

    $stepsHtml = '';
    foreach ($steps as $index => $step) {
        $stepsHtml .= '<div class="step">'
            . '<span class="step-num">' . h(str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT)) . '</span>'
            . '<h3>' . h($step['title']) . '</h3>'
            . '<p>' . h($step['body']) . '</p>'
            . '<div class="aside">' . h($step['aside']) . '</div>'
            . '</div>';
    }

    return '<section class="section section--tight"><div class="container">'
        . '<div class="section-head">'
        . '<span class="kicker">' . h($zh ? '使用流程' : 'The flow') . '</span>'
        . '<h2>' . h($zh ? '从一个想要的名字，到一条能访问的记录' : 'From a name you want to a record that answers') . '</h2>'
        . '</div>'
        . '<div class="steps">' . $stepsHtml . '</div>'
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 6. DNS band with pseudo terminal                                    *
 * ------------------------------------------------------------------ */

/**
 * The split band: original copy and record-type chips on the left, a dark pseudo terminal on the right
 * that shows a static dig example. The output is sample data, not a live query - nothing is fetched.
 */
/**
 * A calm, evidence-oriented note about the recent PSL feedback and the data difference between the
 * old and the new console. It is deliberately factual: a visible, reproducible explanation helps more
 * than a defensive reply.
 */
function vcs_psl_notice(): string
{
    $zh = vcs_zh();
    $items = $zh
        ? [
            ['同一后缀，多个开放入口',
             '这些后缀并不仅在 FreeDns 一个平台开放，也通过其他合作渠道接受注册。判断实际开放规模时，应把各入口在同一时间窗口内的注册量合并计算；单看一个页面或一张截图，样本并不完整。'],
            ['新站上线与数据迁移存在时间差',
             '2026 年 12 月 7 日新站升级上线，旧站数据向新站同步需要时间；短期内页面显示的数量可能低于实际值。请把数据迁移时间差纳入判断。'],
            ['PSL 关注的是可注册性与治理',
             'PSL 的收录评估通常关注后缀是否真实开放注册、规则是否稳定、社区能否复核等，而不是单一页面上的瞬时数字。我们愿意提供各平台入口、注册规则和统计口径，配合逐项核对。'],
            ['请把具体依据告诉我们',
             '如果举报基于具体条目、时间点或数据来源，欢迎指出。我们也希望了解举报所依据的具体数字、统计时间点和覆盖平台；只有这些信息对齐，才能判断差异出在哪里。若确有统计或展示错误，我们会及时修正并公开说明。'],
            ['第三方宣传不是官方声明',
             'FreeDns 只能对官网（freedns.my）、官方账号和官方邮件等正式渠道发布的内容负责，无法也不应控制合作方、用户或他人在站外的宣传措辞。将第三方的夸大表述直接归因于注册局，并据此认定“欺诈”，在证据链上是不成立的。若有第三方使用了不准确的说法，欢迎指出具体来源，我们愿意沟通纠正；但第三方言论与注册局官方提交应当分开判断。'],
        ]
        : [
            ['One suffix, several open channels',
             'These suffixes are not open on FreeDns alone: registrations are also accepted through partner channels. To judge the real scale, the volumes from every channel in the same time window have to be combined. A single page or a screenshot is not a complete sample.'],
            ['The new site and data migration are not instant',
             'The new console went live on 7 December 2026. Migrating the old data takes time, so for a short period the page counts can be lower than the actual figure. Please take that migration window into account when reading the numbers.'],
            ['PSL is about registrability and governance',
             'PSL review generally looks at whether a suffix is genuinely open for registration, whether its rules are stable and whether the community can verify it - not at a single transient number on one page. We are ready to provide the channel list, registration rules and counting method for a point-by-point check.'],
            ['Please tell us the specific basis',
             'If the report is based on particular entries, a time point or a data source, please point them out. We would also like to know the exact figures, time window and channels behind the report; only when that information is aligned can the difference be located. If a counting or display error is found, we will correct it and explain publicly.'],
            ['Third-party promotion is not an official statement',
             'FreeDns is responsible for content published through its official channels - the freedns.my website, official accounts and official mail. We neither can nor should control how partners, users or other people describe us outside those channels. Treating a third party’s promotional wording as the registry’s official submission, and concluding “fraud” from it, does not form a valid chain of evidence. If a third party has used inaccurate wording, please point to the exact source; we are willing to communicate and correct it, but third-party statements and the registry’s official submission must be assessed separately.'],
        ];

    $itemHtml = '';
    foreach ($items as $i => $item) {
        $itemHtml .= '<article class="psl-item">'
            . '<span class="psl-num">' . str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) . '</span>'
            . '<h3>' . h($item[0]) . '</h3>'
            . '<p>' . h($item[1]) . '</p>'
            . '</article>';
    }

    return '<section class="psl-note" id="psl-note"><div class="container"><div class="psl-note-inner">'
        . '<div class="psl-note-head">'
        . '<span class="psl-kicker">' . h($zh ? '公开说明 · PSL' : 'PUBLIC NOTE · PSL') . '</span>'
        . '<h2>' . h($zh ? '关于 PSL 收录与近期数据差异的说明' : 'A note on the PSL listing and the recent data difference') . '</h2>'
        . '<p>' . h($zh
            ? '我们注意到，有反馈认为 FreeDns 在 PSL 相关提交中存在“欺诈”。我们认真对待这一说法，也希望用可核对的数据把情况说明白：目前看到的差异，更可能来自统计口径与新旧站点切换，而不是开放注册本身。'
            : 'We have seen feedback suggesting that FreeDns’ PSL submission involves “fraud”. We take that seriously and want to explain the situation with verifiable data: the difference we can see is more likely caused by the counting method and the old-to-new site switch than by the registration record itself.') . '</p>'
        . '</div>'
        . '<div class="psl-grid">' . $itemHtml . '</div>'
        . '<p class="psl-foot">' . h($zh
            ? '我们尊重社区监督，也理解审核方对数据一致性的要求。把 FreeDns 与其它开放平台的实际注册量合并、并按新旧站点切换的时间窗口复核后，开放规模并不低于相关参考要求。比起猜测动机，我们更希望先对齐数据；欢迎通过页脚的联系方式提供可核对的信息，我们会认真回应。'
            : 'We respect community oversight and understand the need for consistent data. When the actual registration volumes from FreeDns and other open channels are combined and reviewed across the old-to-new changeover window, the open scale is not below the applicable reference requirement. Rather than guessing at motives, we would prefer to align the data first; please contact us through the footer with verifiable information and we will respond carefully.') . '</p>'
        . '</div></div></section>' . "\n";
}

function vcs_dns_band(): string
{
    $zh = vcs_zh();
    $z  = vcs_zone_example();
    $fqdn = 'yourname.' . $z;

    $bullets = [
        $zh ? 'TTL 可在 60 秒到 24 小时之间逐条设置' : 'TTL between 60 seconds and 24 hours, chosen per record',
        $zh ? '通配符与更深的子域名都支持' : 'Wildcards and deeper sub-names',
        $zh ? 'A / AAAA / CNAME / TXT / CAA 示例可直接抄' : 'Copy-ready examples for A, AAAA, CNAME, TXT and CAA',
        $zh ? '动态解析（DDNS）与 API 密钥在同一个控制台' : 'Dynamic DNS and API tokens from the same console',
    ];
    $bulletHtml = '';
    foreach ($bullets as $line) {
        $bulletHtml .= '<li>' . vcs_icon('check') . h($line) . '</li>';
    }

    $pre = '<span class="c-dim">$</span> dig ' . h($fqdn) . ' +short' . "\n"
        . '<span class="c-ok">203.0.113.10</span>' . "\n\n"
        . '<span class="c-dim">; zone ' . h($z) . '</span>' . "\n"
        . 'yourname      <span class="c-key">300</span>  IN  <span class="c-val">A</span>      203.0.113.10' . "\n"
        . 'www.yourname  <span class="c-key">300</span>  IN  <span class="c-val">CNAME</span>  ' . h($fqdn) . '.' . "\n"
        . 'yourname      <span class="c-key">300</span>  IN  <span class="c-val">TXT</span>    "v=spf1 -all"';

    return '<section class="dns-band" id="dns"><div class="container">'
        . '<div>'
        . '<h2>' . h($zh ? '看得见、改得动、信得过的解析。' : 'Records you can see, change and trust.') . '</h2>'
        . '<p>' . h($zh
            ? '名字想指哪就指哪：VPS、隧道、静态站点，或者你房间里的那台机器。记录自己改，按公开的流程发布，不用在客服队列里等回信。'
            : 'Send the name wherever it belongs: a VPS, a tunnel, a static site or a machine in your room. You edit the records; they are published through the documented process instead of waiting in a support queue.') . '</p>'
        . '<ul>' . $bulletHtml . '</ul>'
        . '<div class="types"><span>A</span><span>AAAA</span><span>CNAME</span><span>TXT</span>'
        . '<span>CAA</span><span>NS</span></div>'
        . '</div>'
        . '<div class="code-card">'
        . '<div class="bar"><i></i><i></i><i></i><span>terminal</span></div>'
        . '<pre>' . $pre . '</pre>'
        . '</div>'
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 6b. Linked public-interest partner: DNSHE                            *
 * ------------------------------------------------------------------ */

function vcs_partner_dnshe(): string
{
    $zh = vcs_zh();

    return '<section class="partner-band" id="dnshe"><div class="container"><div class="partner-inner">'
        . '<div class="partner-copy">'
        . '<h2><a href="https://dnshe.com" target="_blank" rel="noopener noreferrer">DNSHE</a></h2>'
        . '<p>' . h($zh
            ? 'DNSHE 是一个来自新加坡青少年团队维护的二级域名公益平台。'
            : 'DNSHE is a public-interest second-level-domain platform maintained by a youth team from Singapore.') . '</p>'
        . '<p class="partner-note">' . h($zh
            ? 'freedns.my 与 DNSHE 是两个独立平台，并非同一机构。只有在我们认为值得推荐时，才会把它放到官网上。'
            : 'freedns.my and DNSHE are independent platforms, not the same organisation. We list a platform on this site only when we believe it is worth recommending.') . '</p>'
        . '</div>'
        . '<a class="btn btn-outline" href="https://dnshe.com" target="_blank" rel="noopener noreferrer">'
        . h($zh ? '访问 dnshe.com' : 'Visit dnshe.com') . '</a>'
        . '</div></div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 6c. Other registries, as cards                                      *
 * ------------------------------------------------------------------ */

/**
 * One card in the "other registries" row.
 *
 * A fetched icon is used when one was stored for the platform; otherwise the initial tile keeps the
 * same colour as the full directory, so a missing icon never leaves a hole in the row.
 */
function vcs_partner_card(array $partner, array $stats, array $mine, bool $canRate, bool $zh): string
{
    $key     = (string)($partner['key'] ?? '');
    $name    = (string)($partner['name'] ?? '');
    $url     = (string)($partner['url'] ?? '');
    $desc    = partner_blurb($partner, $zh);
    $repoUrl = partner_repo_url((string)($partner['repo'] ?? ''));
    $open    = !empty($partner['open']);
    $cost    = strtolower((string)($partner['cost'] ?? 'free'));
    $costLabel = $cost === 'paid'
        ? ($zh ? '收费' : 'Paid')
        : ($cost === 'free' ? ($zh ? '免费' : 'Free') : ($zh ? '以对方页面为准' : 'See their site'));
    $icon    = partner_icon_url($partner);
    $slug    = 'p-' . $key;

    $mark = $icon !== ''
        ? '<span class="partner-mark partner-mark-logo" aria-hidden="true"><img src="' . h($icon)
          . '" alt="" width="38" height="38" loading="lazy" decoding="async"></span>'
        : '<span class="partner-mark" style="--pc-hue:' . partner_hue($partner) . '" aria-hidden="true">'
          . h(partner_initial($partner)) . '</span>';

    return '<article class="partner-card" id="' . h($slug) . '">'
        . '<div class="partner-card-head">'
        . $mark
        . '<div class="partner-card-title"><h3><a href="' . h($url) . '" target="_blank"'
        . ' rel="nofollow noopener noreferrer">' . h($name) . '</a></h3></div>'
        . '<span class="partner-pill ' . ($open ? 'is-open' : 'is-closed') . '">'
        . h($open ? ($zh ? '开放' : 'Open') : ($zh ? '暂停' : 'Closed')) . '</span>'
        . '</div>'
        . '<p class="partner-card-desc">' . h($desc) . '</p>'
        . '<div class="partner-card-meta"><span>' . h($costLabel) . '</span>'
        . ($repoUrl !== ''
            ? '<span class="partner-dot">·</span><a href="' . h($repoUrl) . '" target="_blank"'
              . ' rel="nofollow noopener noreferrer">GitHub</a>'
            : '')
        . '</div>'
        . partner_rating_html($partner, $stats, $mine, $canRate, $zh)
        . '<div class="partner-card-foot"><a class="partner-card-visit" href="' . h($url) . '"'
        . ' target="_blank" rel="nofollow noopener noreferrer">'
        . h($zh ? '访问平台' : 'Visit site') . ' &rarr;</a></div>'
        . '</article>';
}

/**
 * The home-page row: eight cards from partner_featured(), a link to the whole directory, and the
 * rating script for a signed-in visitor. It sits under the DNSHE band on purpose - the band introduces
 * the idea, the cards show the rest of the list.
 */
function vcs_partner_cards(): string
{
    if (!function_exists('partner_featured')) {
        $path = (defined('FD_INC') ? FD_INC : __DIR__) . '/partners.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
    if (!function_exists('partner_featured')) {
        return '';
    }

    $zh       = vcs_zh();
    $featured = partner_featured();
    if ($featured === []) {
        return '';
    }

    $stats   = partner_rating_stats();
    $user    = function_exists('current_user') ? current_user() : null;
    $mine    = partner_rating_mine($user !== null ? (int)$user['id'] : null);
    $canRate = $user !== null;

    $cards = '';
    foreach ($featured as $partner) {
        $cards .= vcs_partner_card($partner, $stats, $mine, $canRate, $zh);
    }

    $total = count(partner_catalog());
    $more  = vcs_url('partners.php');

    return '<section class="section partner-featured" id="partners"><div class="container">'
        . '<div class="section-head">'
        . '<span class="kicker">' . h($zh ? '不止一个选择' : 'MORE THAN ONE OPTION') . '</span>'
        . '<h2>' . h($zh ? '别处也能拿到名字。' : 'Other names, other registries.') . '</h2>'
        . '<p>' . h($zh
            ? '这些是独立运营的免费二级域名平台，我们觉得值得一看。评分来自 freedns.my 的登录用户，不代表官方背书。'
            : 'Independent free-name services we think are worth a look. Scores come from signed-in freedns.my users, not from us.') . '</p>'
        . '</div>'
        . '<div class="partner-grid">' . $cards . '</div>'
        . '<div class="partner-featured-more"><a class="btn btn-outline" href="' . h($more) . '">'
        . h($zh ? '查看全部 ' . $total . ' 个平台' : 'See all ' . $total . ' platforms')
        . ' &rarr;</a></div>'
        . '<p class="partner-featured-note">' . h($zh
            ? 'freedns.my 与这些平台没有隶属或合作关系；评分只代表用户个人看法，请自行阅读对方条款；图标归各平台所有。'
            : 'freedns.my is not affiliated with these services. Scores are opinions, not endorsements; read their terms yourself. Platform icons belong to their respective owners.') . '</p>'
        . partner_rating_assets($canRate, $zh)
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 7. FAQ                                                              *
 * ------------------------------------------------------------------ */

/**
 * The FAQ accordion. Public rows from the FAQ tables are used when that module is loaded and has any
 * rows; otherwise six original answers built into this file keep the section from disappearing.
 * Answers are plain text: escaped and kept on their line breaks.
 *
 * @param int $limit how many questions to show (default 6)
 */
function vcs_faq(int $limit = 6): string
{
    $limit = (int)$limit;
    if ($limit < 1) {
        return '';
    }
    $limit = min($limit, 20);
    $zh    = vcs_zh();

    // 1) the database, when inc/faq.php is loaded and the tables have public rows
    $rows = [];
    if (function_exists('faq_items')) {
        try {
            $items = faq_items();
        } catch (Throwable $e) {
            $items = [];
        }
        if (is_array($items) && $items !== []) {
            $pick = static function (array $item, string $field): string {
                if (function_exists('faq_item_field')) {
                    return trim((string)faq_item_field($item, $field));
                }
                $en = trim((string)($item[$field . '_en'] ?? ''));
                $zhText = trim((string)($item[$field . '_zh'] ?? ''));
                if (function_exists('is_zh') && is_zh() && $zhText !== '') {
                    return $zhText;
                }

                return $en !== '' ? $en : $zhText;
            };
            foreach (array_slice($items, 0, $limit) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $question = $pick($item, 'question');
                $answer   = $pick($item, 'answer');
                if ($question === '' || $answer === '') {
                    continue;
                }
                $rows[] = ['q' => $question, 'a' => $answer];
            }
        }
    }

    // 2) the built-in fallback: six answers written for this registry
    if ($rows === []) {
        $bank = [
            [
                'q_zh' => '需要花钱吗？',
                'q_en' => 'Does it cost anything?',
                'a_zh' => '是的。不用银行卡、没有试用倒计时，也没有把同一个名字再卖一次的付费版。按规则注册、保持记录规范、正常使用，价格一直是零。',
                'a_en' => 'Yes. There is no card, no trial countdown and no paid version of the same name. Register, keep the records sensible and use it; the price stays at zero.',
            ],
            [
                'q_zh' => '这个名字能指到哪里？',
                'q_en' => 'What can I point the name at?',
                'a_zh' => '个人主页、博客、API、隧道后面的家用服务器，或者商店里的云服务器都可以。支持 A、AAAA、CNAME、TXT、CAA 记录。',
                'a_en' => 'A personal site, a blog, an API, a home server behind a tunnel, or a cloud server from the shop. A, AAAA, CNAME, TXT and CAA records are supported.',
            ],
            [
                'q_zh' => '能用来做邮箱吗？',
                'q_en' => 'Can I run mail on it?',
                'a_zh' => '本站不再提供 @vc.ci 邮箱服务。VC.CI 已授权迁移到 Yunamo，邮箱请前往 https://yunamo.com/；域名解析仍支持 A、AAAA、CNAME、TXT、CAA。',
                'a_en' => 'This registry no longer provides @vc.ci mailboxes. VC.CI migration is handled by Yunamo at https://yunamo.com/; DNS still supports A, AAAA, CNAME, TXT and CAA.',
            ],
            [
                'q_zh' => '记录怎么修改？',
                'q_en' => 'How do I change a record?',
                'a_zh' => '登录控制台，找到这个域名，修改记录并提交。每条变更的状态都能看到，发布后解析器返回的就是新记录。',
                'a_en' => 'Sign in, open the console, edit the record and submit the change. Every change has a visible state, and once published the resolvers answer with the new value.',
            ],
            [
                'q_zh' => '有哪些后缀可选？',
                'q_en' => 'Which suffixes are available?',
                'a_zh' => '首页会列出当前开放的后缀和每个后缀已有多少名字。后缀的开放与关闭在后台调整，有变化会在公告里说明。',
                'a_en' => 'The home page lists every suffix that is currently open, with how many names it holds. Suffixes are opened and closed from the back office, and changes are announced.',
            ],
            [
                'q_zh' => '提交之后多久能用？',
                'q_en' => 'How long does it take to go live?',
                'a_zh' => '通过校验的申请会立即开通，名字马上归到你的账号下；填好的解析记录随发布流程生效，通常几十秒内就能查到。遇到滥用举报时注册局会介入处理。',
                'a_en' => 'A submission that passes the checks is issued immediately and belongs to your account right away; the records you entered go live through the publishing step, usually within seconds. The registry steps in when an abuse report arrives.',
            ],
        ];
        foreach (array_slice($bank, 0, $limit) as $item) {
            $rows[] = [
                'q' => $zh ? $item['q_zh'] : $item['q_en'],
                'a' => $zh ? $item['a_zh'] : $item['a_en'],
            ];
        }
    }

    if ($rows === []) {
        return '';
    }

    $itemsHtml = '';
    foreach ($rows as $index => $row) {
        $itemsHtml .= '<details class="faq-item"' . ($index === 0 ? ' open' : '') . '>'
            . '<summary>' . h($row['q']) . '</summary>'
            . '<p>' . nl2br(h($row['a'])) . '</p>'
            . '</details>';
    }

    return '<section class="section" id="faq"><div class="container">'
        . '<div class="section-head">'
        . '<span class="kicker">' . h($zh ? '常见问题' : 'Common questions') . '</span>'
        . '<h2>' . h($zh ? '最常被问到的几个问题，答案都在这里。' : 'Answers to the questions we hear most.') . '</h2>'
        . '</div>'
        . '<div class="faq">' . $itemsHtml . '</div>'
        . '<div class="faq-more"><a class="btn btn-outline" href="' . h(vcs_url('faq.php')) . '">'
        . vcs_t('更多问题与答案', 'More questions and answers') . vcs_icon('arrow', 'vcs-ico faq-more-arrow') . '</a></div>'
        . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 8. Call to action                                                   *
 * ------------------------------------------------------------------ */

/** The blue closing band: one sentence and the registration button. */
function vcs_cta(): string
{
    $zh = vcs_zh();

    return '<section class="cta-band"><div class="container"><div class="cta-inner">'
        . '<div>'
        . '<h2>' . h($zh ? '你的名字，可能还在等你。' : 'The name you want may still be free.') . '</h2>'
        . '<p>' . h($zh
            ? '注册一个账号只要一分钟，名字本身免费。如果它还在，就没什么可犹豫的了。'
            : 'An account takes a minute and the name itself is free. If it is still available, there is nothing left to decide.') . '</p>'
        . '</div>'
        . '<a class="btn btn-primary" href="' . h(vcs_url('account/register.php')) . '">'
        . vcs_t('免费注册', 'Create a free account') . vcs_icon('arrow')
        . '</a>'
        . '</div></div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 9. Whole landing page body                                          *
 * ------------------------------------------------------------------ */

/**
 * Everything the home page body needs, in the register.vc.ci order: hero, features, steps, DNS band,
 * the suffix directory (the existing vc_directory() when it is loaded), the FAQ and the CTA.
 *
 * The two numbers the hero shows are read here, guarded: an unreachable database makes the page say
 * zero rather than fail.
 */
function vcs_landing(string $siteTitle): string
{
    $domains = 0;
    if (function_exists('db_value')) {
        try {
            $domains = (int)db_value("SELECT COUNT(*) FROM domains WHERE status = 'active'", [], 0);
        } catch (Throwable $e) {
            $domains = 0;
        }
    }

    $zones = [];
    if (function_exists('zone_list')) {
        try {
            $zones = zone_list(true);
        } catch (Throwable $e) {
            $zones = [];
        }
    }
    if (!is_array($zones)) {
        $zones = [];
    }

    $out  = vcs_hero($siteTitle, $domains, $zones) . "\n";
    // Keep the PSL clarification directly above the "why freeDNS.my" block.
    $out .= vcs_psl_notice() . "\n";
    $out .= vcs_features() . "\n";
    $out .= vcs_steps() . "\n";
    $out .= vcs_dns_band() . "\n";

    // The suffix directory already exists in inc/views.php; reuse it rather than keeping two lists.
    if (function_exists('vc_directory')) {
        try {
            $out .= (string)vc_directory() . "\n";
        } catch (Throwable $e) {
            // a broken directory must not take the whole home page down
        }
    }

    $out .= vcs_partner_dnshe() . "\n";
    // Eight cards for other registries, under the DNSHE band. The full list lives on /partners.php.
    $out .= vcs_partner_cards() . "\n";
    $out .= vcs_faq(6) . "\n";
    $out .= vcs_cta();

    return $out;
}

/* ------------------------------------------------------------------ *
 * 10. Footer                                                          *
 * ------------------------------------------------------------------ */

/**
 * The four-column public footer and the small print line under it.
 *
 * Columns: brand, Product, Registry, Community. The bottom line carries the copyright, the contact
 * address, the three-interface switch (the current one is marked), the light/dark links and the
 * language links. External links (Telegram, QQ) are the only absolute addresses in this file.
 */
function vcs_footer(string $siteTitle): string
{
    $zh      = vcs_zh();
    $title   = trim($siteTitle) !== '' ? trim($siteTitle) : vcs_site_title();
    $contact = vcs_contact_email();

    $product = [
        ['href' => vcs_url('account/register.php'), 'zh' => '注册账号', 'en' => 'Register a name'],
        ['href' => vcs_url('account/login.php'),    'zh' => '登录',     'en' => 'Sign in'],
        ['href' => vcs_url('account/new-domain.php'),'zh' => '新域名',   'en' => 'Get a name'],
        ['href' => vcs_url('domains.php'),          'zh' => '已注册域名', 'en' => 'Browse names'],
    ];
    if (function_exists('fd_merchant_url')) {
        $product[] = ['href' => fd_merchant_url(), 'zh' => '商户登录', 'en' => 'Merchant sign-in'];
    }
    $registry = [
        ['href' => vcs_url('whois.php'),            'zh' => 'WHOIS',    'en' => 'WHOIS'],
        ['href' => vcs_url('doc.php'),              'zh' => '说明文件', 'en' => 'Docs'],
        ['href' => vcs_url('faq.php'),              'zh' => '常见问题', 'en' => 'FAQ'],
        ['href' => vcs_url('legal.php'),            'zh' => '服务条款', 'en' => 'Terms'],
        ['href' => vcs_url('legal.php?doc=privacy'), 'zh' => '隐私说明', 'en' => 'Privacy'],
    ];
    $community = [
        ['href' => 'https://t.me/freednsmy', 'zh' => 'Telegram 群', 'en' => 'Telegram', 'external' => true],
        ['href' => 'https://qm.qq.com/cgi-bin/qm/qr?k=111812136', 'zh' => 'QQ 群', 'en' => 'QQ group', 'external' => true],
        ['href' => vcs_url('blog/'),   'zh' => '博客',     'en' => 'Blog'],
        ['href' => vcs_url('prs.php'), 'zh' => 'PR 讨论',  'en' => 'PR discussions'],
        ['href' => vcs_url('about.php'), 'zh' => '关于我们', 'en' => 'About us'],
        ['href' => 'https://dnshe.com', 'zh' => 'DNSHE（新加坡公益平台）', 'en' => 'DNSHE (Singapore public-interest platform)', 'external' => true],
    ];

    $column = static function (string $heading, array $links) use ($zh, $contact): string {
        $out = '<div class="footer-col"><h4>' . h($heading) . '</h4><ul>';
        foreach ($links as $link) {
            $label = h($zh ? $link['zh'] : $link['en']);
            if (!empty($link['external'])) {
                $out .= '<li><a href="' . h($link['href']) . '" rel="noopener noreferrer">' . $label . '</a></li>';
            } else {
                $out .= '<li><a href="' . h($link['href']) . '">' . $label . '</a></li>';
            }
        }
        if ($contact !== '' && $heading === ($zh ? '社区' : 'Community')) {
            $out .= '<li><a href="mailto:' . h($contact) . '">' . vcs_t('写信给我们', 'Write to us') . '</a></li>';
        }

        return $out . '</ul></div>';
    };

    $blurb = $zh
        ? 'freedns.my 是一个独立运营的免费二级域名注册局：免费的名字、自己能改的解析，还有云服务器。'
        : 'freedns.my is an independent registry for free second-level names: the name, a DNS panel you control, and a cloud server to go with it.';
    $colon = $zh ? '：' : ': ';

    $bottom = '<div class="footer-bottom">'
        . '<span class="footer-copy">&copy; ' . h(date('Y')) . ' ' . h($title) . ' &middot; '
        . vcs_t('独立运营的免费二级域名注册局', 'an independent registry for free second-level names') . '</span>'
        . ($contact !== ''
            ? '<span class="footer-contact"><a href="mailto:' . h($contact) . '">' . h($contact) . '</a></span>'
            : '')
        . '<span class="footer-switch">' . vcs_t('界面', 'Interface') . h($colon) . vcs_interface_links() . '</span>'
        . '<span class="footer-theme">' . vcs_t('主题', 'Theme') . h($colon) . vcs_theme_links() . '</span>'
        . '<span class="footer-lang">' . vcs_t('语言', 'Language') . h($colon)
        . (function_exists('lang_line_html') ? lang_line_html() : vcs_language_links()) . '</span>'
        . '</div>';

    return '<footer class="site-footer"><div class="container">'
        . '<div class="footer-grid">'
        . '<div class="footer-col footer-brand">'
        . vcs_logo($title)
        . '<p class="footer-blurb">' . h($blurb) . '</p>'
        . '</div>'
        . $column($zh ? '产品' : 'Product', $product)
        . $column($zh ? '注册局' : 'Registry', $registry)
        . $column($zh ? '社区' : 'Community', $community)
        . '</div>'
        . $bottom
        . '</div></footer>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 11. Auth layout (login, register, forgot, reset, verify)            *
 * ------------------------------------------------------------------ */

/**
 * Opening half of the auth-card layout: .auth-wrap with a one-line .auth-top (logo and a single link)
 * and .auth-main > .auth-card with the optional step line, the H1 and the subtitle.
 *
 * No <!doctype>, <head> or <body>: the normal page_header() still prints the document, which keeps the
 * flash messages, the meta tags and the page title exactly as they are. Print the form after this and
 * call vcs_auth_close() afterwards.
 *
 * @param string $kicker optional line above the H1 (e.g. "01 Account · 02 Claim a name"); escaped as text
 */
function vcs_auth_open(string $title, string $subtitle = '', string $kicker = ''): string
{
    $zh     = vcs_zh();
    $year   = date('Y');
    $titleS = vcs_site_title();
    $merchantHost = function_exists('fd_merchant_host') && fd_merchant_host();

    $point = static function (string $text): string {
        return '<li>' . vcs_icon('check') . '<span>' . h($text) . '</span></li>';
    };
    $points = $merchantHost
        ? ($zh
            ? $point('无限域名，无限配额') . $point('域名永久有效') . $point('开放平台应用自动通过') . $point('API 5000 次/分钟，可调')
            : $point('Unlimited domains and quota') . $point('Permanent names') . $point('Open-platform apps approved automatically') . $point('5,000 API requests/minute, configurable'))
        : ($zh
            ? $point('免费注册，续期免费') . $point('开通即生效，解析自己改') . $point('API、DDNS 同一个控制台')
            : $point('Free to register, free to renew') . $point('Live at once, records you control') . $point('API and DDNS in one console'));

    $out = '<div class="auth-split">'
        . '<aside class="auth-visual">'
        . '<div class="auth-visual-top">' . vcs_logo($titleS) . '</div>'
        . '<div class="auth-visual-body">'
        . '<span class="auth-eyebrow">' . h($merchantHost
            ? ($zh ? 'freedns.my · 商户中心' : 'freedns.my · merchant console')
            : ($zh ? '免费二级域名 · 注册局' : 'Free subdomains · a registry')) . '</span>'
        . '<h2 class="auth-slogan">'
        . ($merchantHost
            ? ($zh ? '商户专用，<br>一个更简单的控制台。' : 'A console of its own,<br>built for your business.')
            : ($zh ? '给你的项目，<br>一个真正属于它的名字。' : 'A name of your own,<br>for everything you build.'))
        . '</h2>'
        . '<p class="auth-slogan-sub">' . h($merchantHost
            ? ($zh ? '无限域名、永久有效、开放平台应用自动通过，API 限速按账号设置。' : 'Unlimited domains, permanent names, auto-approved open-platform apps and a per-account API allowance.')
            : ($zh ? '免费域名、自己的解析面板和云服务器，全在一个账号里。' : 'Free names, a DNS panel you control, and cloud servers - all in one account.')) . '</p>'
        . '<ul class="auth-points">' . $points . '</ul>'
        . '</div>'
        . '<div class="auth-visual-foot">&copy; ' . h($year) . ' ' . h($titleS)
        . ' &middot; ' . h($merchantHost
            ? ($zh ? 'dash.freedns.my 商户中心' : 'dash.freedns.my merchant console')
            : ($zh ? '独立运营的免费二级域名注册局' : 'an independent free subdomain registry')) . '</div>'
        . '</aside>'
        . '<main class="auth-panel"><div class="auth-panel-inner"><div class="auth-card">'
        . '<div class="auth-brand-mobile">' . vcs_logo($titleS) . '</div>';

    if (trim($kicker) !== '') {
        $out .= '<div class="auth-steps">' . h($kicker) . '</div>';
    }
    $out .= '<h1>' . h($title) . '</h1>';
    if (trim($subtitle) !== '') {
        $out .= '<p class="sub">' . h($subtitle) . '</p>';
    }

    return $out;
}

/**
 * Closing half of the auth layout: ends the card, the right-hand column and the split grid, and prints
 * the one small line under the card that points back to the home page and the documentation.
 */
function vcs_auth_close(): string
{
    if (function_exists('fd_merchant_host') && fd_merchant_host()) {
        return '</div>'
            . '<p class="auth-foot">'
            . '<a href="' . h(fd_main_site_url()) . '">' . vcs_t('返回 freedns.my 主站', 'Back to freedns.my') . '</a>'
            . ' &middot; <a href="' . h(fd_main_site_url('account/login.php')) . '">' . vcs_t('普通用户登录', 'Normal sign-in') . '</a>'
            . '</p></div></main></div>';
    }

    return '</div>'
        . '<p class="auth-foot">'
        . '<a href="' . h(vcs_url('index.php')) . '">' . vcs_t('返回首页', 'Back to the home page') . '</a>'
        . ' &middot; <a href="' . h(vcs_url('doc.php')) . '">' . vcs_t('说明文件', 'Documentation') . '</a>'
        . '</p></div></main></div>';
}

/* ------------------------------------------------------------------ *
 * 12. Page heads                                                      *
 * ------------------------------------------------------------------ */

/**
 * The shared .section-head of a public interior page: optional kicker, an H1 and an optional
 * one-line description. Use it as the first thing inside the page content (the container itself is
 * provided by the page frame) so whois/status/doc/domains all open the same way.
 */
function vcs_page_head(string $title, string $sub = '', string $kicker = ''): string
{
    $out = '<div class="section-head">';
    if (trim($kicker) !== '') {
        $out .= '<span class="kicker">' . h($kicker) . '</span>';
    }
    $out .= '<h1>' . h($title) . '</h1>';
    if (trim($sub) !== '') {
        $out .= '<p class="sub">' . h($sub) . '</p>';
    }

    return $out . '</div>' . "\n";
}

/**
 * The console page head: H1, subtitle and up to a few buttons on the right.
 *
 * $actionsHtml is printed raw on purpose - the caller builds it with h()/url() (for example
 * '<a class="btn btn-primary btn-sm" href="...">Add</a>'). It must never contain request data.
 */
function vcs_console_page_head(string $title, string $sub = '', string $actionsHtml = ''): string
{
    $out = '<div class="vc-page-head"><div class="vc-page-head-text">'
        . '<h1>' . h($title) . '</h1>';
    if (trim($sub) !== '') {
        $out .= '<p class="sub">' . h($sub) . '</p>';
    }
    $out .= '</div>';

    if (trim($actionsHtml) !== '') {
        $out .= '<div class="vc-page-head-actions">' . $actionsHtml . '</div>';
    }

    return $out . '</div>' . "\n";
}

/* ------------------------------------------------------------------ *
 * 13. Optional token cheat sheet                                      *
 * ------------------------------------------------------------------ */

/**
 * A small collapsible reference for whoever edits the skin: the handful of design tokens the pages in
 * this file are built with. Nothing on the public pages calls it; the operator's documentation page
 * may print it when it explains the interfaces.
 */
function vcs_tokens_help(): string
{
    $zh = vcs_zh();

    return '<div class="faq tokens-help"><details>'
        . '<summary>' . vcs_t('设计变量速查（给维护者）', 'Design tokens (for maintainers)') . '</summary>'
        . '<div class="tokens-help-body">'
        . '<p class="small">' . vcs_t(
            '这些是 vc 界面里唯一的主色与灰阶；新加的组件请沿用它们，不要引入新的颜色。',
            'These are the only accent and slate values the vc skin uses. New components should reuse them, not add colours.'
        ) . '</p>'
        . '<pre>--blue-600  #2563eb   action / link'
        . "\n" . '--blue-700  #1d4ed8   hover'
        . "\n" . '--ink       #0b1220   body text'
        . "\n" . '--slate-600 #475569   secondary text'
        . "\n" . '--slate-400 #94a3b8   hints and table heads'
        . "\n" . '--line      #e2e8f0   1px borders'
        . "\n" . '--bg        #f1f5f9   canvas'
        . "\n" . '--card      #ffffff   panels'
        . "\n" . '--r-lg 10px  --r-md 8px  --r-sm 6px'
        . "\n" . '--font-body "Open Sans", system-ui, "PingFang SC", "Microsoft YaHei", sans-serif</pre>'
        . '</div></details></div>' . "\n";
}
