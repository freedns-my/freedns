<?php
declare(strict_types=1);

/**
 * freedns.my - open platform: name-server delegation (custom NS) of one name.
 *
 *   GET    /open/v1/nameservers.php?name=abc.xyz.ci                          scope: domains
 *   POST   /open/v1/nameservers.php?name=abc.xyz.ci  nameservers=ns1.a,ns2.b [glue=ns1.abc.xyz.ci=203.0.113.7]
 *                                                                             scope: nameservers.write
 *   POST   /open/v1/nameservers.php?name=abc.xyz.ci  clear=1                  scope: nameservers.write
 *   DELETE /open/v1/nameservers.php?name=abc.xyz.ci                          scope: nameservers.write
 *
 * This goes through exactly the same function as the console (api_domain_nameservers -> ns_validate/
 * ns_apply/ns_clear), so the 2-4 name-server rule, glue, suffix/provider checks, immediate publish and
 * the "records go down while delegated" rule are all the same. Reading the current state only needs the
 * domains scope; changing it needs the separate nameservers.write scope.
 */

require dirname(__DIR__, 2) . '/inc/bootstrap.php';

if (op_unavailable()) {
    op_error('temporarily_unavailable', 'The open platform is not set up yet.', 503);
}

$input  = op_input();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$write  = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);

$plain = op_token_from_request($input);
if ($plain === '') {
    header('WWW-Authenticate: Bearer realm="freedns.my"');
    op_error('invalid_token', 'Send the access token: Authorization: Bearer <token>.', 401);
}

$reason = '';
$auth = op_token_verify($plain, $write ? 'nameservers.write' : 'domains', $reason);
if ($auth === null) {
    if ($reason === 'insufficient_scope') {
        header('WWW-Authenticate: Bearer realm="freedns.my", error="insufficient_scope"');
        op_error('insufficient_scope', $write
            ? 'This token may not change name servers (the nameservers.write scope is needed).'
            : 'This token may not read names (the domains scope is needed).', 403);
    }
    header('WWW-Authenticate: Bearer realm="freedns.my", error="invalid_token"');
    op_error('invalid_token', 'The access token is unknown, expired or revoked.', 401);
}

$user = $auth['user'];

/** A scalar field from the query string, the form or the JSON body. */
$field = static function (string $name) use ($input): string {
    if (isset($input[$name]) && is_scalar($input[$name])) {
        return trim((string)$input[$name]);
    }
    if (isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name])) {
        return trim((string)$_REQUEST[$name]);
    }

    return '';
};

$name = $field('name');
if ($name === '') {
    $name = $field('domain');
}
if ($name === '') {
    op_error('missing', 'Give the name: ?name=abc.xyz.ci (see /open/v1/domains.php).');
}

$domain = api_domain_of_user($user, $name);
if ($domain === null) {
    op_error('nohost', 'This account holds no name called "' . $name . '".', 404);
}

if ($write === false) {
    op_send([
        'ok'          => true,
        'domain'      => (string)$domain['name'],
        'state'       => api_nameserver_state($domain),
        'domain_info' => api_domain_shape($domain),
    ]);
}

if ($method === 'DELETE') {
    $input['clear'] = true;
}

$changed = api_domain_nameservers($domain, $input, 'OAuth app "' . (string)($auth['app']['name'] ?? 'OAuth application') . '"');
if (empty($changed['ok'])) {
    $status = (int)($changed['status'] ?? 422);
    if ($status === 400) {
        $status = 422;
    }
    op_error((string)$changed['error'], (string)$changed['message'], $status);
}

log_action('open_nameserver_write', 'domain', (int)$domain['id'],
    $method . ' by ' . (string)$auth['app']['name'] . ' (' . (string)$auth['app']['client_id'] . ')');

$state = (array)$changed['state'];
op_send([
    'ok'           => true,
    'action'       => strtolower($method),
    'message'      => (string)$changed['message'],
    'cleared'      => !empty($changed['cleared']),
    'domain'       => (string)$changed['domain']['name'],
    'delegated'    => !empty($state['delegated']),
    'nameservers'  => $state['nameservers'],
    'glue'         => $state['glue'],
    'domain_info'  => $changed['shape'],
]);
