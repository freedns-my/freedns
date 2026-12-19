<?php
declare(strict_types=1);

/**
 * freedns.my - console sign-in.
 *
 * The form itself is the e-mail + password pair. Below it the vc interface shows the alternate ways in
 * as compact provider buttons (GitHub, FreeDNS) with one short note, instead of the long explanatory
 * paragraphs the older interfaces print. Those older interfaces keep their original blocks untouched.
 *
 * The old "request code + e-mail" channel needs no account and keeps working; it is linked at the
 * bottom of the card.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

/* The bootstrap normally loads inc/zerexa-login.php; this guard keeps the button working during a
 * staggered deploy and never changes behaviour once that require is in place. */
if (!function_exists('zerexa_login_available')) {
    require_once dirname(__DIR__) . '/inc/zerexa-login.php';
}

fd_start_session();

$merchantHost = function_exists('fd_merchant_host') && fd_merchant_host();

if (current_user() !== null) {
    if ($merchantHost) {
        $fdCu = current_user();
        if (function_exists('user_is_merchant') && user_is_merchant($fdCu)) {
            redirect(url('account/index.php'));
        }
        // Strict isolation: a normal freedns.my session never opens the merchant console.
        user_logout();
        redirect(url('account/login.php?notmerchant=1'));
    }
    if (function_exists('user_is_merchant') && user_is_merchant(current_user())) {
        redirect(fd_merchant_url('account/login.php?merchant=1'));
    }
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
        $user  = $email === '' ? null : user_by_login($email);
        if ($user !== null && (string)$user['status'] === 'pending' && user_verify_send($user)) {
            flash(t('account.resend_done', h((string)$user['email'])), 'ok');
        } else {
            flash(t('account.resend_failed'), 'error');
        }
        redirect(url('account/login.php'));
    }

    $login    = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($login === '' || $password === '') {
        $errors[] = t('val.user_credentials');
    } else {
        $result = user_login($login, $password);
        if (!empty($result['ok'])) {
            $fdLogged = current_user();
            if ($merchantHost) {
                if ($fdLogged === null || !function_exists('user_is_merchant') || !user_is_merchant($fdLogged)) {
                    user_logout();
                    $errors[] = (function_exists('is_zh') && is_zh())
                        ? '这个账号不是商户账号，不能登录商户中心。普通账号请从 freedns.my 登录。'
                        : 'That account is not a merchant account. Ordinary accounts sign in at freedns.my.';
                } else {
                    $target = safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), url('account/index.php'));
                    unset($_SESSION['after_user_login']);
                    flash(t('account.welcome_back'), 'ok');
                    redirect($target);
                }
            } elseif ($fdLogged !== null && function_exists('user_is_merchant') && user_is_merchant($fdLogged)) {
                /* An OAuth consent flow started on the main site needs the merchant's main-site session to
                 * finish; the console itself still sends merchants to dash.freedns.my through require_user(). */
                $oauthReturn = safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), '');
                if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2,4})?/)?oauth/authorize\.php(?:\?|$)#', $oauthReturn) === 1) {
                    unset($_SESSION['after_user_login']);
                    flash(t('account.welcome_back'), 'ok');
                    redirect($oauthReturn);
                }
                // Merchants belong on dash.freedns.my; the two consoles keep separate host-only sessions.
                user_logout();
                redirect(fd_merchant_url('account/login.php?merchant=1'));
            } else {
                $target = safe_relative_url((string)($_SESSION['after_user_login'] ?? ''), url('account/index.php'));
                unset($_SESSION['after_user_login']);
                flash(t('account.welcome_back'), 'ok');
                redirect($target);
            }
        }

        $errors[] = t((string)$result['error']);
        if ((string)$result['error'] === 'val.user_pending') {
            $resendFor = (string)($result['user']['email'] ?? '');
        }
    }
}

