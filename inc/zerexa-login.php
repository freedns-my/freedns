<?php
declare(strict_types=1);

/**
 * freedns.my - signing in with a Zerexa Domains account (OAuth 2.0, authorization code + PKCE).
 *
 * Zerexa is the OAuth provider:
 *
 *   authorize  GET  {issuer}/oauth/authorize   response_type, client_id, redirect_uri, scope, state,
 *                                              code_challenge, code_challenge_method=S256
 *   token      POST {issuer}/oauth/token       grant_type=authorization_code, code, redirect_uri,
 *                                              client_id, code_verifier (+ client authentication)
 *   userinfo   GET  {issuer}/oauth/userinfo    Authorization: Bearer <access_token>
 *
 * Differences from the NodeLoc / vc.ci clients in this tree that matter here:
 *
 *   * The Zerexa OpenAPI describes /oauth/token as a JSON request and requires client authentication
 *     when the client secret is configured. We therefore send a JSON body with client_id/client_secret
 *     first and only retry (with form-urlencoded and/or HTTP Basic) when the provider answers
 *     "invalid_client". A code is single-use, so an "invalid_grant" is never retried.
 *   * /oauth/authorize does not list a nonce in its parameters, so none is sent.
 *   * userinfo may return {sub, email, email_verified, name}, a nested {user: ...} or a {data: ...}
 *     envelope. email_verified === false is refused for e-mail based linking/creation; when the field
 *     is absent, Zerexa is treated as a trusted identity provider (pending confirmation with Zerexa).
 *   * The canonical callback is the English URL https://freedns.my/account/zerexa-callback.php.
 *     The language the flow started in is stored in the session and restored on the callback, so a
 *     Chinese visitor keeps Chinese messages and lands in the Chinese console.
 *
 * Credentials and endpoints come from the settings first (Admin -> Zerexa sign-in), then from
 * inc/config.php (top-level keys zerexa_login_*). Never hard-code a secret here.
 *
 * All functions are prefixed "zerexa_login_" so this module can live next to the other Zerexa pages
 * (inc/zerexa.php, admin/zerexa.php) without sharing a namespace.
 */

if (!defined('FD_ZEREXA_SESSION')) {
    define('FD_ZEREXA_SESSION', 'FD_ZEREXA');
}
if (!defined('FD_ZEREXA_UPGRADE')) {
    define('FD_ZEREXA_UPGRADE', 'upgrade-zerexa.sql');
}

/* ------------------------------------------------------------------ config */

function zerexa_login_setting(string $key, string $default = ''): string
{
    $value = '';
    if (function_exists('setting')) {
        $value = trim((string)setting('zerexa_login_' . $key, ''));
    }
    if ($value !== '') {
        return $value;
    }
    if (function_exists('config')) {
        $value = trim((string)config('zerexa_login_' . $key, $default));
        if ($value !== '') {
            return $value;
        }
    }

    return trim($default);
}

/** A settings value that may come from the settings table or inc/config.php. */
function zerexa_login_bool(string $key, bool $default): bool
{
    $raw = null;
    if (function_exists('setting')) {
        $value = setting('zerexa_login_' . $key, null);
        if ($value !== null && trim((string)$value) !== '') {
            $raw = $value;
        }
    }
    if ($raw === null && function_exists('config')) {
        $value = config('zerexa_login_' . $key, null);
        if ($value !== null && trim((string)$value) !== '') {
            $raw = $value;
        }
    }
    if ($raw === null) {
        $raw = $default ? '1' : '0';
    }
    if (is_bool($raw)) {
        return $raw;
    }
    $value = strtolower(trim((string)$raw));

    return in_array($value, ['1', 'true', 'on', 'yes'], true);
}

function zerexa_login_enabled(): bool
{
    return zerexa_login_bool('enabled', true);
}

function zerexa_login_allow_signup(): bool
{
    return zerexa_login_bool('allow_signup', true);
}

function zerexa_login_client_id(): string
{
    /* This must be an OAuth client id issued by Zerexa.  The partner API id (freednsmy) is a different
     * credential and is rejected by /oauth/authorize with invalid_client. */
    return zerexa_login_setting('client_id', '');
}

function zerexa_login_client_secret(): string
{
    return zerexa_login_setting('client_secret', '');
}

function zerexa_login_issuer(): string
{
    $issuer = rtrim(zerexa_login_setting('issuer', 'https://nic.fj.kg'), '/');

    return $issuer !== '' ? $issuer : 'https://nic.fj.kg';
}

function zerexa_login_authorize_url(): string
{
    return zerexa_login_issuer() . '/oauth/authorize';
}

function zerexa_login_token_url(): string
{
    return zerexa_login_issuer() . '/oauth/token';
}

function zerexa_login_userinfo_url(): string
{
    return zerexa_login_issuer() . '/oauth/userinfo';
}

/**
 * Redirect URI registered at Zerexa.
 *
 * The default is always the canonical English path: the provider compares redirect_uri byte for byte,
 * so a visitor who started at /zh/account/login.php must come back to /account/zerexa-callback.php,
 * not to /zh/account/zerexa-callback.php.
 */
