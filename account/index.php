<?php
declare(strict_types=1);

/**
 * freedns.my - the user console: every name of this account in one place.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();

$user = require_user();
shop_attribute_user($user);
$user = current_user() ?? $user;

if (!users_table_ready()) {
    page_header(t('account.console_heading'));

    echo '<div class="msg error">' . h(t('val.user_no_table')) . '</div>';
    page_footer();
    exit;
}

$domains = user_domains($user);

$statusCount = [];
$counts = ['all' => 0, 'active' => 0, 'pending' => 0, 'changes' => 0];
foreach ($domains as $domain) {
    $counts['all']++;
    $status = (string)$domain['status'];
    if ($status === 'active') {
        $counts['active']++;
    }
    if ($status === 'pending') {
        $counts['pending']++;
    }
    $counts['changes'] += (int)$domain['change_count'];
    $statusCount[(string)$status] = ($statusCount[(string)$status] ?? 0) + 1;
}

$pendingVerification = trim((string)($user['verify_token'] ?? '')) !== '';

$fdIsVc = function_exists('theme_active') && theme_active() === 'vc';
$fdMerchant = function_exists('user_is_merchant') && user_is_merchant($user);

/* Preview console: a lighter dashboard with only registration, changes, name servers and the names. */
if (function_exists('fd_console_preview_active') && fd_console_preview_active()
    && function_exists('fd_console_preview_overview')) {
    $fdZhPreview = function_exists('lang') && is_zh();
    page_header($fdZhPreview ? '域名概览' : 'Overview');
    echo fd_console_preview_overview($user, $domains, $counts);
    page_footer();
    exit;
}

