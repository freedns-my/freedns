<?php
declare(strict_types=1);

/**
 * freedns.my - sign in with Zerexa Domains, or link the Zerexa account to the signed-in one.
 *
 * One file does all the jobs, so there is only one URL to register at Zerexa:
 *
 *   GET  /account/zerexa-callback.php                  status: linked or not
 *   GET  /account/zerexa-callback.php?do=login         start the flow, then come back here
 *   GET  /account/zerexa-callback.php?do=link          the same, but bound to the signed-in account
 *   POST /account/zerexa-callback.php?do=unlink        drop the binding (CSRF protected)
 *   GET  /account/zerexa-callback.php?code=…&state=…   the callback Zerexa redirects to
 *
 * Redirect URI to register at Zerexa: https://freedns.my/account/zerexa-callback.php
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
user_provider_callback_headers();

/* The bootstrap normally loads inc/zerexa-login.php; this guard keeps the page usable if that require
 * has not been deployed yet and never changes behaviour once it is. */
if (!function_exists('zerexa_login_begin')) {
    require_once dirname(__DIR__) . '/inc/zerexa-login.php';
}

fd_start_session();

/*
 * Zerexa always sends the visitor back to the canonical English callback URL. Remember the language
 * the flow started in, so a Chinese visitor still gets the Chinese page, flash message and redirect.
 */
$savedZx   = $_SESSION[FD_ZEREXA_SESSION] ?? [];
$zxLang    = is_array($savedZx) ? (string)($savedZx['lang'] ?? '') : '';
$isCallback = isset($_GET['code']) || isset($_GET['state']) || isset($_GET['error']);
if ($isCallback && function_exists('lang') && lang() === 'en' && $zxLang !== ''
    && function_exists('fd_languages') && array_key_exists($zxLang, fd_languages())) {
    $GLOBALS['FD_FORCE_LANG'] = $zxLang;
}

$zh   = function_exists('lang') && is_zh();
$L    = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};
$user = current_user();
$do   = strtolower(trim((string)($_GET['do'] ?? '')));
$error = '';
$errorReason = '';

$savedReturn = is_array($savedZx) ? safe_relative_url((string)($savedZx['return'] ?? ''), '') : '';
$savedAfter  = is_array($savedZx) ? safe_relative_url((string)($savedZx['after'] ?? ''), '') : '';

/* A signed-in visitor who clicks the login button is really trying to link. */
if ($do === 'login' && $user !== null) {
    $do = 'link';
}

