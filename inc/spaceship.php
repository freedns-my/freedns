<?php
declare(strict_types=1);

/**
 * freedns.my - publishing through Spaceship (spaceship.dev).
 *
 * Verified against the live API (2026-11):
 *   auth     X-Api-Key / X-Api-Secret headers, no encoding
 *   list     GET /api/v1/dns/records/{zone}?take=500&skip=0
 *            take and skip are MANDATORY (422 "The take field is required." otherwise)
 *   save     PUT /api/v1/dns/records/{zone}
 *   delete   DELETE /api/v1/dns/records/{zone}
 *   record   {"name":"@","type":"A","address":"…","ttl":300}
 *            A/AAAA carry "address", CNAME carries "cname"; other types are sent as
 *            "value" first and retried with the type name as the key (see sp_payload()).
 *
 * IMPORTANT: Spaceship's "name" is relative to the zone ("@" for the apex, "www" for
 * www.example.com) - NOT the full host name. The API accepts a full name and stores it
 * literally, which serves it at "www.example.com.example.com". Older builds sent the full
 * name, so the zone can contain such legacy rows; sp_api_name()/sp_owner_fqdn() translate
 * both forms, and spaceship_sync_domain() replaces legacy rows with relative ones.
 *
 * Credentials are per suffix (zones.spaceship_key / zones.spaceship_secret), with an
 * optional global pair in the settings as a fallback, like DNSHE does.
 */

/** Do the two credential columns exist on zones? */
function spaceship_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $cols = db_all("SHOW COLUMNS FROM zones LIKE 'spaceship_%'");
        $have = [];
        foreach ($cols as $c) {
            $have[] = (string)$c['Field'];
        }
        $ready = in_array('spaceship_key', $have, true) && in_array('spaceship_secret', $have, true);
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

function spaceship_enabled(): bool
{
    return setting_bool('spaceship_enabled', false) && spaceship_columns_ready();
}

function spaceship_global_key(): string
{
    return trim((string)setting('spaceship_key', ''));
}

function spaceship_global_secret(): string
{
    return trim((string)setting('spaceship_secret', ''));
}

function spaceship_zone_key(string $zoneName): string
{
    if (!spaceship_columns_ready()) {
        return '';
    }
    $row = db_one('SELECT spaceship_key FROM zones WHERE name = ?', [$zoneName]);
    $key = $row === null ? '' : trim((string)($row['spaceship_key'] ?? ''));

    return $key !== '' ? $key : spaceship_global_key();
}

function spaceship_zone_secret(string $zoneName): string
{
    if (!spaceship_columns_ready()) {
        return '';
    }
    $row = db_one('SELECT spaceship_secret FROM zones WHERE name = ?', [$zoneName]);
    $sec = $row === null ? '' : trim((string)($row['spaceship_secret'] ?? ''));

    return $sec !== '' ? $sec : spaceship_global_secret();
}

function spaceship_zone_ready(string $zoneName): bool
{
    return spaceship_enabled()
        && spaceship_zone_key($zoneName) !== ''
        && spaceship_zone_secret($zoneName) !== '';
}

/**
 * The record name Spaceship's API expects: the part in front of the zone, or "@" for the apex.
 * Accepts either a full host name or a relative one.
 */
function sp_api_name(string $fqdn, string $zoneName): string
{
    $fqdn = strtolower(rtrim(trim($fqdn), '.'));
    $zone = strtolower(rtrim(trim($zoneName), '.'));
    if ($fqdn === '' || $fqdn === '@') {
        return '@';
    }
    if ($zone === '') {
        return $fqdn;
    }
    if ($fqdn === $zone) {
        return '@';
    }
    if (str_ends_with($fqdn, '.' . $zone)) {
        $label = substr($fqdn, 0, -(strlen($zone) + 1));

        return $label === '' ? '@' : $label;
    }

    return $fqdn;
}