if ($fdIsVc) {
    /* The card dashboard from the vc.ci screenshots: greeting, three counters, the names, the account
     * panel, then every other console page as one card of links. The flat list this page used to be is
     * still there for the other skins, one branch below. */
    $fdZhV   = function_exists('lang') && is_zh();
    $fdMine  = $domains;
    $fdRecs  = 0;
    foreach ($fdMine as $fdD) { $fdRecs += (int)($fdD['record_count'] ?? 0); }
    $fdQuota  = function_exists('quota_for_email') ? quota_for_email((string)$user['email']) : ['unlimited' => true, 'limit' => 0, 'used' => 0, 'bonus' => 0];
    $fdLegacy = function_exists('user_policy_permanent') && user_policy_permanent($user);
    $fdApiUsage = $fdMerchant && function_exists('fd_api_rate_usage')
        ? fd_api_rate_usage($user)
        : ['limit' => 0, 'hits' => 0, 'remaining' => 0, 'retry_after' => 60, 'enabled' => false];

    page_header($fdMerchant ? ($fdZhV ? '商户中心' : 'Merchant console') : t('account.console_heading'));
    ?>
<div class="vc-dashboard">
  <div class="vc-page-head">
    <div>
      <?php if ($fdMerchant): ?>
      <h1><?= h(($fdZhV ? '商户中心 · ' : 'Merchant console · ') . (string)$user['username']) ?></h1>
      <p class="sub"><?= h($fdZhV ? '无限域名、永久有效，API、开放平台和解析都在这里。' : 'Unlimited domains, permanent names, API and open platform in one place.') ?></p>
      <?php else: ?>
      <h1><?= h($fdZhV ? '欢迎回来，' : 'Welcome back, ') . h((string)$user['username']) ?>.</h1>
      <p class="sub"><?= h($fdZhV ? '这是你名下域名的情况。' : 'Here is what is happening with your names.') ?></p>
      <?php endif; ?>
    </div>
    <a class="btn" href="<?= h(url('account/new-domain.php')) ?>"><?= h($fdZhV ? '+ 新域名' : '+ New domain') ?></a>
  </div>

  <?php if ($fdMerchant): ?>
  <div class="vc-card fd-merchant-overview">
    <div class="vc-card-body">
      <div class="fd-merchant-head">
        <div>
          <span class="fd-merchant-tag"><?= h($fdZhV ? '商户账号 · MERCHANT' : 'MERCHANT ACCOUNT') ?></span>
          <h2><?= h($fdZhV ? '无限额度，永久有效，API 与开放平台一站管理。' : 'Unlimited names, permanent validity, API and open platform in one console.') ?></h2>
          <p class="vc-note"><?= h($fdZhV
              ? '你是管理员开通的商户账号：不限制域名数量和配额，不限每日/每小时注册次数，域名永久有效；开放平台应用提交后自动通过。'
              : 'This merchant account has no domain or quota limit and no daily/hourly registration cap; names are permanent and open-platform applications are approved automatically.') ?></p>
        </div>
        <div class="fd-merchant-chips">
          <span class="vc-pill vc-pill-ok"><?= h($fdZhV ? '无限域名' : 'Unlimited domains') ?></span>
          <span class="vc-pill vc-pill-ok"><?= h($fdZhV ? '永久有效' : 'Permanent') ?></span>
          <span class="vc-pill vc-pill-ok"><?= h($fdZhV ? '开放平台自动通过' : 'Auto-approved apps') ?></span>
        </div>
      </div>
      <div class="fd-merchant-grid">
        <div class="fd-merchant-cell">
          <span class="fd-merchant-label"><?= h($fdZhV ? 'API 限额' : 'API limit') ?></span>
          <strong><?= number_format((int)$fdApiUsage['limit']) ?><small>/min</small></strong>
          <span class="fd-merchant-note"><?= h($fdZhV ? '按账号计算；管理员可单独调整' : 'per account; the operator can override it') ?></span>
        </div>
        <div class="fd-merchant-cell">
          <span class="fd-merchant-label"><?= h($fdZhV ? '本分钟已用' : 'Used this minute') ?></span>
          <strong><?= number_format((int)$fdApiUsage['hits']) ?><small>/<?= number_format((int)$fdApiUsage['limit']) ?></small></strong>
          <span class="fd-merchant-note"><?= h($fdZhV ? '剩余 ' . number_format((int)$fdApiUsage['remaining']) . ' 次' : number_format((int)$fdApiUsage['remaining']) . ' remaining') ?></span>
        </div>
        <div class="fd-merchant-cell">
          <span class="fd-merchant-label"><?= h($fdZhV ? '域名' : 'Domains') ?></span>
          <strong><?= (int)$counts['all'] ?></strong>
          <span class="fd-merchant-note"><?= h($fdZhV ? '不限数量，不限配额' : 'no count or quota limit') ?></span>
        </div>
        <div class="fd-merchant-cell">
          <span class="fd-merchant-label"><?= h($fdZhV ? '有效期' : 'Validity') ?></span>
          <strong><?= h($fdZhV ? '永久' : 'Permanent') ?></strong>
          <span class="fd-merchant-note"><?= h($fdZhV ? '新域名无需续期' : 'new names never expire') ?></span>
        </div>
      </div>
      <div class="fd-merchant-actions">
        <a class="btn btn-primary btn-sm" href="<?= h(url('account/new-domain.php')) ?>"><?= h($fdZhV ? '+ 注册新域名' : '+ New domain') ?></a>
        <a class="btn btn-outline btn-sm" href="<?= h(url('account/api.php')) ?>"><?= h($fdZhV ? 'API 密钥' : 'API tokens') ?></a>
        <a class="btn btn-outline btn-sm" href="<?= h(url('account/apps.php')) ?>"><?= h($fdZhV ? '开放平台' : 'Open platform') ?></a>
        <a class="btn btn-outline btn-sm" href="<?= h(url('account/developer.php')) ?>"><?= h($fdZhV ? '开发者记录' : 'Developer records') ?></a>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($pendingVerification): ?>
  <div class="msg info">
    <?= t('account.email_unverified', h((string)$user['email'])) ?>
  </div>
  <?php endif; ?>

  <div class="vc-stats">
    <div class="vc-stat">
      <span class="vc-stat-label"><?= h($fdZhV ? '域名' : 'Domains') ?></span>
      <span class="vc-stat-value"><?= (int)$counts['all'] ?></span>
      <span class="vc-stat-note"><?= h($fdZhV ? '生效 ' : '') . (int)$counts['active'] . h($fdZhV ? ' 个' : ' active') ?></span>
    </div>
    <div class="vc-stat">
      <span class="vc-stat-label"><?= h($fdZhV ? '解析记录' : 'DNS records') ?></span>
      <span class="vc-stat-value"><?= $fdRecs ?></span>
      <span class="vc-stat-note"><?= h($fdZhV ? '合计' : 'in total') ?></span>
    </div>
    <div class="vc-stat">
      <span class="vc-stat-label"><?= h($fdZhV ? '待生效的更改' : 'Pending changes') ?></span>
      <span class="vc-stat-value"><?= (int)$counts['changes'] ?></span>
      <span class="vc-stat-note"><?= h($fdZhV ? '等待发布' : 'waiting to publish') ?></span>
    </div>
  </div>

  <?php if (!$fdLegacy): ?>
  <div class="vc-card">
    <div class="vc-card-body" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap">
      <div>
        <?php if ($fdQuota['unlimited']): ?>
          <strong><?= h($fdZhV ? '配额：永久无限' : 'Quota: permanently unlimited') ?></strong>
          <p class="vc-note"><?= h($fdZhV ? '域名仍按 ' . (int)renewal_days() . ' 天续期，可在“我的域名”里续期。' : 'Names still renew every ' . (int)renewal_days() . ' days from "My domains".') ?></p>
        <?php else: ?>
          <strong><?= h($fdZhV ? '配额：' : 'Quota: ') ?><?= (int)$fdQuota['used'] ?> / <?= (int)$fdQuota['limit'] ?></strong>
          <p class="vc-note"><?= h($fdZhV ? '绑定 GitHub + NodeLoc 并 Star 仓库，可升级为永久无限配额。' : 'Link GitHub + NodeLoc and star the repository to unlock a permanent unlimited quota.') ?></p>
        <?php endif; ?>
      </div>
      <a class="btn btn-outline" href="<?= h(url('account/upgrade.php')) ?>"><?= h($fdZhV ? '永久配额' : 'Permanent quota') ?></a>
    </div>
  </div>
  <?php endif; ?>

  <div class="vc-card">
    <div class="vc-card-head">
      <h2><?= h($fdZhV ? '你的域名' : 'Your domains') ?></h2>
      <?php if ((int)$counts['all'] > 5): ?>
      <a class="btn btn-outline btn-sm" href="<?= h(url('account/domains.php')) ?>">
        <?= h($fdZhV ? '查看更多（共 ' . (int)$counts['all'] . ' 个）' : 'View all (' . (int)$counts['all'] . ')') ?></a>
      <?php else: ?>
      <span class="small"><?= (int)$counts['all'] ?> <?= h($fdZhV ? '个' : 'name(s)') ?></span>
      <?php endif; ?>
    </div>
    <?php if ($fdMine === []): ?>
    <div class="vc-card-body">
      <div class="vc-empty">
        <strong><?= h($fdZhV ? '还没有域名' : 'No domains yet') ?></strong>
        <p><?= h($fdZhV ? '选一个后缀，填个名字，几秒钟就能用。' : 'Pick a suffix, choose a name, and it is live in seconds.') ?></p>
        <p><a class="btn btn-sm" href="<?= h(url('account/new-domain.php')) ?>"><?= h($fdZhV ? '领一个' : 'Get one') ?></a></p>
      </div>
    </div>
    <?php else: ?>
    <table>
      <tr>
        <th><?= h($fdZhV ? '域名' : 'Domain') ?></th>
        <th><?= h($fdZhV ? '状态' : 'Status') ?></th>
        <th><?= h($fdZhV ? '记录' : 'Records') ?></th>
        <th><?= h($fdZhV ? '更改' : 'Changes') ?></th>
        <th><?= h($fdZhV ? '续期' : 'Renews') ?></th>
        <th></th>
      </tr>
      <?php foreach (array_slice($fdMine, 0, 5) as $fdD): ?>
      <?php $fdSt = (string)$fdD['status']; ?>
      <?php $fdRenewGate = domain_renewal_gate($fdD); ?>
      <tr>
        <td><strong><?= h((string)$fdD['name']) ?></strong></td>
        <td>
          <span class="vc-pill <?= $fdSt === 'active' ? 'vc-pill-ok' : ($fdSt === 'pending' ? 'vc-pill-warn' : ($fdSt === 'rejected' ? 'vc-pill-err' : 'vc-pill-muted')) ?>">
            <?= h(status_text($fdSt)) ?>
          </span>
        </td>
        <td><?= (int)$fdD['record_count'] ?></td>
        <td><?= (int)$fdD['change_count'] > 0 ? '<span class="vc-pill vc-pill-warn">' . (int)$fdD['change_count'] . '</span>' : '<span class="vc-pill vc-pill-muted">0</span>' ?></td>
        <td class="small">
          <?= h(function_exists('renewal_state_text') ? renewal_state_text($fdD, $fdZhV) : '') ?>
          <?php if (in_array($fdSt, ['active', 'suspended'], true)
              && !($fdRenewGate['ok'] === false && $fdRenewGate['reason'] === 'permanent')): ?>
          <form method="post" action="<?= h(url('account/domains.php')) ?>" style="display:inline;margin-left:4px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="renew">
            <input type="hidden" name="id" value="<?= (int)$fdD['id'] ?>">
            <button class="btn btn-outline btn-sm" type="submit"><?= h($fdZhV ? '续期' : 'Renew') ?></button>
          </form>
          <?php if ($fdRenewGate['ok'] === false && $fdRenewGate['reason'] === 'cooldown'): ?>
            <div class="small"><?= h($fdZhV ? '下次可续期：' : 'Next possible: ') ?><?= h((string)$fdRenewGate['next_at']) ?></div>
          <?php endif; ?>
          <?php endif; ?>
        </td>
        <td class="actions">
          <a class="btn btn-outline btn-sm" href="<?= h(url('account/manage.php?id=' . (int)$fdD['id'])) ?>"><?= h($fdZhV ? '管理' : 'Manage') ?></a>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>

  <div class="vc-card">
    <div class="vc-card-head">
      <h2><?= h($fdZhV ? '最近动态' : 'Recent activity') ?></h2>
      <span class="small"><?= h($fdZhV ? '你自己的记录' : 'your own records') ?></span>
    </div>
    <?php
    /* Everything shown here is read back from this account's own rows - the sign-in time, the names and
     * when they were registered - so nothing new has to be recorded and nothing about other accounts can
     * leak into the list. */
    $fdEvents = [];
    if ((string)($user['last_login_at'] ?? '') !== '') {
        $fdEvents[] = [
            $fdZhV ? '登录' : 'Signed in',
            (string)$user['last_login_at'],
            '',
        ];
    }
    foreach ($fdMine as $fdD) {
        $fdEvents[] = [
            ($fdZhV ? '注册了 ' : 'Registered ') . (string)$fdD['name'],
            (string)($fdD['created_at'] ?? ''),
            (string)$fdD['status'] === 'active'
                ? '<span class="vc-pill vc-pill-ok">' . h($fdZhV ? '生效' : 'Active') . '</span>'
                : '<span class="vc-pill vc-pill-muted">' . h(status_text((string)$fdD['status'])) . '</span>',
        ];
        if ((int)$fdD['change_count'] > 0) {
            $fdEvents[] = [
                ($fdZhV ? '提交了 ' : 'Queued changes on ') . (string)$fdD['name'],
                (string)($fdD['updated_at'] ?? ''),
                '<span class="vc-pill vc-pill-warn">' . (int)$fdD['change_count'] . '</span>',
            ];
        }
    }
    usort($fdEvents, static fn(array $a, array $b): int => strcmp((string)$b[1], (string)$a[1]));
    $fdEvents = array_slice($fdEvents, 0, 6);
    ?>
    <?php if ($fdEvents === []): ?>
    <div class="vc-card-body">
      <div class="vc-empty">
        <strong><?= h($fdZhV ? '还没有动态' : 'Nothing yet') ?></strong>
        <p><?= h($fdZhV ? '注册第一个域名之后，这里会出现记录。' : 'Register a name and it will show up here.') ?></p>
      </div>
    </div>
    <?php else: ?>
    <ul class="vc-feed">
      <?php foreach ($fdEvents as [$fdText, $fdWhen, $fdBadge]): ?>
      <li>
        <span class="vc-feed-dot"></span>
        <span class="vc-feed-text"><?= h($fdText) ?></span>
        <span class="vc-feed-when"><?= h($fdWhen !== '' ? format_date($fdWhen) : '') ?></span>
        <span class="vc-feed-badge"><?= $fdBadge ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>

  <div class="vc-two">
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($fdZhV ? '账户' : 'Account') ?></h2></div>
      <dl class="vc-kv">
        <div><span><?= h(t('account.username')) ?></span><span><?= h((string)$user['username']) ?></span></div>
        <div><span><?= h(t('account.email')) ?></span><span><?= h((string)$user['email']) ?></span></div>
        <div>
          <span><?= h($fdZhV ? '验证' : 'Verification') ?></span>
          <span>
            <?php if ($pendingVerification): ?>
              <span class="vc-pill vc-pill-warn"><?= h($fdZhV ? '待验证' : 'Pending') ?></span>
            <?php else: ?>
              <span class="vc-pill vc-pill-ok"><?= h($fdZhV ? '已验证' : 'Verified') ?></span>
            <?php endif; ?>
          </span>
        </div>
        <div><span><?= h(t('account.member_since')) ?></span><span><?= h(format_date((string)$user['created_at'])) ?></span></div>
        <div><span><?= h(t('account.last_login')) ?></span><span><?= h(format_date((string)$user['last_login_at'])) ?></span></div>
      </dl>
    </div>

    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($fdZhV ? '常用入口' : 'Quick actions') ?></h2></div>
      <div class="vc-card-body vc-links">
        <a href="<?= h(url('account/profile.php')) ?>"><?= h($fdZhV ? '账号资料' : 'Profile') ?></a>
        <a href="<?= h(url('account/password.php')) ?>"><?= h(user_has_password($user) ? ($fdZhV ? '更改密码' : 'Change password') : ($fdZhV ? '设置密码' : 'Set password')) ?></a>
        <a href="<?= h(url('account/security.php')) ?>"><?= h($fdZhV ? '两步验证' : 'Two-factor') ?></a>
        <a href="<?= h(url('account/api.php')) ?>"><?= h($fdZhV ? 'API 密钥' : 'API tokens') ?></a>
        <a href="<?= h(url('account/nameservers.php')) ?>"><?= h($fdZhV ? '名称服务器' : 'Name servers') ?></a>
        <a href="<?= h(url('account/connections.php')) ?>"><?= h($fdZhV ? '关联账户' : 'Linked accounts') ?></a>
        <a href="<?= h(url('account/apps.php')) ?>"><?= h($fdZhV ? '开放平台' : 'Open platform') ?></a>
        <a href="<?= h(url('account/ddns.php')) ?>"><?= h(t('ddns.heading')) ?></a>
        <a href="<?= h(url('account/transfers.php')) ?>"><?= h(t('transfer.heading')) ?></a>
        <a href="<?= h(url('account/theme.php')) ?>"><?= h($fdZhV ? '界面' : 'Interface') ?></a>
        <a href="<?= h(url('chat.php')) ?>"><?= h(t('chat.heading')) ?></a>
        <a href="<?= h(url('account/export.php')) ?>"><?= h(t('account.export_heading')) ?></a>
        <a href="<?= h(url('account/logout.php')) ?>"><?= h(t('nav.signout')) ?></a>
      </div>
    </div>
  </div>
</div>
<?php
    page_footer();
    exit;
}

