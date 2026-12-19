<?php
declare(strict_types=1);

/**
 * freedns.my - the user API: tokens of a console account manage that account's own records.
 *
 * Answers are JSON. A token is shown once and stored as a hash, so a lost token is replaced, never
 * recovered. Everything the API does goes through the same validation and publishing path as the console.
 */

function api_table_ready(): bool
{
    if (isset($GLOBALS['FD_API_TABLE'])) {
        return (bool)$GLOBALS['FD_API_TABLE'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'api\\_tokens'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_API_TABLE'] = $ready;

    return $ready;
}

function api_enabled(): bool
{
    return api_table_ready() && setting_bool('api_enabled', true);
}

function api_hash(string $token): string
{
    return hash('sha256', $token);
}

/* ------------------------------------------------------------------ *
 * Tokens                                                              *
 * ------------------------------------------------------------------ */

/** @return array{token: string, id: int} */
function api_token_create(int $userId, string $label): array
{
    $token = 'fd_' . bin2hex(random_bytes(20));
    db_query(
        'INSERT INTO api_tokens (user_id, label, token_hash, token_hint, created_at) VALUES (?, ?, ?, ?, NOW())',
        [$userId, $label === '' ? null : $label, api_hash($token), substr($token, -6)]
    );
    $id = (int)db()->lastInsertId();
    log_action('api_token_created', 'user', $userId, 'API token #' . $id . ' created');

    return ['token' => $token, 'id' => $id];
}

function api_tokens_of(int $userId): array
{
    if (!api_table_ready()) {
        return [];
    }

    return db_all('SELECT * FROM api_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$userId]);
}

function api_token_revoke(int $userId, int $id): bool
{
    if (!api_table_ready()) {
        return false;
    }

    $row = db_one('SELECT id FROM api_tokens WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$id, $userId]);
    if ($row === null) {
        return false;
    }
    db_query('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ?', [$id]);
    log_action('api_token_revoked', 'user', $userId, 'API token #' . $id . ' revoked');

    return true;
}

/** The account behind a request, or null. */
function api_current_user(): ?array
{
    if (!api_enabled()) {
        return null;
    }

    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key])) {
            $header = (string)$_SERVER[$key];
            break;
        }
    }
    if ($header === '' && !empty($_SERVER['HTTP_X_API_KEY'])) {
        $header = 'Bearer ' . (string)$_SERVER['HTTP_X_API_KEY'];
    }
    if ($header === '' && isset($_REQUEST['token'])) {
        $header = 'Bearer ' . (string)$_REQUEST['token'];
    }
    if (stripos($header, 'bearer ') !== 0) {
        return null;
    }

    $token = trim(substr($header, 7));
    if ($token === '') {
        return null;
    }

    $row = db_one('SELECT * FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL LIMIT 1', [api_hash($token)]);
    if ($row === null) {
        return null;
    }

    db_query('UPDATE api_tokens SET calls = calls + 1, last_used_at = NOW(), last_ip = ? WHERE id = ?',
        [client_ip(), (int)$row['id']]);

    return db_one('SELECT * FROM users WHERE id = ?', [(int)$row['user_id']]);
}

/* ------------------------------------------------------------------ *
 * Answers                                                             *
 * ------------------------------------------------------------------ */

function api_send(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit;
}

function api_fail(string $code, string $message, int $status = 400): void
{
    api_send(['ok' => false, 'error' => $code, 'message' => $message], $status);
}

/** The request body, from JSON or from a normal form. */
function api_input(): array
{
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'json')) {
        $raw  = file_get_contents('php://input');
        $data = $raw === false ? null : json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    return $_POST;
}

/* ------------------------------------------------------------------ *
 * Resources                                                           *
 * ------------------------------------------------------------------ */

/** One name in the shape the API answers with (used by the list and by domain.create). */
function api_domain_shape(array $domain): array
{
    $records = 0;
    try {
        $records = count(domain_records((int)($domain['id'] ?? 0)));
    } catch (Throwable $e) {
        $records = 0;
    }

    return [
        'name'      => (string)($domain['name'] ?? ''),
        'status'    => (string)($domain['status'] ?? ''),
        'zone'      => (string)($domain['zone'] ?? ''),
        'label'     => (string)($domain['label'] ?? ''),
        'proxied'   => (int)($domain['proxied'] ?? 0) === 1,
        'delegated' => (int)($domain['delegated'] ?? 0) === 1,
        'nameservers' => function_exists('ns_of_domain') ? ns_of_domain($domain) : [],
        'glue'      => (object)(function_exists('ns_glue_of_domain') ? ns_glue_of_domain($domain) : []),
        'records'   => $records,
        'created_at' => (string)($domain['created_at'] ?? ''),
    ];
}