/**
 * The full owner name a Spaceship record belongs to. Both a relative API name ("echo") and a
 * legacy full name ("echo.nl0.net") map to "echo.nl0.net"; "@" maps to the zone itself.
 */
function sp_owner_fqdn(string $apiName, string $zoneName): string
{
    $name = strtolower(rtrim(trim($apiName), '.'));
    $zone = strtolower(rtrim(trim($zoneName), '.'));
    if ($name === '' || $name === '@') {
        return $zone;
    }
    if ($zone === '' || $name === $zone || str_ends_with($name, '.' . $zone)) {
        return $name;
    }

    return $name . '.' . $zone;
}

/** Full owner of one of our record rows (which carry a "sub" relative to the domain name). */
function sp_record_fqdn(string $domainName, string $sub, string $zoneName): string
{
    $name = strtolower(rtrim(trim($domainName), '.'));
    $sub  = strtolower(trim($sub));
    $zone = strtolower(rtrim(trim($zoneName), '.'));
    if ($sub === '' || $sub === '@') {
        return $name;
    }
    if ($sub === $name || str_ends_with($sub, '.' . $name)) {
        return $sub;
    }
    $owner = $sub . '.' . $name;

    return $owner;
}

/** Comparison signature for one record: relative API name, type and (case-sensitive for TXT) value. */
function sp_record_sig(string $apiName, string $type, string $value): string
{
    $type = strtoupper(trim($type));
    $val  = trim($value);
    if ($type !== 'TXT') {
        $val = strtolower($val);
    }

    return strtolower(trim($apiName)) . '|' . $type . '|' . $val;
}

/** Active domain names of one suffix (cached per request); used to keep nested domains apart. */
function sp_zone_active_domains(string $zoneName): array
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
 * Does an owner name belong to this domain, and not to a nested registered domain?
 *
 * Without this, republishing bar.nl0.net would see the records of foo.bar.nl0.net as stale extras
 * under it and delete them. The deepest active domain suffix owns an owner name.
 */
function sp_owner_belongs_to(string $owner, string $domain, string $zoneName): bool
{
    $owner  = strtolower(rtrim(trim($owner), '.'));
    $domain = strtolower(rtrim(trim($domain), '.'));
    $names  = sp_zone_active_domains($zoneName);
    if (!in_array($domain, $names, true)) {
        $names[] = $domain;
    }
    $best = '';
    foreach ($names as $dn) {
        if ($dn === '' || $dn === '.') {
            continue;
        }
        if ($owner === $dn || str_ends_with($owner, '.' . $dn)) {
            if (strlen($dn) > strlen($best)) {
                $best = $dn;
            }
        }
    }

    return $best === $domain;
}

/** One request; returns ['ok'=>bool,'status'=>int,'data'=>mixed,'error'=>string]. */
function spaceship_request(string $method, string $path, array $query = [], ?array $body = null, string $zoneName = ''): array
{
    $key    = $zoneName !== '' ? spaceship_zone_key($zoneName) : spaceship_global_key();
    $secret = $zoneName !== '' ? spaceship_zone_secret($zoneName) : spaceship_global_secret();
    if ($key === '' || $secret === '') {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'No Spaceship credentials for this suffix.'];
    }

    $url = 'https://spaceship.dev' . $path;
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }

    $headers = [
        'X-Api-Key: ' . $key,
        'X-Api-Secret: ' . $secret,
        'Accept: application/json',
    ];
    $payload = null;
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $payload   = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not encode the request body.'];
        }
    }

    $status = 0;
    $raw    = '';
    $error  = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $out = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($out === false) {
            $error = 'curl: ' . curl_error($ch);
            $raw   = '';
        } else {
            $raw = (string)$out;
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $payload === null ? '' : $payload,
            'timeout'       => 30,
            'ignore_errors' => true,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            $error = 'Could not reach spaceship.dev';
        } else {
            $raw = (string)$out;
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $h) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                        $status = (int)$m[1];
                    }
                }
            }
        }
    }

    if ($error !== '') {
        return ['ok' => false, 'status' => $status, 'data' => null, 'error' => $error];
    }

    $data = json_decode($raw, true);
    $ok   = ($status >= 200 && $status < 300);
    if (!$ok) {
        $msg = '';
        if (is_array($data)) {
            if (isset($data['detail'])) {
                $msg = (string)$data['detail'];
            }
            if (isset($data['data']) && is_array($data['data'])) {
                foreach ($data['data'] as $d) {
                    if (is_array($d) && isset($d['details'])) {
                        $msg .= ($msg === '' ? '' : '; ') . (string)$d['details'];
                    }
                }
            }
        }
        if ($msg === '') {
            $msg = 'HTTP ' . $status;
        }
        return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $msg];
    }

    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
}

