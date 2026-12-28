<?php
declare(strict_types=1);

/** First local password or an e-mail-confirmed change. Opening a mail link never changes credentials. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

fd_start_session();
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) {
    csrf_verify();
}
$token = trim((string)(($post ? $_POST : $_GET)['token'] ?? ''));
$errors = [];
if ($token !== '') {
    $row = password_change_lookup($token);
    $done = $post && $row !== null && password_change_confirm($token)['ok'];
    page_header(t('authflow.change_confirm'));
    ?>
    <div class="auth-flow af-challenge">
      <h1><?= h(t('authflow.change_confirm')) ?></h1>
      <?php if ($done): ?>
        <p class="msg ok" role="status"><?= h(t('account.password_changed')) ?></p>
      <?php elseif ($row === null || $post): ?>
        <p class="msg error"><?= h(t('authflow.change_unavailable')) ?></p>
      <?php else: ?>
        <p class="af-intro"><?= h(t('authflow.change_intro')) ?></p>
        <form method="post" action="<?= h(url('account/password.php')) ?>">
          <?= csrf_field() ?><input type="hidden" name="token" value="<?= h($token) ?>">
          <p><input type="submit" class="af-primary" value="<?= h(t('authflow.change_confirm')) ?>"></p>
        </form>
      <?php endif;
      auth_flow_links([[url('account/login.php'), t('account.login_heading')]]);
      ?>
    </div>
    <?php
    page_footer();
    exit;
}

$user = require_user();
$canPassword = user_has_password($user);
if ($post) {
    $action = (string)($_POST['action'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['new_password2'] ?? '');
    if ($action === 'set' || $action === 'request') {
        $result = $action === 'set' ? password_set_direct($user, $new, $confirm)
            : password_change_request($user, (string)($_POST['current_password'] ?? ''), $new, $confirm);
        if ($result['ok']) {
            flash(t($action === 'set' ? 'account.password_changed' : 'authflow.change_sent'), 'ok');
            redirect(url('account/password.php'));
        }
        $key = match ($result['error']) {
            'current' => 'val.user_current_password',
            'mismatch' => 'val.password_mismatch',
            'same' => 'authflow.change_same',
            'mail' => 'authflow.change_delivery_failed',
            default => str_starts_with($result['error'], 'val.') ? $result['error'] : 'authflow.change_failed',
        };
        $errors[] = t($key);
    }
}

$fdPreview = function_exists('fd_console_preview_active') && fd_console_preview_active();
$title = t('account.password');
page_header($title);
if ($fdPreview) {
    echo fd_console_preview_page_head($title);
    echo fd_console_preview_account_tabs('password');
}
?>
<div class="af-settings auth-flow">
<?php if (!$fdPreview): ?><h1><?= h($title) ?></h1><?php endif; ?>
<?= error_list($errors) ?>
<section class="af-section">
  <h2><?= h(t($canPassword ? 'account.change_password' : 'authflow.set_password')) ?></h2>
  <p class="af-intro"><?= h(t($canPassword ? 'authflow.change_intro' : 'authflow.first_password')) ?></p>
  <form method="post" action="<?= h(url('account/password.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="<?= $canPassword ? 'request' : 'set' ?>">
    <?php if ($canPassword): ?>
      <label for="current_password"><?= h(t('account.current_password')) ?></label>
      <input type="password" id="current_password" name="current_password" maxlength="200" autocomplete="current-password" required>
    <?php endif; ?>
    <label for="new_password"><?= h(t('account.new_password')) ?></label>
    <input type="password" id="new_password" name="new_password" maxlength="200" autocomplete="new-password" aria-describedby="new-help" required>
    <p class="hint" id="new-help"><?= h(t('account.password_hint')) ?></p>
    <label for="new_password2"><?= h(t('account.password_repeat')) ?></label>
    <input type="password" id="new_password2" name="new_password2" maxlength="200" autocomplete="new-password" required>
    <p><input type="submit" value="<?= h(t($canPassword ? 'authflow.change_send' : 'authflow.set_password')) ?>"></p>
  </form>
</section>
<?php if (!$fdPreview): ?>
<section class="af-section">
  <h2><?= h(t('authflow.connections')) ?></h2>
  <dl class="af-overview">
    <?php foreach (['GitHub' => ['github_id','github_login'], 'NodeLoc' => ['nodeloc_id','nodeloc_email']] as $provider => [$idField,$labelField]): ?>
    <div><dt><?= h($provider) ?></dt><dd><?= !empty($user[$idField]) ? h((string)(($user[$labelField] ?? '') ?: t('authflow.linked'))) : h(t('authflow.not_linked')) ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php auth_flow_links([[url('account/connections.php'), t('authflow.connections')]]); ?>
</section>
<?php endif;
auth_flow_links([[url('account/profile.php'), t('account.profile_heading')], [url('account/index.php'), t('account.back_to_console')]]);
?>
</div>
<?php page_footer(); ?>
