<?php
declare(strict_types=1);

/** Administration: a scoped, linkable directory and deliberate bulk decisions. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';
require_admin();

$states = status_options();
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
if (!in_array($status, $states, true)) {
    $status = 'all';
}
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 120) : '';
$zoneFilter = is_string($_GET['zone'] ?? null) ? strtolower(trim($_GET['zone'])) : '';
$zones = admin_scope_zones();
if (!in_array($zoneFilter, $zones, true)) {
    $zoneFilter = '';
}
$page = max(1, (int)($_GET['page'] ?? 1));

// Count each status in the same search and suffix as the rows, without counting the table twice.
[$scopeSql, $params] = admin_scope_sql('d.zone');
$where = ' WHERE 1 = 1' . $scopeSql;
if ($zoneFilter !== '') {
    $where .= ' AND d.zone = ?';
    $params[] = $zoneFilter;
}
if ($q !== '') {
    $where .= ' AND (d.name LIKE ? OR d.registrant_email LIKE ? OR d.registrant_name LIKE ?
                     OR d.organization LIKE ? OR d.request_code LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $params = array_merge($params, array_fill(0, 5, $like));
}
$counts = array_fill_keys($states, 0);
foreach (db_all('SELECT d.status, COUNT(*) AS n FROM domains d' . $where . ' GROUP BY d.status', $params) as $row) {
    $counts[(string)$row['status']] = (int)$row['n'];
}
$counts = ['all' => array_sum($counts)] + $counts;
$pager = paginate($counts[$status], 50, $page);
if ($status !== 'all') {
    $where .= ' AND d.status = ?';
    $params[] = $status;
}
$rows = db_all(
    "SELECT d.id, d.name, d.zone, d.request_code, d.status, d.reserved, d.registrant_name,
            d.registrant_email, d.created_at, d.decided_at, d.decided_by,
            (SELECT COUNT(*) FROM records r WHERE r.domain_id = d.id) AS record_count,
            EXISTS(SELECT 1 FROM change_requests c WHERE c.domain_id = d.id AND c.status = 'pending') AS has_change
     FROM domains d" . $where . " ORDER BY (d.status <> 'pending'), d.created_at DESC, d.id DESC
     LIMIT " . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'], $params
);
$query = array_filter(['q' => $q, 'zone' => $zoneFilter], static fn(string $v): bool => $v !== '');
$filters = ['status' => $status] + $query;
$back = adw_return_path('domains.php', $filters + ['page' => $pager['page']]);

page_header('Domains');
?>
<p class="adw-intro">Find a name, inspect its records, or select specific domains for a bulk decision.</p>
<div class="adw-panel">
<form class="adw-filter" method="get" action="domains.php">
  <input type="hidden" name="status" value="<?= h($status) ?>">
  <div class="adw-field adw-wide"><label for="q">Search domains</label>
    <input type="search" id="q" name="q" value="<?= h($q) ?>" maxlength="120" placeholder="Name, applicant, organization or request code"></div>
  <?php if (count($zones) > 1): ?>
  <div class="adw-field"><label for="zone">Suffix</label><select id="zone" name="zone">
    <option value="">All assigned suffixes</option>
    <?php foreach ($zones as $name): ?><option value="<?= h($name) ?>"<?= $zoneFilter === $name ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
  </select></div>
  <?php elseif ($zoneFilter !== ''): ?><input type="hidden" name="zone" value="<?= h($zoneFilter) ?>"><?php endif; ?>
  <div class="adw-actions"><button class="adw-btn" type="submit">Search</button>
    <?php if ($query !== [] || $status !== 'all'): ?><a href="domains.php">Clear filters</a><?php endif; ?></div>
</form>
</div>
<?= adw_status_tabs($counts, $status, $query) ?>
<section class="adw-panel" aria-labelledby="adw-domain-list">
<div class="adw-heading"><h2 id="adw-domain-list">Domain directory</h2>
  <span class="adw-note"><span>Matching domains</span>: <?= number_format((int)$pager['total']) ?></span></div>

<?php if ($rows === []): ?>
<div class="adw-empty"><strong>No matching domains</strong><p>Try another search or clear the filters to return to the full directory.</p>
  <?php if ($query !== [] || $status !== 'all'): ?><a href="domains.php">Clear filters</a><?php endif; ?></div>
<?php else: ?>
<form method="post" action="decision.php">
<?= csrf_field() ?><input type="hidden" name="back" value="<?= h($back) ?>">
<table class="adw-table"><thead><tr>
  <th scope="col" class="adw-select"><span class="adw-sr">Select</span></th>
  <th scope="col">Domain</th><th scope="col">Status</th><th scope="col">Applicant</th>
  <th scope="col">Records</th><th scope="col">Submitted</th><th scope="col">Decision</th>
</tr></thead><tbody>
<?php foreach ($rows as $row): $id = (int)$row['id']; ?>
  <tr>
    <td data-label="<?= adw_column('Select') ?>"><label class="adw-check"><input type="checkbox" name="ids[]" value="<?= $id ?>">
      <span class="adw-sr"><?= h((is_zh() ? '选择 ' : 'Select ') . (string)$row['name']) ?></span></label></td>
    <td data-label="<?= adw_column('Domain') ?>"><a href="edit.php?id=<?= $id ?>"><strong><?= h((string)$row['name']) ?></strong></a>
      <span class="adw-meta"><code><?= h((string)$row['request_code']) ?></code> · #<?= $id ?></span>
      <?php if (!empty($row['reserved'])): ?><span class="adw-status">Reserved</span><?php endif; ?></td>
    <td data-label="<?= adw_column('Status') ?>"><?= adw_status_badge((string)$row['status']) ?></td>
    <td data-label="<?= adw_column('Applicant') ?>"><span><?= admin_literal((string)$row['registrant_name']) ?></span>
      <span class="adw-meta"><?= h((string)$row['registrant_email']) ?></span></td>
    <td data-label="<?= adw_column('Records') ?>"><span><?= (int)$row['record_count'] ?></span>
      <?php if ((int)$row['has_change'] === 1): ?><a class="adw-meta" href="changes.php?status=pending">Review changes</a><?php endif; ?></td>
    <td data-label="<?= adw_column('Submitted') ?>"><?= h(format_date((string)$row['created_at'])) ?></td>
    <td data-label="<?= adw_column('Decision') ?>"><span><?= empty($row['decided_at']) ? '—' : h(format_date((string)$row['decided_at'])) ?></span>
      <?php if (!empty($row['decided_by'])): ?><span class="adw-meta"><?= admin_literal((string)$row['decided_by']) ?></span><?php endif; ?></td>
  </tr>
<?php endforeach; ?></tbody></table>

<details class="adw-bulk"><summary>Actions for selected domains</summary>
  <p class="adw-note">Choose the rows above first. The same decision and note will apply to every selected domain.</p>
  <div class="adw-fields">
    <div class="adw-field"><label for="bulk-action">Action</label><select id="bulk-action" name="action" required>
      <option value="" selected>Choose an action</option>
      <option value="approve">Approve (set ACTIVE and publish)</option><option value="reject">Reject (set REJECTED)</option>
      <option value="suspend">Suspend</option><option value="reactivate">Reactivate</option>
      <option value="pending">Put back to PENDING</option><option value="delete">Delete (hide from the registry)</option>
    </select></div>
    <div class="adw-field adw-wide"><label for="public-note">Note for the applicant (optional)</label>
      <input type="text" id="public-note" name="public_note" maxlength="500"></div>
    <button class="adw-btn" type="submit">Apply action</button>
  </div><p class="adw-note">A non-empty note replaces the current public note. Approval, rejection and suspension also trigger the existing notification flow.</p>
</details>
</form>
<?php endif; ?>
<?= adw_pager($pager, $filters) ?>
</section>
<?php page_footer(); ?>