/** Turn one of our record rows into the Spaceship payload. */
function sp_payload(array $rec): array
{
    $type = strtoupper((string)($rec['type'] ?? 'A'));
    $name = (string)($rec['name'] ?? '@');
    $ttl  = (int)($rec['ttl'] ?? 300);
    /* Spaceship accepts TTLs from 60 to 3600 seconds. */
    if ($ttl < 60) {
        $ttl = 60;
    } elseif ($ttl > 3600) {
        $ttl = 3600;
    }
    $value = trim((string)($rec['value'] ?? ''));
    $out = ['name' => $name, 'type' => $type, 'ttl' => $ttl];

    /* Field names per type are taken from the working nl0/pvf implementations, not guessed:
     * A/AAAA -> address, CNAME -> cname, TXT -> value, MX -> exchange + preference,
     * NS -> nameserver, SRV -> service/protocol/priority/weight/port/target, CAA -> flag/tag/value. */
    switch ($type) {
        case 'A':
        case 'AAAA':
            $out['address'] = $value;
            break;
        case 'CNAME':
            $out['cname'] = $value;
            break;
        case 'TXT':
            $out['value'] = $value;
            break;
        case 'MX':
            if (preg_match('/^(\d+)\s+(.+)$/', $value, $m) === 1) {
                $out['preference'] = (int)$m[1];
                $out['exchange']   = trim($m[2]);
            } else {
                $out['preference'] = 10;
                $out['exchange']   = $value;
            }
            break;
        case 'NS':
            $out['nameserver'] = $value;
            break;
        case 'SRV':
            if (preg_match('/^(\d+)\s+(\d+)\s+(\d+)\s+(\S+)$/', $value, $m) === 1) {
                $out['priority'] = (int)$m[1];
                $out['weight']   = (int)$m[2];
                $out['port']     = (int)$m[3];
                $out['target']   = $m[4];
            } else {
                $out['target'] = $value;
            }
            break;
        case 'CAA':
            if (preg_match('/^(\d+)\s+(\S+)\s+"?(.*?)"?$/', $value, $m) === 1) {
                $out['flag']  = (int)$m[1];
                $out['tag']   = $m[2];
                $out['value'] = $m[3];
            } else {
                $out['tag']   = 'issue';
                $out['value'] = $value;
            }
            break;
        default:
            $out['value'] = $value;
    }

    return $out;
}
/**
 * Convert one Spaceship record back to our normal shape.
 *
 * "name" is the full owner name (e.g. echo.nl0.net), "api_name" is the raw name Spaceship uses
 * ("echo" for a correct record, or "echo.nl0.net" for legacy full-name records). The raw name is
 * kept so the sync can delete legacy rows with the exact name Spaceship stored.
 */
