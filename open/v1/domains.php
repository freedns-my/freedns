<?php
declare(strict_types=1);

/**
 * freedns.my - open platform: the names a holder owns.
 *
 *   GET  /open/v1/domains.php                 all of them                  scope: domains
 *   GET  /open/v1/domains.php?name=abc.us.ci  just one (404 when it is not this holder's)
 *   POST /open/v1/domains.php                 register a new name           scope: domains.write
 *        body: name=abc.kz.ci&ip=1.2.3.4  or  {"name":"abc.kz.ci","records":[{"type":"A","value":"1.2.3.4"}]}
 *
 *   Authorization: Bearer <access token>
 *
 * Registration goes through api_domain_create(): the same open suffixes, e-mail verification, quota, name and
 * record validation and publish path as /account/new-domain.php. Merchant accounts keep their unlimited
 * allowances; ordinary accounts keep the normal limits. The API never returns another holder's e-mail.
 */

require dirname(__DIR__, 2) . '/inc/bootstrap.php';

if (op_unavailable()) {
    op_error('temporarily_unavailable', 'The open platform is not set up yet.', 503);
}

$input  = op_input();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    op_error('method_not_allowed', 'Use GET to read names or POST to register a new one.', 405);
}

$plain = op_token_from_request($input);
if ($plain === '') {
    header('WWW-Authenticate: Bearer realm="freedns.my"');
    op_error('invalid_token', 'Send the access token: Authorization: Bearer <token>.', 401);
}

$write  = $method === 'POST';
$reason = '';
$auth   = op_token_verify($plain, $write ? 'domains.write' : 'domains', $reason);
if ($auth === null) {
    if ($reason === 'insufficient_scope') {
        header('WWW-Authenticate: Bearer realm="freedns.my", error="insufficient_scope"');
        op_error('insufficient_scope', $write
            ? 'This token may not register names (the domains.write scope is needed).'
            : 'This token may not read the names of this account (the domains scope is needed).', 403);
    }
    header('WWW-Authenticate: Bearer realm="freedns.my", error="invalid_token"');
    op_error('invalid_token', 'The access token is unknown, expired or revoked.', 401);
}

$user = $auth['user'];

/** One name, in the shape the platform promises. */
$shape = static function (array $domain): array {
    return api_domain_shape($domain) + ['reserved' => (int)($domain['reserved'] ?? 0) === 1];
};

if ($write) {
    $appName = (string)($auth['app']['name'] ?? 'OAuth application');
    $created = api_domain_create($user, $input, 'open platform app "' . $appName . '"');
    if (empty($created['ok'])) {
        op_error(
            (string)($created['error'] ?? 'registration_failed'),
            (string)($created['message'] ?? 'The name could not be created.'),
            (int)($created['status'] ?? 400)
        );
    }

    $domainId = (int)($created['domain_id'] ?? 0);
    if ($domainId > 0) {
        log_action('open_domain_create', 'domain', $domainId,
            'Created via ' . $appName . ' (' . (string)($auth['app']['client_id'] ?? '') . ') from ' . client_ip());
    }

    op_send([
        'ok'        => true,
        'created'   => true,
        'domain_id' => $domainId,
        // Instant registrations are never reserved-label allocations. Return the
        // already owner/generation-checked snapshot instead of reloading by ID.
        'domain'    => isset($created['domain']) ? $created['domain'] + ['reserved' => false] : null,
        'records'   => $created['records'] ?? [],
    ]);
}

$wanted = trim((string)($_GET['name'] ?? ($_GET['domain'] ?? ($input['name'] ?? ($input['domain'] ?? '')))));
if ($wanted !== '') {
    $domain = api_domain_of_user($user, $wanted);
    if ($domain === null) {
        op_error('nohost', 'This account holds no name called "' . $wanted . '".', 404);
    }
    op_send(['ok' => true, 'domain' => $shape($domain)]);
}

$out = [];
foreach (user_domains($user) as $domain) {
    $out[] = $shape($domain);
}

op_send(['ok' => true, 'count' => count($out), 'domains' => $out]);