function zerexa_login_redirect_uri(): string
{
    $set = zerexa_login_setting('redirect_uri', '');
    if ($set !== '') {
        return $set;
    }
    if (function_exists('lang_url')) {
        return lang_url('en', 'account/zerexa-callback.php');
    }

    return 'https://freedns.my/account/zerexa-callback.php';
}

function zerexa_login_scopes(): string
{
    return zerexa_login_setting('scopes', 'openid profile email');
}

function zerexa_login_configured(): bool
{
    return zerexa_login_client_id() !== '' && zerexa_login_client_secret() !== '';
}

/** True when the users table carries all three Zerexa columns. */
function zerexa_login_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        if (function_exists('users_table_ready') && !users_table_ready()) {
            return $ready;
        }
        $cols = db_all("SHOW COLUMNS FROM users LIKE 'zerexa_%'");
        $have = [];
        foreach ($cols as $col) {
            $have[] = (string)$col['Field'];
        }
        $ready = in_array('zerexa_id', $have, true)
            && in_array('zerexa_email', $have, true)
            && in_array('zerexa_linked_at', $have, true);
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** The login button appears when the feature is on, credentials exist and the database is ready. */
function zerexa_login_available(): bool
{
    return zerexa_login_enabled() && zerexa_login_configured() && zerexa_login_columns_ready();
}

/* ------------------------------------------------------------------- http */

/**
 * One HTTP call against Zerexa. Redirects are never followed (the admin check needs to see a 302).
 *
 * @return array{ok:bool,status:int,data:mixed,error:string,error_code:string,location:string,raw:string}
 */
function zerexa_login_http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
{
    $method   = strtoupper($method);
    $status   = 0;
    $raw      = '';
    $location = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeout)),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);
        if ($out === false) {
            return [
                'ok' => false, 'status' => $status, 'data' => null,
                'error' => 'Network: ' . $err, 'error_code' => '', 'location' => $location, 'raw' => '',
            ];
        }
        $raw = (string)$out;
    } else {
        $ctx = stream_context_create(['http' => [
            'method'          => $method,
            'header'          => implode("\r\n", $headers) . "\r\n",
            'content'         => $body ?? '',
            'timeout'         => max(1, $timeout),
            'ignore_errors'   => true,
            'follow_location' => 0,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            return [
                'ok' => false, 'status' => 0, 'data' => null,
                'error' => 'Could not reach ' . $url, 'error_code' => '', 'location' => '', 'raw' => '',
            ];
        }
        $raw = (string)$out;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $match) === 1) {
                $status = (int)$match[1];
            } elseif (stripos((string)$line, 'Location:') === 0) {
                $location = trim(substr((string)$line, 9));
            }
        }
    }

    $data = json_decode($raw, true);

    if ($status >= 200 && $status < 300) {
        return [
            'ok' => true, 'status' => $status, 'data' => $data,
            'error' => '', 'error_code' => '', 'location' => $location, 'raw' => $raw,
        ];
    }

    $message = '';
    $code    = '';
    if (is_array($data)) {
        $message = (string)($data['error_description'] ?? $data['message'] ?? '');
        $error   = $data['error'] ?? '';
        if (is_string($error)) {
            $code = strtolower(trim($error));
            if ($message === '') {
                $message = $error;
            }
        } elseif (is_array($error)) {
            $nested = (string)($error['code'] ?? $error['error'] ?? '');
            if ($nested !== '') {
                $code = strtolower(trim($nested));
                if ($message === '') {
                    $message = (string)($error['description'] ?? $error['message'] ?? $nested);
                }
            }
        }
        if ($code === '' && isset($data['code']) && is_string($data['code'])) {
            $code = strtolower(trim($data['code']));
        }
    }
    if ($message === '') {
        $message = 'HTTP ' . $status;
    }

    return [
        'ok' => false, 'status' => $status, 'data' => $data,
        'error' => $message, 'error_code' => $code, 'location' => $location, 'raw' => $raw,
    ];
}

/** The OAuth error code carried by a response ("invalid_client", "invalid_grant", ...), or ''. */
function zerexa_login_error_code(array $response): string
{
    $code = strtolower(trim((string)($response['error_code'] ?? '')));
    if ($code !== '') {
        return $code;
    }
    $data = $response['data'] ?? null;
    if (is_array($data)) {
        foreach (['error', 'code', 'error_code'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                return strtolower(trim($data[$key]));
            }
        }
    }

    return '';
}

/* ----------------------------------------------------------------- token */

/**
 * Exchange the authorization code.
 *
 * Zerexa's OpenAPI documents a JSON request body and says client authentication is required when a
 * client secret is configured; the exact client-auth mechanism is still to be confirmed with the
 * provider. The attempts below are therefore tried in order, but ONLY when the previous answer was
 * "invalid_client". A single-use code that was rejected with invalid_grant / invalid_request is never
 * sent again.
 *
 * @return array{ok:bool,token:string,error:string,error_code:string,attempts:array<int,array{name:string,status:int,error_code:string}>}
 */
