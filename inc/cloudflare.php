<?php
declare(strict_types=1);

/**
 * freedns.my - publishing approved records to Cloudflare.
 *
 * The review stays manual: an operator approves a request or a record change in the back office,
 * and only then the API is called. Every record the registry pushed is remembered with the
 * identifier Cloudflare returned (table dns_records), so suspending or deleting a name removes
 * exactly those records and never touches a record the operator added by hand.
 *
 * Failure policy (Settings -> DNS): with "strict" (the default) a failed API call aborts the
 * approval, so the registry never shows a name as active while its records are missing. With
 * "warn" the approval goes through and the failure is only reported.
 */

const CF_API = 'https://api.cloudflare.com/client/v4';

function cf_enabled(): bool
{
    return setting_bool('cf_enabled', false);
}

/** The token used when a suffix has none of its own. */
function cf_global_token(): string
{
    return trim((string)setting('cf_token', ''));
}

/**
 * The token for one suffix: its own when set, otherwise the general one.
 *
 * A Cloudflare API token belongs to a single account, so suffixes that live in different
 * Cloudflare accounts each need their own token.
 */
function cf_zone_token(string $zoneName): string
{
    $zone = zone_by_name($zoneName);
    $own  = $zone === null ? '' : trim((string)($zone['cf_token'] ?? ''));

    return $own !== '' ? $own : cf_global_token();
}

function cf_token(): string
{
    return cf_global_token();
}

function cf_strict(): bool
{
    return strtolower(trim((string)setting('cf_failure_policy', 'strict'))) !== 'warn';
}

/** Zones that are tied to a Cloudflare zone id. */
function cf_zone_id(string $zoneName): string
{
    $zone = zone_by_name($zoneName);

    return $zone === null ? '' : trim((string)($zone['cf_zone_id'] ?? ''));
}

/**
 * True when a suffix can be published automatically: switched on, a zone id and a token.
 * Everything the application does checks this one function.
 */
function cf_zone_ready(string $zoneName): bool
{
    return cf_enabled() && cf_zone_id($zoneName) !== '' && cf_zone_token($zoneName) !== '';
}

function cf_mapping_ready(): bool
{
    if (isset($GLOBALS['FD_CF_MAPPING'])) {
        return (bool)$GLOBALS['FD_CF_MAPPING'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'dns\\_records'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_CF_MAPPING'] = $ready;

    return $ready;
}

/** True when the zones table carries the per-suffix token column (upgrade-cf-tokens.sql). */
function cf_token_column_ready(): bool
{
    if (isset($GLOBALS['FD_CF_TOKEN_COL'])) {
        return (bool)$GLOBALS['FD_CF_TOKEN_COL'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM zones LIKE 'cf_token'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_CF_TOKEN_COL'] = $ready;

    return $ready;
}

/**
 * One call against the Cloudflare API.
 *
 * @param string $token the API token to use; empty means the general one
 * @return array{ok: bool, status: int, data: array, error: string}
 */
function cf_request(string $method, string $path, ?array $body = null, string $token = '', int $timeout = 20): array
{
    $token = $token !== '' ? $token : cf_global_token();
    if ($token === '') {
        return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'No API token is configured.'];
    }

    $url     = str_starts_with($path, 'http') ? $path : CF_API . $path;
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $raw    = '';
    $status = 0;
    $error  = '';

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }
        $result = curl_exec($handle);
        if ($result === false) {
            $error = 'cURL: ' . (string)curl_error($handle);
        } else {
            $raw = (string)$result;
        }
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
    } else {
        // No cURL: PHP's stream wrapper. Some hosts disable it, so the error is reported plainly.
        $context = stream_context_create([
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers),
                'content'       => $payload ?? '',
                'timeout'       => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if ($result === false) {
            $error = 'The request failed (no cURL extension and allow_url_fopen seems to be off).';
        } else {
            $raw = (string)$result;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int)$m[1];
                }
            }
        }
    }

    if ($error !== '') {
        return ['ok' => false, 'status' => $status, 'data' => [], 'error' => $error];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'The API answered something that is not JSON.'];
    }

    if (empty($data['success'])) {
        $messages = [];
        foreach ((array)($data['errors'] ?? []) as $item) {
            $messages[] = (string)($item['code'] ?? '') . ' ' . (string)($item['message'] ?? '');
        }
        if ($messages === []) {
            $messages[] = 'HTTP ' . $status;
        }

        return [
            'ok'     => false,
            'status' => $status,
            'data'   => $data,
            'error'  => trim(implode('; ', $messages)),
        ];
    }

    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => ''];
}