/* ------------------------------------------------------------------ actions */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();

    if ($do === 'unlink' && $user !== null) {
        $fresh = db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]) ?? $user;
        $block = function_exists('zerexa_login_unlink_block_reason')
            ? zerexa_login_unlink_block_reason($fresh)
            : 'unavailable';
        if ($block !== '') {
            flash(zerexa_login_unlink_block_text($block, $zh), 'error');
            redirect(url('account/zerexa-callback.php'));
        }
        zerexa_login_unbind((int)$user['id']);
        flash($L('The Zerexa account was unlinked.', '已解绑 Zerexa 账户。'), 'ok');
        redirect(url('account/zerexa-callback.php'));
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Start */
    if ($do === 'login' || $do === 'link') {
        if (!function_exists('zerexa_login_begin') || !zerexa_login_columns_ready()) {
            $error = $L(
                'Zerexa sign-in is not ready: import upgrade-zerexa.sql first.',
                'Zerexa 登录尚未就绪：请先导入 upgrade-zerexa.sql。'
            );
            $errorReason = 'columns_missing';
        } elseif (!zerexa_login_configured()) {
            $error = $L(
                'Zerexa sign-in is not configured yet: fill in the client id and client secret in the back office.',
                '还没配置好：请先在后台「Zerexa 登录」里填写 client_id 与 client_secret。'
            );
            $errorReason = 'not_configured';
        } elseif (!zerexa_login_enabled()) {
            $error = $L(
                'Zerexa sign-in is currently switched off in the back office.',
                'Zerexa 登录目前没有开启：请先在后台勾选启用。'
            );
            $errorReason = 'disabled';
        } elseif ($do === 'link' && $user === null) {
            $error = $L('Please sign in first, then link the Zerexa account.', '请先登录，再绑定 Zerexa 账户。');
            $errorReason = 'link_not_signed_in';
        } else {
            /* Link returns to Linked accounts; login keeps any pending after_user_login target. */
            $returnTo = $do === 'link' ? url('account/connections.php') : '';
            zerexa_login_begin($do, $do === 'link' && $user !== null ? (int)$user['id'] : null, $returnTo);
            exit;
        }
    }

    /* Callback */
    if (isset($_GET['code']) || isset($_GET['error'])) {
        $result = zerexa_login_callback();
        if (empty($result['ok'])) {
            $error = (string)($result['error'] ?? 'Unknown error.');
            $errorReason = 'callback';
            /* Token / userinfo failures are already written to the audit log by the library. */
            if (!str_starts_with($error, 'Could not get a token:') && !str_starts_with($error, 'Could not read the profile:')) {
                if (function_exists('log_action')) {
                    log_action('zerexa_login_failed', 'user', null, 'callback: ' . $error);
                }
            }
        } else {
            $identity = zerexa_login_identity((array)$result['profile'], (array)($result['raw'] ?? []));
            if (($result['mode'] ?? 'login') === 'link' && (int)($result['link'] ?? 0) > 0) {
                /* Linking an account that is already signed in. */
                $target = (int)$result['link'];
                if ($user === null || (int)$user['id'] !== $target) {
                    $error = $L(
                        'The signed-in session changed. Please sign in again and retry the link.',
                        '登录状态已经变了，请重新登录后再绑定 Zerexa。'
                    );
                    $errorReason = 'session_changed';
                    if (function_exists('log_action')) {
                        log_action('zerexa_login_failed', 'user', $target, 'link session changed');
                    }
                } else {
                    $bind = zerexa_login_bind($target, $identity);
                    if (!empty($bind['ok'])) {
                        flash($L('The Zerexa account is now linked.', 'Zerexa 账户已绑定 ✓'), 'ok');
                        redirect($savedReturn !== '' ? $savedReturn : url('account/connections.php'));
                    }
                    $error = (string)($bind['error'] ?? 'Unknown error.');
                    $errorReason = 'bind_failed';
                    if (function_exists('log_action')) {
                        log_action('zerexa_login_failed', 'user', $target, 'link failed: ' . $error);
                    }
                }
            } else {
                /* Signing in (or creating the local account). */
                $login = zerexa_login_login($identity);
                if (!empty($login['ok']) && !empty($login['user'])) {
                    zerexa_login_sign_in($login['user']);
                    if (!empty($login['created'])) {
                        flash($L('Account created from Zerexa and signed in.', '已用 Zerexa 创建账号并登录 ✓'), 'ok');
                    } else {
                        flash($L('Signed in with Zerexa.', '已用 Zerexa 登录 ✓'), 'ok');
                    }

                    $next = '';
                    if ($savedAfter !== '') {
                        $next = $savedAfter;
                        unset($_SESSION['after_user_login']);
                    } elseif ($savedReturn !== '') {
                        $next = $savedReturn;
                    } elseif (!empty($_SESSION['after_user_login'])) {
                        $next = safe_relative_url((string)$_SESSION['after_user_login'], '');
                        unset($_SESSION['after_user_login']);
                    }
                    if ($next === '') {
                        $next = url('account/index.php');
                    }
                    redirect($next);
                }
                $error = (string)($login['error'] ?? 'Unknown error.');
                $errorReason = (string)($login['reason'] ?? 'login_failed');
                /* Specific failure reasons are written to the audit log by zerexa_login_login(). */
            }
        }
    }
}

/* ------------------------------------------------------------------- status */

$fresh   = $user === null ? null : (db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]) ?? $user);
$boundId = $fresh === null ? '' : trim((string)($fresh['zerexa_id'] ?? ''));
$boundAt = $fresh === null ? '' : trim((string)($fresh['zerexa_linked_at'] ?? ''));
$boundTo = $fresh === null ? '' : trim((string)($fresh['zerexa_email'] ?? ''));
$unlinkBlock = $fresh === null || !function_exists('zerexa_login_unlink_block_reason')
    ? ''
    : zerexa_login_unlink_block_reason($fresh);

page_header($L('Sign in with Zerexa', '通过 Zerexa 登录'));
?>
<h1><?= h($L('Sign in with Zerexa', '通过 Zerexa 登录')) ?></h1>
<hr>

<?php if ($error !== ''): ?>
<p class="msg error"><?= h($error) ?></p>
<?php if (in_array($errorReason, ['not_configured', 'columns_missing', 'disabled', 'signup_disabled', 'email_unverified', 'email_missing', 'pending', 'target_suspended', 'registration_closed', 'maintenance'], true) && $user === null): ?>
<p><a class="btn" href="<?= h(url('account/login.php')) ?>"><?= h($L('Sign in with an existing account', '先用已有账号登录')) ?></a></p>
<?php endif; ?>
<?php endif; ?>

<?php if (!zerexa_login_columns_ready()): ?>
<p class="msg error"><?= h($L(
    'The database is missing the Zerexa columns: import upgrade-zerexa.sql first.',
    '数据库还缺列：请先导入 upgrade-zerexa.sql。'
)) ?></p>
<?php endif; ?>