page_header(t('account.console_heading'));
?>
<?php $fdZhC = function_exists('lang') && is_zh(); ?>
<?php /* The five-item menu hides the rest; the console surfaces it here. */ ?>
<p class="small">
  <strong><?= h($fdZhC ? '我的域名' : 'My names') ?></strong>
  &middot; <a href="<?= h(url('account/manage.php')) ?>"><?= h($fdZhC ? '更改解析记录' : 'Edit records') ?></a>
  &middot; <a href="<?= h(url('account/profile.php')) ?>"><?= h($fdZhC ? '个人信息' : 'Profile') ?></a>
  &middot; <a href="<?= h(url('account/apps.php')) ?>"><?= h($fdZhC ? '开放平台绑定' : 'App bindings') ?></a>
  &middot; <a href="<?= h(url('account/api.php')) ?>"><?= h($fdZhC ? 'API 设置' : 'API settings') ?></a>
&middot; <a href="<?= h(url('account/connections.php')) ?>"><?= h($fdZhC ? '关联账户' : 'Linked accounts') ?></a>
  &middot; <a href="<?= h(url('account/nameservers.php')) ?>"><?= h($fdZhC ? '名称服务器' : 'Name servers') ?></a>
</p>
<?php if ($statusCount !== []): ?>
<p class="small">
  <?= h($fdZhC ? '按状态：' : 'By status:') ?>
  <?php $fdFirst = true; foreach ($statusCount as $fdSt => $fdN): ?>
    <?php if (!$fdFirst): ?> &middot; <?php endif; ?><?php $fdFirst = false; ?>
    <a href="<?= h(url('account/index.php?status=' . urlencode((string)$fdSt))) ?>"><?= h($fdZhC ? ([ 'active' => '生效', 'pending' => '审核中', 'rejected' => '已拒绝', 'suspended' => '已暂停', 'deleted' => '已删除' ][$fdSt] ?? (string)$fdSt) : ucfirst((string)$fdSt)) ?></a>
    <?= (int)$fdN ?>
  <?php endforeach; ?>
