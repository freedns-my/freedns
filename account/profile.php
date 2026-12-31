<?php
declare(strict_types=1);

/**
 * freedns.my - console profile: user name, password, e-mail address and account deletion.
 *
 * Names are linked to the account by e-mail address, so changing the address also changes which
 * names the console shows; the page warns about that.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

fd_start_session();

$user   = require_user();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? '');
    $current = (string)($_POST['current_password'] ?? '');

    // An account created through GitHub has no local password yet, so there is nothing to confirm.
    if (user_has_password($user)) {
        $wrong = !password_verify($current, (string)$user['password_hash']);
    } else {
        $wrong = false;
    }

    if ($wrong) {
        $errors[] = t('val.user_current_password');
    } elseif ($action === 'username') {
        $new = trim((string)($_POST['username'] ?? ''));
        $problem = username_problem($new);
        if ($problem !== '' && $problem !== 'val.username_taken') {
            $errors[] = t($problem);
        } elseif (strcasecmp($new, (string)$user['username']) !== 0) {
            $taken = db_one('SELECT id FROM users WHERE username_lower = ? AND id <> ?', [strtolower($new), (int)$user['id']]);
            if ($taken !== null) {
                $errors[] = t('val.username_taken');
            } else {
                db_query('UPDATE users SET username = ?, username_lower = ? WHERE id = ?', [
                    $new, strtolower($new), (int)$user['id'],
                ]);
                log_action('user_renamed', 'user', (int)$user['id'], (string)$user['username'] . ' -> ' . $new);
                unset($GLOBALS['FD_CURRENT_USER']);
                flash(t('account.profile_saved'), 'ok');
                redirect(url('account/profile.php'));
            }
        } else {
            flash(t('account.nothing_changed'), 'ok');
            redirect(url('account/profile.php'));
        }
    } elseif ($action === 'password') {
        if (user_has_password($user)) {
            // Changing an existing password needs the e-mail confirmation flow.
            redirect(url('account/password.php'));
        }
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['new_password2'] ?? '');
        $result = password_set_direct($user, $new, $confirm);
        if (!$result['ok']) {
            $errors[] = t($result['error'] === 'mismatch' ? 'val.password_mismatch'
                : (str_starts_with($result['error'], 'val.') ? $result['error'] : 'authflow.change_failed'));
        } else {
            flash(t('account.password_changed'), 'ok');
            redirect(url('account/profile.php'));
        }
    } elseif ($action === 'email') {
        $new = trim((string)($_POST['email'] ?? ''));
        if (!valid_email_addr($new)) {
            $errors[] = t('val.email_invalid');
        } else {
            $taken = db_one('SELECT id FROM users WHERE email_lower = ? AND id <> ?', [strtolower($new), (int)$user['id']]);
            if ($taken !== null) {
                $errors[] = t('val.user_email_taken');
            } elseif (strcasecmp($new, (string)$user['email']) === 0) {
                flash(t('account.nothing_changed'), 'ok');
                redirect(url('account/profile.php'));
            } else {
                $changed = user_email_change((int)$user['id'], $new);
                if (!$changed['ok']) {
                    $errors[] = $changed['error'] === 'email_taken'
                        ? t('val.user_email_taken')
                        : t($changed['error'] === 'email_invalid' ? 'val.email_invalid' : 'authflow.email_failed');
                } else {
                    $fresh = db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]);
                    $sent = $fresh !== null && user_verify_send($fresh);
                    flash(t('account.email_changed', $new), 'ok');
                    if (!$sent) {
                        flash(t('account.verify_mail_failed'), 'info');
                    }
                    redirect(url('account/profile.php'));
                }
            }
        }
    } elseif ($action === 'verify') {
        if (user_verify_send($user)) {
            flash(t('account.verify_resent'), 'ok');
        } else {
            flash(t('account.verify_mail_failed'), 'error');
        }
        redirect(url('account/profile.php'));
    } elseif ($action === 'unlink_github') {
        if (!github_available()) {
            $errors[] = t('val.github_off');
        } elseif (trim((string)($user['github_id'] ?? '')) === '') {
            $errors[] = t('val.github_not_linked');
        } elseif (!user_has_password($user)) {
            // Without a password and without GitHub the account could never be opened again.
            $errors[] = t('val.github_unlink_needs_password');
        } else {
            github_unlink_user((int)$user['id'], (string)($user['github_login'] ?? ''));
            unset($GLOBALS['FD_CURRENT_USER']);
            flash(t('account.github_unlinked'), 'ok');
            redirect(url('account/profile.php'));
        }
    } elseif ($action === 'delete') {
        if (!isset($_POST['confirm_delete'])) {
            $errors[] = t('val.user_delete_confirm');
        } else {
            $name = (string)$user['username'];
            $domainResult = function_exists('domains_delete_all_for_user')
                ? domains_delete_all_for_user($user, 'user:' . $name)
                : ['total' => 0, 'deleted' => 0, 'failed' => 0, 'errors' => []];
            db_query('DELETE FROM users WHERE id = ?', [(int)$user['id']]);
            log_action('user_deleted', 'user', (int)$user['id'],
                $name . ' <' . (string)$user['email'] . '>; domains deleted: ' . (int)$domainResult['deleted']
                . '/' . (int)$domainResult['total']
                . ($domainResult['failed'] > 0 ? '; failed: ' . implode('; ', array_slice($domainResult['errors'], 0, 10)) : ''));
            user_logout();
            flash(t('account.deleted'), 'ok');
            redirect(url('index.php'));
        }
    }
}

$domainCount = user_held_domain_count($user);
$unverified = trim((string)($user['verify_token'] ?? '')) !== '';
$canPassword = user_has_password($user);
$submitted = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';

$passwordRows = static function (string $id) use ($canPassword): string {
    if (!$canPassword) {
        return '';
    }
    return '<label for="' . $id . '">' . h(t('account.current_password')) . '</label>'
        . '<input type="password" id="' . $id . '" name="current_password" maxlength="200" autocomplete="current-password" required>';
};
$fdPreview = function_exists('fd_console_preview_active') && fd_console_preview_active();
page_header(t('account.profile_heading'));
if ($fdPreview) {
    echo fd_console_preview_page_head(t('account.profile_heading'));
    echo fd_console_preview_account_tabs('profile');
}
?>
<div class="af-settings auth-flow">
<?php if (!$fdPreview): ?><h1><?= h(t('account.profile_heading')) ?></h1><?php endif; ?>
<dl class="af-overview">
  <div><dt><?= h(t('account.username')) ?></dt><dd><?= h((string)$user['username']) ?></dd></div>
  <div><dt><?= h(t('account.member_since')) ?></dt><dd><?= h(format_date((string)$user['created_at'])) ?></dd></div>
  <div><dt><?= h(t('account.last_login')) ?></dt><dd><?= empty($user['last_login_at']) ? h(t('common.none')) : h(format_date((string)$user['last_login_at'])) ?></dd></div>
</dl>
<?= error_list($errors) ?>
<?php if ($unverified): ?>
<div class="msg info">
  <p><?= t('account.email_unverified', h((string)$user['email'])) ?></p>
  <form method="post" action="<?= h(url('account/profile.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="verify">
    <?= $passwordRows('vpass') ?><input type="submit" value="<?= h(t('account.verify_resend')) ?>">
  </form>
</div>
<?php endif; ?>

<section class="af-section">
  <h2><?= h(t('authflow.account_details')) ?></h2>
  <details class="af-setting"<?= $submitted === 'username' ? ' open' : '' ?>>
    <summary><strong><?= h(t('account.username')) ?></strong> <span><?= h((string)$user['username']) ?></span></summary>
    <form method="post" action="<?= h(url('account/profile.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="username">
      <label for="username"><?= h(t('account.new_username')) ?></label>
      <input type="text" id="username" name="username" value="<?= h($submitted === 'username' ? (string)($_POST['username'] ?? '') : (string)$user['username']) ?>"
             maxlength="32" autocomplete="username" spellcheck="false" aria-describedby="uname-help" required>
      <p class="hint" id="uname-help"><?= t('account.username_hint') ?></p>
      <?= $passwordRows('upass') ?><p><input type="submit" value="<?= h(t('account.save')) ?>"></p>
    </form>
  </details>
  <details class="af-setting"<?= $submitted === 'email' ? ' open' : '' ?>>
    <summary><strong><?= h(t('account.email')) ?></strong> <span><?= h((string)$user['email']) ?></span></summary>
    <form method="post" action="<?= h(url('account/profile.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="email">
      <label for="email"><?= h(t('account.new_email')) ?></label>
      <input type="email" id="email" name="email" value="<?= h($submitted === 'email' ? (string)($_POST['email'] ?? '') : (string)$user['email']) ?>"
             maxlength="190" autocomplete="email" aria-describedby="change-mail-help" required>
      <p class="hint" id="change-mail-help"><?= h(t('account.email_change_warning', $domainCount, (string)$user['email'])) ?></p>
      <?= $passwordRows('epass') ?><p><input type="submit" value="<?= h(t('account.save')) ?>"></p>
    </form>
  </details>
</section>

<section class="af-section">
  <h2><?= h(t('authflow.signin_security')) ?></h2>
  <p><?= h(t($canPassword ? 'authflow.change_intro' : 'authflow.first_password')) ?></p>
  <?php auth_flow_links([[url('account/password.php'), t($canPassword ? 'account.change_password' : 'authflow.set_password')],
      [url('account/security.php'), t('totp.heading')]]); ?>
  <?php if (!$fdPreview): ?>
  <details class="af-setting"<?= $submitted === 'unlink_github' ? ' open' : '' ?>>
    <summary><strong><?= h(t('account.github_heading')) ?></strong></summary>
    <?php if (!empty($user['github_id'])): ?>
      <p><?= t('account.github_linked', h((string)($user['github_login'] ?? '')), h((string)($user['github_linked_at'] ?? ''))) ?></p>
      <?php if (!$canPassword): ?><p class="hint"><?= h(t('account.github_no_password_hint')) ?></p><?php endif; ?>
      <form method="post" action="<?= h(url('account/profile.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="unlink_github">
        <?= $passwordRows('gpass') ?><p><input type="submit" value="<?= h(t('account.github_unlink')) ?>"<?= $canPassword ? '' : ' disabled' ?>></p>
      </form>
    <?php elseif (github_available()): ?>
      <p><a href="<?= h(url('account/github.php?action=link')) ?>"><?= h(t('account.github_link')) ?></a></p>
    <?php else: ?><p><?= h(t('val.github_off')) ?></p><?php endif; ?>
  </details>
  <?php endif; ?>
</section>

<?php if (!$fdPreview): ?>
<details class="af-setting af-danger"<?= $submitted === 'delete' ? ' open' : '' ?>>
  <summary><strong><?= h(t('account.delete_heading')) ?></strong></summary>
  <p id="delete-warning"><?= t('account.delete_warning', $domainCount) ?></p>
  <form method="post" action="<?= h(url('account/profile.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="delete">
    <div class="af-policy">
      <input type="checkbox" id="confirm_delete" name="confirm_delete" value="1" required aria-describedby="delete-warning">
      <label for="confirm_delete"><?= h(t('account.delete_confirm')) ?></label>
    </div>
    <?= $passwordRows('dpass') ?><p><input type="submit" value="<?= h(t('account.delete_submit')) ?>"></p>
  </form>
</details>
<?php endif;
auth_flow_links([[url('account/index.php'), t('account.console_heading')], [url('account/logout.php'), t('nav.signout')]]);
?>
</div>
<?php page_footer(); ?>
