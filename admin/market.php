<?php
declare(strict_types=1);

/** freedns.my - back office: the market place (review, pin, take down). Owner only. */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('The market place');
$errors = [];

if (!market_table_ready()) {
    page_header('Market place');
    echo '<div class="msg error">The <code>market_listings</code> table is missing; import '
        . '<code>upgrade-market.sql</code> (the <a href="' . h(url('selftest.php')) . '">self test</a> '
        . 'prints the SQL).</div>';
    page_footer();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = strtolower((string)($_POST['action'] ?? ''));
    $id     = (int)($_POST['id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));
    $staff  = (string)$admin['username'];

    if ($action === 'approve' || $action === 'reject') {
        $result = market_decide($id, $action === 'approve', $reason, $staff);
        if ($result['ok']) {
            flash($action === 'approve'
                ? 'The offer is visible in the market now.'
                : 'The offer was rejected and the seller was informed.', 'ok');
            redirect('market.php');
        }
        $errors[] = $result['error'];
    }

    if ($action === 'pin' || $action === 'unpin') {
        market_pin($id, $action === 'pin');
        flash($action === 'pin' ? 'The offer is pinned to the top.' : 'The pin was removed.', 'ok');
        redirect('market.php');
    }

    if ($action === 'remove') {
        market_remove($id, $staff);
        flash('The offer was taken down.', 'ok');
        redirect('market.php');
    }
}

$status = (string)($_GET['status'] ?? 'pending');
if (!in_array($status, ['pending', 'active', 'sold', 'withdrawn', 'rejected', 'all'], true)) {
    $status = 'pending';
}

$where  = $status === 'all' ? '' : ' WHERE l.status = ?';
$params = $status === 'all' ? [] : [$status];
$counts = array_fill_keys(['pending', 'active', 'sold', 'withdrawn', 'rejected'], 0);
foreach (db_all('SELECT status, COUNT(*) AS n FROM market_listings GROUP BY status') as $row) {
    $counts[(string)$row['status']] = (int)$row['n'];
}
$counts = ['all' => array_sum($counts)] + $counts;
$pager = paginate($counts[$status], 40, max(1, (int)($_GET['page'] ?? 1)));
$rows = db_all(
    'SELECT l.id, l.domain, l.price, l.currency, l.transfer_price, l.negotiable, l.registrar, l.expires_on,
            l.seller_email, l.contact_email, l.status, l.pinned, l.description, l.reject_reason,
            (SELECT COUNT(*) FROM market_enquiries e WHERE e.listing_id = l.id) AS enquiries
     FROM market_listings l' . $where . ' ORDER BY l.pinned DESC, l.id DESC LIMIT '
        . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'],
    $params
);

page_header('Market place');
?>
<p class="adw-intro">Review listings from account holders. Approvals make a listing public; rejections notify the seller.</p>
<p class="adw-note"><?= h(t('market.disclaimer')) ?></p>
<?= error_list($errors) ?>
<?= adw_status_tabs($counts, $status) ?>
<section class="adw-panel" aria-labelledby="adw-listings"><div class="adw-heading"><h2 id="adw-listings">Market listings</h2>
  <span class="adw-note"><span>Matching listings</span>: <?= number_format($counts[$status]) ?></span></div>
<?php if ($rows === []): ?><div class="adw-empty">No matching listings.</div>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">Domain</th><th scope="col">Price</th><th scope="col">Seller</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?>
  <tr>
    <td data-label="<?= adw_column('Domain') ?>"><div><strong><code><?= h((string)$row['domain']) ?></code></strong>
      <span class="adw-secondary">#<?= (int)$row['id'] ?><?= (int)$row['pinned'] === 1 ? ' · ' . h(admin_zh_text('Pinned')) : '' ?></span>
      <details class="adw-row-tools"><summary>Listing details</summary>
       <dl class="adw-minifacts">
        <dt>Registrar</dt><dd><?= h((string)($row['registrar'] ?? '—')) ?></dd>
        <dt>Expires</dt><dd><?= h((string)($row['expires_on'] ?? '—')) ?></dd>
        <dt>Transfer</dt><dd><?= h(market_money($row['transfer_price'] === null ? null : (string)$row['transfer_price'])) ?></dd>
        <dt>Requests</dt><dd><?= number_format((int)$row['enquiries']) ?></dd>
        <?php if (trim((string)($row['description'] ?? '')) !== ''): ?><dt>Description</dt><dd><?= admin_literal((string)$row['description'], true) ?></dd><?php endif; ?>
        <?php if (trim((string)($row['reject_reason'] ?? '')) !== ''): ?><dt>Reason</dt><dd><?= admin_literal((string)$row['reject_reason']) ?></dd><?php endif; ?>
       </dl></details></div></td>
    <td data-label="<?= adw_column('Price') ?>"><div><?= h(market_money($row['price'] === null ? null : (string)$row['price'])) ?> <?= h((string)$row['currency']) ?>
        <?php if ((int)$row['negotiable'] === 1): ?><span class="adw-secondary">Negotiable</span><?php endif; ?></div></td>
    <td data-label="<?= adw_column('Seller') ?>"><div><?= h((string)$row['seller_email']) ?>
       <?php if ($row['contact_email'] !== $row['seller_email']): ?><span class="adw-secondary"><?= h((string)$row['contact_email']) ?></span><?php endif; ?></div></td>
    <td data-label="<?= adw_column('Status') ?>"><?= h(market_status_text((string)$row['status'])) ?></td>
    <td data-label="<?= adw_column('Actions') ?>"><div>
      <?php if ((string)$row['status'] === 'pending'): ?>
      <form class="inline" method="post" action="market.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
        <input type="submit" value="Approve">
      </form>
      <form class="inline" method="post" action="market.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reject">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
        <input type="text" name="reason" maxlength="190" aria-label="<?= h((is_zh() ? '拒绝原因：' : 'Reason for rejection: ') . (string)$row['domain']) ?>" placeholder="<?= h(admin_zh_text('Reason')) ?>">
        <input type="submit" value="Reject">
      </form>
      <?php endif; ?>
      <?php if ((string)$row['status'] === 'active'): ?>
      <form class="inline" method="post" action="market.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= (int)$row['pinned'] === 1 ? 'unpin' : 'pin' ?>">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
        <input type="submit" value="<?= (int)$row['pinned'] === 1 ? 'Unpin' : 'Pin to top' ?>">
      </form>
      <form class="inline" method="post" action="market.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="remove">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
        <input type="submit" value="Take down">
      </form>
      <?php endif; ?>
      <?php if (in_array((string)$row['status'], ['active','sold'], true)): ?>
        <a href="<?= h(url('market.php?id=' . (int)$row['id'])) ?>">View public listing</a>
      <?php endif; ?></div>
    </td>
  </tr>
  <?php endforeach; ?>
</tbody></table><?php endif; ?>
<?= adw_pager($pager, ['status' => $status]) ?>
</section>
<section class="adw-panel" aria-labelledby="adw-recent-enquiries"><div class="adw-heading"><h2 id="adw-recent-enquiries">Recent requests</h2><span class="adw-note">Latest 20</span></div>
<?php $last = db_all(
    'SELECT e.*, l.domain FROM market_enquiries e JOIN market_listings l ON l.id = e.listing_id
     ORDER BY e.id DESC LIMIT 20'
); ?>
<?php if ($last === []): ?>
<div class="adw-empty">Nobody applied yet.</div>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">When</th><th scope="col">Domain</th><th scope="col">Buyer</th><th scope="col">Message</th></tr></thead><tbody>
  <?php foreach ($last as $row): ?>
  <tr><td data-label="<?= adw_column('When') ?>"><?= h((string)$row['created_at']) ?></td>
      <td data-label="<?= adw_column('Domain') ?>"><code><?= h((string)$row['domain']) ?></code></td>
      <td data-label="<?= adw_column('Buyer') ?>"><div><?= admin_literal((string)($row['buyer_name'] ?? '')) ?><span class="adw-secondary"><?= h((string)$row['buyer_email']) ?></span></div></td>
      <td data-label="<?= adw_column('Message') ?>"><?= admin_literal(shorten((string)($row['message'] ?? ''), 200), true) ?></td></tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php
page_footer();
