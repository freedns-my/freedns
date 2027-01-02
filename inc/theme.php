<?php
declare(strict_types=1);

/**
 * freedns.my - the interface theme.
 *
 * Four interfaces are offered:
 *
 *   classic   the site as it always looked - monospace, rules, tables. The default for old
 *             engines (IE, Edge Legacy, old Android WebViews), and the one that is always kept;
 *   vc        the Modern UI (the vc.ci palette: slate page, white cards, blue actions). The
 *             default for modern browsers, and the look of the console and the back office.
 *   modern2   UI 2.0: the card interface with a full-width top bar, a home-page hero and an
 *             optional console sidebar. A selectable skin; Modern UI stays the default.
 *   minimal   极简UI (Minimal UI): the restored EU.org-style minimal pages under /minimal/, framed by
 *             inc/minimal.php. It is not a stylesheet skin - it has its own pages, is opened
 *             explicitly (console Interface page, footer link, ?ui=minimal) and is never auto-picked.
 *
 * The plain-text skin and the dark (yunamo) skin were withdrawn by the operator and are no longer
 * part of the registry. The standalone EU.org-style pages came back as 极简UI under /minimal/;
 * old /euorg/ URLs redirect there. UI 2.0 (modern2) is back as a selectable skin; it is never
 * auto-picked, so visitors keep the Modern UI unless they choose UI 2.0 themselves.
 *
 * How the interface is chosen, in this order - each step matters:
 *
 *   1. AN EXPLICIT CHOICE WINS. Somebody who switched interface in the console keeps it for the
 *      session (theme_store()). ?ui=classic / ?ui=vc / ?ui=modern2 lets a visitor look at any skin
 *      without a cookie, which is also how the switch can be tested on a browser that auto-picks.
 *      ?ui=minimal (also the old ?ui=plain / ?ui=euorg) opens the Minimal UI instead; that is
 *      handled in inc/bootstrap.php, because Minimal UI has its own pages rather than a skin.
 *   2. THE BROWSER DECIDES. With no choice made, fd_ui_default() (inc/browser.php) answers for the
 *      user agent: Blink, Gecko and WebKit get the Modern UI; IE, Edge Legacy and old Android
 *      WebViews get the classic interface, because they cannot render the modern stylesheet well.
 *   3. THE OPERATOR CAN TURN STEP 2 OFF. The setting `ui_auto_pick` (default on) restores the older
 *      behaviour: visitors get the classic interface and only holders see the Modern UI.
 *
 * Careful with names: theme() in views.php is the LIGHT/DARK mode, not the interface version.
 * Everything that could be confused with it is called theme_<something>() on purpose.
 */

/**
 * The interfaces, with what they are called on screen and the stylesheet each one inlines.
 *
 * 'file' is relative to the site root; '' means the classic look, which is the stylesheet that
 * views.php has always printed by itself.
 */
function themes(): array
{
    return [
        'classic' => [
            'en' => 'Classic',
            'zh' => '经典界面',
            'file' => '',
        ],
        'modern2' => [
            'en' => 'UI 2.0',
            'zh' => 'UI 2.0',
            'file' => 'assets/theme-modern2.css',
        ],
        /* The vc.ci palette: slate background, white cards, one blue for actions. */
        'vc' => [
            'en' => 'Modern UI',
            'zh' => '现代界面',
            'file' => 'assets/theme-vc.css',
            'extra' => ['assets/theme-vc-shell.css', 'assets/theme-vc-app.css', 'assets/theme-vc-site.css', 'assets/partner-ratings.css', 'assets/theme-vc-preview.css'],
        ],
    ];
}

/**
 * The skins a holder may pick: the Modern UI, UI 2.0 and the classic interface.
 *
 * Minimal UI is listed separately by account/theme.php and opened at /minimal/; it is not a skin.
 */
function theme_choices(): array
{
    $out = [];
    foreach (['vc', 'modern2', 'classic'] as $key) {
        $info = themes()[$key] ?? null;
        if ($info !== null) {
            $out[$key] = $info;
        }
    }

    return $out;
}

/** Is this an interface the registry knows? */
function theme_valid(string $theme): bool
{
    return array_key_exists($theme, themes());
}

/** What an interface is called on screen. */
function theme_label(string $theme): string
{
    $info = themes()[$theme] ?? null;
    if ($info === null) {
        return $theme;
    }
    $zh = function_exists('lang') && is_zh();

    return (string)($zh ? ($info['zh'] ?? $info['en']) : $info['en']);
}

/**
 * Is this request being served by the standalone Minimal UI pages under /minimal/ (or the legacy
 * /euorg/ redirects)? Those pages print their own frame through inc/minimal.php, so they are not a
 * skin in themes(); this only lets an interface list mark them as current.
 */
function theme_is_minimal(): bool
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));

    return (bool)preg_match('#(^|/)(minimal|euorg)/#', $script);
}

/** Is the UI 2.0 card interface in force for this request? */
function theme_is_modern2(): bool
{
    return theme_active() === 'modern2';
}

/**
 * The interface that is in force for this request.
 */