/** A lost/invalid reply to a mutation is not evidence that the write was refused. */
function cf_write_outcome_unknown(array $response): bool
{
    $status = (int)($response['status'] ?? 0);
    return $status === 408 || $status >= 500 || !array_key_exists('success', (array)($response['data'] ?? []));
}

/** Checks a token and returns the zones it may see: id, name, status. */
function cf_list_zones(string $token = ''): array
{
    $response = cf_request('GET', '/zones?per_page=50', null, $token);
    if (!$response['ok']) {
        return ['ok' => false, 'error' => $response['error'], 'zones' => []];
    }

    $zones = [];
    foreach ((array)($response['data']['result'] ?? []) as $item) {
        $zones[] = [
            'id'     => (string)($item['id'] ?? ''),
            'name'   => (string)($item['name'] ?? ''),
            'status' => (string)($item['status'] ?? ''),
        ];
    }

    return ['ok' => true, 'error' => '', 'zones' => $zones];
}

function cf_verify_token(string $token = ''): array
{
    $response = cf_request('GET', '/user/tokens/verify', null, $token);
    if (!$response['ok']) {
        return ['ok' => false, 'error' => $response['error']];
    }

    return ['ok' => true, 'error' => '', 'status' => (string)($response['data']['result']['status'] ?? '')];
}

/** "www.myname.freedns.my" for a sub-name, "myname.freedns.my" for the name itself. */
function cf_fqdn(string $name, string $sub): string
{
    $sub = trim($sub);

    return $sub === '' ? $name : $sub . '.' . $name;
}

/** The records the registry remembers having pushed for one name. */
function cf_mapped_records(int $domainId): array
{
    if (!cf_mapping_ready()) {
        return [];
    }

    return db_all('SELECT * FROM dns_records WHERE domain_id = ? ORDER BY id ASC', [$domainId]);
}

function cf_forget_mapping(int $domainId): void
{
    if (cf_mapping_ready()) {
        db_query('DELETE FROM dns_records WHERE domain_id = ?', [$domainId]);
    }
}

/** Builds the API payload for one record. TXT can never be proxied. */
function cf_record_payload(string $name, string $sub, string $type, string $value, int $ttl, bool $proxied): array
{
    $proxyable = in_array($type, ['A', 'AAAA', 'CNAME'], true);
    $payload = [
        'type'    => $type,
        'name'    => cf_fqdn($name, $sub),
        'content' => $value,
        'ttl'     => ($proxyable && $proxied) || $ttl <= 0 ? 1 : $ttl,
    ];
    if ($proxyable) {
        $payload['proxied'] = $proxied;
    }

    return $payload;
}

/**
 * Makes Cloudflare hold exactly the given record set for one name.
 *
 * New records are created first, then the ones that are gone are deleted, so a change never leaves
 * the name without records. Nothing is written to dns_records here; the caller stores the returned
 * rows together with the local change, inside the same transaction.
 *
 * @param array<int, array{sub: string, type: string, value: string}> $records
 * @return array{ok: bool, error: string, created: int, updated: int, deleted: int, rows: array, log: array}
 */