function sp_normalize(array $r, string $zoneName = ''): array
{
    $type = strtoupper((string)($r['type'] ?? 'A'));

    switch ($type) {
        case 'A':
        case 'AAAA':
            $val = (string)($r['address'] ?? '');
            break;
        case 'CNAME':
            $val = (string)($r['cname'] ?? '');
            break;
        case 'MX':
            $val = (int)($r['preference'] ?? 10) . ' ' . (string)($r['exchange'] ?? '');
            break;
        case 'NS':
            $val = (string)($r['nameserver'] ?? '');
            break;
        case 'SRV':
            $val = (int)($r['priority'] ?? 0) . ' ' . (int)($r['weight'] ?? 0) . ' '
                 . (int)($r['port'] ?? 0) . ' ' . (string)($r['target'] ?? '');
            break;
        case 'CAA':
            $val = (int)($r['flag'] ?? 0) . ' ' . (string)($r['tag'] ?? 'issue')
                 . ' "' . (string)($r['value'] ?? '') . '"';
            break;
        default:
            $val = (string)($r['value'] ?? '');
    }

    $rawName = strtolower(rtrim(trim((string)($r['name'] ?? '@')), '.'));
    if ($rawName === '') {
        $rawName = '@';
    }

    return [
        'name'     => $zoneName !== '' ? sp_owner_fqdn($rawName, $zoneName) : $rawName,
        'api_name' => $rawName,
        'type'     => $type,
        'value'    => trim($val),
        'ttl'      => (int)($r['ttl'] ?? 300),
    ];
}
/** All records of a zone (paginated: take is mandatory and capped at 500). */
function spaceship_list_records(string $zoneName): array
{
    $all  = [];
    $skip = 0;
    for ($page = 0; $page < 20; $page++) {
        $r = spaceship_request('GET', '/api/v1/dns/records/' . rawurlencode($zoneName),
            ['take' => 500, 'skip' => $skip], null, $zoneName);
        if (!$r['ok']) {
            return ['ok' => false, 'records' => [], 'error' => (string)$r['error']];
        }
        $items = [];
        if (isset($r['data']['items']) && is_array($r['data']['items'])) {
            $items = $r['data']['items'];
        }
        foreach ($items as $it) {
            if (is_array($it)) {
                $all[] = sp_normalize($it, $zoneName);
            }
        }
        $total = isset($r['data']['total']) ? (int)$r['data']['total'] : count($all);
        $skip += count($items);
        if ($items === [] || $skip >= $total) {
            break;
        }
    }

    return ['ok' => true, 'records' => $all, 'error' => ''];
}

/** PUT a set of records; tries {"items":[…]}, falls back to a bare array. */
function spaceship_put_records(string $zoneName, array $payloads): array
{
    if ($payloads === []) {
        return ['ok' => true, 'error' => ''];
    }
    $path = '/api/v1/dns/records/' . rawurlencode($zoneName);

    /* The API requires a "force" flag. Try the normal conflict-checked call first, then force=true,
     * and keep the bare array as a fallback for older builds. */
    $try  = [
        ['force' => false, 'items' => array_values($payloads)],
        ['force' => true, 'items' => array_values($payloads)],
        array_values($payloads),
    ];
    $last = '';
    foreach ($try as $body) {
        $r = spaceship_request('PUT', $path, [], $body, $zoneName);
        if ($r['ok']) {
            return ['ok' => true, 'error' => ''];
        }
        $last = (string)$r['error'];
        if ((int)$r['status'] !== 422 && (int)$r['status'] !== 400) {
            break;
        }
    }

    return ['ok' => false, 'error' => $last];
}
/** DELETE a set of records; same dual-shape attempt. */
function spaceship_delete_records(string $zoneName, array $payloads): array
{
    if ($payloads === []) {
        return ['ok' => true, 'error' => ''];
    }
    $path = '/api/v1/dns/records/' . rawurlencode($zoneName);

    /* The API's documented body is {"force":true,"items":[…]}; keep the older shapes as fallbacks. */
    $try  = [
        ['force' => true, 'items' => array_values($payloads)],
        array_values($payloads),
        ['items' => array_values($payloads)],
    ];
    $last = '';
    foreach ($try as $body) {
        $r = spaceship_request('DELETE', $path, [], $body, $zoneName);
        if ($r['ok']) {
            return ['ok' => true, 'error' => ''];
        }
        $last = (string)$r['error'];
        if ((int)$r['status'] !== 422 && (int)$r['status'] !== 400) {
            break;
        }
    }

    return ['ok' => false, 'error' => $last];
}
/**
 * Make the zone hold exactly the records of one name.
 *
 * Read, compare, then write only the difference - never a blind rewrite, so a name that
 * already matches costs nothing and cannot lose unrelated records.
 *
 * Returns ['ok'=>bool,'error'=>string,'changed'=>int].
 */
