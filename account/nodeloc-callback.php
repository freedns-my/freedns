<?php
declare(strict_types=1);

/**
 * freedns.my - sign in with NodeLoc (OpenID Connect), or link the NodeLoc account to the signed-in one.
 *
 * One file does all the jobs, so there is only one URL to register at NodeLoc:
 *
 *   GET  /account/nodeloc.php                 status: linked or not
 *   GET  /account/nodeloc.php?do=login        start the flow, then come back here
 *   GET  /account/nodeloc.php?do=link         the same, but bound to the signed-in account
 *   POST /account/nodeloc.php?do=unlink       drop the binding
 *   GET  /account/nodeloc.php?code=…&state=…  the callback NodeLoc redirects to
 *
 * Redirect URI to register at NodeLoc: https://freedns.my/account/nodeloc-callback.php
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
user_provider_callback_headers();

fd_start_session();

$zh     = function_exists('lang') && is_zh();
$user   = current_user();
$do     = strtolower(trim((string)($_GET['do'] ?? '')));
$notice = '';
$error  = '';

/* ------------------------------------------------------------------ actions */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    if ($do === 'unlink' && $user !== null) {
        nodeloc_unbind((int)$user['id']);
        flash($zh ? '已解绑 NodeLoc 账户。' : 'The NodeLoc account was unlinked.', 'ok');
        redirect(url('account/nodeloc-callback.php'));
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Start */
    if ($do === 'login' || $do === 'link') {
        if (!nodeloc_columns_ready() || !nodeloc_configured()) {
            $error = $zh
                ? '还没配置好：请先在后台填写 NodeLoc 的 client_id / client_secret，并导入 upgrade-nodeloc.sql。'
                : 'Not configured yet: fill in the NodeLoc client_id / client_secret and import upgrade-nodeloc.sql first.';
        } elseif ($do === 'link' && $user === null) {
            $error = $zh ? '请先登录，再绑定 NodeLoc 账户。' : 'Please sign in first, then link the NodeLoc account.';
        } else {
            nodeloc_begin($do, $do === 'link' && $user !== null ? (int)$user['id'] : null);
            exit;
        }
    }

    /* Callback */
    if (isset($_GET['code']) || isset($_GET['error'])) {
        $result = nodeloc_callback();
        if (empty($result['ok'])) {
            $error = (string)($result['error'] ?? 'Unknown error.');
        } else {
            $identity = nodeloc_identity((array)$result['profile']);
            if (($result['mode'] ?? 'login') === 'link' && (int)($result['link'] ?? 0) > 0) {
                $bind = nodeloc_bind((int)$result['link'], $identity);
                if ($bind['ok']) {
                    if (!empty($identity['email'])) {
                        db_query('UPDATE users SET nodeloc_email = ? WHERE id = ?', [$identity['email'], (int)$result['link']]);
                    }
                    flash($zh ? 'NodeLoc 账户已绑定 ✓' : 'The NodeLoc account is now linked.', 'ok');
                    redirect(url('account/nodeloc-callback.php'));
                }
                $error = $bind['error'];
            } else {
                $login = nodeloc_login($identity);
                if (!empty($login['ok']) && $login['user'] !== null) {
                    nodeloc_sign_in($login['user']);
                    if (!empty($login['created'])) {
                        flash($zh ? '已用 NodeLoc 创建账号并登录 ✓' : 'Account created from NodeLoc and signed in.', 'ok');
                    } else {
                        flash($zh ? '已用 NodeLoc 登录 ✓' : 'Signed in with NodeLoc.', 'ok');
                    }
                    redirect(user_provider_login_return(url('account/index.php')));
                }
                $error = (string)($login['error'] ?? 'Unknown error.');
            }
        }
    }
}

/* ------------------------------------------------------------------- status */

$fresh   = $user === null ? null : db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]);
$boundId = $fresh === null ? '' : trim((string)($fresh['nodeloc_id'] ?? ''));
$boundAt = $fresh === null ? '' : trim((string)($fresh['nodeloc_linked_at'] ?? ''));
$boundTo = $fresh === null ? '' : trim((string)($fresh['nodeloc_email'] ?? ''));

page_header($zh ? '通过 NodeLoc 登录' : 'Sign in with NodeLoc');
?>
<h1><?= h($zh ? '通过 NodeLoc 登录' : 'Sign in with NodeLoc') ?></h1>
<hr>

<?php if ($error !== ''): ?>
<p class="msg error"><?= h($error) ?></p>
<?php endif; ?>

<?php if (!nodeloc_columns_ready()): ?>
<p class="msg error"><?= h($zh
    ? '数据库还缺列：请先导入 upgrade-nodeloc.sql。'
    : 'The database is missing the NodeLoc columns: import upgrade-nodeloc.sql first.') ?></p>
<?php endif; ?>

<?php if (!nodeloc_configured()): ?>
<p class="msg error"><?= h($zh
    ? '还没填凭据：后台「NodeLoc 登录」里填 client_id 与 client_secret。'
    : 'No credentials yet: set the NodeLoc client_id and client_secret in the back office.') ?></p>
<p class="small"><?= h($zh ? '回调地址必须是：' : 'The redirect URI must be:') ?>
<code><?= h(nodeloc_redirect_uri()) ?></code></p>
<?php endif; ?>

<?php if ($user === null): ?>
<h2><?= h($zh ? '登录' : 'Sign in') ?></h2>
<p><?= h($zh
    ? '用你的 NodeLoc 账户登录本站，第一次登录会自动建一个本地账号，之后可以绑定 / 解绑。'
    : 'Use your NodeLoc account to sign in here. The first sign-in creates a local account.') ?></p>
<p><a class="btn" href="<?= h(url('account/nodeloc.php?do=login')) ?>"><?= h($zh ? '用 NodeLoc 登录' : 'Sign in with NodeLoc') ?></a></p>
<p class="small">
<a href="<?= h(url('account/login.php')) ?>"><?= h(t('account.login_heading')) ?></a> &middot;
<a href="<?= h(url('account/register.php')) ?>"><?= h(t('account.register_heading')) ?></a>
</p>
<?php else: ?>
<h2><?= h($zh ? '绑定状态' : 'Link status') ?></h2>
<table>
<tr><th><?= h($zh ? '本账号' : 'This account') ?></th><td><code><?= h((string)$fresh['username']) ?></code></td></tr>
<tr><th>NodeLoc</th><td>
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
  <a class="btn" href="<?= h(url('account/nodeloc.php?do=link')) ?>"><?= h($zh ? '绑定 NodeLoc 账户' : 'Link a NodeLoc account') ?></a>
<?php else: ?>
  <form method="post" action="<?= h(url('account/nodeloc.php?do=unlink')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="submit" value="<?= h($zh ? '解绑' : 'Unlink') ?>">
  </form>
<?php endif; ?>
</p>
<?php endif; ?>

<hr>
<p class="small"><?= h($zh
    ? '本站只会拿到 NodeLoc 授权的资料：账号 id、用户名、邮箱、等级；不会拿到密码。'
    : 'Only what NodeLoc grants is read here: account id, user name, e-mail and tier. Never a password.') ?></p>

<?php page_footer(); ?>