</p>
<?php endif; ?>

<p><?= t('account.console_intro', h((string)$user['username'])) ?></p>

<?php if ($pendingVerification): ?>
<div class="msg info">
  <?= t('account.email_unverified', h((string)$user['email'])) ?>
</div>
<?php endif; ?>

<table>
  <tr><th><?= h(t('account.username')) ?></th><td><?= h((string)$user['username']) ?></td></tr>
  <tr><th><?= h(t('account.email')) ?></th><td><?= h((string)$user['email']) ?></td></tr>
  <tr><th><?= h(t('account.member_since')) ?></th><td><?= h(format_date((string)$user['created_at'])) ?></td></tr>
  <tr><th><?= h(t('account.last_login')) ?></th><td><?= h(format_date((string)$user['last_login_at'])) ?></td></tr>
  <tr><th><?= h(t('account.counts')) ?></th>
      <td><?= h(t('account.counts_value', $counts['all'], $counts['active'], $counts['pending'], $counts['changes'])) ?></td></tr>
</table>

<h3><?= h(t('account.my_domains')) ?></h3>

<?php if ($domains === []): ?>
<p><?= t('account.no_domains', h((string)$user['email'])) ?></p>
<?php else: ?>
<table>
  <tr>
    <th><?= h(t('manage.name_label')) ?></th>
    <th><?= h(t('status.zone')) ?></th>
    <th><?= h(t('status.status')) ?></th>
    <th><?= h(t('status.records')) ?></th>
    <th><?= h(t('account.col_change')) ?></th>
    <th><?= h(t('account.col_actions')) ?></th>
  </tr>
  <?php foreach ($domains as $domain): ?>
  <tr>
    <td><code><?= h((string)$domain['name']) ?></code>
        <?php if (!empty($domain['reserved'])): ?><span class="err"><?= h(t('account.reserved_mark')) ?></span><?php endif; ?>
    </td>
    <td><?= h((string)$domain['zone']) ?></td>
    <td><?= h(status_text((string)$domain['status'])) ?></td>
    <td><?= (int)$domain['record_count'] ?></td>
    <td><?= (int)$domain['change_count'] > 0
        ? '<span class="ok">' . h(t('account.queued')) . '</span>'
        : h(t('common.none')) ?></td>
    <td class="actions">
      <?php if (in_array((string)$domain['status'], ['active', 'pending'], true)
          && setting_bool('self_service', true)): ?>
      <a href="<?= h(url('account/manage.php?id=' . (int)$domain['id'])) ?>"><?= h(t('account.action_manage')) ?></a>
      <?php else: ?>
      <a href="<?= h(url('status.php')) ?>"><?= h(t('account.action_status')) ?></a>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h3><?= h(t('account.what_now')) ?></h3>