function zerexa_login_token_exchange(string $code, string $verifier): array
{
    $clientId = zerexa_login_client_id();
    $secret   = zerexa_login_client_secret();
    $url      = zerexa_login_token_url();

    $base = [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => zerexa_login_redirect_uri(),
        'client_id'     => $clientId,
        'code_verifier' => $verifier,
    ];
    $withSecret = $base + ['client_secret' => $secret];

    $jsonHeaders = ['Accept: application/json', 'Content-Type: application/json'];
    $formHeaders = ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'];
    $basic       = 'Authorization: Basic ' . base64_encode($clientId . ':' . $secret);

    $flag = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $plans = [
        [
            'name' => 'json_body_secret',
            'headers' => $jsonHeaders,
            'body' => (string)json_encode($withSecret, $flag),
        ],
        [
            'name' => 'json_basic',
            'headers' => array_merge($jsonHeaders, [$basic]),
            'body' => (string)json_encode($base, $flag),
        ],
        [
            'name' => 'form_body_secret',
            'headers' => $formHeaders,
            'body' => http_build_query($withSecret, '', '&', PHP_QUERY_RFC3986),
        ],
        [
            'name' => 'form_basic',
            'headers' => array_merge($formHeaders, [$basic]),
            'body' => http_build_query($base, '', '&', PHP_QUERY_RFC3986),
        ],
    ];

    $attempts = [];
    $lastError = 'Could not get a token';
    $lastCode  = '';

    foreach ($plans as $plan) {
        $response = zerexa_login_http('POST', $url, $plan['headers'], $plan['body']);
        $code     = zerexa_login_error_code($response);
        $attempts[] = [
            'name'       => $plan['name'],
            'status'     => (int)$response['status'],
            'error_code' => $code,
        ];

        if (!empty($response['ok']) && is_array($response['data']) && !empty($response['data']['access_token'])) {
            return [
                'ok'         => true,
                'token'      => (string)$response['data']['access_token'],
                'error'      => '',
                'error_code' => '',
                'attempts'   => $attempts,
            ];
        }

        $lastError = (string)($response['error'] ?? 'Could not get a token');
        $lastCode  = $code;

        /* Only invalid_client proves the code was not consumed; everything else stops here. */
        if ($code !== 'invalid_client') {
            break;
        }
    }

    $names = implode(',', array_map(static fn(array $a): string => $a['name'] . ':' . $a['status'] . ':' . $a['error_code'], $attempts));
    if (function_exists('log_action')) {
        log_action('zerexa_token_failed', 'user', null, 'attempts=' . $names . ' error=' . $lastError);
    }

    return [
        'ok'         => false,
        'token'      => '',
        'error'      => $lastError,
        'error_code' => $lastCode,
        'attempts'   => $attempts,
    ];
}

/** Read the Zerexa profile with the access token. The token itself is never stored or logged. */
function zerexa_login_userinfo(string $accessToken): array
{
    $response = zerexa_login_http('GET', zerexa_login_userinfo_url(), [
        'Accept: application/json',
        'Authorization: Bearer ' . $accessToken,
    ]);

    if (empty($response['ok']) || !is_array($response['data'])) {
        return [
            'ok'    => false,
            'data'  => [],
            'error' => (string)($response['error'] ?? 'Could not read the profile'),
        ];
    }

    return ['ok' => true, 'data' => $response['data'], 'error' => ''];
}

/* ------------------------------------------------------------------ flow */

/** Turn an absolute site URL into a safe site-local path, keeping the language prefix and query. */
function zerexa_login_relative(string $target): string
{
    $target = trim($target);
    if ($target === '') {
        return '';
    }
    if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
        return function_exists('safe_relative_url') ? safe_relative_url($target, '') : $target;
    }
    $parts = parse_url($target);
    if (!is_array($parts) || empty($parts['path']) || !str_starts_with((string)$parts['path'], '/')) {
        return '';
    }
    $path = (string)$parts['path'];
    if (!empty($parts['query'])) {
        $path .= '?' . $parts['query'];
    }

    return function_exists('safe_relative_url') ? safe_relative_url($path, '') : $path;
}

/**
 * Start the flow. $mode is "login" or "link"; $linkUserId is the signed-in account when linking.
 *
 * The language, the target after linking and any pending after_user_login target are kept in the
 * session so the callback can restore them after the canonical English redirect URI has been used.
 */
function zerexa_login_begin(string $mode = 'login', ?int $linkUserId = null, string $returnTo = ''): void
{
    if (function_exists('fd_start_session')) {
        fd_start_session();
    }

    $state    = bin2hex(random_bytes(16));
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $lang  = function_exists('lang') ? lang() : 'en';
    $after = function_exists('safe_relative_url')
        ? safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), '')
        : '';
    $returnTarget = zerexa_login_relative($returnTo);
    if ($returnTarget === '' && $mode !== 'link') {
        /* A login started from a protected page returns there after the callback. */
        $returnTarget = $after;
    }

    $_SESSION[FD_ZEREXA_SESSION] = [
        'state'    => $state,
        'verifier' => $verifier,
        'mode'     => $mode === 'link' ? 'link' : 'login',
        'user'     => $linkUserId ?? 0,
        'lang'     => $lang,
        'return'   => $returnTarget,
        'after'    => $after,
        'at'       => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => zerexa_login_client_id(),
        'redirect_uri'          => zerexa_login_redirect_uri(),
        'scope'                 => zerexa_login_scopes(),
        'state'                 => $state,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];

    redirect(zerexa_login_authorize_url() . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
}

