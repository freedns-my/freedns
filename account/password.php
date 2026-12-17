<?php
declare(strict_types=1);

/**
 * freedns.my - password page.
 *
 * A first password on a quick-login-only account can be set directly. Changing an existing password
 * requires a confirmation link sent to the registered mailbox.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$zh  = function_exists('is_zh') && is_zh();
$txt = static fn(string $en, string $zhText): string => $zh ? $zhText : $en;
$errors = [];
$token  = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));

/* ------------------------------------------------------------------ mail-link confirmation */
if ($token !== '') {
    $row = password_change_lookup($token);
    $done = false;
    if ($row === null) {
        $errors[] = $txt('This confirmation link is invalid or has expired. Request a new one.',
            '确认链接无效或已过期，请重新发起修改。');
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        csrf_verify();
        $result = password_change_confirm($token);
        if (!empty($result['ok'])) {
            $done = true;
        } else {
            $errors[] = $txt('The password could not be changed. Request a new confirmation mail.',
                '密码修改失败，请重新发送确认邮件。');
        }
    }

    page_header($txt('Confirm password change', '确认修改密码'));
    echo '<div class="vc-page-head"><div><h1>' . h($txt('Confirm password change', '确认修改密码')) . '</h1>'
        . '<p class="sub">' . h($txt('For security, a password change must be confirmed from the registered mailbox.',
            '为了安全，修改密码需要从注册邮箱确认。')) . '</p></div></div>';
    echo error_list($errors);
    if ($done) {
        echo '<div class="vc-card"><div class="vc-card-body"><div class="msg ok">'
            . h($txt('Your password has been changed. You can now sign in with the new password.',
                '密码已修改成功，现在可以使用新密码登录。')) . '</div>'
            . '<p><a class="btn btn-primary" href="' . h(url('account/login.php')) . '">'
            . h($txt('Go to sign in', '前往登录')) . '</a></p></div></div>';
    } elseif ($row !== null) {
        echo '<div class="vc-card"><div class="vc-card-body">'
            . '<form method="post" action="' . h(url('account/password.php')) . '">'
            . csrf_field()
            . '<input type="hidden" name="token" value="' . h($token) . '">'
            . '<p>' . h($txt('Click the button below to finish changing the password.', '点击下面的按钮完成密码修改。')) . '</p>'
            . '<p><input type="submit" class="btn btn-primary" value="' . h($txt('Confirm password change', '确认修改密码')) . '"></p>'
            . '</form></div></div>';
    }
    page_footer();
    exit;
}