<ul>
  <li><?= t('account.link_new', '<a href="' . h(url('account/new-domain.php'))
      . '">' . h(t('nav.request')) . '</a>') ?></li>
  <li><?= t('account.link_profile', '<a href="' . h(url('account/profile.php')) . '">'
      . h(t('account.profile_heading')) . '</a>') ?></li>
  <li><?= t('account.link_export', '<a href="' . h(url('account/export.php')) . '">'
      . h(t('account.export_heading')) . '</a>') ?></li>
  <li><?= t('account.link_old', '<a href="' . h(url('manage.php')) . '">' . h(t('nav.manage')) . '</a>',
      '<a href="' . h(url('status.php')) . '">' . h(t('nav.status')) . '</a>') ?></li>
</ul>



<h2><?= h(t('share.heading')) ?></h2>
<p><?= h(t('share.intro')) ?></p>
<p><a href="<?= h(url('account/shared.php')) ?>"><?= h(t('share.heading')) ?></a></p>




<?php $fdZh = function_exists('is_zh') && is_zh(); ?>
<h2><?= h($fdZh ? 'vc.ci 账户' : 'vc.ci account') ?></h2>
<?php
$fdVcciId    = trim((string)($user['vcci_id'] ?? ''));
$fdVcciEmail = trim((string)($user['vcci_email'] ?? ''));
$fdVcciOn    = function_exists('vcci_configured') && vcci_configured();
?>
<?php if (!$fdVcciOn): ?>
<p class="hint"><?= h($fdZh ? 'vc.ci 单点登录尚未配置。' : 'vc.ci single sign-on is not configured yet.') ?></p>
<?php else: ?>
<p><?= $fdZh ? '状态：' : 'Status: ' ?><?= $fdVcciId !== '' ? '<strong class="ok">' . h(($fdVcciEmail !== '' ? $fdVcciEmail : $fdVcciId)) . '</strong>' : '<span class="hint">' . h($fdZh ? '未绑定' : 'not linked') . '</span>' ?></p>
<p><a href="<?= h(url('account/vcci.php')) ?>"><?= h($fdZh ? '管理绑定（绑定 / 解绑）' : 'Manage the link (link / unlink)') ?></a></p>
<?php endif; ?>