function api_domains_of(array $user): array
{
    $out = [];
    foreach (user_domains($user) as $domain) {
        $out[] = api_domain_shape($domain);
    }

    return $out;
}

function api_domain_of_user(array $user, string $name): ?array
{
    $name = strtolower(trim($name));
    if ($name === '') {
        return null;
    }
    foreach (user_domains($user) as $domain) {
        if (strtolower((string)$domain['name']) === $name) {
            return $domain;
        }
    }

    return null;
}

/** The delegation state of one name: what the console and the API both report. */
function api_nameserver_state(array $domain): array
{
    $id   = (int)($domain['id'] ?? 0);
    $zone = (string)($domain['zone'] ?? '');
    $glue = function_exists('ns_glue_of_domain') ? ns_glue_of_domain($domain) : [];

    return [
        'delegated'                => function_exists('ns_domain_delegated')
            ? ns_domain_delegated($id)
            : ((int)($domain['delegated'] ?? 0) === 1),
        'nameservers'              => function_exists('ns_of_domain') ? ns_of_domain($domain) : [],
        'glue'                     => $glue === [] ? new stdClass() : $glue,
        'zone_allows_nameservers'  => function_exists('ns_zone_allows') && ns_zone_allows($zone),
        'zone_dns_frozen'          => function_exists('zone_dns_frozen') && zone_dns_frozen($zone),
    ];
}

/** True for the values a client may send as a boolean flag (clear=1, true, yes, on). */
function api_flag($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int)$value !== 0;
    }
    if (is_string($value)) {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'y'], true);
    }

    return false;
}

/**
 * A scalar or a list of scalars as a flat list of non-empty strings.
 *
 * Accepts a JSON array, a form array (nameservers[]=...), or one string separated by commas,
 * semicolons or whitespace.
 *
 * @return string[]
 */
function api_string_list($value): array
{
    $out = [];
    $add = static function ($item) use (&$out): void {
        if (is_array($item)) {
            foreach ($item as $one) {
                if (is_scalar($one)) {
                    $one = trim((string)$one);
                    if ($one !== '') {
                        $out[] = $one;
                    }
                }
            }

            return;
        }
        if (!is_scalar($item)) {
            return;
        }
        foreach (preg_split('/[\s,;]+/', trim((string)$item)) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }
    };

    if (is_array($value)) {
        foreach ($value as $item) {
            $add($item);
        }
    } else {
        $add($value);
    }

    return $out;
}

/**
 * Glue addresses in any of the shapes the API accepts.
 *
 *   "ns1.example.com=203.0.113.7\nns1.example.com=2001:db8::7"
 *   ["ns1.example.com=203.0.113.7"]
 *   ["ns1.example.com" => "203.0.113.7"]
 *   [{"host":"ns1.example.com","value":"203.0.113.7"}]
 *
 * Returns two parallel lists, the shape ns_validate() expects.
 *
 * @return array{0: string[], 1: string[]}
 */
function api_glue_pairs($raw): array
{
    $hosts = [];
    $values = [];
    $add = static function (string $host, $value) use (&$hosts, &$values): void {
        $host = trim($host, " \t\n\r.");
        if ($host === '' || $value === null || $value === '') {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $one) {
                if (is_scalar($one)) {
                    $one = trim((string)$one);
                    if ($one !== '') {
                        $hosts[] = $host;
                        $values[] = $one;
                    }
                }
            }

            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        foreach (preg_split('/[\s,;]+/', trim((string)$value)) ?: [] as $one) {
            $one = trim($one);
            if ($one !== '') {
                $hosts[] = $host;
                $values[] = $one;
            }
        }
    };
    $addLine = static function (string $line) use ($add): void {
        if (str_contains($line, '=')) {
            [$host, $value] = explode('=', $line, 2);
            $add($host, $value);
        }
    };

    if (is_string($raw)) {
        foreach (preg_split('/[\r\n]+/', $raw) ?: [] as $line) {
            $addLine(trim($line));
        }

        return [$hosts, $values];
    }
    if (!is_array($raw)) {
        return [$hosts, $values];
    }

    foreach ($raw as $key => $value) {
        if (is_int($key)) {
            if (is_string($value)) {
                $addLine(trim($value));
            } elseif (is_array($value)) {
                $host = (string)($value['host'] ?? $value['name'] ?? $value['ns'] ?? '');
                $ips  = $value['value'] ?? $value['ip'] ?? $value['address'] ?? $value['ips'] ?? null;
                if ($host !== '') {
                    $add($host, $ips);
                }
            }
        } else {
            /* Associative JSON object / glue[host]=address form. */
            $add((string)$key, $value);
        }
    }

    return [$hosts, $values];
}

