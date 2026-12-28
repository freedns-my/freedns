<?php
declare(strict_types=1);

/**
 * freedns.my - the HTTP API.
 *
 *   GET  api.php?action=domains
 *   GET  api.php?action=records&domain=myname.us.ci
 *   POST api.php            action=record.add | record.update | record.delete
 *                           domain=… name=@ type=A value=1.2.3.4 [index=0]
 *   GET  api.php?action=domain.nameservers&domain=…
 *   POST api.php?action=domain.nameservers&domain=…&nameservers=ns1.example.com,ns2.example.com
 *                           (or clear=1; external name servers only, no glue)
 *   POST api.php?action=domain.create
 *                           name=myname.kz.ci&ip=1.2.3.4  (or records=[…]; see account/api.php)
 *
 * Authorisation: "Authorization: Bearer <token>" (or ?token= / X-API-Key for simple clients).
 * Every answer is JSON and mentions the reason of a failure in words.
 */

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!api_enabled()) {
    api_fail('api_disabled', 'The API is switched off or its table is missing.', 503);
}

// Deliberate downtime ("下架维护"): answer 503 with the operator's own note and an expected return time, so a
// client can tell "you are wrong" apart from "we are down" and back off instead of retrying hard.
if (api_maint_on()) {
    $until = api_maint_until();
    header('Retry-After: 3600');
    api_fail(
        'maintenance',
        api_maint_note() . ($until !== '' ? ' (' . (is_zh() ? '预计恢复：' : 'Expected back: ') . $until . ')' : ''),
        503
    );
}

$user = api_current_user();
if ($user === null) {
    api_fail('badauth', 'Send a valid token: Authorization: Bearer <token>.', 401);
}
/*
 * The console stores status as a word ("pending", "active", "suspended"). The line here used to cast it to a
 * number, and (int)'active' is 0 - so every account, including a perfectly good one, was refused with "This
 * account is disabled": a valid key could never be used at all. Compare the word, and say which case it is,
 * because an account whose e-mail is not confirmed yet is not a suspended one.
 */
if (quota_columns_ready()) {
    $fdStatus = strtolower((string)($user['status'] ?? 'active'));
    if ($fdStatus === '0') {
        $fdStatus = 'pending';   // rows written before the words were introduced
    } elseif ($fdStatus === '1') {
        $fdStatus = 'active';
    }
    if ($fdStatus === 'suspended') {
        api_fail('account_suspended', 'This account is suspended.', 403);
    }
    if ($fdStatus !== 'active') {
        api_fail('account_pending',
            'This account is not active yet: open the link in the confirmation e-mail first.', 403);
    }
}

/* A blocklisted account stops working through the API too, not only in the console. */
if (function_exists('blocklist_ready') && blocklist_ready() && function_exists('blocklist_lookup')
    && !(function_exists('user_is_suspended') && user_is_suspended($user))) {
    $fdBlocked = blocklist_lookup('email', (string)($user['email'] ?? ''));
    if ($fdBlocked !== null) {
        api_fail('account_blocked', 'This account is not covered by this service.', 403);
    }
}

/* Per-account API allowance (default 5000 requests/minute; a merchant can have its own limit). */
if (function_exists('fd_api_rate_gate')) {
    fd_api_rate_gate($user);
}

$input  = api_input();
$action = strtolower(trim((string)($_REQUEST['action'] ?? ($input['action'] ?? 'domains'))));

if ($action === 'me') {
    api_send(['ok' => true, 'account' => ['username' => (string)$user['username'], 'email' => (string)$user['email']]]);
}

if ($action === 'domains') {
    api_send(['ok' => true, 'domains' => api_domains_of($user)]);
}

/* Register a name: the same validation, limits and publish path as account/new-domain.php. */
if (in_array($action, ['domain.create', 'domains.create', 'domain.add'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        api_fail('method', 'Creating a name needs POST.', 405);
    }
    $created = api_domain_create($user, $input, 'API token');
    if (empty($created['ok'])) {
        $payload = [
            'ok'      => false,
            'error'   => (string)($created['error'] ?? 'registration_failed'),
            'message' => (string)($created['message'] ?? 'The name could not be created.'),
        ];
        if (!empty($created['errors'])) {
            $payload['errors'] = $created['errors'];
        }
        if (isset($created['domain_id'])) {
            $payload['domain_id'] = (int)$created['domain_id'];
        }
        if (array_key_exists('domain', $created)) {
            $payload['domain'] = $created['domain'];
        }
        api_send($payload, (int)($created['status'] ?? 400));
    }
    api_send([
        'ok'        => true,
        'created'   => true,
        'message'   => (string)($created['message'] ?? 'The name is registered and published.'),
        'domain_id' => (int)($created['domain_id'] ?? 0),
        'domain'    => $created['domain'] ?? null,
        'records'   => $created['records'] ?? [],
    ]);
}

/* Retry publishing a reservation that is still pending after a provider failure. */
if ($action === 'domain.retry') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        api_fail('method', 'Retrying a name needs POST.', 405);
    }
    $retried = api_domain_retry($user, $input);
    if (empty($retried['ok'])) {
        $payload = [
            'ok'      => false,
            'error'   => (string)($retried['error'] ?? 'publish_failed'),
            'message' => (string)($retried['message'] ?? 'The name could not be published.'),
        ];
        if (isset($retried['domain_id'])) {
            $payload['domain_id'] = (int)$retried['domain_id'];
        }
        if (array_key_exists('domain', $retried)) {
            $payload['domain'] = $retried['domain'];
        }
        api_send($payload, (int)($retried['status'] ?? 400));
    }
    api_send([
        'ok'        => true,
        'retried'   => true,
        'message'   => (string)($retried['message'] ?? 'The name is published and active.'),
        'domain_id' => (int)($retried['domain_id'] ?? 0),
        'domain'    => $retried['domain'] ?? null,
        'records'   => $retried['records'] ?? [],
    ]);
}

