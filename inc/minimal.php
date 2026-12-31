<?php
declare(strict_types=1);

/**
 * freedns.my - the Minimal UI (极简UI), in the manner of the EU.org registry console.
 *
 * Restored from the withdrawn /euorg/ pages: hand-written rather than restyling the console - white
 * page, Verdana text at a comfortable size, a one-line menu bar, cyan rounded buttons, fieldsets for
 * the form sections and monospaced output for the checks. No theme stylesheet, no scripts, no site
 * chrome.
 *
 * Only e-mail and password sign-in is offered here: no GitHub, no NodeLoc, on purpose. New domain
 * registrations and record management use the current console pages, so quotas, validation, review
 * and instant publishing stay in one place.
 */

/* ------------------------------------------------------------------ helpers */

/** A URL inside the Minimal UI, honouring an installation under a base path. */
function minimal_url(string $path = 'index.php'): string
{
    $path = ltrim($path, '/');

    return function_exists('url') ? url('minimal/' . $path) : '/minimal/' . $path;
}

/** The site-local path of a Minimal UI page, for redirects and the login `next` value. */
function minimal_path(string $path = 'index.php'): string
{
    $parsed = parse_url(minimal_url($path), PHP_URL_PATH);

    return is_string($parsed) && $parsed !== '' ? $parsed : '/minimal/' . ltrim($path, '/');
}

function minimal_escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function minimal_user(): ?array
{
    if (!function_exists('current_user')) {
        return null;
    }

    return current_user();
}

/* ------------------------------------------------------------------ page frame */

function minimal_head(string $title): void
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    $lang = function_exists('lang') ? (string)lang() : 'en';
    echo "<!DOCTYPE html>\n<html lang=\"" . minimal_escape($lang) . "\">\n<head>\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<title>' . minimal_escape($title) . "</title>\n"
        . '<link rel="icon" type="image/x-icon" href="/favicon.ico">' . "\n"
        . '<link rel="icon" type="image/svg+xml" href="/favicon.svg">' . "\n"
        . "<style>\n"
        . "html{background:#fff;color:#000}\n"
        . "body{margin:0;padding:10px 12px 40px;background:#fff;color:#000;\n"
        . "  font:19px/1.4 Verdana,Geneva,\"DejaVu Sans\",Arial,sans-serif}\n"
        . "p{margin:12px 0}\n"
        . "a{color:#0000cc;text-decoration:underline}\n"
        . "a:visited{color:#551a8b}\n"
        . "h1{font-size:34px;line-height:1.15;font-weight:bold;margin:16px 0 14px}\n"
        . "h2{font-size:23px;line-height:1.2;font-weight:bold;margin:24px 0 10px}\n"
        . "hr{border:0;border-top:1px solid #999;margin:16px 0}\n"
        . "hr.thick{border-top:2px solid #999}\n"
        . "table{border-collapse:collapse;margin:10px 0;font-size:18px}\n"
        . "th,td{text-align:left;padding:4px 16px 4px 0;vertical-align:top}\n"
        . "th{font-weight:bold}\n"
        . "fieldset{border:1px solid #b9b9b9;margin:26px 0;padding:20px 16px 14px;min-width:0}\n"
        . "legend{font-size:19px;padding:0 6px}\n"
        . "label{display:inline-block}\n"
        . "input[type=text],input[type=password],input[type=email],select,textarea\n"
        . "  {font:18px Verdana,Geneva,sans-serif;border:1px solid #7a7a7a;background:#fff;color:#000;\n"
        . "   padding:2px 5px;max-width:100%}\n"
        . "input[type=checkbox],input[type=radio]{width:18px;height:18px;vertical-align:-2px}\n"
        . ".pillet{display:inline-block;background:#63c7e6;color:#fff;font-weight:bold;font-size:19px;\n"
        . "  padding:6px 14px;border:3px solid #bfe9f5;border-radius:10px;text-decoration:none;\n"
        . "  box-shadow:0 0 0 1px #63c7e6 inset}\n"
        . ".pillet:hover{background:#4fb9dc;color:#fff;text-decoration:none}\n"
        . ".pillet:visited{color:#fff}\n"
        . "input[type=submit]{background:#63c7e6;color:#fff;font:bold 19px Verdana,Geneva,sans-serif;\n"
        . "  padding:6px 16px;border:3px solid #bfe9f5;border-radius:10px;cursor:pointer}\n"
        . "input[type=submit]:hover{background:#4fb9dc}\n"
        . ".bar{font-size:18px;margin:0 0 8px}\n"
        . ".bar a,.bar span{margin-right:4px}\n"
        . ".bar b{font-weight:bold}\n"
        . "pre{font:15px/1.35 \"Courier New\",monospace;white-space:pre-wrap;margin:14px 0;color:#000}\n"
        . ".err{color:#b00;font-weight:bold}\n"
        . ".ok{color:#060}\n"
        . ".msg{padding:6px 8px;border:1px solid #999;margin:10px 0;font-size:17px}\n"
        . ".msg.error{border-color:#900;color:#900}\n"
        . ".msg.ok{border-color:#060;color:#060}\n"
        . ".small{font-size:16px;color:#333}\n"
        . ".hint{font-size:16px;color:#333}\n"
        . "</style>\n</head>\n<body>\n";

    foreach (function_exists('take_flashes') ? take_flashes() : [] as $flash) {
        $type = in_array((string)($flash['type'] ?? ''), ['error', 'ok', 'info'], true)
            ? (string)$flash['type'] : 'info';
        echo '<p class="msg ' . minimal_escape($type) . '">'
            . minimal_escape((string)($flash['message'] ?? '')) . "</p>\n";
    }
}

