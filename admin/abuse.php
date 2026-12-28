<?php
declare(strict_types=1);

/** freedns.my - back office: abuse reports (owner only). */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('Abuse reports');
$errors = [];

$ready = false;
try {
    $ready = db_one("SHOW TABLES LIKE 'abuse\\_reports'") !== null;
} catch (Throwable $e) {
    $ready = false;
}

if (!$ready) {
    page_header('Abuse reports');
    echo '<div class="msg error">The <code>abuse_reports</code> table is missing; import '
        . '<code>upgrade-abuse.sql</code> (the <a href="' . h(url('selftest.php')) . '">self test</a> can '
        . 'apply it for you).</div>';
    page_footer();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    if ((string)($_POST['action'] ?? '') === 'robot_ignore') {
        $flagId = (int)($_POST['flag_id'] ?? 0);
        db_query("UPDATE abuse_robot_flags SET status = 'ignored' WHERE id = ?", [$flagId]);
        log_action('abuse_robot_flag_ignored', 'user', null, 'flag #' . $flagId);
        flash('Robot flag ignored.', 'ok');
        redirect('abuse.php?view=flags');
    }

    $id     = (int)($_POST['id'] ?? 0);
    $status = strtolower((string)($_POST['status'] ?? 'resolved'));
    $note   = trim((string)($_POST['note'] ?? ''));
    if (!in_array($status, ['open', 'resolved', 'rejected'], true)) {
        $status = 'resolved';
    }

    $row = db_one('SELECT * FROM abuse_reports WHERE id = ?', [$id]);
    if ($row === null) {
        $errors[] = 'That report does not exist.';
    } else {
        db_query('UPDATE abuse_reports SET status = ?, note = ?, decided_by = ?, updated_at = NOW() WHERE id = ?',
            [$status, $note === '' ? null : $note, (string)$admin['username'], $id]);
        log_action('abuse_' . $status, 'domain', null,
            (string)$row['domain'] . ': ' . $status . ($note === '' ? '' : ' - ' . $note));
        flash('Saved.', 'ok');
        redirect('abuse.php');
    }
}