/**
 * Finish the flow: validate state, exchange the code, read the profile.
 *
 * @return array{ok:bool,error:string,mode:string,link:int,profile:array,raw:array}
 */
function zerexa_login_callback(): array
{
    $fail = static function (string $message): array {
        return ['ok' => false, 'error' => $message, 'mode' => 'login', 'link' => 0, 'profile' => [], 'raw' => []];
    };

    $saved = $_SESSION[FD_ZEREXA_SESSION] ?? null;
    unset($_SESSION[FD_ZEREXA_SESSION]);

    if (!is_array($saved) || (int)($saved['at'] ?? 0) < time() - 900) {
        return $fail('The sign-in attempt expired. Please start again.');
    }

    $mode = (string)($saved['mode'] ?? 'login') === 'link' ? 'link' : 'login';
    $link = (int)($saved['user'] ?? 0);

    $state = trim((string)($_GET['state'] ?? ''));
    if ($state === '' || !hash_equals((string)($saved['state'] ?? ''), $state)) {
        return $fail('The state did not match. Please start again.');
    }
    if (($_GET['error'] ?? '') !== '') {
        $detail = trim((string)($_GET['error_description'] ?? ''));
        $message = 'Zerexa answered: ' . (string)$_GET['error'];
        if ($detail !== '') {
            $message .= ' — ' . $detail;
        }

        return ['ok' => false, 'error' => $message, 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Zerexa did not send an authorization code.', 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    $verifier = (string)($saved['verifier'] ?? '');
    if ($verifier === '') {
        return ['ok' => false, 'error' => 'The sign-in attempt carried no PKCE verifier. Please start again.', 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    if (!zerexa_login_configured()) {
        return ['ok' => false, 'error' => 'Zerexa sign-in is not configured: set the client id and secret in the back office.', 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    $token = zerexa_login_token_exchange($code, $verifier);
    if (empty($token['ok'])) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'token exchange failed: ' . $token['error']);
        }

        return ['ok' => false, 'error' => 'Could not get a token: ' . $token['error'], 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    $info = zerexa_login_userinfo($token['token']);
    if (empty($info['ok'])) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'userinfo failed: ' . $info['error']);
        }

        return ['ok' => false, 'error' => 'Could not read the profile: ' . $info['error'], 'mode' => $mode, 'link' => $link, 'profile' => [], 'raw' => []];
    }

    $raw = (array)$info['data'];

    return [
        'ok'      => true,
        'error'   => '',
        'mode'    => $mode,
        'link'    => $link,
        'profile' => zerexa_login_unwrap_profile($raw),
        'raw'     => $raw,
    ];
}

/** Unwrap the common userinfo envelopes ({user: ...}, {data: ...}, {data: {user: ...}}). */
function zerexa_login_unwrap_profile(array $data): array
{
    $profile = $data;
    for ($i = 0; $i < 4; $i++) {
        if (isset($profile['user']) && is_array($profile['user']) && !array_is_list($profile['user'])) {
            $profile = $profile['user'];
            continue;
        }
        if (isset($profile['data']) && is_array($profile['data']) && !array_is_list($profile['data'])) {
            $profile = $profile['data'];
            continue;
        }
        break;
    }

    return $profile;
}

/** Interpret a value that may be a boolean, 0/1 or a string. Null means "the field was absent". */
function zerexa_login_email_verified_value($value): ?bool
{
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int)$value === 1;
    }
    if (is_string($value)) {
        $normal = strtolower(trim($value));
        if (in_array($normal, ['1', 'true', 'yes', 'on', 'verified'], true)) {
            return true;
        }
        if (in_array($normal, ['', '0', 'false', 'no', 'off', 'unverified'], true)) {
            return false;
        }
    }

    return null;
}

/**
 * Pull the pieces we care about out of the userinfo payload.
 *
 * @return array{sub:string,email:string,name:string,email_verified:?bool}
 */
function zerexa_login_identity(array $profile, array $raw = []): array
{
    $profile = zerexa_login_unwrap_profile($profile);

    $sources = [$profile];
    if ($raw !== [] && $raw !== $profile) {
        $sources[] = $raw;
    }

    $pick = static function (array $keys) use ($sources): string {
        foreach ($keys as $key) {
            foreach ($sources as $source) {
                if (isset($source[$key]) && is_scalar($source[$key]) && trim((string)$source[$key]) !== '') {
                    return trim((string)$source[$key]);
                }
            }
        }

        return '';
    };

    $sub   = $pick(['sub', 'id', 'user_id', 'uid', 'userid', 'account_id']);
    $email = strtolower($pick(['email', 'mail']));
    $name  = $pick(['preferred_username', 'username', 'name', 'display_name', 'nickname', 'login', 'nick']);

    $verified = null;
    foreach (['email_verified', 'emailVerified'] as $key) {
        $found = false;
        foreach ($sources as $source) {
            if (array_key_exists($key, $source)) {
                $verified = zerexa_login_email_verified_value($source[$key]);
                $found = true;
                break;
            }
        }
        if ($found) {
            break;
        }
    }

    return ['sub' => $sub, 'email' => $email, 'name' => $name, 'email_verified' => $verified];
}

