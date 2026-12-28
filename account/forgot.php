<?php
declare(strict_types=1);

/** A reset request always produces the same result for a known or unknown address. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

fd_start_session();
$sent = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($sent) {
    csrf_verify();
    user_reset_send(trim((string)($_POST['email'] ?? '')));
}

page_header(t('account.forgot_heading'));
?>
<div class="auth-flow">
<?php if ($sent): ?>
  <p class="msg info" role="status"><?= h(t('authflow.reset_receipt')) ?></p>
<?php else: ?>
  <p class="af-intro" id="email-help"><?= h(t('account.forgot_intro')) ?></p>
  <form method="post" action="<?= h(url('account/forgot.php')) ?>">
    <?= csrf_field() ?>
    <label for="email"><?= h(t('account.email')) ?></label>
    <input type="email" id="email" name="email" maxlength="190" autocomplete="email" aria-describedby="email-help" required>
    <p><input type="submit" class="af-primary" value="<?= h(t('account.forgot_submit')) ?>"></p>
  </form>
<?php endif;
auth_flow_links([[url('account/login.php'), t('account.login_heading')]]);
?>
</div>
<?php page_footer(); ?>
