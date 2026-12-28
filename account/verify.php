<?php
declare(strict_types=1);

/** A mail reader may preview a link. Confirmation requires an explicit POST, never a GET. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

fd_start_session();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$input = $isPost ? $_POST : $_GET;
$userId = (int)($input['u'] ?? 0);
$token = trim((string)($input['token'] ?? ''));
$done = false;
if ($isPost) {
    csrf_verify();
    $done = user_verify($userId, $token);
}

page_header(t('account.verify_heading'));
?>
<div class="auth-flow">
<?php if ($done): ?>
  <div class="msg ok" role="status"><strong><?= h(t('account.verify_ok')) ?></strong></div>
  <?php // Confirming an address is not a sign-in. Keep an existing session, or use normal sign-in with its second factor.
  if (current_user() !== null): ?>
    <p><a class="af-primary" href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
  <?php else: ?>
    <p><a class="af-primary" href="<?= h(url('account/login.php')) ?>"><?= h(t('account.login_heading')) ?></a></p>
  <?php endif; ?>
<?php elseif (!$isPost && $userId > 0 && $token !== '' && strlen($token) <= 128): ?>
  <p class="af-intro"><?= h(t('authflow.verify_intro')) ?></p>
  <form method="post" action="<?= h(url('account/verify.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="u" value="<?= $userId ?>">
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <p><input type="submit" class="af-primary" value="<?= h(t('account.verify_heading')) ?>"></p>
  </form>
  <?php auth_flow_links([[url('account/login.php'), t('account.login_heading')]]); ?>
<?php else: ?>
  <div class="msg error"><strong><?= h(t('account.verify_fail')) ?></strong></div>
  <p><?= h(t('authflow.verify_unavailable')) ?></p>
  <?php auth_flow_links([[url('account/login.php'), t('account.login_heading')], [url('account/login.php?resend=1'), t('account.verify_resend')]]); ?>
<?php endif; ?>
</div>
<?php page_footer(); ?>
