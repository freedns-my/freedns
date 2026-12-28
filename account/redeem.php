<?php
declare(strict_types=1);

/**
 * freedns.my - unified redemption window.
 *
 * One input accepts:
 *   STAR-… / INV-…  STAR credit
 *   QUOTA-…         extra domain quota
 *   PERM-…          permanent-domain voucher (optionally restricted to one suffix)
 *   SRV-…           server voucher (generic or for one product)
 * Legacy FD- permanent/server vouchers are accepted here as well.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$user = require_user();

$errors = [];
$legacyVoucher = null;
$recent = [];
if (function_exists('redeem_code_table_ready') && redeem_code_table_ready()) {
    try {
        $recent = db_all(
            "SELECT code, type, stars, quota, suffix, status, used_at
               FROM redeem_codes WHERE used_by = ? ORDER BY used_at DESC, id DESC LIMIT 20",
            [(int)$user['id']]
        );
    } catch (Throwable $e) {
        $recent = [];
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? 'redeem');
    $submittedCode = (string)($_POST['code'] ?? '');
    $code = function_exists('redeem_code_normalize')
        ? redeem_code_normalize((string)($_POST['code'] ?? ''))
        : strtoupper(trim((string)($_POST['code'] ?? '')));

    if ($action === 'legacy_domain') {
        $domainId = (int)($_POST['domain_id'] ?? 0);
        $result = star_voucher_use_domain($user, $code, $domainId);
        if (!empty($result['ok'])) {
            flash(t('redeem.permanent_now', (string)$result['domain']), 'ok');
            redirect(url('account/redeem.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'missing' => t('redeem.voucher_missing'),
            'owner'   => t('redeem.other_account'),
            'kind'    => t('redeem.cannot_upgrade'),
            'used'    => t('redeem.voucher_spent'),
            'expired' => t('redeem.voucher_expired'),
            'already' => t('redeem.already_permanent'),
            'status'  => t('redeem.must_active'),
            'suffix'  => t('redeem.suffix_mismatch'),
            default   => t('redeem.failed'),
        };
    } else {
        if ($code === '') {
            $errors[] = t('redeem.enter_first');
        } else {
            $result = redeem_code_redeem($user, $code);
            if (!empty($result['ok'])) {
                $kind = (string)$result['type'];
                $voucherCode = (string)($result['voucher_code'] ?? '');
                if ($kind === 'perm' || $kind === 'server') {
                    $_SESSION['fd_redeem_success'] = [
                        'kind' => $kind,
                        'voucher_code' => $voucherCode,
                        'restrict_suffix' => (string)($result['restrict_suffix'] ?? ''),
                        'voucher_quantity' => (int)($result['voucher_quantity'] ?? 1),
                    ];
                } else {
                    flash($kind === 'star'
                        ? t('redeem.stars_ok', (int)$result['stars'])
                        : ($kind === 'invite'
                            ? t('redeem.invite_ok', (int)$result['stars'])
                            : t('redeem.quota_ok', (int)$result['quota'])),
                        'ok');
                }
                redirect(url('account/redeem.php'));
            }
            if ((string)$result['error'] === 'not_found') {
                $voucher = function_exists('star_voucher_lookup') ? star_voucher_lookup($code) : null;
                if ($voucher === null) {
                    $errors[] = t('redeem.code_missing');
                } elseif ((int)$voucher['user_id'] !== (int)$user['id']) {
                    $errors[] = t('redeem.other_account');
                } elseif ((string)$voucher['status'] !== 'unused') {
                    $errors[] = t('redeem.voucher_spent');
                } elseif ((string)$voucher['kind'] === 'server') {
                    $used = star_voucher_use_server($user, $code);
                    if (!empty($used['ok'])) {
                        flash(t('redeem.server_order', (string)$used['product']), 'ok');
                        redirect(url('account/redeem.php'));
                    }
                    $errors[] = t('redeem.server_failed');
                } elseif ((string)$voucher['kind'] === 'domain_permanent') {
                    $legacyVoucher = $voucher;
                } else {
                    $errors[] = t('redeem.unsupported');
                }
            } else {
                $errors[] = match ((string)$result['error']) {
                    'empty'    => t('redeem.enter_first'),
                    'used'     => t('redeem.code_spent'),
                    'already_used' => t('redeem.already_redeemed'),
                    'disabled' => t('redeem.code_disabled'),
                    'expired'  => t('redeem.code_expired'),
                    default    => t('redeem.failed'),
                };
            }
        }
    }
}

$domains = [];
if ($legacyVoucher !== null) {
    foreach (user_domains($user) as $candidate) {
        if ((string)($candidate['status'] ?? '') !== 'active' || trim((string)($candidate['expires_at'] ?? '')) === '') {
            continue;
        }
        $restrict = trim((string)($legacyVoucher['restrict_suffix'] ?? ''));
        if ($restrict !== '' && strcasecmp((string)($candidate['zone'] ?? ''), $restrict) !== 0) {
            continue;
        }
        $domains[] = $candidate;
    }
}

$success = $_SESSION['fd_redeem_success'] ?? null;
unset($_SESSION['fd_redeem_success']);
// The original schema does not include STAR. A missing optional ledger is not a zero balance.
$balance = function_exists('stars_schema_ready') && stars_schema_ready() ? star_balance((int)$user['id']) : null;

page_header(t('redeem.title'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h(t('redeem.title')) ?></h1>
    <p class="sub"><?= h(t('redeem.intro')) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <?php if ($balance !== null): ?>
      <span class="vc-pill vc-pill-ok"><?= h(t('redeem.balance')) ?>: <?= (int)$balance ?> STAR</span>
    <?php endif; ?>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/shop.php')) ?>"><?= h(t('redeem.shop')) ?></a>
  </div>
</div>

<?= error_list($errors) ?>

<?php if (is_array($success)): ?>
<?php
$fdIsPerm = (string)$success['kind'] === 'perm';
$fdQty = $fdIsPerm ? max(1, (int)($success['voucher_quantity'] ?? 1)) : 1;
?>
<div class="vc-card fd-voucher-success" id="redeem-success">
  <div class="vc-card-head">
    <h2><?= h($fdIsPerm ? t('redeem.perm_ready')
        : t('redeem.server_ready')) ?></h2>
    <span class="vc-pill vc-pill-warn"><?= h(t('redeem.once')) ?></span>
  </div>
  <div class="vc-card-body">
    <div class="fd-voucher-warn">
      <strong><?= h(t('redeem.save_now')) ?></strong><br>
      <?= h(t('redeem.save_reason')) ?>
    </div>
    <div class="fd-voucher-codebox">
      <span class="fd-voucher-code-label"><?= h(t('redeem.your_code')) ?></span>
      <code id="fd-voucher-code"><?= h((string)$success['voucher_code']) ?></code>
      <button type="button" class="btn btn-primary btn-sm" id="fd-voucher-copy"><?= h(t('redeem.copy')) ?></button>
    </div>
    <div class="fd-voucher-meta">
      <span><strong><?= h(t('manage.col_type')) ?></strong>
        <?= h($fdIsPerm ? t('redeem.perm') : t('redeem.server')) ?></span>
      <?php if ($fdIsPerm): ?>
        <span><strong><?= h(t('redeem.quantity')) ?></strong><?= (int)$fdQty ?> <?= h(t('redeem.pieces')) ?></span>
        <span><strong><?= h(t('redeem.instructions')) ?></strong><?= h(t('redeem.uses', $fdQty)) ?></span>
      <?php endif; ?>
      <?php if (!empty($success['restrict_suffix'])): ?>
        <span><strong><?= h(t('ns.zone')) ?></strong>.<?= h((string)$success['restrict_suffix']) ?></span>
      <?php endif; ?>
    </div>
    <div class="fd-voucher-actions">
      <a class="btn btn-primary" href="<?= h(url('account/shop.php')) ?>#voucher-use"><?= h(t('redeem.shop_use')) ?></a>
      <a class="btn btn-outline" href="<?= h(url('account/redeem.php')) ?>"><?= h(t('redeem.back')) ?></a>
    </div>
    <p class="hint"><?= h(t('redeem.loss')) ?></p>
  </div>
</div>
<script>
(function () {
  var btn = document.getElementById('fd-voucher-copy');
  var code = document.getElementById('fd-voucher-code');
  if (!btn || !code) { return; }
  btn.addEventListener('click', function () {
    var text = code.textContent || '';
    var done = function () {
      var old = btn.textContent;
      btn.textContent = <?= json_encode(t('redeem.copied'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
      setTimeout(function () { btn.textContent = old; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(function () {
        var r = document.createRange(); r.selectNodeContents(code);
        var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
        document.execCommand('copy'); done();
      });
    } else {
      var r = document.createRange(); r.selectNodeContents(code);
      var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
      document.execCommand('copy'); done();
    }
  });
})();
</script>
<?php endif; ?>

<div class="vc-two">
  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h(t('redeem.enter')) ?></h2></div>
    <div class="vc-card-body">
      <form method="post" action="<?= h(url('account/redeem.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="redeem">
        <label for="redeem_code"><?= h(t('redeem.code')) ?></label>
        <input type="text" id="redeem_code" name="code" maxlength="64" required autocomplete="off"
               placeholder="STAR-XXXX-XXXX / PERM-XXXX-XXXX / SRV-XXXX-XXXX">
        <p class="hint"><?= h(t('redeem.once_hint')) ?></p>
        <p><input type="submit" class="btn btn-primary" value="<?= h(t('redeem.submit')) ?>"></p>
      </form>
    </div>
  </div>

  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h(t('redeem.kinds')) ?></h2></div>
    <div class="vc-card-body">
      <p class="vc-note"><?= h(t('redeem.kinds_help')) ?></p>
      <ul>
        <li><code>STAR-</code> — <?= h(t('redeem.stars')) ?></li>
        <li><code>INV-</code> — <?= h(t('redeem.invite')) ?></li>
        <li><code>QUOTA-</code> — <?= h(t('redeem.quota')) ?></li>
        <li><code>PERM-</code> — <?= h(t('redeem.perm')) ?></li>
        <li><code>SRV-</code> — <?= h(t('redeem.server')) ?></li>
        <li><code>FD-</code> — <?= h(t('redeem.legacy')) ?></li>
      </ul>
    </div>
  </div>
</div>

<?php if ($legacyVoucher !== null): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h(t('redeem.select_domain')) ?></h2></div>
  <div class="vc-card-body">
    <p><?= h(t('redeem.select_hint')) ?></p>
    <?php if ($domains === []): ?>
      <p class="vc-note"><?= h(t('redeem.none_active')) ?></p>
    <?php else: ?>
      <form method="post" action="<?= h(url('account/redeem.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="legacy_domain">
        <input type="hidden" name="code" value="<?= h($submittedCode) ?>">
        <label for="legacy_domain"><?= h(t('market.domain')) ?></label>
        <select id="legacy_domain" name="domain_id" required>
          <?php foreach (array_slice($domains, 0, 100) as $candidate): ?>
            <option value="<?= (int)$candidate['id'] ?>"><?= h((string)$candidate['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <p><input type="submit" class="btn btn-primary" value="<?= h(t('redeem.use_legacy')) ?>"></p>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h(t('redeem.recent')) ?></h2></div>
  <div class="vc-card-body">
    <?php if ($recent === []): ?>
      <p class="vc-note"><?= h(t('redeem.empty')) ?></p>
    <?php else: ?>
      <table>
        <tr><th><?= h(t('manage.col_type')) ?></th><th><?= h(t('manage.col_value')) ?></th><th><?= h(t('shop.when')) ?></th></tr>
        <?php foreach ($recent as $row): ?>
        <tr>
          <td><?= h((string)$row['type']) ?></td>
          <td>
            <?php if ((string)$row['type'] === 'star' || (string)$row['type'] === 'invite'): ?>
              +<?= (int)$row['stars'] ?> STAR
            <?php elseif ((string)$row['type'] === 'quota'): ?>
              +<?= (int)$row['quota'] ?> <?= h(t('redeem.quota_unit')) ?>
            <?php else: ?>
              <?= h($row['suffix'] ? '.' . (string)$row['suffix'] : t('redeem.general')) ?>
            <?php endif; ?>
          </td>
          <td class="small"><?= h((string)($row['used_at'] ?? '')) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>
</div>

<?php
page_footer();
