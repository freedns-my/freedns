<?php
declare(strict_types=1);

/**
 * freedns.my - administration: accounts whose e-mail address was never confirmed.
 *
 * A registration stays in "pending" until the visitor clicks the link in the confirmation mail.
 * When that mail never arrives the account cannot be used at all, and the only fix used to be one
 * account at a time on users.php. This page collects them, confirms one, the selected ones or all
 * of them, and records who did it in the audit log.
 *
 * "Confirmed" means exactly what user_verify() does: status becomes active and the pending token is
 * removed. Suspended accounts are skipped - that status is a decision, not an unfinished sign-up.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('Unverified users');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$done   = 0;

/* ------------------------------------------------------------------ POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = strtolower((string)($_POST['action'] ?? ''));
    $id     = (int)($_POST['id'] ?? 0);

    $ids = [];
    if (isset($_POST['ids']) && is_array($_POST['ids'])) {
        foreach ($_POST['ids'] as $value) {
            $ids[] = (int)$value;
        }
    }
    $ids = array_values(array_unique(array_filter($ids, static fn($v) => $v > 0)));

    if ($action === 'one' && $id > 0) {
        $ids    = [$id];
        $action = 'bulk';
    }

    if ($action === 'all' && ($_POST['confirm_all'] ?? '') !== '1') {
        flash('Confirm the full selection before verifying accounts.', 'error');
        redirect('verify-users.php');
    }
    if ($action === 'all') {
        $ids = array_map(
            static fn(array $row): int => (int)$row['id'],
            db_all("SELECT id FROM users WHERE status = 'pending'
                       OR (verify_token IS NOT NULL AND verify_token <> '')
                    ORDER BY id ASC")
        );
        $action = 'bulk';
    }

    if ($action === 'bulk') {
        foreach ($ids as $one) {
            $user = db_one('SELECT id, username, email, status, verify_token FROM users WHERE id = ?', [$one]);
            if ($user === null || (string)$user['status'] === 'suspended') {
                continue;
            }
            $needs = (string)$user['status'] === 'pending'
                || trim((string)($user['verify_token'] ?? '')) !== '';
            if (!$needs) {
                continue;
            }

            db_query(
                "UPDATE users SET status = 'active', verify_token = NULL, verify_expires = NULL WHERE id = ?",
                [$one]
            );
            log_action('user_verified_by_admin', 'user', $one,
                (string)$user['username'] . ' <' . (string)$user['email'] . '> by ' . (string)$admin['username']);
            $done++;
        }

        flash($L($done . ' account(s) marked as confirmed.', $done . ' 个账号已标记为邮箱已验证。'), 'ok');
        redirect('verify-users.php');
    }
}

/* ------------------------------------------------------------------ list */
$ready = function_exists('users_table_ready') && users_table_ready();

$rows = [];
$summary = ['n' => 0, 'pending' => 0, 'eligible' => 0];
$where = " WHERE status = 'pending' OR (verify_token IS NOT NULL AND verify_token <> '')";
if ($ready) {
    $summary = db_one("SELECT COUNT(*) AS n, SUM(status = 'pending') AS pending,
                      SUM(status <> 'suspended') AS eligible FROM users" . $where) ?? $summary;
}
$pager = paginate((int)$summary['n'], 50, max(1, (int)($_GET['page'] ?? 1)));
if ($ready && $pager['total'] > 0) {
    $rows = db_all('SELECT id, username, email, status, created_at, verify_sent_at FROM users' . $where
        . ' ORDER BY id ASC LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset']);
}

page_header($L('Unverified users', '未验证邮箱的用户'));
?>
<p class="adw-intro">Review unconfirmed e-mail addresses. Confirmation activates an eligible account and clears its verification token. Suspended accounts are not changed.</p>
<?= error_list($errors) ?>
<?php if (!$ready): ?>
<div class="msg error"><?= h($L('The users table is missing. Import upgrade-users.sql first.', '用户表不存在，请先导入 upgrade-users.sql。')) ?></div>
<?php else: ?>
<section class="adw-panel" aria-labelledby="adw-verification">
<div class="adw-heading"><h2 id="adw-verification">Verification queue</h2>
  <span class="adw-note"><span>Unconfirmed addresses</span>: <?= number_format((int)$summary['n']) ?> · <span>Pending accounts</span>: <?= number_format((int)$summary['pending']) ?></span></div>
<?php if ($rows === []): ?>
<div class="adw-empty">All account addresses are confirmed.</div>
<?php else: ?>
<form id="adw-verify-one" method="post" action="verify-users.php"><?= csrf_field() ?><input type="hidden" name="action" value="one"></form>
<form id="adw-verify-selected" method="post" action="verify-users.php">
  <?= csrf_field() ?><input type="hidden" name="action" value="bulk">
  <table class="adw-table"><thead><tr>
    <th class="adw-select" scope="col"><span class="adw-sr">Select</span></th><th scope="col">Account</th>
    <th scope="col">Status</th><th scope="col">Registered</th><th scope="col">Mail sent</th><th scope="col">Action</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $row): $id = (int)$row['id']; $eligible = (string)$row['status'] !== 'suspended'; ?>
  <tr>
    <td data-label="<?= adw_column('Select') ?>"><?php if ($eligible): ?><label class="adw-check">
      <input type="checkbox" name="ids[]" value="<?= $id ?>"><span class="adw-sr"><?= h(($zh ? '选择 ' : 'Select ') . (string)$row['username']) ?></span>
      </label><?php else: ?>—<?php endif; ?></td>
    <td data-label="<?= adw_column('Account') ?>"><a href="users.php?edit=<?= $id ?>"><?= admin_literal((string)$row['username']) ?></a>
      <span class="adw-meta">#<?= $id ?> · <?= h((string)$row['email']) ?></span></td>
    <td data-label="<?= adw_column('Status') ?>"><?= adw_status_badge((string)$row['status']) ?></td>
    <td data-label="<?= adw_column('Registered') ?>"><?= h((string)$row['created_at']) ?></td>
    <td data-label="<?= adw_column('Mail sent') ?>"><?= h((string)($row['verify_sent_at'] ?? '—')) ?></td>
    <td data-label="<?= adw_column('Action') ?>"><?php if ($eligible): ?><button form="adw-verify-one" type="submit" class="adw-btn" name="id" value="<?= $id ?>">Confirm address</button>
      <?php else: ?><span class="adw-note">Not eligible</span><?php endif; ?></td>
  </tr>
  <?php endforeach; ?></tbody></table>
  <?php if (count(array_filter($rows, static fn(array $r): bool => $r['status'] !== 'suspended')) > 0): ?>
  <details class="adw-bulk"><summary>Verify selected accounts</summary>
    <p class="adw-note">Only checked accounts on this page will be confirmed.</p>
    <button class="adw-btn" type="submit">Confirm selected addresses</button>
  </details><?php endif; ?>
</form>
<?php endif; ?>
<?= adw_pager($pager, []) ?>
</section>
<?php if ((int)$summary['eligible'] > 0): ?>
<details class="adw-panel"><summary>Verify all eligible accounts</summary>
  <form class="adw-bulk" method="post" action="verify-users.php">
    <?= csrf_field() ?><input type="hidden" name="action" value="all">
    <p><label><input type="checkbox" name="confirm_all" value="1" required>
      Confirm addresses for all eligible accounts, including those on other pages.</label></p>
    <button type="submit" class="adw-btn">Confirm all eligible addresses</button>
  </form>
</details>
<?php endif; endif; ?>
<?php page_footer(); ?>