/* ---------------------------------------------------------------- binding */

function zerexa_login_user_by_sub(string $sub): ?array
{
    if (!zerexa_login_columns_ready() || $sub === '') {
        return null;
    }
    $row = db_one('SELECT * FROM users WHERE zerexa_id = ? LIMIT 1', [$sub]);

    return $row === null ? null : $row;
}

/** Store the binding on an existing account. */
function zerexa_login_bind(int $userId, array $identity): array
{
    if (!zerexa_login_columns_ready()) {
        return ['ok' => false, 'error' => 'The Zerexa columns are missing: import ' . FD_ZEREXA_UPGRADE . ' first.'];
    }
    if (($identity['email_verified'] ?? null) === false) {
        return ['ok' => false, 'error' => 'Zerexa reports that this e-mail address is not verified, so it cannot be linked.'];
    }
    $sub = trim((string)($identity['sub'] ?? ''));
    if ($sub === '') {
        return ['ok' => false, 'error' => 'Zerexa did not send an account id.'];
    }

    $target = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if ($target === null) {
        return ['ok' => false, 'error' => 'That account does not exist.'];
    }
    if ((string)($target['status'] ?? '') === 'suspended') {
        return ['ok' => false, 'error' => 'This account is suspended: linking is frozen.'];
    }

    $other = zerexa_login_user_by_sub($sub);
    if ($other !== null && (int)$other['id'] !== $userId) {
        return ['ok' => false, 'error' => 'That Zerexa account is already linked to another user.'];
    }

    /* One local account carries at most one Zerexa account: require an explicit unlink first. */
    $existing = trim((string)($target['zerexa_id'] ?? ''));
    if ($existing !== '' && $existing !== $sub) {
        return ['ok' => false, 'error' => 'Another Zerexa account is already linked here. Unlink it first.'];
    }

    $email = trim((string)($identity['email'] ?? ''));
    try {
        db_query(
            'UPDATE users SET zerexa_id = ?, zerexa_email = ?, zerexa_linked_at = NOW() WHERE id = ?',
            [$sub, $email !== '' ? $email : null, $userId]
        );
    } catch (Throwable $e) {
        /* The unique key fires when that Zerexa account was just bound somewhere else. */
        if (function_exists('log_action')) {
            log_action('zerexa_link_failed', 'user', $userId, 'database error while linking ' . $sub);
        }

        return ['ok' => false, 'error' => 'That Zerexa account could not be linked (it may already be in use).'];
    }

    if (function_exists('log_action')) {
        log_action('zerexa_linked', 'user', $userId, $sub . ($email !== '' ? ' ' . $email : ''));
    }

    return ['ok' => true, 'error' => ''];
}

function zerexa_login_unbind(int $userId): void
{
    if (!zerexa_login_columns_ready()) {
        return;
    }
    db_query('UPDATE users SET zerexa_id = NULL, zerexa_email = NULL, zerexa_linked_at = NULL WHERE id = ?', [$userId]);
    if (function_exists('log_action')) {
        log_action('zerexa_unlinked', 'user', $userId, '');
    }
}

/** True when the account still has a usable local password. */
function zerexa_login_has_password(array $user): bool
{
    if (function_exists('user_has_password')) {
        return user_has_password($user);
    }

    return (int)($user['has_password'] ?? 1) === 1;
}

/** The other sign-in methods currently linked to an account (labels only). */
function zerexa_login_other_methods(array $user): array
{
    $methods = [];
    if (trim((string)($user['github_id'] ?? '')) !== '') {
        $methods[] = 'GitHub';
    }
    if (trim((string)($user['nodeloc_id'] ?? '')) !== '') {
        $methods[] = 'NodeLoc';
    }
    if (trim((string)($user['cloudflare_id'] ?? '')) !== '') {
        $methods[] = 'Cloudflare';
    }
    if (trim((string)($user['vcci_id'] ?? '')) !== '') {
        $methods[] = 'vc.ci';
    }

    return $methods;
}

/**
 * Why Zerexa must not be unlinked from this account, or '' when unlinking is allowed.
 *
 * Without this guard an OAuth-only account could lose its only way in. The same reason codes are
 * rendered by account/connections.php and account/zerexa-callback.php.
 */
function zerexa_login_unlink_block_reason(array $user): string
{
    if (!zerexa_login_columns_ready()) {
        return 'unavailable';
    }
    if (trim((string)($user['zerexa_id'] ?? '')) === '') {
        return 'not_linked';
    }
    if ((string)($user['status'] ?? '') === 'suspended') {
        return 'suspended';
    }
    if (!zerexa_login_has_password($user) && zerexa_login_other_methods($user) === []) {
        return 'no_password_no_other';
    }

    return '';
}

