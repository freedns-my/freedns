<?php
declare(strict_types=1);

/**
 * freedns.my - console: the outside accounts that can sign in here.
 *
 * The outside providers, one page: GitHub, NodeLoc, Cloudflare and Zerexa. Each shows whether it is linked
 * and offers the one action that makes sense - link it, or unlink it. Linking is a normal OAuth round trip
 * back to this page.
 *
 * GitHub requires an account that is at least github_min_age_years() old (1 by default); the check runs in
 * the GitHub callback, so a fresh account is refused there with a plain message.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

/* The bootstrap normally loads inc/zerexa-login.php; this guard keeps the Zerexa block working during
 * a staggered deploy and never changes behaviour once that require is in place. */
if (!function_exists('zerexa_login_unlink_block_reason')) {
    require_once dirname(__DIR__) . '/inc/zerexa-login.php';
}

fd_start_session();

$user = require_user();
$zh   = function_exists('lang') && is_zh();
$L    = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors  = [];
$fresh   = $user;
$flashOk = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $which = strtolower(trim((string)($_POST['unlink'] ?? '')));

    if ($which === 'github') {
        $login = (string)($fresh['github_login'] ?? '');
        github_unlink_user((int)$fresh['id'], $login);
        flash($L('The GitHub account was unlinked.', '已解绑 GitHub 账户。'), 'ok');
        redirect('connections.php');
    }
    if ($which === 'nodeloc') {
        nodeloc_unbind((int)$fresh['id']);
        flash($L('The NodeLoc account was unlinked.', '已解绑 NodeLoc 账户。'), 'ok');
        redirect('connections.php');
    }
    if ($which === 'cloudflare') {
        cfl_unbind((int)$fresh['id']);
        flash($L('The Cloudflare account was unlinked.', '已解绑 Cloudflare 账户。'), 'ok');
        redirect('connections.php');
    }
    if ($which === 'zerexa') {
        $block = function_exists('zerexa_login_unlink_block_reason')
            ? zerexa_login_unlink_block_reason($fresh)
            : 'unavailable';
        if ($block !== '') {
            $message = function_exists('zerexa_login_unlink_block_text')
                ? zerexa_login_unlink_block_text($block, $zh)
                : $L('Zerexa sign-in is not ready: import upgrade-zerexa.sql first.', 'Zerexa 登录尚未就绪：请先导入 upgrade-zerexa.sql。');
            flash($message, 'error');
            redirect('connections.php');
        }
        zerexa_login_unbind((int)$fresh['id']);
        flash($L('The Zerexa account was unlinked.', '已解绑 Zerexa 账户。'), 'ok');
        redirect('connections.php');
    }
}

$fresh = db_one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]) ?? $user;

$githubOn   = trim((string)($fresh['github_id'] ?? '')) !== '';
$githubName = trim((string)($fresh['github_login'] ?? ''));
$githubAt   = trim((string)($fresh['github_linked_at'] ?? ''));
$nodelocOn  = trim((string)($fresh['nodeloc_id'] ?? '')) !== '';
$nodelocMail = trim((string)($fresh['nodeloc_email'] ?? ''));
$nodelocAt  = trim((string)($fresh['nodeloc_linked_at'] ?? ''));
$cloudflareOn   = trim((string)($fresh['cloudflare_id'] ?? '')) !== '';
$cloudflareMail = trim((string)($fresh['cloudflare_email'] ?? ''));
$cloudflareAt   = trim((string)($fresh['cloudflare_linked_at'] ?? ''));
$zerexaOn   = trim((string)($fresh['zerexa_id'] ?? '')) !== '';
$zerexaMail = trim((string)($fresh['zerexa_email'] ?? ''));
$zerexaAt   = trim((string)($fresh['zerexa_linked_at'] ?? ''));
$zerexaBlock = ($zerexaOn && function_exists('zerexa_login_unlink_block_reason'))
    ? zerexa_login_unlink_block_reason($fresh)
    : '';