function cf_sync_domain(int $domainId, string $name, string $zoneName, array $records, bool $proxied): array
{
    $result = ['ok' => false, 'error' => '', 'created' => 0, 'updated' => 0, 'deleted' => 0, 'rows' => [], 'log' => []];
    $log    = [];

    if (!cf_enabled()) {
        $result['error'] = 'Automatic publishing is switched off (Settings -> DNS).';

        return $result;
    }
    if (!cf_mapping_ready()) {
        $result['error'] = 'The dns_records table does not exist yet - import upgrade-cloudflare.sql.';

        return $result;
    }

    $zoneId = cf_zone_id($zoneName);
    if ($zoneId === '') {
        $result['error'] = 'No Cloudflare zone id is set for ' . $zoneName . ' (DNS page).';

        return $result;
    }

    $token = cf_zone_token($zoneName);
    if ($token === '') {
        $result['error'] = 'No Cloudflare API token is configured for ' . $zoneName
            . ' (DNS page: give the suffix its own token, or fill in the general one).';

        return $result;
    }

    $ttl     = max(60, (int)setting('default_ttl', '3600'));
    $desired = [];
    foreach ($records as $record) {
        $sub  = (string)($record['sub'] ?? '');
        $type = strtoupper((string)($record['type'] ?? ''));
        $value = (string)($record['value'] ?? '');
        if ($type === '' || $value === '') {
            continue;
        }
        // The legacy domain-wide setting forces all eligible records through
        // the proxy. Otherwise each record may opt in independently.
        $useProxy = in_array($type, ['A', 'AAAA', 'CNAME'], true) && ($proxied || !empty($record['proxied']));
        $desired[] = [
            'sub'     => $sub,
            'type'    => $type,
            'value'   => $value,
            'proxied' => $useProxy ? 1 : 0,
            'ttl'     => $useProxy ? 1 : record_ttl_normalize((int)($record['ttl'] ?? $ttl)),
            'fqdn'    => cf_fqdn($name, $sub),
        ];
    }

    /* What the registry remembers writing. Only these rows are ever deleted, so records added by hand
     * in the Cloudflare dashboard stay untouched (upgrade-cloudflare.sql promises exactly that). */
    $mapped = cf_mapped_records($domainId);
    $mappedByKey = [];
    foreach ($mapped as $row) {
        $fqdn = strtolower((string)($row['fqdn'] ?? cf_fqdn($name, (string)($row['sub'] ?? ''))));
        $key  = $fqdn . '|' . strtoupper((string)($row['type'] ?? '')) . '|' . (string)($row['value'] ?? '');
        $mappedByKey[$key] = [
            'remote_id' => (string)($row['remote_id'] ?? ''),
            'fqdn'      => $fqdn,
            'sub'       => (string)($row['sub'] ?? ''),
            'type'      => strtoupper((string)($row['type'] ?? '')),
            'value'     => (string)($row['value'] ?? ''),
            'proxied'   => (int)($row['proxied'] ?? 0),
            'ttl'       => (int)($row['ttl'] ?? 0),
        ];
    }

    $wantedKeys = [];
    foreach ($desired as $record) {
        $wantedKeys[strtolower($record['fqdn']) . '|' . $record['type'] . '|' . $record['value']] = true;
    }
    $extraMapped = [];
    foreach ($mappedByKey as $key => $row) {
        if (!isset($wantedKeys[$key]) && $row['remote_id'] !== '') {
            $extraMapped[$key] = $row;
        }
    }

    /* Existing records are read from Cloudflare first: after a partial failure (or a crash before the
     * mapping was stored) the remote copy is the only reliable source of the remote ids. If listing is
     * not permitted by the token, fall back to the local mapping so publishing still works. */
    $existing = [];
    $remote   = cf_records_under_name($zoneName, $name);
    if (!empty($remote['ok'])) {
        foreach ($remote['records'] as $row) {
            $key = strtolower((string)$row['fqdn']) . '|' . strtoupper((string)$row['type']) . '|' . (string)$row['value'];
            $existing[$key] = [
                'remote_id' => (string)$row['remote_id'],
                'fqdn'      => (string)$row['fqdn'],
                'sub'       => (string)$row['sub'],
                'type'      => strtoupper((string)$row['type']),
                'value'     => (string)$row['value'],
                'proxied'   => (int)$row['proxied'],
                'ttl'       => (int)$row['ttl'],
            ];
        }
        /* The `name` filter is documented to match the apex, but not every API version returns child
         * names with it. Ask once per desired child name so a sub-record left by a partial publish is
         * always found and adopted rather than created twice. */
        foreach (array_unique(array_map(static fn(array $r): string => (string)$r['fqdn'], $desired)) as $fqdn) {
            if (strcasecmp($fqdn, $name) === 0) {
                continue;
            }
            $child = cf_records_under_name($zoneName, $fqdn);
            if (empty($child['ok'])) {
                continue;
            }
            foreach ($child['records'] as $row) {
                $key = strtolower((string)$row['fqdn']) . '|' . strtoupper((string)$row['type']) . '|' . (string)$row['value'];
                if (!isset($existing[$key])) {
                    $existing[$key] = [
                        'remote_id' => (string)$row['remote_id'],
                        'fqdn'      => (string)$row['fqdn'],
                        'sub'       => (string)$row['sub'],
                        'type'      => strtoupper((string)$row['type']),
                        'value'     => (string)$row['value'],
                        'proxied'   => (int)$row['proxied'],
                        'ttl'       => (int)$row['ttl'],
                    ];
                }
            }
        }
    } else {
        $log[] = 'listing existing records failed, using the local mapping: ' . (string)$remote['error'];
        foreach ($mappedByKey as $key => $row) {
            if ($row['remote_id'] !== '') {
                $existing[$key] = $row;
            }
        }
    }

    $rows    = [];
    $created = [];
    $updated = [];
    $deleted = [];

    /* A failed attempt must not leave half a record set behind. Delete what this attempt created, restore
     * what it deleted and put back the proxy flags it changed (all best effort; the error reports any
     * cleanup item that could not be undone). The next call reconciles from the remote state again. */
    $rollback = static function (string $error) use (
        &$result, &$log, &$rows, &$created, &$updated, &$deleted, $zoneId, $token, $name, $ttl
    ): array {
        foreach ($created as $row) {
            $response = cf_request(
                'DELETE',
                '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string)$row['remote_id']),
                null,
                $token
            );
            $log[] = 'ROLLBACK DELETE ' . $row['fqdn'] . ' ' . $row['type'] . ': '
                . (($response['ok'] || (int)($response['status'] ?? 0) === 404) ? 'ok' : $response['error']);
            if (!$response['ok'] && (int)($response['status'] ?? 0) !== 404) {
                $error .= '; could not remove newly created ' . $row['fqdn'] . ' (' . $row['type'] . '): '
                    . $response['error'];
            }
        }
        foreach ($deleted as $row) {
            $response = cf_request(
                'POST',
                '/zones/' . rawurlencode($zoneId) . '/dns_records',
                cf_record_payload(
                    $name,
                    (string)$row['sub'],
                    (string)$row['type'],
                    (string)$row['value'],
                    (int)($row['ttl'] ?? 0) > 0 ? (int)$row['ttl'] : $ttl,
                    (bool)($row['proxied'] ?? 0)
                ),
                $token
            );
            $log[] = 'ROLLBACK RESTORE ' . $row['fqdn'] . ' ' . $row['type'] . ': '
                . ($response['ok'] ? 'ok' : $response['error']);
            if (!$response['ok']) {
                $error .= '; could not restore ' . $row['fqdn'] . ' (' . $row['type'] . '): ' . $response['error'];
            }
        }
        foreach ($updated as $row) {
            $response = cf_request(
                'PATCH',
                '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string)$row['remote_id']),
                cf_record_payload(
                    $name,
                    (string)$row['sub'],
                    (string)$row['type'],
                    (string)$row['value'],
                    (int)($row['ttl'] ?? 0) > 0 ? (int)$row['ttl'] : $ttl,
                    (bool)($row['original_proxied'] ?? 0)
                ),
                $token
            );
            $log[] = 'ROLLBACK PATCH ' . $row['fqdn'] . ' ' . $row['type'] . ': '
                . ($response['ok'] ? 'ok' : $response['error']);
            if (!$response['ok']) {
                $error .= '; could not restore the proxy flag of ' . $row['fqdn'] . ' (' . $row['type'] . '): '
                    . $response['error'];
            }
        }
        $result['ok']    = false;
        $result['error'] = $error;
        $result['rows']  = [];
        $result['log']   = $log;

        return $result;
    };

    // 1. Create missing records and update observed TTL/proxy changes on managed records.
    foreach ($desired as $record) {
        $key = strtolower($record['fqdn']) . '|' . $record['type'] . '|' . $record['value'];

        if (isset($existing[$key])) {
            $row = $existing[$key];
            if ($row['remote_id'] === '') {
                return $rollback('Cloudflare reported ' . $record['fqdn'] . ' (' . $record['type']
                    . ') without an identifier.');
            }
            $mappedId = (string)($mappedByKey[$key]['remote_id'] ?? '');
            if ((!$record['proxied'] || !(int)$row['proxied']) && (int)$row['ttl'] <= 0) {
                // Legacy mappings have no TTL. A token may allow a direct
                // read even if it cannot list the zone. Never guess an old
                // TTL for a write or a possible rollback.
                $one = cf_request('GET', '/zones/' . rawurlencode($zoneId) . '/dns_records/'
                    . rawurlencode($row['remote_id']), null, $token);
                $oneRow = $one['data']['result'] ?? [];
                if (!$one['ok'] || (string)($oneRow['id'] ?? '') !== $row['remote_id']
                    || strcasecmp((string)($oneRow['name'] ?? ''), $record['fqdn']) !== 0
                    || strtoupper((string)($oneRow['type'] ?? '')) !== $record['type']
                    || (string)($oneRow['content'] ?? '') !== $record['value'] || (int)($oneRow['ttl'] ?? 0) <= 0) {
                    return $rollback('Cannot verify the existing DNS record before applying its TTL. Check DNS read access.');
                }
                $row['ttl'] = (int)$oneRow['ttl'];
                $row['proxied'] = !empty($oneRow['proxied']) ? 1 : 0;
            }
            if ((int)$row['proxied'] !== $record['proxied']
                || (!$record['proxied'] && (int)$row['ttl'] !== $record['ttl'])) {
                if ($mappedId !== $row['remote_id']) {
                    return $rollback('An unmapped matching record has different DNS settings; review it before adoption.');
                }
                $response = cf_request(
                    'PATCH',
                    '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string)$row['remote_id']),
                    cf_record_payload($name, $record['sub'], $record['type'], $record['value'], (int)($record['ttl'] ?? $ttl), (bool)$record['proxied']),
                    $token
                );
                $log[] = 'PATCH ' . $record['fqdn'] . ' ' . $record['type'] . ': ' . ($response['ok'] ? 'ok' : $response['error']);
                if (!$response['ok']) {
                    $result['uncertain'] = cf_write_outcome_unknown($response);
                    return $rollback('Updating ' . $record['fqdn'] . ' (' . $record['type'] . ') failed: ' . $response['error']);
                }
                $updated[] = [
                    'remote_id'        => (string)$row['remote_id'],
                    'fqdn'             => $record['fqdn'],
                    'sub'              => $record['sub'],
                    'type'             => $record['type'],
                    'value'            => $record['value'],
                    'ttl'              => (int)($row['ttl'] ?? 0),
                    'original_proxied' => (int)$row['proxied'],
                ];
                $result['updated']++;
                $proxiedOut = $record['proxied'];
            } else {
                $proxiedOut = (int)$row['proxied'];
            }
            $rows[] = [
                'remote_id' => (string)$row['remote_id'],
                'fqdn'      => $record['fqdn'],
                'sub'       => $record['sub'],
                'type'      => $record['type'],
                'value'     => $record['value'],
                'proxied'   => $proxiedOut,
            ];
            unset($existing[$key]);
            continue;
        }

        $response = cf_request(
            'POST',
            '/zones/' . rawurlencode($zoneId) . '/dns_records',
            cf_record_payload($name, $record['sub'], $record['type'], $record['value'], (int)($record['ttl'] ?? $ttl), (bool)$record['proxied']),
            $token
        );
        $log[] = 'POST ' . $record['fqdn'] . ' ' . $record['type'] . ': ' . ($response['ok'] ? 'ok' : $response['error']);
        if (!$response['ok']) {
            /* A record with the same fqdn/type/value appeared between our list and this POST (or the list
             * was not permitted): find it and adopt its id instead of failing the whole publish. */
            $adopted = false;
            if (stripos((string)$response['error'], 'already exists') !== false
                || stripos((string)$response['error'], 'identical record') !== false) {
                $again = cf_records_under_name($zoneName, $record['fqdn']);
                if (!empty($again['ok'])) {
                    foreach ($again['records'] as $row) {
                        if (strtolower((string)$row['fqdn']) === strtolower($record['fqdn'])
                            && strtoupper((string)$row['type']) === $record['type']
                            && (string)$row['value'] === $record['value']
                            && (string)$row['remote_id'] !== ''
                            && (int)$row['proxied'] === $record['proxied']
                            && ($record['proxied'] || (int)$row['ttl'] === $record['ttl'])) {
                            $rows[] = [
                                'remote_id' => (string)$row['remote_id'],
                                'fqdn'      => $record['fqdn'],
                                'sub'       => $record['sub'],
                                'type'      => $record['type'],
                                'value'     => $record['value'],
                                'proxied'   => (int)$row['proxied'],
                            ];
                            $log[] = 'ADOPT ' . $record['fqdn'] . ' ' . $record['type'] . ' (' . $row['remote_id'] . ')';
                            $adopted = true;
                            break;
                        }
                    }
                }
            }
            if ($adopted) {
                unset($existing[$key]);
                continue;
            }

            $result['uncertain'] = cf_write_outcome_unknown($response);
            return $rollback('Creating ' . $record['fqdn'] . ' (' . $record['type'] . ') failed: ' . $response['error']);
        }

        $remoteId = (string)($response['data']['result']['id'] ?? '');
        if ($remoteId === '') {
            $result['uncertain'] = true;
            return $rollback('Cloudflare accepted ' . $record['fqdn'] . ' without returning an identifier.');
        }

        $result['created']++;
        $createdRow = [
            'remote_id' => $remoteId,
            'fqdn'      => $record['fqdn'],
            'sub'       => $record['sub'],
            'type'      => $record['type'],
            'value'     => $record['value'],
            'proxied'   => $record['proxied'],
        ];
        $created[] = $createdRow;
        $rows[] = $createdRow;
    }

    // 2. delete only what the registry itself wrote and no longer wants
    foreach ($extraMapped as $row) {
        $response = cf_request(
            'DELETE',
            '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string)$row['remote_id']),
            null,
            $token
        );
        $log[] = 'DELETE ' . (string)$row['sub'] . ' ' . (string)$row['type'] . ': ' . ($response['ok'] ? 'ok' : $response['error']);
        if (!$response['ok'] && (int)$response['status'] !== 404) {
            $result['uncertain'] = cf_write_outcome_unknown($response);
            return $rollback('Removing the old record ' . (string)$row['value'] . ' failed: ' . $response['error']);
        }
        if ($response['ok']) {
            $deleted[] = $row;
        }
        $result['deleted']++;
    }

    $result['ok']   = true;
    $result['rows'] = $rows;
    $result['log']  = $log;

    return $result;
}