/* ---- merchant sign-in (dash.freedns.my): a standalone card, no registration and no normal sign-up links ---- */
if ($merchantHost) {
    $zh = function_exists('is_zh') && is_zh();
    $merchantNotice = '';
    if (isset($_GET['merchant'])) {
        $merchantNotice = $zh
            ? '商户账号请在这里登录。普通账号请从 freedns.my 登录。'
            : 'Merchant accounts sign in here. Ordinary accounts sign in at freedns.my.';
    } elseif (isset($_GET['notmerchant'])) {
        $merchantNotice = $zh
            ? '当前登录的是普通账号，已退出；这个入口只接受商户账号。'
            : 'That account is not a merchant account and has been signed out; this console is for merchants only.';
    } elseif (isset($_GET['no_register'])) {
        $merchantNotice = $zh
            ? '商户账号由管理员创建，不支持自助注册。'
            : 'Merchant accounts are created by the operator; self-registration is not available.';
    }
    page_header($zh ? '商户登录' : 'Merchant sign in');
    ?>
<p class="auth-sub"><?= h($zh
    ? '登录 freedns.my 商户中心，管理域名、解析、API 密钥与开放平台应用。'
    : 'Sign in to the freedns.my merchant console to manage domains, DNS, API tokens and open-platform applications.') ?></p>

<div class="auth-merchant-callout">
  <span><?= h($zh ? '只接受管理员开通的商户账号；普通用户请前往主站登录。' : 'Merchant accounts created by the operator only. Ordinary users sign in on the main site.') ?></span>
  <a class="btn btn-outline btn-sm" href="<?= h(fd_main_site_url('account/login.php')) ?>"><?= h($zh ? '普通用户登录' : 'Normal sign-in') ?></a>
</div>

<?php if ($merchantNotice !== ''): ?><div class="msg info"><?= h($merchantNotice) ?></div><?php endif; ?>
<?= error_list($errors) ?>

<form method="post" action="<?= h(url('account/login.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="login">

<label for="login"><?= h($zh ? '商户用户名或邮箱' : 'Merchant user name or e-mail') ?></label>
<input type="text" id="login" name="login" value="<?= h($login) ?>" maxlength="190" autocomplete="username" required>

<label for="password"><?= h($zh ? '密码' : 'Password') ?></label>
<input type="password" id="password" name="password" maxlength="200" autocomplete="current-password" required>

<p><input type="submit" class="btn btn-primary btn-block" value="<?= h($zh ? '进入商户中心' : 'Enter merchant console') ?>"></p>
</form>

<p class="auth-links">
  <a href="<?= h(url('account/forgot.php')) ?>"><?= h($zh ? '忘记密码' : 'Forgot password') ?></a>
  <span>·</span>
  <a href="<?= h(fd_main_site_url()) ?>"><?= h($zh ? '返回 freedns.my 主站' : 'Back to freedns.my') ?></a>
</p>
<?php
    page_footer();
    exit;
}

$zh       = function_exists('is_zh') && is_zh();
$vcSkin   = function_exists('theme_active') && theme_active() === 'vc';

/* Which alternate ways in are configured right now. */
$hasGithub = github_available();
$hasVcci   = vcci_configured() && vcci_columns_ready();
$hasNodeloc = nodeloc_configured() && nodeloc_columns_ready();
$hasCloudflare = cfl_available();
$hasZerexa = function_exists('zerexa_login_available') && zerexa_login_available();

page_header(t('account.login_heading'));
?>
<p class="auth-sub"><?= h(t('account.login_intro')) ?></p>

<?php if (function_exists('fd_merchant_url') && !$merchantHost): ?>
<div class="auth-merchant-callout">
  <span><?= h($zh ? '商户账号请从商户中心登录；商户账号由管理员开通，不支持自助注册。' : 'Merchant accounts sign in at dash.freedns.my. Merchant accounts are created by the operator; self-registration is not available.') ?></span>
  <a class="btn btn-outline btn-sm" href="<?= h(fd_merchant_url()) ?>"><?= h($zh ? '商户登录' : 'Merchant sign-in') ?> &rarr;</a>
</div>
<?php endif; ?>

<?= error_list($errors) ?>

<?php if (!users_table_ready()): ?>
<div class="msg error"><?= h(t('val.user_no_table')) ?></div>
<?php endif; ?>

<?php if ($showResend): ?>
<div class="auth-resend">
  <strong><?= h($zh ? '重新发送验证邮件' : 'Send the verification mail again') ?></strong>
  <p><?= h($zh
      ? '填写注册时使用的邮箱地址，我们会重新发一封验证邮件。'
      : 'Enter the address you registered with and we will send the verification mail again.') ?></p>
  <form method="post" action="<?= h(url('account/login.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <input type="email" name="email" maxlength="190" required
           placeholder="<?= h($zh ? '你的邮箱地址' : 'your e-mail address') ?>">
    <p><input type="submit" class="btn btn-primary btn-block" value="<?= h($zh ? '重新发送' : 'Send it again') ?>"></p>
  </form>
</div>
<?php endif; ?>

<?php if ($resendFor !== null): ?>
<div class="msg info">
  <p><?= t('account.pending_notice', h($resendFor)) ?></p>
  <form method="post" action="<?= h(url('account/login.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <input type="hidden" name="email" value="<?= h($resendFor) ?>">
    <p><input type="submit" value="<?= h(t('account.resend_submit')) ?>"></p>
  </form>
</div>
<?php endif; ?>

<form method="post" action="<?= h(url('account/login.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="login">

<label for="login"><?= h(t('account.login_id')) ?></label>
<input type="text" id="login" name="login" value="<?= h($login) ?>" maxlength="190" autocomplete="username" required>
<p class="hint"><?= h(t('account.login_id_hint')) ?></p>

