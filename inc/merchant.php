<?php
declare(strict_types=1);

/**
 * freedns.my - merchant accounts and the merchant console (dash.freedns.my).
 *
 * A merchant is an ordinary users row with is_merchant = 1. Operators create or promote these accounts
 * in the back office; there is no public merchant registration. Merchants get the merchant host only,
 * unlimited/permanent names and the API rate limit (global default + a per-account override).
 *
 * The API limiter is a fixed one-minute window per account. It is shared by /api.php and the open
 * platform API (open/v1/*); those routes are exempt from the IP flood table in inc/flood.php, so the
 * limit below is the effective ceiling for scripted clients.
 */

/** True once upgrade-merchant.sql has added the merchant columns. */
function merchant_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = users_table_ready() && db_one("SHOW COLUMNS FROM users LIKE 'is_merchant'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** Is this account a merchant? */
function user_is_merchant(array $user): bool
{
    return merchant_columns_ready() && (int)($user['is_merchant'] ?? 0) === 1;
}

/** True once the per-account limiter table exists. */
function fd_api_rate_table_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'api\\_rate\\_limits'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Give an account the merchant flags: unlimited quota and permanent names. Any names it already holds
 * lose their expiry date too, so an operator can promote an existing account without breaking it.
 */
function merchant_grant(int $userId): void
{
    if (!merchant_columns_ready()) {
        return;
    }
    $user = db_one('SELECT id, email_lower FROM users WHERE id = ?', [$userId]);
    if ($user === null) {
        return;
    }
    db_query(
        "UPDATE users
            SET is_merchant = 1, merchant_since = COALESCE(merchant_since, NOW()),
                quota_unlimited = 1, quota_limit = NULL, policy_permanent = 1
          WHERE id = ?",
        [$userId]
    );
    try {
        db_query(
            'UPDATE domains SET expires_at = NULL, updated_at = NOW()
              WHERE LOWER(registrant_email) = ? AND expires_at IS NOT NULL',
            [(string)$user['email_lower']]
        );
    } catch (Throwable $e) {
        // The permanent flag on the account still applies to every new name.
    }
}

/** The API rate limit that applies to one account (requests per minute). */
function fd_api_rate_limit_for(array $user): int
{
    $own = $user['api_rate_limit'] ?? null;
    if ($own !== null && (string)$own !== '' && (int)$own > 0) {
        return max(1, min(1000000, (int)$own));
    }
    $global = (int)setting('api_rate_limit', '5000');

    return max(1, min(1000000, $global > 0 ? $global : 5000));
}

/**
 * Count one API request and work out whether it fits the per-minute window.
 *
 * @return array{allowed:bool,limit:int,hits:int,remaining:int,reset:int,retry_after:int,enabled:bool}
 */
function fd_api_rate_consume(array $user): array
{
    $limit = fd_api_rate_limit_for($user);
    $out = [
        'allowed' => true, 'limit' => $limit, 'hits' => 0, 'remaining' => $limit,
        'reset' => time() + 60, 'retry_after' => 0, 'enabled' => false,
    ];
    if (!fd_api_rate_table_ready() || (int)($user['id'] ?? 0) <= 0) {
        return $out;
    }

    $userId = (int)$user['id'];
    try {
        db_query(
            'INSERT INTO api_rate_limits (user_id, window_started, hits, updated_at)
             VALUES (?, NOW(), 1, NOW())
             ON DUPLICATE KEY UPDATE
               hits = IF(window_started <= DATE_SUB(NOW(), INTERVAL 60 SECOND), 1, hits + 1),
               window_started = IF(window_started <= DATE_SUB(NOW(), INTERVAL 60 SECOND), NOW(), window_started),
               updated_at = NOW()',
            [$userId]
        );
        $row = db_one(
            'SELECT hits, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(),
                    DATE_ADD(window_started, INTERVAL 60 SECOND))) AS retry_after
               FROM api_rate_limits WHERE user_id = ?',
            [$userId]
        );
    } catch (Throwable $e) {
        return $out;
    }

    $hits = $row === null ? 0 : (int)$row['hits'];
    $retry = $row === null ? 0 : (int)$row['retry_after'];
    $out['enabled'] = true;
    $out['hits'] = $hits;
    $out['remaining'] = max(0, $limit - $hits);
    $out['retry_after'] = $retry;
    $out['reset'] = time() + $retry;
    $out['allowed'] = $hits <= $limit;

    if (random_int(1, 200) === 1) {
        try {
            db_query('DELETE FROM api_rate_limits WHERE window_started < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        } catch (Throwable $e) {
            // Housekeeping only.
        }
    }

    return $out;
}

/** Read the current minute's usage without counting a request (for the console overview). */
function fd_api_rate_usage(array $user): array
{
    $limit = fd_api_rate_limit_for($user);
    $out = [
        'limit' => $limit, 'hits' => 0, 'remaining' => $limit,
        'retry_after' => 60, 'enabled' => fd_api_rate_table_ready(),
    ];
    if (!$out['enabled']) {
        return $out;
    }
    try {
        $row = db_one(
            'SELECT hits, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(),
                    DATE_ADD(window_started, INTERVAL 60 SECOND))) AS retry_after
               FROM api_rate_limits WHERE user_id = ?',
            [(int)($user['id'] ?? 0)]
        );
    } catch (Throwable $e) {
        return $out;
    }
    if ($row !== null) {
        $out['hits'] = (int)$row['hits'];
        $out['remaining'] = max(0, $limit - $out['hits']);
        $out['retry_after'] = (int)$row['retry_after'];
    }

    return $out;
}

