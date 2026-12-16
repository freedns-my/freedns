<?php
declare(strict_types=1);

/**
 * freedns.my - the blocklist.
 *
 * Two independent lists, both in the "blocklist" table:
 *
 *   email  the address is allowed to register (the attempt is recorded for the operator) but the console
 *          answers a plain 403: "you are not in our service area".
 *   ip     that address gets a 403 on the public site. The back office is exempt on purpose - otherwise an
 *          operator who blocked their own address could not undo it.
 *
 * Nothing here runs on its own: bootstrap.php calls blocklist_guard_site() and the console calls
 * blocklist_guard_console(). Both only read.
 */

function blocklist_ready(): bool
{
    return db_one("SHOW TABLES LIKE 'blocklist'") !== null;
}

function blocklist_norm_email(string $email): string
{
    return strtolower(trim($email));
}

function blocklist_norm_ip(string $ip): string
{
    return strtolower(trim($ip));
}

/** The active row for one address, or null. */
function blocklist_lookup(string $kind, string $value): ?array
{
    if (!blocklist_ready()) {
        return null;
    }
    $norm = $kind === 'ip' ? blocklist_norm_ip($value) : blocklist_norm_email($value);
    if ($norm === '') {
        return null;
    }

    return db_one('SELECT * FROM blocklist WHERE kind = ? AND value_norm = ? AND active = 1 LIMIT 1', [$kind, $norm]);
}

function blocklist_email_blocked(string $email): bool
{
    return blocklist_lookup('email', $email) !== null;
}

function blocklist_ip_blocked(string $ip): bool
{
    return blocklist_lookup('ip', $ip) !== null;
}

/** Remember that a blocked address turned up. Never throws. */
function blocklist_record(array $row, string $event, string $detail = '', string $ip = ''): void
{
    try {
        db_query('UPDATE blocklist SET hits = hits + 1, last_hit_at = NOW() WHERE id = ?', [(int)$row['id']]);
        db_query(
            'INSERT INTO blocklist_events (block_id, kind, value, event, detail, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [(int)$row['id'], (string)$row['kind'], (string)$row['value'], $event,
             $detail === '' ? null : mb_substr($detail, 0, 250), $ip === '' ? null : mb_substr($ip, 0, 60)]
        );
    } catch (Throwable $e) {
        // blocking must never fail because logging failed
    }
}

/** One page, three lines, the same for both lists. Gives up the request. */
function blocklist_deny(string $reason, string $zhLine, string $enLine): void
{
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
    }
    $zh = function_exists('is_zh') && is_zh();
    $line = $zh ? $zhLine : $enLine;
    echo '<!DOCTYPE html><html lang="' . ($zh ? 'zh-CN' : 'en') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>403</title><style>'
        . 'body{font:16px/1.7 "Courier New",monospace;margin:0;padding:12vh 8vw;background:#fff;color:#111}'
        . 'h1{font-size:1.4rem;margin:0 0 .6em}p{margin:.4em 0;max-width:44rem}'
        . 'code{background:#f2f2f2;padding:0 .3em}'
        . '</style></head><body>'
        . '<h1>' . ($zh ? '403 禁止访问' : '403 Forbidden') . '</h1>'
        . '<p>' . htmlspecialchars($line, ENT_QUOTES) . '</p>'
        . '<p><code>' . htmlspecialchars($reason, ENT_QUOTES) . '</code></p>'
        . '</body></html>';
    exit;
}

/**
 * Called from bootstrap.php on every public request: the IP list.
 *
 * The back office is skipped so the list can always be edited; static assets are skipped so the 403 page
 * itself renders.
 */
function blocklist_guard_site(): void
{
    if (!blocklist_ready() || PHP_SAPI === 'cli') {
        return;
    }
    $path = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (str_contains($path, '/admin/') || str_contains($path, '/inc/')) {
        return;   // the operator must always be able to reach the back office
    }
    /* A suspended holder must be able to sign in, read the red notice and sign out. A suspended
     * session is let through (the separate suspension guard still freezes every mutation). A
     * visitor without a session may reach the sign-in / recovery / OAuth start pages; an active
     * session from a blocklisted address may only sign out. */
    $signedIn = function_exists('current_user') ? current_user() : null;
    if ($signedIn !== null && function_exists('user_is_suspended') && user_is_suspended($signedIn)) {
        return;
    }
    if (function_exists('fd_auth_request_path') && fd_auth_request_path()
        && ($signedIn === null || fd_relative_request_path() === '/account/logout.php')) {
        return;
    }
    if (!function_exists('client_ip')) {
        return;
    }
    $ip  = (string)client_ip();
    $row = blocklist_lookup('ip', $ip);
    if ($row === null) {
        return;
    }
    blocklist_record($row, 'site', mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 200), $ip);
    blocklist_deny('ip ' . $ip,
        '你所在的地区并不在我们的支持范围中。',
        'Your region is not covered by this service.');
}

/** Called by the console before a page is rendered: the email list. */
function blocklist_guard_console(array $user): void
{
    if (!blocklist_ready()) {
        return;
    }
    if (function_exists('user_is_suspended') && user_is_suspended($user)) {
        return;   // suspended holders can still read the console and the reason
    }
    $email = (string)($user['email'] ?? '');
    $row   = blocklist_lookup('email', $email);
    if ($row === null) {
        return;
    }
    blocklist_record($row, 'console', (string)($user['username'] ?? ''), (string)client_ip());
    blocklist_deny('account ' . $email,
        '你并不在我们的服务范围，请更换账户。',
        'Your account is not covered by this service. Please use another account.');
}