/**
 * Changes (or clears) the delegation of one name through the same validation and publish path as
 * account/nameservers.php. NS records are a property of the name, not ordinary rows: setting them
 * takes the registry's own records down, and while delegated action=record.* refuses changes.
 *
 * @return array{ok: bool, error: string, message: string, status: int, cleared?: bool, domain?: array, state?: array, shape?: array}
 */
function api_domain_nameservers(array $domain, array $input, string $source = 'API token'): array
{
    $fail = static fn(string $error, string $message, int $status = 400): array
        => ['ok' => false, 'error' => $error, 'message' => $message, 'status' => $status];

    $id   = (int)($domain['id'] ?? 0);
    $name = (string)($domain['name'] ?? '');
    $zone = (string)($domain['zone'] ?? '');

    if (!function_exists('ns_columns_ready') || !ns_columns_ready()
        || !function_exists('ns_validate') || !function_exists('ns_apply') || !function_exists('ns_clear')) {
        return $fail('ns_unavailable', 'Name-server delegation is not available on this installation.', 503);
    }
    if ($id <= 0 || $name === '') {
        return $fail('nohost', 'That name does not belong to this account.', 404);
    }
    if ((string)($domain['status'] ?? '') !== 'active') {
        return $fail('not_active', 'Only an active name can change its name servers.', 409);
    }
    if (function_exists('zone_dns_frozen') && zone_dns_frozen($zone)) {
        return $fail('frozen', 'DNS is frozen for this suffix; name servers are view-only.', 409);
    }
    if (function_exists('transfer_domain_locked') && transfer_domain_locked($id)) {
        return $fail('locked', 'A transfer is running for this name.', 409);
    }

    $rawNs = $input['nameservers'] ?? $input['ns'] ?? $input['nameserver']
        ?? ($_REQUEST['nameservers'] ?? $_REQUEST['ns'] ?? $_REQUEST['nameserver'] ?? null);
    $clearRaw = $input['clear'] ?? ($_REQUEST['clear'] ?? null);
    $clear = api_flag($clearRaw);

    $names = [];
    if ($rawNs !== null && !$clear) {
        $names = api_string_list($rawNs);
        if ($names === []) {
            /* nameservers=[] / nameservers= is the explicit "go back to the registry's DNS" form. */
            $clear = true;
        }
    }
    if (!$clear && $rawNs === null) {
        return $fail('missing', 'Give nameservers (2-4 host names) or clear=1.', 400);
    }

    if ($clear) {
        if (!ns_domain_delegated($id)) {
            $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$id]) ?? $domain;

            return [
                'ok' => true, 'error' => '', 'status' => 200, 'cleared' => false,
                'message' => 'This name already answers through this registry\'s DNS.',
                'domain' => $fresh, 'state' => api_nameserver_state($fresh), 'shape' => api_domain_shape($fresh),
            ];
        }
        $result = ns_clear($domain);
        if (empty($result['ok'])) {
            return $fail('clear_failed', (string)($result['error'] ?? 'The delegation could not be removed.'), 502);
        }
        log_action('api_nameservers', 'domain', $id, $name . ': API cleared the delegation');
        $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$id]) ?? $domain;

        return [
            'ok' => true, 'error' => '', 'status' => 200, 'cleared' => true,
            'message' => 'The name answers through this registry again; its records must be entered again.',
            'domain' => $fresh, 'state' => api_nameserver_state($fresh), 'shape' => api_domain_shape($fresh),
        ];
    }

    if (!ns_zone_allows($zone)) {
        return $fail('ns_not_allowed', t('val.ns_zone_off'), 400);
    }
    if (!publish_zone_ready($zone)) {
        return $fail('publish_unavailable', t('val.ns_publish'), 503);
    }
    $provider = function_exists('publish_provider') ? publish_provider($zone) : '';
    $types    = function_exists('provider_record_types_for') ? provider_record_types_for((string)$provider) : [];
    if ($provider !== '' && !in_array('NS', $types, true)) {
        return $fail('provider_cannot_publish_ns',
            t('val.ns_provider', function_exists('publish_provider_label') ? publish_provider_label((string)$provider) : $provider),
            400);
    }

    $glueRaw = $input['glue'] ?? ($_REQUEST['glue'] ?? null);
    [$glueHosts, $glueValues] = api_glue_pairs($glueRaw);
    $check = ns_validate($domain, $names, $glueHosts, $glueValues);
    if (empty($check['ok'])) {
        return $fail('invalid_nameservers', (string)($check['error'] ?? 'Invalid name servers.'), 400);
    }

    $result = ns_apply($domain, (string)$check['nameservers'], (string)$check['glue']);
    if (empty($result['ok'])) {
        return $fail('publish_failed', (string)($result['error'] ?? 'The name servers could not be published.'), 502);
    }

    log_action('api_nameservers', 'domain', $id,
        $name . ': API delegated to ' . str_replace("\n", ', ', (string)$check['nameservers']));
    $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$id]) ?? $domain;

    return [
        'ok' => true, 'error' => '', 'status' => 200, 'cleared' => false,
        'message' => 'The name is delegated to those name servers; the registry\'s records were taken down.',
        'domain' => $fresh, 'state' => api_nameserver_state($fresh), 'shape' => api_domain_shape($fresh),
    ];
}