<label for="password"><?= h(t('account.password')) ?></label>
<input type="password" id="password" name="password" maxlength="200" autocomplete="current-password" required>

<p><input type="submit" class="btn btn-primary btn-block" value="<?= h(t('account.login_submit')) ?>"></p>
</form>

<?php if ($vcSkin): ?>
  <?php if ($hasGithub || $hasNodeloc || $hasVcci || $hasCloudflare || $hasZerexa): ?>
  <div class="auth-sep"><span><?= h($zh ? '或' : 'or') ?></span></div>
  <div class="auth-providers">
    <?php if ($hasGithub): ?>
    <a class="btn-oauth" href="<?= h(url('account/github.php')) ?>">
      <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .5C5.65.5.5 5.65.5 12c0 5.08 3.29 9.39 7.86 10.91.58.11.79-.25.79-.56 0-.28-.01-1.02-.02-2-3.2.7-3.88-1.54-3.88-1.54-.52-1.33-1.28-1.68-1.28-1.68-1.04-.71.08-.7.08-.7 1.15.08 1.76 1.18 1.76 1.18 1.02 1.75 2.68 1.25 3.33.96.1-.74.4-1.25.73-1.54-2.55-.29-5.23-1.28-5.23-5.7 0-1.26.45-2.29 1.18-3.1-.12-.29-.51-1.46.11-3.05 0 0 .96-.31 3.15 1.18a10.9 10.9 0 0 1 2.87-.39c.97 0 1.96.13 2.87.39 2.19-1.49 3.15-1.18 3.15-1.18.62 1.59.23 2.76.11 3.05.74.81 1.18 1.84 1.18 3.1 0 4.43-2.69 5.41-5.25 5.69.41.35.78 1.05.78 2.12 0 1.53-.01 2.76-.01 3.14 0 .31.21.67.8.56A11.5 11.5 0 0 0 23.5 12C23.5 5.65 18.35.5 12 .5Z"/></svg>
      <span><?= h($zh ? '使用 GitHub 继续' : 'Continue with GitHub') ?></span>
    </a>
    <?php endif; ?>
    <?php if ($hasNodeloc): ?>
    <a class="btn-oauth" href="<?= h(url('account/nodeloc.php?do=login')) ?>">
      <img class="oauth-logo oauth-logo--square" src="<?= h(app_base_url() . '/assets/logo-nodeloc.png') ?>" alt="" width="28" height="28" decoding="async">
      <span><?= h($zh ? '使用 NodeLoc 继续' : 'Continue with NodeLoc') ?></span>
    </a>
    <?php endif; ?>
    <?php if ($hasVcci): ?>
    <a class="btn-oauth" href="<?= h(url('account/vcci-callback.php?do=login')) ?>">
      <img class="oauth-logo" src="<?= h(app_base_url() . '/assets/logo-vc-nic.svg') ?>" alt="" width="28" height="28" decoding="async">
      <span><?= h($zh ? '使用 VC.CI NIC 登录' : 'Login with VC.CI NIC') ?></span>
    </a>
    <?php endif; ?>
    <?php if ($hasCloudflare): ?>
    <a class="btn-oauth" href="<?= h(url('account/cloudflare-callback.php?do=login')) ?>">
      <img class="oauth-logo" src="<?= h(app_base_url() . '/assets/logo-cloudflare.svg') ?>" alt="" width="28" height="28" decoding="async">
      <span><?= h($zh ? '使用 Cloudflare 继续' : 'Continue with Cloudflare') ?></span>
    </a>
    <?php endif; ?>
    <?php if ($hasZerexa): ?>
    <a class="btn-oauth" href="<?= h(url('account/zerexa-callback.php?do=login')) ?>">
      <img class="oauth-logo" src="<?= h(app_base_url() . '/assets/logo-zerexa.svg') ?>" alt="" width="28" height="28" decoding="async">
      <span><?= h($zh ? '通过 Zerexa 登录' : 'Continue with Zerexa') ?></span>
    </a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="auth-note">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.4 8.2-8 9-4.6-.8-8-4-8-9V6z"/><path d="m9 12 2 2 4-4"/></svg>
    <p><?= h($zh ? '请使用注册时填写的邮箱登录；如果刚注册，请先' : 'Sign in with the e-mail you registered. If you just signed up, ')
      ?><a href="<?= h(url('account/login.php?resend=1')) ?>"><?= h($zh ? '确认邮箱地址' : 'confirm your address') ?></a><?= h($zh ? '。' : ' first.') ?></p>
  </div>

  <p class="auth-links">
    <a href="<?= h(url('account/register.php')) ?>"><?= h(t('account.no_account')) ?></a>
    <span>·</span>
    <a href="<?= h(url('account/forgot.php')) ?>"><?= h(t('account.forgot_link')) ?></a>
    <span>·</span>
    <a href="<?= h(url('manage.php')) ?>"><?= h($zh ? '申请编号通道' : 'Request-code channel') ?></a>
    <span>·</span>
    <a href="<?= h(fd_merchant_url()) ?>"><?= h($zh ? '商户登录' : 'Merchant sign-in') ?></a>
  </p>
