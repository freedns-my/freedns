<?php
declare(strict_types=1);

/**
 * freedns.my - administration: audit log.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('The audit log');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if ((string)($_POST['action'] ?? '') === 'purge' && is_owner()) {
        $days = filter_var($_POST['days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 30, 'max_range' => 99999]]);
        if ($days === false || ($_POST['confirm_purge'] ?? '') !== '1') {
            flash('Confirm the retention period before deleting audit entries.', 'error');
            redirect('logs.php');
        }
        $cutoff = date('Y-m-d H:i:s', time() - ($days * 86400));
        $deleted = db_query('DELETE FROM audit_log WHERE created_at < ?', [$cutoff])->rowCount();
        log_action('audit_purged', 'audit', null, 'Removed ' . $deleted . ' entries older than ' . $days . ' days');
        flash('Removed ' . $deleted . ' log entries.', 'ok');
        redirect('logs.php');
    }
    flash('That action is not allowed.', 'error');
    redirect('logs.php');
}

$filter = is_string($_GET['action'] ?? null) ? mb_substr(trim($_GET['action']), 0, 120) : '';
$page   = max(1, (int)($_GET['page'] ?? 1));

$where  = [];
$params = [];
if ($filter !== '') {
    $where[]  = '(action LIKE ? OR admin_username LIKE ? OR detail LIKE ?)';
    $like     = '%' . addcslashes($filter, '%_\\') . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
$whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

$total = (int)db_value('SELECT COUNT(*) FROM audit_log' . $whereSql, $params, 0);
$pager = paginate($total, 100, $page);

$rows = db_all(
    'SELECT created_at, admin_username, action, target_type, target_id, ip, detail FROM audit_log' . $whereSql . ' ORDER BY id DESC
     LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'],
    $params
);

page_header('Audit log');
?>
<p class="adw-intro">Trace operator actions by account, event or detail. Newest entries appear first.</p>
<section class="adw-panel">
<form class="adw-filter" method="get" action="logs.php">
  <div class="adw-field adw-wide"><label for="action">Search audit history</label><input type="search" id="action" name="action"
    value="<?= h($filter) ?>" maxlength="120" placeholder="Action, administrator or detail"></div>
  <div class="adw-actions"><button class="adw-btn" type="submit">Search</button>
    <?php if ($filter !== ''): ?><a href="logs.php">Clear filters</a><?php endif; ?></div>
</form>
</section>
<section class="adw-panel" aria-labelledby="adw-history">
<div class="adw-heading"><h2 id="adw-history">Event history</h2><span class="adw-note"><span>Matching entries</span>: <?= number_format($total) ?></span></div>
<?php if ($rows === []): ?>
<div class="adw-empty"><strong>No matching events</strong><p>Try a different action, administrator or detail.</p></div>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">When</th><th scope="col">Administrator</th><th scope="col">Action</th>
  <th scope="col">Target</th><th scope="col">Source address</th><th scope="col">Detail</th></tr></thead><tbody>
<?php foreach ($rows as $entry): $detail = (string)($entry['detail'] ?? ''); ?>
<tr><td data-label="<?= adw_column('When') ?>"><?= h((string)$entry['created_at']) ?></td>
  <td data-label="<?= adw_column('Administrator') ?>"><?= admin_literal((string)$entry['admin_username']) ?></td>
  <td data-label="<?= adw_column('Action') ?>"><code><?= h((string)$entry['action']) ?></code></td>
  <td data-label="<?= adw_column('Target') ?>"><?= h(trim((string)$entry['target_type'] . ' ' . (string)($entry['target_id'] ?? ''))) ?></td>
  <td data-label="<?= adw_column('Source address') ?>"><code><?= h((string)($entry['ip'] ?? '')) ?: '—' ?></code></td>
  <td data-label="<?= adw_column('Detail') ?>"><?= $detail === '' ? '—' : admin_literal(shorten($detail, 160)) ?></td></tr>
<?php endforeach; ?></tbody></table>
<?php endif; ?>
<?= adw_pager($pager, ['action' => $filter]) ?>
</section>

<details class="adw-panel"><summary>Audit retention</summary>
  <p class="adw-note">Deleting old audit entries is permanent. Keep at least 30 days. This does not change a scheduled retention policy.</p>
  <form method="post" action="logs.php">
    <?= csrf_field() ?><input type="hidden" name="action" value="purge">
    <div class="adw-fields"><div class="adw-field"><label for="days">Keep the most recent days</label>
      <input type="number" id="days" name="days" min="30" max="99999" value="180" required></div></div>
    <p><label><input type="checkbox" name="confirm_purge" value="1" required> Delete audit entries older than this period</label></p>
    <button type="submit" class="adw-btn">Delete old entries</button>
  </form>
</details>
<?php page_footer(); ?>