function spaceship_sync_domain(int $domainId, string $name, string $zoneName, array $records, bool $proxied, ?array $listOverride = null): array
{
    if (!spaceship_zone_ready($zoneName)) {
        return ['ok' => false, 'error' => 'Spaceship is not configured for ' . $zoneName . '.', 'changed' => 0];
    }

    $name     = strtolower(rtrim(trim($name), '.'));
    $zoneName = strtolower(rtrim(trim($zoneName), '.'));
    if ($name === '' || $zoneName === '') {
        return ['ok' => false, 'error' => 'Empty name or zone.', 'changed' => 0];
    }

    /* What this name should hold: the apex records plus any sub-record rows (glue, _acme-challenge,
     * etc.). Spaceship wants the name relative to the zone: "@" for echo.zone itself, "echo" for
     * echo.zone, "_acme-challenge.echo" for _acme-challenge.echo.zone. */
    $want = [];
    foreach ($records as $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $type  = strtoupper(trim((string)($rec['type'] ?? '')));
        $value = trim((string)($rec['value'] ?? ''));
        if ($type === '' || $value === '') {
            continue;
        }
        $owner = sp_record_fqdn($name, (string)($rec['sub'] ?? ''), $zoneName);
        $api   = sp_api_name($owner, $zoneName);
        $payload = sp_payload([
            'name'  => $api,
            'type'  => $type,
            'value' => $value,
            'ttl'   => $rec['ttl'] ?? 300,
        ]);
        $want[] = [
            'name'    => $api,
            'payload' => $payload,
            'sig'     => sp_record_sig($api, $type, $value),
        ];
    }

    $list = $listOverride ?? spaceship_list_records($zoneName);
    if (!$list['ok']) {
        return ['ok' => false, 'error' => 'Could not read the zone: ' . (string)$list['error'], 'changed' => 0];
    }

    /* Every record of this name and its sub-names. A legacy row like "echo.nl0.net" has the full
     * name stored as its raw API name; sp_normalize() maps it back to the owner echo.nl0.net. */
    $mine = [];
    foreach ($list['records'] as $r) {
        $owner = (string)$r['name'];
        if (sp_owner_belongs_to($owner, $name, $zoneName)) {
            $mine[] = $r;
        }
    }

    $have = [];
    foreach ($mine as $r) {
        $have[sp_record_sig((string)$r['api_name'], (string)$r['type'], (string)$r['value'])] = true;
    }
    $need = [];
    $needNames = [];
    foreach ($want as $w) {
        if (!isset($have[$w['sig']])) {
            $need[] = $w['payload'];
            $needNames[strtolower($w['name'])] = true;
        }
    }

    $wantSig = [];
    foreach ($want as $w) {
        $wantSig[$w['sig']] = true;
    }
    $firstExtras = [];
    $laterExtras = [];
    foreach ($mine as $r) {
        $sig = sp_record_sig((string)$r['api_name'], (string)$r['type'], (string)$r['value']);
        if (isset($wantSig[$sig])) {
            continue;
        }
        $p = sp_payload([
            'name'  => (string)$r['api_name'],
            'type'  => (string)$r['type'],
            'value' => (string)$r['value'],
            'ttl'   => $r['ttl'] ?? 300,
        ]);
        /* A stale record with the same API name as an incoming one is deleted first, otherwise
         * Spaceship's conflict checker refuses the save (e.g. changing an A record's address, or
         * replacing a CNAME with another type). Legacy full-name rows use a different raw name,
         * so they are cleaned up after the relative records have been added. */
        if (isset($needNames[strtolower((string)$r['api_name'])])) {
            $firstExtras[] = $p;
        } else {
            $laterExtras[] = $p;
        }
    }

    $changed = 0;
    $deleted = 0;
    if ($firstExtras !== []) {
        $del = spaceship_delete_records($zoneName, $firstExtras);
        if (!$del['ok']) {
            return ['ok' => false, 'error' => 'Could not delete stale records: ' . (string)$del['error'], 'changed' => $changed];
        }
        $changed += count($firstExtras);
        $deleted += count($firstExtras);
    }
    if ($need !== []) {
        $put = spaceship_put_records($zoneName, $need);
        if (!$put['ok']) {
            return ['ok' => false, 'error' => 'Could not save records: ' . (string)$put['error'], 'changed' => $changed];
        }
        $changed += count($need);
    }
    if ($laterExtras !== []) {
        $del = spaceship_delete_records($zoneName, $laterExtras);
        if (!$del['ok']) {
            return ['ok' => false, 'error' => 'Could not delete stale records: ' . (string)$del['error'], 'changed' => $changed];
        }
        $changed += count($laterExtras);
        $deleted += count($laterExtras);
    }

    return [
        'ok' => true, 'error' => '', 'changed' => $changed, 'rows' => [],
        'created' => count($need), 'updated' => 0, 'deleted' => $deleted,
    ];
}