<h2><?= h($fdZh ? '域名赠与' : 'Give a name away') ?></h2>
<p><?= h($fdZh
    ? '不需要某个域名了？可以在「域名赠与」里公开挂牌，让别人填写理由申请；你审核通过后，域名会立刻转到对方的账号（此操作不可逆）。'
    : 'Done with a name? List it in "Give a name away" and let others apply with a reason. Approving moves the name to their account immediately - it cannot be undone.') ?></p>
<p><a href="<?= h(url('market-giveaway.php')) ?>"><?= h($fdZh ? '挂牌 / 查看别人的挂牌 / 审批申请' : 'List a name / see listings / decide applications') ?></a></p>

<h2><?= h(t('close.heading')) ?></h2>
<p><?= h(t('close.intro')) ?></p>
<p><a href="<?= h(url('account/close.php?export=1')) ?>"><?= h(t('close.export_link')) ?></a>
&middot; <a href="<?= h(url('account/close.php')) ?>"><?= h(t('close.close_heading')) ?></a></p>

<h2><?= h(t('totp.heading')) ?></h2>
<p><?= h(t('totp.intro')) ?></p>
<p><a href="<?= h(url('account/security.php')) ?>"><?= h(t('totp.open')) ?></a></p>


<h2><?= h(t('api.heading')) ?></h2>
<p><?= h(t('api.intro')) ?></p>
<p><a href="<?= h(url('account/api.php')) ?>"><?= h(t('api.open')) ?></a></p>