$view = (string)($_GET['view'] ?? 'open');
if (!in_array($view, ['open', 'closed', 'flags'], true)) {
    $view = 'open';
}
$counts = ['open' => 0, 'closed' => 0, 'flags' => 0];
foreach (db_all('SELECT status, COUNT(*) AS n FROM abuse_reports GROUP BY status') as $row) {
    $counts[$row['status'] === 'open' ? 'open' : 'closed'] += (int)$row['n'];
}
$flagsReady = function_exists('abuse_robot_flags_ready') && abuse_robot_flags_ready();
if ($flagsReady) {
    $counts['flags'] = (int)db_value("SELECT COUNT(*) FROM abuse_robot_flags WHERE status = 'open'", [], 0);
}
$pager = paginate($counts[$view], 40, max(1, (int)($_GET['page'] ?? 1)));
$range = ' LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'];
$rows = [];
if ($view === 'flags') {
    if ($flagsReady) {
        $rows = db_all("SELECT id, created_at, kind, user_id, domain_id, detail FROM abuse_robot_flags
            WHERE status = 'open' ORDER BY id DESC" . $range);
    }
} else {
    $rows = db_all('SELECT id, created_at, updated_at, domain, kind, reporter, message, status, note, decided_by
        FROM abuse_reports WHERE ' . ($view === 'open' ? "status = 'open' ORDER BY id ASC" : "status <> 'open' ORDER BY id DESC")
        . $range);
}
$views = ['open' => 'Open reports', 'closed' => 'Closed reports', 'flags' => 'Robot review flags'];
page_header('Abuse reports');
?>
<p class="adw-intro">Review complaints and record a decision. Closing a report does not suspend or delete a domain.</p>
<?= error_list($errors) ?>
<nav class="adw-tabs" aria-label="<?= h(is_zh() ? '举报视图' : 'Report queues') ?>">
<?php foreach ($views as $key => $label): ?>
  <a href="?view=<?= h($key) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><span><?= h(admin_zh_text($label)) ?></span>
    <?php if ($key !== 'flags' || $flagsReady): ?><span class="adw-count"><?= number_format($counts[$key]) ?></span><?php endif; ?></a>
<?php endforeach; ?></nav>
<section class="adw-panel" aria-labelledby="adw-cases"><div class="adw-heading"><h2 id="adw-cases"><?= h(admin_zh_text($views[$view])) ?></h2>
<?php if ($view !== 'flags' || $flagsReady): ?><span class="adw-note"><span>Total</span>: <?= number_format($counts[$view]) ?></span><?php endif; ?></div>
<?php if ($view === 'flags'): ?><p class="adw-note">These signals need a human decision. Ignoring a flag does not remove a domain.</p><?php endif; ?>
<?php if ($view === 'flags' && !$flagsReady): ?>
<div class="adw-empty">Robot review flags are unavailable until the optional module is installed.</div>
<?php elseif (!$rows): ?><div class="adw-empty"><?= h(admin_zh_text($view === 'flags' ? 'No robot flags right now.' : ($view === 'open' ? 'No open reports.' : 'Nothing decided yet.'))) ?></div>
<?php elseif ($view === 'flags'): ?>
<table class="adw-table"><thead><tr>
<th scope="col">Flag</th><th scope="col">When</th><th scope="col">User</th><th scope="col">Domain</th><th scope="col">Detail</th><th scope="col">Actions</th>
</tr></thead><tbody>
<?php foreach ($rows as $flag): ?>
<tr><td data-label="<?= adw_column('Flag') ?>">#<?= (int)$flag['id'] ?> · <?= h((string)$flag['kind']) ?></td>
<td data-label="<?= adw_column('When') ?>"><?= h((string)$flag['created_at']) ?></td>
<td data-label="<?= adw_column('User') ?>"><?= (int)$flag['user_id'] ?></td>
<td data-label="<?= adw_column('Domain') ?>"><?= (int)$flag['domain_id'] ?: '—' ?></td>
<td data-label="<?= adw_column('Detail') ?>"><?= admin_literal((string)$flag['detail']) ?></td>
<td data-label="<?= adw_column('Actions') ?>"><form method="post" action="abuse.php?view=flags">
<?= csrf_field() ?><input type="hidden" name="action" value="robot_ignore"><input type="hidden" name="flag_id" value="<?= (int)$flag['id'] ?>">
<button type="submit">Ignore</button></form></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">Report</th><th scope="col">Reporter</th><th scope="col">Detail</th><th scope="col">Decision</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?>
<tr><td data-label="<?= adw_column('Report') ?>"><div>
  <a href="domains.php?q=<?= h(rawurlencode((string)$row['domain'])) ?>"><code><?= h((string)$row['domain']) ?></code></a>
  <span class="adw-secondary">#<?= (int)$row['id'] ?> · <?= h(t('abuse.kind_' . (string)$row['kind'])) ?></span></div></td>
  <td data-label="<?= adw_column('Reporter') ?>"><div><?= h((string)$row['reporter']) ?><span class="adw-secondary"><?= h((string)$row['created_at']) ?></span></div></td>
  <td data-label="<?= adw_column('Detail') ?>"><details class="adw-row-tools"><summary>Read report</summary>
    <p><?= admin_literal((string)$row['message'], true) ?></p></details></td>
  <td data-label="<?= adw_column('Decision') ?>">
  <?php if ($view === 'open'): ?><details class="adw-row-tools"><summary>Review report</summary>
  <?php foreach (['resolved' => 'Resolve report', 'rejected' => 'Reject report'] as $decision => $label):
      $noteId = 'note-' . $decision . '-' . (int)$row['id']; ?>
    <form method="post" action="abuse.php">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="status" value="<?= h($decision) ?>">
    <label for="<?= h($noteId) ?>"><?= h(admin_zh_text($decision === 'resolved' ? 'Resolution note' : 'Reason for rejection')) ?></label>
    <input type="text" maxlength="255" name="note" id="<?= h($noteId) ?>">
    <button type="submit"><?= h(admin_zh_text($label)) ?></button></form>
  <?php endforeach; ?></details>
  <?php else: ?><div><strong><?= h(adw_status_label((string)$row['status'])) ?></strong>
  <span class="adw-secondary"><?= admin_literal((string)($row['decided_by'] ?? '')) ?> · <?= h((string)$row['updated_at']) ?></span>
  <?= admin_literal((string)($row['note'] ?? ''), true) ?></div><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table><?php endif; ?>
<?= adw_pager($pager, ['view' => $view]) ?>
</section>
<?php page_footer(); ?>