/** Standard rate-limit headers, sent before the JSON body. */
function fd_api_rate_headers(array $rl, bool $retry = false): void
{
    if (headers_sent() || empty($rl['enabled'])) {
        return;
    }
    $limit = max(1, (int)($rl['limit'] ?? 0));
    header('X-RateLimit-Limit: ' . $limit);
    header('X-RateLimit-Remaining: ' . max(0, (int)($rl['remaining'] ?? 0)));
    header('X-RateLimit-Reset: ' . max(0, (int)($rl['reset'] ?? 0)));
    header('X-RateLimit-Window: 60');
    if ($retry) {
        header('Retry-After: ' . max(1, (int)($rl['retry_after'] ?? 1)));
    }
}

/** Gate for /api.php: count the call, send headers, and answer 429 when the window is full. */
function fd_api_rate_gate(array $user): void
{
    $rl = fd_api_rate_consume($user);
    fd_api_rate_headers($rl, !$rl['allowed']);
    if (!$rl['allowed']) {
        if (function_exists('api_fail')) {
            api_fail(
                'rate_limited',
                'Too many API requests for this account: the limit is ' . (int)$rl['limit']
                    . ' per minute. Try again in ' . max(1, (int)$rl['retry_after']) . ' second(s).',
                429
            );
        }
        http_response_code(429);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'rate_limited',
            'message' => 'Too many API requests for this account.',
        ]);
        exit;
    }
}

/** Gate for the open platform API: same window, OAuth-style error body. */
function fd_api_rate_gate_open(array $user): void
{
    $rl = fd_api_rate_consume($user);
    fd_api_rate_headers($rl, !$rl['allowed']);
    if (!$rl['allowed']) {
        if (function_exists('op_error')) {
            op_error(
                'rate_limited',
                'Too many API requests for this account: the limit is ' . (int)$rl['limit']
                    . ' per minute. Try again in ' . max(1, (int)$rl['retry_after']) . ' second(s).',
                429
            );
        }
        http_response_code(429);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'rate_limited', 'error_description' => 'Too many API requests.']);
        exit;
    }
}

/**
 * Host rules for the merchant console and the main site.
 *
 *   dash.freedns.my - only merchant accounts may open /account/* (apart from sign-in, password reset,
 *                     verification and sign-out); registration and the OAuth sign-up/sign-in callbacks
 *                     are closed because operators create merchant accounts in the back office.
 *   freedns.my      - a merchant account never lands in the consumer console; it is sent to dash.
 *                     Ordinary accounts keep the normal site unchanged.
 */
function merchant_guard_request(): void
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base   = basename($script, '.php');
    $inAccount = str_contains($script, '/account/');
    $authPages = ['login', 'forgot', 'reset', 'logout', 'verify'];
    $closedPages = ['register', 'github', 'nodeloc', 'nodeloc-callback', 'vcci', 'vcci-callback',
                    'cloudflare-callback', 'zerexa-callback'];

    if (fd_merchant_host()) {
        if ($inAccount) {
            if (in_array($base, $authPages, true)) {
                return;
            }
            if (in_array($base, $closedPages, true)) {
                redirect(fd_merchant_url('account/login.php?no_register=1'));
            }
            /* Consumer-only pages stay off the merchant console (and out of its menu). */
            $merchantHidden = ['ads', 'bonus', 'close', 'email', 'forward', 'forwarding', 'market',
                               'notify', 'redeem', 'server', 'servers', 'shared', 'shop', 'theme', 'upgrade'];
            if (in_array($base, $merchantHidden, true)) {
                redirect(fd_merchant_url('account/index.php'));
            }
            $user = function_exists('current_user') ? current_user() : null;
            if ($user === null) {
                if (function_exists('fd_start_session')) {
                    fd_start_session();
                }
                $target = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), '/account/index.php');
                $_SESSION['after_user_login'] = $target;
                redirect(fd_merchant_url('account/login.php'));
            }
            if (!user_is_merchant($user)) {
                if (function_exists('user_logout')) {
                    user_logout();
                }
                redirect(fd_merchant_url('account/login.php?notmerchant=1'));
            }

            return;
        }

        // Only the merchant sign-in/dashboard lives at the root of this host. Other public pages
        // (documentation, WHOIS, ...) keep working if somebody opens them directly.
        $path = strtolower((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
        if ($path === '/index.php' || preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2,4})?/)?$#', $path)
            || preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2,4})?/)?index\.php$#', $path)) {
            $user = function_exists('current_user') ? current_user() : null;
            if ($user !== null && user_is_merchant($user)) {
                redirect(fd_merchant_url('account/index.php'));
            }
            redirect(fd_merchant_url('account/login.php'));
        }

        return;
    }

    if (!$inAccount || in_array($base, $authPages, true) || in_array($base, $closedPages, true)) {
        return;
    }
    $user = function_exists('current_user') ? current_user() : null;
    if ($user !== null && user_is_merchant($user)) {
        redirect(fd_merchant_url('account/index.php'));
    }
}
