<?php
declare(strict_types=1);

/**
 * freedns.my - administration: review one record change request.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin  = require_admin();
$errors = [];

$id     = (int)($_REQUEST['id'] ?? 0);
$change = $id > 0 ? change_request_by_id($id) : null;

if ($change === null) {
    flash('That change request does not exist.', 'error');
    redirect('changes.php');
}

$domain = domain_by_id((int)$change['domain_id']);
if ($domain === null) {
    flash('The domain of that change request no longer exists.', 'error');
    redirect('changes.php');
}
if (!admin_may_zone((string)$domain['zone'])) {
    admin_deny(
        'Change request ' . $id . ' belongs to ' . (string)$domain['name'] . ' (suffix '
        . (string)$domain['zone'] . '), which is not assigned to your account.'
    );
}

$proposed = change_snapshot_decode_strict((string)$change['snapshot']);
$live     = domain_records((int)$domain['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? '');
    $note   = trim((string)($_POST['admin_note'] ?? ''));

    if ((string)$change['status'] !== 'pending') {
        $errors[] = 'This change request has already been decided.';
    } elseif (!in_array($action, ['approve', 'reject'], true)) {
        $errors[] = 'Unknown action requested.';
    } elseif ($action === 'approve' && ($proposed === null || $proposed === [])) {
        $errors[] = 'The proposal has no readable records and cannot be published.';
    } else {
        try {
            if ($action === 'approve') {
                // Publish at Cloudflare first: with the strict policy a failed call must not
                // publish the change locally.
                $cfRows    = null;
                $isLive    = (string)$domain['status'] === 'active';
                $zoneName  = (string)$domain['zone'];
                $syncError = '';

                if ($isLive && cf_enabled() && cf_zone_id($zoneName) !== '') {
                    $sync = publish_sync_domain(
                        (int)$domain['id'],
                        (string)$domain['name'],
                        $zoneName,
                        publish_records_of($proposed ?? []),
                        !empty($domain['proxied'])
                    );
                    if ($sync['ok']) {
                        $cfRows = $sync['rows'];
                        log_action(
                            'cf_synced',
                            'domain',
                            (int)$domain['id'],
                            (string)$domain['name'] . ': ' . $sync['created'] . ' created, ' . $sync['updated']
                                . ' updated, ' . $sync['deleted'] . ' removed (change ' . $id . ')'
                        );
                    } else {
                        $syncError = $sync['error'];
                        log_action('cf_sync_failed', 'domain', (int)$domain['id'], (string)$domain['name'] . ': ' . $sync['error']);
                    }
                }

                if ($syncError !== '' && cf_strict()) {
                    $errors[] = (function_exists('publish_provider_label') ? publish_provider_label((string)publish_provider((string)($domain['zone'] ?? ''))) : 'The provider') . ' refused the change, so nothing was published: ' . $syncError;
                } else {
                    if ($syncError !== '') {
                        $errors[] = (function_exists('publish_provider_label') ? publish_provider_label((string)publish_provider((string)($domain['zone'] ?? ''))) : 'The provider') . ' refused the change (published locally anyway): ' . $syncError;
                    }

                    try {
                        apply_change_request($change, (string)$admin['username'], $note);
                    } catch (Throwable $e) {
                        if ($cfRows !== null) {
                            // The records are already at Cloudflare but the local change did not
                            // happen; the reconciler puts this right.
                            log_action(
                                'cf_sync_orphaned',
                                'domain',
                                (int)$domain['id'],
                                (string)$domain['name'] . ': Cloudflare updated, local change failed - run a full sync'
                            );
                        }
                        throw $e;
                    }

                    if ($cfRows !== null) {
                        publish_store_mapping((int)$domain['id'], $cfRows);
                    }

                    $change = change_request_by_id($id) ?? $change;
                    notify_applicant_change($domain, $change, domain_records((int)$domain['id']), true);
                    log_action(
                        'change_approved',
                        'domain',
                        (int)$domain['id'],
                        'Change request ' . $id . ' approved for ' . (string)$domain['name']
                            . ($note === '' ? '' : ' | note: ' . $note)
                    );
                    flash('The change has been approved and published.', 'ok');
                    redirect('changes.php');
                }
            } else {
                reject_change_request($change, (string)$admin['username'], $note);
                $change = change_request_by_id($id) ?? $change;
                notify_applicant_change($domain, $change, $proposed ?? [], false);
                log_action(
                    'change_rejected',
                    'domain',
                    (int)$domain['id'],
                    'Change request ' . $id . ' rejected for ' . (string)$domain['name']
                        . ($note === '' ? '' : ' | note: ' . $note)
                );
                flash('The change has been rejected; the live records were left untouched.', 'ok');
            }
            redirect('changes.php');
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            $errors[] = 'The decision could not be saved because of a server error.';
        }
    }
}

$diff = $proposed === null ? null : records_diff($live, $proposed);
$domainName = (string)$domain['name'];
$canApprove = $proposed !== null && $proposed !== [];
$pageTitle = (is_zh() ? '变更申请 #' : 'Change request #') . (int)$change['id'];

page_header($pageTitle);
?>
<nav class="adw-crumb" aria-label="Record review navigation"><a href="changes.php">All change requests</a>
  <span aria-hidden="true"> / </span><a href="edit.php?id=<?= (int)$domain['id'] ?>"><?= h($domainName) ?></a></nav>
<?= error_list($errors) ?>
<section class="adw-panel" aria-labelledby="adw-request">
  <div class="adw-heading"><h2 id="adw-request">Request details</h2><?= adw_status_badge((string)$change['status']) ?></div>
  <dl class="adw-facts">
    <div><dt>Domain</dt><dd><?= h($domainName) ?> · <?= h(adw_status_label((string)$domain['status'])) ?></dd></div>
    <div><dt>Applicant</dt><dd><?= h((string)$domain['registrant_name']) ?><span class="adw-meta"><?= h((string)$domain['registrant_email']) ?></span></dd></div>
    <div><dt>Submitted</dt><dd><?= h((string)$change['submitted_at']) ?><span class="adw-meta"><?= h((string)($change['submitted_ip'] ?? '')) ?></span></dd></div>
  </dl>
  <?php if (trim((string)($change['applicant_note'] ?? '')) !== ''): ?>
  <h3>Note from the applicant</h3><?= text_block((string)$change['applicant_note']) ?><?php endif; ?>
</section>

<section class="adw-panel" aria-labelledby="adw-comparison"><div class="adw-heading"><h2 id="adw-comparison">Record comparison</h2></div>
  <?php if ($diff === null): ?>
  <div class="msg error" role="alert">The stored proposal cannot be read. No comparison is available. Reject this change and ask the applicant to submit it again.</div>
  <?php else: ?>
  <div class="adw-cardgrid">
  <?php foreach (['added' => 'Added records', 'removed' => 'Removed records'] as $key => $label): ?>
    <div><h3><?= h($label) ?> <span class="adw-status"><?= count($diff[$key]) ?></span></h3>
      <?php if ($diff[$key] === []): ?><p class="adw-note">None</p>
      <?php else: ?><pre class="adw-code"><?= h(implode("\n", record_zone_lines($diff[$key], $domainName))) ?></pre><?php endif; ?>
    </div>
  <?php endforeach; ?></div>
  <p class="adw-note"><span>Unchanged records</span>: <?= count($diff['kept']) ?></p>
  <?php endif; ?>
  <details class="adw-bulk"><summary>View complete record sets</summary><div class="adw-cardgrid">
    <div><h3>Records live now</h3><?php if ($live === []): ?><p>No records on file.</p><?php else: ?>
      <pre class="adw-code"><?= h(implode("\n", record_zone_lines($live, $domainName))) ?></pre><?php endif; ?></div>
    <div><h3>Proposed records</h3><?php if ($proposed === null): ?><p>Unreadable proposal</p>
      <?php elseif ($proposed === []): ?><p>The proposal contains no records.</p>
      <?php else: ?><pre class="adw-code"><?= h(implode("\n", record_zone_lines($proposed, $domainName))) ?></pre><?php endif; ?></div>
  </div></details>
</section>

<section class="adw-panel" aria-labelledby="adw-decision"><div class="adw-heading"><h2 id="adw-decision">Decision</h2></div>
<?php if ((string)$change['status'] !== 'pending'): ?>
  <p><?= adw_status_badge((string)$change['status']) ?> <?= h((string)$change['decided_by']) ?> · <?= h(format_date((string)$change['decided_at'])) ?></p>
  <?php if (trim((string)($change['admin_note'] ?? '')) !== ''): ?><?= text_block((string)$change['admin_note']) ?><?php endif; ?>
<?php else: ?>
<form method="post" action="change.php?id=<?= (int)$change['id'] ?>">
  <?= csrf_field() ?>
  <p class="adw-note">Approving replaces the live set. Rejecting leaves it unchanged. The existing notification settings still apply.</p>
  <?php if (!$canApprove): ?><div class="msg info">Approval is unavailable because this proposal contains no readable records.</div><?php endif; ?>
  <div class="adw-fields">
    <div class="adw-field"><label for="action">Decision</label>
      <select id="action" name="action" required><option value="" selected>Choose an action</option>
      <?php if ($canApprove): ?><option value="approve">Approve and publish</option><?php endif; ?><option value="reject">Reject</option></select></div>
    <div class="adw-field adw-wide"><label for="admin-note">Note for the applicant (optional)</label>
      <input type="text" id="admin-note" name="admin_note" maxlength="500" value="<?= h((string)($_POST['admin_note'] ?? $change['admin_note'] ?? '')) ?>"></div>
    <button class="adw-btn" type="submit">Apply decision</button>
  </div>
</form>
<?php endif; ?></section>
<?php page_footer(); ?>
