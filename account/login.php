<?php
declare(strict_types=1);

/** Unified sign-in: ordinary and merchant accounts share freedns.my/account (dash redirects here). */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

/* The bootstrap normally loads inc/zerexa-login.php; this guard keeps the button working during a
 * staggered deploy and never changes behaviour once that require is in place. */
if (!function_exists('zerexa_login_available')) {
    require_once dirname(__DIR__) . '/inc/zerexa-login.php';
}

fd_start_session();

/* Arriving from an old dash bookmark (?merchant=1) only changes the wording; the form,
 * session and destination are the same for every account. */
$merchantHost = isset($_GET['merchant']) || isset($_GET['notmerchant']);

if (current_user() !== null) {
    redirect(url('account/index.php'));
}

$login     = '';
$errors    = [];
$resendFor = null;
$showResend = strtolower(trim((string)($_GET['resend'] ?? ''))) === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? 'login');

    if ($action === 'resend') {
        $email = trim((string)($_POST['email'] ?? ''));
        if (users_table_ready() && user_mail_request_allowed('verify') && valid_email_addr($email)) {
            $user = user_by_login($email);
            if ($user !== null && (string)$user['status'] === 'pending') {
                user_verify_send($user, true);
            }
        }
        // The same response for a registered, unknown or recently requested address.
        flash(t('authflow.resend_receipt'), 'info');
        redirect(url('account/login.php'));
    }

    $login    = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($login === '' || $password === '') {
        $errors[] = t('val.user_credentials');
    } else {
        $result = user_login($login, $password);
        if (!empty($result['ok'])) {
            $target = safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), url('account/index.php'));
            unset($_SESSION['after_user_login']);
            flash(t('account.welcome_back'), 'ok');
            redirect($target);
        }

        if (empty($result['ok'])) {
            $errors[] = t((string)$result['error']);
        }
        if ((string)$result['error'] === 'val.user_pending') {
            $resendFor = (string)($result['user']['email'] ?? '');
        }
    }
}


page_header($showResend ? t('account.verify_resend') : ($merchantHost ? t('authflow.merchant') : t('account.login_heading')));
?>
<div class="auth-flow">
<?php if ($showResend): ?>
  <p class="af-intro"><?= h(t('authflow.resend_intro')) ?></p>
  <form method="post" action="<?= h(url('account/login.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <label for="email"><?= h(t('account.email')) ?></label>
    <input type="email" id="email" name="email" maxlength="190" autocomplete="email" required>
    <p><input type="submit" class="af-primary" value="<?= h(t('account.resend_submit')) ?>"></p>
  </form>
  <?php auth_flow_links([[url('account/login.php'), t('account.login_heading')]]); ?>
<?php else: ?>
  <p class="af-intro"><?= h(t($merchantHost ? 'authflow.merchant_intro' : 'account.login_intro')) ?></p>
  <?php if ($merchantHost && isset($_GET['notmerchant'])): ?>
    <div class="msg info"><?= h(t('authflow.not_merchant')) ?></div>
  <?php endif; ?>
  <?= error_list($errors) ?>
  <?php if (!users_table_ready()): ?><div class="msg error"><?= h(t('val.user_no_table')) ?></div><?php endif; ?>
  <?php if ($resendFor !== null): ?>
    <div class="msg info">
      <p><?= t('account.pending_notice', h($resendFor)) ?></p>
      <form method="post" action="<?= h(url('account/login.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend">
        <input type="hidden" name="email" value="<?= h($resendFor) ?>">
        <input type="submit" value="<?= h(t('account.resend_submit')) ?>">
      </form>
    </div>
  <?php endif; ?>
  <form method="post" action="<?= h(url('account/login.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="login">
    <label for="login"><?= h(t('account.login_id')) ?></label>
    <input type="text" id="login" name="login" value="<?= h($login) ?>" maxlength="190" autocomplete="username" autocapitalize="none" spellcheck="false" required>
    <div class="af-field-heading">
      <label for="password"><?= h(t('account.password')) ?></label>
      <a href="<?= h(url('account/forgot.php')) ?>"><?= h(t('account.forgot_link')) ?></a>
    </div>
    <input type="password" id="password" name="password" maxlength="200" autocomplete="current-password" required>
    <p><input type="submit" class="af-primary" value="<?= h(t('account.login_submit')) ?>"></p>
  </form>
  <?php
      auth_flow_providers();
      auth_flow_links([
          [url('account/register.php'), t('account.no_account')],
          [url('account/login.php?resend=1'), t('account.verify_resend')],
          [url('manage.php'), t('authflow.request_code')],
      ]);
  ?>
<?php endif; ?>
</div>
<?php page_footer(); ?>