/** The records of a name in the shape the API speaks. */
function api_record_rows(array $domain): array
{
    $out = [];
    foreach (domain_records((int)$domain['id']) as $index => $row) {
        $sub = (string)($row['sub'] ?? ($row['name'] ?? ''));
        $out[] = [
            'index' => $index,
            'name'  => record_sub_display(normalize_record_sub($sub, (string)$domain['name'])),
            'type'  => strtoupper((string)($row['type'] ?? '')),
            'value' => (string)($row['value'] ?? ''),
            'ttl'   => (int)($row['ttl'] ?? 3600),
        ];
    }

    return $out;
}

/** Read a scalar field from the JSON/form body, falling back to the query string. */
function api_request_field(array $input, string $key): string
{
    if (array_key_exists($key, $input) && is_scalar($input[$key])) {
        return trim((string)$input[$key]);
    }
    if (isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key])) {
        return trim((string)$_REQUEST[$key]);
    }

    return '';
}

/**
 * Turn the record part of a domain.create request into the apex rows instant_validate_new() expects.
 *
 * Accepted shapes:
 *   records: [{"name":"@","type":"A","value":"1.2.3.4","ttl":300}, ...]   (or a single object, or JSON text)
 *   ip / ipv4 (one or many), ipv6 (one or many), cname, txt                (convenience; apex only)
 *   type + value                                                           (one apex record)
 *
 * @return array{records: array<int,array<string,mixed>>, errors: array<int,string>}
 */
