<?php
declare(strict_types=1);

/**
 * freedns.my - the second step of a sign-in.
 *
 * Reached when the password was right but the account uses an authenticator app. Nothing else in the back
 * office or the console is readable until the code is accepted, because both guards (require_admin and
 * require_user) ask this page for the missing step.
 */

require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/auth-flow.php';

$kind = totp_pending_kind();
$who  = $kind === 'admin' ? totp_pending_admin() : ($kind === 'user' ? totp_pending_user() : null);

if ($kind === '' || $who === null) {
    totp_pending_clear();
    redirect(url('account/login.php'));
}

$secret = (string)($who['totp_secret'] ?? '');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $submittedCode = trim((string)($_POST['code'] ?? ''));
    $key = totp_attempt_key($kind, (int)$who['id']);
    $viaRecovery = false;
    $allowed = totp_may_attempt($key);
    $ok = $allowed && totp_verify($secret, $submittedCode);
    if (!$ok && $allowed && $kind === 'user' && function_exists('totp_recovery_consume')) {
        $viaRecovery = totp_recovery_consume((int)$who['id'], $submittedCode);
        $ok = $viaRecovery;
    }
    if (!$allowed) {
        $errors[] = t('val.throttled');
    } elseif (!$ok) {
        record_portal_attempt($key, false);
        $errors[] = t('totp.ask_bad');
        log_action('totp_failed', $kind, (int)$who['id'], 'Wrong second factor');
    } else {
        record_portal_attempt($key, true);
        log_action('totp_passed', $kind, (int)$who['id'],
            $viaRecovery ? 'Recovery code accepted' : 'Second factor accepted');
        totp_pending_clear();

        if ($kind === 'admin') {
            $_SESSION['fd_totp_done_admin'] = (int)$who['id'];
            redirect(url('admin/index.php'));
        }
        $_SESSION['fd_totp_done_user'] = (int)$who['id'];
        $after = safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), '');
        unset($_SESSION['after_user_login']);
        redirect($after !== '' ? $after : url('account/index.php'));
    }
}

page_header(t('totp.ask'));
?>
<div class="auth-flow af-challenge">
<p class="af-intro" id="code-help"><?= h(t($kind === 'user' ? 'authflow.second_factor' : 'totp.ask_intro')) ?></p>
<?= error_list($errors) ?>
<form method="post" action="<?= h(url('totp.php')) ?>">
  <?= csrf_field() ?>
  <label for="code"><?= h(t($kind === 'user' ? 'authflow.factor_label' : 'totp.code')) ?></label>
  <input type="text" id="code" name="code" maxlength="32" autocomplete="one-time-code" aria-describedby="code-help"
         spellcheck="false" autocapitalize="none"<?= $kind === 'admin' ? ' inputmode="numeric"' : '' ?> required>
  <p><input type="submit" class="af-primary" value="<?= h(t('totp.ask_submit')) ?>"></p>
</form>
<?php if ($kind === 'admin'): ?>
<form method="post" action="<?= h(url('admin/logout.php')) ?>">
  <input type="hidden" name="t" value="<?= h(logout_token()) ?>"><input type="submit" value="<?= h(t('nav.signout')) ?>">
</form>
<?php else: auth_flow_links([[url('account/logout.php'), t('nav.signout')]]); endif; ?>
</div>
<?php page_footer(); ?>