function theme_active(): string
{
    /* The back office always wears the Modern UI. */
    if (function_exists('is_admin_area') && is_admin_area()) {
        return 'vc';
    }

    /* Merchant accounts keep the Modern UI workspace they had on dash; classic does not apply. */
    if (function_exists('current_user') && function_exists('user_is_merchant')) {
        $fdThemeUser = current_user();
        if ($fdThemeUser !== null && user_is_merchant($fdThemeUser)) {
            return 'vc';
        }
    }

    /* The Preview console is a Modern UI shell; its pages always wear the vc skin. */
    if (function_exists('fd_console_preview_active') && fd_console_preview_active()) {
        return 'vc';
    }

    /* ?ui= wins over whatever was stored earlier, so the buttons in the headers
     * always do what they say. */
    $guest = strtolower(trim((string)($_GET['ui'] ?? '')));
    if (theme_valid($guest)) {
        if (function_exists('theme_store')) {
            theme_store($guest);
        }

        return $guest;
    }

    $kept = strtolower((string)($_SESSION['fd_theme'] ?? ''));
    if (theme_valid($kept)) {
        return $kept;
    }

    /* The skin a holder picked also lives in a cookie, so it stays on the sign-in page after signing out:
     * the choice belongs to the browser, not to the session. */
    $cookie = strtolower(trim((string)($_COOKIE['fd_skin'] ?? '')));
    if (theme_valid($cookie)) {
        return $cookie;
    }

    $user = function_exists('current_user') ? current_user() : null;

    // Visitors, with the automatic pick switched off: classic, exactly as before that feature.
    if ($user === null && function_exists('setting_bool') && !setting_bool('ui_auto_pick', true)) {
        return 'classic';
    }

    /* An explicit choice in the settings wins over the browser-capability guess: the operator picked the
     * interface every visitor should get, and a visitor is not supposed to be silently dropped into a
     * different one because their browser happens to be new. */
    if (function_exists('theme_default')) {
        $chosen = theme_default();
        if (theme_valid($chosen) && $chosen !== 'classic') {
            return $chosen;
        }
    }

    if (function_exists('fd_ui_default')) {
        $auto = fd_ui_default();
        if (theme_valid($auto)) {
            return $auto;
        }
    }

    return 'classic';
}

/** Remembers the choice for the session and the browser. */
function theme_store(string $theme): bool
{
    if (!theme_valid($theme)) {
        return false;
    }
    $_SESSION['fd_theme'] = $theme;

    if (!headers_sent()) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        @setcookie('fd_skin', $theme, [
            'expires'  => time() + 60 * 60 * 24 * 30,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => false,   // the switch links may need to read it in the page, and it is not a secret
            'samesite' => 'Lax',
        ]);
        $_COOKIE['fd_skin'] = $theme;
    }

    return true;
}

/**
 * Only omit console-only CSS on known public templates. Unknown extensions, account
 * pages, auth and the Preview console retain the complete existing stack.
 * A null route selects the unchanged non-public stack.
 */
function theme_files_for_page(string $active, ?string $publicRoute = null): array
{
    $definition = themes()[$active] ?? [];
    $base = (string)($definition['file'] ?? '');
    if ($base === '') {
        return [];
    }
    $files = array_merge([$base], (array)($definition['extra'] ?? []));
    if ($active !== 'vc' || $publicRoute === null) {
        return $files;
    }

    $known = ['/', '/index.php', '/home.php', '/domains.php', '/whois.php', '/doc.php', '/faq.php',
        '/partners.php', '/status.php', '/market.php', '/language.php'];
    if (in_array($publicRoute, $known, true)) {
        $omit = ['assets/theme-vc-app.css', 'assets/theme-vc-preview.css'];
        if (!in_array($publicRoute, ['/', '/index.php', '/home.php', '/partners.php'], true)) {
            $omit[] = 'assets/partner-ratings.css';
        }
        $files = array_values(array_diff($files, $omit));
    }
    $files[] = 'assets/registry-public.css';
    return $files;
}

/**
 * Everything the interface adds to <head>.
 *
 * The stylesheet is written straight into the page when the file is readable, and only linked when it
 * is not: a missing file, a rule that blocks /assets/, or a stale copy on the web server used to make
 * a switch look like it did nothing at all, and inlining removes every one of those failure modes.
 */
function theme_head(?string $publicRoute = null): string
{
    $files = theme_files_for_page(theme_active(), $publicRoute);
    $out   = '';
    foreach ($files as $one) {
        $path = (defined('FD_ROOT') ? FD_ROOT : dirname(__DIR__)) . '/' . $one;
        if (is_readable($path)) {
            $css = (string)@file_get_contents($path);
            if (trim($css) !== '') {
                $out .= "<style>\n/* " . $one . ", inlined */\n" . $css . "\n</style>\n";
                continue;
            }
        }
        $out .= '<link rel="stylesheet" href="'
            . h(function_exists('url') ? url($one) : $one) . '">' . "\n";
    }

    return $out;
}

/** A comment in the source saying which interface this page is, for anybody reading the HTML. */
function theme_marker(): string
{
    return '<!-- interface: ' . theme_active() . " -->\n";
}

/** The class the <body> carries, so every interface can be told apart in one stylesheet. */
function theme_body_class(): string
{
    return 'theme-' . theme_active();
}

/**
 * The interface the operator chose as the default (setting "ui_default").
 *
 * Kept because the page code asks for it when it needs to know what a visitor with no session and
 * no browser match would get. Any unknown value falls back to the classic interface, so a stale
 * setting cannot bring a withdrawn interface back.
 *
 * The database being unreachable must never break a page, hence the guard and the cache.
 */
function theme_default(): string
{
    static $cached = null;

    if ($cached === null) {
        $cached = 'classic';
        try {
            if (function_exists('setting')) {
                $value = strtolower(trim((string)setting('ui_default', 'classic')));
                if (theme_valid($value)) {
                    $cached = $value;
                }
            }
        } catch (\Throwable $e) {
            $cached = 'classic';
        }
    }

    return $cached;
}
