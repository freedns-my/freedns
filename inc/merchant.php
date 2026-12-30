<?php
declare(strict_types=1);

/**
 * freedns.my - merchant accounts in the unified panel (freedns.my/account; dash.freedns.my keeps the API).
 *
 * A merchant is an ordinary users row with is_merchant = 1. Operators create or promote these accounts
 * in the back office; there is no public merchant registration. Merchants get the merchant workspace in the same console,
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
 * Panel capability table: the single source for which role may open each /account/ page.
 * 'both' = ordinary and merchant accounts, 'user' = consumer-only (merchants are sent to the
 * overview), 'auth' = sign-in flow pages anyone may open. Menus and guards both read this table,
 * so a page added here is gated and listed consistently. Pages not listed default to 'both'.
 *
 * @return array<string,string>
 */
function fd_panel_capabilities(): array
{
    return [
        // Sign-in flow.
        'login' => 'auth', 'forgot' => 'auth', 'reset' => 'auth', 'logout' => 'auth',
        'verify' => 'auth', 'register' => 'auth',
        'github' => 'auth', 'nodeloc' => 'auth', 'nodeloc-callback' => 'auth',
        'vcci' => 'auth', 'vcci-callback' => 'auth', 'cloudflare-callback' => 'auth',
        'zerexa-callback' => 'auth',
        // Consumer-only: STAR shop, market, mail forwarding, quota upgrades and friends stay
        // out of the merchant workspace (merchants already have unlimited/permanent names).
        'ads' => 'user', 'bonus' => 'user', 'close' => 'user', 'email' => 'user',
        'forward' => 'user', 'forwarding' => 'user', 'market' => 'user', 'notify' => 'user',
        'redeem' => 'user', 'server' => 'user', 'servers' => 'user', 'shared' => 'user',
        'shop' => 'user', 'theme' => 'user', 'upgrade' => 'user',
    ];
}

/** Role of an account in the unified panel: 'merchant', 'user' or 'guest'. */
function fd_panel_role(?array $user): string
{
    if ($user === null) {
        return 'guest';
    }

    return user_is_merchant($user) ? 'merchant' : 'user';
}

/** May this account open the given /account/ page (basename without .php)? */
function fd_panel_page_allowed(string $page, ?array $user): bool
{
    $cap = fd_panel_capabilities()[$page] ?? 'both';
    if ($cap === 'auth' || $cap === 'both') {
        return true;
    }

    return fd_panel_role($user) !== 'merchant';
}

/**
 * Console menu groups for a role, generated from the capability table: every item is checked
 * against fd_panel_capabilities() so the menu can never link a page the guard would bounce.
 *
 * @return array<int,array{0:string,1:array<int,array>}>
 */