<?php
/*
 * The open platform entry. It is written inline rather than through t() on purpose: adding keys to the catalogues
 * would make every other language look "incomplete" until they were all translated, and this one section is worth
 * less than that noise. English and Chinese, like the partners page.
 */
$fdZh = function_exists('is_zh') && is_zh(); ?>

<?php
/*
 * Which interface is in force, in one line. The full explanation and the switch live on
 * account/theme.php; this is here so nobody has to guess why the site looks different elsewhere.
 */
$fdUiNow  = function_exists('theme_active') ? theme_active() : 'classic';
$fdUiName = function_exists('theme_label') ? theme_label($fdUiNow) : $fdUiNow;
?>
<h2><?= h($fdZh ? '界面' : 'Interface') ?></h2>
<p><?= $fdZh ? '你正在使用：' : 'You are using: ' ?><strong><?= h($fdUiName) ?></strong></p>
<p><a href="<?= h(url('account/theme.php')) ?>"><?= h($fdZh ? '切换界面（现代 / 经典）' : 'Switch interface (Modern / Classic)') ?></a></p>

<h2><?= h($fdZh ? '关联账户' : 'Linked accounts') ?></h2>
<?php
$fdConn = db_one('SELECT github_login, github_id, nodeloc_id, nodeloc_email FROM users WHERE id = ?', [(int)current_user()['id']]) ?? [];
$fdGhOn = trim((string)($fdConn['github_id'] ?? '')) !== '';
$fdNlOn = trim((string)($fdConn['nodeloc_id'] ?? '')) !== '';
?>
<p><?= h($fdZh
    ? '把 GitHub 或 NodeLoc 账户绑定到这里，下次就能一键登录，不用再输密码。'
    : 'Link a GitHub or NodeLoc account to sign in with one click instead of typing a password.') ?></p>
