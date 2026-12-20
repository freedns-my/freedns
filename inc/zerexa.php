<?php
declare(strict_types=1);

/**
 * freedns.my - Zerexa Domains (nic.fj.kg) partner integration.
 *
 * Zerexa is both the registrar and the DNS host for the names it hands to its partners:
 *
 *   register   POST /api/{partnerId}/register      {email, subdomain, domain, nameservers, whoisPrivacy}
 *   lookup     GET  /api/{partnerId}/domain        ?email=&fqdn=
 *   nameservers POST /api/{partnerId}/update       {email, fqdn, nameservers[]}
 *   records    GET/POST /api/{partnerId}/dns/records
 *   delete     POST /api/{partnerId}/delete        {email, fqdn}
 *
 * The partner API is server-to-server only: the Bearer token lives in the settings table and is never
 * printed, logged or committed.  Every call names the owner by the e-mail Zerexa knows for the name; that
 * address is frozen in domains.provider_email at registration time, so a later change of the holder's
 * FreeDNS e-mail does not lock the registry out of the name.
 *
 * fj.kg is limited to one registration per FreeDNS account, for the lifetime of the account.  The limit
 * is enforced with the zerexa_once_grants table (UNIQUE user_id + zone), written in the same transaction
 * that reserves the local row.  Deleting or rejecting the name, or changing the e-mail, never clears it.
 * Every other Zerexa suffix is unlimited and does not consume the ordinary FreeDNS quota or renewal.
 *
 * Zerexa DNS records use a different shape from the local records table:
 *   MX   content = exchange, priority = preference
 *   SRV  content = "weight port target", priority = priority
 *   CAA  content = '0 issue "ca.example"'
 * The conversion lives in zerexa_local_to_remote_record() / zerexa_remote_to_local_record().
 */

const ZEREXA_DEFAULT_BASE = 'https://nic.fj.kg';
const ZEREXA_DEFAULT_PARTNER = 'freednsmy';
const ZEREXA_NS1 = 'ns1.dns.zerexa.net';
const ZEREXA_NS2 = 'ns2.dns.zerexa.net';

function zerexa_text(string $zh, string $en): string
{
    return (function_exists('is_zh') && is_zh()) ? $zh : $en;
}

/* ------------------------------------------------------------------ config */

function zerexa_setting(string $key, string $default = ''): string
{
    $value = trim((string)setting('zerexa_' . $key, ''));
    if ($value === '' && function_exists('config')) {
        $fallback = config('zerexa_' . $key, '');
        if (is_scalar($fallback)) {
            $value = trim((string)$fallback);
        }
    }

    return $value !== '' ? $value : $default;
}

/** Base URL of the Zerexa site, without a trailing slash. */
function zerexa_api_base(): string
{
    return rtrim(zerexa_setting('api_base', ZEREXA_DEFAULT_BASE), '/');
}

function zerexa_partner_id(): string
{
    $id = strtolower(zerexa_setting('partner_id', ZEREXA_DEFAULT_PARTNER));
    $id = preg_replace('/[^a-z0-9-]/', '', $id) ?? '';

    return $id !== '' ? $id : ZEREXA_DEFAULT_PARTNER;
}

function zerexa_token(): string
{
    return trim((string)setting('zerexa_token', '')) !== ''
        ? trim((string)setting('zerexa_token', ''))
        : trim((string)config('zerexa_token', ''));
}

function zerexa_configured(): bool
{
    return zerexa_token() !== '';
}

/** Switched on and given a token. Without the token no Zerexa suffix is offered at all. */
function zerexa_enabled(): bool
{
    return setting_bool('zerexa_enabled', false) && zerexa_configured();
}

/**
 * May Zerexa suffixes be offered for new registrations?
 *
 * This is deliberately separate from zerexa_enabled(): the partner API, record publishing and existing
 * names keep working while public signup is paused.  The default is closed: enabling the API connection
 * must not silently reopen registrations.  The per-zone is_open flag still applies on top of this gate.
 */
function zerexa_registration_enabled(): bool
{
    return zerexa_enabled() && setting_bool('zerexa_registration_open', false);
}

/** The public reason shown when the registration gate is closed. */
function zerexa_registration_paused_message(): string
{
    return zerexa_text(
        'Zerexa 域名注册暂时暂停，已提交的申请会保留；恢复时间请留意站点公告。',
        'Zerexa domain registration is paused for now. Existing requests are kept; watch the site announcements for reopening.'
    );
}

function zerexa_default_nameservers(): array
{
    return [ZEREXA_NS1, ZEREXA_NS2];
}

/** Suffixes on which a FreeDNS account may register only one name in its lifetime. */
function zerexa_once_zones(): array
{
    $raw = trim((string)setting('zerexa_once_zones', 'fj.kg'));
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($raw)) ?: [] as $one) {
        $one = trim($one, " \t\n\r.");
        if ($one !== '') {
            $out[$one] = true;
        }
    }

    return array_map('strval', array_keys($out));
}

function zerexa_root_is_once(string $zoneName): bool
{
    return in_array(strtolower(trim($zoneName)), zerexa_once_zones(), true);
}

function zerexa_root_limit(string $zoneName): int
{
    return zerexa_root_is_once($zoneName) ? 1 : 0;
}

/** Small helper line shown under a suffix picker when a Zerexa root is selected. */
function zerexa_zone_ui_note(string $zoneName): string
{
    $zoneName = strtolower(trim($zoneName));
    if ($zoneName === '' || !zerexa_is_zone($zoneName)) {
        return '';
    }
    if (zerexa_root_is_once($zoneName)) {
        return zerexa_text(
            $zoneName . ' 每个账号终身限 1 个 · 其它 Zerexa 后缀不限量',
            $zoneName . ': one per account for life · other Zerexa suffixes are unlimited'
        );
    }

    return zerexa_text(
        'Zerexa Domains 提供 · 不占 FreeDNS 名额 · 永久有效',
        'Zerexa Domains · does not use the FreeDNS allowance · never expires'
    );
}

function zerexa_zones_provider_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM zones LIKE 'provider'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * SQL fragment that keeps Zerexa names out of a FreeDNS count (quota, daily/hourly limits).
 * Empty on installations that predate the provider column.
 */
function zerexa_zone_exclusion_sql(string $column = 'zone'): string
{
    if (!zerexa_zones_provider_ready()) {
        return '';
    }
    $column = preg_replace('/[^a-z_]/i', '', $column) ?: 'zone';

    return " AND " . $column . " NOT IN (SELECT name FROM zones WHERE provider = 'zerexa')";
}

function zerexa_provider_email_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM domains LIKE 'provider_email'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

function zerexa_claims_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'zerexa_once_grants'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** The e-mail Zerexa knows this name by. */
function zerexa_owner_email(array $domain): string
{
    $email = trim((string)($domain['provider_email'] ?? ''));
    if ($email === '') {
        $email = trim((string)($domain['registrant_email'] ?? ''));
    }

    return strtolower($email);
}

/** Is this suffix a Zerexa one? Never throws when the provider layer is unavailable. */
function zerexa_is_zone(string $zoneName): bool
{
    if (!function_exists('publish_provider')) {
        return false;
    }
    try {
        return publish_provider($zoneName) === 'zerexa';
    } catch (Throwable $e) {
        return false;
    }
}

function zerexa_zone_ready(string $zoneName): bool
{
    return zerexa_enabled() && zerexa_is_zone($zoneName);
}

/* -------------------------------------------------------------- HTTP / API */

/**
 * One HTTP call to Zerexa.  Returns ok/status/data/error/code; never logs the token.
 *
 * @return array{ok: bool, status: int, data: mixed, error: string, code: string}
 */
