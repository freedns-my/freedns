<?php
declare(strict_types=1);

/**
 * freedns.my - registrant registration for the user console.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/auth-flow.php';

fd_start_session();

if (current_user() !== null) {
    redirect(url('account/index.php'));
}

$values = ['username' => '', 'email' => '', 'invite' => ''];
$errors = [];
$done   = false;
$mailed = false;

/*
 * ------------------------------------------------------------------ the door, before anything else
 *
 * Registration is the one action that must be impossible while the registry is closed, and it has to hold no
 * matter how the visitor got here: the plain form, a hand-made POST, a language wrapper, an admin who is exempt
 * from the maintenance page elsewhere. So the refusal lives here, above the form and above the handler, and it
 * does not care which switch was used - the holding page (hold_mode) or maintenance mode (maintenance_on) both
 * mean the same thing to somebody trying to open an account.
 *
 * Unlike the rest of the site this blocks the operator too, on purpose: "can I still register?" must have one
 * answer, and the way to test registration is to switch maintenance off.
 */
$fdBlocked = '';
if (function_exists('maintenance_active') && maintenance_active()) {
    $fdBlocked = 'maintenance';
} elseif (setting_bool('hold_mode', false)) {
    $fdBlocked = 'hold';
} elseif (!setting_bool('user_registration_open', true)) {
    $fdBlocked = 'closed';
}

if ($fdBlocked !== '') {
    if ($fdBlocked === 'closed') {
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }
    } else {
        if (!headers_sent()) {
            http_response_code(503);
            header('Cache-Control: no-store');
            header('Retry-After: 600');
            header('X-Robots-Tag: noindex');
        }
        if (function_exists('log_action')) {
            log_action('register_blocked', 'user', null,
                'refused: registration during ' . $fdBlocked . ' mode');
        }
    }

    page_header(t('account.register_heading'));
    echo '<div class="auth-flow"><p class="msg info">' . h(t('account.closed')) . '</p>';
    if ($fdBlocked !== 'closed') {
        foreach ([maintenance_window(), maintenance_reason()] as $detail) {
            if (trim($detail) !== '') {
                echo '<p>' . h($detail) . '</p>';
            }
        }
    }
    auth_flow_links([[url('account/login.php'), t('account.login_heading')], [url('status.php'), t('nav.status')]]);
    echo '</div>';
    page_footer();
    exit;
}

/*
 * Daily allowance. 45 accounts a day by default, set with the "register_daily_limit" setting
 * (0 removes the cap). The block sits next to the maintenance one for the same reason: the form
 * must not even render when there is nothing left to give out today.
 */
if (function_exists('user_registrations_full') && user_registrations_full()) {
    $limit = user_register_daily_limit();
    $used  = user_registrations_today();

    if (!headers_sent()) {
        http_response_code(429);
        header('Cache-Control: no-store');
        header('Retry-After: ' . max(60, strtotime('tomorrow') - time()));
        header('X-Robots-Tag: noindex');
    }
    if (function_exists('log_action')) {
        log_action('register_daily_full', 'user', null, 'page shown: ' . $used . '/' . $limit);
    }

    page_header(t('account.register_heading'));
    echo '<div class="auth-flow"><p class="msg info">' . h(t('val.register_daily_full', $limit)) . '</p>';
    auth_flow_links([[url('account/login.php'), t('account.login_heading')], [url('index.php'), t('nav.home')]]);
    echo '</div>';
    page_footer();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    foreach (array_keys($values) as $field) {
        $values[$field] = trim((string)($_POST[$field] ?? ''));
    }
    $password = (string)($_POST['password'] ?? '');
    $confirm  = (string)($_POST['password2'] ?? '');

    if (trim((string)($_POST['website'] ?? '')) !== '') {
        $errors[] = t('val.spam');
    }
    if (!setting_bool('user_registration_open', true)) {
        $errors[] = t('val.user_closed');
    }
    if (!users_table_ready()) {
        $errors[] = t('val.user_no_table');
    }
    $limit = max(1, (int)setting('max_user_registrations_per_ip_per_day', '3'));
    if (user_registrations_from_ip(client_ip()) >= $limit) {
        $errors[] = t('val.user_limit');
    }
    if (function_exists('user_registrations_full') && user_registrations_full()) {
        $errors[] = t('val.register_daily_full', user_register_daily_limit());
    }

    if ($confirm !== $password) {
        $errors[] = t('val.password_mismatch');
    }
    if (!isset($_POST['policy'])) {
        $errors[] = t('val.user_policy');
    }

    if ($errors === []) {
        $result = user_register($values['username'], $values['email'], $password, lang(), $values['invite']);
        if (!empty($result['ok'])) {
            $done = true;
            $mailed = !empty($result['mailed']);
            try {
                $newUser = $result['user'] ?? null;
                if ($newUser !== null && function_exists('site_message_send')) {
                    site_message_send((int)$newUser['id'],
                        t('authflow.welcome_title'), t('authflow.welcome_body'),
                        'account/new-domain.php', 'welcome');
                }
            } catch (Throwable $e) {
                // the mailbox must never break registration
            }
        } else {
            $key = (string)$result['error'];
            $errors[] = $key === 'val.register_daily_full' ? t($key, user_register_daily_limit()) : t($key);
        }
    }
}

