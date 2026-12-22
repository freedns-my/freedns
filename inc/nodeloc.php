<?php
declare(strict_types=1);

/**
 * freedns.my - signing in with a NodeLoc account (OpenID Connect, authorization code + PKCE).
 *
 * The provider publishes everything needed at
 *   https://www.nodeloc.com/.well-known/openid-configuration
 *
 *   authorize  GET  https://www.nodeloc.com/oauth-provider/authorize
 *   token      POST https://www.nodeloc.com/oauth-provider/token
 *   userinfo   GET  https://www.nodeloc.com/oauth-provider/userinfo
 *   logout     GET  https://www.nodeloc.com/oauth-provider/logout
 *
 * Scopes: openid profile email
 * Token endpoint authentication: client_secret_post (also accepts basic).
 * PKCE: S256, advertised by the provider and used here.
 *
 * Redirect URI to register at NodeLoc: https://freedns.my/account/nodeloc-callback.php
 * Credentials come from the settings first (Admin -> NodeLoc sign-in), then from inc/config.php.
 * Never hard-code them.
 */

/* ------------------------------------------------------------------ config */

function nodeloc_setting(string $key, string $default = ''): string
{
    $value = trim((string)setting('nodeloc_' . $key, ''));

    return $value !== '' ? $value : trim((string)config('nodeloc_' . $key, $default));
}

function nodeloc_issuer(): string
{
    $issuer = nodeloc_setting('issuer', 'https://www.nodeloc.com');

    return rtrim($issuer, '/');
}

function nodeloc_client_id(): string
{
    return nodeloc_setting('client_id');
}

function nodeloc_client_secret(): string
{
    return nodeloc_setting('client_secret');
}

function nodeloc_redirect_uri(): string
{
    $set = nodeloc_setting('redirect_uri');
    if ($set !== '') {
        return $set;
    }

    /* Always the canonical (English) path. The provider compares redirect_uri byte for byte, and the value
     * registered there is https://freedns.my/account/nodeloc-callback.php - a visitor who started from
     * /zh/account/nodeloc.php must come back to that same address, not to /zh/account/nodeloc-callback.php. */
    return lang_url('en', 'account/nodeloc-callback.php');
}

/**
 * May a NodeLoc sign-in create a local account?
 *
 * Off by default: NodeLoc is an identity provider, not a way into the registry by itself. Accounts that
 * were already created this way keep signing in - this only blocks the creation of new ones.
 */
function nodeloc_allow_signup(): bool
{
    return function_exists('setting_bool') && setting_bool('nodeloc_allow_signup', false);
}

function nodeloc_configured(): bool
{
    return nodeloc_client_id() !== '' && nodeloc_client_secret() !== '';
}

function nodeloc_scopes(): string
{
    return 'openid profile email';
}

/* ------------------------------------------------------------------- http */

/**
 * @return array{ok:bool,status:int,data:mixed,error:string}
 */
function nodeloc_http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $status = 0;
    $raw    = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);
        if ($out === false) {
            return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'Network: ' . $err];
        }
        $raw = (string)$out;
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $body ?? '',
            'timeout'       => 20,
            'ignore_errors' => true,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not reach ' . $url];
        }
        $raw = (string)$out;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int)$m[1];
            }
        }
    }

    $data = json_decode($raw, true);
    if ($status >= 200 && $status < 300) {
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
    }
    $message = '';
    if (is_array($data)) {
        $message = (string)($data['error_description'] ?? $data['error'] ?? $data['message'] ?? '');
    }
    if ($message === '') {
        $message = 'HTTP ' . $status;
    }

    return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $message];
}

/* ------------------------------------------------------------------- flow */

/**
 * Start the flow. $mode is "login" or "link"; $linkUserId is the signed-in account when linking.
 */
