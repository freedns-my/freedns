<?php
declare(strict_types=1);

/**
 * freedns.my - the user console: every name of this account in one place.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';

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

$pendingVerification = trim((string)($user['verify_token'] ?? '')) !== '';
$fdIsVc = theme_active() === 'vc';
$preview = fd_console_preview_active() && function_exists('fd_console_preview_overview');

if ($fdIsVc && !$preview) {
    member_workspace_assets();
    $list = member_portfolio($user, member_portfolio_filter([]), 5);
    $events = member_dashboard_activity($user);
    $queued = (int)db_value("SELECT COUNT(*) FROM change_requests c JOIN domains d ON d.id = c.domain_id
        WHERE " . member_holder_scope() . " AND c.status = 'pending'", member_holder_args($user), 0);
    $merchant = user_is_merchant($user);
    $legacy = user_policy_permanent($user);
    $quota = quota_for_email((string)$user['email']);
    $api = $merchant ? fd_api_rate_usage($user) : [];
    $title = $merchant ? 'member.merchant' : 'account.console_heading';
    page_header(t($title));
    ?>
    <div class="fd-workspace fd-dashboard">
      <header class="fd-work-head">
        <div><p class="fd-work-kicker"><?= h(t($title)) ?></p>
          <h1><?= h(t('member.welcome', (string)$user['username'])) ?></h1>
          <p class="fd-work-hint"><?= h(t('member.workspace_intro')) ?></p>
        </div>
        <a class="btn btn-primary" href="<?= h(url('account/new-domain.php')) ?>"><?= h(t('nav.request')) ?></a>
      </header>
      <?php if ($pendingVerification): ?>
        <p class="msg info"><?= h(t('account.email_unverified', (string)$user['email'])) ?></p>
      <?php endif; ?>
      <dl class="fd-work-metrics">
        <div><dt><?= h(t('account.my_domains')) ?></dt><dd><a href="<?= h(url('account/domains.php')) ?>"><?= $list['total'] ?></a></dd></div>
        <div><dt><?= h(status_text('active')) ?></dt><dd><a href="<?= h(url('account/domains.php?status=active')) ?>"><?= $list['counts']['active'] ?? 0 ?></a></dd></div>
        <div><dt><?= h(t('status.records')) ?></dt><dd><?= $list['records'] ?></dd></div>
        <div><dt><?= h(t('account.col_change')) ?></dt><dd><?= $queued ?></dd></div>
      </dl>
      <div class="fd-work-split">
        <div>
          <section class="fd-work-panel" aria-labelledby="workspace-names">
            <div class="fd-work-section-head">
              <h2 id="workspace-names"><?= h(t('account.my_domains')) ?></h2>
              <a href="<?= h(url('account/domains.php')) ?>"><?= h(t('member.view_all', $list['total'])) ?></a>
            </div>
            <?php if (!$list['rows']): ?>
              <p><?= h(t('member.empty')) ?></p>
              <a href="<?= h(url('account/new-domain.php')) ?>"><?= h(t('nav.request')) ?></a>
            <?php else: ?>
              <form class="fd-work-search" method="get" action="<?= h(url('account/domains.php')) ?>">
                <label for="dashboard-query"><?= h(t('list.search')) ?></label>
                <div><input id="dashboard-query" name="q" type="search" maxlength="190" spellcheck="false">
                  <button type="submit" class="btn btn-outline"><?= h(t('list.search_btn')) ?></button></div>
              </form>
              <ul class="fd-recent-domains">
                <?php foreach ($list['rows'] as $item): $state = (string)$item['status']; $gate = domain_renewal_gate($item); ?>
                <li>
                  <div><a class="fd-domain-link" href="<?= h(url('account/manage.php?id=' . (int)$item['id'])) ?>"><bdi><?= h((string)$item['name']) ?></bdi></a>
                    <p class="fd-work-hint"><?= h(t('status.records')) ?>: <?= (int)$item['record_count'] ?>
                      &middot; <?= h(t('account.col_change')) ?>: <?= (int)$item['change_count'] ?>
                      &middot; <?= h(member_expiry_text($item)) ?></p>
                    <?php if ($gate['reason'] === 'cooldown' && in_array($state, ['active','suspended'], true)): ?>
                      <span class="small"><?= h(t('member.next_renewal', $gate['next_at'])) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="fd-recent-state"><span class="vc-pill <?= member_status_class($state) ?>"><?= h(status_text($state)) ?></span>
                    <?php if ($gate['ok'] && in_array($state, ['active','suspended'], true)): ?>
                    <form method="post" action="<?= h(url('account/domains.php')) ?>">
                      <?= csrf_field() ?><input type="hidden" name="action" value="renew">
                      <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                      <button type="submit" class="btn btn-outline btn-sm" aria-label="<?= h(t('member.renew_named', (string)$item['name'])) ?>"><?= h(t('member.renew')) ?></button>
                    </form>
                    <?php endif; ?>
                  </div>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </section>
          <section class="fd-work-panel" aria-labelledby="recent-activity">
            <h2 id="recent-activity"><?= h(t('member.activity')) ?></h2>
            <?php if ($events === []): ?><p><?= h(t('member.no_activity')) ?></p>
            <?php else: ?><ol class="fd-work-feed">
              <?php foreach ($events as $event): ?><li>
                <strong><?= h($event['label']) ?></strong>
                <span><?= h(format_date($event['when'])) ?>
                  <?php if ($event['status'] !== ''): ?> &middot; <?= h(status_text($event['status'])) ?><?php endif; ?>
                </span>
              </li><?php endforeach; ?>
            </ol><?php endif; ?>
          </section>
        </div>
        <aside>
          <section class="fd-work-panel">
            <h2><?= h(t('account.profile_heading')) ?></h2>
            <dl class="fd-work-facts">
              <div><dt><?= h(t('account.username')) ?></dt><dd><?= h((string)$user['username']) ?></dd></div>
              <div><dt><?= h(t('account.email')) ?></dt><dd><?= h((string)$user['email']) ?></dd></div>
              <div><dt><?= h(t('member.verification')) ?></dt><dd><?= h($pendingVerification ? status_text('pending') : t('member.verified')) ?></dd></div>
              <div><dt><?= h(t('account.member_since')) ?></dt><dd><?= h(format_date((string)$user['created_at'])) ?></dd></div>
              <div><dt><?= h(t('account.last_login')) ?></dt><dd><?= h(format_date($user['last_login_at'])) ?></dd></div>
            </dl>
          </section>
          <?php if (!$legacy): ?>
          <section class="fd-work-panel">
            <h2><?= h(t('shop.current')) ?></h2>
            <p><strong><?= h(!empty($quota['unlimited']) ? t('member.unlimited') : t('member.allowance', (int)$quota['used'], (int)$quota['limit'])) ?></strong></p>
            <a href="<?= h(url('account/upgrade.php')) ?>"><?= h(t('member.quota_settings')) ?></a>
          </section>
          <?php endif; ?>
          <?php if ($merchant): ?>
          <section class="fd-work-panel">
            <h2><?= h(t('member.merchant')) ?></h2><p><?= h(t('member.merchant_terms')) ?></p>
            <dl class="fd-work-facts">
              <div><dt><?= h(t('member.api_limit')) ?></dt><dd><?= (int)$api['limit'] ?></dd></div>
              <div><dt><?= h(t('member.api_usage')) ?></dt><dd><?= (int)$api['hits'] ?></dd></div>
              <div><dt><?= h(t('member.api_remaining')) ?></dt><dd><?= (int)$api['remaining'] ?></dd></div>
            </dl>
            <a href="<?= h(url('account/developer.php')) ?>"><?= h(t('member.developer')) ?></a>
          </section>
          <?php endif; ?>
        </aside>
      </div>
      <section class="fd-work-panel">
        <h2><?= h(t('account.what_now')) ?></h2>
        <ul class="fd-work-shortcuts">
          <?php
          $links = [
              'account/profile.php' => 'account.profile_heading',
              'account/password.php' => user_has_password($user) ? 'account.change_password' : 'account.reset_heading',
              'account/security.php' => 'totp.heading', 'account/api.php' => 'api.heading',
              'account/nameservers.php' => 'ns.heading', 'account/connections.php' => 'member.linked_accounts',
              'account/apps.php' => 'member.apps', 'account/ddns.php' => 'ddns.heading',
              'account/transfers.php' => 'transfer.heading', 'account/theme.php' => 'member.theme', 'chat.php' => 'chat.heading',
              'account/shared.php' => 'share.heading', 'account/messages.php' => 'member.messages',
              'account/market.php' => 'market.mine_heading', 'account/logout.php' => 'nav.signout',
          ];
          foreach ($links as $href => $key): ?>
            <li><a href="<?= h(url($href)) ?>"><?= h(t($key)) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <section class="fd-work-panel" id="account-export">
        <h2><?= h(t('account.export_heading')) ?></h2><p class="fd-work-hint"><?= h(t('member.export_help')) ?></p>
        <div class="fd-work-actions">
          <a class="btn btn-outline" href="<?= h(url('account/export.php?format=spreadsheet')) ?>"><?= h(t('member.export_csv')) ?></a>
          <a class="btn btn-outline" href="<?= h(url('account/export.php?format=json')) ?>"><?= h(t('member.export_json')) ?></a>
        </div>
      </section>
    </div>
    <?php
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

/* Preview console: a lighter dashboard with only registration, changes, name servers and the names. */
if ($preview) {
    page_header(t('account.console_heading'));
    echo fd_console_preview_overview($user, $domains, $counts);
    page_footer();
    exit;
}

page_header(t('account.console_heading'));
?>
<?php $fdZhC = function_exists('lang') && is_zh(); ?>
<?php /* The five-item menu hides the rest; the console surfaces it here. */ ?>
<p class="small">
  <strong><?= h($fdZhC ? '我的域名' : 'My names') ?></strong>
  &middot; <a href="<?= h(url('account/domains.php')) ?>"><?= h($fdZhC ? '更改解析记录' : 'Edit records') ?></a>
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
    <a href="<?= h(url('account/domains.php?status=' . urlencode((string)$fdSt))) ?>"><?= h(status_text((string)$fdSt)) ?></a>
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
<p><a href="<?= h(url('account/theme.php')) ?>"><?= h($fdZh ? '切换界面（现代 / UI 2.0 / 极简 / 经典）' : 'Switch interface (Modern / UI 2.0 / Minimal / Classic)') ?></a></p>

<h2><?= h($fdZh ? '关联账户' : 'Linked accounts') ?></h2>
<?php
$fdConn = $user;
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
    ? '让别的网站用「freedns.my 账号登录」，并读取你允许的域名与解析记录。你的密码永远不会交给对方，你可以随时断开。'
    : 'Let other sites sign users in with a freedns.my account, and read the names or records you '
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
