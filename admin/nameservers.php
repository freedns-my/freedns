<?php
declare(strict_types=1);

/** freedns.my - back office: which suffixes may use their own name servers (owner only). */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('Own name servers per suffix');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    foreach (zone_list() as $zone) {
        $zoneName = (string)$zone['name'];
        $wanted   = isset($_POST['allow_ns'][$zoneName]) ? 1 : 0;
        if ((int)($zone['allow_ns'] ?? 0) === $wanted) {
            continue;
        }
        db_query('UPDATE zones SET allow_ns = ?, updated_at = NOW() WHERE id = ?', [$wanted, (int)$zone['id']]);
        log_action('settings_updated', 'zone', (int)$zone['id'],
            $zoneName . ': own name servers ' . ($wanted === 1 ? 'allowed' : 'refused'));
    }
    flash('Saved.', 'ok');
    redirect('nameservers.php');
}

$zones = zone_list();
$counts = [];
foreach (db_all('SELECT zone, COUNT(*) AS n FROM domains WHERE delegated = 1 GROUP BY zone') as $row) {
    $counts[(string)$row['zone']] = (int)$row['n'];
}
$pager = paginate(array_sum($counts), 50, max(1, (int)($_GET['page'] ?? 1)));
$delegated = db_all('SELECT name, zone, nameservers FROM domains WHERE delegated = 1 ORDER BY name ASC, id ASC
                    LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset']);

page_header('Own name servers');
?>
<p class="adw-intro">Choose which eligible suffixes may delegate names to a holder's name servers.</p>
<?= error_list($errors) ?>
<section class="adw-panel" aria-labelledby="adw-ns-perms"><div class="adw-heading"><h2 id="adw-ns-perms">Delegation by suffix</h2></div>
<p class="adw-note">Enable only where the upstream platform supports delegation. Delegating a name replaces its published records with NS records; switching back may require re-entering records.</p>
<?php if ($zones === []): ?><div class="adw-empty">No registry zones are configured.</div>
<?php else: ?>
<form method="post" action="nameservers.php">
<?= csrf_field() ?>
<table class="adw-table"><thead><tr><th scope="col">Suffix</th><th scope="col">Publisher</th><th scope="col">Delegated names</th><th scope="col">Allow own name servers</th></tr></thead><tbody>
<?php foreach ($zones as $zone): $name = (string)$zone['name']; ?>
<tr><td data-label="<?= adw_column('Suffix') ?>"><code><?= h($name) ?></code></td>
  <td data-label="<?= adw_column('Publisher') ?>"><?= h(publish_provider_label(publish_provider($name))) ?></td>
  <td data-label="<?= adw_column('Delegated names') ?>"><?= number_format($counts[$name] ?? 0) ?></td>
  <td data-label="<?= adw_column('Allow own name servers') ?>"><label class="adw-check"><input type="checkbox"
    name="allow_ns[<?= h($name) ?>]" value="1"<?= (int)($zone['allow_ns'] ?? 0) === 1 ? ' checked' : '' ?>>
    <span class="adw-sr"><?= h((is_zh() ? '允许使用自定义名称服务器：' : 'Allow custom name servers for ') . $name) ?></span></label></td>
</tr><?php endforeach; ?></tbody></table>
<button type="submit" class="adw-btn">Save delegation settings</button>
</form><?php endif; ?>
</section>
<section class="adw-panel" aria-labelledby="adw-ns-list"><div class="adw-heading"><h2 id="adw-ns-list">Delegated names</h2>
  <span class="adw-note"><span>Total</span>: <?= number_format((int)$pager['total']) ?></span></div>
<?php if ($delegated === []): ?><div class="adw-empty">No names use external name servers.</div>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">Domain</th><th scope="col">Suffix</th><th scope="col">Name servers</th></tr></thead><tbody>
<?php foreach ($delegated as $row): ?>
<tr><td data-label="<?= adw_column('Domain') ?>"><code><?= h((string)$row['name']) ?></code></td>
  <td data-label="<?= adw_column('Suffix') ?>"><?= h((string)$row['zone']) ?></td>
  <td data-label="<?= adw_column('Name servers') ?>"><?= h(str_replace("\n", ', ', (string)$row['nameservers'])) ?></td></tr>
<?php endforeach; ?></tbody></table><?php endif; ?>
<?= adw_pager($pager, []) ?>
</section>
<?php page_footer(); ?>
