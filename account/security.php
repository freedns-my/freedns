<?php
declare(strict_types=1);

/** Set up an authenticator and maintain recovery codes for the signed-in account. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

$user = require_user();
$id = (int)$user['id'];
$errors = [];
$ready = totp_columns_ready();
$on = totp_user_on($user);
$secret = totp_user_secret($user);
fd_start_session();
// Recovery codes and a pending setup belong to one account, including after an OAuth account switch.
if ((int)($_SESSION['fd_security_owner'] ?? 0) !== $id) {
    unset($_SESSION['fd_totp_new'], $_SESSION['fd_totp_recovery_once']);
    $_SESSION['fd_security_owner'] = $id;
}
$action = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $code = trim((string)($_POST['code'] ?? ''));
    if ($action === 'begin' && !$on) {
        $_SESSION['fd_totp_new'] = totp_secret_new();
    } elseif ($action === 'cancel') {
        unset($_SESSION['fd_totp_new']);
    } elseif ($action === 'recovery_ack') {
        unset($_SESSION['fd_totp_recovery_once']);
    } elseif ($action === 'confirm' && !$on) {
        $candidate = (string)($_SESSION['fd_totp_new'] ?? '');
        if ($candidate === '') {
            $errors[] = t('totp.no_setup');
        } elseif (!totp_verify($candidate, $code) || !totp_user_enable($id, $candidate)) {
            $errors[] = t('totp.bad_code');
        } else {
            unset($_SESSION['fd_totp_new']);
            // The owner just supplied a current code; do not ask twice before showing recovery codes.
            $_SESSION['fd_totp_done_user'] = $id;
            if (totp_recovery_ready()) {
                $codes = totp_recovery_generate($id, 10, $candidate);
                if ($codes !== []) {
                    $_SESSION['fd_totp_recovery_once'] = $codes;
                } else {
                    flash(t('authflow.recovery_failed'), 'info');
                }
            }
            flash(t('totp.enabled'), 'ok');
        }
    } elseif ($action === 'disable' || $action === 'recovery_regenerate') {
        if (!$on) {
            $errors[] = t('totp.not_on');
        } elseif (!totp_verify($secret, $code)) {
            $errors[] = t('totp.bad_code');
        } elseif ($action === 'recovery_regenerate') {
            $codes = totp_recovery_generate($id, 10, $secret);
            if ($codes !== []) {
                $_SESSION['fd_totp_recovery_once'] = $codes;
                flash(t('authflow.recovery_ready'), 'ok');
            } else {
                $errors[] = t('authflow.recovery_failed');
            }
        } elseif (totp_user_disable($id, $secret)) {
            unset($_SESSION['fd_totp_new'], $_SESSION['fd_totp_done_user'], $_SESSION['fd_totp_recovery_once']);
            flash(t('totp.disabled'), 'ok');
        } else {
            $errors[] = t('totp.bad_code');
        }
    }
    if ($errors === []) {
        redirect(url('account/security.php'));
    }
}

$pending = (string)($_SESSION['fd_totp_new'] ?? '');
$codes = (array)($_SESSION['fd_totp_recovery_once'] ?? []);
header('Cache-Control: no-store');
page_header(t('totp.heading'));
?>
<div class="af-settings auth-flow">
<h1><?= h(t('totp.heading')) ?></h1>
<p class="af-intro"><?= h(t('totp.intro')) ?></p>
<?= error_list($errors) ?>

<?php if ($codes !== []): ?>
<section class="af-section af-recovery">
  <h2><?= h(t('authflow.recovery_title')) ?></h2>
  <p><?= h(t('authflow.recovery_save')) ?></p>
  <ul class="af-codes"><?php foreach ($codes as $saved): ?><li><code><?= h((string)$saved) ?></code></li><?php endforeach; ?></ul>
  <form method="post" action="<?= h(url('account/security.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="recovery_ack">
    <p><input type="submit" value="<?= h(t('authflow.recovery_saved')) ?>"></p>
  </form>
</section>
<?php endif; ?>
<?php if (!$ready): ?>
<p class="msg info"><?= h(t('totp.no_table')) ?></p>
<?php else: ?>
<dl class="af-overview">
  <div><dt><?= h(t('totp.state')) ?></dt><dd><?= h($on ? t('totp.state_on', (string)$user['totp_at']) : t('totp.state_off')) ?></dd></div>
  <div><dt><?= h(t('totp.account')) ?></dt><dd><?= h((string)$user['username']) ?></dd></div>
</dl>

<?php if ($on): ?>
<?php if (totp_recovery_ready()): ?>
<section class="af-section">
  <h2><?= h(t('authflow.recovery_title')) ?></h2>
  <p><?= h(t('authflow.recovery_left', totp_recovery_remaining($id))) ?></p>
  <details class="af-setting"<?= $action === 'recovery_regenerate' ? ' open' : '' ?>>
    <summary><?= h(t('authflow.recovery_replace')) ?></summary>
    <p><?= h(t('authflow.recovery_replace_help')) ?></p>
    <form method="post" action="<?= h(url('account/security.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="recovery_regenerate">
      <label for="code-replace"><?= h(t('totp.code')) ?></label>
      <input type="text" id="code-replace" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required>
      <p><input type="submit" value="<?= h(t('authflow.recovery_replace')) ?>"></p>
    </form>
  </details>
</section>
<?php endif; ?>
<details class="af-setting af-danger"<?= $action === 'disable' ? ' open' : '' ?>>
  <summary><?= h(t('totp.turn_off')) ?></summary>
  <p><?= h(t('totp.turn_off_hint')) ?></p>
  <form method="post" action="<?= h(url('account/security.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="disable">
    <label for="code-off"><?= h(t('totp.code')) ?></label>
    <input type="text" id="code-off" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required>
    <p><input type="submit" value="<?= h(t('totp.disable')) ?>"></p>
  </form>
</details>
<?php elseif ($pending !== ''): ?>
<section class="af-section">
  <h2><?= h(t('totp.setup')) ?></h2>
  <ol class="af-steps"><li><?= h(t('totp.step_app')) ?></li><li><?= h(t('totp.step_secret')) ?> <code><?= h($pending) ?></code></li></ol>
  <details class="af-setting"><summary><?= h(t('authflow.setup_uri')) ?></summary><code class="af-uri"><?= h(totp_uri((string)$user['email'], $pending)) ?></code></details>
  <form method="post" action="<?= h(url('account/security.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="confirm">
    <label for="code-on"><?= h(t('totp.code')) ?></label>
    <input type="text" id="code-on" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required>
    <p><input type="submit" value="<?= h(t('totp.confirm')) ?>"></p>
  </form>
  <form method="post" action="<?= h(url('account/security.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
    <input type="submit" value="<?= h(t('totp.cancel')) ?>">
  </form>
</section>
<?php else: ?>
<section class="af-section">
  <h2><?= h(t('totp.turn_on')) ?></h2>
  <p><?= h(t('totp.turn_on_hint')) ?></p>
  <form method="post" action="<?= h(url('account/security.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="begin">
    <p><input type="submit" value="<?= h(t('totp.begin')) ?>"></p>
  </form>
</section>
<?php endif; endif;
auth_flow_links([[url('account/profile.php'), t('account.profile_heading')], [url('account/index.php'), t('account.back_to_console')]]);
?>
</div>
<?php page_footer(); ?>