function nodeloc_begin(string $mode = 'login', ?int $linkUserId = null): void
{
    $state    = bin2hex(random_bytes(16));
    $verifier = bin2hex(random_bytes(32));
    $nonce    = bin2hex(random_bytes(16));

    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $_SESSION['FD_NODELOC'] = [
        'state'    => $state,
        'verifier' => $verifier,
        'nonce'    => $nonce,
        'mode'     => $mode,
        'user'     => $linkUserId ?? 0,
        'at'       => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => nodeloc_client_id(),
        'redirect_uri'          => nodeloc_redirect_uri(),
        'scope'                 => nodeloc_scopes(),
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];

    redirect(nodeloc_issuer() . '/oauth-provider/authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
}

/**
 * Finish the flow: validate state, exchange the code, read the profile.
 *
 * @return array{ok:bool,error:string,mode:string,link:int,profile:array}
 */
function nodeloc_callback(): array
{
    $fail = static function (string $message): array {
        return ['ok' => false, 'error' => $message, 'mode' => 'login', 'link' => 0, 'profile' => []];
    };

    $saved = $_SESSION['FD_NODELOC'] ?? null;
    unset($_SESSION['FD_NODELOC']);

    if (!is_array($saved) || (int)($saved['at'] ?? 0) < time() - 900) {
        return $fail('The sign-in attempt expired. Please start again.');
    }

    $state = trim((string)($_GET['state'] ?? ''));
    if ($state === '' || !hash_equals((string)$saved['state'], $state)) {
        return $fail('The state did not match. Please start again.');
    }
    if (($_GET['error'] ?? '') !== '') {
        return $fail('NodeLoc answered: ' . (string)$_GET['error']);
    }

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        return $fail('NodeLoc did not send an authorization code.');
    }

    $body = http_build_query([
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => nodeloc_redirect_uri(),
        'client_id'     => nodeloc_client_id(),
        'client_secret' => nodeloc_client_secret(),
        'code_verifier' => (string)$saved['verifier'],
    ]);

    $token = nodeloc_http('POST', nodeloc_issuer() . '/oauth-provider/token', [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
    ], $body);

    if (!$token['ok'] || !is_array($token['data']) || empty($token['data']['access_token'])) {
        return $fail('Could not get a token: ' . (string)$token['error']);
    }

    $access = (string)$token['data']['access_token'];

    $info = nodeloc_http('GET', nodeloc_issuer() . '/oauth-provider/userinfo', [
        'Accept: application/json',
        'Authorization: Bearer ' . $access,
    ]);

    if (!$info['ok'] || !is_array($info['data'])) {
        return $fail('Could not read the profile: ' . (string)$info['error']);
    }

    $profile = $info['data'];
    /* Some providers nest the payload. */
    if (isset($profile['user']) && is_array($profile['user'])) {
        $profile = $profile['user'];
    }

    return [
        'ok'      => true,
        'error'   => '',
        'mode'    => (string)($saved['mode'] ?? 'login'),
        'link'    => (int)($saved['user'] ?? 0),
        'profile' => $profile,
        'access'  => $access,
    ];
}

/** Pull the pieces we care about out of the userinfo payload. */
function nodeloc_identity(array $profile): array
{
    $sub = '';
    foreach (['sub', 'id', 'user_id', 'uid'] as $k) {
        if (isset($profile[$k]) && (string)$profile[$k] !== '') {
            $sub = (string)$profile[$k];
            break;
        }
    }
    $email = '';
    foreach (['email', 'mail'] as $k) {
        if (isset($profile[$k]) && (string)$profile[$k] !== '') {
            $email = strtolower(trim((string)$profile[$k]));
            break;
        }
    }
    $name = '';
    foreach (['preferred_username', 'username', 'name', 'display_name'] as $k) {
        if (isset($profile[$k]) && (string)$profile[$k] !== '') {
            $name = trim((string)$profile[$k]);
            break;
        }
    }

    return ['sub' => $sub, 'email' => $email, 'name' => $name];
}

/* ---------------------------------------------------------------- binding */

function nodeloc_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $cols = db_all("SHOW COLUMNS FROM users LIKE 'nodeloc_%'");
        $have = [];
        foreach ($cols as $c) {
            $have[] = (string)$c['Field'];
        }
        $ready = in_array('nodeloc_id', $have, true);
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Whether the durable "created by NodeLoc sign-in" marker exists yet.  The policy is usable before
 * its upgrade script is applied because user_first_registered_via_nodeloc() can fall back to the
 * creation audit entry; this check just chooses the durable storage when available.
 */
function nodeloc_first_signup_column_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM users LIKE 'nodeloc_first_signup'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** Mark a brand-new account created by the NodeLoc sign-in flow (never call for a later link). */
function nodeloc_mark_first_signup(int $userId): void
{
    if ($userId <= 0 || !nodeloc_first_signup_column_ready()) {
        return;
    }
    try {
        db_query('UPDATE users SET nodeloc_first_signup = 1 WHERE id = ?', [$userId]);
    } catch (Throwable $e) {
        // The user_created_nodeloc audit entry is still written by the caller and remains the fallback.
    }
}

