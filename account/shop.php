<?php
declare(strict_types=1);

/**
 * freedns.my - console: the STAR shop.
 *
 * STARs are bought with NodeLoc energy (the cashier is called through its Epay-compatible API), then spent
 * on cloud-server products or on making one name permanent. The account age decides the automatic discount
 * and a coupon adds to it; the numbers live in the back office.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $zhText, string $enText): string => $zh ? $zhText : $enText;

$errors  = [];
$notice  = '';
$balance = star_balance((int)$user['id']);
$ready   = star_shop_enabled();
$paymentReady = trim((string)setting('nodeloc_epay_pid', '')) !== ''
    && trim((string)setting('nodeloc_epay_key', '')) !== '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $ready) {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'topup') {
        $stars  = (int)($_POST['stars'] ?? 0);
        $coupon = (string)($_POST['coupon'] ?? '');
        $quote  = star_quote($user, $stars, $coupon);
        if (empty($quote['ok'])) {
            $errors[] = match ((string)$quote['error']) {
                'missing'  => $txt('优惠码不存在。', 'That coupon does not exist.'),
                'inactive' => $txt('优惠码已停用。', 'That coupon is switched off.'),
                'used'     => $txt('优惠码已经用完了。', 'That coupon has been used up.'),
                'used_account' => $txt('这个优惠码每个账户只能使用一次。', 'This coupon can only be used once per account.'),
                'free_limit' => $txt('100% 优惠码单次最多购买 ' . star_free_max_stars() . ' STAR。', 'A 100% coupon can buy at most ' . star_free_max_stars() . ' STAR per order.'),
                'expired'  => $txt('优惠码已过期。', 'That coupon has expired.'),
                default    => $txt('优惠码不可用。', 'That coupon cannot be used.'),
            };
        } elseif (!$paymentReady && (int)$quote['energy'] > 0) {
            $errors[] = $txt('支付通道还没配置好，请联系站长。', 'The payment channel is not configured yet; contact the operator.');
        } else {
            $order = star_order_create($user, $quote);
            $couponRow = null;
            if ($order !== [] && (string)($quote['coupon_code'] ?? '') !== '') {
                $couponRow = db_one('SELECT id FROM star_coupons WHERE UPPER(code) = ? LIMIT 1',
                    [strtoupper((string)$quote['coupon_code'])]);
            }
            $reserved = true;
            if ($order !== [] && $couponRow !== null) {
                $reserved = star_coupon_reserve((int)$couponRow['id'], (int)$user['id'], (int)$order['id']);
            }
            if ($order === [] || !$reserved) {
                if ($order !== []) {
                    db_query("UPDATE star_orders SET status = 'failed' WHERE id = ?", [(int)$order['id']]);
                }
                $errors[] = $reserved
                    ? $txt('无法创建订单，请稍后再试。', 'The order could not be created; try again later.')
                    : $txt('这个优惠码每个账户只能使用一次。', 'This coupon can only be used once per account.');
            } elseif ((int)$order['energy'] <= 0) {
                // A 100% discount means there is nothing to charge: credit the STARs directly.
                $free = star_order_fulfill((string)$order['order_no'], 'FREE-' . (string)$order['order_no'], 'free');
                if (!empty($free['ok'])) {
                    flash($txt('优惠后无需支付，STAR 已到账。', 'The discount covers it all; the STARs have been credited.'), 'ok');
                    redirect(url('account/shop.php'));
                }
                db_query("UPDATE star_orders SET status = 'failed' WHERE id = ?", [(int)$order['id']]);
                if ($couponRow !== null) {
                    star_coupon_release((int)$couponRow['id'], (int)$user['id'], (int)$order['id']);
                }
                $errors[] = $txt('优惠结算失败，请稍后再试。', 'The discounted checkout failed; try again later.');
            } else {
                $pay = star_epay_create($order);
                if (!empty($pay['ok'])) {
                    header('Location: ' . $pay['payment_url']);
                    exit;
                }
                db_query("UPDATE star_orders SET status = 'failed' WHERE id = ?", [(int)$order['id']]);
                if ($couponRow !== null) {
                    star_coupon_release((int)$couponRow['id'], (int)$user['id'], (int)$order['id']);
                }
                $errors[] = $txt('无法创建支付订单：', 'Could not create the payment: ') . (string)($pay['error'] ?? '');
            }
        }
    }

    if ($action === 'voucher_domain') {
        $result = star_voucher_create($user, 'domain_permanent', null, '', $permanentPrice = star_domain_permanent_price());
        if (!empty($result['ok'])) {
            $_SESSION['fd_star_voucher_once'] = [
                'code' => $result['code'], 'kind' => 'domain_permanent', 'product' => '',
                'stars' => $permanentPrice, 'email_sent' => $result['email_sent'], 'email_error' => $result['email_error'],
            ];
            redirect(url('account/shop.php') . '#voucher');
        }
        $errors[] = match ((string)$result['error']) {
            'balance' => $txt('STAR 不够。', 'Not enough STARs.'),
            default   => $txt('兑换券生成失败，请稍后再试。', 'The voucher could not be created; try again later.'),
        };
    }

    if ($action === 'voucher_server') {
        $product = db_one('SELECT * FROM star_server_products WHERE id = ? AND active = 1 LIMIT 1',
            [(int)($_POST['product_id'] ?? 0)]);
        if ($product === null) {
            $errors[] = $txt('这个商品暂时不能购买。', 'That product cannot be bought right now.');
        } elseif ((int)$product['stock'] === 0) {
            $errors[] = $txt('这个商品暂时没有库存。', 'That product is out of stock.');
        } else {
            $result = star_voucher_create($user, 'server', (int)$product['id'], (string)$product['name'],
                (int)$product['stars']);
            if (!empty($result['ok'])) {
                $_SESSION['fd_star_voucher_once'] = [
                    'code' => $result['code'], 'kind' => 'server', 'product' => (string)$product['name'],
                    'stars' => (int)$product['stars'], 'email_sent' => $result['email_sent'],
                    'email_error' => $result['email_error'],
                ];
                redirect(url('account/shop.php') . '#voucher');
            }
            $errors[] = match ((string)$result['error']) {
                'balance' => $txt('STAR 不够。', 'Not enough STARs.'),
                default   => $txt('兑换券生成失败，请稍后再试。', 'The voucher could not be created; try again later.'),
            };
        }
    }

    if ($action === 'use_domain_voucher') {
        $result = star_voucher_use_domain($user, (string)($_POST['voucher_code'] ?? ''),
            (int)($_POST['domain_id'] ?? 0));
        if (!empty($result['ok'])) {
            flash($txt('兑换券已使用，域名已升级为永久有效：', 'Voucher used; the domain is now permanent: ')
                . (string)$result['domain'], 'ok');
            redirect(url('account/shop.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'missing' => $txt('兑换券不存在，请检查代码。', 'That voucher does not exist; check the code.'),
            'owner'   => $txt('这张兑换券不属于你的账号。', 'That voucher does not belong to your account.'),
            'kind'    => $txt('这张券不能用于域名永久升级。', 'That voucher cannot be used for a domain.'),
            'used'    => $txt('这张兑换券已经用过了。', 'That voucher has already been used.'),
            'already' => $txt('这个域名已经是永久有效的。', 'That domain is already permanent.'),
            'status'  => $txt('只有生效中的域名可以升级。', 'Only active names can be upgraded.'),
            'expired' => $txt('这张兑换券已过期。', 'That voucher has expired.'),
            'suffix'  => $txt('这张兑换券只能用于指定后缀的域名。', 'This voucher is limited to a specific suffix.'),
            default   => $txt('找不到这个域名，或兑换失败。', 'The domain was not found, or the voucher failed.'),
        };
    }

    if ($action === 'use_server_voucher') {
        $result = star_voucher_use_server($user, (string)($_POST['voucher_code'] ?? ''),
            (int)($_POST['product_id'] ?? 0));
        if (!empty($result['ok'])) {
            flash($txt('服务器兑换券已使用，订单已提交，等待站长交付：',
                'Server voucher used; the order was submitted and waits for delivery: ') . (string)$result['product'], 'ok');
            redirect(url('account/shop.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'missing' => $txt('兑换券不存在，请检查代码。', 'That voucher does not exist; check the code.'),
            'owner'   => $txt('这张兑换券不属于你的账号。', 'That voucher does not belong to your account.'),
            'kind'    => $txt('这张券不能用于服务器。', 'That voucher cannot be used for a server.'),
            'used'    => $txt('这张兑换券已经用过了。', 'That voucher has already been used.'),
            'stock'   => $txt('这个商品暂时没有库存。', 'That product is out of stock.'),
            'product' => $txt('兑换券对应的商品已下架。', 'The product behind that voucher is no longer available.'),
            'product_choice' => $txt('这张是通用服务器券，请先选择商品。', 'This is a generic server voucher; choose a product first.'),
            default   => $txt('兑换失败，请稍后再试。', 'The voucher could not be used; try again later.'),
        };
    }

    if ($action === 'buy_quota') {
        $result = quota_buy((int)$user['id'], (int)($_POST['quantity'] ?? 1));
        if (!empty($result['ok'])) {
            flash($txt('配额已增加 ' . (int)$result['added'] . ' 个；消耗 ' . (int)$result['cost'] . ' STAR。',
                'Added ' . (int)$result['added'] . ' quota slot(s) for ' . (int)$result['cost'] . ' STAR.'), 'ok');
            redirect(url('account/shop.php') . '#quota-shop');
        }
        $errors[] = match ((string)$result['error']) {
            'unlimited' => $txt('你的配额已经是无限的，不需要再购买。', 'Your quota is already unlimited; no purchase is needed.'),
            'balance'   => $txt('STAR 不够。', 'Not enough STARs.'),
            'disabled'  => $txt('配额商店暂未开放。', 'The quota shop is not open right now.'),
            default     => $txt('购买配额失败，请稍后再试。', 'The quota purchase failed; try later.'),
        };
    }
}

$user    = current_user() ?? $user;
$balance = star_balance((int)$user['id']);
$discount = star_account_discount($user);
$priceStar = star_energy_per_star();
$permanentPrice = star_domain_permanent_price();
$domains = $ready ? user_domains($user) : [];
$renewable = [];
foreach ($domains as $candidate) {
    if ((string)($candidate['status'] ?? '') === 'active' && trim((string)($candidate['expires_at'] ?? '')) !== '') {
        $renewable[] = $candidate;
    }
}
$quotaInfo     = quota_for_email((string)$user['email']);
$quotaPrice    = quota_star_price();
$quotaNewLimit = function_exists('quota_new_user_limit') ? quota_new_user_limit() : 10;
$inviteCode    = function_exists('shop_invite_code') ? shop_invite_code($user) : '';
$inviteLink    = $inviteCode !== '' && function_exists('shop_invite_url') ? shop_invite_url($inviteCode) : '';
$inviteStats   = $inviteCode !== '' && function_exists('shop_referral_stats') ? shop_referral_stats($inviteCode) : ['people' => 0, 'active' => 0, 'pending' => 0];
$inviteRewards = function_exists('invite_reward_table_ready') && invite_reward_table_ready()
    ? (int)db_value('SELECT COUNT(*) FROM invite_rewards WHERE referrer_user_id = ?', [(int)$user['id']], 0) : 0;
$welcomeVouchers = function_exists('welcome_vouchers_state')
    ? welcome_vouchers_state($user) : ['usable' => 0, 'expired' => 0, 'expires_at' => null];
$products = $ready ? (db_all('SELECT * FROM star_server_products WHERE active = 1 ORDER BY sort ASC, id DESC') ?: []) : [];
$topupOrders = $ready ? (db_all('SELECT * FROM star_orders WHERE user_id = ? ORDER BY id DESC LIMIT 8', [(int)$user['id']]) ?: []) : [];
$serverOrders = $ready ? (db_all('SELECT * FROM star_server_orders WHERE user_id = ? ORDER BY id DESC LIMIT 8', [(int)$user['id']]) ?: []) : [];
$voucherOnce = $_SESSION['fd_star_voucher_once'] ?? null;
unset($_SESSION['fd_star_voucher_once']);

page_header($txt('STAR 商城', 'STAR shop'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($txt('STAR 商城', 'STAR shop')) ?></h1>
    <p class="sub"><?= h($txt(
        '用 NodeLoc 能量兑换 STAR，再用 STAR 兑换服务器券或域名永久升级券；兑换后凭兑换码在下方结账。',
        'Exchange NodeLoc energy for STARs, then turn them into server or permanent-domain vouchers; finish the checkout with the code below.')) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/redeem.php')) ?>"><?= h($txt('兑换中心', 'Redeem a code')) ?></a>
    <span class="vc-pill vc-pill-ok"><?= h($txt('余额', 'Balance')) ?>: <?= (int)$balance ?> STAR</span>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/domains.php')) ?>"><?= h($txt('我的域名', 'My domains')) ?></a>
  </div>
</div>

<?php if (isset($_GET['paid'])): ?>
<div class="msg info"><?= h($txt('支付已完成或正在确认，到账后余额会更新。', 'Payment received or being confirmed; the balance updates when it clears.')) ?></div>
<?php endif; ?>
<?php if (!$ready): ?>
<div class="msg error"><?= h($txt('STAR 商城的数据表还没准备好，请联系站长。', 'The shop tables are not ready yet; contact the operator.')) ?></div>
<?php endif; ?>
<?= error_list($errors) ?>

<?php if ($voucherOnce !== null): ?>
<div class="vc-card fd-voucher-once" id="voucher">
  <div class="vc-card-head"><h2><?= h($txt('兑换券已生成', 'Voucher created')) ?></h2>
    <span class="vc-pill vc-pill-warn"><?= h($txt('只显示一次', 'shown once')) ?></span></div>
  <div class="vc-card-body">
    <p><strong><?= h($txt('请立刻复制兑换码，然后到下方「使用兑换券」结账。',
        'Copy the code now, then use it under “Use a voucher” below.')) ?></strong></p>
    <table class="data fd-secret-table">
      <tr><th><?= h($txt('类型', 'Type')) ?></th>
        <td><?= h($voucherOnce['kind'] === 'server'
            ? $txt('服务器兑换券', 'server voucher') . ($voucherOnce['product'] !== '' ? ' - ' . $voucherOnce['product'] : '')
            : $txt('域名永久升级券', 'permanent-domain voucher')) ?></td></tr>
      <tr><th><?= h($txt('兑换券代码', 'Voucher code')) ?></th>
        <td><code style="font-size:16px;font-weight:700"><?= h((string)$voucherOnce['code']) ?></code></td></tr>
      <tr><th><?= h($txt('消耗 STAR', 'STARs used')) ?></th><td><?= (int)$voucherOnce['stars'] ?></td></tr>
    </table>
    <p class="hint">
      <?= $voucherOnce['email_sent']
        ? h($txt('兑换码也已发送到你的邮箱（只发送一次）。', 'The code was also e-mailed to you (once).'))
        : h($txt('邮件发送失败：', 'The e-mail failed: ') . (string)($voucherOnce['email_error'] ?? '')) ?>
      · <?= h($txt('页面刷新后不会再显示，请妥善保存。', 'It will not be shown again after you leave this page.')) ?>
    </p>
  </div>
</div>
<?php endif; ?>

<?php if ($ready): ?>
<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($txt('兑换 STAR', 'Buy STARs')) ?></h2>
    <span class="small"><?= h($txt('基础价', 'Base rate')) ?>: <?= (int)$priceStar ?> <?= h($txt('能量', 'energy')) ?> / STAR</span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note">
      <?= h($txt('你的折扣', 'Your discount')) ?>:
      <strong><?= (int)$discount['percent'] ?>%</strong>
      <?= h($discount['new']
        ? $txt('（新账号 ' . star_new_user_hours() . ' 小时内专享）', ' (new-account rate for the first ' . star_new_user_hours() . ' hours)')
        : $txt('（老用户永久折扣）', ' (permanent old-account rate)')) ?>
      <?php if (star_coupon_cap() > (int)$discount['percent']): ?>
        · <?= h($txt('还可叠加优惠码', 'a coupon can be added')) ?>
      <?php endif; ?>
    </p>
    <?php if (!$paymentReady): ?>
      <div class="msg info"><?= h($txt('支付通道尚未配置（站长需要填写 NodeLoc pid / 密钥），现在还不能下单。',
          'The payment channel is not configured yet (the operator has to fill in the NodeLoc pid / key); ordering is disabled for now.')) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= h(url('account/shop.php')) ?>" class="fd-app-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="topup">
      <div class="fd-form-grid">
        <div class="vc-field">
          <label for="stars"><?= h($txt('购买多少 STAR？', 'How many STARs?')) ?></label>
          <input type="number" id="stars" name="stars" min="1" max="1000" value="5" required
                 data-base="<?= (int)$priceStar ?>" data-discount="<?= (int)$discount['percent'] ?>">
          <p class="hint fd-energy-preview"></p>
        </div>
        <div class="vc-field">
          <label for="coupon"><?= h($txt('优惠码（可选）', 'Coupon code (optional)')) ?></label>
          <input type="text" id="coupon" name="coupon" maxlength="64" placeholder="<?= h($txt('例如 STAR10', 'e.g. STAR10')) ?>" autocomplete="off">
        </div>
      </div>
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('去支付', 'Continue to payment')) ?>"<?= $paymentReady ? '' : ' disabled' ?>></p>
    </form>
    <p class="hint"><?= h($txt(
        '使用 100% 优惠码时，单次最多购买 ' . star_free_max_stars() . ' STAR。',
        'With a 100% coupon, one order may buy at most ' . star_free_max_stars() . ' STARs.')) ?></p>
    <p class="hint"><?= h($txt(
        '结算时会调用 NodeLoc 收银台扣除能量；优惠码与你的账号折扣相加，最高 ' . star_coupon_cap() . '% 折扣。',
        'The NodeLoc cashier charges the energy; coupons add to your account discount, up to ' . star_coupon_cap() . '% off.')) ?></p>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($txt('兑换服务器券', 'Server vouchers')) ?></h2>
    <span class="small"><?= h($txt('兑换后发码，凭码结账', 'code issued after exchange')) ?></span>
  </div>
  <div class="vc-card-body">
    <?php if ($products === []): ?>
      <p class="vc-note"><?= h($txt('站长还没有上架服务器商品。', 'The operator has not listed any server products yet.')) ?></p>
    <?php else: ?>
      <div class="fd-server-grid">
        <?php foreach ($products as $product): ?>
        <div class="fd-server-card">
          <div class="fd-server-head"><strong><?= h((string)$product['name']) ?></strong>
            <span class="vc-pill vc-pill-ok"><?= (int)$product['stars'] ?> STAR</span></div>
          <?php if (trim((string)($product['specs'] ?? '')) !== ''): ?>
          <p class="small"><?= h((string)$product['specs']) ?></p>
          <?php endif; ?>
          <?php if (trim((string)($product['description'] ?? '')) !== ''): ?>
          <p class="hint"><?= h((string)$product['description']) ?></p>
          <?php endif; ?>
          <p class="small"><?= h($txt('库存', 'Stock')) ?>:
            <?= (int)$product['stock'] < 0 ? h($txt('充足', 'available')) : (int)$product['stock'] ?></p>
          <form method="post" action="<?= h(url('account/shop.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="voucher_server">
            <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
            <input type="submit" class="btn btn-primary btn-sm" value="<?= h($txt('兑换兑换券（' . (int)$product['stars'] . ' STAR）', 'Get voucher (' . (int)$product['stars'] . ' STAR)')) ?>"
              <?= ($balance < (int)$product['stars'] || (int)$product['stock'] === 0) ? 'disabled' : '' ?>>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card" id="quota-shop">
  <div class="vc-card-head">
    <h2><?= h($txt('配额商店', 'Quota shop')) ?></h2>
    <span class="small"><?= (int)$quotaPrice ?> STAR / <?= h($txt('个配额', 'slot')) ?></span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($txt(
        '新用户默认有 ' . (int)$quotaNewLimit . ' 个域名配额；可用 STAR 在这里增加配额，邀请好友获得 STAR 后再来购买。',
        'New accounts start with ' . (int)$quotaNewLimit . ' domain slots. Buy more slots here with STARs; invite friends to earn STARs and come back.')) ?></p>
    <?php if (!empty($quotaInfo['unlimited'])): ?>
      <p><span class="vc-pill vc-pill-ok"><?= h($txt('配额无限', 'Unlimited quota')) ?></span>
        <?= h($txt('当前账号不受配额限制。', 'This account is not limited by quota.')) ?></p>
    <?php else: ?>
      <p class="small"><?= h($txt('当前额度：', 'Current quota: ')) ?><?= (int)$quotaInfo['limit'] ?>
        &middot; <?= h($txt('已用：', 'Used: ')) ?><?= (int)$quotaInfo['used'] ?>
        &middot; <?= h($txt('剩余：', 'Remaining: ')) ?><?= max(0, (int)$quotaInfo['limit'] - (int)$quotaInfo['used']) ?></p>
      <form method="post" action="<?= h(url('account/shop.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="buy_quota">
        <label for="quota_quantity"><?= h($txt('购买数量', 'Slots')) ?></label>
        <input type="number" id="quota_quantity" name="quantity" min="1" max="100" value="1" required>
        <p><input type="submit" class="btn btn-primary"
          value="<?= h($txt('购买配额', 'Buy quota')) ?>" <?= $balance < $quotaPrice ? 'disabled' : '' ?>></p>
      </form>
      <p class="hint"><?= h($txt('每 1 个配额消耗 ' . $quotaPrice . ' STAR；购买后立即生效。',
          'Each slot costs ' . $quotaPrice . ' STAR and is active immediately.')) ?></p>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card" id="invite">
  <div class="vc-card-head">
    <h2><?= h($txt('邀请好友', 'Invite friends')) ?></h2>
    <span class="small"><?= (int)$inviteRewards ?> <?= h($txt('次已奖励', 'reward(s)')) ?></span>
  </div>
  <div class="vc-card-body">
    <?php if ($inviteCode === ''): ?>
      <p class="vc-note"><?= h($txt('邀请码暂时不可用，请稍后再试。', 'The invite code is not available right now; try later.')) ?></p>
    <?php else: ?>
      <p class="vc-note"><?= h($txt(
          '每成功邀请 1 位用户（对方注册域名，并添加真实可用的 DNS 网站解析后），你可获得 ' . (int)invite_reward_stars() . ' STAR。',
          'For every successful invite (the invited user registers a domain and adds working DNS for a real website), you earn ' . (int)invite_reward_stars() . ' STAR.')) ?></p>
      <label for="invite_code"><?= h($txt('你的邀请码', 'Your invite code')) ?></label>
      <input type="text" id="invite_code" readonly value="<?= h($inviteCode) ?>" onclick="this.select()">
      <label for="invite_link"><?= h($txt('邀请链接', 'Invite link')) ?></label>
      <input type="text" id="invite_link" readonly value="<?= h($inviteLink) ?>" onclick="this.select()">
      <p class="small"><?= h($txt('已邀请：', 'Invited: ')) ?><?= (int)$inviteStats['people'] ?>
        &middot; <?= h($txt('已有生效域名：', 'With active names: ')) ?><?= (int)$inviteStats['active'] ?>
        &middot; <?= h($txt('待生效：', 'Pending: ')) ?><?= (int)$inviteStats['pending'] ?></p>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($txt('兑换域名永久升级券', 'Permanent-domain vouchers')) ?></h2>
    <span class="small"><?= (int)$permanentPrice ?> STAR / <?= h($txt('张', 'voucher')) ?></span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($txt(
        '用 STAR 兑换一张域名永久升级券，兑换后代码只显示一次并发送到邮箱；然后在下方的「使用兑换券」里选择域名并填写代码结账。',
        'Turn STARs into a permanent-domain voucher; the code is shown once and e-mailed. Then pick a domain below and enter the code to finish.')) ?></p>
    <?php if ((int)$welcomeVouchers['usable'] > 0): ?>
      <p class="vc-note"><strong><?= h($txt('新用户永久域名券：', 'Welcome permanent vouchers: ')) ?></strong>
        <?= h($txt('剩余 ', 'remaining ')) ?><?= (int)$welcomeVouchers['usable'] ?> <?= h($txt(' 张', '')) ?>
        <?php if (!empty($welcomeVouchers['expires_at'])): ?>
          &middot; <?= h($txt('有效期至 ', 'valid until ')) ?><?= h((string)$welcomeVouchers['expires_at']) ?>
        <?php endif; ?>
        &middot; <?= h($txt('兑换码已发送到注册邮箱。', 'codes were e-mailed to your registration address.')) ?>
      </p>
    <?php elseif ((int)$welcomeVouchers['expired'] > 0): ?>
      <p class="vc-note"><?= h($txt('新用户永久域名券已过期。', 'The welcome permanent-domain vouchers have expired.')) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= h(url('account/shop.php')) ?>"
          onsubmit="return confirm('<?= h($txt('确定用 ' . $permanentPrice . ' STAR 兑换一张域名永久升级券吗？', 'Exchange ' . $permanentPrice . ' STAR for a permanent-domain voucher?')) ?>');">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="voucher_domain">
      <p><input type="submit" class="btn btn-primary"
                value="<?= h($txt('兑换域名永久升级券（' . $permanentPrice . ' STAR）', 'Get a permanent-domain voucher (' . $permanentPrice . ' STAR)')) ?>"
                <?= $balance < $permanentPrice ? 'disabled' : '' ?>></p>
    </form>
  </div>
</div>

<div class="vc-card" id="voucher-use">
  <div class="vc-card-head"><h2><?= h($txt('使用兑换券结账', 'Use a voucher')) ?></h2>
    <span class="small"><?= h($txt('永久域名券 / 服务器券', 'permanent-domain / server')) ?></span></div>
  <div class="vc-card-body">
    <div class="fd-voucher-guide">
      <div>
        <strong><?= h($txt('有兑换码？按券类型选择下面的入口', 'Have a code? Pick the matching entry below')) ?></strong>
        <p><?= h($txt('永久域名券 → 选择域名并填写兑换码升级；服务器券 → 选择商品并填写兑换码提交订单。兑换码只显示一次，请留意保存。',
            'Permanent-domain voucher → pick a domain and enter the code; server voucher → pick a product and enter the code. Codes are shown once, so keep them safe.')) ?></p>
      </div>
      <span class="fd-voucher-guide-tag"><?= h($txt('兑换中心', 'Redeem center')) ?></span>
    </div>
    <div class="fd-form-grid">
      <div class="vc-field">
        <h3><span class="fd-voucher-step">1</span><?= h($txt('域名永久升级券', 'Permanent-domain voucher')) ?></h3>
        <?php if ($renewable === []): ?>
          <p class="vc-note"><?= h($txt('你名下没有需要续期的域名（或已经永久有效）。',
              'You have no renewable names (or they are already permanent).')) ?></p>
        <?php else: ?>
        <form method="post" action="<?= h(url('account/shop.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="use_domain_voucher">
          <label for="voucher_domain"><?= h($txt('选择域名', 'Domain')) ?></label>
          <select id="voucher_domain" name="domain_id" required>
            <?php foreach (array_slice($renewable, 0, 50) as $candidate): ?>
            <option value="<?= (int)$candidate['id'] ?>"><?= h((string)$candidate['name']) ?>
              - <?= h(function_exists('renewal_state_text') ? renewal_state_text($candidate, $zh) : '') ?></option>
            <?php endforeach; ?>
          </select>
          <label for="voucher_code_domain"><?= h($txt('永久域名兑换码', 'Permanent-domain voucher code')) ?></label>
          <input type="text" id="voucher_code_domain" name="voucher_code" maxlength="64"
                 placeholder="PERM-XXXX-XXXX / FD-XXXXXXXX" autocomplete="off" required>
          <p class="hint"><?= h($txt('一张券只能升级一个域名；永久券可重复兑换多次，请按券面数量使用。',
              'One voucher upgrades one domain; a multi-use voucher can be used once per domain.')) ?></p>
          <p><input type="submit" class="btn btn-primary" value="<?= h($txt('使用域名永久券结账', 'Use the domain voucher')) ?>"></p>
        </form>
        <?php endif; ?>
      </div>
      <div class="vc-field">
        <h3><span class="fd-voucher-step">2</span><?= h($txt('服务器兑换券', 'Server voucher')) ?></h3>
        <p class="vc-note"><?= h($txt('填写兑换码后，对应服务器订单会提交给站长交付。',
            'Enter the code; the matching server order is submitted for delivery.')) ?></p>
        <form method="post" action="<?= h(url('account/shop.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="use_server_voucher">
          <?php if ($products !== []): ?>
            <label for="voucher_product"><?= h($txt('服务器商品（通用券必选）', 'Server product (required for a generic voucher)')) ?></label>
            <select id="voucher_product" name="product_id">
              <option value="0"><?= h($txt('按券面指定 / 请选择', 'Use the voucher’s product / choose one')) ?></option>
              <?php foreach ($products as $product): ?>
                <option value="<?= (int)$product['id'] ?>"><?= h((string)$product['name']) ?><?= (int)$product['stock'] === 0 ? ' — ' . h($txt('缺货', 'out of stock')) : '' ?></option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
          <label for="voucher_code_server"><?= h($txt('兑换券代码', 'Voucher code')) ?></label>
          <input type="text" id="voucher_code_server" name="voucher_code" maxlength="64"
                 placeholder="SRV-XXXXXXXX / FD-XXXXXXXX" autocomplete="off" required>
          <p><input type="submit" class="btn btn-primary" value="<?= h($txt('使用服务器券结账', 'Use the server voucher')) ?>"></p>
        </form>
      </div>
    </div>
    <p class="hint"><?= h($txt('兑换码只显示一次、邮件只发一次；如果丢失请联系站长。',
        'The code is shown once and mailed once; contact the operator if it is lost.')) ?></p>
  </div>
</div>

<div class="vc-two">
  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h($txt('充值记录', 'Top-up history')) ?></h2></div>
    <div class="vc-card-body">
      <?php if ($topupOrders === []): ?><p class="vc-note"><?= h($txt('还没有记录。', 'Nothing yet.')) ?></p><?php else: ?>
      <table>
        <tr><th><?= h($txt('单号', 'Order')) ?></th><th>STAR</th><th><?= h($txt('状态', 'Status')) ?></th></tr>
        <?php foreach ($topupOrders as $order): ?>
        <tr>
          <td class="small"><code><?= h((string)$order['order_no']) ?></code></td>
          <td>+<?= (int)$order['stars'] ?></td>
          <td><span class="vc-pill <?= (string)$order['status'] === 'paid' ? 'vc-pill-ok' : ((string)$order['status'] === 'failed' ? 'vc-pill-err' : 'vc-pill-warn') ?>"><?= h((string)$order['status']) ?></span></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>
  </div>
  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h($txt('服务器订单', 'Server orders')) ?></h2></div>
    <div class="vc-card-body">
      <?php if ($serverOrders === []): ?><p class="vc-note"><?= h($txt('还没有记录。', 'Nothing yet.')) ?></p><?php else: ?>
      <table>
        <tr><th><?= h($txt('商品', 'Product')) ?></th><th>STAR</th><th><?= h($txt('状态', 'Status')) ?></th></tr>
        <?php foreach ($serverOrders as $order): ?>
        <tr>
          <td><strong><?= h((string)$order['product_name']) ?></strong></td>
          <td>-<?= (int)$order['stars'] ?></td>
          <td><span class="vc-pill <?= (string)$order['status'] === 'fulfilled' ? 'vc-pill-ok' : 'vc-pill-warn' ?>"><?= h((string)$order['status']) ?></span></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  var input = document.querySelector('#stars');
  var out = document.querySelector('.fd-energy-preview');
  if (!input || !out) return;
  function render() {
    var stars = Math.max(1, Math.min(1000, parseInt(input.value || '0', 10) || 0));
    var base = parseInt(input.dataset.base || '20', 10);
    var discount = parseInt(input.dataset.discount || '0', 10);
    var energy = Math.ceil(stars * base * (100 - discount) / 100);
    out.textContent = '约 ' + energy + ' 能量（之后可选优惠码再减）';
  }
  input.addEventListener('input', render);
  render();
})();
</script>
<?php
page_footer();