function zerexa_http(string $method, string $path, array $query = [], ?array $body = null, bool $auth = true, int $attempt = 1): array
{
    $method = strtoupper($method);
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        $url = $path;
    } else {
        $url = zerexa_api_base() . '/' . ltrim($path, '/');
    }
    if ($query !== []) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    $headers = [
        'Accept: application/json',
        'User-Agent: freedns.my-registry/1.0 (+https://freedns.my)',
    ];
    if ($auth) {
        $token = zerexa_token();
        if ($token === '') {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Zerexa partner API token is not configured.', 'code' => 'NO_TOKEN'];
        }
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $payload = null;
    if ($body !== null) {
        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }

    $status = 0;
    $raw    = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $out    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($out === false) {
            if ($method === 'GET' && $attempt < 2) {
                usleep(700000);

                return zerexa_http($method, $path, $query, $body, $auth, $attempt + 1);
            }

            return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'Network: ' . $curlErr, 'code' => 'NETWORK'];
        }
        $raw = (string)$out;
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $payload ?? '',
            'timeout'       => 30,
            'ignore_errors' => true,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            if ($method === 'GET' && $attempt < 2) {
                usleep(700000);

                return zerexa_http($method, $path, $query, $body, $auth, $attempt + 1);
            }

            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not reach ' . zerexa_api_base(), 'code' => 'NETWORK'];
        }
        $raw = (string)$out;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int)$m[1];
            }
        }
    }

    $data = json_decode($raw, true);
    $code = '';
    $error = '';
    if (is_array($data)) {
        $code = trim((string)($data['code'] ?? ($data['error_code'] ?? '')));
        $rawError = $data['error'] ?? ($data['message'] ?? ($data['error_description'] ?? ''));
        if (is_array($rawError)) {
            $rawError = $rawError['message'] ?? json_encode($rawError, JSON_UNESCAPED_UNICODE);
        }
        $error = trim((string)$rawError);
    }

    if ($status >= 200 && $status < 300) {
        if (is_array($data) && array_key_exists('success', $data) && $data['success'] === false) {
            if ($error === '') {
                $error = 'Zerexa refused the request' . ($code !== '' ? ' (' . $code . ')' : '') . '.';
            }

            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $error, 'code' => $code];
        }

        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'code' => ''];
    }

    /* Reads are safe to repeat: one more attempt covers a transient 429/5xx from the gateway. */
    if ($method === 'GET' && $attempt < 2 && ($status === 429 || $status >= 500)) {
        usleep(700000);

        return zerexa_http($method, $path, $query, $body, $auth, $attempt + 1);
    }

    if ($error === '') {
        $error = 'HTTP ' . $status;
    }
    if ($code !== '' && stripos($error, $code) === false) {
        $error = $code . ': ' . $error;
    }

    return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $error, 'code' => $code];
}

/** A partner endpoint (/api/{partnerId}/...), authenticated with the frozen Bearer token. */
function zerexa_partner_request(string $method, string $endpoint, array $query = [], ?array $body = null): array
{
    if (!zerexa_configured()) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Zerexa partner API is not configured.', 'code' => 'NO_TOKEN'];
    }

    return zerexa_http($method, '/api/' . rawurlencode(zerexa_partner_id()) . $endpoint, $query, $body, true);
}

/** The public suffix list and DNS settings; no token needed. */
function zerexa_public_domains(): array
{
    $r = zerexa_http('GET', '/api/domains', [], null, false);
    if (!$r['ok'] || !is_array($r['data'])) {
        return ['ok' => false, 'error' => (string)$r['error'], 'domains' => [], 'third_party' => [], 'settings' => [], 'hosted_dns' => [], 'raw' => []];
    }
    $d = $r['data'];
    $domains = [];
    foreach ((array)($d['domains'] ?? []) as $one) {
        $one = strtolower(trim((string)$one));
        if ($one !== '') {
            $domains[] = $one;
        }
    }
    $third = [];
    foreach ((array)($d['thirdPartyDomains'] ?? []) as $one) {
        $one = strtolower(trim((string)$one));
        if ($one !== '') {
            $third[] = $one;
        }
    }

    return [
        'ok'          => true,
        'error'       => '',
        'domains'     => array_values(array_unique($domains)),
        'third_party' => array_values(array_unique($third)),
        'settings'    => is_array($d['domainSettings'] ?? null) ? $d['domainSettings'] : [],
        'hosted_dns'  => is_array($d['hostedDns'] ?? null) ? $d['hostedDns'] : [],
        'default'     => (string)($d['defaultDomain'] ?? ''),
        'raw'         => $d,
    ];
}

/** Every root Zerexa advertises, with the metadata the back office shows. */
function zerexa_available_roots(): array
{
    $pub = zerexa_public_domains();
    if (empty($pub['ok'])) {
        return $pub + ['roots' => []];
    }
    $settings = (array)$pub['settings'];
    $third = array_fill_keys((array)$pub['third_party'], true);
    $seen = [];
    $roots = [];
    $all = array_values(array_unique(array_merge((array)$pub['domains'], (array)$pub['third_party'])));
    foreach ($all as $root) {
        if (isset($seen[$root])) {
            continue;
        }
        $seen[$root] = true;
        $meta = is_array($settings[$root] ?? null) ? $settings[$root] : [];
        $roots[] = [
            'root'        => $root,
            'network'     => (string)($meta['network'] ?? ''),
            'mode'        => (string)($meta['mode'] ?? ''),
            'has_dot'     => str_contains($root, '.'),
            'handshake'   => strtolower((string)($meta['network'] ?? '')) === 'handshake',
            'third_party' => isset($third[$root]),
            'unit_amount' => (int)($meta['unitAmount'] ?? 0),
        ];
    }

    return [
        'ok'          => true,
        'error'       => '',
        'roots'       => $roots,
        'domains'     => (array)$pub['domains'],
        'third_party' => (array)$pub['third_party'],
        'hosted_dns'  => (array)$pub['hosted_dns'],
        'raw'         => (array)$pub['raw'],
    ];
}

/** Public availability probe; used before reserving the local row. */
function zerexa_name_available(string $zoneName, string $fqdn): array
{
    $zone  = strtolower(rtrim(trim($zoneName), '.'));
    $fqdn  = strtolower(rtrim(trim($fqdn), '.'));
    $label = '';
    if ($zone !== '' && str_ends_with($fqdn, '.' . $zone)) {
        $label = substr($fqdn, 0, -(strlen($zone) + 1));
    }
    if ($label === '' || str_contains($label, '.')) {
        return ['ok' => false, 'available' => null, 'reason' => 'the name is not a single label under this suffix', 'checked' => ''];
    }

    $r = zerexa_http('GET', '/api/check-subdomain', ['subdomain' => $label, 'domain' => $zone], null, false);
    if (!$r['ok'] || !is_array($r['data'])) {
        return ['ok' => false, 'available' => null, 'reason' => (string)$r['error'], 'checked' => ''];
    }
    $available = !empty($r['data']['available']) && $r['data']['available'] !== 'false';
    if ($available) {
        return ['ok' => true, 'available' => true, 'reason' => '', 'checked' => 'zerexa'];
    }

    return ['ok' => true, 'available' => false, 'reason' => 'the name is already registered or reserved with Zerexa', 'checked' => 'zerexa'];
}