page_header(t('account.register_heading'));

?>
<div class="auth-flow">
<?php if ($done): ?>
  <div class="msg ok"><strong><?= h(t('account.registered_title')) ?></strong></div>
  <?php if ($mailed): ?>
    <p><?= t('account.registered_body', h($values['email'])) ?></p>
  <?php else: ?>
    <p class="msg info"><?= h(t('account.verify_mail_failed')) ?></p>
  <?php endif; ?>
  <?php auth_flow_links([[url('account/login.php'), t('account.login_heading')], [url('account/login.php?resend=1'), t('account.verify_resend')]]); ?>
<?php else: ?>
  <p class="af-intro"><?= h(t('authflow.register_intro')) ?></p>
  <?= error_list($errors) ?>
  <form method="post" action="<?= h(url('account/register.php')) ?>">
    <?= csrf_field() ?>
    <fieldset>
      <legend><span aria-hidden="true">01</span> <?= h(t('authflow.account_details')) ?></legend>
      <label for="username"><?= h(t('account.username')) ?></label>
      <input type="text" id="username" name="username" value="<?= h($values['username']) ?>" maxlength="32"
             autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="username-help" required>
      <p class="hint" id="username-help"><?= t('account.username_hint') ?></p>
      <label for="email"><?= h(t('account.email')) ?></label>
      <input type="email" id="email" name="email" value="<?= h($values['email']) ?>" maxlength="190"
             autocomplete="email" aria-describedby="email-help" required>
      <p class="hint" id="email-help"><?= t('account.email_hint') ?></p>
      <?php if (invite_required()): ?>
        <label for="invite"><?= h(t('invite.code')) ?></label>
        <input type="text" id="invite" name="invite" maxlength="32" autocomplete="off" spellcheck="false"
               value="<?= h($values['invite']) ?>" aria-describedby="invite-help" required>
        <p class="hint" id="invite-help"><?= h(t('authflow.invite_help')) ?>
        <?php $inviteUrl = trim(setting('invite_github_url', ''));
              if (filter_var($inviteUrl, FILTER_VALIDATE_URL) && in_array(parse_url($inviteUrl, PHP_URL_SCHEME), ['https','http'], true)): ?>
            <a href="<?= h($inviteUrl) ?>" rel="nofollow noopener"><?= h(t('authflow.invite_request')) ?></a>
        <?php endif; ?></p>
      <?php endif; ?>
    </fieldset>
    <fieldset>
      <legend><span aria-hidden="true">02</span> <?= h(t('account.password')) ?></legend>
      <label for="password"><?= h(t('account.password')) ?></label>
      <input type="password" id="password" name="password" maxlength="200" autocomplete="new-password" aria-describedby="password-help" required>
      <p class="hint" id="password-help"><?= h(t('account.password_hint')) ?></p>
      <label for="password2"><?= h(t('account.password_repeat')) ?></label>
      <input type="password" id="password2" name="password2" maxlength="200" autocomplete="new-password" required>
    </fieldset>
    <div class="af-policy">
      <input type="checkbox" id="policy" name="policy" value="1"<?= isset($_POST['policy']) ? ' checked' : '' ?> required>
      <label for="policy"><?= t('request.policy_accept', '<a href="' . h(url('doc.php')) . '" target="_blank" rel="noopener">' . h(t('request.policy_link')) . '</a>') ?></label>
    </div>
    <div class="af-trap" aria-hidden="true">
      <label for="website"><?= h(t('authflow.leave_empty')) ?></label>
      <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
    </div>
    <p><input type="submit" class="af-primary" value="<?= h(t('account.register_submit')) ?>"></p>
  </form>
  <?php auth_flow_providers(true);
        auth_flow_links([[url('account/login.php'), t('account.have_account')], [url('status.php'), t('nav.status')]]); ?>
<?php endif; ?>
</div>
<?php page_footer(); ?>