function api_create_records(array $input): array
{
    $rows   = [];
    $errors = [];

    $ttlFor = static function (array $row, ?string $raw, string $label) use (&$errors): array {
        if ($raw === null || trim($raw) === '') {
            return $row;
        }
        $raw = strtolower(trim($raw));
        if ($raw === 'auto' || $raw === '1') {
            $row['ttl'] = 1;
        } elseif (ctype_digit($raw) && (int)$raw >= 60 && (int)$raw <= 86400) {
            $row['ttl'] = (int)$raw;
        } else {
            $errors[] = $label . ': ttl must be a number from 60 to 86400, or "auto".';
        }

        return $row;
    };

    $rawRecords = $input['records'] ?? null;
    if ($rawRecords === null && isset($input['record']) && is_array($input['record'])) {
        $rawRecords = [$input['record']];
    }
    if (is_string($rawRecords)) {
        $rawRecords = trim($rawRecords) === '' ? [] : (json_decode($rawRecords, true) ?: []);
    }
    if (is_array($rawRecords) && (isset($rawRecords['type']) || isset($rawRecords['value']) || isset($rawRecords['content']))) {
        $rawRecords = [$rawRecords];
    }
    if (!is_array($rawRecords)) {
        $rawRecords = [];
    }

    foreach ($rawRecords as $i => $item) {
        if (!is_array($item)) {
            $errors[] = 'Record ' . ((int)$i + 1) . ' must be an object with type and value.';
            continue;
        }
        $type = strtoupper(trim((string)($item['type'] ?? 'A')));
        if ($type === '') {
            $type = 'A';
        }
        $value = trim((string)($item['value'] ?? ($item['content'] ?? '')));
        if ($value === '') {
            $errors[] = 'Record ' . ((int)$i + 1) . ' needs a value.';
            continue;
        }
        $row = [
            'sub'   => (string)($item['sub'] ?? ($item['name'] ?? '')),
            'type'  => $type,
            'value' => $value,
        ];
        if (array_key_exists('ttl', $item)) {
            $row = $ttlFor($row, is_scalar($item['ttl']) ? (string)$item['ttl'] : '', 'Record ' . ((int)$i + 1));
        }
        if (in_array($type, ['A', 'AAAA', 'CNAME'], true) && array_key_exists('proxied', $item)) {
            $row['proxied'] = empty($item['proxied']) ? 0 : 1;
        }
        $rows[] = $row;
    }

    /* Convenience shorthands for scripts that just want an A/AAAA/CNAME/TXT apex record. */
    if ($rows === [] && $errors === []) {
        $list = static function ($raw): array {
            if (is_array($raw)) {
                $out = [];
                foreach ($raw as $one) {
                    if (is_scalar($one) && trim((string)$one) !== '') {
                        $out[] = trim((string)$one);
                    }
                }

                return $out;
            }
            if (is_scalar($raw) && trim((string)$raw) !== '') {
                return [trim((string)$raw)];
            }

            return [];
        };
        $split = static function ($raw) use ($list): array {
            $out = [];
            foreach ($list($raw) as $one) {
                foreach (preg_split('/[\s,]+/', $one) ?: [] as $part) {
                    $part = trim($part);
                    if ($part !== '') {
                        $out[] = $part;
                    }
                }
            }

            return $out;
        };
        $add = static function (string $type, array $values, string $sub = '') use (&$rows, &$errors, $ttlFor, $input): void {
            foreach ($values as $value) {
                $row = ['sub' => $sub, 'type' => $type, 'value' => $value];
                if (array_key_exists('ttl', $input)) {
                    $row = $ttlFor($row, is_scalar($input['ttl']) ? (string)$input['ttl'] : '', $type . ' ' . $value);
                }
                if (in_array($type, ['A', 'AAAA', 'CNAME'], true) && array_key_exists('proxied', $input)) {
                    $row['proxied'] = empty($input['proxied']) ? 0 : 1;
                }
                $rows[] = $row;
            }
        };

        $add('A', array_merge($split($input['ip'] ?? null), $split($input['ipv4'] ?? null)));
        $add('AAAA', $split($input['ipv6'] ?? null));
        $add('CNAME', array_slice($list($input['cname'] ?? null), 0, 1));
        $add('TXT', $list($input['txt'] ?? null));

        $type  = strtoupper(api_request_field($input, 'type'));
        $value = api_request_field($input, 'value');
        if ($type !== '' && $value !== '') {
            $sub = api_request_field($input, 'sub');
            if ($sub === '') {
                $sub = api_request_field($input, 'record');
            }
            $add($type, [$value], $sub !== '' ? $sub : '@');
        }
    }

    return ['records' => $rows, 'errors' => $errors];
}

/**
 * Register and publish a name through the same instant pipeline the web console uses.
 *
 * Quotas, e-mail verification, open suffixes, name rules, record validation, provider availability and the
 * publish step are all the same code as /account/new-domain.php. Merchant accounts keep the unlimited
 * allowances they already have; ordinary accounts keep the normal limits.
 *
 * @return array{ok: bool, status: int, error: string, message: string, errors?: array, domain?: array|null, domain_id?: int}
 */
