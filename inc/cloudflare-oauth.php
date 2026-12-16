<?php
declare(strict_types=1);

/**
 * freedns.my - signing in and linking with a Cloudflare account (OAuth 2.0).
 *
 * Cloudflare's OAuth client endpoints (documented at developers.cloudflare.com/fundamentals/oauth):
 *   authorize  GET  https://dash.cloudflare.com/oauth2/auth
 *   token      POST https://dash.cloudflare.com/oauth2/token
 *   profile    GET  https://api.cloudflare.com/client/v4/user
 *
 * The OIDC userinfo endpoint only returns "sub", so the e-mail and name come from the Cloudflare API
 * /user endpoint. That endpoint needs the "user-details.read" scope on the OAuth client.
 *
 * The /user answer carries no "email verified" flag, so an existing local account is NEVER attached
 * just because its e-mail matches: the visitor has to sign in first and link Cloudflare under Linked
 * accounts. A brand new account is created only for an e-mail that is not in use yet.
 *
 * Redirect URI to register at Cloudflare: https://freedns.my/account/cloudflare-callback.php
 * Credentials come from the settings first (Admin -> Cloudflare sign-in), then inc/config.php.
 */

const CFL_AUTH_URL  = 'https://dash.cloudflare.com/oauth2/auth';
const CFL_TOKEN_URL = 'https://dash.cloudflare.com/oauth2/token';
const CFL_USER_URL  = 'https://api.cloudflare.com/client/v4/user';
const CFL_OPENID_CONFIG = 'https://dash.cloudflare.com/.well-known/openid-configuration';
const CFL_SCOPE     = 'user-details.read';
const CFL_SESSION   = 'FD_CLOUDFLARE';

/** Pick a message in the language the page is being shown in (Chinese for /zh and /zh-hant). */
function cfl_t(string $en, string $zh): string
{
    return function_exists('is_zh') && is_zh() ? $zh : $en;
}

/* ------------------------------------------------------------------ config */

function cfl_setting(string $key, string $default = ''): string
{
    $value = trim((string)setting('cloudflare_' . $key, ''));

    return $value !== '' ? $value : trim((string)config('cloudflare_' . $key, $default));
}

function cfl_client_id(): string
{
    return cfl_setting('client_id');
}

function cfl_client_secret(): string
{
    return cfl_setting('client_secret');
}

function cfl_redirect_uri(): string
{
    $set = cfl_setting('redirect_uri');
    if ($set !== '') {
        return $set;
    }

    /* Always the canonical (English) path: Cloudflare compares redirect_uri byte for byte, so a
     * Chinese visitor must come back to this exact address rather than /zh/account/... */
    return lang_url('en', 'account/cloudflare-callback.php');
}

function cfl_enabled(): bool
{
    return setting_bool('cloudflare_enabled', false);
}

function cfl_configured(): bool
{
    return cfl_client_id() !== '' && cfl_client_secret() !== '';
}

function cfl_allow_signup(): bool
{
    return setting_bool('cloudflare_allow_signup', true);
}

/** True when the users table carries the Cloudflare columns. */
function cfl_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $cols = db_all("SHOW COLUMNS FROM users LIKE 'cloudflare_%'");
        $have = [];
        foreach ($cols as $col) {
            $have[] = (string)$col['Field'];
        }
        $ready = in_array('cloudflare_id', $have, true)
            && in_array('cloudflare_email', $have, true)
            && in_array('cloudflare_linked_at', $have, true);
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

function cfl_available(): bool
{
    return cfl_enabled() && cfl_configured() && cfl_columns_ready();
}

/* ------------------------------------------------------------------- http */

/**
 * @return array{ok:bool,status:int,data:mixed,error:string}
 */
function cfl_http(string $method, string $url, array $headers = [], ?string $body = null): array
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
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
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
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $status = (int)$match[1];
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
        if ($message === '' && isset($data['errors'][0]['message'])) {
            $message = (string)$data['errors'][0]['message'];
        }
    }
    if ($message === '') {
        $message = 'HTTP ' . $status;
    }

    return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $message];
}