/**
 * Remove one name from the zone.
 * $releaseName has no meaning for Spaceship (records only), kept for signature parity.
 */
function spaceship_remove_domain(int $domainId, string $zoneName, bool $releaseName = false): array
{
    if (!spaceship_zone_ready($zoneName)) {
        return ['ok' => false, 'error' => 'Spaceship is not configured for ' . $zoneName . '.'];
    }
    $domain = db_one('SELECT name FROM domains WHERE id = ?', [$domainId]);
    if ($domain === null) {
        return ['ok' => false, 'error' => 'Unknown domain.'];
    }
    $name = strtolower(rtrim(trim((string)$domain['name']), '.'));

    $list = spaceship_list_records($zoneName);
    if (!$list['ok']) {
        return ['ok' => false, 'error' => (string)$list['error']];
    }
    $doomed = [];
    foreach ($list['records'] as $r) {
        $owner = (string)$r['name'];
        if (sp_owner_belongs_to($owner, $name, $zoneName)) {
            $doomed[] = sp_payload([
                'name'  => (string)$r['api_name'],
                'type'  => (string)$r['type'],
                'value' => (string)$r['value'],
                'ttl'   => $r['ttl'] ?? 300,
            ]);
        }
    }
    if ($doomed === []) {
        return ['ok' => true, 'error' => ''];
    }
    $del = spaceship_delete_records($zoneName, $doomed);

    return $del['ok'] ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => (string)$del['error']];
}

/**
 * Mapping rows are only an optimisation here (removal works from the zone itself), so this
 * records the provider for the caller and leaves the existing mapping table alone.
 */
function spaceship_store_mapping(int $domainId, array $rows): void
{
    /* nothing to persist: the zone is the source of truth */
}

/** Every record of one name, in the shape the sync expects. */
function spaceship_name_records(string $zoneName, string $fqdn): array
{
    $list = spaceship_list_records($zoneName);
    if (!$list['ok']) {
        return ['ok' => false, 'error' => (string)$list['error'], 'records' => [], 'taken' => false];
    }
    $fqdn = strtolower(rtrim(trim($fqdn), '.'));
    $out = [];
    foreach ($list['records'] as $r) {
        if (strcasecmp((string)$r['name'], $fqdn) === 0) {
            $out[] = $r;
        }
    }

    return ['ok' => true, 'error' => '', 'records' => $out, 'taken' => $out !== []];
}

/**
 * The record set a delegated name should hold on Spaceship: its NS records plus any glue rows.
 * The local "records" table still holds the old registry records while a name is delegated, so
 * reconcile must not publish those over the delegation.
 *
 * @return array<int,array{sub:string,type:string,value:string,ttl:int}>|null null when no nameservers are stored
 */