function api_domain_create(array $user, array $input, string $source = 'API token'): array
{
    $fail = static function (string $error, string $message, int $status = 400, array $extra = []): array {
        return array_merge(['ok' => false, 'status' => $status, 'error' => $error, 'message' => $message], $extra);
    };

    /* Query parameters count too: a simple client can put everything in the URL, and GET/query values never
     * win over fields sent in the body. */
    if (is_array($_GET)) {
        foreach ($_GET as $key => $value) {
            if (!array_key_exists($key, $input)) {
                $input[$key] = $value;
            }
        }
    }

    if (!function_exists('instant_enabled') || !function_exists('instant_zones')
        || !function_exists('instant_validate_new') || !function_exists('instant_reserve')
        || !function_exists('instant_publish')) {
        return $fail('registration_unavailable', 'Instant registration is not available on this installation.', 503);
    }
    if (function_exists('maintenance_active') && maintenance_active()) {
        return $fail('maintenance',
            function_exists('maintenance_note') && maintenance_note() !== ''
                ? maintenance_note()
                : 'Registration is paused for maintenance. Try again later.', 503);
    }
    if (!instant_enabled()) {
        return $fail('registration_closed', 'Instant registration is switched off right now. Try again later.', 403);
    }
    if (function_exists('user_email_verified') && !user_email_verified($user)) {
        return $fail('email_unverified', 'Verify the account e-mail address before registering a name.', 403);
    }
    $zones = instant_zones();
    if ($zones === []) {
        return $fail('registration_closed', 'No suffix is open for registration right now.', 403);
    }

    $name    = api_request_field($input, 'name');
    if ($name === '') {
        $name = api_request_field($input, 'domain');
    }
    $labelIn = api_request_field($input, 'label');
    $zoneIn  = strtolower(api_request_field($input, 'zone'));
    if ($name === '' && $labelIn !== '' && $zoneIn !== '') {
        $name = $labelIn . '.' . $zoneIn;
    }
    if ($name === '') {
        return $fail('missing',
            'Give the full name (name=myhost.' . (string)array_key_first($zones) . ') or label=... and zone=....', 400);
    }
    $name = strtolower(rtrim(trim($name), '.'));

    $zone = '';
    foreach (array_keys($zones) as $z) {
        $z = strtolower((string)$z);
        if ($name === $z) {
            $zone = $z;
            break;
        }
        if (str_ends_with($name, '.' . $z) && strlen($z) > strlen($zone)) {
            $zone = $z;
        }
    }
    if ($zone === '') {
        return $fail('zone_unavailable',
            'That suffix is not open for registration. Open suffixes: ' . implode(', ', array_keys($zones)) . '.', 400);
    }
    $label = substr($name, 0, -(strlen($zone) + 1));
    if ($label === '' || $name === $zone) {
        return $fail('invalid',
            'Give a label in front of ' . $zone . ', for example name=myhost.' . $zone . '.', 400);
    }

    /* A previous call may have reserved this name and then failed at the DNS provider. Retrying the same
     * create (or action=domain.retry) publishes that pending reservation instead of reporting it as taken. */
    $existing = db_one('SELECT * FROM domains WHERE name = ? LIMIT 1', [$name]);
    if ($existing !== null && strcasecmp((string)$existing['registrant_email'], (string)($user['email'] ?? '')) === 0
        && (string)$existing['status'] === 'pending') {
        if (filter_var(api_request_field($input, 'retry'), FILTER_VALIDATE_BOOLEAN)) {
            return api_domain_retry($user, ['name' => $name]);
        }

        return $fail('publish_pending',
            'This name is already reserved for your account but is still pending publish. '
            . 'Retry with action=domain.retry (or add retry=1 to this request).',
            409, ['domain_id' => (int)$existing['id'], 'domain' => api_domain_shape($existing)]);
    }

    $parsed = api_create_records($input);
    if ($parsed['errors'] !== []) {
        $unique = array_values(array_unique($parsed['errors']));

        return $fail('invalid_record', implode(' ', $unique), 400, ['errors' => $unique]);
    }
    if ($parsed['records'] === []) {
        return $fail('records_required',
            'Give at least one apex A, AAAA or CNAME record: records=[{"type":"A","value":"1.2.3.4"}], or ip=1.2.3.4 / ipv6=... / cname=....', 400);
    }

    $errors = [];
    $validated = instant_validate_new(['zone' => $zone, 'label' => $label], $user, $zones, $errors, $parsed['records']);
    if ($errors !== []) {
        $errors  = array_values(array_unique($errors));
        $message = implode(' ', $errors);
        $status  = 400;
        $code    = 'invalid';
        $existing = db_one('SELECT status FROM domains WHERE name = ? LIMIT 1', [$name]);
        if ($existing !== null && !in_array((string)$existing['status'], ['rejected', 'deleted'], true)) {
            $status = 409;
            $code   = 'name_taken';
        } elseif (preg_match('/already|taken|registered|duplicate|已被|已被注册|被占用|已存在|占用了/iu', $message)) {
            $status = 409;
            $code   = 'name_taken';
        }

        return $fail($code, $message, $status, ['errors' => $errors]);
    }

    $reserved = instant_reserve($user, $validated);
    if (empty($reserved['ok'])) {
        $message = (string)($reserved['error'] ?? 'The name could not be reserved.');
        $status  = preg_match('/throttl|稍后|try again|rate/iu', $message) ? 429 : 400;
        $code    = preg_match('/already|taken|duplicate|已被|占用/iu', $message) ? 'name_taken' : 'registration_failed';
        if ($code === 'name_taken') {
            $status = 409;
        }

        return $fail($code, $message, $status);
    }

    $domainId = (int)$reserved['domain_id'];
    $published = instant_publish($domainId);
    if (!empty($published['ok'])) {
        $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
        if (function_exists('log_action')) {
            log_action('api_domain_created', 'domain', $domainId,
                (string)$validated['name'] . ' via ' . $source . ' from ' . client_ip());
        }

        return [
            'ok'        => true,
            'status'    => 200,
            'error'     => '',
            'message'   => 'The name is registered and published.',
            'domain_id' => $domainId,
            'domain'    => $fresh === null ? null : api_domain_shape($fresh),
            'records'   => $fresh === null ? [] : api_record_rows($fresh),
        ];
    }

    $short = function_exists('instant_short_error')
        ? instant_short_error((string)($published['error'] ?? ''))
        : (string)($published['error'] ?? 'publishing failed');
    $kind  = (string)($published['kind'] ?? 'temporary');
    $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
    if ($kind === 'conflict') {
        return $fail('publish_conflict', 'The DNS provider refused the name: ' . $short, 409);
    }

    return $fail('publish_failed',
        'The name was reserved but publishing failed: ' . $short
        . ' It is pending; check the console or retry after the operator repairs the provider.',
        502, ['domain_id' => $domainId, 'domain' => $fresh === null ? null : api_domain_shape($fresh)]);
}