/** Human text for a reason returned by zerexa_login_unlink_block_reason(). */
function zerexa_login_unlink_block_text(string $reason, bool $zh): string
{
    $map = [
        'unavailable' => [
            'The Zerexa columns are missing or Zerexa sign-in is unavailable: import ' . FD_ZEREXA_UPGRADE . ' first.',
            'Zerexa 登录尚未就绪：请先导入 ' . FD_ZEREXA_UPGRADE . '。',
        ],
        'not_linked' => [
            'No Zerexa account is linked to this account.',
            '当前账号还没有绑定 Zerexa 账户。',
        ],
        'suspended' => [
            'This account is suspended: unlinking is frozen.',
            '该账号已被停用：解绑操作已冻结。',
        ],
        'no_password_no_other' => [
            'This account has no password and no other linked sign-in method. Set a password under Password and linked accounts first, otherwise you would be locked out.',
            '这个账号没有设置密码，也没有绑定其他登录方式。请先在「密码与关联账户」里设置密码，否则解绑后将无法登录。',
        ],
    ];
    $entry = $map[$reason] ?? null;

    return $entry === null ? ($zh ? '现在不能解绑。' : 'The Zerexa account cannot be unlinked right now.') : ($zh ? $entry[1] : $entry[0]);
}

/* ----------------------------------------------------------------- login */

/** A safe local user name derived from the Zerexa name or e-mail (lowercase, 3-28 chars). */
function zerexa_login_username(string $name, string $email): string
{
    $base = strtolower((string)preg_replace('/[^A-Za-z0-9_-]+/', '', $name));
    $base = trim($base, '-_');

    if (strlen($base) < 3 && str_contains($email, '@')) {
        $local = substr($email, 0, (int)strpos($email, '@'));
        $local = trim(strtolower((string)preg_replace('/[^A-Za-z0-9_-]+/', '', $local)), '-_');
        if (strlen($local) >= 3) {
            $base = $local;
        }
    }
    if (strlen($base) < 3) {
        $base = 'zerexauser';
    }
    $base = substr($base, 0, 28);
    if (preg_match('/^[a-z]/', $base) !== 1) {
        $base = substr('z' . $base, 0, 28);
    }
    if (function_exists('reserved_usernames') && in_array(strtolower($base), reserved_usernames(), true)) {
        $base = substr($base, 0, 25) . '-zx';
    }

    $candidate = $base;
    $suffix    = 2;
    while (db_one('SELECT id FROM users WHERE username_lower = ?', [strtolower($candidate)]) !== null) {
        $tail      = '-' . $suffix;
        $candidate = substr($base, 0, 28 - strlen($tail)) . $tail;
        $suffix++;
        if ($suffix > 99) {
            $candidate = substr($base, 0, 21) . '-' . bin2hex(random_bytes(3));
            break;
        }
    }

    return $candidate;
}

/**
 * Find or create the local account for a Zerexa identity.
 *
 * Existing bindings win; e-mail is only used to attach to an existing account when the provider did
 * not mark it unverified and the target account is in good standing. New accounts follow the same
 * OAuth conventions as GitHub/Cloudflare: status active, has_password = 0, created_ip recorded, and
 * the registration gates that apply to OAuth elsewhere are observed (maintenance, user_registration_open;
 * invitation codes are not required for OAuth providers).
 *
 * @return array{ok:bool,error:string,user:?array,created:bool,reason:string}
 */
