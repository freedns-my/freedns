<?php
declare(strict_types=1);

/**
 * freedns.my - back office: merchant accounts for the unified panel.
 *
 * Merchants cannot register themselves. An owner creates an account here (or promotes an existing one);
 * the account gets unlimited domains, permanent names and the merchant console login. The API limit is
 * inherited from Settings (default 5000/minute) unless this account overrides it.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

require_owner('Merchant accounts');

$zh    = function_exists('admin_lang') ? admin_lang() === 'zh' : (function_exists('is_zh') && is_zh());
$admin = current_admin();
$who   = is_array($admin) ? (string)($admin['username'] ?? 'admin') : 'admin';
$notice = '';
$error  = '';
$ready  = merchant_columns_ready();
$globalLimit = max(1, (int)setting('api_rate_limit', '5000'));

/* ------------------------------------------------------------------ actions */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if (!$ready) {
        $error = $zh
            ? '数据库还缺商户字段：请先导入 upgrade-merchant.sql。'
            : 'The merchant columns are missing: import upgrade-merchant.sql first.';
    } elseif ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $email    = trim((string)($_POST['email'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $rawLimit = trim((string)($_POST['api_rate_limit'] ?? ''));

        $problem = username_problem($username, 0);
        if ($problem !== '') {
            $error = $problem;
        } elseif (!valid_email_addr($email)) {
            $error = $zh ? '请填写有效的邮箱地址。' : 'Enter a valid e-mail address.';
        } elseif (strlen($password) < 8) {
            $error = $zh ? '初始密码至少 8 位。' : 'The initial password needs at least 8 characters.';
        } elseif ($rawLimit !== '' && (!ctype_digit($rawLimit) || (int)$rawLimit < 1 || (int)$rawLimit > 1000000)) {
            $error = $zh ? 'API 限额必须是 1 到 1000000 之间的整数，或留空使用全局默认。' : 'The API limit must be 1-1000000, or blank for the global default.';
        } elseif (db_one('SELECT id FROM users WHERE email_lower = ? LIMIT 1', [strtolower($email)]) !== null) {
            $error = $zh ? '这个邮箱已经注册过账号；可以把它升级为商户。' : 'An account already uses that e-mail; promote it instead.';
        } elseif (db_one('SELECT id FROM users WHERE username_lower = ? LIMIT 1', [strtolower($username)]) !== null) {
            $error = $zh ? '这个用户名已被占用。' : 'That user name is already taken.';
        } else {
            $limit = $rawLimit === '' ? null : (int)$rawLimit;
            try {
                db_query(
                    "INSERT INTO users
                        (username, username_lower, email, email_lower, password_hash, has_password,
                         status, language, verify_token, verify_expires, verify_sent_at,
                         created_at, created_ip, quota_unlimited, quota_limit, policy_permanent,
                         is_merchant, merchant_since, api_rate_limit)
                     VALUES (?, ?, ?, ?, ?, 1, 'active', 'en', NULL, NULL, NULL,
                             NOW(), ?, 1, NULL, 1, 1, NOW(), ?)",
                    [
                        $username, strtolower($username), $email, strtolower($email),
                        password_hash($password, PASSWORD_DEFAULT), client_ip(), $limit,
                    ]
                );
                $id = (int)db()->lastInsertId();
                log_action('merchant_created', 'user', $id, $username . ' / ' . $email . ' by ' . $who);
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['fd_merchant_created'] = [
                        'id' => $id, 'username' => $username, 'email' => $email, 'password' => $password,
                    ];
                }
                redirect('merchants.php?created=1');
            } catch (Throwable $e) {
                $error = $zh ? '创建失败：' . $e->getMessage() : 'Could not create the account: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $merchant = db_one('SELECT * FROM users WHERE id = ? AND is_merchant = 1 LIMIT 1', [$id]);
        $rawLimit = trim((string)($_POST['api_rate_limit'] ?? ''));
        $status   = (string)($_POST['status'] ?? 'active');
        $newPass  = (string)($_POST['new_password'] ?? '');

        if ($merchant === null) {
            $error = $zh ? '找不到该商户账号。' : 'Merchant account not found.';
        } elseif ($rawLimit !== '' && (!ctype_digit($rawLimit) || (int)$rawLimit < 1 || (int)$rawLimit > 1000000)) {
            $error = $zh ? 'API 限额必须是 1 到 1000000 之间的整数，或留空使用全局默认。' : 'The API limit must be 1-1000000, or blank for the global default.';
        } elseif (!in_array($status, ['active', 'suspended'], true)) {
            $error = $zh ? '未知的账号状态。' : 'Unknown account status.';
        } elseif ($newPass !== '' && strlen($newPass) < 8) {
            $error = $zh ? '新密码至少 8 位。' : 'The new password needs at least 8 characters.';
        } else {
            $limit = $rawLimit === '' ? null : (int)$rawLimit;
            if ($status === 'suspended') {
                db_query(
                    "UPDATE users SET api_rate_limit = ?, status = 'suspended', ban_reason = ? WHERE id = ?",
                    [$limit, $zh ? '商户账号已被管理员暂停' : 'Merchant account suspended by the operator', $id]
                );
            } else {
                db_query(
                    "UPDATE users SET api_rate_limit = ?, status = 'active', ban_reason = NULL WHERE id = ?",
                    [$limit, $id]
                );
            }
            if ($newPass !== '') {
                db_query(
                    'UPDATE users SET password_hash = ?, has_password = 1, reset_token = NULL, reset_expires = NULL WHERE id = ?',
                    [password_hash($newPass, PASSWORD_DEFAULT), $id]
                );
                log_action('merchant_password_set', 'user', $id, (string)$merchant['username'] . ' (by operator)');
            }
            log_action('merchant_updated', 'user', $id, $merchant['username'] . ': status=' . $status
                . ', api_rate_limit=' . ($limit === null ? 'default' : (string)$limit) . ' by ' . $who);
            if ($status === 'suspended' && function_exists('spamlist_on_user_suspended')) {
                spamlist_on_user_suspended(
                    $id,
                    $zh ? '商户账号已被管理员暂停' : 'Merchant account suspended by the operator',
                    'admin:' . $who
                );
            }
            flash($zh ? '商户账号已更新。' : 'Merchant account updated.', 'ok');
            redirect('merchants.php');
        }
    } elseif ($action === 'send_reset') {
        $id = (int)($_POST['id'] ?? 0);
        $merchant = db_one('SELECT * FROM users WHERE id = ? AND is_merchant = 1 LIMIT 1', [$id]);
        if ($merchant === null) {
            $error = $zh ? '找不到该商户账号。' : 'Merchant account not found.';
        } elseif (!function_exists('user_reset_send_now')) {
            $error = $zh ? '密码重置邮件功能不可用。' : 'Password-reset mail is unavailable.';
        } else {
            user_reset_send_now($merchant);
            log_action('merchant_reset_mail', 'user', $id, (string)$merchant['email'] . ' by ' . $who);
            flash($zh ? '如果邮件配置正常，重置链接已发送到 ' . $merchant['email'] . '。' : 'A reset link has been sent to ' . $merchant['email'] . ' if mail is configured.', 'ok');
            redirect('merchants.php');
        }
    } elseif ($action === 'promote') {
        $login = trim((string)($_POST['promote_login'] ?? ''));
        $user  = $login === '' ? null : user_by_login($login);
        if ($user === null) {
            $error = $zh ? '找不到这个账号（填写用户名或邮箱）。' : 'No account with that user name or e-mail.';
        } elseif (user_is_merchant($user)) {
            $error = $zh ? '这个账号已经是商户。' : 'That account is already a merchant.';
        } else {
            merchant_grant((int)$user['id']);
            log_action('merchant_promoted', 'user', (int)$user['id'], (string)$user['username'] . ' / ' . (string)$user['email'] . ' by ' . $who);
            flash($zh ? '已将该账号升级为商户：无限域名、永久有效。' : 'Promoted to merchant: unlimited domains, permanent validity.', 'ok');
            redirect('merchants.php');
        }
    }
}

/* ------------------------------------------------------------------ data */
$created = null;
if (isset($_GET['created']) && !empty($_SESSION['fd_merchant_created']) && is_array($_SESSION['fd_merchant_created'])) {
    $created = $_SESSION['fd_merchant_created'];
    unset($_SESSION['fd_merchant_created']);
}

$edit = null;
$editId = (int)($_GET['edit'] ?? 0);
if ($ready && $editId > 0) {
    $edit = db_one('SELECT * FROM users WHERE id = ? AND is_merchant = 1 LIMIT 1', [$editId]);
}

$merchants = [];
if ($ready) {
    try {
        $merchants = db_all(
            'SELECT u.*, (SELECT COUNT(*) FROM domains d WHERE LOWER(d.registrant_email) = u.email_lower) AS domain_count
               FROM users u WHERE u.is_merchant = 1 ORDER BY u.id DESC'
        );
    } catch (Throwable $e) {
        $merchants = [];
    }
}

page_header($zh ? '商户账号' : 'Merchant accounts');
?>
<h1><?= h($zh ? '商户账号' : 'Merchant accounts') ?></h1>
<p class="hint">
  <?= h($zh
      ? '商户账号从 freedns.my/account 登录（与普通用户同一入口，登录后自动进入商户工作区）；不能自行注册。旧 dash.freedns.my 面板地址会自动跳转，API 地址不变。商户享有无限域名、永久有效、开放平台应用自动通过，按账号的 API 限额默认 5000 次/分钟。'
      : 'Merchant accounts sign in at freedns.my/account (same entry as everyone; the merchant workspace opens after sign-in) and cannot register themselves. Old dash.freedns.my panel links redirect there; API URLs are unchanged. They get unlimited domains, permanent names, auto-approved open-platform applications, and 5000 API requests/minute by default.') ?>
</p>
<p class="small">
  <?= h($zh ? '商户入口：' : 'Merchant console: ') ?><a href="<?= h(fd_main_site_url('account/login.php?merchant=1')) ?>" target="_blank" rel="noopener"><?= h(fd_main_site_url('account/login.php?merchant=1')) ?></a>
  &middot; <?= h($zh ? '全局 API 限额：' : 'Global API limit: ') ?><strong><?= (int)$globalLimit ?></strong>/min
  (<a href="settings.php"><?= h($zh ? '在设置中修改' : 'change in Settings') ?></a>)
</p>
<hr>

<?php if (!$ready): ?>
<p class="msg error"><?= h($zh
    ? '数据库还缺商户字段：请先导入 upgrade-merchant.sql（users.is_merchant / merchant_since / api_rate_limit 与 api_rate_limits 表）。'
    : 'The merchant columns are missing: import upgrade-merchant.sql first.') ?></p>
<?php endif; ?>

<?php if ($error !== ''): ?><p class="msg error"><?= h($error) ?></p><?php endif; ?>

<?php if ($created !== null): ?>
<div class="msg ok">
  <strong><?= h($zh ? '商户账号已创建（密码只显示这一次，请现在复制）：' : 'Merchant account created (the password is shown once - copy it now):') ?></strong><br>
  <?= h($zh ? '商户入口：' : 'Merchant console: ') ?><code><?= h(fd_main_site_url('account/login.php?merchant=1')) ?></code><br>
  <?= h($zh ? '用户名：' : 'User: ') ?><code><?= h((string)$created['username']) ?></code>
  &nbsp; <?= h($zh ? '邮箱：' : 'E-mail: ') ?><code><?= h((string)$created['email']) ?></code>
  &nbsp; <?= h($zh ? '初始密码：' : 'Password: ') ?><code><?= h((string)$created['password']) ?></code>
</div>
<?php endif; ?>

<?php if ($ready): ?>
<h2><?= h($edit !== null ? ($zh ? '编辑商户：' : 'Edit merchant: ') . (string)$edit['username'] : ($zh ? '添加商户账号' : 'Add a merchant account')) ?></h2>
<?php if ($edit !== null): ?>
<form method="post" action="merchants.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="update">
  <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <table>
    <tr><th><?= h($zh ? 'ID' : 'ID') ?></th><td><?= (int)$edit['id'] ?></td></tr>
    <tr><th><?= h($zh ? '用户名' : 'User name') ?></th><td><code><?= h((string)$edit['username']) ?></code></td></tr>
    <tr><th><?= h($zh ? '邮箱' : 'E-mail') ?></th><td><code><?= h((string)$edit['email']) ?></code></td></tr>
    <tr><th><?= h($zh ? '状态' : 'Status') ?></th><td>
      <select name="status">
        <option value="active"<?= (string)$edit['status'] === 'active' ? ' selected' : '' ?>><?= h($zh ? '正常' : 'Active') ?></option>
        <option value="suspended"<?= (string)$edit['status'] === 'suspended' ? ' selected' : '' ?>><?= h($zh ? '暂停' : 'Suspended') ?></option>
      </select>
    </td></tr>
    <tr><th><?= h($zh ? 'API 限额（次/分钟）' : 'API limit (per minute)') ?></th><td>
      <input type="text" name="api_rate_limit" maxlength="7" value="<?= $edit['api_rate_limit'] !== null && (string)$edit['api_rate_limit'] !== '' ? (int)$edit['api_rate_limit'] : '' ?>"
             placeholder="<?= h(($zh ? '留空 = 全局默认 ' : 'blank = global default ') . $globalLimit) ?>">
      <span class="small"><?= h($zh ? '覆盖全局默认值' : 'overrides the global default') ?></span>
    </td></tr>
    <tr><th><?= h($zh ? '设置新密码（可选）' : 'Set a new password (optional)') ?></th><td>
      <input type="text" name="new_password" maxlength="200" autocomplete="off" placeholder="<?= h($zh ? '留空则不修改' : 'leave blank to keep') ?>">
    </td></tr>
  </table>
  <p>
    <input type="submit" class="btn" value="<?= h($zh ? '保存' : 'Save') ?>">
    <a class="btn" href="merchants.php"><?= h($zh ? '取消' : 'Cancel') ?></a>
    <a class="btn" href="users.php?edit=<?= (int)$edit['id'] ?>"><?= h($zh ? '在用户页编辑' : 'Edit on Users page') ?></a>
  </p>
</form>
<form method="post" action="merchants.php" style="display:inline">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="send_reset">
  <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <input type="submit" class="btn" value="<?= h($zh ? '发送密码重置邮件' : 'Send password-reset mail') ?>">
</form>
<?php else: ?>
<form method="post" action="merchants.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="create">
  <table>
    <tr><th><?= h($zh ? '用户名' : 'User name') ?></th><td><input type="text" name="username" maxlength="32" required autocomplete="off"></td></tr>
    <tr><th><?= h($zh ? '邮箱' : 'E-mail') ?></th><td><input type="text" name="email" maxlength="190" required autocomplete="off"></td></tr>
    <tr><th><?= h($zh ? '初始密码' : 'Initial password') ?></th><td>
      <input type="text" name="password" maxlength="200" required autocomplete="new-password" placeholder="<?= h($zh ? '至少 8 位，创建后显示一次' : 'at least 8 characters, shown once') ?>">
    </td></tr>
    <tr><th><?= h($zh ? 'API 限额（次/分钟）' : 'API limit (per minute)') ?></th><td>
      <input type="text" name="api_rate_limit" maxlength="7" placeholder="<?= h(($zh ? '留空 = 全局默认 ' : 'blank = global default ') . $globalLimit) ?>">
    </td></tr>
  </table>
  <p><input type="submit" class="btn btn-primary" value="<?= h($zh ? '创建商户账号' : 'Create merchant account') ?>"></p>
</form>
<p class="hint"><?= h($zh
    ? '创建后账号立即为 active 状态，邮箱视为已验证；商户从 freedns.my/account 登录，请线下把入口、账号和初始密码交给商户。'
    : 'The account is active and treated as confirmed immediately. It signs in at freedns.my/account; pass the address, account and initial password to the merchant yourself.') ?></p>
<?php endif; ?>

<h2><?= h($zh ? '把已有账号升级为商户' : 'Promote an existing account') ?></h2>
<form method="post" action="merchants.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="promote">
  <input type="text" name="promote_login" maxlength="190" required placeholder="<?= h($zh ? '用户名或邮箱' : 'user name or e-mail') ?>">
  <input type="submit" class="btn" value="<?= h($zh ? '升级为商户' : 'Promote to merchant') ?>">
</form>
<p class="hint"><?= h($zh
    ? '升级会设置无限配额、永久有效，并把该账号已有域名的到期日清空；不会删除任何域名或记录。'
    : 'Promotion sets unlimited quota and permanent validity and clears expiry dates on the account\'s existing names. Nothing is deleted.') ?></p>

<h2><?= h($zh ? '现有商户' : 'Merchants') ?> (<?= count($merchants) ?>)</h2>
<?php if ($merchants === []): ?>
<p class="hint"><?= h($zh ? '还没有商户账号。' : 'No merchant accounts yet.') ?></p>
<?php else: ?>
<table>
  <tr>
    <th>#</th>
    <th><?= h($zh ? '账号' : 'Account') ?></th>
    <th><?= h($zh ? '状态' : 'Status') ?></th>
    <th><?= h($zh ? 'API 限额' : 'API limit') ?></th>
    <th><?= h($zh ? '域名数' : 'Domains') ?></th>
    <th><?= h($zh ? '成为商户' : 'Merchant since') ?></th>
    <th><?= h($zh ? '最近登录' : 'Last sign-in') ?></th>
    <th><?= h($zh ? '操作' : 'Actions') ?></th>
  </tr>
  <?php foreach ($merchants as $m): ?>
  <tr>
    <td><?= (int)$m['id'] ?></td>
    <td><code><?= h((string)$m['username']) ?></code><br><span class="small"><?= h((string)$m['email']) ?></span></td>
    <td><span class="<?= (string)$m['status'] === 'active' ? 'ok' : 'err' ?>"><?= h((string)$m['status']) ?></span></td>
    <td>
      <?php if ($m['api_rate_limit'] !== null && (string)$m['api_rate_limit'] !== ''): ?>
        <?= (int)$m['api_rate_limit'] ?>/min <span class="small">(<?= h($zh ? '自定义' : 'custom') ?>)</span>
      <?php else: ?>
        <?= (int)$globalLimit ?>/min <span class="small">(<?= h($zh ? '全局默认' : 'default') ?>)</span>
      <?php endif; ?>
    </td>
    <td><?= (int)$m['domain_count'] ?></td>
    <td class="small"><?= h((string)($m['merchant_since'] ?? '')) ?></td>
    <td class="small"><?= h((string)($m['last_login_at'] ?? '')) ?></td>
    <td>
      <a href="merchants.php?edit=<?= (int)$m['id'] ?>"><?= h($zh ? '编辑' : 'Edit') ?></a>
      &middot; <a href="users.php?edit=<?= (int)$m['id'] ?>"><?= h($zh ? '用户页' : 'User') ?></a>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php endif; ?>