function fd_panel_menu_groups(bool $zh, bool $merchant): array
{
    $groups = $merchant ? [
        [$zh ? '商户' : 'Merchant', [
            ['index', $zh ? '商户概览' : 'Overview'],
        ]],
        [$zh ? '域名与解析' : 'Names & DNS', [
            ['domains', $zh ? '我的域名' : 'Domains'],
            ['nameservers', $zh ? '自有域名服务器' : 'Name servers'],
            ['ddns', $zh ? '动态解析' : 'Dynamic DNS'],
            ['transfers', $zh ? '域名转移' : 'Transfers'],
        ]],
        [$zh ? 'API 与开放平台' : 'API & open platform', [
            ['api', $zh ? 'API 密钥' : 'API tokens'],
            ['apps', $zh ? '开放平台' : 'Open platform'],
            ['developer', $zh ? '开发者记录' : 'Developer records'],
        ]],
        [$zh ? '社区' : 'Community', [
            ['prs.php', $zh ? 'PR 讨论' : 'PR discussions', false, 'prs', true],
        ]],
        [$zh ? '账号' : 'Account', [
            ['profile', $zh ? '账号资料' : 'Details'],
            ['password', $zh ? '密码' : 'Password'],
            ['security', $zh ? '两步验证' : 'Two-factor'],
            ['messages', $zh ? '站内消息' : 'Messages'],
            ['connections', $zh ? '关联账户' : 'Linked accounts'],
        ]],
    ] : [
        [$zh ? '域名与解析' : 'Names & DNS', [
            ['index', $zh ? '概览' : 'Overview'],
            ['nameservers', $zh ? '自有域名服务器' : 'Name servers'],
            ['ddns', $zh ? '动态解析' : 'Dynamic DNS'],
            ['shared', $zh ? '共享域名' : 'Shared names'],
            ['transfers', $zh ? '域名转移' : 'Transfers'],
        ]],
        [$zh ? 'AI' : 'AI', [
            ['https://nun.loc.cc', $zh ? 'AI 中转站（合作）' : 'AI Gateway (partner)', true, 'connections'],
        ]],
        [$zh ? '账号' : 'Account', [
            ['profile', $zh ? '账号资料' : 'Details'],
            ['password', $zh ? '密码' : 'Password'],
            ['messages', $zh ? '站内消息' : 'Messages'],
            ['security', $zh ? '两步验证' : 'Two-factor'],
            ['connections', $zh ? '关联账户' : 'Linked accounts'],
            ['api', $zh ? 'API 密钥' : 'API tokens'],
            ['apps', $zh ? '开放平台' : 'Open platform'],
            ['upgrade', $zh ? '永久配额' : 'Permanent quota'],
            ['theme', $zh ? '界面' : 'Interface'],
            ['close', $zh ? '数据与注销' : 'Data & closing'],
        ]],
        [$zh ? '更多' : 'More', [
            ['prs.php', $zh ? 'PR 讨论' : 'PR discussions', false, 'prs', true],
            ['shop', $zh ? 'STAR 商城' : 'STAR shop'],
            ['redeem', $zh ? '兑换中心' : 'Redeem a code'],
            ['servers', $zh ? '云服务器' : 'Servers'],
            ['market', $zh ? '市场' : 'Market'],
        ]],
    ];

    $caps = fd_panel_capabilities();
    foreach ($groups as $gi => [$title, $items]) {
        $groups[$gi][1] = array_values(array_filter($items, static function (array $item) use ($caps, $merchant): bool {
            $page = (string)($item[0] ?? '');
            if (!empty($item[2]) || !empty($item[4])) {
                return true; // external / root links are not panel pages
            }

            return !$merchant || ($caps[$page] ?? 'both') !== 'user';
        }));
    }

    return $groups;
}

/**
 * Single-entry panel rules.
 *
 *   freedns.my/account - the one console for ordinary and merchant accounts alike. The role
 *                        (is_merchant) decides the menu and which pages open, per the capability
 *                        table above; there is no host-based isolation any more.
 *   dash.freedns.my    - kept for the API (/api.php, /open/* and other non-panel routes keep
 *                        working untouched, so existing integrations do not break). Panel and
 *                        root requests redirect to the same path on the main site; merchants
 *                        sign in there once (the old host-only dash session does not carry
 *                        over, by design - see the migration note in the PR).
 */
function merchant_guard_request(): void
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base   = basename($script, '.php');
    $inAccount = str_contains($script, '/account/');

    if (fd_merchant_host()) {
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $isRoot = $path === '/' || $path === '/index.php'
            || preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2,4})?/)?(?:index\.php)?$#', $path) === 1;
        if ($inAccount || $isRoot) {
            $target = $isRoot && !$inAccount
                ? fd_main_site_url('account/index.php')
                : fd_main_site_url(ltrim((string)($_SERVER['REQUEST_URI'] ?? '/account/index.php'), '/'));
            // 307 keeps the method/body for a form posted to an old dash bookmark.
            if (!headers_sent()) {
                header('Location: ' . str_replace(["\r", "\n", "\0"], '', $target), true, 307);
            }
            exit;
        }

        return; // API and public routes on dash keep working.
    }

    if (!$inAccount) {
        return;
    }
    $user = function_exists('current_user') ? current_user() : null;
    if ($user !== null && !fd_panel_page_allowed($base, $user)) {
        redirect(url('account/index.php'));
    }
}