/**
 * Was this account first created by signing in through NodeLoc?
 *
 * A later binding (nodeloc_bind()) is not enough; the flag is written only in the new-account branch
 * of nodeloc_login() and survives unlinking.  Before the upgrade script runs, the audit entry made
 * by that same branch identifies the account.
 */
function user_first_registered_via_nodeloc(array $user): bool
{
    $id = (int)($user['id'] ?? 0);
    if ($id <= 0) {
        return false;
    }
    if (nodeloc_first_signup_column_ready()) {
        if (array_key_exists('nodeloc_first_signup', $user)) {
            return (int)$user['nodeloc_first_signup'] === 1;
        }
        try {
            return (int)db_value('SELECT nodeloc_first_signup FROM users WHERE id = ?', [$id], 0) === 1;
        } catch (Throwable $e) {
            return false;
        }
    }
    try {
        return db_one(
            "SELECT id FROM audit_log WHERE action = 'user_created_nodeloc' AND target_type = 'user'
              AND target_id = ? LIMIT 1",
            [$id]
        ) !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * NodeLoc first-registration accounts get permanent nl0.net names that do not consume the normal
 * domain quota.  All other zones and all other accounts keep the ordinary rules.
 */
function nodeloc_nl0_is_permanent(array $user, string $zoneName): bool
{
    return strcasecmp(trim($zoneName), 'nl0.net') === 0 && user_first_registered_via_nodeloc($user);
}

function nodeloc_user_by_sub(string $sub): ?array
{
    if (!nodeloc_columns_ready() || $sub === '') {
        return null;
    }
    $row = db_one('SELECT * FROM users WHERE nodeloc_id = ? LIMIT 1', [$sub]);

    return $row === null ? null : $row;
}

/** Store the binding on an existing account. */
function nodeloc_bind(int $userId, array $identity): array
{
    if (!nodeloc_columns_ready()) {
        return ['ok' => false, 'error' => 'The NodeLoc columns are missing: import upgrade-nodeloc.sql first.'];
    }
    $target = db_one('SELECT status FROM users WHERE id = ?', [$userId]);
    if ($target === null || (string)$target['status'] === 'suspended') {
        return ['ok' => false, 'error' => 'This account is suspended: linking is frozen.'];
    }
    if ($identity['sub'] === '') {
        return ['ok' => false, 'error' => 'NodeLoc did not send an account id.'];
    }
    $other = nodeloc_user_by_sub($identity['sub']);
    if ($other !== null && (int)$other['id'] !== $userId) {
        return ['ok' => false, 'error' => 'That NodeLoc account is already linked to another user.'];
    }
    db_query(
        'UPDATE users SET nodeloc_id = ?, nodeloc_email = ?, nodeloc_linked_at = NOW() WHERE id = ?',
        [$identity['sub'], $identity['email'] !== '' ? $identity['email'] : null, $userId]
    );
    log_action('nodeloc_linked', 'user', $userId, $identity['sub'] . ' ' . $identity['email']);

    return ['ok' => true, 'error' => ''];
}

function nodeloc_unbind(int $userId): void
{
    if (!nodeloc_columns_ready()) {
        return;
    }
    db_query('UPDATE users SET nodeloc_id = NULL, nodeloc_email = NULL, nodeloc_linked_at = NULL WHERE id = ?', [$userId]);
    log_action('nodeloc_unlinked', 'user', $userId, '');
}

/**
 * Find or create the local account for a NodeLoc profile.
 *
 * @return array{ok:bool,error:string,user:?array,created:bool}
 */
function nodeloc_login(array $identity): array
{
    if (!nodeloc_columns_ready()) {
        return ['ok' => false, 'error' => 'The NodeLoc columns are missing: import upgrade-nodeloc.sql first.', 'user' => null, 'created' => false];
    }
    if ($identity['sub'] === '') {
        return ['ok' => false, 'error' => 'NodeLoc did not send an account id.', 'user' => null, 'created' => false];
    }

    $user = nodeloc_user_by_sub($identity['sub']);
    if ($user !== null) {
        /* Suspended accounts may sign in to read the console; changes are frozen by the global guard. */
        return ['ok' => true, 'error' => '', 'user' => $user, 'created' => false];
    }

    /* Same e-mail already here: bind instead of making a second account. */
    if ($identity['email'] !== '') {
        $byMail = db_one('SELECT * FROM users WHERE email_lower = ? LIMIT 1', [$identity['email']]);
        if ($byMail !== null) {
            $bind = nodeloc_bind((int)$byMail['id'], $identity);
            if (!$bind['ok']) {
                return ['ok' => false, 'error' => $bind['error'], 'user' => null, 'created' => false];
            }

            return ['ok' => true, 'error' => '', 'user' => $byMail, 'created' => false];
        }
    }

    /* No account is linked to this NodeLoc id, and none uses its e-mail: this would be a new registration.
     * With sign-up switched off the answer is a plain refusal - the e-mail path above still covers people
     * who already have a local account. */
    if (!nodeloc_allow_signup()) {
        log_action('nodeloc_signup_blocked', 'user', null, $identity['sub'] . ' ' . $identity['email']);

        /* Deliberately a temporary-sounding notice rather than a policy line: sign-up through NodeLoc is
         * paused while the server is being worked on, and the other two ways in are named explicitly. */
        $zh = '因今日注册数量剧增，导致服务器占用过高，我们正在优化中。优化期间内不支持 NodeLoc 账户授权'
            . '直接注册 FreeDns 账户，可以通过 GitHub 注册，或到我们的仓库申请账户邀请码。'
            . '已注册的用户不受影响。';
        $en = 'Registration through NodeLoc authorisation is paused while we work on the server: today\'s '
            . 'sign-up volume pushed it too hard and it is being optimised. In the meantime you can sign up '
            . 'with GitHub, or ask for an invitation code in our repository. Existing accounts are not '
            . 'affected.';

        return [
            'ok' => false,
            'error' => function_exists('is_zh') && is_zh() ? $zh : $en,
            'user' => null,
            'created' => false,
        ];
    }

    /* Brand new account, already active (NodeLoc verified the address). */
    $base = $identity['name'] !== '' ? preg_replace('/[^a-z0-9_\-]+/i', '', $identity['name']) : '';
    if ($base === '' || mb_strlen($base) > 16) {
        $base = 'vcuser';
    }
    $username = $base;
    for ($i = 1; $i < 50; $i++) {
        $exists = db_one('SELECT id FROM users WHERE username_lower = ?', [strtolower($username)]);
        if ($exists === null) {
            break;
        }
        $username = $base . $i;
    }
    $email = $identity['email'] !== '' ? $identity['email'] : ($username . '@nodeloc.local');

    /* OAuth-created accounts have no usable local password; do not make the profile ask for one. */
    if (function_exists('users_has_password_column') && users_has_password_column()) {
        db_query(
            'INSERT INTO users (username, username_lower, email, email_lower, password_hash, has_password, status,
                verify_token, verify_expires, verify_sent_at, language, created_at)
             VALUES (?, ?, ?, ?, ?, 0, \'active\', NULL, NULL, NULL, ?, NOW())',
            [$username, strtolower($username), $email, strtolower($email),
                password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), lang()]
        );
    } else {
        db_query(
            'INSERT INTO users (username, username_lower, email, email_lower, password_hash, status,
                verify_token, verify_expires, verify_sent_at, language, created_at)
             VALUES (?, ?, ?, ?, ?, \'active\', NULL, NULL, NULL, ?, NOW())',
            [$username, strtolower($username), $email, strtolower($email),
                password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), lang()]
        );
    }
    $id = (int)db()->lastInsertId();
    nodeloc_bind($id, $identity);
    nodeloc_mark_first_signup($id);
    log_action('user_created_nodeloc', 'user', $id, $username . ' ' . $email);

    $user = db_one('SELECT * FROM users WHERE id = ?', [$id]);

    return $user === null
        ? ['ok' => false, 'error' => 'The account was created but cannot be read back.', 'user' => null, 'created' => true]
        : ['ok' => true, 'error' => '', 'user' => $user, 'created' => true];
}

/** Sign a local user row in (same session key the rest of the site uses). */
function nodeloc_sign_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION[FD_USER_SESSION] = (int)$user['id'];
    unset($GLOBALS['FD_CURRENT_USER']);
    try {
        db_query('UPDATE users SET last_login_at = NOW() WHERE id = ?', [(int)$user['id']]);
    } catch (Throwable $e) {
        /* a missing column must not block the sign-in */
    }
}