<p class="small">
  GitHub：
  <?php if ($fdGhOn): ?>
    <span class="ok"><?= h($fdZh ? '已绑定' : 'linked') ?></span>
    <code><?= h((string)($fdConn['github_login'] ?? '')) ?></code>
  <?php else: ?>
    <?= h($fdZh ? '未绑定' : 'not linked') ?>
  <?php endif; ?>
  &middot; NodeLoc：
  <?php if ($fdNlOn): ?>
    <span class="ok"><?= h($fdZh ? '已绑定' : 'linked') ?></span>
    <code><?= h((string)($fdConn['nodeloc_email'] ?? '')) ?></code>
  <?php else: ?>
    <?= h($fdZh ? '未绑定' : 'not linked') ?>
  <?php endif; ?>
</p>
<p><a href="<?= h(url('account/connections.php')) ?>"><?= h($fdZh ? '管理关联账户（绑定 / 解绑）' : 'Manage linked accounts (link / unlink)') ?></a></p>

<h2><?= h($fdZh ? '开放平台' : 'Open platform') ?></h2>
<p><?= h($fdZh
    ? '让别的网站用「freedns.my 账号登录」，并读取你允许的域名、解析记录或邮箱。你的密码永远不会交给对方，你可以随时断开。'
    : 'Let other sites sign users in with a freedns.my account, and read the names, records or mailboxes you '
      . 'allow. Your password is never handed over, and you can cut any of them off.') ?></p>
<p><a href="<?= h(url('account/apps.php')) ?>"><?= h($fdZh ? '管理开放平台与已连接的应用' : 'Manage the open platform and connected applications') ?></a>
&middot; <a href="<?= h(url('developers.php')) ?>"><?= h($fdZh ? '开发者文档（英文）' : 'Documentation for developers') ?></a></p>

<h2><?= h(t('ddns.heading')) ?></h2>
<p><?= h(t('ddns.intro')) ?></p>
<p><a href="<?= h(url('account/ddns.php')) ?>"><?= h(t('ddns.open')) ?></a></p>

<h2><?= h(t('chat.heading')) ?></h2>
<p><?= h(t('chat.intro')) ?></p>
<p><a href="<?= h(url('chat.php')) ?>"><?= h(t('chat.heading')) ?></a>
<?php $chatThread = chat_table_ready() ? chat_thread_for_user($user, false) : null; ?>
<?= ($chatThread !== null && (int)$chatThread['unread_user'] > 0)
    ? ' &middot; <span class="err">' . (int)$chatThread['unread_user'] . '</span>' : '' ?></p>


<h2><?= h(t('ns.heading')) ?></h2>
<p><?= h(t('ns.intro')) ?></p>
<p><a href="<?= h(url('account/nameservers.php')) ?>"><?= h(t('ns.open')) ?></a></p>

<h2><?= h(t('market.mine_heading')) ?></h2>
<p><?= h(t('market.mine_intro')) ?></p>
<p><a href="<?= h(url('account/market.php')) ?>"><?= h(t('market.new_heading')) ?></a>
&middot; <a href="<?= h(url('market.php')) ?>"><?= h(t('market.heading')) ?></a></p>

<h2><?= h(t('transfer.heading')) ?></h2>
<p><?= t('transfer.intro') ?></p>
<p><a href="<?= h(url('account/transfers.php')) ?>"><?= h(t('transfer.new_heading')) ?></a>
<?php $myTickets = transfer_list_for_email((string)$user['email']); ?>
<?= $myTickets === [] ? '' : '&middot; ' . h(t('transfer.mine')) . ' (' . count($myTickets) . ')' ?></p>

<p>
<a href="<?= h(url('account/profile.php')) ?>"><?= h(t('account.profile_heading')) ?></a> &middot;
<a href="<?= h(url('account/logout.php')) ?>"><?= h(t('nav.signout')) ?></a>
</p>
<?php
page_footer();