function zerexa_login_login(array $identity): array
{
    $fail = static function (string $message, string $reason = ''): array {
        return ['ok' => false, 'error' => $message, 'user' => null, 'created' => false, 'reason' => $reason];
    };

    if (!zerexa_login_columns_ready()) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'missing Zerexa columns');
        }

        return $fail('The Zerexa columns are missing: import ' . FD_ZEREXA_UPGRADE . ' first.', 'no_columns');
    }

    $sub = trim((string)($identity['sub'] ?? ''));
    if ($sub === '') {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'userinfo had no account id');
        }

        return $fail('Zerexa did not send an account id.', 'no_sub');
    }

    /*
     * An explicit "verified: false" from the provider is always refused, even for an existing binding:
     * Zerexa is the identity provider here, and this is the one signal it can give us about the address.
     * A missing field is treated as trusted (documented in admin/zerexa-login.php, to be confirmed).
     */
    if (($identity['email_verified'] ?? null) === false) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'unverified e-mail, sub=' . $sub);
        }

        return $fail('Zerexa reports that this e-mail address is not verified, so it cannot be used to sign in or link an account.', 'email_unverified');
    }

    /* An existing binding is the stable identity; e-mail changes at Zerexa do not affect it. */
    $user = zerexa_login_user_by_sub($sub);
    if ($user !== null) {
        $status = (string)($user['status'] ?? '');
        if ($status === 'pending') {
            if (function_exists('log_action')) {
                log_action('zerexa_login_failed', 'user', (int)$user['id'], 'unconfirmed account tried to sign in with Zerexa');
            }

            return $fail('This account has not confirmed its e-mail address yet. Confirm it, or sign in with the usual method first.', 'pending');
        }
        if (!in_array($status, ['active', 'suspended'], true)) {
            if (function_exists('log_action')) {
                log_action('zerexa_login_failed', 'user', (int)$user['id'], 'account status ' . $status . ' cannot sign in with Zerexa');
            }

            return $fail('This account cannot sign in at the moment.', 'status');
        }

        return ['ok' => true, 'error' => '', 'user' => $user, 'created' => false, 'reason' => ''];
    }

    $email    = trim((string)($identity['email'] ?? ''));
    $emailOk  = $email !== '' && (function_exists('valid_email_addr')
        ? valid_email_addr($email)
        : filter_var($email, FILTER_VALIDATE_EMAIL) !== false);
    if (!$emailOk) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', null, 'no usable e-mail, sub=' . $sub);
        }

        return $fail('Zerexa did not return a usable e-mail address, so no local account can be linked or created.', 'email_missing');
    }

    /* Same verified e-mail already here: bind and sign in instead of creating a second account. */
    $byMail = db_one('SELECT * FROM users WHERE email_lower = ? LIMIT 1', [$email]);
    if ($byMail !== null) {
        $status = (string)($byMail['status'] ?? '');
        if ($status === 'suspended') {
            if (function_exists('log_action')) {
                log_action('zerexa_login_failed', 'user', (int)$byMail['id'], 'e-mail belongs to a suspended account');
            }

            return $fail('That e-mail address belongs to a suspended account and cannot be used to sign in.', 'target_suspended');
        }
        if ($status === 'pending') {
            if (function_exists('log_action')) {
                log_action('zerexa_login_failed', 'user', (int)$byMail['id'], 'e-mail belongs to an unconfirmed account');
            }

            return $fail('That e-mail address belongs to an account that has not confirmed its e-mail yet. Sign in with the usual method and confirm the address first.', 'pending');
        }

        $bind = zerexa_login_bind((int)$byMail['id'], $identity);
        if (empty($bind['ok'])) {
            if (function_exists('log_action')) {
                log_action('zerexa_login_failed', 'user', (int)$byMail['id'], 'e-mail match but link failed: ' . $bind['error']);
            }

            return $fail('That e-mail matches an existing account, but linking it failed: ' . $bind['error'], 'bind_failed');
        }

        $fresh = db_one('SELECT * FROM users WHERE id = ?', [(int)$byMail['id']]);
        if ($fresh === null) {
            return $fail('The existing account could not be read back.', 'readback');
        }

        return ['ok' => true, 'error' => '', 'user' => $fresh, 'created' => false, 'reason' => 'linked_by_email'];
    }

    /* No local account yet: this is a new registration. */
    if (!zerexa_login_allow_signup()) {
        if (function_exists('log_action')) {
            log_action('zerexa_signup_blocked', 'user', null, 'sign-up switched off for ' . $sub . ' ' . $email);
        }

        return $fail('Registration through Zerexa is not open right now. Sign in with an existing method first, then link Zerexa under Linked accounts.', 'signup_disabled');
    }

    if (function_exists('maintenance_active') && maintenance_active()) {
        if (function_exists('log_action')) {
            log_action('zerexa_signup_blocked', 'user', null, 'maintenance mode for ' . $sub . ' ' . $email);
        }

        return $fail('The registry is under maintenance and no new account is created right now. Existing accounts can still sign in.', 'maintenance');
    }

    if (function_exists('setting_bool') && !setting_bool('user_registration_open', true)) {
        if (function_exists('log_action')) {
            log_action('zerexa_signup_blocked', 'user', null, 'registration closed for ' . $sub . ' ' . $email);
        }

        return $fail('New accounts are not being accepted at the moment. Sign in with an existing method first, then link Zerexa under Linked accounts.', 'registration_closed');
    }

    /* Invitation codes are deliberately not required here, matching the GitHub, Cloudflare, NodeLoc and
     * vc.ci OAuth paths. The restriction (and the remaining OAuth gates) are stated in admin/zerexa-login.php. */
    $username = zerexa_login_username((string)($identity['name'] ?? ''), $email);
    $language = function_exists('lang') ? lang() : 'en';
    $hasPasswordCol = function_exists('users_has_password_column') && users_has_password_column();

    try {
        if ($hasPasswordCol) {
            db_query(
                'INSERT INTO users (username, username_lower, email, email_lower, password_hash, has_password,
                    zerexa_id, zerexa_email, zerexa_linked_at, status,
                    verify_token, verify_expires, verify_sent_at, language, created_at, created_ip)
                 VALUES (?, ?, ?, ?, ?, 0, ?, ?, NOW(), \'active\',
                    NULL, NULL, NULL, ?, NOW(), ?)',
                [
                    $username, strtolower($username), $email, strtolower($email),
                    password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    $sub, $email, $language, function_exists('client_ip') ? client_ip() : null,
                ]
            );
        } else {
            db_query(
                'INSERT INTO users (username, username_lower, email, email_lower, password_hash,
                    zerexa_id, zerexa_email, zerexa_linked_at, status,
                    verify_token, verify_expires, verify_sent_at, language, created_at, created_ip)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), \'active\',
                    NULL, NULL, NULL, ?, NOW(), ?)',
                [
                    $username, strtolower($username), $email, strtolower($email),
                    password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    $sub, $email, $language, function_exists('client_ip') ? client_ip() : null,
                ]
            );
        }
    } catch (Throwable $e) {
        if (function_exists('log_action')) {
            log_action('zerexa_signup_failed', 'user', null, $sub . ' ' . $email . ' ' . $e->getMessage());
        }

        return $fail('The account could not be created (the e-mail may have just been registered). Please try signing in again.', 'create_failed');
    }

    $id = (int)db()->lastInsertId();
    if (function_exists('log_action')) {
        log_action('zerexa_linked', 'user', $id, $sub . ' ' . $email);
        log_action('user_created_zerexa', 'user', $id, $username . ' ' . $email);
    }

    $fresh = db_one('SELECT * FROM users WHERE id = ?', [$id]);

    if ($fresh === null) {
        if (function_exists('log_action')) {
            log_action('zerexa_login_failed', 'user', $id, 'created account could not be read back');
        }

        return $fail('The account was created but cannot be read back.', 'readback');
    }

    return ['ok' => true, 'error' => '', 'user' => $fresh, 'created' => true, 'reason' => 'created'];
}