/** Partner quota / account pre-check for one e-mail and suffix. */
function zerexa_partner_quota(string $email, string $domain): array
{
    $r = zerexa_partner_request('GET', '/quota', ['email' => $email, 'domain' => $domain]);
    if (!$r['ok'] || !is_array($r['data'])) {
        return ['ok' => false, 'error' => (string)$r['error'], 'code' => (string)$r['code'], 'status' => (int)$r['status'], 'data' => []];
    }

    return ['ok' => true, 'error' => '', 'code' => '', 'status' => (int)$r['status'], 'data' => $r['data']];
}

/** Read one of the partner's names; 404 means "not registered (yet)", not a transport failure. */
function zerexa_get_domain(string $email, string $fqdn): array
{
    $r = zerexa_partner_request('GET', '/domain', ['email' => $email, 'fqdn' => $fqdn]);
    if (!empty($r['ok']) && is_array($r['data'])) {
        $domain = $r['data']['domain'] ?? $r['data'];

        return ['ok' => true, 'found' => true, 'domain' => is_array($domain) ? $domain : [], 'error' => '', 'status' => (int)$r['status']];
    }
    if ((int)$r['status'] === 404 || strtoupper((string)$r['code']) === 'DOMAIN_NOT_FOUND') {
        return ['ok' => true, 'found' => false, 'domain' => [], 'error' => '', 'status' => 404];
    }

    return ['ok' => false, 'found' => false, 'domain' => [], 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code']];
}

/** Register one name through the partner channel. */
function zerexa_register(string $email, string $subdomain, string $domain, array $nameservers = [], bool $whoisPrivacy = true): array
{
    $email = strtolower(trim($email));
    $subdomain = strtolower(trim($subdomain));
    $domain = strtolower(trim($domain));
    $ns = [];
    foreach ($nameservers as $one) {
        $one = strtolower(rtrim(trim((string)$one), '.'));
        if ($one !== '') {
            $ns[] = $one;
        }
    }
    if ($ns === []) {
        $ns = zerexa_default_nameservers();
    }
    if ($email === '' || $subdomain === '' || $domain === '') {
        return ['ok' => false, 'error' => 'email, subdomain and domain are required', 'status' => 0, 'code' => '', 'conflict' => false, 'fqdn' => ''];
    }

    $r = zerexa_partner_request('POST', '/register', [], [
        'email'        => $email,
        'subdomain'    => $subdomain,
        'domain'       => $domain,
        'nameservers'  => array_values($ns),
        'whoisPrivacy' => $whoisPrivacy,
    ]);
    if (!empty($r['ok']) && is_array($r['data'])) {
        $fqdn = (string)($r['data']['fqdn'] ?? ($subdomain . '.' . $domain));
        $already = !empty($r['data']['alreadyRegistered'])
            || strtolower((string)($r['data']['status'] ?? '')) === 'alreadyregistered';

        return ['ok' => true, 'error' => '', 'status' => (int)$r['status'], 'code' => '', 'conflict' => false, 'fqdn' => $fqdn, 'already' => $already, 'data' => $r['data']];
    }

    $code = strtoupper((string)$r['code']);
    $error = (string)$r['error'];
    $conflict = (int)$r['status'] === 409
        || in_array($code, ['DOMAIN_TAKEN', 'DOMAIN_ALREADY_EXISTS', 'ALREADY_REGISTERED', 'SUBDOMAIN_TAKEN', 'NAME_TAKEN', 'ALREADY_EXISTS'], true)
        || preg_match('/\b(already\s+registered|already\s+exists|already\s+taken|name\s+taken)\b/i', $error) === 1;

    return ['ok' => false, 'error' => $error, 'status' => (int)$r['status'], 'code' => $code, 'conflict' => $conflict, 'fqdn' => '', 'data' => $r['data'] ?? null];
}

/** Change the name servers of a name (switch to custom DNS or back to Zerexa DNS). */
function zerexa_update_nameservers(string $email, string $fqdn, array $nameservers, ?bool $whoisPrivacy = null): array
{
    $ns = [];
    foreach ($nameservers as $one) {
        $one = strtolower(rtrim(trim((string)$one), '.'));
        if ($one !== '') {
            $ns[] = $one;
        }
    }
    if (count($ns) < 2) {
        return ['ok' => false, 'error' => 'At least two name servers are required.', 'status' => 0, 'code' => 'INVALID_NAMESERVERS'];
    }
    $body = ['email' => strtolower(trim($email)), 'fqdn' => strtolower(trim($fqdn)), 'nameservers' => array_values(array_unique($ns))];
    if ($whoisPrivacy !== null) {
        $body['whoisPrivacy'] = $whoisPrivacy;
    }
    $r = zerexa_partner_request('POST', '/update', [], $body);

    return ['ok' => !empty($r['ok']), 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code'], 'data' => $r['data'] ?? []];
}

function zerexa_set_whois_privacy(string $email, string $fqdn, bool $enabled): array
{
    $r = zerexa_partner_request('POST', '/whois-privacy', [], [
        'email'   => strtolower(trim($email)),
        'fqdn'    => strtolower(trim($fqdn)),
        'enabled' => $enabled,
    ]);

    return ['ok' => !empty($r['ok']), 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code'], 'data' => $r['data'] ?? []];
}

/** Delete the name at Zerexa.  A name that is already gone counts as deleted. */
function zerexa_delete_domain(string $email, string $fqdn): array
{
    $r = zerexa_partner_request('POST', '/delete', [], ['email' => strtolower(trim($email)), 'fqdn' => strtolower(trim($fqdn))]);
    if (!empty($r['ok'])) {
        return ['ok' => true, 'error' => '', 'status' => (int)$r['status'], 'code' => '', 'missing' => false];
    }
    if ((int)$r['status'] === 404 || strtoupper((string)$r['code']) === 'DOMAIN_NOT_FOUND') {
        return ['ok' => true, 'error' => '', 'status' => 404, 'code' => 'DOMAIN_NOT_FOUND', 'missing' => true];
    }

    return ['ok' => false, 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code'], 'missing' => false];
}

/** The records Zerexa holds for one name. */
function zerexa_dns_records(string $email, string $fqdn): array
{
    $r = zerexa_partner_request('GET', '/dns/records', ['email' => strtolower(trim($email)), 'fqdn' => strtolower(trim($fqdn))]);
    if (!empty($r['ok']) && is_array($r['data'])) {
        $records = $r['data']['records'] ?? [];

        return ['ok' => true, 'error' => '', 'status' => (int)$r['status'], 'code' => '', 'records' => is_array($records) ? array_values($records) : [], 'data' => $r['data']];
    }

    return ['ok' => false, 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code'], 'records' => [], 'data' => $r['data'] ?? []];
}

/** Create, update or delete one DNS record at Zerexa. */
function zerexa_dns_action(string $email, string $fqdn, string $action, string $id = '', ?array $record = null): array
{
    $body = [
        'email'  => strtolower(trim($email)),
        'fqdn'   => strtolower(trim($fqdn)),
        'action' => strtolower(trim($action)),
    ];
    if ($id !== '') {
        $body['id'] = $id;
    }
    if ($record !== null) {
        $body['record'] = $record;
    }
    $r = zerexa_partner_request('POST', '/dns/records', [], $body);

    return ['ok' => !empty($r['ok']), 'error' => (string)$r['error'], 'status' => (int)$r['status'], 'code' => (string)$r['code'], 'data' => $r['data'] ?? []];
}

/* ------------------------------------------------- record conversion / limits */

/** The record types this partner works with.  Zerexa also accepts more, but the partner contract lists these. */
function zerexa_allowed_record_types(): array
{
    return ['A', 'AAAA', 'CNAME', 'TXT', 'MX', 'CAA', 'SRV'];
}

/** TTL in the range the Zerexa DNS API accepts; 1 means "Auto" locally. */
function zerexa_ttl(int $ttl): int
{
    if ($ttl <= 1) {
        $ttl = function_exists('default_ttl') ? (int)default_ttl() : 600;
    }

    return max(60, min(86400, $ttl));
}

/** Canonical spelling used only when comparing a wanted record with a remote one. */
function zerexa_canonical_value(string $type, string $value): string
{
    $type  = strtoupper(trim($type));
    $value = trim($value);
    if ($type === 'TXT') {
        if (strlen($value) >= 2 && $value[0] === '"' && $value[strlen($value) - 1] === '"') {
            $value = substr($value, 1, -1);
        }

        return $value;
    }
    if ($type === 'CAA') {
        if (preg_match('/^(\d{1,3})\s+(\S+)\s+(.+)$/', $value, $m) === 1) {
            return (int)$m[1] . ' ' . strtolower($m[2]) . ' ' . strtolower(trim((string)$m[3], " \t\"'"));
        }

        return strtolower(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
    if (function_exists('normalize_record_value')) {
        return normalize_record_value($type, $value);
    }
    if ($type === 'CNAME') {
        return rtrim(strtolower($value), '.');
    }

    return $value;
}

function zerexa_record_sig(string $sub, string $type, string $value): string
{
    $sub = strtolower(trim($sub));
    if ($sub === '@') {
        $sub = '';
    }

    return $sub . '|' . strtoupper(trim($type)) . '|' . zerexa_canonical_value($type, $value);
}

/** Turn one local record row into the payload Zerexa expects. */
function zerexa_local_to_remote_record(string $domainName, string $sub, string $type, string $value, int $ttl): array
{
    $domain = strtolower(rtrim(trim($domainName), '.'));
    $sub    = normalize_record_sub($sub, $domainName);
    $type   = strtoupper(trim($type));
    $value  = trim($value);
    $name   = $sub === '' ? '@' : (str_ends_with($sub, '.' . $domain) ? $sub : $sub . '.' . $domain);
    $out    = [
        'name'     => $name,
        'type'     => $type,
        'content'  => $value,
        'ttl'      => zerexa_ttl($ttl),
        'priority' => 0,
    ];

    switch ($type) {
        case 'MX':
            if (preg_match('/^(\d{1,5})\s+(.+)$/', $value, $m) === 1) {
                $out['priority'] = (int)$m[1];
                $out['content']  = trim((string)$m[2]);
            } else {
                $out['priority'] = 10;
                $out['content']  = $value;
            }
            break;
        case 'SRV':
            if (preg_match('/^(\d{1,5})\s+(\d{1,5})\s+(\d{1,5})\s+(\S+)$/', $value, $m) === 1) {
                $out['priority'] = (int)$m[1];
                $out['content']  = (int)$m[2] . ' ' . (int)$m[3] . ' ' . $m[4];
            } else {
                $out['priority'] = 0;
                $out['content']  = $value;
            }
            break;
        case 'CAA':
            $out['priority'] = 0;
            $out['content']  = $value;
            break;
    }

    return $out;
}

/** Active names under one suffix, used to keep nested names apart when reconciling records. */
function zerexa_zone_active_domains(string $zoneName): array
{
    static $cache = [];
    $zone = strtolower(rtrim(trim($zoneName), '.'));
    if (isset($cache[$zone])) {
        return $cache[$zone];
    }
    try {
        $rows = db_all("SELECT LOWER(name) AS n FROM domains WHERE zone = ? AND status = 'active'", [$zone]);
        $cache[$zone] = array_values(array_unique(array_map(static fn(array $r): string => (string)$r['n'], $rows)));
    } catch (Throwable $e) {
        $cache[$zone] = [];
    }

    return $cache[$zone];
}

/**
 * Relative owner name of a remote record, or null when it belongs to another registered name.
 * Zerexa returns full names; a record for another name under the same suffix must be left alone.
 */
function zerexa_remote_sub_for_domain(string $remoteName, string $domainName, string $zoneName): ?string
{
    $domain = strtolower(rtrim(trim($domainName), '.'));
    $zone   = strtolower(rtrim(trim($zoneName), '.'));
    $name   = strtolower(rtrim(trim($remoteName), '.'));
    if ($domain === '') {
        return null;
    }
    if ($name === '' || $name === '@') {
        $owner = $domain;
    } elseif ($name === $domain || str_ends_with($name, '.' . $domain)) {
        $owner = $name;
    } elseif ($zone !== '' && str_ends_with($name, '.' . $zone)) {
        $owner = $name;   // a full name under another registered domain in the same suffix
    } else {
        $owner = $name . '.' . $domain;   // relative host name, as the API also accepts
    }

    $names = zerexa_zone_active_domains($zoneName);
    if (!in_array($domain, $names, true)) {
        $names[] = $domain;
    }
    $best = '';
    foreach ($names as $dn) {
        if ($dn === '') {
            continue;
        }
        if ($owner === $dn || str_ends_with($owner, '.' . $dn)) {
            if (strlen($dn) > strlen($best)) {
                $best = $dn;
            }
        }
    }
    if ($best !== $domain) {
        return null;
    }
    if ($owner === $domain) {
        return '';
    }

    return substr($owner, 0, -(strlen($domain) + 1));
}

/** Convert one remote Zerexa record into the local (sub, type, value) shape; null when it is not ours. */
function zerexa_remote_to_local_record(array $remote, string $domainName, string $zoneName): ?array
{
    $type  = strtoupper(trim((string)($remote['type'] ?? '')));
    $value = trim((string)($remote['content'] ?? ''));
    if ($type === '' || $value === '' || in_array($type, ['NS', 'SOA'], true)) {
        return null;
    }
    $sub = zerexa_remote_sub_for_domain((string)($remote['name'] ?? ''), $domainName, $zoneName);
    if ($sub === null) {
        return null;
    }

    $priority = (int)($remote['priority'] ?? 0);
    switch ($type) {
        case 'MX':
            $value = $priority . ' ' . $value;
            break;
        case 'SRV':
            // The API returns content="weight port target" and priority separately.  Only a value
            // that already carries three numeric fields (priority weight port target) is kept as is.
            if (preg_match('/^\d+\s+\d+\s+\d+\s+\S+$/', $value) !== 1) {
                $value = $priority . ' ' . $value;
            }
            break;
        case 'CAA':
            // content already carries 'flag tag "value"'
            break;
    }
    if (function_exists('normalize_record_value')) {
        $value = normalize_record_value($type, $value);
    }

    return [
        'sub'   => $sub,
        'type'  => $type,
        'value' => $value,
        'ttl'   => zerexa_ttl((int)($remote['ttl'] ?? 600)),
        'id'    => (string)($remote['id'] ?? ''),
        'raw'   => $remote,
    ];
}

/* ------------------------------------------------------------- registration */

function zerexa_mark_registered(array $domainRow, string $email): void
{
    $id = (int)($domainRow['id'] ?? 0);
    if ($id <= 0) {
        return;
    }
    $label = trim((string)($domainRow['label'] ?? ''));
    if ($label === '') {
        $label = 'zerexa';
    }
    $ref = substr($label, 0, 64);
    if (zerexa_provider_email_ready()) {
        db_query(
            "UPDATE domains
                SET provider_ref = ?, provider_owned = 1,
                    provider_email = COALESCE(NULLIF(provider_email, ''), ?), updated_at = NOW()
              WHERE id = ?",
            [$ref, strtolower(trim($email)), $id]
        );
    } else {
        db_query('UPDATE domains SET provider_ref = ?, provider_owned = 1, updated_at = NOW() WHERE id = ?', [$ref, $id]);
    }
}

/**
 * Make Zerexa hold exactly the records in $records for one name.
 *
 * Idempotent: first it asks whether the name is already registered (a retry after a timeout must never
 * re-register or treat its own allocation as a conflict), then reads the remote record set, deletes
 * everything that is not wanted, creates what is missing, and verifies the result.  No local mapping
 * table is used; the remote API is the source of truth.
 *
 * @return array{ok: bool, error: string, created: int, updated: int, deleted: int, rows: array, log: array}
 */
function zerexa_sync_domain(int $domainId, string $name, string $zoneName, array $records, bool $proxied): array
{
    $result = ['ok' => false, 'error' => '', 'created' => 0, 'updated' => 0, 'deleted' => 0, 'rows' => [], 'log' => []];
    $log = [];
    $name = strtolower(rtrim(trim($name), '.'));
    $zoneName = strtolower(rtrim(trim($zoneName), '.'));
    $finish = static function (array $result) use (&$log): array {
        $result['log'] = $log;

        return $result;
    };

    if (!zerexa_enabled()) {
        return $finish(array_merge($result, ['error' => 'Zerexa publishing is switched off or has no API token (admin → Zerexa domains).']));
    }
    if ($name === '' || $zoneName === '') {
        return $finish(array_merge($result, ['error' => 'Empty name or suffix.']));
    }
    $domain = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
    if ($domain === null) {
        return $finish(array_merge($result, ['error' => 'Unknown domain.']));
    }
    if (!in_array((string)($domain['status'] ?? ''), ['pending', 'active'], true)) {
        return $finish(array_merge($result, ['error' => 'This name is not in a publishable state.']));
    }
    if ((int)($domain['delegated'] ?? 0) === 1) {
        $log[] = 'delegated to custom name servers; records are not managed here';

        return $finish(array_merge($result, ['ok' => true]));
    }
    $email = zerexa_owner_email($domain);
    if ($email === '' || !function_exists('valid_email_addr') || !valid_email_addr($email)) {
        return $finish(array_merge($result, ['error' => 'No usable Zerexa owner e-mail is stored for this name.']));
    }
    $label = trim((string)($domain['label'] ?? ''));
    if ($label === '' && str_ends_with($name, '.' . $zoneName)) {
        $label = substr($name, 0, -(strlen($zoneName) + 1));
    }
    if ($label === '' || str_contains($label, '.')) {
        return $finish(array_merge($result, ['error' => 'Zerexa needs a single-label name under the suffix.']));
    }

    // ---- 1. make sure the name exists upstream ------------------------------------------------
    // Once this registry has recorded provider_ref/provider_owned, the name is ours: skip the lookup
    // on every record edit.  Retries of a half-finished registration enter this branch too, which
    // keeps them idempotent without paying for another round trip.
    $marker = trim((string)($domain['provider_ref'] ?? '')) !== '' || (int)($domain['provider_owned'] ?? 0) === 1;
    $freshRegistration = false;
    if (!$marker) {
        $get = zerexa_get_domain($email, $name);
        if (empty($get['ok'])) {
            return $finish(array_merge($result, ['error' => 'Zerexa lookup failed: ' . (string)($get['error'] ?? 'unknown error')]));
        }
        if (empty($get['found'])) {
            $reg = zerexa_register($email, $label, $zoneName, zerexa_default_nameservers(), true);
            if (empty($reg['ok'])) {
                // A concurrent retry or an earlier timed-out request may have created it.  Ask again before
                // declaring a conflict; only a name that still is not ours is a conflict worth rejecting.
                $again = zerexa_get_domain($email, $name);
                if (!empty($again['ok']) && !empty($again['found'])) {
                    $log[] = 'registration reported ' . (string)$reg['error'] . ', but the name now exists under this e-mail; adopting it';
                } else {
                    $msg = (string)($reg['error'] ?? 'Zerexa refused the registration');
                    if (!empty($reg['conflict'])) {
                        $msg = 'Zerexa says the name is already registered or taken: ' . $msg;
                    }
                    return $finish(array_merge($result, ['error' => $msg]));
                }
            } else {
                $freshRegistration = empty($reg['already']);
                $log[] = $freshRegistration
                    ? 'registered ' . $name . ' at Zerexa'
                    : 'name already existed at Zerexa for this e-mail; adopting it';
            }
        } else {
            $log[] = 'already registered at Zerexa';
        }
    } else {
        $log[] = 'already registered (provider_ref present); lookup skipped';
    }
    zerexa_mark_registered($domain, $email);

    // ---- 2. what the registry wants -----------------------------------------------------------
    $allowed = zerexa_allowed_record_types();
    $want = [];
    $wantSigs = [];
    foreach ($records as $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $type  = strtoupper(trim((string)($rec['type'] ?? '')));
        $value = trim((string)($rec['value'] ?? ''));
        if ($type === '' || $value === '') {
            continue;
        }
        if (!in_array($type, $allowed, true)) {
            return $finish(array_merge($result, ['error' => 'Zerexa does not support ' . $type . ' records.']));
        }
        $sub = normalize_record_sub((string)($rec['sub'] ?? ''), $name);
        $sig = zerexa_record_sig($sub, $type, $value);
        if (isset($wantSigs[$sig])) {
            continue;
        }
        $wantSigs[$sig] = true;
        $want[$sig] = [
            'sub'     => $sub,
            'type'    => $type,
            'value'   => $value,
            'payload' => zerexa_local_to_remote_record($name, $sub, $type, $value, (int)($rec['ttl'] ?? 600)),
        ];
    }
    if (count($want) > 200) {
        return $finish(array_merge($result, ['error' => 'Zerexa allows at most 200 records for one name (got ' . count($want) . ').']));
    }

    // ---- 3. what Zerexa already has ------------------------------------------------------------
    // A freshly registered name has no records yet; skipping the read saves a round trip on the
    // common "new name" path.  If anything looks uncertain, read the authoritative list.
    $lastRemoteRaw = [];
    if ($freshRegistration) {
        $log[] = 'new registration; remote record list starts empty';
    } else {
        $list = zerexa_dns_records($email, $name);
        if (empty($list['ok'])) {
            $msg = (string)($list['error'] ?? 'could not read the records');
            if (str_contains(strtoupper((string)($list['code'] ?? '')), 'CUSTOM_NAMESERVERS')
                || stripos($msg, 'CUSTOM_NAMESERVERS') !== false) {
                $msg = 'The name does not use Zerexa DNS right now (custom name servers are active). Switch it back to Zerexa DNS before editing records.';
            }
            return $finish(array_merge($result, ['error' => $msg]));
        }
        $lastRemoteRaw = $list['records'];
    }

    $remote = [];
    foreach ($lastRemoteRaw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $norm = zerexa_remote_to_local_record($row, $name, $zoneName);
        if ($norm === null) {
            continue;
        }
        $norm['sig'] = zerexa_record_sig($norm['sub'], $norm['type'], $norm['value']);
        $remote[] = $norm;
    }

    // Keep one remote row per wanted signature; duplicates and stale rows are removed.
    $kept = [];
    $extras = [];
    foreach ($remote as $row) {
        $sig = (string)$row['sig'];
        if (isset($want[$sig]) && !isset($kept[$sig])) {
            $kept[$sig] = $row;
        } else {
            $extras[] = $row;
        }
    }

    // ---- 4. remove stale records first (CNAME conflicts, changed addresses) --------------------
    foreach ($extras as $row) {
        $id = (string)($row['id'] ?? '');
        if ($id === '') {
            return $finish(array_merge($result, ['error' => 'Zerexa returned a record without an id; cannot remove ' . $row['type'] . ' ' . $row['value'] . '.']));
        }
        $lastRemoteRaw = null;
        $del = zerexa_dns_action($email, $name, 'delete', $id);
        if (empty($del['ok'])) {
            if ((int)($del['status'] ?? 0) === 404) {
                $result['deleted']++;
                continue;
            }
            return $finish(array_merge($result, ['error' => 'Removing ' . $row['type'] . ' ' . $row['value'] . ' failed: ' . (string)($del['error'] ?? 'unknown')]));
        }
        if (isset($del['data']['records']) && is_array($del['data']['records'])) {
            $lastRemoteRaw = $del['data']['records'];
        }
        $result['deleted']++;
        $log[] = 'deleted ' . $row['type'] . ' ' . $row['value'];
        usleep(50000);
    }

    // ---- 5. create what is missing -------------------------------------------------------------
    foreach ($want as $sig => $item) {
        if (isset($kept[$sig])) {
            continue;
        }
        $lastRemoteRaw = null;
        $created = zerexa_dns_action($email, $name, 'create', '', (array)$item['payload']);
        if (empty($created['ok'])) {
            return $finish(array_merge($result, ['error' => 'Creating ' . $item['type'] . ' ' . $item['value'] . ' failed: ' . (string)($created['error'] ?? 'unknown')]));
        }
        if (isset($created['data']['records']) && is_array($created['data']['records'])) {
            $lastRemoteRaw = $created['data']['records'];
        }
        $result['created']++;
        $log[] = 'created ' . $item['type'] . ' ' . $item['value'];
        usleep(50000);
    }

    // ---- 6. verify the remote set now contains everything we want ------------------------------
    // ---- 6. verify the remote set now contains everything we want ------------------------------
    // Zerexa DNS is eventually consistent: a read immediately after the last write can still be one
    // record behind.  Re-read after a short pause rather than failing a write that actually landed.
    $verifyRows = is_array($lastRemoteRaw) ? $lastRemoteRaw : null;
    $verifyError = '';
    $missing = [];
    for ($try = 0; $try < 3; $try++) {
        if ($verifyRows === null) {
            $verify = zerexa_dns_records($email, $name);
            if (empty($verify['ok'])) {
                $verifyError = (string)($verify['error'] ?? 'unknown');
                break;
            }
            $verifyRows = $verify['records'];
        }
        $have = [];
        foreach ($verifyRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $norm = zerexa_remote_to_local_record($row, $name, $zoneName);
            if ($norm === null) {
                continue;
            }
            $have[zerexa_record_sig($norm['sub'], $norm['type'], $norm['value'])] = true;
        }
        $missing = [];
        foreach ($want as $sig => $item) {
            if (!isset($have[$sig])) {
                $missing[$sig] = $item;
            }
        }
        if ($missing === []) {
            break;
        }
        if ($try < 2) {
            usleep(1200000);
            $verifyRows = null;
        }
    }
    if ($verifyRows === null) {
        $log[] = 'could not verify the record set after writing: ' . $verifyError;
    } elseif ($missing !== []) {
        $first = reset($missing);
        return $finish(array_merge($result, ['error' => 'Zerexa accepted the request but ' . $first['type'] . ' ' . $first['value'] . ' is not present after ' . count($want) . ' record(s) were read back.']));
    } else {
        $log[] = 'verified ' . count($want) . ' record(s) at Zerexa';
    }

    return $finish(array_merge($result, ['ok' => true]));
}

/**
 * Remove a name (or only its records) from Zerexa.
 *
 * $releaseName = true  -> partner /delete (domain deletion and rejected applications).
 * $releaseName = false -> remove the records but keep the registration (suspension / account ban).
 *
 * @return array{ok: bool, error: string, deleted: int}
 */
function zerexa_remove_domain(int $domainId, string $zoneName, bool $releaseName = false): array
{
    $out = ['ok' => false, 'error' => '', 'deleted' => 0];
    $domain = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
    if ($domain === null) {
        return ['ok' => true, 'error' => '', 'deleted' => 0];
    }
    $name = strtolower(rtrim(trim((string)($domain['name'] ?? '')), '.'));
    $email = zerexa_owner_email($domain);
    $marker = (int)($domain['provider_owned'] ?? 0) === 1 || trim((string)($domain['provider_ref'] ?? '')) !== '';

    if (!zerexa_enabled() || !zerexa_configured()) {
        if ($releaseName && $marker) {
            return ['ok' => false, 'error' => 'Zerexa is switched off or has no API token; the name cannot be deleted upstream right now.'];
        }

        return ['ok' => true, 'error' => '', 'deleted' => 0];
    }
    if ($name === '' || $email === '') {
        return ['ok' => false, 'error' => 'No Zerexa owner e-mail is stored for this name; cannot remove it upstream.'];
    }

    if ($releaseName) {
        if (!$marker) {
            $get = zerexa_get_domain($email, $name);
            if (empty($get['ok'])) {
                return ['ok' => false, 'error' => 'Could not check the name at Zerexa: ' . (string)($get['error'] ?? 'unknown')];
            }
            if (empty($get['found'])) {
                return ['ok' => true, 'error' => '', 'deleted' => 0];
            }
        }
        $del = zerexa_delete_domain($email, $name);
        if (empty($del['ok'])) {
            return ['ok' => false, 'error' => 'Zerexa refused the deletion: ' . (string)($del['error'] ?? 'unknown')];
        }
        log_action('zerexa_domain_released', 'domain', $domainId, $name . ' removed at Zerexa' . (!empty($del['missing']) ? ' (already gone)' : ''));

        return ['ok' => true, 'error' => '', 'deleted' => 1];
    }

    // Only the records: keep the registration.
    if ((int)($domain['delegated'] ?? 0) === 1) {
        return ['ok' => true, 'error' => '', 'deleted' => 0];
    }
    $list = zerexa_dns_records($email, $name);
    if (empty($list['ok'])) {
        $msg = strtoupper((string)($list['code'] ?? ''));
        if ((int)($list['status'] ?? 0) === 404 || str_contains($msg, 'CUSTOM_NAMESERVERS')) {
            return ['ok' => true, 'error' => '', 'deleted' => 0];
        }

        return ['ok' => false, 'error' => 'Could not read records before removal: ' . (string)($list['error'] ?? 'unknown')];
    }
    foreach ($list['records'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $type = strtoupper((string)($row['type'] ?? ''));
        if (in_array($type, ['NS', 'SOA'], true)) {
            continue;
        }
        if (zerexa_remote_sub_for_domain((string)($row['name'] ?? ''), $name, (string)$domain['zone']) === null) {
            continue;
        }
        $id = (string)($row['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $del = zerexa_dns_action($email, $name, 'delete', $id);
        if (empty($del['ok']) && (int)($del['status'] ?? 0) !== 404) {
            return ['ok' => false, 'error' => 'Removing a record failed: ' . (string)($del['error'] ?? 'unknown')];
        }
        $out['deleted']++;
    }
    $out['ok'] = true;

    return $out;
}

/** Used by the request form's pre-check. */
function zerexa_name_records(string $zoneName, string $fqdn): array
{
    $probe = zerexa_name_available($zoneName, $fqdn);
    if (empty($probe['ok'])) {
        return ['ok' => false, 'error' => (string)$probe['reason'], 'records' => [], 'taken' => false];
    }

    return ['ok' => true, 'error' => '', 'records' => [], 'taken' => $probe['available'] === false];
}

/** Reconcile every active Zerexa name (same contract as dnshe_reconcile_all). */
function zerexa_reconcile_all(): array
{
    $summary = ['ok' => true, 'checked' => 0, 'changed' => 0, 'failed' => 0, 'errors' => []];
    if (!zerexa_enabled()) {
        return $summary;
    }
    try {
        $rows = db_all("SELECT d.* FROM domains d JOIN zones z ON z.name = d.zone
                        WHERE z.provider = 'zerexa' AND d.status = 'active' ORDER BY d.id");
    } catch (Throwable $e) {
        $summary['ok'] = false;
        $summary['errors'][] = $e->getMessage();

        return $summary;
    }
    foreach ($rows as $domain) {
        if ((int)($domain['delegated'] ?? 0) === 1) {
            continue;
        }
        $summary['checked']++;
        $name = (string)$domain['name'];
        try {
            $records = domain_records((int)$domain['id']);
            $res = zerexa_sync_domain((int)$domain['id'], $name, (string)$domain['zone'], publish_records_of($records), !empty($domain['proxied']));
            if (!empty($res['ok'])) {
                if ((int)$res['created'] + (int)$res['deleted'] > 0) {
                    $summary['changed']++;
                }
            } else {
                $summary['failed']++;
                $summary['errors'][] = $name . ': ' . (string)$res['error'];
            }
        } catch (Throwable $e) {
            $summary['failed']++;
            $summary['errors'][] = $name . ': ' . $e->getMessage();
        }
    }
    if ($summary['failed'] > 0) {
        $summary['ok'] = false;
    }

    return $summary;
}

/* ---------------------------------------------------------- NS delegation */

/** Custom name servers: the partner /update endpoint is authoritative. */
function zerexa_ns_apply(array $domain, string $nameservers): array
{
    $domainId = (int)($domain['id'] ?? 0);
    $name = (string)($domain['name'] ?? '');
    $zone = (string)($domain['zone'] ?? '');
    $email = zerexa_owner_email($domain);
    if ($domainId <= 0 || $email === '') {
        return ['ok' => false, 'error' => 'No Zerexa owner e-mail is stored for this name.'];
    }
    $ns = [];
    foreach (preg_split('/[\s,;]+/', $nameservers) ?: [] as $one) {
        $one = strtolower(rtrim(trim($one), '.'));
        if ($one !== '') {
            $ns[] = $one;
        }
    }
    if (count($ns) < 2) {
        return ['ok' => false, 'error' => 'At least two name servers are required.'];
    }
    $res = zerexa_update_nameservers($email, $name, $ns);
    if (empty($res['ok'])) {
        $msg = (string)($res['error'] ?? 'Zerexa refused the name servers');
        if (str_contains(strtoupper((string)($res['code'] ?? '')), 'INVALID_NAMESERVERS') || stripos($msg, 'resolve') !== false) {
            $msg = 'Zerexa requires every name server to resolve to A or AAAA records: ' . $msg;
        }

        return ['ok' => false, 'error' => $msg];
    }
    db_query('UPDATE domains SET delegated = 1, nameservers = ?, glue = NULL, updated_at = NOW() WHERE id = ?', [$nameservers, $domainId]);
    publish_forget_mapping($domainId);
    log_action('ns_delegated', 'domain', $domainId, $name . ' -> ' . implode(', ', $ns) . ' (Zerexa)');

    return ['ok' => true, 'error' => '', 'created' => 0, 'updated' => 0, 'deleted' => 0];
}

/** Switch the name back to Zerexa's own name servers, without touching local records. */
function zerexa_ns_reset(array $domain): array
{
    $domainId = (int)($domain['id'] ?? 0);
    $name = (string)($domain['name'] ?? '');
    $email = zerexa_owner_email($domain);
    if ($domainId <= 0 || $email === '') {
        return ['ok' => false, 'error' => 'No Zerexa owner e-mail is stored for this name.'];
    }
    $res = zerexa_update_nameservers($email, $name, zerexa_default_nameservers());
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string)($res['error'] ?? 'Zerexa refused to restore its name servers')];
    }
    db_query('UPDATE domains SET delegated = 0, nameservers = NULL, glue = NULL, updated_at = NOW() WHERE id = ?', [$domainId]);
    publish_forget_mapping($domainId);
    log_action('ns_delegation_removed', 'domain', $domainId, $name . ' answers through Zerexa DNS again');

    return ['ok' => true, 'error' => ''];
}

/** Back to Zerexa DNS, then put the locally stored record set back in place. */
function zerexa_ns_clear(array $domain): array
{
    $domainId = (int)($domain['id'] ?? 0);
    $name = (string)($domain['name'] ?? '');
    $zone = (string)($domain['zone'] ?? '');
    $reset = zerexa_ns_reset($domain);
    if (empty($reset['ok'])) {
        return $reset;
    }

    // Re-publish the records the holder already has in the console.  A short retry covers the
    // moment between Zerexa accepting the new name servers and its DNS API seeing them.
    $records = domain_records($domainId);
    $last = '';
    for ($try = 0; $try < 3; $try++) {
        $sync = zerexa_sync_domain($domainId, $name, $zone, publish_records_of($records), false);
        if (!empty($sync['ok'])) {
            return ['ok' => true, 'error' => ''];
        }
        $last = (string)($sync['error'] ?? 'unknown error');
        if (strpos($last, 'CUSTOM_NAMESERVERS') === false && stripos($last, 'custom name servers') === false) {
            break;
        }
        usleep(700000);
    }

    return ['ok' => false, 'error' => 'Delegation was removed, but the records could not be republished: ' . $last];
}

/* -------------------------------------------------------------- fj.kg once */

function zerexa_once_limit_message(string $zoneName): string
{
    return zerexa_text(
        '每个账号只能注册一次 ' . $zoneName . '（无论之后是否删除或被拒，名额都不会恢复）。',
        'Each account may register ' . $zoneName . ' only once; the slot is not restored after deletion or rejection.'
    );
}

/**
 * The lifetime-limit check for one account and suffix.  Checks both the immutable ledger and any
 * historical domain rows, so rows created before the ledger existed are covered too.
 *
 * @return array<int, string>
 */
function zerexa_once_limit_errors(array $user, string $zoneName): array
{
    $zoneName = strtolower(trim($zoneName));
    if ($zoneName === '' || !zerexa_root_is_once($zoneName)) {
        return [];
    }
    $userId = (int)($user['id'] ?? 0);
    $email  = strtolower(trim((string)($user['email'] ?? '')));
    $used   = false;

    if (zerexa_claims_ready()) {
        if ($userId > 0) {
            $row = db_one('SELECT id FROM zerexa_once_grants WHERE user_id = ? AND zone = ? LIMIT 1', [$userId, $zoneName]);
            $used = $row !== null;
        }
        if (!$used && $email !== '') {
            $row = db_one('SELECT id FROM zerexa_once_grants WHERE LOWER(email) = ? AND zone = ? LIMIT 1', [$email, $zoneName]);
            $used = $row !== null;
        }
    }
    if (!$used && $email !== '') {
        $count = (int)db_value(
            'SELECT COUNT(*) FROM domains WHERE LOWER(registrant_email) = LOWER(?) AND zone = ?',
            [$email, $zoneName],
            0
        );
        $used = $count > 0;
    }

    return $used ? [zerexa_once_limit_message($zoneName)] : [];
}

/**
 * Write the lifetime claim.  Must be called inside instant_reserve()'s transaction, after the local
 * rows are written.  Returns ok=false when the account already used its slot.
 *
 * @return array{ok: bool, error: string}
 */
function zerexa_once_claim(array $user, string $zoneName, string $fqdn, string $label, int $domainId = 0): array
{
    $zoneName = strtolower(trim($zoneName));
    if ($zoneName === '' || !zerexa_root_is_once($zoneName)) {
        return ['ok' => true, 'error' => ''];
    }
    if (!zerexa_claims_ready()) {
        return ['ok' => false, 'error' => zerexa_text(
            '数据库缺少 zerexa_once_grants 表，请先导入 upgrade-zerexa.sql。',
            'The zerexa_once_grants table is missing: import upgrade-zerexa.sql first.'
        )];
    }
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0) {
        return ['ok' => false, 'error' => zerexa_once_limit_message($zoneName)];
    }
    try {
        db_query(
            'INSERT INTO zerexa_once_grants (user_id, zone, email, label, fqdn, domain_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$userId, $zoneName, strtolower(trim((string)($user['email'] ?? ''))), substr($label, 0, 63), $fqdn, $domainId > 0 ? $domainId : null]
        );
    } catch (PDOException $e) {
        $dup = (int)($e->errorInfo[1] ?? 0) === 1062 || stripos($e->getMessage(), 'Duplicate entry') !== false;
        if ($dup) {
            return ['ok' => false, 'error' => zerexa_once_limit_message($zoneName)];
        }

        return ['ok' => false, 'error' => zerexa_text('保存一次性名额记录失败，请稍后重试。', 'The lifetime slot could not be recorded; try again later.')];
    }

    return ['ok' => true, 'error' => ''];
}

function zerexa_once_claim_count(): int
{
    if (!zerexa_claims_ready()) {
        return 0;
    }
    try {
        return (int)db_value('SELECT COUNT(*) FROM zerexa_once_grants', [], 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/* ------------------------------------------------------------- admin helpers */

/** Admin connection test: public suffix list + partner quota for one address. */
function zerexa_check(string $email = ''): array
{
    if (!zerexa_configured()) {
        return ['ok' => false, 'error' => 'No Zerexa partner API token is saved.'];
    }
    $email = strtolower(trim($email));
    if ($email === '' || (function_exists('valid_email_addr') && !valid_email_addr($email))) {
        $email = trim((string)setting('contact_email', 'support@freedns.my'));
    }
    if ($email === '') {
        $email = 'support@freedns.my';
    }

    $pub = zerexa_public_domains();
    if (empty($pub['ok'])) {
        return ['ok' => false, 'error' => 'Could not read /api/domains: ' . (string)$pub['error']];
    }
    $quota = zerexa_partner_quota($email, 'fj.kg');
    if (empty($quota['ok'])) {
        $code = strtoupper((string)($quota['code'] ?? ''));
        $msg = (string)($quota['error'] ?? 'unknown error');
        if ((int)($quota['status'] ?? 0) === 401 || $code === 'NOXC_UNAUTHORIZED') {
            $msg = 'The partner token was rejected (' . $msg . '). Check the token in Zerexa admin for partner ' . zerexa_partner_id() . '.';
        } elseif ($code === 'PARTNER_NOT_FOUND') {
            $msg = 'Partner "' . zerexa_partner_id() . '" does not exist at Zerexa.';
        }

        return ['ok' => false, 'error' => $msg, 'domains' => count($pub['domains'])];
    }

    return [
        'ok'       => true,
        'error'    => '',
        'domains'  => count($pub['domains']),
        'partner'  => (string)($quota['data']['partner'] ?? zerexa_partner_id()),
        'email'    => $email,
        'can'      => !empty($quota['data']['canRegister']),
        'account'  => (string)($quota['data']['accountStatus'] ?? ''),
        'quota'    => is_array($quota['data']['quota'] ?? null) ? $quota['data']['quota'] : [],
        'base'     => zerexa_api_base(),
    ];
}

/** Import selected Zerexa suffixes as zones.  Existing zones owned by another provider are never hijacked. */
function zerexa_import_roots(array $roots): array
{
    $out = ['ok' => true, 'imported' => 0, 'updated' => 0, 'skipped' => [], 'errors' => []];
    $avail = zerexa_available_roots();
    if (empty($avail['ok'])) {
        return ['ok' => false, 'imported' => 0, 'updated' => 0, 'skipped' => [], 'errors' => ['Could not read the Zerexa suffix list: ' . (string)$avail['error']]];
    }
    $known = [];
    foreach ($avail['roots'] as $row) {
        $known[(string)$row['root']] = $row;
    }
    $pick = [];
    foreach ($roots as $one) {
        $one = strtolower(trim((string)$one, " \t\n\r."));
        if ($one !== '' && isset($known[$one])) {
            $pick[$one] = true;
        }
    }
    if ($pick === []) {
        return ['ok' => false, 'imported' => 0, 'updated' => 0, 'skipped' => [], 'errors' => ['No valid Zerexa suffix was selected.']];
    }

    $once = zerexa_once_zones();
    $ordered = array_map('strval', array_keys($pick));
    usort($ordered, static function (string $a, string $b) use ($once): int {
        $fa = in_array($a, $once, true) ? 0 : 1;
        $fb = in_array($b, $once, true) ? 0 : 1;
        if ($fa !== $fb) {
            return $fa <=> $fb;
        }

        return strnatcasecmp($a, $b);
    });

    $nextSort = 100;
    $openForSignup = zerexa_registration_enabled() ? 1 : 0;
    try {
        $maxSort = (int)db_value("SELECT COALESCE(MAX(sort_order), 0) FROM zones WHERE provider = 'zerexa'", [], 0);
        $nextSort = max(100, $maxSort + 1);
    } catch (Throwable $e) {
        $nextSort = 100;
    }

    foreach ($ordered as $root) {
        $limit = in_array($root, $once, true) ? 1 : 0;
        $existing = zone_by_name($root);
        try {
            if ($existing !== null) {
                $prov = strtolower(trim((string)($existing['provider'] ?? '')));
                if ($prov !== '' && $prov !== 'zerexa') {
                    $out['skipped'][] = $root . ' (already configured with provider ' . $prov . ')';
                    continue;
                }
                if ($prov !== 'zerexa') {
                    $out['skipped'][] = $root . ' (zone already exists without a provider)';
                    continue;
                }
                db_query(
                    "UPDATE zones SET allow_subdomains = 1, allow_ns = 1, max_domains_per_email = ?, updated_at = NOW() WHERE id = ?",
                    [$limit, (int)$existing['id']]
                );
                $out['updated']++;
                continue;
            }

            $title = 'Zerexa Domains';
            $desc  = 'Names provided through Zerexa Domains (nic.fj.kg).';
            $descZh = '由 Zerexa Domains（nic.fj.kg）提供的免费域名。';
            db_query(
                "INSERT INTO zones (name, title, title_zh, description, description_zh, provider,
                    is_open, allow_subdomains, allow_ns, max_domains_per_email, sort_order, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'zerexa', ?, 1, 1, ?, ?, NOW(), NOW())",
                [$root, $title, $title, $desc, $descZh, $openForSignup, $limit, $nextSort++]
            );
            $out['imported']++;
            log_action('zerexa_zone_imported', 'zone', (int)db()->lastInsertId(), $root . ' (limit ' . $limit . ')');
        } catch (Throwable $e) {
            $out['errors'][] = $root . ': ' . $e->getMessage();
            $out['ok'] = false;
        }
    }
    if (function_exists('zone_refresh')) {
        zone_refresh();
    }

    return $out;
}

/** Current Zerexa zones, by name. */
function zerexa_zones(): array
{
    try {
        return db_all("SELECT * FROM zones WHERE provider = 'zerexa' ORDER BY sort_order ASC, name ASC");
    } catch (Throwable $e) {
        return [];
    }
}
