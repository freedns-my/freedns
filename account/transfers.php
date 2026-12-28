<?php
declare(strict_types=1);

/** freedns.my - console: transfer out to DNSHE (ticket) or PUSH to another FreeDNS account. */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
member_workspace_assets();

$user   = require_user();
$errors = [];
transfer_sweep();

$action = post_scalar($_POST['action'] ?? '');
$pushRecipient = trim(post_scalar($_POST['recipient'] ?? ''));
$pushDomainId  = (int)($_POST['domain_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    if ($action === 'create') {
        $domain = user_domain($user, $pushDomainId);
        if ($domain === null) {
            $errors[] = t('val.transfer_own');
        } else {
            $result = transfer_create(
                $domain,
                $user,
                trim((string)($_POST['recipient_name'] ?? '')),
                trim((string)($_POST['recipient_email'] ?? '')),
                trim((string)($_POST['reason'] ?? ''))
            );
            if ($result['ok']) {
                flash(t('transfer.created'), 'ok');
                redirect(url('account/transfers.php?id=' . (int)$result['id']));
            }
            $errors[] = $result['error'];
        }
    }

    if ($action === 'push') {
        $domain = user_domain($user, $pushDomainId);
        if ($domain === null) {
            $errors[] = t('val.transfer_own');
        } elseif (post_scalar($_POST['confirm_push'] ?? '') !== '1') {
            $errors[] = t('member.confirm_push');
        } else {
            $result = transfer_push($domain, $user, trim((string)($_POST['recipient'] ?? '')));
            if (!empty($result['ok'])) {
                flash(t('member.push_complete', $domain['name'], $result['recipient_username']), 'ok');
                redirect(url('account/transfers.php'));
            }
            $errors[] = (string)$result['error'];
        }
    }

    if ($action === 'message') {
        $id      = (int)($_POST['id'] ?? 0);
        $request = transfer_by_id($id);
        $body    = trim((string)($_POST['body'] ?? ''));
        if ($request === null || strcasecmp((string)$request['requester_email'], (string)$user['email']) !== 0) {
            $errors[] = t('val.transfer_own');
        } elseif ($body === '') {
            $errors[] = t('val.transfer_empty');
        } else {
            transfer_message_add($id, 'applicant', (string)$user['username'], $body, false);
            log_action('transfer_message', 'domain', (int)$request['domain_id'],
                'Applicant wrote on ticket ' . $id);
            flash(t('transfer.message_saved'), 'ok');
            redirect(url('account/transfers.php?id=' . $id));
        }
    }

    if ($action === 'confirm') {
        $id      = (int)($_POST['id'] ?? 0);
        $request = transfer_by_id($id);
        if ($request === null) {
            $errors[] = t('val.transfer_own');
        } elseif (strcasecmp((string)$request['recipient_email'], (string)$user['email']) !== 0) {
            $errors[] = t('val.transfer_not_recipient');
        } elseif (transfer_seconds_left($request) <= 0) {
            $errors[] = t('val.transfer_expired');
        } else {
            $done = transfer_complete($id, (string)$user['username'], true);
            if ($done['ok']) {
                flash(t('transfer.confirmed'), 'ok');
                unset($GLOBALS['FD_CURRENT_USER']);
                redirect(url('account/transfers.php?id=' . $id));
            }
            $errors[] = $done['error'];
        }
    }

    if ($action === 'cancel') {
        $id      = (int)($_POST['id'] ?? 0);
        $request = transfer_by_id($id);
        if ($request !== null && strcasecmp((string)$request['requester_email'], (string)$user['email']) === 0
            && (string)$request['status'] === 'open') {
            db_query("UPDATE transfer_requests SET status = 'cancelled', updated_at = NOW() WHERE id = ?", [$id]);
            log_action('transfer_cancelled', 'domain', (int)$request['domain_id'], 'Ticket ' . $id . ' withdrawn');
            flash(t('transfer.cancelled'), 'ok');
            redirect(url('account/transfers.php'));
        }
        $errors[] = t('val.transfer_own');
    }
}

$id = (int)post_scalar($_GET['id'] ?? $_POST['id'] ?? '');
$current = $id > 0 ? transfer_by_id($id) : null;
if ($current !== null
    && strcasecmp((string)$current['requester_email'], (string)$user['email']) !== 0
    && strcasecmp((string)$current['recipient_email'], (string)$user['email']) !== 0) {
    $current = null;
}

$mine    = transfer_list_for_email((string)$user['email']);
$thread  = $current === null ? [] : transfer_messages((int)$current['id']);
$name    = $current === null ? '' : (string)db_value('SELECT name FROM domains WHERE id = ?',
    [(int)$current['domain_id']], '');
$isRecipient = $current !== null && strcasecmp((string)$current['recipient_email'], (string)$user['email']) === 0;