$hasPassword = user_has_password($fresh);

page_header($L('Linked accounts', '关联账户'));
?>
<h1><?= h($L('Linked accounts', '关联账户')) ?></h1>

<p class="small">
  <?= h($L(
      'A linked account signs in here with one click, so the password is only one of the ways in. '
      . 'Unlinking never deletes anything: the local account and its names stay as they are.',
      '绑定后可以一键登录，密码只是其中一种方式。解绑不会删除任何东西：本站账号和名下的域名都保持不变。'
  )) ?>
</p>

<?= error_list($errors) ?>

<h2>GitHub</h2>
<table>
  <tr>
    <th><?= h($L('State', '状态')) ?></th>
    <td>
      <?php if ($githubOn): ?>
        <span class="ok"><?= h($L('linked', '已绑定')) ?></span>
        <?= $githubName !== '' ? '<code>' . h($githubName) . '</code>' : '' ?>
        <?= $githubAt !== '' ? '<span class="small">(' . h($githubAt) . ')</span>' : '' ?>
      <?php else: ?>
        <span class="hint"><?= h($L('not linked', '未绑定')) ?></span>
      <?php endif; ?>
    </td>
  </tr>
  <tr>
    <th><?= h($L('Requirement', '要求')) ?></th>
    <td class="small">
      <?= h(github_min_age_years() > 0
          ? $L('The GitHub account must be at least ' . github_min_age_years() . ' years old.',
               'GitHub 账户需要满 ' . github_min_age_years() . ' 年。')
          : $L('No minimum age.', '没有年限要求。')) ?>
    </td>
  </tr>
</table>

<p>
<?php if ($githubOn): ?>
  <form method="post" action="<?= h(url('account/connections.php')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="hidden" name="unlink" value="github">
    <input type="submit" value="<?= h($L('Unlink GitHub', '解绑 GitHub')) ?>">
  </form>
<?php elseif (github_available()): ?>
  <a class="btn" href="<?= h(url('account/github.php?action=link')) ?>"><?= h($L('Link a GitHub account', '绑定 GitHub 账户')) ?></a>
<?php else: ?>
  <span class="hint"><?= h($L('GitHub sign-in is not configured.', 'GitHub 登录尚未配置。')) ?></span>
<?php endif; ?>
</p>

<hr>

<h2>NodeLoc</h2>
<table>
  <tr>
    <th><?= h($L('State', '状态')) ?></th>
    <td>
      <?php if ($nodelocOn): ?>
        <span class="ok"><?= h($L('linked', '已绑定')) ?></span>
        <?= $nodelocMail !== '' ? '<code>' . h($nodelocMail) . '</code>' : '' ?>
        <?= $nodelocAt !== '' ? '<span class="small">(' . h($nodelocAt) . ')</span>' : '' ?>
      <?php else: ?>
        <span class="hint"><?= h($L('not linked', '未绑定')) ?></span>
      <?php endif; ?>
    </td>
  </tr>
</table>

<p>
<?php if ($nodelocOn): ?>
  <form method="post" action="<?= h(url('account/connections.php')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="hidden" name="unlink" value="nodeloc">
    <input type="submit" value="<?= h($L('Unlink NodeLoc', '解绑 NodeLoc')) ?>">
  </form>
<?php elseif (nodeloc_configured() && nodeloc_columns_ready()): ?>
  <a class="btn" href="<?= h(url('account/nodeloc.php?do=link')) ?>"><?= h($L('Link a NodeLoc account', '绑定 NodeLoc 账户')) ?></a>
<?php else: ?>
  <span class="hint"><?= h($L('NodeLoc sign-in is not configured.', 'NodeLoc 登录尚未配置。')) ?></span>
<?php endif; ?>
</p>

<hr>