/** Sign a local user row in (same session key the rest of the site uses). */
function zerexa_login_sign_in(array $user): void
{
    if (function_exists('fd_start_session')) {
        fd_start_session();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $sessionKey = defined('FD_USER_SESSION') ? FD_USER_SESSION : 'fd_user_id';
    $_SESSION[$sessionKey] = (int)$user['id'];
    unset($GLOBALS['FD_CURRENT_USER']);
    $ip = function_exists('client_ip') ? client_ip() : '';
    $language = function_exists('lang') ? lang() : 'en';
    try {
        db_query(
            'UPDATE users SET last_login_at = NOW(), last_login_ip = ?, language = ? WHERE id = ?',
            [$ip, $language, (int)$user['id']]
        );
    } catch (Throwable $e) {
        /* a missing column must not block the sign-in */
    }
    if (function_exists('log_action')) {
        log_action('user_signed_in', 'user', (int)$user['id'], (string)($user['username'] ?? '') . ' via Zerexa from ' . $ip);
    }
}

/* ----------------------------------------------------------------- probe */

/**
 * Admin check: open {issuer}/oauth/authorize with a fake PKCE pair and see whether Zerexa accepts the
 * client_id / redirect_uri. 200 (consent or login HTML) and 302 (redirect to the login page) mean the
 * client is known; a 400 with invalid_client / invalid_redirect_uri means the registration is missing
 * or the URI differs. The URL contains no secret.
 *
 * @return array{ok:bool,status:int,location:string,error_code:string,error:string}
 */
function zerexa_login_probe_authorize(): array
{
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $params = [
        'response_type'         => 'code',
        'client_id'             => zerexa_login_client_id(),
        'redirect_uri'          => zerexa_login_redirect_uri(),
        'scope'                 => zerexa_login_scopes(),
        'state'                 => bin2hex(random_bytes(8)),
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];
    $url = zerexa_login_authorize_url() . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    $response = zerexa_login_http(
        'GET',
        $url,
        ['Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8'],
        null,
        10
    );

    $status = (int)$response['status'];
    $raw    = (string)($response['raw'] ?? '');
    $data   = is_array($response['data'] ?? null) ? $response['data'] : [];
    $code   = zerexa_login_error_code($response);
    $detail = '';

    if ($data !== []) {
        $detail = trim((string)($data['error_description'] ?? $data['message'] ?? $data['error'] ?? ''));
    }
    if ($detail === '' && $raw !== '') {
        $text = (string)preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $raw);
        $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($text)));
        if ($text !== '') {
            $detail = function_exists('mb_substr') ? mb_substr($text, 0, 300) : substr($text, 0, 300);
        }
    }
    if ($code === '' && $raw !== '') {
        $lower = strtolower($raw);
        foreach (['invalid_client', 'invalid_redirect_uri', 'invalid_scope', 'invalid_request', 'unauthorized_client'] as $known) {
            if (str_contains($lower, $known)) {
                $code = $known;
                break;
            }
        }
    }

    if ($status === 200 || $status === 302) {
        if ($code !== '' && in_array($code, ['invalid_client', 'invalid_redirect_uri', 'invalid_scope', 'invalid_request', 'unauthorized_client'], true)) {
            return [
                'ok' => false, 'status' => $status, 'location' => (string)$response['location'],
                'error_code' => $code, 'error' => $detail !== '' ? $detail : $code,
            ];
        }

        return [
            'ok' => true, 'status' => $status, 'location' => (string)$response['location'],
            'error_code' => '', 'error' => '',
        ];
    }

    $error = $detail !== '' ? $detail : (string)($response['error'] ?? 'HTTP ' . $status);
    if ($status === 0) {
        $error = 'Network error: ' . $error;
    }

    return [
        'ok' => false, 'status' => $status, 'location' => (string)$response['location'],
        'error_code' => $code, 'error' => $error,
    ];
}