/** Removes every record the registry pushed for one name. */
function cf_remove_domain(int $domainId, string $zoneName): array
{
    $result = ['ok' => false, 'error' => '', 'deleted' => 0, 'log' => []];

    if (!cf_enabled() || !cf_mapping_ready()) {
        // Nothing to do: no automatic publishing, or nothing was ever pushed.
        $result['ok'] = true;

        return $result;
    }

    $zoneId = cf_zone_id($zoneName);
    $token = cf_zone_token($zoneName);
    $mapped = cf_mapped_records($domainId);

    /* Targets are the rows the registry mapped, plus remote records that match the name's stored record
     * set. The second part cleans up a publish that failed before its mapping was written; it never
     * touches unrelated records added by hand in the Cloudflare dashboard. */
    $targets = [];
    foreach ($mapped as $row) {
        $remoteId = (string)($row['remote_id'] ?? '');
        if ($remoteId !== '') {
            $targets[$remoteId] = [
                'remote_id' => $remoteId,
                'fqdn'      => (string)($row['fqdn'] ?? ''),
                'sub'       => (string)($row['sub'] ?? ''),
                'type'      => strtoupper((string)($row['type'] ?? '')),
                'value'     => (string)($row['value'] ?? ''),
            ];
        }
    }

    $domain = db_one('SELECT name FROM domains WHERE id = ?', [$domainId]);
    $name   = $domain === null ? '' : strtolower(rtrim(trim((string)$domain['name']), '.'));
    if ($name !== '' && $zoneId !== '' && $token !== '') {
        $remote = cf_records_under_name($zoneName, $name);
        if (!empty($remote['ok'])) {
            $wanted = [];
            foreach ((array)domain_records($domainId) as $record) {
                $sub = trim((string)($record['sub'] ?? ''));
                $key = strtolower(cf_fqdn($name, $sub)) . '|' . strtoupper((string)($record['type'] ?? ''))
                    . '|' . (string)($record['value'] ?? '');
                $wanted[$key] = true;
                /* Ask for the full child name too, in case the apex query did not return children. */
                if ($sub !== '') {
                    $child = cf_records_under_name($zoneName, cf_fqdn($name, $sub));
                    if (!empty($child['ok'])) {
                        foreach ($child['records'] as $row) {
                            $rk = strtolower((string)$row['fqdn']) . '|' . strtoupper((string)$row['type'])
                                . '|' . (string)$row['value'];
                            if (isset($wanted[$rk]) && (string)$row['remote_id'] !== '') {
                                $targets[(string)$row['remote_id']] = [
                                    'remote_id' => (string)$row['remote_id'],
                                    'fqdn'      => (string)$row['fqdn'],
                                    'sub'       => (string)$row['sub'],
                                    'type'      => strtoupper((string)$row['type']),
                                    'value'     => (string)$row['value'],
                                ];
                            }
                        }
                    }
                }
            }
            foreach ($remote['records'] as $row) {
                $rk = strtolower((string)$row['fqdn']) . '|' . strtoupper((string)$row['type'])
                    . '|' . (string)$row['value'];
                if (isset($wanted[$rk]) && (string)$row['remote_id'] !== '') {
                    $targets[(string)$row['remote_id']] = [
                        'remote_id' => (string)$row['remote_id'],
                        'fqdn'      => (string)$row['fqdn'],
                        'sub'       => (string)$row['sub'],
                        'type'      => strtoupper((string)$row['type']),
                        'value'     => (string)$row['value'],
                    ];
                }
            }
        } elseif ($targets === []) {
            $result['error'] = 'Could not list Cloudflare records for ' . $name . ': ' . (string)$remote['error'];

            return $result;
        } else {
            $result['log'][] = 'listing Cloudflare records failed; removing mapped rows only: ' . (string)$remote['error'];
        }
    }

    if ($targets === []) {
        $result['ok'] = true;

        return $result;
    }

    if ($zoneId === '') {
        $result['error'] = 'No Cloudflare zone id is set for ' . $zoneName . '.';

        return $result;
    }
    if ($token === '') {
        $result['error'] = 'No Cloudflare API token is configured for ' . $zoneName . '.';

        return $result;
    }

    foreach ($targets as $row) {
        $response = cf_request(
            'DELETE',
            '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string)$row['remote_id']),
            null,
            $token
        );
        $result['log'][] = 'DELETE ' . (string)$row['sub'] . ' ' . (string)$row['type']
            . ': ' . ($response['ok'] ? 'ok' : $response['error']);
        if (!$response['ok'] && (int)$response['status'] !== 404) {
            $result['error'] = 'Removing ' . (string)$row['value'] . ' failed: ' . $response['error'];

            return $result;
        }
        $result['deleted']++;
    }

    $result['ok'] = true;

    return $result;
}

