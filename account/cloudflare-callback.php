<?php
declare(strict_types=1);

/**
 * freedns.my - sign in with Cloudflare, or link the Cloudflare account to the signed-in one.
 *
 * One file does all the jobs, so there is only one URL to register at Cloudflare:
 *
 *   GET  /account/cloudflare-callback.php                 status: linked or not
 *   GET  /account/cloudflare-callback.php?do=login        start the flow, then come back here
 *   GET  /account/cloudflare-callback.php?do=link         the same, but bound to the signed-in account
 *   POST /account/cloudflare-callback.php?do=unlink       drop the binding
 *   GET  /account/cloudflare-callback.php?code=…&state=…  the callback Cloudflare redirects to
 *
 * Redirect URI to register at Cloudflare: https://freedns.my/account/cloudflare-callback.php
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
user_provider_callback_headers();

fd_start_session();

/*
 * Cloudflare always sends the visitor back to the canonical English callback URL. Remember the language
 * the flow started in, so a Chinese visitor still gets the Chinese page and error messages. A visitor who
 * deliberately opens the /zh/ URL keeps Chinese even if they started in English.
 */
$savedCfl  = $_SESSION[CFL_SESSION] ?? [];
$cflLang   = is_array($savedCfl) ? (string)($savedCfl['lang'] ?? '') : '';
$cflReturn = is_array($savedCfl) ? (string)($savedCfl['return'] ?? '') : '';
$isCallback = isset($_GET['code']) || isset($_GET['state']) || isset($_GET['error']);
if ($isCallback && function_exists('lang') && lang() === 'en' && $cflLang !== ''
    && function_exists('fd_languages') && array_key_exists($cflLang, fd_languages())) {
    $GLOBALS['FD_FORCE_LANG'] = $cflLang;
}

$zh          = function_exists('lang') && is_zh();
$user        = current_user();
$do          = strtolower(trim((string)($_GET['do'] ?? '')));
$error       = '';
$errorReason = '';

/* A signed-in visitor who clicks the login button is really trying to link. */
if ($do === 'login' && $user !== null) {
    $do = 'link';
}

/* ------------------------------------------------------------------ actions */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    if ($do === 'unlink' && $user !== null) {
        cfl_unbind((int)$user['id']);
        flash($zh ? '已解绑 Cloudflare 账户。' : 'The Cloudflare account was unlinked.', 'ok');
        redirect(url('account/cloudflare-callback.php'));
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Start */
    if ($do === 'login' || $do === 'link') {
        if (!cfl_columns_ready() || !cfl_configured()) {
            $error = $zh
                ? '还没配置好：请先在后台填写 Cloudflare 的 Client ID / Client Secret，并导入 upgrade-cloudflare-oauth.sql。'
                : 'Not configured yet: fill in the Cloudflare Client ID / secret and import upgrade-cloudflare-oauth.sql first.';
        } elseif (!cfl_enabled()) {
            $error = $zh
                ? 'Cloudflare 登录目前没有开启：请先在后台勾选启用。'
                : 'Cloudflare sign-in is currently switched off in the back office.';
        } elseif ($do === 'link' && $user === null) {
            $error = $zh ? '请先登录，再绑定 Cloudflare 账户。' : 'Please sign in first, then link the Cloudflare account.';
        } else {
            $returnTo = $do === 'link' ? url('account/connections.php') : url('account/index.php');
            cfl_begin($do, $do === 'link' && $user !== null ? (int)$user['id'] : null, $returnTo);
            exit;
        }
    }

    /* Callback */
    if (isset($_GET['code']) || isset($_GET['error'])) {
        $result = cfl_callback();
        if (empty($result['ok'])) {
            $error = (string)($result['error'] ?? 'Unknown error.');
            log_action('cloudflare_failed', 'user', null, 'callback: ' . $error);
        } else {
            $identity = cfl_identity((array)$result['profile']);
            if (($result['mode'] ?? 'login') === 'link' && (int)($result['link'] ?? 0) > 0) {
                $target = (int)$result['link'];
                if ($user === null || (int)$user['id'] !== $target) {
                    $error = $zh
                        ? '登录状态已经变了，请重新登录后再绑定 Cloudflare。'
                        : 'The signed-in session changed. Please sign in again and retry the link.';
                } else {
                    $bind = cfl_bind($target, $identity);
                    if ($bind['ok']) {
                        flash($zh ? 'Cloudflare 账户已绑定 ✓' : 'The Cloudflare account is now linked.', 'ok');
                        redirect($cflReturn !== '' ? $cflReturn : url('account/cloudflare-callback.php'));
                    }
                    $error = $bind['error'];
                    log_action('cloudflare_link_failed', 'user', $target, $error);
                }
            } else {
                $login = cfl_login($identity);
                if (!empty($login['ok']) && $login['user'] !== null) {
                    cfl_sign_in($login['user']);
                    if (!empty($login['created'])) {
                        flash($zh ? '已用 Cloudflare 创建账号并登录 ✓' : 'Account created from Cloudflare and signed in.', 'ok');
                    } else {
                        flash($zh ? '已用 Cloudflare 登录 ✓' : 'Signed in with Cloudflare.', 'ok');
                    }
                    redirect(user_provider_login_return($cflReturn !== '' ? $cflReturn : url('account/index.php')));
                }
                $error = (string)($login['error'] ?? 'Unknown error.');
                $errorReason = (string)($login['reason'] ?? '');
                log_action('cloudflare_login_failed', 'user', null, $error);
            }
        }
    }
}