<?php else: ?>
  <?php if ($hasGithub): ?>
  <h3><?= h(t('account.github_heading')) ?></h3>
  <p><?= h(t('account.github_login_hint')) ?></p>
  <p>
    <a href="<?= h(url('account/github.php')) ?>"><?= h(t('account.github_signin')) ?></a>
    <?php if (setting_bool('github_allow_signup', true)): ?>
    &middot; <?= h(t('account.github_or')) ?>
    <a href="<?= h(url('account/github.php')) ?>"><?= h(t('account.github_signup')) ?></a>
    <?php endif; ?>
  </p>
  <?php endif; ?>

  <p>
  <?php if ($hasVcci): ?>
  <h3><?= h($zh ? '用 vc.ci 登录' : 'Sign in with vc.ci') ?></h3>
  <p><?= h($zh
      ? '如果你有 vc.ci 账户，可以直接用它登录本站；第一次登录会自动建号，之后可在控制台绑定或解绑。'
      : 'If you have a vc.ci account you can sign in with it. The first sign-in creates a local account.') ?></p>
  <p><a href="<?= h(url('account/vcci-callback.php?do=login')) ?>"><?= h($zh ? '用 vc.ci 登录' : 'Sign in with vc.ci') ?></a></p>
  <?php endif; ?>

  <?php if ($hasNodeloc): ?>
  <p>
  <h3><?= h($zh ? '用 NodeLoc 登录' : 'Sign in with NodeLoc') ?></h3>
  <p><?= h($zh
      ? '如果你有 NodeLoc 账户，可以直接用它登录本站；第一次登录会自动建号，之后可在控制台解绑。'
      : 'If you have a NodeLoc account you can sign in with it. The first sign-in creates a local account.') ?></p>
  <p><a href="<?= h(url('account/nodeloc.php?do=login')) ?>"><?= h($zh ? '用 NodeLoc 登录' : 'Sign in with NodeLoc') ?></a></p>
  <?php endif; ?>

  <?php if ($hasCloudflare): ?>
  <p>
  <h3><?= h($zh ? '用 Cloudflare 登录' : 'Sign in with Cloudflare') ?></h3>
  <p><?= h($zh
      ? '如果你有 Cloudflare 账户，可以直接用它登录本站；第一次登录会自动建号（邮箱已注册时请先登录再绑定）。'
      : 'If you have a Cloudflare account you can sign in with it. The first sign-in creates a local account (if the e-mail is already registered, sign in first and link it).') ?></p>
  <p><a href="<?= h(url('account/cloudflare-callback.php?do=login')) ?>"><?= h($zh ? '用 Cloudflare 登录' : 'Sign in with Cloudflare') ?></a></p>
  </p>
  <?php endif; ?>

  <?php if ($hasZerexa): ?>
  <p>
  <h3><?= h($zh ? '通过 Zerexa 登录' : 'Continue with Zerexa') ?></h3>
  <p><?= h($zh
      ? '如果你有 Zerexa Domains 账户，可以直接用它登录本站；第一次登录会自动建号，邮箱已验证且本站已有同邮箱账号时会直接绑定，之后可在控制台绑定或解绑。'
      : 'If you have a Zerexa Domains account you can sign in with it. The first sign-in creates a local account; a verified e-mail that already has an account here is linked instead, and you can link or unlink it later in the console.') ?></p>
  <p><a href="<?= h(url('account/zerexa-callback.php?do=login')) ?>"><?= h($zh ? '通过 Zerexa 登录' : 'Continue with Zerexa') ?></a></p>
  </p>
  <?php endif; ?>

  <a href="<?= h(url('account/register.php')) ?>"><?= h(t('account.no_account')) ?></a> &middot;
  <a href="<?= h(url('account/forgot.php')) ?>"><?= h(t('account.forgot_link')) ?></a>
  &middot; <a href="<?= h(fd_merchant_url()) ?>"><?= h($zh ? '商户登录' : 'Merchant sign-in') ?></a>
  </p>

  <h3><?= h(t('account.old_channel_heading')) ?></h3>
  <p><?= t('account.old_channel_text',
      '<a href="' . h(url('status.php')) . '">' . h(t('nav.status')) . '</a>',
      '<a href="' . h(url('manage.php')) . '">' . h(t('nav.manage')) . '</a>') ?></p>
<?php endif; ?>
<?php
page_footer();