/** Writes the mapping rows of a successful sync (inside the caller's transaction). */
function cf_store_mapping(int $domainId, array $rows): void
{
    if (!cf_mapping_ready()) {
        return;
    }

    cf_forget_mapping($domainId);
    foreach ($rows as $row) {
        db_query(
            'INSERT INTO dns_records (domain_id, provider, remote_id, fqdn, sub, type, value, proxied, created_at, updated_at)
             VALUES (?, \'cloudflare\', ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [
                $domainId,
                (string)$row['remote_id'],
                (string)($row['fqdn'] ?? ''),
                (string)$row['sub'],
                strtoupper((string)$row['type']),
                (string)$row['value'],
                (int)$row['proxied'],
            ]
        );
    }
}

/** Publishes the current (or proposed) record set of one name and remembers the mapping. */
function cf_publish(int $domainId, array $domain, array $records): array
{
    $result = cf_sync_domain(
        $domainId,
        (string)$domain['name'],
        (string)$domain['zone'],
        $records,
        !empty($domain['proxied'])
    );

    if ($result['ok']) {
        cf_store_mapping($domainId, $result['rows']);
    }

    return $result;
}

/** Takes the records of a name out of Cloudflare (suspend, delete, reject). */
function cf_withdraw(int $domainId, array $domain): array
{
    $result = cf_remove_domain($domainId, (string)$domain['zone']);
    if ($result['ok']) {
        cf_forget_mapping($domainId);
    }

    return $result;
}

