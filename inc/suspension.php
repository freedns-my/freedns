<?php
declare(strict_types=1);

/**
 * freedns.my - suspended accounts.
 *
 * A suspended account is not thrown off the site. The holder can still sign in and read the console,
 * sees a red notice with the recorded reason, and can sign out or change the cosmetic interface. Every
 * account or domain change is frozen: registering names, linking/unlinking OAuth accounts, changing
 * details or passwords, API tokens, closing the account, editing records, transfers, purchases, chat
 * messages, and so on.
 *
 * The guard runs once at the end of inc/bootstrap.php, before any page code. It is deliberately
 * deny-by-default for mutations: anything other than a read-only GET is refused unless it is an
 * authentication/read path. The IP/email blocklist guards let a suspended holder (and the login flow)
 * through, otherwise a banned account from a blocked address could never reach the console to read
 * the notice or appeal.
 */

/** The users.ban_reason column (upgrade-suspension-reason.sql). */
function users_ban_reason_column(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $ready = db_one("SHOW COLUMNS FROM users LIKE 'ban_reason'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** Is this account suspended? With no argument, asks about the signed-in user. */
function user_is_suspended(?array $user = null): bool
{
    if ($user === null && function_exists('current_user')) {
        $user = current_user();
    }

    return $user !== null && (string)($user['status'] ?? '') === 'suspended';
}

/**
 * The reason recorded for a suspended account.
 *
 * Prefers users.ban_reason; older suspensions only have the audit trail, so the latest
 * account_auto_banned / user_suspend entry is read as a fallback. Never returns HTML.
 */
function user_suspension_reason(array $user): string
{
    $id = (int)($user['id'] ?? 0);
    if ($id <= 0) {
        return '';
    }

    try {
        if (users_ban_reason_column()) {
            $row = db_one('SELECT ban_reason FROM users WHERE id = ?', [$id]);
            $reason = trim((string)($row['ban_reason'] ?? ''));
            if ($reason !== '') {
                return mb_substr($reason, 0, 500);
            }
        }
    } catch (Throwable $e) {
        // fall through to the audit trail
    }

    try {
        $row = db_one(
            "SELECT action, detail FROM audit_log
              WHERE target_type = 'user' AND target_id = ?
                AND action IN ('account_auto_banned', 'user_suspend')
              ORDER BY id DESC LIMIT 1",
            [$id]
        );
        if ($row !== null) {
            $detail = (string)($row['detail'] ?? '');
            if ((string)$row['action'] === 'account_auto_banned'
                && preg_match('/^.*?<[^>]*>:\s*(.+)$/s', $detail, $m)) {
                return mb_substr(trim($m[1]), 0, 500);
            }
            if ((string)$row['action'] === 'user_suspend'
                && preg_match('/->\s*suspended\s*:\s*(.+)$/s', $detail, $m)) {
                return mb_substr(trim($m[1]), 0, 500);
            }
        }
    } catch (Throwable $e) {
        // audit table may be absent on an old installation
    }

    return '';
}

/** The red notice shown on every page while the account is suspended. */
function suspension_banner_html(array $user): string
{
    $reason  = user_suspension_reason($user);
    $contact = trim((string)setting('contact_email', ''));
    if ($contact === '') {
        $contact = 'support@freedns.my';
    }

    $title  = t('account.suspended_title');
    $line1  = t('account.suspended_banner', $reason !== '' ? $reason : t('account.suspended_no_reason'));
    $line2  = t('account.suspended_frozen');
    $appeal = t('account.suspended_appeal');

    return '<div class="fd-suspended" role="alert" style="margin:0 0 18px;padding:14px 18px;'
        . 'border:2px solid #b42318;border-radius:10px;background:#fff1f0;color:#8a1c12;line-height:1.6">'
        . '<strong style="display:block;font-size:1.05em;margin-bottom:6px">' . h($title) . '</strong>'
        . '<p style="margin:0 0 6px">' . h($line1) . '</p>'
        . '<p style="margin:0 0 6px">' . h($line2) . '</p>'
        . '<p style="margin:0">' . h($appeal) . ' '
        . '<a href="mailto:' . h($contact) . '" style="color:#8a1c12;text-decoration:underline">' . h($contact) . '</a>.</p>'
        . "</div>\n";
}

/** The request path with the language directory removed, lower-cased. */
function fd_relative_request_path(): string
{
    $path = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $base = (string)(parse_url(function_exists('app_base_url') ? app_base_url() : '', PHP_URL_PATH) ?? '');
    $base = rtrim($base, '/');
    if ($base !== '' && str_starts_with($path, $base . '/')) {
        $path = substr($path, strlen($base));
    }
    $path = preg_replace('#^/(?:zh-hant|zh|ja|ko|ms)(?=/)#', '', $path) ?? $path;

    return strtolower($path === '' ? '/' : $path);
}

/**
 * Paths that must stay reachable to a visitor before sign-in, even from a blocklisted address:
 * the sign-in / recovery flow and the OAuth callbacks. Used by blocklist_guard_site().
 */
function fd_auth_request_path(): bool
{
    static $paths = [
        '/account/login.php',
        '/account/logout.php',
        '/account/forgot.php',
        '/account/reset.php',
        '/account/verify.php',
        '/account/totp.php',
        '/totp.php',
        '/account/github.php',
        '/account/nodeloc.php',
        '/account/nodeloc-callback.php',
        '/account/vcci.php',
        '/account/vcci-callback.php',
        '/account/cloudflare-callback.php',
        '/account/zerexa-callback.php',
    ];

    return in_array(fd_relative_request_path(), $paths, true);
}

/** Does this request expect JSON rather than an HTML page? */
function fd_suspended_json_request(): bool
{
    $path = fd_relative_request_path();
    if ($path === '/api.php' || $path === '/chat-widget.php' || $path === '/flash-api.php'
        || str_starts_with($path, '/open/') || str_starts_with($path, '/ajax/')) {
        return true;
    }
    if (str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
        return true;
    }

    return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/**
 * May a suspended holder make this request? Only read-only console/page traffic, the sign-in
 * flow, sign-out, the cosmetic interface page, and the 2FA step of signing in.
 */
function fd_suspended_request_allowed(string $path, string $method): bool
{
    $method = strtoupper($method);

    /* Signing in, signing out and passing the second factor. */
    if (in_array($path, ['/account/login.php', '/account/logout.php', '/account/totp.php', '/totp.php'], true)) {
        return in_array($method, ['GET', 'HEAD', 'POST'], true);
    }

    /* Opening the recovery pages is allowed; changing a password is frozen (and the backend
     * refuses suspended accounts in those flows as well). */
    if (in_array($path, ['/account/forgot.php', '/account/reset.php', '/account/verify.php'], true)) {
        return in_array($method, ['GET', 'HEAD'], true);
    }

    /* The interface picker only changes a cookie/session preference. */
    if ($path === '/account/theme.php') {
        return in_array($method, ['GET', 'HEAD'], true);
    }

    /* OAuth endpoints are frozen while signed in: they can start or finish linking, which is an
     * account change. A signed-out suspended holder may still sign in through them (the guard does
     * not run when nobody is signed in); linking is refused by the bind helpers as well. */
    if (in_array($path, [
        '/account/github.php',
        '/account/nodeloc.php',
        '/account/nodeloc-callback.php',
        '/account/vcci.php',
        '/account/vcci-callback.php',
        '/account/cloudflare-callback.php',
        '/account/zerexa-callback.php',
    ], true)) {
        return false;
    }

    /* Everything that is not a plain GET/HEAD is a mutation. */
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return false;
    }

    /* GET endpoints that change state through query parameters. Read-only parameters (id, q, page,
     * status, tab, export, look, etc.) are not in this list. */
    static $writeKeys = [
        'action', 'do', 'set', 'back', 'delete', 'remove', 'unlink', 'link', 'revoke',
        'withdraw', 'approve', 'reject', 'accept', 'decline', 'cancel', 'confirm', 'switch',
        'enable', 'disable', 'reset', 'rotate', 'regenerate', 'buy', 'purchase', 'redeem',
        'claim', 'submit', 'save', 'update', 'create', 'renew', 'transfer', 'bid', 'offer',
        'rate', 'vote', 'star', 'unstar', 'follow', 'unfollow', 'resend', 'send', 'apply',
        'invite', 'code', 'state', 'error', 'error_description', 'return',
    ];
    foreach (array_keys($_GET) as $key) {
        if (in_array(strtolower((string)$key), $writeKeys, true)) {
            return false;
        }
    }

    return true;
}

/**
 * The 403 answer when a suspended holder tries a frozen operation. JSON endpoints get JSON; pages
 * get the normal layout, which already carries the red suspension notice.
 */
function fd_suspended_deny(array $user): void
{
    $reason = user_suspension_reason($user);
    $message = t('account.suspended_denied');

    if (fd_suspended_json_request()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => false,
            'error' => 'account_suspended',
            'error_description' => $message,
            'reason' => $reason,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(403);
    $title = t('account.suspended_title');
    if (function_exists('page_header')) {
        page_header($title);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . h($title) . "</title></head><body>\n";
    }
    echo '<div class="msg error"><strong>' . h($title) . '</strong>'
        . '<p>' . h($message) . '</p>';
    if ($reason !== '') {
        echo '<p>' . h($reason) . '</p>';
    }
    echo '<p><a href="' . h(url('account/index.php')) . '">'
        . h(t('account.back_to_console')) . '</a></p></div>' . "\n";
    if (function_exists('page_footer')) {
        page_footer();
    } else {
        echo "</body></html>\n";
    }
    exit;
}

/**
 * Called at the end of inc/bootstrap.php. Does nothing for CLI, the back office, or active accounts.
 */
function fd_suspended_guard(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $path = fd_relative_request_path();
    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        return;
    }

    $user = function_exists('current_user') ? current_user() : null;
    if ($user === null || !user_is_suspended($user)) {
        return;
    }

    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!fd_suspended_request_allowed($path, $method)) {
        fd_suspended_deny($user);
    }
}