// DNSHE ticket: only active names under a DNSHE suffix, registered over 30 days, without a ticket.
// PUSH: any active name of this account; no age or suffix limit, blocked only by a running ticket
// (or a pending record change, which would otherwise belong to the old owner).
$ticketTable = transfer_table_ready();
$ticketFilter = $ticketTable ? "AND NOT EXISTS (SELECT 1 FROM transfer_requests tr WHERE tr.domain_id = d.id AND tr.status IN ('open','approved'))" : '';
$ownedDomains = db_all("SELECT d.id, d.name, d.zone, d.status, d.created_at, d.decided_at,
    EXISTS(SELECT 1 FROM change_requests c WHERE c.domain_id=d.id AND c.status='pending') AS pending_change
    FROM domains d WHERE LOWER(d.registrant_email)=? AND d.status='active' " . $ticketFilter . " ORDER BY d.name, d.id",
    [strtolower((string)$user['email'])]);
$transferable = [];
$pushable = [];
$suffixes = [];
foreach ($ownedDomains as $candidate) {
    $zone = (string)$candidate['zone'];
    $suffixes[$zone] ??= transfer_suffix_ok($zone);
    if ($suffixes[$zone] && transfer_age_days($candidate) >= FD_TRANSFER_MIN_AGE_DAYS) {
        $transferable[] = $candidate;
    }
    if (!(int)$candidate['pending_change']) { $pushable[] = $candidate; }
}
page_header(t('transfer.heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a></p>
    <h1><?= h(t('transfer.heading')) ?></h1><p class="fd-work-hint"><?= h(t('member.transfer_intro')) ?></p></div></header>
  <?= error_list($errors) ?>
<?php if ($current !== null): ?>
<section class="fd-work-panel fd-ticket-detail"><h2><?= h($name) ?> &middot; <?= h(t('transfer.ticket', (string)(int)$current['id'])) ?></h2>
<table>
  <tr><th><?= h(t('transfer.status_heading')) ?></th>
      <td><?= h(transfer_status_text((string)$current['status'])) ?>
      <?php $left = transfer_seconds_left($current); ?>
      <?php if ($left > 0): ?>
      &middot; <?= h(t('transfer.hours_left', (string)(int)ceil($left / 3600))) ?>
      <?php endif; ?></td></tr>
  <tr><th><?= h(t('transfer.requester')) ?></th><td><?= h((string)$current['requester_email']) ?></td></tr>
  <tr><th><?= h(t('transfer.recipient')) ?></th>
      <td><?= h((string)$current['recipient_name']) ?> &lt;<?= h((string)$current['recipient_email']) ?>&gt;</td></tr>
  <tr><th><?= h(t('transfer.opened')) ?></th><td><?= h((string)$current['created_at']) ?></td></tr>
  <?php if (trim((string)($current['reason'] ?? '')) !== ''): ?>
  <tr><th><?= h(t('transfer.reason')) ?></th><td><?= nl2br(h((string)$current['reason'])) ?></td></tr>
  <?php endif; ?>
</table>

<h3><?= h(t('transfer.thread')) ?></h3>
<?php if ($thread === []): ?>
<p><?= h(t('transfer.no_messages')) ?></p>
<?php else: ?>
<?php foreach ($thread as $message): ?>
<div class="msg <?= (string)$message['author'] === 'staff' ? 'info' : '' ?>">
  <strong><?= h((string)$message['author'] === 'staff'
      ? t('transfer.from_staff')
      : t('transfer.from_applicant', (string)($message['author_name'] ?? ''))) ?></strong>
  <span class="small"><?= h((string)$message['created_at']) ?></span>
  <div><?= nl2br(h((string)$message['body'])) ?></div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php if (strcasecmp((string)$current['requester_email'], (string)$user['email']) === 0
    && in_array((string)$current['status'], ['open', 'approved'], true)): ?>
<h3><?= h(t('transfer.write')) ?></h3>
<form method="post" action="<?= h(url('account/transfers.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="message">
<input type="hidden" name="id" value="<?= (int)$current['id'] ?>">
<label for="body"><?= h(t('transfer.message')) ?></label>
<textarea id="body" name="body" rows="4" required><?= h(post_scalar($_POST['body'] ?? '')) ?></textarea>
<p><input type="submit" value="<?= h(t('transfer.send')) ?>"></p>
</form>
<?php if ((string)$current['status'] === 'open'): ?>
<form method="post" action="<?= h(url('account/transfers.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="cancel">
<input type="hidden" name="id" value="<?= (int)$current['id'] ?>">
<p><input type="submit" value="<?= h(t('transfer.withdraw')) ?>"></p>
</form>
<?php endif; ?>
<?php endif; ?>

<?php if ($isRecipient && (string)$current['status'] === 'approved'): ?>
<h3><?= h(t('transfer.accept_heading')) ?></h3>
<p><?= h(t('transfer.accept_text')) ?></p>
<form method="post" action="<?= h(url('account/transfers.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="confirm">
<input type="hidden" name="id" value="<?= (int)$current['id'] ?>">
<p><input type="submit" value="<?= h(t('transfer.accept_submit')) ?>"></p>
</form>
<?php endif; ?>

<p><a href="<?= h(url('account/transfers.php')) ?>"><?= h(t('transfer.back')) ?></a></p>

</section>
<?php else: ?>

<section class="fd-work-panel" id="tickets"><h2><?= h(t('transfer.mine')) ?></h2>
<?php if ($mine === []): ?><p><?= h(t('transfer.none')) ?></p>
<?php else: ?><ul class="fd-object-list">
  <?php foreach ($mine as $row): ?><li>
    <a class="fd-domain-link" href="<?= h(url('account/transfers.php?id=' . (int)$row['id'])) ?>"><bdi><?= h((string)$row['name']) ?></bdi> · #<?= (int)$row['id'] ?></a>
    <dl class="fd-object-facts">
      <div><dt><?= h(t('transfer.status_heading')) ?></dt><dd><?= h(transfer_status_text((string)$row['status'])) ?></dd></div>
      <div><dt><?= h(t('transfer.role')) ?></dt><dd><?= h(t(strcasecmp((string)$row['requester_email'], (string)$user['email']) === 0 ? 'transfer.role_holder' : 'transfer.role_recipient')) ?></dd></div>
      <div><dt><?= h(t('transfer.opened')) ?></dt><dd><?= h(format_date($row['created_at'])) ?></dd></div>
    </dl>
  </li><?php endforeach; ?>
</ul><?php endif; ?></section>

<details class="fd-work-panel fd-transfer-choice" id="external"<?= $action === 'create' ? ' open' : '' ?>>
  <summary><?= h(t('member.transfer_external')) ?></summary>
  <p><?= h(t('member.transfer_ticket_rules')) ?></p>
  <?php if (!transfer_enabled()): ?><p><?= h(t('transfer.off')) ?></p>
  <?php elseif (!$transferable): ?><p><?= h(t('member.no_transferable')) ?></p>
  <?php else: ?>
  <form method="post" action="<?= h(url('account/transfers.php#external')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label for="domain_id"><?= h(t('transfer.name')) ?></label>
    <select id="domain_id" name="domain_id"><?php foreach ($transferable as $candidate): ?>
      <option value="<?= (int)$candidate['id'] ?>"<?= $action === 'create' && (int)$candidate['id'] === $pushDomainId ? ' selected' : '' ?>><?= h((string)$candidate['name']) ?></option>
    <?php endforeach; ?></select>
    <label for="recipient_name"><?= h(t('transfer.recipient_name')) ?></label>
    <input type="text" id="recipient_name" name="recipient_name" maxlength="190" value="<?= h(post_scalar($_POST['recipient_name'] ?? '')) ?>" required>
    <label for="recipient_email"><?= h(t('transfer.recipient_email')) ?></label>
    <input type="email" id="recipient_email" name="recipient_email" maxlength="190" value="<?= h(post_scalar($_POST['recipient_email'] ?? '')) ?>" required>
    <label for="reason"><?= h(t('transfer.reason')) ?></label>
    <textarea id="reason" name="reason" rows="3"><?= h(post_scalar($_POST['reason'] ?? '')) ?></textarea>
    <p><button class="btn btn-primary" type="submit"><?= h(t('transfer.submit')) ?></button></p>
  </form><p class="fd-work-hint"><?= h(t('transfer.hint')) ?></p>
  <?php endif; ?>
</details>
<details class="fd-work-panel fd-transfer-choice" id="push"<?= $action === 'push' ? ' open' : '' ?>>
  <summary><?= h(t('member.transfer_internal')) ?></summary>
  <p><?= h(t('member.push_rules')) ?></p>
  <?php if (!$pushable): ?><p><?= h(t('member.no_pushable')) ?></p>
  <?php else: ?>
    <form method="post" action="<?= h(url('account/transfers.php#push')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="push">
      <label for="push_domain_id"><?= h(t('transfer.name')) ?></label>
      <select id="push_domain_id" name="domain_id" required>
        <option value=""><?= h(t('member.choose_domain')) ?></option>
        <?php foreach ($pushable as $candidate): ?>
          <option value="<?= (int)$candidate['id'] ?>"<?= $action === 'push' && (int)$candidate['id'] === $pushDomainId ? ' selected' : '' ?>><?= h((string)$candidate['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <label for="push_recipient"><?= h(t('member.push_recipient')) ?></label>
      <input type="text" id="push_recipient" name="recipient" maxlength="190" value="<?= h($pushRecipient) ?>" required>
      <p><label class="fd-work-check"><input type="checkbox" name="confirm_push" value="1" required> <?= h(t('member.confirm_push')) ?></label></p>
      <button class="btn btn-outline" type="submit"><?= h(t('member.transfer_now')) ?></button>
    </form>
  <?php endif; ?>
</details>
<?php endif; ?>
<p><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.back_to_console')) ?></a></p>
</div>
<?php page_footer(); ?>