/**
 * The record set of one name as the registry would publish it, in the shape cf_publish() expects.
 *
 * @param array<int, array<string, mixed>> $records rows of the records table or of a change snapshot
 */
function cf_records_of(array $records): array
{
    $out = [];
    $defaultTtl = default_ttl();

    foreach ($records as $record) {
        $row = [
            'sub'   => (string)($record['sub'] ?? ''),
            'type'  => strtoupper((string)($record['type'] ?? '')),
            'value' => (string)($record['value'] ?? ''),
        ];
        // Each record may carry its own TTL and its own proxy flag (the console and the bulk import set
        // them); the registry default is used when a record does not say anything.
        $row['ttl'] = isset($record['ttl']) ? record_ttl_normalize((int)$record['ttl']) : $defaultTtl;
        if (array_key_exists('proxied', $record)) {
            $row['proxied'] = empty($record['proxied']) ? 0 : 1;
        }
        $out[] = $row;
    }

    return $out;
}

/** True when a name is published by the registry itself and therefore belongs in Cloudflare. */
function cf_should_publish(array $domain): bool
{
    /* A pending name is being prepared for publication too (the instant pipeline and the pending-approval
     * tools call publish_domain() before flipping it to active). Only suspended/deleted/rejected names are
     * taken down. */
    return in_array((string)($domain['status'] ?? ''), ['active', 'pending'], true);
}

