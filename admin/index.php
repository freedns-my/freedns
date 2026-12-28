<?php
declare(strict_types=1);

/** Operator overview: live, role-scoped work first; owner-only tools never enter reviewer HTML. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';
$admin = require_admin();
$owner = is_owner();
$scope = admin_scope_sql('d.zone');
$counts = array_fill_keys(status_options(), 0);
foreach (db_all('SELECT d.status, COUNT(*) AS n FROM domains d WHERE 1 = 1' . $scope[0]
    . ' GROUP BY d.status', $scope[1]) as $row) {
    $counts[(string)$row['status']] = (int)$row['n'];
}

$pending = db_all(
    "SELECT d.id, d.name, d.zone, d.request_code, d.registrant_name, d.registrant_email,
            d.created_at, d.admin_note, d.justification,
            (SELECT COUNT(*) FROM records r WHERE r.domain_id = d.id) AS record_count
     FROM domains d WHERE d.status = 'pending'" . $scope[0] . ' ORDER BY d.created_at ASC, d.id ASC LIMIT 4',
    $scope[1]
);
$pendingChanges = (int)db_value(
    "SELECT COUNT(*) FROM change_requests c JOIN domains d ON d.id = c.domain_id WHERE c.status = 'pending'"
    . $scope[0], $scope[1], 0
);
$scopeZones = admin_scope_zones();
$zones = array_filter(zone_list(), static fn(array $z): bool => in_array(strtolower((string)$z['name']), $scopeZones, true));
$zoneCounts = [];
// Preserve the optional operator setting which mirrors the display counts on the public home page.
$followHome = setting_bool('admin_stats_follow_home', true);
$zoneRows = $followHome ? home_zone_rows() : db_all(
    "SELECT d.zone, COUNT(*) AS n FROM domains d WHERE d.status = 'active'" . $scope[0] . ' GROUP BY d.zone', $scope[1]
);
foreach ($zoneRows as $row) {
    $zoneCounts[(string)$row['zone']] = (int)$row['n'];
}

$recent = $owner ? db_all('SELECT created_at, admin_username, action, target_type, target_id, detail
                           FROM audit_log ORDER BY id DESC LIMIT 6') : [];

page_header('Dashboard');
?>
<p class="adw-intro"><?php if ($owner): ?>Review publishing, suffix availability and recent operator activity.
<?php elseif ($scopeZones === []): ?>No suffix is assigned to your reviewer account. Ask the registry owner for access.
<?php else: ?>Only domains and record changes for your assigned suffixes appear here.<?php endif; ?></p>

<nav class="adw-stats" aria-label="Registry totals">
  <a class="adw-total" href="domains.php"><span>Total domains</span><strong><?= number_format(array_sum($counts)) ?></strong></a>
  <?php foreach ($counts as $state => $count): ?>
  <a href="domains.php?status=<?= h(rawurlencode($state)) ?>"><span><?= h(adw_status_label($state)) ?></span><strong><?= number_format($count) ?></strong></a>
  <?php endforeach; ?>
</nav>

<div class="adw-layout">
  <section class="adw-panel" aria-labelledby="adw-publishing">
    <div class="adw-heading"><h2 id="adw-publishing">Publishing attention</h2>
      <a href="domains.php?status=pending">View pending names</a></div>
    <p class="adw-note">New names publish automatically. Pending names need a corrected record or a publishing retry, not routine approval.</p>
    <div class="adw-review-links">
      <a href="changes.php?status=pending">
        <span><strong>Review record changes</strong><span class="adw-secondary">Submitted updates awaiting a decision</span></span>
        <span class="adw-status"><?= number_format($pendingChanges) ?></span>
      </a>
    </div>
    <?php if ($pending): ?><div class="adw-queue-label"><strong>Oldest pending names</strong>
      <span><?= h(is_zh() ? sprintf('显示 %d / %d', count($pending), $counts['pending'] ?? 0) : sprintf('Showing %d of %d', count($pending), $counts['pending'] ?? 0)) ?></span></div><?php endif; ?>
    <?php if ($pending === []): ?>
    <div class="adw-empty"><strong>No pending names</strong><p>There are no names waiting for a publishing retry in your scope.</p></div>
    <?php else: ?>
    <ul class="adw-items">
    <?php foreach ($pending as $domain): $id = (int)$domain['id']; ?>
      <li>
        <div class="adw-item-main"><a href="edit.php?id=<?= $id ?>"><strong><?= h((string)$domain['name']) ?></strong></a>
          <span class="adw-meta"><code><?= h((string)$domain['request_code']) ?></code> · <?= h(format_date((string)$domain['created_at'])) ?></span>
          <?php if (!empty($domain['admin_note'])): ?><span class="adw-meta"><?= admin_literal(shorten((string)$domain['admin_note'], 180)) ?></span><?php endif; ?>
          <details class="adw-row-tools"><summary>Details and decision</summary>
            <p class="adw-note"><?= admin_literal((string)$domain['registrant_name']) ?> · <?= h((string)$domain['registrant_email']) ?><br>
              <?= h((string)$domain['zone']) ?> · <span>Records</span>: <?= (int)$domain['record_count'] ?>
              <?php if (!empty($domain['justification'])): ?><br><?= admin_literal(shorten((string)$domain['justification'], 120)) ?><?php endif; ?></p>
            <p class="adw-note">The decision takes effect immediately. Open the domain to edit records or add a note first.</p>
            <form class="adw-actions" method="post" action="decision.php">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= h(adw_return_path('index.php')) ?>">
              <button class="adw-btn" type="submit" name="action" value="approve">Approve and publish</button>
              <button class="adw-btn" type="submit" name="action" value="reject">Reject</button>
            </form>
          </details>
        </div><?= adw_status_badge('pending') ?>
      </li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>

  <aside class="adw-aside">
  <section class="adw-panel" aria-labelledby="adw-zones">
    <div class="adw-heading"><h2 id="adw-zones">Suffix coverage</h2><?php if ($owner): ?><a href="zones.php">Manage zones</a><?php endif; ?></div>
    <?php if ($zones === []): ?>
    <div class="adw-empty"><?php if ($owner): ?>No registry zones are configured.<?php else: ?>No assigned suffixes.<?php endif; ?></div>
    <?php else: ?>
    <ul class="adw-items">
    <?php foreach ($zones as $zone): $name = (string)$zone['name']; ?>
      <li><div class="adw-item-main"><a href="domains.php?zone=<?= h(rawurlencode($name)) ?>"><strong><?= h($name) ?></strong></a>
        <span class="adw-meta"><span>Active names</span>: <?= number_format($zoneCounts[$name] ?? 0) ?> ·
        <?= (int)$zone['allow_subdomains'] === 1 ? 'Sub-names enabled' : 'Sub-names disabled' ?></span>
        <?php if ($owner): ?><div class="adw-zone-links"><a href="zones.php?edit=<?= (int)$zone['id'] ?>#zone-editor">Edit zone</a> · <a href="export.php?zone=<?= h(rawurlencode($name)) ?>">Export</a></div><?php endif; ?></div>
        <span class="adw-status <?= (int)$zone['is_open'] === 1 ? 'adw-status-active' : '' ?>"><?= (int)$zone['is_open'] === 1 ? 'Requests open' : 'Requests closed' ?></span>
      </li>
    <?php endforeach; ?></ul>
    <?php if ($followHome): ?><p class="adw-note">Active-name counts follow the public homepage display setting.</p><?php endif; ?>
    <?php endif; ?>
  </section>

<?php if ($owner): ?>
<section class="adw-panel" aria-labelledby="adw-audit"><div class="adw-heading"><h2 id="adw-audit">Recent activity</h2><a href="logs.php">Full audit log</a></div>
<?php if ($recent === []): ?><div class="adw-empty">No audit entries yet.</div><?php else: ?>
<ol class="adw-activity">
<?php foreach ($recent as $entry): ?><li><div><strong><code><?= h((string)$entry['action']) ?></code></strong>
  <span class="adw-secondary"><?= admin_literal((string)$entry['admin_username']) ?> · <?= h((string)$entry['created_at']) ?></span></div>
  <span class="adw-meta"><?= h(trim((string)$entry['target_type'] . ' ' . (string)($entry['target_id'] ?? ''))) ?></span>
  <?php if (trim((string)($entry['detail'] ?? '')) !== ''): ?><details class="adw-row-tools"><summary>Detail</summary>
    <p><?= admin_literal(shorten((string)$entry['detail'], 200)) ?></p></details><?php endif; ?></li>
<?php endforeach; ?></ol><?php endif; ?>
</section>
<?php $limit = user_register_daily_limit(); ?>
<p class="adw-note"><strong>Account registrations today</strong>: <?= number_format(user_registrations_today()) ?>
  <?php if ($limit > 0): ?> / <?= number_format($limit) ?><?php else: ?><span>(no daily limit)</span><?php endif; ?>
</p>
<?php endif; ?>
  </aside>
</div>

<details class="adw-panel"><summary>What to check before approving</summary>
  <ul><li>Check the applicant controls the public address and the requested name is appropriate.</li>
  <li>Check the record set is valid and the address is suitable for a stable public name.</li>
  <li>Compare proposed changes with the current live records before publishing.</li></ul>
</details>
<?php page_footer(); ?>