/* ------------------------------------------------------------------- flow */

/** Start the flow. $mode is "login" or "link"; $linkUserId is the signed-in account when linking. */
function cfl_begin(string $mode = 'login', ?int $linkUserId = null, string $returnTo = ''): void
{
    fd_start_session();

    $state    = bin2hex(random_bytes(16));
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $returnTarget = $returnTo !== '' ? safe_relative_url($returnTo, '') : '';

    $_SESSION[CFL_SESSION] = [
        'state'    => $state,
        'verifier' => $verifier,
        'mode'     => $mode === 'link' ? 'link' : 'login',
        'user'     => $linkUserId ?? 0,
        'lang'     => function_exists('lang') ? lang() : 'en',
        'return'   => $returnTarget,
        'at'       => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => cfl_client_id(),
        'redirect_uri'          => cfl_redirect_uri(),
        'scope'                 => CFL_SCOPE,
        'state'                 => $state,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];

    redirect(CFL_AUTH_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
}

/**
 * Finish the flow: validate state, exchange the code, read the profile.
 *
 * @return array{ok:bool,error:string,mode:string,link:int,profile:array}
 */
function cfl_callback(): array
{
    $fail = static function (string $message, string $mode = 'login', int $link = 0): array {
        return ['ok' => false, 'error' => $message, 'mode' => $mode, 'link' => $link, 'profile' => []];
    };

    $saved = $_SESSION[CFL_SESSION] ?? null;
    unset($_SESSION[CFL_SESSION]);

    if (!is_array($saved) || (int)($saved['at'] ?? 0) < time() - 900) {
        return $fail(cfl_t('The sign-in attempt expired. Please start again.', '登录尝试已过期，请重新开始。'));
    }

    $mode = (string)($saved['mode'] ?? 'login');
    $link = (int)($saved['user'] ?? 0);

    $state = trim((string)($_GET['state'] ?? ''));
    if ($state === '' || !hash_equals((string)$saved['state'], $state)) {
        return $fail(cfl_t('The state did not match. Please start again.', '登录状态校验失败，请重新开始。'), $mode, $link);
    }
    if (($_GET['error'] ?? '') !== '') {
        $detail = trim((string)($_GET['error_description'] ?? ''));
        return $fail(cfl_t('Cloudflare answered: ', 'Cloudflare 返回错误：')
            . (string)$_GET['error'] . ($detail !== '' ? ' — ' . $detail : ''), $mode, $link);
    }

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        return $fail(cfl_t('Cloudflare did not send an authorization code.', 'Cloudflare 没有返回授权码。'), $mode, $link);
    }

    $form = [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => cfl_redirect_uri(),
        'code_verifier' => (string)($saved['verifier'] ?? ''),
    ];
    $basic = base64_encode(cfl_client_id() . ':' . cfl_client_secret());
    $token = cfl_http('POST', CFL_TOKEN_URL, [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
        'Authorization: Basic ' . $basic,
    ], http_build_query($form));

    if (!$token['ok'] || !is_array($token['data']) || empty($token['data']['access_token'])) {
        // Also accept clients registered for client_secret_post instead of basic.
        $token = cfl_http('POST', CFL_TOKEN_URL, [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query($form + [
            'client_id'     => cfl_client_id(),
            'client_secret' => cfl_client_secret(),
        ]));
    }

    if (!$token['ok'] || !is_array($token['data']) || empty($token['data']['access_token'])) {
        return $fail(cfl_t('Could not get a token: ', '获取访问令牌失败：') . (string)$token['error'], $mode, $link);
    }

    $access = (string)$token['data']['access_token'];
    $me = cfl_http('GET', CFL_USER_URL, [
        'Accept: application/json',
        'Authorization: Bearer ' . $access,
    ]);

    if (!$me['ok'] || !is_array($me['data']) || empty($me['data']['success']) || !is_array($me['data']['result'] ?? null)) {
        $why = (string)$me['error'];
        if (is_array($me['data']) && isset($me['data']['errors'][0]['message'])) {
            $why = (string)$me['data']['errors'][0]['message'];
        }
        return $fail(cfl_t('Could not read the Cloudflare profile: ', '读取 Cloudflare 账户资料失败：') . $why, $mode, $link);
    }

    return [
        'ok'      => true,
        'error'   => '',
        'mode'    => $mode,
        'link'    => $link,
        'profile' => (array)$me['data']['result'],
    ];
}

/** Pull the pieces we care about out of the Cloudflare /user payload. */
function cfl_identity(array $profile): array
{
    $id = trim((string)($profile['id'] ?? ''));
    $email = strtolower(trim((string)($profile['email'] ?? '')));
    $name = trim(trim((string)($profile['first_name'] ?? '')) . ' ' . trim((string)($profile['last_name'] ?? '')));
    if ($name === '') {
        $name = trim((string)($profile['username'] ?? ''));
    }
    if ($name === '' && $email !== '' && str_contains($email, '@')) {
        $name = substr($email, 0, strpos($email, '@'));
    }

    return ['id' => $id, 'email' => $email, 'name' => $name];
}

/* ---------------------------------------------------------------- binding */

function cfl_user_by_id(string $cloudflareId): ?array
{
    if (!cfl_columns_ready() || $cloudflareId === '') {
        return null;
    }
    $row = db_one('SELECT * FROM users WHERE cloudflare_id = ? LIMIT 1', [$cloudflareId]);

    return $row === null ? null : $row;
}

/** Store the binding on an existing account. */
function cfl_bind(int $userId, array $identity): array
{
    if (!cfl_columns_ready()) {
        return ['ok' => false, 'error' => cfl_t(
            'The Cloudflare columns are missing: import upgrade-cloudflare-oauth.sql first.',
            '数据库缺少 Cloudflare 字段：请先导入 upgrade-cloudflare-oauth.sql。'
        )];
    }
    $target = db_one('SELECT status FROM users WHERE id = ?', [$userId]);
    if ($target === null || (string)$target['status'] === 'suspended') {
        return ['ok' => false, 'error' => cfl_t(
            'This account is suspended: linking is frozen.',
            '该账号已被停用：绑定操作已冻结。'
        )];
    }
    if ($identity['id'] === '') {
        return ['ok' => false, 'error' => cfl_t('Cloudflare did not send an account id.', 'Cloudflare 没有返回账号 ID。')];
    }

    $other = cfl_user_by_id($identity['id']);
    if ($other !== null && (int)$other['id'] !== $userId) {
        return ['ok' => false, 'error' => cfl_t(
            'That Cloudflare account is already linked to another user.',
            '这个 Cloudflare 账户已经绑定到另一个用户了。'
        )];
    }

    $current = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if ($current !== null) {
        $existing = trim((string)($current['cloudflare_id'] ?? ''));
        if ($existing !== '' && $existing !== $identity['id']) {
            return ['ok' => false, 'error' => cfl_t(
                'Another Cloudflare account is already linked here. Unlink it first.',
                '当前账号已经绑定了另一个 Cloudflare 账户，请先解绑。'
            )];
        }
    }

    try {
        db_query(
            'UPDATE users SET cloudflare_id = ?, cloudflare_email = ?, cloudflare_linked_at = NOW() WHERE id = ?',
            [$identity['id'], $identity['email'] !== '' ? $identity['email'] : null, $userId]
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => cfl_t(
            'That Cloudflare account could not be linked (it may already be in use).',
            '绑定 Cloudflare 失败（这个账户可能已被使用）。'
        )];
    }
    log_action('cloudflare_linked', 'user', $userId, $identity['id'] . ' ' . $identity['email']);

    return ['ok' => true, 'error' => ''];
}

function cfl_unbind(int $userId): void
{
    if (!cfl_columns_ready()) {
        return;
    }
    db_query('UPDATE users SET cloudflare_id = NULL, cloudflare_email = NULL, cloudflare_linked_at = NULL WHERE id = ?', [$userId]);
    log_action('cloudflare_unlinked', 'user', $userId, '');
}

/** A free user name derived from the Cloudflare profile. */
function cfl_username(string $name, string $email): string
{
    $base = strtolower((string)preg_replace('/[^A-Za-z0-9_-]/', '', $name));
    if ($base === '' && str_contains($email, '@')) {
        $base = strtolower((string)preg_replace('/[^A-Za-z0-9_-]/', '', substr($email, 0, strpos($email, '@'))));
    }
    $base = trim($base, '-_');
    if (strlen($base) < 3) {
        $base = 'user' . ($base === '' ? '' : '-' . $base);
    }
    $base = substr($base, 0, 28);
    if (function_exists('reserved_usernames') && in_array(strtolower($base), reserved_usernames(), true)) {
        $base .= '-cf';
    }

    $candidate = $base;
    $suffix    = 2;
    while (db_one('SELECT id FROM users WHERE username_lower = ?', [strtolower($candidate)]) !== null) {
        $candidate = substr($base, 0, 28) . '-' . $suffix;
        $suffix++;
        if ($suffix > 99) {
            $candidate = $base . '-' . bin2hex(random_bytes(3));
            break;
        }
    }

    return $candidate;
}

/**
 * Find or create the local account for a Cloudflare profile.
 *
 * @return array{ok:bool,error:string,user:?array,created:bool}
 */
function cfl_login(array $identity): array
{
    if (!cfl_columns_ready()) {
        return ['ok' => false, 'error' => cfl_t(
            'The Cloudflare columns are missing: import upgrade-cloudflare-oauth.sql first.',
            '数据库缺少 Cloudflare 字段：请先导入 upgrade-cloudflare-oauth.sql。'
        ), 'user' => null, 'created' => false];
    }
    if ($identity['id'] === '') {
        return ['ok' => false, 'error' => cfl_t('Cloudflare did not send an account id.', 'Cloudflare 没有返回账号 ID。'), 'user' => null, 'created' => false];
    }

    $user = cfl_user_by_id($identity['id']);
    if ($user !== null) {
        /* Suspended accounts may sign in to read the console; changes are frozen by the global guard. */
        return ['ok' => true, 'error' => '', 'user' => $user, 'created' => false];
    }

    /*
     * Cloudflare's /user endpoint does not say whether the e-mail is verified, so a matching local
     * address is NOT linked automatically. The holder signs in the usual way and links Cloudflare from
     * Linked accounts; that keeps an unverified address from taking over an account.
     */
    if ($identity['email'] !== '' && valid_email_addr($identity['email'])) {
        $byMail = db_one('SELECT id FROM users WHERE email_lower = ? LIMIT 1', [$identity['email']]);
        if ($byMail !== null) {
            return [
                'ok' => false,
                'reason' => 'email_exists',
                'error' => cfl_t(
                    'That e-mail already has an account here. For safety, Cloudflare is not linked automatically by e-mail: sign in the usual way first, then link it under Linked accounts.',
                    '这个邮箱已经有本站账号了。为安全起见，Cloudflare 不会仅凭邮箱自动绑定：请先用原来的方式登录，再到「关联账户」里绑定 Cloudflare。'
                ),
                'user' => null,
                'created' => false,
            ];
        }
    }

    if (!cfl_allow_signup()) {
        return [
            'ok' => false,
            'reason' => 'signup_disabled',
            'error' => cfl_t(
                'Cloudflare sign-up is not open right now: sign in the usual way first, then link Cloudflare under Linked accounts.',
                'Cloudflare 登录目前不开放新注册：请先用原来的方式登录，再到「关联账户」里绑定 Cloudflare。'
            ),
            'user' => null,
            'created' => false,
        ];
    }

    /* Maintenance closes what creates something and leaves existing sign-ins alone. */
    if (function_exists('maintenance_active') && maintenance_active()) {
        if (function_exists('maintenance_page')) {
            maintenance_page();
            exit;
        }

        return ['ok' => false, 'error' => cfl_t('The registry is under maintenance; try again later.', '本站正在维护中，请稍后再试。'), 'user' => null, 'created' => false];
    }

    if ($identity['email'] === '' || !valid_email_addr($identity['email'])) {
        return ['ok' => false, 'error' => cfl_t(
            'Cloudflare did not return a usable e-mail address, so an account cannot be created.',
            'Cloudflare 没有返回可用的邮箱地址，无法创建账号。'
        ), 'user' => null, 'created' => false];
    }

    $username = cfl_username($identity['name'], $identity['email']);
    $language = function_exists('lang') ? lang() : 'en';
    $hasPasswordCol = false;
    try {
        $hasPasswordCol = db_one("SHOW COLUMNS FROM users LIKE 'has_password'") !== null;
    } catch (Throwable $e) {
        $hasPasswordCol = false;
    }

    try {
        if ($hasPasswordCol) {
            db_query(
                'INSERT INTO users (username, username_lower, email, email_lower, password_hash, has_password,
                    cloudflare_id, cloudflare_email, cloudflare_linked_at, status, language, created_at, created_ip)
                 VALUES (?, ?, ?, ?, ?, 0, ?, ?, NOW(), \'active\', ?, NOW(), ?)',
                [
                    $username, strtolower($username), $identity['email'], strtolower($identity['email']),
                    password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    $identity['id'], $identity['email'], $language, client_ip(),
                ]
            );
        } else {
            db_query(
                'INSERT INTO users (username, username_lower, email, email_lower, password_hash,
                    cloudflare_id, cloudflare_email, cloudflare_linked_at, status, language, created_at, created_ip)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), \'active\', ?, NOW(), ?)',
                [
                    $username, strtolower($username), $identity['email'], strtolower($identity['email']),
                    password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    $identity['id'], $identity['email'], $language, client_ip(),
                ]
            );
        }
    } catch (Throwable $e) {
        log_action('cloudflare_signup_failed', 'user', null, $identity['id'] . ' ' . $e->getMessage());

        return ['ok' => false, 'error' => cfl_t(
            'The account could not be created (the e-mail may have just been registered).',
            '创建账号失败（这个邮箱可能刚刚被注册）。'
        ), 'user' => null, 'created' => false];
    }

    $id = (int)db()->lastInsertId();
    log_action('user_created_cloudflare', 'user', $id, $username . ' ' . $identity['email']);

    $user = db_one('SELECT * FROM users WHERE id = ?', [$id]);

    return $user === null
        ? ['ok' => false, 'error' => cfl_t('The account was created but cannot be read back.', '账号已创建，但读取失败。'), 'user' => null, 'created' => true]
        : ['ok' => true, 'error' => '', 'user' => $user, 'created' => true];
}

/** Sign a local user row in (same session key the rest of the site uses). */
function cfl_sign_in(array $user): void
{
    fd_start_session();
    session_regenerate_id(true);
    $_SESSION[FD_USER_SESSION] = (int)$user['id'];
    unset($GLOBALS['FD_CURRENT_USER']);
    try {
        db_query(
            'UPDATE users SET last_login_at = NOW(), last_login_ip = ?, language = ? WHERE id = ?',
            [client_ip(), function_exists('lang') ? lang() : 'en', (int)$user['id']]
        );
    } catch (Throwable $e) {
        /* a missing column must not block the sign-in */
    }
    log_action('user_signed_in', 'user', (int)$user['id'], (string)($user['username'] ?? '') . ' via Cloudflare from ' . client_ip());
}