/**
 * The records Cloudflare already holds for one full name.
 *
 * A suffix that is not bound to Cloudflare (no zone id, no token) counts as "no records": the
 * registry does not manage that zone, so a request for a name in it is simply accepted.
 *
 * @return array{ok: bool, error: string, records: array<int, array{type: string, value: string, proxied: int}>}
 */
function cf_name_records(string $zoneName, string $fqdn): array
{
    $result = ['ok' => true, 'error' => '', 'records' => []];

    $zoneId = cf_zone_id($zoneName);
    $token  = cf_zone_token($zoneName);
    if ($zoneId === '' || $token === '') {
        return $result;
    }

    $fqdn     = strtolower(rtrim(trim($fqdn), '.'));
    $response = cf_request(
        'GET',
        '/zones/' . rawurlencode($zoneId) . '/dns_records?per_page=100&name=' . rawurlencode($fqdn),
        null,
        $token
    );

    if (!$response['ok']) {
        return ['ok' => false, 'error' => $response['error'], 'records' => []];
    }

    foreach ((array)($response['data']['result'] ?? []) as $item) {
        // The filter of the API also matches longer names; compare exactly.
        if (strcasecmp((string)($item['name'] ?? ''), $fqdn) !== 0) {
            continue;
        }
        $result['records'][] = [
            'type'    => strtoupper((string)($item['type'] ?? '')),
            'value'   => (string)($item['content'] ?? ''),
            'proxied' => !empty($item['proxied']) ? 1 : 0,
        ];
    }

    return $result;
}

