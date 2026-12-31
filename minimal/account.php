<?php
declare(strict_types=1);

/**
 * freedns.my - 极简UI (Minimal UI): the domain list, laid out like the registrar console.
 *
 *   Domains  USERNAME : Password  Two-Factor  Information  [Logout]
 *   ------------------------------------------------------------------
 *   [ New Domain ]
 *
 *   Domain      Created   Updated   DNSSEC   Flags
 *   a.kz.ci     ...       ...       ...      ...
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/minimal.php';

fd_start_session();
$do = strtolower(trim((string)($_GET['do'] ?? '')));

if ($do === 'logout') {
    user_logout();
    if (function_exists('flash')) {
        flash('Signed out.', 'ok');
    }
    header('Location: ' . minimal_url('index.php'), true, 302);
    exit;
}

$user = minimal_require_user();

$domains = db_all(
    'SELECT * FROM domains WHERE LOWER(registrant_email) = LOWER(?) ORDER BY name ASC',
    [(string)$user['email']]
);

$dnssecReady = false;
try {
    $dnssecReady = db_one("SHOW COLUMNS FROM domains LIKE 'dnssec'") !== null;
} catch (Throwable $e) {
    $dnssecReady = false;
}

minimal_head('Domains — 极简UI');
minimal_bar($user, 'domains');
minimal_new_domain_button();
?>
<h1>Your domains</h1>

<?php if ($do === 'info'): ?>
<h2>Information</h2>
<table>
  <tr><th>Handle</th><td><?= h((string)$user['username']) ?></td></tr>
  <tr><th>E-mail</th><td><?= h((string)$user['email']) ?></td></tr>
  <tr><th>Status</th><td><?= h((string)$user['status']) ?></td></tr>
  <tr><th>Registered</th><td><?= h((string)($user['created_at'] ?? '')) ?></td></tr>
</table>
<p class="small">
  <a href="<?= h(url('account/profile.php')) ?>">Change the details</a> &middot;
  <a href="<?= h(url('account/security.php')) ?>">Two-factor authentication</a> &middot;
  <a href="<?= h(url('account/forgot.php')) ?>">Password reset</a>
</p>
<?php else: ?>

<?php if ($domains === []): ?>
<p>No domains in this handle yet. Use <b>New Domain</b> above to request one.</p>
<?php else: ?>
<table>
  <tr>
    <th>Domain</th>
    <th>Created</th>
    <th>Updated</th>
    <th>DNSSEC</th>
    <th>Flags</th>
  </tr>
  <?php foreach ($domains as $d): ?>
  <tr>
    <td><a href="<?= h(url('account/manage.php')) ?>?id=<?= (int)$d['id'] ?>"><?= h((string)$d['name']) ?></a></td>
    <td><?= h(substr((string)($d['created_at'] ?? ''), 0, 10)) ?></td>
    <td><?= h(substr((string)($d['updated_at'] ?? $d['created_at'] ?? ''), 0, 10)) ?></td>
    <td><?= $dnssecReady && !empty($d['dnssec']) ? 'yes' : '-' ?></td>
    <td><?= h(minimal_status_flag((string)$d['status'])) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<p class="small">
  A domain shows <b>REVIEW</b> or <b>REFUSED</b> when the provider would not accept it; the name stays in the
  list so you can see what happened. <a href="<?= h(url('account/new-domain.php')) ?>">Request another</a>.
</p>
<?php endif; ?>
<?php
minimal_foot();
