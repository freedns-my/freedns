<?php
declare(strict_types=1);

/**
 * freedns.my - administration: record changes proposed by the applicants.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin  = require_admin();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? '');
    $note   = trim((string)($_POST['admin_note'] ?? ''));

    $ids = [];
    if (isset($_POST['id'])) {
        $ids[] = (int)$_POST['id'];
    }
    if (isset($_POST['ids']) && is_array($_POST['ids'])) {
        foreach ($_POST['ids'] as $value) {
            $ids[] = (int)$value;
        }
    }
    $ids = array_values(array_unique(array_filter($ids, static fn($v) => $v > 0)));

    if (!in_array($action, ['approve', 'reject'], true)) {
        flash('Unknown action requested.', 'error');
        redirect('changes.php');
    }
    if ($ids === []) {
        flash('No change request was selected.', 'error');
        redirect('changes.php');
    }

    $done = 0;
    $outOfScope = [];
    foreach ($ids as $id) {
        $change = change_request_by_id($id);
        if ($change === null || (string)$change['status'] !== 'pending') {
            continue;
        }
        $domain   = domain_by_id((int)$change['domain_id']);
        $proposed = change_snapshot_decode((string)$change['snapshot']);

        // A reviewer may only decide changes that belong to the suffixes assigned to it.
        if ($domain === null || !admin_may_zone((string)$domain['zone'])) {
            $outOfScope[] = $domain === null ? ('#' . $id) : (string)$domain['name'];
            continue;
        }

        try {
            if ($action === 'approve') {
                apply_change_request($change, (string)$admin['username'], $note);
                $change = change_request_by_id($id) ?? $change;
                if ($domain !== null) {
                    notify_applicant_change($domain, $change, domain_records((int)$domain['id']), true);
                }
                log_action(
                    'change_approved',
                    'domain',
                    (int)$change['domain_id'],
                    'Change request ' . $id . ' approved'
                        . ($domain === null ? '' : ' for ' . (string)$domain['name'])
                );
            } else {
                reject_change_request($change, (string)$admin['username'], $note);
                $change = change_request_by_id($id) ?? $change;
                if ($domain !== null) {
                    notify_applicant_change($domain, $change, $proposed, false);
                }
                log_action(
                    'change_rejected',
                    'domain',
                    (int)$change['domain_id'],
                    'Change request ' . $id . ' rejected'
                        . ($domain === null ? '' : ' for ' . (string)$domain['name'])
                );
            }
            $done++;
        } catch (RuntimeException $e) {
            $errors[] = 'Change request ' . $id . ': ' . $e->getMessage();
        } catch (Throwable $e) {
            $errors[] = 'Change request ' . $id . ' could not be applied.';
        }
    }

    if ($errors !== []) {
        foreach ($errors as $error) {
            flash($error, 'error');
        }
    }
    if ($outOfScope !== []) {
        flash(
            'Not your suffixes, so nothing was done for: ' . implode(', ', array_unique($outOfScope))
            . '. Your account may only decide ' . implode(', ', admin_scope_zones()) . '.',
            'error'
        );
    }
    flash(
        $done === 0
            ? 'Nothing was changed.'
            : $done . ' change request(s) ' . ($action === 'approve' ? 'approved locally.' : 'rejected.'),
        $done === 0 ? 'error' : 'ok'
    );
    redirect('changes.php' . ($action === 'approve' ? '?status=approved' : '?status=rejected'));
}

$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'pending';
if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
    $status = 'pending';
}
$page = max(1, (int)($_GET['page'] ?? 1));

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
$scopeChanges = admin_scope_sql('d.zone');
foreach (db_all(
    'SELECT c.status, COUNT(*) AS n FROM change_requests c JOIN domains d ON d.id = c.domain_id
     WHERE 1 = 1' . $scopeChanges[0] . ' GROUP BY c.status',
    $scopeChanges[1]
) as $row) {
    $counts[(string)$row['status']] = (int)$row['n'];
}
$totalAll = array_sum($counts);

$where = ' WHERE 1 = 1' . $scopeChanges[0];
$params = $scopeChanges[1];
if ($status !== 'all') {
    $where .= ' AND c.status = ?';
    $params[] = $status;
}
$pager = paginate($status === 'all' ? $totalAll : $counts[$status], 50, $page);
$rows = db_all(
    'SELECT c.id, c.status, c.submitted_at, c.snapshot, c.applicant_note,
            d.name, d.zone, d.registrant_name, d.registrant_email, d.status AS domain_status
     FROM change_requests c JOIN domains d ON d.id = c.domain_id' . $where . '
     ORDER BY c.submitted_at ASC, c.id ASC LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'],
    $params
);
$hasPending = in_array('pending', array_column($rows, 'status'), true);

page_header('Record changes');
?>
<p class="adw-intro">Inspect proposed DNS records alongside the live set before deciding a change.</p>
<?= adw_status_tabs($counts + ['all' => $totalAll], $status) ?>
<?= error_list($errors) ?>
<section class="adw-panel" aria-labelledby="adw-change-list">
<div class="adw-heading"><h2 id="adw-change-list">Change requests</h2>
  <span class="adw-note"><span>Matching requests</span>: <?= number_format((int)$pager['total']) ?></span></div>
<?php if ($rows === []): ?>
  <div class="adw-empty"><strong>No matching changes</strong><p>Choose another status to see earlier decisions.</p></div>
<?php else: ?>
  <form method="post" action="changes.php">
  <?= csrf_field() ?>
  <table class="adw-table"><thead><tr>
    <th class="adw-select" scope="col"><span class="adw-sr">Select</span></th>
    <th scope="col">Domain</th><th scope="col">Change status</th><th scope="col">Applicant</th>
    <th scope="col">Submitted</th><th scope="col">Proposed records</th><th scope="col">Note</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $row): $id = (int)$row['id']; $proposed = change_snapshot_decode_strict((string)$row['snapshot']); ?>
  <tr>
    <td data-label="<?= adw_column('Select') ?>"><?php if ($row['status'] === 'pending'): ?>
      <label class="adw-check"><input type="checkbox" name="ids[]" value="<?= $id ?>"><span class="adw-sr"><?= h((is_zh() ? '选择变更 #' : 'Select change #') . $id) ?></span></label>
      <?php else: ?><span class="adw-note">#<?= $id ?></span><?php endif; ?></td>
    <td data-label="<?= adw_column('Domain') ?>"><a href="change.php?id=<?= $id ?>"><strong><?= h((string)$row['name']) ?></strong></a>
      <span class="adw-meta"><?= h((string)$row['zone']) ?> · <?= h(adw_status_label((string)$row['domain_status'])) ?></span></td>
    <td data-label="<?= adw_column('Change status') ?>"><?= adw_status_badge((string)$row['status']) ?></td>
    <td data-label="<?= adw_column('Applicant') ?>"><span><?= h((string)$row['registrant_name']) ?></span><span class="adw-meta"><?= h((string)$row['registrant_email']) ?></span></td>
    <td data-label="<?= adw_column('Submitted') ?>"><?= h((string)$row['submitted_at']) ?></td>
    <td data-label="<?= adw_column('Proposed records') ?>"><?= $proposed === null ? 'Unreadable proposal' : number_format(count($proposed)) ?></td>
    <td data-label="<?= adw_column('Note') ?>"><?= h(shorten((string)($row['applicant_note'] ?? ''), 80)) ?: '—' ?></td>
  </tr>
  <?php endforeach; ?></tbody></table>
  <?php if ($hasPending): ?>
  <details class="adw-bulk"><summary>Actions for selected changes</summary>
    <p class="adw-note">A bulk approval changes the local registry. To review live records and use the single-request publishing flow, open each domain above.</p>
    <div class="adw-fields">
      <div class="adw-field"><label for="action">Decision</label><select id="action" name="action" required>
        <option value="" selected>Choose an action</option><option value="approve">Approve locally</option><option value="reject">Reject</option>
      </select></div>
      <div class="adw-field adw-wide"><label for="admin-note">Note for the applicant (optional)</label>
        <input type="text" name="admin_note" id="admin-note" maxlength="500"></div>
      <button class="adw-btn" type="submit">Apply decision</button>
    </div>
  </details>
  <?php endif; ?></form>
<?php endif; ?>
<?= adw_pager($pager, ['status' => $status]) ?>
</section>
<?php page_footer(); ?>