<h2>Cloudflare</h2>
<table>
  <tr>
    <th><?= h($L('State', '状态')) ?></th>
    <td>
      <?php if ($cloudflareOn): ?>
        <span class="ok"><?= h($L('linked', '已绑定')) ?></span>
        <?= $cloudflareMail !== '' ? '<code>' . h($cloudflareMail) . '</code>' : '' ?>
        <?= $cloudflareAt !== '' ? '<span class="small">(' . h($cloudflareAt) . ')</span>' : '' ?>
      <?php else: ?>
        <span class="hint"><?= h($L('not linked', '未绑定')) ?></span>
      <?php endif; ?>
    </td>
  </tr>
</table>

<p>
<?php if ($cloudflareOn): ?>
  <form method="post" action="<?= h(url('account/connections.php')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="hidden" name="unlink" value="cloudflare">
    <input type="submit" value="<?= h($L('Unlink Cloudflare', '解绑 Cloudflare')) ?>">
  </form>
<?php elseif (cfl_available()): ?>
  <a class="btn" href="<?= h(url('account/cloudflare-callback.php?do=link')) ?>"><?= h($L('Link a Cloudflare account', '绑定 Cloudflare 账户')) ?></a>
<?php else: ?>
  <span class="hint"><?= h($L('Cloudflare sign-in is not configured.', 'Cloudflare 登录尚未配置。')) ?></span>
<?php endif; ?>
</p>

<hr>

<h2>Zerexa</h2>
<table>
  <tr>
    <th><?= h($L('State', '状态')) ?></th>
    <td>
      <?php if ($zerexaOn): ?>
        <span class="ok"><?= h($L('linked', '已绑定')) ?></span>
        <?= $zerexaMail !== '' ? '<code>' . h($zerexaMail) . '</code>' : '' ?>
        <?= $zerexaAt !== '' ? '<span class="small">(' . h($zerexaAt) . ')</span>' : '' ?>
      <?php else: ?>
        <span class="hint"><?= h($L('not linked', '未绑定')) ?></span>
      <?php endif; ?>
    </td>
  </tr>
</table>

<p>
<?php if ($zerexaOn): ?>
  <?php if ($zerexaBlock === 'no_password_no_other'): ?>
  <span class="hint"><?= h($L(
      'This account has no password and no other linked sign-in method: set a password first, otherwise you would be locked out.',
      '该账号没有密码，也没有其他已绑定登录方式：请先设置密码，否则解绑后将无法登录。'
  )) ?></span><br>
  <?php endif; ?>
  <form method="post" action="<?= h(url('account/connections.php')) ?>" style="display:inline">
    <?= csrf_field() ?>
    <input type="hidden" name="unlink" value="zerexa">
    <input type="submit" value="<?= h($L('Unlink Zerexa', '解绑 Zerexa')) ?>">
  </form>
<?php elseif (function_exists('zerexa_login_columns_ready') && !zerexa_login_columns_ready()): ?>
  <span class="hint"><?= h($L('The Zerexa columns are missing: import upgrade-zerexa.sql first.', '数据库缺少 Zerexa 字段：请先导入 upgrade-zerexa.sql。')) ?></span>
<?php elseif (function_exists('zerexa_login_available') && zerexa_login_available()): ?>
  <a class="btn" href="<?= h(url('account/zerexa-callback.php?do=link')) ?>"><?= h($L('Link a Zerexa account', '绑定 Zerexa 账户')) ?></a>
<?php else: ?>
  <span class="hint"><?= h($L('Zerexa sign-in is not configured.', 'Zerexa 登录尚未配置。')) ?></span>
<?php endif; ?>
</p>

<hr>
<p class="small">
  <?= $hasPassword
      ? h($L('You can still sign in with your password.', '你仍然可以用密码登录。'))
      : h($L('This account has no password: one of these links is the only way in, so keep it.', '这个账号没有密码：这些关联就是唯一的登录方式，请不要全部解绑。')) ?>
</p>
<?php
page_footer();