<?php if (!zerexa_login_configured()): ?>
<p class="msg error"><?= h($L(
    'No credentials yet: set the Zerexa client id and client secret in the back office.',
    '还没填凭据：后台「Zerexa 登录」里填 client_id 与 client_secret。'
)) ?></p>
<p class="small"><?= h($L('The redirect URI must be:', '回调地址必须是：')) ?>
<code><?= h(zerexa_login_redirect_uri()) ?></code></p>
<?php elseif (!zerexa_login_enabled()): ?>
<p class="msg error"><?= h($L(
    'Zerexa sign-in is switched off in the back office.',
    'Zerexa 登录还没启用：请在后台「Zerexa 登录」里勾选开启。'
)) ?></p>
<?php endif; ?>

<?php if ($user === null): ?>
<h2><?= h($L('Sign in', '登录')) ?></h2>
<p><?= h($L(
    'Use your Zerexa Domains account to sign in here. The first sign-in creates a local account if the e-mail is new; an existing account with a verified e-mail of the same address is linked instead.',
    '用你的 Zerexa Domains 账户登录本站。第一次登录且邮箱尚未注册时会自动建号；如果邮箱已验证且本站已有同邮箱账号，会直接绑定到该账号。'
)) ?></p>
<?php if (zerexa_login_available()): ?>
<p><a class="btn" href="<?= h(url('account/zerexa-callback.php?do=login')) ?>"><?= h($L('Continue with Zerexa', '通过 Zerexa 登录')) ?></a></p>
<?php endif; ?>
<p class="small">
<a href="<?= h(url('account/login.php')) ?>"><?= h(t('account.login_heading')) ?></a> &middot;
<a href="<?= h(url('account/register.php')) ?>"><?= h(t('account.register_heading')) ?></a>
</p>
<?php else: ?>
<h2><?= h($L('Link status', '绑定状态')) ?></h2>
<table>
<tr><th><?= h($L('This account', '本账号')) ?></th><td><code><?= h((string)$fresh['username']) ?></code></td></tr>
<tr><th>Zerexa</th><td>
<?php if ($boundId !== ''): ?>
  <span class="ok"><?= h($L('linked', '已绑定')) ?></span>
  <?= $boundTo !== '' ? '<code>' . h($boundTo) . '</code>' : '' ?>
  <?= $boundAt !== '' ? '<span class="small">(' . h($boundAt) . ')</span>' : '' ?>
<?php else: ?>
  <span class="hint"><?= h($L('not linked', '未绑定')) ?></span>
<?php endif; ?>
</td></tr>
</table>

<p>
<?php if ($boundId === ''): ?>
  <?php if (zerexa_login_available() && function_exists('zerexa_login_columns_ready') && zerexa_login_columns_ready()): ?>
  <a class="btn" href="<?= h(url('account/zerexa-callback.php?do=link')) ?>"><?= h($L('Link a Zerexa account', '绑定 Zerexa 账户')) ?></a>
  <?php elseif (function_exists('zerexa_login_columns_ready') && zerexa_login_columns_ready()): ?>
  <span class="hint"><?= h(zerexa_login_enabled()
      ? $L('Zerexa sign-in is not configured.', 'Zerexa 登录尚未配置。')
      : $L('Zerexa sign-in is switched off in the back office.', 'Zerexa 登录还没启用：请在后台勾选开启。')) ?></span>
  <?php else: ?>
  <span class="hint"><?= h($L('Import upgrade-zerexa.sql to enable linking.', '导入 upgrade-zerexa.sql 后才能绑定。')) ?></span>
  <?php endif; ?>
<?php else: ?>
  <?php if ($unlinkBlock === 'no_password_no_other'): ?>
  <p class="small"><?= h(zerexa_login_unlink_block_text('no_password_no_other', $zh)) ?></p>
  <?php endif; ?>
  <form method="post" action="<?= h(url('account/zerexa-callback.php?do=unlink')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="submit" value="<?= h($L('Unlink', '解绑')) ?>">
  </form>
<?php endif; ?>
</p>
<p class="small">
<a href="<?= h(url('account/connections.php')) ?>"><?= h($L('Back to linked accounts', '返回关联账户')) ?></a>
&middot; <a href="<?= h(url('account/password.php')) ?>"><?= h($L('Password and linked accounts', '密码与关联账户')) ?></a>
</p>
<?php endif; ?>

<hr>
<p class="small"><?= h($L(
    'Only what Zerexa grants is read here: account id, e-mail address and display name. Never a password, and the access token is not stored.',
    '本站只读取 Zerexa 授权的资料：账号 id、邮箱与显示名；不会拿到密码，也不会保存访问令牌。'
)) ?></p>

<?php page_footer(); ?>
