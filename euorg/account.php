<?php
declare(strict_types=1);

/**
 * freedns.my - plain interface: the domain list, laid out like the registrar console.
 *
 *   Domains  USERNAME : Password  Two-Factor  Information  [Logout]
 *   ------------------------------------------------------------------
 *   [ New Domain ]
 *
 *   Domain      Created   Updated   DNSSEC   Flags
 *   a.kz.ci     ...       ...       ...      ...
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/euorg.php';

$user = euorg_require_user();

$do = strtolower(trim((string)($_GET['do'] ?? '')));

if ($do === 'logout') {
    user_logout();
    header('Location: /euorg/index.php', true, 302);
    exit;
}

$domains = db_all(
    'SELECT * FROM domains WHERE registrant_email = ? ORDER BY name ASC',
    [(string)$user['email']]
);

$dnssecReady = false;
try {
    $dnssecReady = db_one("SHOW COLUMNS FROM domains LIKE 'dnssec'") !== null;
} catch (Throwable $e) {
    $dnssecReady = false;
}

euorg_head('Domains - ' . (string)$user['username']);
euorg_bar($user, 'domains');
euorg_new_domain_button();
?>
<h1>Your domains</h1>

<?php if ($do === 'info'): ?>
<h2>Information</h2>
<table>
  <tr><th>Handle</th><td><?= euorg_escape((string)$user['username']) ?></td></tr>
  <tr><th>E-mail</th><td><?= euorg_escape((string)$user['email']) ?></td></tr>
  <tr><th>Status</th><td><?= euorg_escape((string)$user['status']) ?></td></tr>
  <tr><th>Registered</th><td><?= euorg_escape((string)$user['created_at']) ?></td></tr>
</table>
<p class="small">
  <a href="/account/profile.php">Change the details</a> &middot;
  <a href="/account/security.php">Two-factor authentication</a> &middot;
  <a href="/account/forgot.php">Password reset</a>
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
    <td><a href="/account/manage.php?id=<?= (int)$d['id'] ?>"><?= euorg_escape((string)$d['name']) ?></a></td>
    <td><?= euorg_escape(substr((string)$d['created_at'], 0, 10)) ?></td>
    <td><?= euorg_escape(substr((string)($d['updated_at'] ?? $d['created_at']), 0, 10)) ?></td>
    <td><?= $dnssecReady && !empty($d['dnssec']) ? 'yes' : '-' ?></td>
    <td><?= euorg_escape(euorg_status_flag((string)$d['status'])) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<p class="small">
  A domain shows <b>REVIEW</b> or <b>REFUSED</b> when the provider would not accept it; the name stays in the
  list so you can see what happened. <a href="/euorg/register.php">Request another</a>.
</p>
<?php endif; ?>
<?php
euorg_foot();