/**
 * Retry publishing a reservation this account already holds and that is still pending.
 *
 * @return array{ok: bool, status: int, error: string, message: string, domain?: array|null, records?: array, domain_id?: int}
 */
function api_domain_retry(array $user, array $input): array
{
    $fail = static function (string $error, string $message, int $status = 400, array $extra = []): array {
        return array_merge(['ok' => false, 'status' => $status, 'error' => $error, 'message' => $message], $extra);
    };

    $name = api_request_field($input, 'name');
    if ($name === '') {
        $name = api_request_field($input, 'domain');
    }
    $name = strtolower(rtrim(trim($name), '.'));
    if ($name === '') {
        return $fail('missing', 'Give the name: name=myhost.kz.ci.', 400);
    }
    $domain = api_domain_of_user($user, $name);
    if ($domain === null) {
        return $fail('nohost', 'That name does not belong to this account.', 404);
    }
    if ((string)($domain['status'] ?? '') !== 'pending') {
        return $fail('not_pending', 'That name is not pending (status: ' . (string)($domain['status'] ?? '') . ').', 409);
    }
    if (!function_exists('instant_publish')) {
        return $fail('registration_unavailable', 'Instant registration is not available on this installation.', 503);
    }

    $published = instant_publish((int)$domain['id']);
    if (!empty($published['ok'])) {
        $fresh = db_one('SELECT * FROM domains WHERE id = ?', [(int)$domain['id']]);
        if (function_exists('log_action')) {
            log_action('api_domain_retried', 'domain', (int)$domain['id'],
                $name . ' published via API retry from ' . client_ip());
        }

        return [
            'ok'        => true,
            'status'    => 200,
            'error'     => '',
            'message'   => 'The name is published and active.',
            'domain_id' => (int)$domain['id'],
            'domain'    => $fresh === null ? null : api_domain_shape($fresh),
            'records'   => $fresh === null ? [] : api_record_rows($fresh),
        ];
    }

    $short = function_exists('instant_short_error')
        ? instant_short_error((string)($published['error'] ?? ''))
        : (string)($published['error'] ?? 'publishing failed');
    $fresh = db_one('SELECT * FROM domains WHERE id = ?', [(int)$domain['id']]);
    if ((string)($published['kind'] ?? 'temporary') === 'conflict') {
        return $fail('publish_conflict', 'The DNS provider refused the name: ' . $short, 409);
    }

    return $fail('publish_failed', 'Publishing failed again: ' . $short, 502,
        ['domain_id' => (int)$domain['id'], 'domain' => $fresh === null ? null : api_domain_shape($fresh)]);
}

/** Shorthand used by the examples and the console page. */
function api_example_curl(string $token, string $name): string
{
    $base = rtrim(app_base_url(), '/') . '/api.php';

    return 'curl -H "Authorization: Bearer ' . $token . '" "' . $base . '?action=records&domain=' . $name . '"';
}

/**
 * Writes a change and publishes it, exactly like the console does.
 *
 * @return array{ok: bool, error: string, message: string}
 */