/**
 * Every Cloudflare record at or below one full name, with the remote id and the local sub-name.
 *
 * Cloudflare's `name` filter matches the apex and its child names, so one query gives us both the apex
 * records and every sub-record. The publisher uses this as the source of truth: a retry after a partial
 * failure can adopt records that already exist instead of POSTing duplicates, and it can remove records
 * that are no longer wanted (including leftovers from an earlier failed publish).
 *
 * @return array{ok: bool, error: string, records: array<int, array{remote_id: string, fqdn: string, sub: string, type: string, value: string, proxied: int, ttl: int}>}
 */
function cf_records_under_name(string $zoneName, string $name): array
{
    $result = ['ok' => true, 'error' => '', 'records' => []];

    $zoneId = cf_zone_id($zoneName);
    $token  = cf_zone_token($zoneName);
    if ($zoneId === '' || $token === '') {
        return ['ok' => false, 'error' => 'Cloudflare is not configured for ' . $zoneName . '.', 'records' => []];
    }

    $name = strtolower(rtrim(trim($name), '.'));
    if ($name === '') {
        return ['ok' => false, 'error' => 'The name is empty.', 'records' => []];
    }

    $records = [];
    $page    = 1;
    do {
        $response = cf_request(
            'GET',
            '/zones/' . rawurlencode($zoneId) . '/dns_records?per_page=100&page=' . $page
                . '&name=' . rawurlencode($name),
            null,
            $token
        );
        if (!$response['ok']) {
            return ['ok' => false, 'error' => (string)$response['error'], 'records' => []];
        }
        foreach ((array)($response['data']['result'] ?? []) as $item) {
            $fqdn = strtolower(rtrim((string)($item['name'] ?? ''), '.'));
            if ($fqdn !== $name && !str_ends_with($fqdn, '.' . $name)) {
                continue;
            }
            $records[] = [
                'remote_id' => (string)($item['id'] ?? ''),
                'fqdn'      => $fqdn,
                'sub'       => $fqdn === $name ? '' : substr($fqdn, 0, -(strlen($name) + 1)),
                'type'      => strtoupper((string)($item['type'] ?? '')),
                'value'     => (string)($item['content'] ?? ''),
                'proxied'   => !empty($item['proxied']) ? 1 : 0,
                'ttl'       => (int)($item['ttl'] ?? 0),
            ];
        }
        $pages = (int)($response['data']['result_info']['total_pages'] ?? 1);
        $page++;
    } while ($page <= min(10, max(1, $pages)));

    $result['records'] = $records;

    return $result;
}

/** "A 203.0.113.7, CNAME example.net" for a message, at most $max entries. */
function cf_records_summary(array $records, int $max = 5): string
{
    $parts = [];
    foreach (array_slice($records, 0, $max) as $record) {
        $parts[] = (string)($record['type'] ?? '') . ' ' . (string)($record['value'] ?? '');
    }
    if ($parts === []) {
        return '';
    }

    $text = implode(', ', $parts);
    if (count($records) > $max) {
        $text .= ' (+' . (count($records) - $max) . ')';
    }

    return $text;
}

/** Reconciles every active name; used by the back office button and the cron entry point. */function cf_reconcile_all(): array
{
    $summary = ['ok' => true, 'checked' => 0, 'changed' => 0, 'failed' => 0, 'messages' => []];

    if (!cf_enabled()) {
        $summary['ok'] = false;
        $summary['messages'][] = 'Automatic publishing is switched off.';

        return $summary;
    }

    $domains = db_all("SELECT * FROM domains WHERE status = 'active' ORDER BY zone ASC, name ASC");
    foreach ($domains as $domain) {
        $summary['checked']++;
        $domainId = (int)$domain['id'];
        $records  = domain_records($domainId);

        if ($records === [] && !empty($domain['reserved'])) {
            // Nothing to publish; a reserved placeholder never exists without records.
            continue;
        }

        $result = cf_publish($domainId, $domain, $records);
        if ($result['ok']) {
            if ($result['created'] > 0 || $result['updated'] > 0 || $result['deleted'] > 0) {
                $summary['changed']++;
            }
        } else {
            $summary['failed']++;
            $summary['ok'] = false;
            $summary['messages'][] = (string)$domain['name'] . ': ' . $result['error'];
        }
    }

    return $summary;
}