/*
 * Name-server delegation. NS is not an ordinary record row: setting it takes the registry's own
 * records down and marks the name as delegated. The operation therefore goes through ns_validate()/
 * ns_apply()/ns_clear() - the same code the console uses - instead of record.*.
 */
if (in_array($action, ['domain.nameservers', 'domains.nameservers', 'domain.ns', 'nameservers'], true)) {
    $wanted = trim((string)($_REQUEST['domain'] ?? ($input['domain'] ?? ($input['name'] ?? ($_REQUEST['name'] ?? '')))));
    $domain = api_domain_of_user($user, $wanted);
    if ($domain === null) {
        api_fail('nohost', 'That name does not belong to this account.', 404);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        api_send([
            'ok'          => true,
            'domain'      => (string)$domain['name'],
            'state'       => api_nameserver_state($domain),
            'domain_info' => api_domain_shape($domain),
        ]);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        api_fail('method', 'Changing name servers needs POST.', 405);
    }
    $changed = api_domain_nameservers($domain, $input, 'API token');
    if (empty($changed['ok'])) {
        api_fail((string)$changed['error'], (string)$changed['message'], (int)$changed['status']);
    }
    $state = (array)$changed['state'];
    api_send([
        'ok'           => true,
        'message'      => (string)$changed['message'],
        'cleared'      => !empty($changed['cleared']),
        'domain'       => (string)$changed['domain']['name'],
        'delegated'    => !empty($state['delegated']),
        'nameservers'  => $state['nameservers'],
        'domain_info'  => $changed['shape'],
    ]);
}

if (!in_array($action, ['records', 'record.add', 'record.update', 'record.delete'], true)) {
    api_fail('unknown_action', 'Known actions: me, domains, domain.create, domain.retry, domain.nameservers, records, record.add, record.update, record.delete.');
}

$wanted = trim((string)($_REQUEST['domain'] ?? $input['domain'] ?? ''));
$domain = api_domain_of_user($user, $wanted);
if ($domain === null) {
    api_fail('nohost', 'That name does not belong to this account.', 404);
}

if ($action === 'records') {
    api_send([
        'ok'      => true,
        'domain'  => (string)$domain['name'],
        'status'  => (string)$domain['status'],
        'proxied' => (int)($domain['proxied'] ?? 0) === 1,
        'records' => api_record_rows($domain),
    ]);
}

// ---- writing ---------------------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_fail('method', 'Changing records needs POST.', 405);
}

$rows  = [];
$before = domain_records((int)$domain['id']);
foreach ($before as $row) {
    $rows[] = [
        'name'    => normalize_record_sub((string)($row['sub'] ?? ($row['name'] ?? '')), (string)$domain['name']),
        'type'    => strtoupper((string)($row['type'] ?? '')),
        'value'   => (string)($row['value'] ?? ''),
        'ttl'     => (int)($row['ttl'] ?? 3600),
        'proxied' => (int)($row['proxied'] ?? 0),
    ];
}

$sub   = (string)($input['name'] ?? $_REQUEST['name'] ?? '@');
$sub   = normalize_record_sub($sub, (string)$domain['name']);
$type  = strtoupper(trim((string)($input['type'] ?? $_REQUEST['type'] ?? '')));
$value = (string)($input['value'] ?? $_REQUEST['value'] ?? '');

if ($action === 'record.add') {
    if ($type === '' || $value === '') {
        api_fail('missing', 'name (optional), type and value are required.');
    }
    $rows[] = ['name' => $sub, 'type' => $type, 'value' => $value];
}

if ($action === 'record.update' || $action === 'record.delete') {
    $rawIndex = $input['index'] ?? ($_REQUEST['index'] ?? null);
    if ($rawIndex === null || (is_scalar($rawIndex) && trim((string)$rawIndex) === '')) {
        $index = -1;
    } elseif (!is_scalar($rawIndex) || preg_match('/^\d+$/', trim((string)$rawIndex)) !== 1) {
        api_fail('norow', 'index must be a non-negative integer (see action=records).', 400);
    } else {
        $index = (int)trim((string)$rawIndex);
    }
    if ($index < 0 || !isset($rows[$index])) {
        api_fail('norow', 'Give the index of the record (see action=records).', 404);
    }
    if ($action === 'record.delete') {
        array_splice($rows, $index, 1);
    } else {
        if ($type !== '') {
            $rows[$index]['type'] = $type;
        }
        if ($value !== '') {
            $rows[$index]['value'] = $value;
        }
        if (isset($input['name']) || isset($_REQUEST['name'])) {
            $rows[$index]['name'] = $sub;
        }
    }
}

$saved = api_save_records($domain, $rows, $before);
if (!$saved['ok']) {
    $savedStatus = in_array($saved['error'], ['locked', 'frozen', 'changed'], true) ? 409
        : (in_array($saved['error'], ['publish_failed', 'publish_uncertain'], true) ? 502
            : ($saved['error'] === 'self_service_off' ? 403 : 400));
    api_fail($saved['error'], $saved['message'], $savedStatus);
}

api_send(['ok' => true, 'message' => $saved['message'], 'records' => $saved['records']]);