/* ------------------------------------------------------------------- status */

$fresh   = $user === null ? null : db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]);
$boundId = $fresh === null ? '' : trim((string)($fresh['cloudflare_id'] ?? ''));
$boundAt = $fresh === null ? '' : trim((string)($fresh['cloudflare_linked_at'] ?? ''));
$boundTo = $fresh === null ? '' : trim((string)($fresh['cloudflare_email'] ?? ''));

page_header($zh ? '通过 Cloudflare 登录' : 'Sign in with Cloudflare');
?>
<h1><?= h($zh ? '通过 Cloudflare 登录' : 'Sign in with Cloudflare') ?></h1>
<hr>

<?php if ($error !== ''): ?>
<p class="msg error"><?= h($error) ?></p>
<?php if (in_array($errorReason, ['email_exists', 'signup_disabled'], true)): ?>
<p><a class="btn" href="<?= h(url('account/login.php')) ?>"><?= h($zh ? '先用已有账号登录' : 'Sign in with the existing account') ?></a></p>
<p class="hint"><?= h($zh
    ? '登录后打开「关联账户」页面，就可以把 Cloudflare 绑定到现有账号；绑定后就能用 Cloudflare 一键登录。'
    : 'After signing in, open Linked accounts to link Cloudflare; from then on Cloudflare signs you in with one click.') ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if (!cfl_columns_ready()): ?>
<p class="msg error"><?= h($zh
    ? '数据库还缺列：请先导入 upgrade-cloudflare-oauth.sql。'
    : 'The database is missing the Cloudflare columns: import upgrade-cloudflare-oauth.sql first.') ?></p>
<?php endif; ?>

<?php if (!cfl_configured()): ?>
<p class="msg error"><?= h($zh
    ? '还没填凭据：后台「Cloudflare 登录」里填 Client ID 与 Client Secret。'
    : 'No credentials yet: set the Cloudflare Client ID and Client Secret in the back office.') ?></p>
<p class="small"><?= h($zh ? '回调地址必须是：' : 'The redirect URI must be:') ?>
<code><?= h(cfl_redirect_uri()) ?></code></p>
<?php elseif (!cfl_enabled()): ?>
<p class="msg error"><?= h($zh
    ? 'Cloudflare 登录还没启用：请在后台「Cloudflare 登录」里勾选开启。'
    : 'Cloudflare sign-in is switched off in the back office.') ?></p>
<?php endif; ?>

<?php if ($user === null): ?>
<h2><?= h($zh ? '登录' : 'Sign in') ?></h2>
<p><?= h($zh
    ? '用你的 Cloudflare 账户登录本站。第一次登录且邮箱尚未注册时会自动建号；如果邮箱已经有本站账号，请先用原方式登录，再到「关联账户」里绑定 Cloudflare（不会仅凭邮箱自动绑定）。'
    : 'Use your Cloudflare account to sign in here. The first sign-in creates a local account if the e-mail is new; if the e-mail already has an account here, sign in the usual way first and link Cloudflare under Linked accounts (it is never linked automatically by e-mail).') ?></p>
<?php if (cfl_available()): ?>
<p><a class="btn" href="<?= h(url('account/cloudflare-callback.php?do=login')) ?>"><?= h($zh ? '用 Cloudflare 登录' : 'Sign in with Cloudflare') ?></a></p>
<?php endif; ?>
<p class="small">
<a href="<?= h(url('account/login.php')) ?>"><?= h(t('account.login_heading')) ?></a> &middot;
<a href="<?= h(url('account/register.php')) ?>"><?= h(t('account.register_heading')) ?></a>
</p>
<?php else: ?>
<h2><?= h($zh ? '绑定状态' : 'Link status') ?></h2>
<table>
<tr><th><?= h($zh ? '本账号' : 'This account') ?></th><td><code><?= h((string)$fresh['username']) ?></code></td></tr>
<tr><th>Cloudflare</th><td>
<?php if ($boundId !== ''): ?>
  <span class="ok"><?= h($zh ? '已绑定' : 'linked') ?></span>
  <?= $boundTo !== '' ? '<code>' . h($boundTo) . '</code>' : '' ?>
  <?= $boundAt !== '' ? '<span class="small">(' . h($boundAt) . ')</span>' : '' ?>
<?php else: ?>
  <span class="hint"><?= h($zh ? '未绑定' : 'not linked') ?></span>
<?php endif; ?>
</td></tr>
</table>

<p>
<?php if ($boundId === ''): ?>
  <a class="btn" href="<?= h(url('account/cloudflare-callback.php?do=link')) ?>"><?= h($zh ? '绑定 Cloudflare 账户' : 'Link a Cloudflare account') ?></a>
<?php else: ?>
  <form method="post" action="<?= h(url('account/cloudflare-callback.php?do=unlink')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="submit" value="<?= h($zh ? '解绑' : 'Unlink') ?>">
  </form>
<?php endif; ?>
</p>
<p class="small"><a href="<?= h(url('account/connections.php')) ?>"><?= h($zh ? '返回关联账户' : 'Back to linked accounts') ?></a></p>
<?php endif; ?>

<hr>
<p class="small"><?= h($zh
    ? '本站只读取 Cloudflare 账户的账号 id、邮箱和姓名，用来登录或绑定；不会拿到密码，也不会访问你的域名或账户设置。'
    : 'Only the Cloudflare account id, e-mail and name are read for sign-in or linking; never a password, and no access to your zones or account settings.') ?></p>

<?php page_footer(); ?>
