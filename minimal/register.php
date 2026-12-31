<?php
declare(strict_types=1);

/**
 * freedns.my - 极简UI (Minimal UI): "New Domain".
 *
 * The old EU.org-style form wrote a domain row, activated it and delegated it to arbitrary name servers
 * on its own. That path bypassed the registry's current validation, quotas and review rules, so this
 * entry now hands over to the current new-domain form instead. Every interface therefore shares one
 * registration path.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/minimal.php';

fd_start_session();

if (minimal_user() === null) {
    $newDomain = (string)(parse_url(url('account/new-domain.php'), PHP_URL_PATH) ?: '/account/new-domain.php');
    header(
        'Location: ' . minimal_url('login.php') . '?next=' . rawurlencode($newDomain),
        true,
        302
    );
    exit;
}

header('Location: ' . url('account/new-domain.php'), true, 302);
exit;