function minimal_foot(): void
{
    echo "<hr>\n"
        . '<p class="small">极简UI (Minimal UI) &mdash; free domain names &middot; '
        . '<a href="' . minimal_escape(minimal_url('index.php')) . '">home</a> &middot; '
        . '<a href="' . minimal_escape(minimal_url('account.php')) . '">domains</a> &middot; '
        . '<a href="' . minimal_escape(url('index.php')) . '">standard interface</a></p>' . "\n"
        . "</body>\n</html>\n";
}

/**
 * The one-line menu the registrar shows on every signed-in page:
 *
 *   Domains  USERNAME : Password  Two-Factor  Information  [Logout]
 */
function minimal_bar(?array $user, string $active = ''): void
{
    $home = minimal_escape(minimal_url('index.php'));
    if ($user === null) {
        echo '<p class="bar"><a href="' . $home . '"><b>极简UI</b></a> : '
            . '<a href="' . $home . '">Home</a> : '
            . '<a href="' . minimal_escape(minimal_url('login.php')) . '">Sign in</a> : '
            . '<a href="' . minimal_escape(url('account/register.php')) . '">Create an account</a></p>'
            . "\n<hr>\n";

        return;
    }

    $name     = minimal_escape((string)$user['username']);
    $domains  = minimal_escape(minimal_url('account.php'));
    $logout   = minimal_escape(minimal_url('account.php?do=logout'));
    echo '<p class="bar"><a href="' . $home . '"><b>极简UI</b></a> &nbsp;'
        . ($active === 'domains' ? '<b>Domains</b>' : '<a href="' . $domains . '">Domains</a>')
        . ' &nbsp;<span>' . $name . '</span> : '
        . '<a href="' . minimal_escape(url('account/forgot.php')) . '">Password</a> '
        . '<a href="' . minimal_escape(url('account/security.php')) . '">Two-Factor</a> '
        . '<a href="' . $domains . '?do=info">Information</a> '
        . '<a class="pillet" href="' . $logout . '">Logout</a>'
        . "</p>\n<hr>\n";
}

/** The cyan "New Domain" pill. Registration itself uses the current console form. */
function minimal_new_domain_button(): void
{
    echo '<p><a class="pillet" href="' . minimal_escape(url('account/new-domain.php')) . '">New Domain</a></p>' . "\n";
}

function minimal_messages(array $errors, array $notices = []): void
{
    foreach ($errors as $e) {
        echo '<p class="err">' . minimal_escape((string)$e) . "</p>\n";
    }
    foreach ($notices as $n) {
        echo '<p class="ok">' . minimal_escape((string)$n) . "</p>\n";
    }
}

/* ------------------------------------------------------------------ guard */

function minimal_require_user(): array
{
    fd_start_session();
    $user = minimal_user();
    if ($user === null) {
        $next = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), minimal_path('account.php'));
        header('Location: ' . minimal_url('login.php') . '?next=' . rawurlencode($next), true, 302);
        exit;
    }

    return $user;
}

function minimal_status_flag(string $status): string
{
    return [
        'active'    => '',
        'pending'   => 'REVIEW',
        'rejected'  => 'REFUSED',
        'suspended' => 'SUSPENDED',
        'deleted'   => 'DELETED',
    ][$status] ?? strtoupper($status);
}