/* ------------------------------------------------------------------ signed-in page */
$user = require_user();
$hasPassword = user_has_password($user);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'set') {
        $result = password_set_direct($user, (string)($_POST['new_password'] ?? ''),
            (string)($_POST['new_password2'] ?? ''));
        if (!empty($result['ok'])) {
            flash($txt('Password set. You can now use it to sign in.', '密码已设置，现在可以使用密码登录。'), 'ok');
            redirect(url('account/password.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'mismatch' => $txt('The two passwords do not match.', '两次输入的密码不一致。'),
            'has_password' => $txt('This account already has a password; use the change form.',
                '该账号已有密码，请使用更改密码流程。'),
            default => t((string)$result['error']),
        };
    } elseif ($action === 'request') {
        $result = password_change_request($user, (string)($_POST['current_password'] ?? ''),
            (string)($_POST['new_password'] ?? ''), (string)($_POST['new_password2'] ?? ''));
        if (!empty($result['ok'])) {
            flash($txt('A confirmation mail has been sent to your registered address. Open the link there to finish the change.',
                '确认邮件已发送到注册邮箱，请打开邮件里的链接完成修改。'), 'ok');
            redirect(url('account/password.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'current' => $txt('The current password is incorrect.', '当前密码不正确。'),
            'mismatch' => $txt('The two passwords do not match.', '两次输入的密码不一致。'),
            'same' => $txt('The new password must differ from the current one.', '新密码不能与当前密码相同。'),
            'mail' => $txt('The confirmation mail could not be sent; try again later.',
                '确认邮件发送失败，请稍后重试。'),
            default => (str_starts_with((string)$result['error'], 'val.')
                ? t((string)$result['error'])
                : $txt('The password could not be changed; request a new confirmation mail.',
                    '密码修改失败，请重新发起。')),
        };
    }
}

$connections = [];
try {
    $connections = db_one('SELECT github_login, github_id, nodeloc_id, nodeloc_email FROM users WHERE id = ?',
        [(int)$user['id']]) ?? [];
} catch (Throwable $e) {
    $connections = [];
}
$githubOn = trim((string)($connections['github_id'] ?? '')) !== '';
$nodelocOn = trim((string)($connections['nodeloc_id'] ?? '')) !== '';

$fdPreview = function_exists('fd_console_preview_active') && fd_console_preview_active();
$fdPwTitle = $fdPreview
    ? $txt('Password', '密码更改')
    : $txt('Password and linked accounts', '密码与关联账户');
$fdPwSub = $fdPreview
    ? $txt('Change it here: a confirmation link is sent to your registered e-mail.', '在这里更改密码，确认链接会发送到注册邮箱。')
    : $txt('A password is one way in. You can also manage GitHub and NodeLoc links here.',
        '密码是登录方式之一，你也可以在这里管理 GitHub / NodeLoc 绑定。');

page_header($fdPwTitle);
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($fdPwTitle) ?></h1>
    <p class="sub"><?= h($fdPwSub) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <span class="vc-pill <?= $hasPassword ? 'vc-pill-ok' : 'vc-pill-warn' ?>">
      <?= h($hasPassword ? $txt('Password set', '已设置密码') : $txt('No password yet', '尚未设置密码')) ?>
    </span>
    <?php if (!$fdPreview): ?>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/profile.php')) ?>"><?= h($txt('Profile', '账号资料')) ?></a>
    <?php endif; ?>
  </div>
</div>

<?php if ($fdPreview): ?>
<?= fd_console_preview_account_tabs('password') ?>
<?php endif; ?>

<?= error_list($errors) ?>

<?php if (!$hasPassword): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('Set a password', '设置密码')) ?></h2></div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($txt('This account signs in with GitHub or NodeLoc and has no local password yet. Setting one is immediate and does not need an e-mail.',
        '该账号目前通过 GitHub 或 NodeLoc 登录，还没有本站密码。设置密码立即生效，不需要邮件确认。')) ?></p>
    <form method="post" action="<?= h(url('account/password.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="set">
      <label for="new_password"><?= h($txt('New password', '新密码')) ?></label>
      <input type="password" id="new_password" name="new_password" maxlength="200" required autocomplete="new-password">
      <label for="new_password2"><?= h($txt('Repeat password', '重复密码')) ?></label>
      <input type="password" id="new_password2" name="new_password2" maxlength="200" required autocomplete="new-password">
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('Set password', '设置密码')) ?>"></p>
    </form>
  </div>
</div>
<?php else: ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('Change password', '更改密码')) ?></h2></div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($txt('Changing the password requires confirmation from the registered e-mail. A confirmation link is valid for 30 minutes.',
        '更改密码需要从注册邮箱确认；确认链接 30 分钟内有效。')) ?></p>
    <form method="post" action="<?= h(url('account/password.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="request">
      <label for="current_password"><?= h($txt('Current password', '当前密码')) ?></label>
      <input type="password" id="current_password" name="current_password" maxlength="200" required autocomplete="current-password">
      <label for="new_password"><?= h($txt('New password', '新密码')) ?></label>
      <input type="password" id="new_password" name="new_password" maxlength="200" required autocomplete="new-password">
      <label for="new_password2"><?= h($txt('Repeat new password', '重复新密码')) ?></label>
      <input type="password" id="new_password2" name="new_password2" maxlength="200" required autocomplete="new-password">
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('Send confirmation mail', '发送确认邮件')) ?>"></p>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if (!$fdPreview): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('Linked accounts', '关联账户')) ?></h2></div>
  <div class="vc-card-body">
    <p><?= h($txt('Quick sign-in accounts linked to this account:', '当前绑定的快捷登录账户：')) ?></p>
    <p>
      <strong>GitHub:</strong>
      <?= $githubOn ? h($txt('linked', '已绑定')) . ' <code>' . h((string)($connections['github_login'] ?? '')) . '</code>'
          : h($txt('not linked', '未绑定')) ?>
      &middot;
      <strong>NodeLoc:</strong>
      <?= $nodelocOn ? h($txt('linked', '已绑定')) . ' <code>' . h((string)($connections['nodeloc_email'] ?? '')) . '</code>'
          : h($txt('not linked', '未绑定')) ?>
    </p>
    <p><a class="btn btn-outline" href="<?= h(url('account/connections.php')) ?>"><?= h($txt('Manage linked accounts', '管理关联账户（绑定 / 解绑）')) ?></a></p>
  </div>
</div>
<?php endif; ?>

<p><a href="<?= h(url('account/index.php')) ?>"><?= h($txt('Back to overview', '返回概览')) ?></a></p>
<?php
page_footer();
