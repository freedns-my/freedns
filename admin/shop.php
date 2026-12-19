<?php
declare(strict_types=1);

/**
 * freedns.my - back office: the STAR shop.
 *
 * The operator sets the exchange rate and the discounts, creates coupon codes, lists server products and
 * delivers (or cancels) the server orders. Payment merchant credentials live here too; the shop only calls
 * NodeLoc when both the pid and the key are filled in.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('The shop');
$errors = [];
$notice = '';

$ready = stars_schema_ready();

/* ------------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'settings') {
        $texts = [
            'star_energy_per_star', 'star_energy_per_star_after', 'star_energy_rate_start',
            'star_new_user_hours', 'star_new_user_hours_after', 'star_new_discount',
            'star_new_discount_after', 'star_new_user_policy_start', 'star_old_discount',
            'star_domain_permanent_price', 'star_coupon_cap', 'star_free_max_stars',
            'nodeloc_epay_pid', 'nodeloc_epay_endpoint', 'nodeloc_epay_energy_per_unit',
            'quota_star_price', 'quota_new_user_start', 'quota_new_user_limit', 'invite_reward_stars',
            'welcome_voucher_count', 'welcome_voucher_hours',
            'nodeloc_epay_notify', 'nodeloc_epay_return', 'nodeloc_epay_type',
        ];
        $changed = 0;
        foreach ($texts as $key) {
            $value = trim((string)($_POST[$key] ?? ''));
            if ((string)setting($key, '') !== $value) {
                set_setting($key, $value);
                $changed++;
            }
        }
        $key = trim((string)($_POST['nodeloc_epay_key'] ?? ''));
        if ($key !== '' && (string)setting('nodeloc_epay_key', '') !== $key) {
            set_setting('nodeloc_epay_key', $key);
            $changed++;
        }
        $want = isset($_POST['star_shop_enabled']) ? '1' : '0';
        if ((string)setting('star_shop_enabled', '1') !== $want) {
            set_setting('star_shop_enabled', $want);
            $changed++;
        }
        log_action('star_settings', 'settings', null, $changed . ' value(s) changed by ' . (string)$admin['username']);
        flash($changed === 0 ? 'Nothing changed.' : 'Saved (' . $changed . ' value(s)).', 'ok');
        redirect('shop.php');
    }

    if ($action === 'coupon_add') {
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $percent = (int)($_POST['percent_off'] ?? 0);
        $maxUses = (int)($_POST['max_uses'] ?? 1);
        $expires = trim((string)($_POST['expires_at'] ?? ''));
        if (preg_match('/^[A-Z0-9_-]{3,64}$/', $code) !== 1) {
            $errors[] = 'The code has to be 3-64 characters: A-Z, 0-9, dash or underscore.';
        } elseif ($percent < 1 || $percent > 100) {
            $errors[] = 'The coupon discount must be between 1 and 100 percent.';
        } elseif ($expires !== '' && strtotime($expires) === false) {
            $errors[] = 'The expiry date is not valid.';
        } elseif (db_one('SELECT id FROM star_coupons WHERE UPPER(code) = ?', [$code]) !== null) {
            $errors[] = 'That coupon code already exists.';
        } else {
            db_query(
                'INSERT INTO star_coupons (code, percent_off, max_uses, used_count, expires_at, active, created_at, updated_at)
                 VALUES (?, ?, ?, 0, ?, 1, NOW(), NOW())',
                [$code, $percent, max(0, $maxUses), $expires !== '' ? date('Y-m-d H:i:s', strtotime($expires)) : null]
            );
            log_action('star_coupon_add', 'coupon', null, $code . ' ' . $percent . '%');
            flash('Coupon created.', 'ok');
            redirect('shop.php');
        }
    }

    if ($action === 'coupon_edit') {
        $id = (int)($_POST['id'] ?? 0);
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $percent = (int)($_POST['percent_off'] ?? 0);
        $maxUses = (int)($_POST['max_uses'] ?? 1);
        $expires = trim((string)($_POST['expires_at'] ?? ''));
        $active = isset($_POST['active']) ? 1 : 0;
        $row = db_one('SELECT * FROM star_coupons WHERE id = ? LIMIT 1', [$id]);
        if ($row === null) {
            $errors[] = 'That coupon does not exist.';
        } elseif (preg_match('/^[A-Z0-9_-]{3,64}$/', $code) !== 1) {
            $errors[] = 'The code has to be 3-64 characters: A-Z, 0-9, dash or underscore.';
        } elseif ($percent < 1 || $percent > 100) {
            $errors[] = 'The coupon discount must be between 1 and 100 percent.';
        } elseif ($expires !== '' && strtotime($expires) === false) {
            $errors[] = 'The expiry date is not valid.';
        } elseif (db_one('SELECT id FROM star_coupons WHERE UPPER(code) = ? AND id <> ?', [$code, $id]) !== null) {
            $errors[] = 'Another coupon already uses that code.';
        } else {
            db_query('UPDATE star_coupons SET code = ?, percent_off = ?, max_uses = ?, expires_at = ?, active = ?,
                         updated_at = NOW() WHERE id = ?',
                [$code, $percent, max(0, $maxUses), $expires !== '' ? date('Y-m-d H:i:s', strtotime($expires)) : null,
                 $active, $id]);
            log_action('star_coupon_edit', 'coupon', $id, $code . ' ' . $percent . '%');
            flash('Coupon updated.', 'ok');
            redirect('shop.php');
        }
    }

    if ($action === 'coupon_toggle') {
        db_query('UPDATE star_coupons SET active = 1 - active, updated_at = NOW() WHERE id = ?',
            [(int)($_POST['id'] ?? 0)]);
        redirect('shop.php');
    }

    if ($action === 'product_save') {
        $name = trim((string)($_POST['name'] ?? ''));
        $specs = trim((string)($_POST['specs'] ?? ''));
        $stars = (int)($_POST['stars'] ?? 0);
        $stock = (int)($_POST['stock'] ?? -1);
        $description = trim((string)($_POST['description'] ?? ''));
        $sort = (int)($_POST['sort'] ?? 0);
        $active = isset($_POST['active']) ? 1 : 0;
        if ($name === '') {
            $errors[] = 'A product name is needed.';
        } elseif ($stars < 1) {
            $errors[] = 'The STAR price has to be at least 1.';
        } else {
            db_query(
                'INSERT INTO star_server_products (name, specs, stars, stock, active, description, sort, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                [$name, $specs !== '' ? $specs : null, $stars, $stock, $active,
                 $description !== '' ? $description : null, $sort]
            );
            log_action('star_product_add', 'product', null, $name . ' for ' . $stars . ' STAR');
            flash('Product added.', 'ok');
            redirect('shop.php');
        }
    }

    if ($action === 'product_toggle') {
        db_query('UPDATE star_server_products SET active = 1 - active, updated_at = NOW() WHERE id = ?',
            [(int)($_POST['id'] ?? 0)]);
        redirect('shop.php');
    }

    if ($action === 'server_fulfil') {
        db_query("UPDATE star_server_orders SET status = 'fulfilled', fulfilled_at = NOW(), note = ? 
                  WHERE id = ? AND status = 'pending'",
            [substr(trim((string)($_POST['note'] ?? '')), 0, 255), (int)($_POST['id'] ?? 0)]);
        flash('Order marked as delivered.', 'ok');
        redirect('shop.php');
    }

    if ($action === 'server_cancel') {
        $order = db_one('SELECT * FROM star_server_orders WHERE id = ? AND status = ? LIMIT 1',
            [(int)($_POST['id'] ?? 0), 'pending']);
        if ($order !== null) {
            db_query("UPDATE star_server_orders SET status = 'cancelled', note = ? WHERE id = ?",
                [substr(trim((string)($_POST['note'] ?? 'cancelled')), 0, 255), (int)$order['id']]);
            stars_change((int)$order['user_id'], (int)$order['stars'], 'refund', 'server_order', (int)$order['id'],
                'refund for ' . (string)$order['product_name']);
            db_query('UPDATE star_server_products SET stock = stock + 1 WHERE id = ?', [(int)$order['product_id']]);
            log_action('star_server_cancel', 'server_order', (int)$order['id'], 'refunded ' . $order['stars'] . ' STAR');
        }
        flash('Order cancelled and STARs refunded.', 'ok');
        redirect('shop.php');
    }
}

$coupons = $ready ? (db_all('SELECT * FROM star_coupons ORDER BY id DESC LIMIT 100') ?: []) : [];
$editCoupon = null;
$editCouponId = (int)($_GET['edit_coupon'] ?? 0);
if ($editCouponId > 0 && $ready) {
    $editCoupon = db_one('SELECT * FROM star_coupons WHERE id = ? LIMIT 1', [$editCouponId]);
}
$products = $ready ? (db_all('SELECT * FROM star_server_products ORDER BY sort ASC, id DESC') ?: []) : [];
$serverOrders = $ready ? (db_all('SELECT o.*, u.username, u.email FROM star_server_orders o
    LEFT JOIN users u ON u.id = o.user_id ORDER BY o.id DESC LIMIT 100') ?: []) : [];
$topupOrders = $ready ? (db_all('SELECT o.*, u.username, u.email FROM star_orders o LEFT JOIN users u ON u.id = o.user_id
    ORDER BY o.id DESC LIMIT 200') ?: []) : [];
$topupTotals = $ready ? (db_all("SELECT u.id, u.username, u.email, SUM(o.stars) AS stars, COUNT(*) AS orders,
        MAX(o.paid_at) AS last_paid
    FROM star_orders o JOIN users u ON u.id = o.user_id
    WHERE o.status = 'paid'
    GROUP BY u.id, u.username, u.email
    ORDER BY stars DESC, u.id ASC
    LIMIT 200") ?: []) : [];
$totalPaidStars = 0;
foreach ($topupTotals as $row) { $totalPaidStars += (int)$row['stars']; }
$vouchers = ($ready && function_exists('star_voucher_table_ready') && star_voucher_table_ready())
    ? (db_all('SELECT v.*, u.username, u.email FROM star_vouchers v LEFT JOIN users u ON u.id = v.user_id
        ORDER BY v.id DESC LIMIT 100') ?: []) : [];
$notify = trim((string)setting('nodeloc_epay_notify', 'https://freedns.my/pay/nodeloc-notify.php'));

page_header('STAR shop');
?>
<h1>STAR shop</h1>
<p>
  STARs are bought with NodeLoc energy through the Epay-compatible cashier. The account age selects the
  automatic discount (new-account window before/after the scheduled 2027-01-01 change; everyone else: permanent old-user discount); coupons
  are added on top. STARs buy server products (delivered from here) or make a name permanent.
</p>
<?= error_list($errors) ?>
<?php if (!$ready): ?>
  <div class="msg error">The STAR tables are missing. Import the STAR schema first.</div>
<?php endif; ?>

<h2>Settings</h2>
<form method="post" action="shop.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="settings">
  <p><label><input type="checkbox" name="star_shop_enabled" value="1"
    <?= setting_bool('star_shop_enabled', true) ? 'checked' : '' ?>> Shop open</label></p>
  <label>Base energy per STAR (before change date)</label>
  <input type="text" name="star_energy_per_star" size="6" value="<?= h((string)setting('star_energy_per_star', '20')) ?>">
  <label>Base energy per STAR (from change date)</label>
  <input type="text" name="star_energy_per_star_after" size="6" value="<?= h((string)setting('star_energy_per_star_after', '40')) ?>">
  <label>Rate change date (Asia/Shanghai)</label>
  <input type="text" name="star_energy_rate_start" size="22" value="<?= h((string)setting('star_energy_rate_start', '2027-01-01 00:00:00')) ?>">
  <label>New-account window (hours, before change date)</label>
  <input type="text" name="star_new_user_hours" size="6" value="<?= h((string)setting('star_new_user_hours', '24')) ?>">
  <label>New-account discount (%, before change date)</label>
  <input type="text" name="star_new_discount" size="6" value="<?= h((string)setting('star_new_discount', '50')) ?>">
  <label>New-account window after change (hours)</label>
  <input type="text" name="star_new_user_hours_after" size="6" value="<?= h((string)setting('star_new_user_hours_after', '12')) ?>">
  <label>New-account discount after change (%)</label>
  <input type="text" name="star_new_discount_after" size="6" value="<?= h((string)setting('star_new_discount_after', '40')) ?>">
  <label>New-account policy change date (Asia/Shanghai)</label>
  <input type="text" name="star_new_user_policy_start" size="22" value="<?= h((string)setting('star_new_user_policy_start', '2027-01-01 00:00:00')) ?>">
  <label>Old-account discount (%)</label>
  <input type="text" name="star_old_discount" size="6" value="<?= h((string)setting('star_old_discount', '40')) ?>">
  <label>Permanent upgrade price (STAR)</label>
  <input type="text" name="star_domain_permanent_price" size="6" value="<?= h((string)setting('star_domain_permanent_price', '1')) ?>">
  <label>Maximum total discount (%)</label>
  <input type="text" name="star_coupon_cap" size="6" value="<?= h((string)setting('star_coupon_cap', '100')) ?>">
  <label>Maximum STAR per order with a 100% coupon</label>
  <input type="text" name="star_free_max_stars" size="6" value="<?= h((string)setting('star_free_max_stars', '20')) ?>">
  <label>Quota shop: STAR per extra domain slot</label>
  <input type="text" name="quota_star_price" size="6" value="<?= h((string)setting('quota_star_price', '1')) ?>">
  <label>New-user quota policy start (Y-m-d H:i:s)</label>
  <input type="text" name="quota_new_user_start" size="22" value="<?= h((string)setting('quota_new_user_start', '2027-12-01 00:00:00')) ?>">
  <label>New-user starting quota (after the policy start)</label>
  <input type="text" name="quota_new_user_limit" size="6" value="<?= (int)quota_new_user_limit() ?>">
  <label>Invite reward (STAR per successful invite)</label>
  <input type="text" name="invite_reward_stars" size="6" value="<?= h((string)setting('invite_reward_stars', '1')) ?>">
  <label>Welcome vouchers for new users</label>
  <input type="text" name="welcome_voucher_count" size="6" value="<?= h((string)setting('welcome_voucher_count', '3')) ?>">
  <label>Welcome-voucher validity (hours)</label>
  <input type="text" name="welcome_voucher_hours" size="6" value="<?= h((string)setting('welcome_voucher_hours', '24')) ?>">

  <h2>NodeLoc payment (Epay compatible, MD5)</h2>
  <p class="hint">In the NodeLoc payment application use this callback URL:
    <code><?= h($notify) ?></code>. The application name can be “freedns.my STAR shop”, website
    <code>https://freedns.my</code>, signature MD5.</p>
  <label>Merchant pid</label>
  <input type="text" name="nodeloc_epay_pid" size="30" value="<?= h((string)setting('nodeloc_epay_pid', '')) ?>">
  <label>Merchant key (leave empty to keep the saved one)</label>
  <input type="password" name="nodeloc_epay_key" autocomplete="new-password">
  <label>Create-order URL</label>
  <input type="text" name="nodeloc_epay_endpoint" size="80"
         value="<?= h((string)setting('nodeloc_epay_endpoint', 'https://www.nodeloc.com/payment/api/pay/create')) ?>">
  <label>Energy per currency unit (1 = shop money is already energy)</label>
  <input type="text" name="nodeloc_epay_energy_per_unit" size="8"
         value="<?= h((string)setting('nodeloc_epay_energy_per_unit', '1')) ?>">
  <label>Notify URL</label>
  <input type="text" name="nodeloc_epay_notify" size="80" value="<?= h($notify) ?>">
  <label>Return URL</label>
  <input type="text" name="nodeloc_epay_return" size="80"
         value="<?= h((string)setting('nodeloc_epay_return', 'https://freedns.my/account/shop.php?paid=1')) ?>">
  <label>Payment type (optional; e.g. alipay / wxpay)</label>
  <input type="text" name="nodeloc_epay_type" size="20" value="<?= h((string)setting('nodeloc_epay_type', '')) ?>">
  <p><input type="submit" value="Save"></p>
</form>

<h2>Coupons</h2>
<p class="hint">Each coupon can be used <strong>once per account</strong>; the Used / Max column is the global cap.
  Existing coupons can be edited below; the code, discount, uses and expiry all remain editable.</p>
<form method="post" action="shop.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="coupon_add">
  <label>Code</label><input type="text" name="code" size="20" placeholder="STAR10">
  <label>Discount (%)</label><input type="text" name="percent_off" size="5" value="10">
  <label>Max uses (0 = unlimited)</label><input type="text" name="max_uses" size="6" value="1">
  <label>Expires (optional, YYYY-MM-DD)</label><input type="text" name="expires_at" size="12">
  <input type="submit" value="Add coupon">
</form>
<?php if ($editCoupon !== null): ?>
<h3 id="edit-coupon">Edit coupon <code><?= h((string)$editCoupon['code']) ?></code></h3>
<p class="hint">Change any field below and save. The table stays underneath so you can see the other coupons.</p>
<form method="post" action="shop.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="coupon_edit">
  <input type="hidden" name="id" value="<?= (int)$editCoupon['id'] ?>">
  <label>Code</label><input type="text" name="code" size="20" value="<?= h((string)$editCoupon['code']) ?>" required autofocus>
  <label>Discount (%)</label><input type="text" name="percent_off" size="5" value="<?= (int)$editCoupon['percent_off'] ?>" required>
  <label>Max uses (0 = unlimited)</label><input type="text" name="max_uses" size="6" value="<?= (int)$editCoupon['max_uses'] ?>">
  <label>Expires (optional, YYYY-MM-DD)</label><input type="text" name="expires_at" size="12"
    value="<?= h((string)($editCoupon['expires_at'] ?? '')) ?>">
  <label><input type="checkbox" name="active" value="1" <?= (int)$editCoupon['active'] === 1 ? 'checked' : '' ?>> Active</label>
  <input type="submit" value="Save coupon">
  <a href="shop.php">Cancel</a>
</form>
<?php endif; ?>
<?php if ($editCoupon !== null): ?>
<script>document.getElementById('edit-coupon')?.scrollIntoView({block:'start'});</script>
<?php endif; ?>
<table>
  <tr><th>Code</th><th>%</th><th>Used / Max</th><th>Per account</th><th>Expires</th><th>Active</th><th></th></tr>
  <?php foreach ($coupons as $coupon): ?>
  <tr>
    <td><code><?= h((string)$coupon['code']) ?></code></td>
    <td><?= (int)$coupon['percent_off'] ?>%</td>
    <td><?= (int)$coupon['used_count'] ?> / <?= (int)$coupon['max_uses'] === 0 ? '∞' : (int)$coupon['max_uses'] ?></td>
    <td>1 use</td>
    <td><?= h((string)($coupon['expires_at'] ?? '-')) ?></td>
    <td><?= (int)$coupon['active'] === 1 ? 'yes' : 'no' ?></td>
    <td><a href="shop.php?edit_coupon=<?= (int)$coupon['id'] ?>#edit-coupon">Edit</a>
      <form method="post" action="shop.php" style="display:inline"><?= csrf_field() ?>
      <input type="hidden" name="action" value="coupon_toggle">
      <input type="hidden" name="id" value="<?= (int)$coupon['id'] ?>">
      <input type="submit" value="Toggle"></form></td>
  </tr>
  <?php endforeach; ?>
</table>

<h2>Server products</h2>
<form method="post" action="shop.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="product_save">
  <label>Name</label><input type="text" name="name" size="30" required>
  <label>Specs</label><input type="text" name="specs" size="40">
  <label>Price (STAR)</label><input type="text" name="stars" size="6" required>
  <label>Stock (-1 = unlimited)</label><input type="text" name="stock" size="6" value="-1">
  <label>Sort</label><input type="text" name="sort" size="4" value="0">
  <label>Description</label><input type="text" name="description" size="60">
  <label><input type="checkbox" name="active" value="1" checked> Active</label>
  <input type="submit" value="Add product">
</form>
<table>
  <tr><th>Name</th><th>Specs</th><th>STAR</th><th>Stock</th><th>Active</th><th></th></tr>
  <?php foreach ($products as $product): ?>
  <tr>
    <td><strong><?= h((string)$product['name']) ?></strong></td>
    <td><?= h((string)($product['specs'] ?? '')) ?></td>
    <td><?= (int)$product['stars'] ?></td>
    <td><?= (int)$product['stock'] < 0 ? '∞' : (int)$product['stock'] ?></td>
    <td><?= (int)$product['active'] === 1 ? 'yes' : 'no' ?></td>
    <td><form method="post" action="shop.php"><?= csrf_field() ?>
      <input type="hidden" name="action" value="product_toggle">
      <input type="hidden" name="id" value="<?= (int)$product['id'] ?>">
      <input type="submit" value="Toggle"></form></td>
  </tr>
  <?php endforeach; ?>
</table>

<h2>Server orders</h2>
<table>
  <tr><th>#</th><th>User</th><th>Product</th><th>STAR</th><th>Status</th><th>Created</th><th></th></tr>
  <?php foreach ($serverOrders as $order): ?>
  <tr>
    <td><?= (int)$order['id'] ?></td>
    <td><?= h((string)($order['username'] ?? '')) ?><br><span class="small"><?= h((string)($order['email'] ?? '')) ?></span></td>
    <td><?= h((string)$order['product_name']) ?></td>
    <td><?= (int)$order['stars'] ?></td>
    <td><?= h((string)$order['status']) ?></td>
    <td class="small"><?= h((string)$order['created_at']) ?></td>
    <td>
      <?php if ((string)$order['status'] === 'pending'): ?>
      <form method="post" action="shop.php" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="server_fulfil">
        <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">
        <input type="text" name="note" size="18" placeholder="delivery note">
        <input type="submit" value="Delivered">
      </form>
      <form method="post" action="shop.php" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="server_cancel">
        <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">
        <input type="submit" value="Cancel + refund">
      </form>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
</table>

<h2>Vouchers</h2>
<p class="hint">Only a hash of each code is stored; the plain code was shown once to the holder and mailed once.
  A voucher is single use and belongs to the account that bought it.</p>
<table>
  <tr><th>#</th><th>User</th><th>Type</th><th>Product</th><th>STAR</th><th>Status</th><th>E-mail</th><th>Created</th><th>Used</th></tr>
  <?php foreach ($vouchers as $voucher): ?>
  <tr>
    <td><?= (int)$voucher['id'] ?></td>
    <td><?= h((string)($voucher['username'] ?? '')) ?><br><span class="small"><?= h((string)($voucher['email'] ?? '')) ?></span></td>
    <td><?= h((string)$voucher['kind'] === 'server' ? 'server' : 'domain permanent') ?></td>
    <td><?= h((string)($voucher['product_name'] ?? '')) ?></td>
    <td><?= (int)$voucher['stars_paid'] ?></td>
    <td><?= h((string)$voucher['status']) ?></td>
    <td><?= (int)$voucher['email_sent'] === 1 ? 'sent' : '<span class="err">failed</span><br><span class="small">' . h(substr((string)($voucher['email_error'] ?? ''), 0, 80)) . '</span>' ?></td>
    <td class="small"><?= h((string)$voucher['created_at']) ?></td>
    <td class="small"><?= h((string)($voucher['used_at'] ?? '-')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>

<h2>Who exchanged how many STARs</h2>
<p class="hint">Paid top-up orders only. Total paid: <strong><?= (int)$totalPaidStars ?> STAR</strong>.</p>
<?php if ($topupTotals === []): ?>
<p>No paid STAR top-ups yet.</p>
<?php else: ?>
<table>
  <tr><th>User</th><th>E-mail</th><th>Paid STARs</th><th>Paid orders</th><th>Last paid</th></tr>
  <?php foreach ($topupTotals as $row): ?>
  <tr>
    <td><strong><?= h((string)$row['username']) ?></strong></td>
    <td class="small"><?= h((string)($row['email'] ?? '')) ?></td>
    <td>+<?= (int)$row['stars'] ?></td>
    <td><?= (int)$row['orders'] ?></td>
    <td class="small"><?= h((string)($row['last_paid'] ?? '-')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Top-up details</h2>
<table>
  <tr><th>Order</th><th>User</th><th>E-mail</th><th>STAR</th><th>Energy</th><th>Discount</th><th>Status</th><th>Created</th><th>Paid at</th></tr>
  <?php foreach ($topupOrders as $order): ?>
  <tr>
    <td class="small"><code><?= h((string)$order['order_no']) ?></code></td>
    <td><?= h((string)($order['username'] ?? '')) ?></td>
    <td class="small"><?= h((string)($order['email'] ?? '')) ?></td>
    <td>+<?= (int)$order['stars'] ?></td>
    <td><?= (int)$order['energy'] ?></td>
    <td><?= (int)$order['discount_percent'] ?>%<?= $order['coupon_code'] ? ' (' . h((string)$order['coupon_code']) . ')' : '' ?></td>
    <td><?= h((string)$order['status']) ?></td>
    <td class="small"><?= h((string)$order['created_at']) ?></td>
    <td class="small"><?= h((string)($order['paid_at'] ?? '-')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php
page_footer();