function spaceship_delegation_records(array $domain): ?array
{
    $name = strtolower(rtrim(trim((string)($domain['name'] ?? '')), '.'));
    $out  = [];
    foreach (preg_split('/[\r\n]+/', (string)($domain['nameservers'] ?? '')) ?: [] as $host) {
        $host = trim($host);
        if ($host !== '') {
            $out[] = ['sub' => '', 'type' => 'NS', 'value' => $host, 'ttl' => 300];
        }
    }
    if ($out === []) {
        return null;
    }
    foreach (preg_split('/[\r\n]+/', (string)($domain['glue'] ?? '')) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '=')) {
            continue;
        }
        [$host, $value] = explode('=', $line, 2);
        $host = strtolower(trim($host, " \t."));
        if ($host === '' || $name === '' || !str_ends_with($host, '.' . $name)) {
            continue;
        }
        $out[] = [
            'sub'   => substr($host, 0, -(strlen($name) + 1)),
            'type'  => str_contains($value, ':') ? 'AAAA' : 'A',
            'value' => trim($value),
            'ttl'   => 300,
        ];
    }

    return $out;
}

/** Reconcile every active name that lives on Spaceship. */
function spaceship_reconcile_all(): array
{
    $summary = ['checked' => 0, 'changed' => 0, 'failed' => 0, 'errors' => []];
    if (!spaceship_enabled()) {
        return $summary;
    }
    $zones = [];
    try {
        foreach (db_all('SELECT name FROM zones WHERE LOWER(TRIM(provider)) = ?', ['spaceship']) as $z) {
            $zones[] = (string)$z['name'];
        }
    } catch (Throwable $e) {
        return $summary;
    }
    if ($zones === []) {
        return $summary;
    }
    $in = implode(',', array_fill(0, count($zones), '?'));
    try {
        $rows = db_all('SELECT id, name, zone, delegated, nameservers, glue FROM domains WHERE status = \'active\' AND zone IN (' . $in . ')', $zones);
    } catch (Throwable $e) {
        return $summary;
    }
    $cache = [];
    foreach ($rows as $d) {
        $summary['checked']++;
        $zone = (string)$d['zone'];
        if (!array_key_exists($zone, $cache)) {
            $cache[$zone] = spaceship_list_records($zone);
        }
        $list = $cache[$zone];
        if (empty($list['ok'])) {
            $summary['failed']++;
            $summary['errors'][] = $zone . ': could not read the zone: ' . (string)($list['error'] ?? '');
            continue;
        }

        if (!empty($d['delegated'])) {
            $records = spaceship_delegation_records($d);
            if ($records === null) {
                $summary['failed']++;
                $summary['errors'][] = (string)$d['name'] . ': delegated but no nameservers are stored';
                continue;
            }
        } else {
            $records = function_exists('publish_records_of') ? publish_records_of(db_all(
                'SELECT sub, type, value, ttl FROM records WHERE domain_id = ? ORDER BY id', [(int)$d['id']])) : [];
        }
        $res = spaceship_sync_domain((int)$d['id'], (string)$d['name'], $zone, $records, false, $list);
        if (!empty($res['ok'])) {
            $summary['changed'] += (int)($res['changed'] ?? 0);
        } else {
            $summary['failed']++;
            $summary['errors'][] = (string)$d['name'] . ': ' . (string)($res['error'] ?? '');
        }
    }

    return $summary;
}

/** Probe the credentials without touching any record (used by the admin test button). */
function spaceship_check(string $zoneName): array
{
    $r = spaceship_request('GET', '/api/v1/domains', ['take' => 1, 'skip' => 0], null, $zoneName);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => (string)$r['error']];
    }
    $n = 0;
    if (isset($r['data']['items']) && is_array($r['data']['items'])) {
        $n = count($r['data']['items']);
    }

    return ['ok' => true, 'error' => '', 'sample' => $n];
}
