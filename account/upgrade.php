<?php
declare(strict_types=1);

/**
 * freedns.my - console: lift the registration quota permanently.
 *
 * A new account may hold the normal quota (3 names by default). Linking a GitHub account, linking a
 * NodeLoc account and starring the registry repository removes that limit for good. Legacy accounts
 * (created before the 2026-12-06 policy) already have no limit and see an explanatory card instead.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();

$user = require_user();
$zh   = function_exists('lang') && is_zh();

$errors  = [];
$info    = '';
$starred = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if ((string)($_POST['action'] ?? '') === 'verify') {
        $result = upgrade_attempt($user);
        if (!empty($result['ok'])) {
            flash($zh
                ? '验证通过，配额已升级为永久无限。'
                : 'Verified: your registration quota is now unlimited.', 'ok');
            redirect(url('account/upgrade.php'));
        }

        $errors[] = match ((string)$result['error']) {
            'github_not_linked'  => $zh ? '请先把 GitHub 账户绑定到本站账号。' : 'Link a GitHub account to this account first.',
            'nodeloc_not_linked' => $zh ? '请先把 NodeLoc 账户绑定到本站账号。' : 'Link a NodeLoc account to this account first.',
            'not_starred'        => $zh
                ? '当前站点绑定的是 GitHub 账号 ' . (string)($user['github_login'] ?? '') . '，GitHub 说这个账号还没有 Star 仓库 '
                    . upgrade_repo() . '。请确认浏览器登录的是同一个账号，打开仓库点 Star，稍等几秒后再验证。'
                : 'This site is linked to GitHub account ' . (string)($user['github_login'] ?? '')
                    . '; GitHub says it has not starred ' . upgrade_repo()
                    . ' yet. Make sure the browser is logged in as that account, open the repo, star it, then verify again.',
            'star_lookup'        => $zh
                ? '暂时无法通过 GitHub 校验 Star，请稍后再试。'
                : 'The star could not be checked with GitHub right now; try again later.',
            'github_relink'      => $zh
                ? '需要重新授权一次 GitHub：点“重新授权 GitHub”，授权后即可校验 Star。'
                : 'GitHub needs one more authorization: click "Re-authorise GitHub" and the star can be checked.',
            'github_revoked'     => $zh
                ? 'GitHub 授权已失效/被撤销，请点“重新授权 GitHub”后再试。'
                : 'The GitHub authorization is no longer valid; click "Re-authorise GitHub" and try again.',
            default              => $zh ? '暂时无法完成验证，请稍后再试。' : 'The verification could not be completed; try again later.',
        };
    }
}

$user    = current_user() ?? $user;
$quota   = function_exists('quota_for_email') ? quota_for_email((string)$user['email']) : ['unlimited' => true, 'limit' => 0, 'used' => 0];
$legacy  = upgrade_is_legacy($user);
$done    = upgrade_is_done($user);
$repo    = upgrade_repo();
$repoUrl = upgrade_repo_url();
$ghUrl   = url('account/github.php?action=link');
$nlUrl   = url('account/nodeloc.php?do=link');

$githubLinked  = upgrade_github_linked($user);
$nodelocLinked = upgrade_nodeloc_linked($user);
$githubTokenReady = function_exists('github_user_token') && github_user_token($user) !== '';
$ghRelinkUrl   = url('account/github.php?action=link&return=upgrade');
$readyToCheck  = $githubLinked && $nodelocLinked && $githubTokenReady;

page_header($zh ? '永久配额' : 'Permanent quota');
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($zh ? '永久配额' : 'Permanent quota') ?></h1>
    <p class="sub">
      <?= h($zh ? '当前配额：' : 'Current quota: ') ?>
      <?php if ($quota['unlimited']): ?>
        <span class="vc-pill vc-pill-ok"><?= h($zh ? '无限' : 'Unlimited') ?></span>
      <?php else: ?>
        <span class="vc-pill vc-pill-warn"><?= (int)$quota['used'] ?> / <?= (int)$quota['limit'] ?></span>
      <?php endif; ?>
      <?php if (!empty($quota['bonus'])): ?>
        <span class="vc-pill vc-pill-muted">+<?= (int)$quota['bonus'] ?></span>
      <?php endif; ?>
    </p>
  </div>
  <a class="btn btn-outline" href="<?= h(url('account/domains.php')) ?>">
    <?= h($zh ? '我的域名' : 'My domains') ?></a>
</div>

<?= error_list($errors) ?>

<?php if ($legacy): ?>
<div class="vc-card">
  <div class="vc-card-body">
    <p><strong><?= h($zh ? '你是老用户。' : 'You are a legacy account.') ?></strong></p>
    <p class="vc-note"><?= h($zh
        ? '你的账号创建于 2026-12-06 以前，域名永久有效，注册配额不限。这条新规则（' . (int)renewal_days() . ' 天续期 + ' . (int)quota_new_user_limit() . ' 个初始配额）只适用于之后注册的账号。'
        : 'Your account was created before 2026-12-06. Your names never expire and your registration quota is unlimited; the new ' . (int)renewal_days() . '-day renewal / ' . (int)quota_new_user_limit() . '-name quota policy only applies to accounts created later.') ?></p>
  </div>
</div>
<?php elseif ($done): ?>
<div class="vc-card">
  <div class="vc-card-body">
    <p><span class="vc-pill vc-pill-ok"><?= h($zh ? '已升级' : 'Upgraded') ?></span>
      <?= h($zh ? '你的注册配额已永久不限。' : 'Your registration quota is permanently unlimited.') ?></p>
    <p class="vc-note"><?= h($zh
        ? '配额不限，但每个域名仍按 ' . (int)renewal_days() . ' 天周期续期：到期前会发提醒，在“我的域名”里续期即可。'
        : 'The quota is unlimited, but every name still follows the ' . (int)renewal_days() . '-day renewal cycle: you get reminders and renew from "My domains".') ?></p>
  </div>
</div>
<?php else: ?>
<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($zh ? '升级条件' : 'What is needed') ?></h2>
    <span class="small"><?= h($zh ? '三项全部完成即可升级' : 'complete all three to upgrade') ?></span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($zh
        ? '新账号默认可以注册 ' . (int)quota_new_user_limit() . ' 个域名。绑定 GitHub、绑定 NodeLoc，并给注册局的 GitHub 仓库点 Star，就能把配额升级为永久不限（域名仍需 ' . (int)renewal_days() . ' 天续期）。'
        : 'New accounts start with ' . (int)quota_new_user_limit() . ' names. Link GitHub, link NodeLoc and star the registry repository on GitHub, and the quota becomes permanently unlimited (names still renew every ' . (int)renewal_days() . ' days).') ?></p>

    <?php $starLoginBanner = (string)($user['github_login'] ?? ''); ?>
    <?php if ($githubLinked && $starLoginBanner !== ''): ?>
    <div class="star-login-warn">
      <div class="head">⚠️ <?= h($zh ? '请先登录 GitHub，再点 Star' : 'Log in to GitHub before starring') ?></div>
      <div class="body"><?= h($zh
          ? '本站绑定的是 GitHub 账号 ' : 'This site is linked to GitHub account ') ?><strong><?= h($starLoginBanner) ?></strong><?= h($zh
          ? '。请确认 GitHub 页面右上角登录的是同一个账号；如果用的是其他账号，点 Star 本站不会识别。' : '. Make sure the GitHub page is logged in as this same account; a star from any other account will not be recognised here.') ?></div>
      <div class="acts">
        <a class="btn btn-sm" href="https://github.com/login" target="_blank" rel="noopener noreferrer"><?= h($zh ? '登录 GitHub' : 'Log in to GitHub') ?></a>
        <a class="btn btn-sm" href="<?= h($repoUrl) ?>" target="_blank" rel="noopener noreferrer"><?= h($zh ? '打开仓库点 Star' : 'Open the repo and star it') ?></a>
        <a class="btn btn-sm" href="https://github.com/<?= h(rawurlencode($starLoginBanner)) ?>?tab=stars" target="_blank" rel="noopener noreferrer"><?= h($zh ? '查看该账号 Star' : 'Check this account\'s stars') ?></a>
      </div>
    </div>
    <?php endif; ?>

    <table>
      <tr>
        <th><?= h($zh ? '条件' : 'Requirement') ?></th>
        <th><?= h($zh ? '状态' : 'Status') ?></th>
        <th></th>
      </tr>
      <tr>
        <td><strong>GitHub</strong><br><span class="small"><?= h($zh ? '绑定 GitHub 账户' : 'A linked GitHub account') ?></span></td>
        <td>
          <?php if ($githubLinked && $githubTokenReady): ?>
            <span class="vc-pill vc-pill-ok"><?= h($zh ? '已绑定' : 'Linked') ?></span>
            <?php if (trim((string)($user['github_login'] ?? '')) !== ''): ?>
              <span class="small mono"><?= h((string)$user['github_login']) ?></span>
            <?php endif; ?>
          <?php elseif ($githubLinked): ?>
            <span class="vc-pill vc-pill-warn"><?= h($zh ? '需要重新授权' : 'Re-authorisation needed') ?></span>
          <?php else: ?>
            <span class="vc-pill vc-pill-warn"><?= h($zh ? '未绑定' : 'Not linked') ?></span>
          <?php endif; ?>
        </td>
        <td class="actions">
          <?php if ($githubLinked && $githubTokenReady): ?>
            <a class="btn btn-outline btn-sm" href="<?= h(url('account/profile.php')) ?>"><?= h($zh ? '管理' : 'Manage') ?></a>
          <?php elseif ($githubLinked): ?>
            <a class="btn btn-sm" href="<?= h($ghRelinkUrl) ?>"><?= h($zh ? '重新授权 GitHub' : 'Re-authorise GitHub') ?></a>
          <?php else: ?>
            <a class="btn btn-sm" href="<?= h($ghUrl) ?>"><?= h($zh ? '绑定 GitHub' : 'Link GitHub') ?></a>
          <?php endif; ?>
        </td>
      </tr>
      <tr>
        <td><strong>NodeLoc</strong><br><span class="small"><?= h($zh ? '绑定 NodeLoc 账户' : 'A linked NodeLoc account') ?></span></td>
        <td>
          <?php if ($nodelocLinked): ?>
            <span class="vc-pill vc-pill-ok"><?= h($zh ? '已绑定' : 'Linked') ?></span>
            <?php if (trim((string)($user['nodeloc_email'] ?? '')) !== ''): ?>
              <span class="small mono"><?= h((string)$user['nodeloc_email']) ?></span>
            <?php endif; ?>
          <?php else: ?>
            <span class="vc-pill vc-pill-warn"><?= h($zh ? '未绑定' : 'Not linked') ?></span>
          <?php endif; ?>
        </td>
        <td class="actions">
          <?php if ($nodelocLinked): ?>
            <a class="btn btn-outline btn-sm" href="<?= h(url('account/profile.php')) ?>"><?= h($zh ? '管理' : 'Manage') ?></a>
          <?php else: ?>
            <a class="btn btn-sm" href="<?= h($nlUrl) ?>"><?= h($zh ? '绑定 NodeLoc' : 'Link NodeLoc') ?></a>
          <?php endif; ?>
        </td>
      </tr>
      <tr>
        <td><strong>GitHub Star</strong><br><span class="small"><?= h($zh ? '给仓库点 Star' : 'Star the repository') ?></span></td>
        <td>
          <a href="<?= h($repoUrl) ?>" target="_blank" rel="noopener noreferrer"><?= h($repo) ?></a>
          <span class="small">&middot; <?= h($zh ? '点开链接，Star 后回来验证' : 'open it, star, then verify below') ?></span>
          <?php $starLogin = (string)($user['github_login'] ?? ''); ?>
          <?php if ($starLogin !== ''): ?>
            <div class="small" style="margin-top:4px"><?= h($zh ? 'Star 校验账号：' : 'Star is checked for: ') ?>
              <a href="https://github.com/<?= h(rawurlencode($starLogin)) ?>?tab=stars" target="_blank" rel="noopener noreferrer"><?= h($starLogin) ?></a>
            </div>
          <?php endif; ?>
        </td>
        <td class="actions">
          <a class="btn btn-outline btn-sm" href="<?= h($repoUrl) ?>" target="_blank" rel="noopener noreferrer">
            <?= h($zh ? '打开仓库' : 'Open repo') ?></a>
        </td>
      </tr>
    </table>

    <form method="post" action="<?= h(url('account/upgrade.php')) ?>" style="margin-top:18px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="verify">
      <p>
        <input type="submit" class="btn btn-primary"
               value="<?= h($zh ? '验证并升级永久配额' : 'Verify and upgrade') ?>"
               <?= $readyToCheck ? '' : 'disabled' ?>>
      </p>
      <?php if (!$readyToCheck): ?>
        <p class="hint"><?= h($zh
            ? ($githubLinked && !$githubTokenReady
                ? 'GitHub 账号已绑定，但还缺一次授权（用于校验 Star）：点上面的“重新授权 GitHub”。'
                : '先完成 GitHub 和 NodeLoc 绑定，按钮才会启用。')
            : ($githubLinked && !$githubTokenReady
                ? 'GitHub is linked, but one more authorisation is needed for the star check: use "Re-authorise GitHub" above.'
                : 'The button unlocks once GitHub and NodeLoc are linked.')) ?></p>
      <?php endif; ?>
    </form>
  </div>
</div>
<?php endif; ?>
<?php
page_footer();