function api_save_records(array $domain, array $rows): array
{
    if (function_exists('setting_bool') && !setting_bool('self_service', true)) {
        return ['ok' => false, 'error' => 'self_service_off',
            'message' => 'Record changes are switched off by the operator right now.'];
    }
    if ((string)$domain['status'] !== 'active') {
        return ['ok' => false, 'error' => 'not_active', 'message' => 'The name is not active (yet).'];
    }
    if (ns_domain_delegated((int)$domain['id'])) {
        return ['ok' => false, 'error' => 'delegated',
            'message' => 'The name answers through its own name servers.'];
    }
    if (transfer_domain_locked((int)$domain['id'])) {
        return ['ok' => false, 'error' => 'locked', 'message' => 'A transfer is running for this name.'];
    }
    if (function_exists('zone_dns_frozen') && zone_dns_frozen((string)$domain['zone'])) {
        return ['ok' => false, 'error' => 'frozen', 'message' => 'DNS is frozen for this suffix; records are view-only.'];
    }

    $proposed = [];
    foreach ($rows as $row) {
        $sub   = normalize_record_sub((string)($row['sub'] ?? ($row['name'] ?? '')), (string)$domain['name']);
        $type  = strtoupper(trim((string)($row['type'] ?? '')));
        $value = normalize_record_value($type, (string)($row['value'] ?? ''));

        $error = record_validation_error($sub, $type, $value, (string)$domain['name']);
        if ($error !== '') {
            return ['ok' => false, 'error' => 'invalid_record', 'message' => $error];
        }
        $new = ['sub' => $sub, 'type' => $type, 'value' => $value];
        if (isset($row['ttl'])) {
            $new['ttl'] = (int)$row['ttl'];
        }
        if (array_key_exists('proxied', $row) && in_array($type, ['A', 'AAAA', 'CNAME'], true)) {
            $new['proxied'] = empty($row['proxied']) ? 0 : 1;
        }
        $proposed[] = $new;
    }

    $validated = validate_record_set($proposed, (string)$domain['name']);
    if (!empty($validated['errors'])) {
        return ['ok' => false, 'error' => 'invalid_set', 'message' => implode(' ', $validated['errors'])];
    }
    $proposed = $validated['records'];

    $domainId = (int)$domain['id'];
    $before   = domain_records($domainId);
    replace_records($domainId, $proposed);
    $published = publish_domain($domainId, $domain);
    if (isset($published['ok']) && !$published['ok']) {
        /* Publishing is outside the DB transaction: put the old set back so a refused change never leaves
         * the console showing records the DNS provider did not accept. */
        try {
            replace_records($domainId, $before);
        } catch (Throwable $e) {
            log_action('api_rollback_failed', 'domain', $domainId,
                'Could not restore records after a failed publish: ' . mb_substr($e->getMessage(), 0, 200));
        }
        log_action('api_publish_failed', 'domain', $domainId,
            'API publish failed for ' . (string)$domain['name'] . ': '
            . mb_substr((string)($published['error'] ?? 'unknown'), 0, 200));

        return ['ok' => false, 'error' => 'publish_failed',
            'message' => (string)($published['error'] ?? 'publishing failed')];
    }

    if (function_exists('drop_pending_changes')) {
        try {
            drop_pending_changes($domainId);
        } catch (Throwable $e) {
            // A stale pending request is worth noting, not worth failing the write over.
        }
    }

    log_action('api_records', 'domain', $domainId,
        'API wrote ' . count($proposed) . ' record(s) for ' . (string)$domain['name']);

    return ['ok' => true, 'error' => '', 'message' => 'Saved and published.'];
}

/* ------------------------------------------------------------------ *
 * Maintenance ("down for maintenance")                                *
 * ------------------------------------------------------------------ */

/** Is the API deliberately taken down? An allow-listed address still gets through. */
function api_maint_on(): bool
{
    if (function_exists('setting_bool') === false || setting_bool('api_maint', false) === false) {
        return false;
    }

    $allow = trim((string)setting('api_maint_allow', ''));
    if ($allow !== '') {
        $ip = function_exists('client_ip') ? (string)client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        foreach (preg_split('/[\s,]+/', $allow) ?: [] as $one) {
            if ($one !== '' && $one === $ip) {
                return false;   // the operator keeps working while everybody else sees the notice
            }
        }
    }

    return true;
}

/** When it is expected back: free text, empty when unknown. */
function api_maint_until(): string
{
    return trim((string)setting('api_maint_until', ''));
}

/** What the caller is told while the API is down, in the reader's language. */
function api_maint_note(): string
{
    $note = trim((string)setting_lang('api_maint_note'));
    if ($note === '') {
        $note = is_zh()
            ? '接口正在维护，暂时无法使用。恢复后你这边不需要改任何设置，请稍后再试。'
            : 'The API is down for maintenance and is temporarily unavailable. Nothing needs changing on your '
              . 'side - please try again later.';
    }

    return $note;
}
