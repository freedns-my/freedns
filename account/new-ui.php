<?php
declare(strict_types=1);

/**
 * freedns.my - NEW UI: a Cloudflare-style visual prototype, reachable from Preview.
 *
 * This page is deliberately self-contained: it does not use the site header/footer or the vc theme.
 * The data is demo data matching the reference screenshots (account home, domains, zone overview,
 * DNS records). Links inside the prototype show the different screens; the add/edit record dialog
 * works against the demo table so the interaction can be reviewed. Nothing is written to the DB.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

/*
 * NEW UI is hidden from Preview for now. Only the operator's accounts and administrators may open
 * this page directly; everybody else is sent back to the normal console without any mention of it.
 * The allow-list lives in fd_console_new_allowed() (inc/console-preview.php).
 */
$preUser = function_exists('current_user') ? current_user() : null;
$canNew  = $preUser !== null && function_exists('fd_console_new_allowed') && fd_console_new_allowed($preUser);
if (!$canNew) {
    if ($preUser === null) {
        require_user();   // sign in first; the allow-list is checked again after signing in
    }
    if (function_exists('flash')) {
        flash(function_exists('is_zh') && is_zh()
            ? '这个页面目前不可用。'
            : 'That page is not available right now.', 'info');
    }
    redirect(url('account/index.php?console=full'));
}

if (function_exists('fd_console_force_new_mode')) {
    fd_console_force_new_mode();
}

$user = require_user();
require_once FD_INC . '/cf-new-ui.php';

$zh     = function_exists('is_zh') && is_zh();
$view   = strtolower(trim((string)($_GET['view'] ?? 'home')));
if (!in_array($view, ['home', 'domains', 'zone', 'dns'], true)) {
    $view = 'home';
}
$domains = cf_ui_demo_domains();
$wanted  = strtolower(trim((string)($_GET['domain'] ?? '')));
$domainRow = cf_ui_demo_domain($wanted) ?? cf_ui_demo_domain('201491.xyz') ?? $domains[0];
$domain    = (string)$domainRow['name'];
$accountName = '3008@live.cn';

$T = static fn(string $en, string $zhText): string => $zh ? $zhText : $en;

$assetsBase = rtrim(app_base_url(), '/') . '/assets';
$asset = static function (string $file) use ($assetsBase): string {
    $path = FD_ROOT . '/assets/' . $file;
    return $assetsBase . '/' . $file . (is_file($path) ? '?v=' . (int)filemtime($path) : '');
};
$logoUrl = $asset('cf-logo.svg');
$cssUrl  = $asset('theme-cf-new.css');
$jsUrl   = $asset('cf-new-ui.js');

$to = static function (string $targetView, ?string $targetDomain = null) use ($domain): string {
    $q = ['view' => $targetView];
    if ($targetDomain !== null && in_array($targetView, ['zone', 'dns'], true)) {
        $q['domain'] = $targetDomain;
    }
    return '?' . http_build_query($q);
};
$toZone = $to('zone', $domain);
$toDns  = $to('dns', $domain);

$altLangBase = $zh ? rtrim(app_base_url(), '/') . '/account/new-ui.php' : rtrim(app_base_url(), '/') . '/zh/account/new-ui.php';
$altLangQuery = ['console' => 'new', 'view' => $view];
if (in_array($view, ['zone', 'dns'], true)) {
    $altLangQuery['domain'] = $domain;
}
$altLangHref = $altLangBase . '?' . http_build_query($altLangQuery);

$exitFull     = url('account/index.php?console=full');
$exitPreview  = url('account/index.php?console=preview');
$logoutUrl    = url('account/logout.php');
$previewSwitch = function_exists('fd_preview_switcher_html') ? fd_preview_switcher_html() : '';

$title = $T('Account home', '帐户主页') . " | {$accountName}'s Account | Cloudflare";
if ($view === 'domains') {
    $title = $T('Domains', '域名') . ' | ' . $T('Overview', '概览') . " | {$accountName}'s Account | Cloudflare";
} elseif ($view === 'zone') {
    $title = "{$domain} | {$domain} | {$accountName}'s Account | Cloudflare";
} elseif ($view === 'dns') {
    $title = 'DNS | ' . $T('Records', '记录') . " | {$domain} | {$accountName}'s Account | Cloudflare";
}

$copyrightYear = date('Y');

$footer = static function () use ($T, $zh): string {
    ob_start();
    ?>
    <footer class="cf-footer">
      <div class="cf-footer-links">
        <a href="#" data-demo><?= h($T('Support', '支持')) ?></a>
        <a href="#" data-demo><?= h($T('System status', '系统状态')) ?></a>
        <a href="#" data-demo><?= h($T('Careers', '招聘')) ?></a>
        <a href="#" data-demo><?= h($T('Terms of use', '使用条款')) ?></a>
        <a href="#" data-demo><?= h($T('Report security issues', '报告安全问题')) ?></a>
        <a href="#" data-demo><?= h($T('Privacy policy', '隐私政策')) ?></a>
        <a href="#" data-demo class="cf-cookie-link"><span class="cf-cookie-pill" aria-hidden="true"><i>✓</i><i>×</i></span><?= h($T('Cookie preferences', 'Cookie 偏好设置')) ?></a>
        <span class="cf-copy">© 2026 Cloudflare, Inc.</span>
      </div>
    </footer>
    <?php
    return ob_get_clean();
};

$topbar = static function () use ($view, $domain, $domains, $zh, $T, $logoUrl, $previewSwitch, $accountName, $exitFull, $exitPreview, $logoutUrl, $altLangHref, $to): string {
    $isHome = $view === 'home';
    $zoneSwitch = '';
    if (in_array($view, ['zone', 'dns'], true)) {
        ob_start();
        ?>
        <details class="cf-zone-switch">
          <summary aria-label="<?= h($T('Switch domain', '切换域名')) ?>">
            <span class="cf-zone-star" aria-hidden="true"><?= cf_ui_icon('star') ?></span>
            <span class="cf-zone-name"><?= h($domain) ?></span>
            <span class="cf-free-pill">free</span>
            <span class="cf-zone-caret" aria-hidden="true"><?= cf_ui_icon('chevron-down') ?></span>
          </summary>
          <div class="cf-pop cf-zone-menu">
            <div class="cf-pop-title"><?= h($T('Domains', '域名')) ?></div>
            <?php foreach ($domains as $d): ?>
              <a href="<?= h($to('zone', (string)$d['name'])) ?>"<?= strcasecmp((string)$d['name'], $domain) === 0 ? ' class="is-current"' : '' ?>>
                <span class="cf-zone-menu-dot cf-dot-<?= h((string)$d['status']) ?>"></span>
                <span><?= h((string)$d['name']) ?></span>
                <?php if (strcasecmp((string)$d['name'], $domain) === 0): ?><span class="cf-zone-check" aria-hidden="true"><?= cf_ui_icon('check') ?></span><?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
        </details>
        <?php
        $zoneSwitch = ob_get_clean();
    }
    ob_start();
    ?>
    <header class="cf-topbar<?= $isHome ? ' is-home' : '' ?>">
      <div class="cf-topbar-left">
        <?php if (!$isHome): ?><button type="button" class="cf-mobile-menu" id="cf-mobile-menu" aria-label="<?= h($T('Open navigation', '展开导航')) ?>"><?= cf_ui_icon('panel') ?></button><?php endif; ?>
        <?= $zoneSwitch ?>
      </div>
      <div class="cf-topbar-right">
        <?= $previewSwitch ?>
        <a class="cf-top-action" href="#" data-demo="<?= h($T('DEMO: AI assistant is not part of this prototype.', '演示原型：AI 助手尚未接入。')) ?>">
          <?= cf_ui_icon('sparkles') ?><span class="cf-action-label"><?= h($T('Ask AI', '询问 AI')) ?></span>
        </a>
        <a class="cf-top-action" href="#" data-demo="<?= h($T('DEMO: Support is not part of this prototype.', '演示原型：支持入口尚未接入。')) ?>">
          <?= cf_ui_icon('help') ?><span class="cf-action-label"><?= h($T('Support', '支持')) ?></span>
        </a>
        <button type="button" class="cf-icon-btn" aria-label="<?= h($T('Notifications', '通知')) ?>" data-demo="<?= h($T('DEMO: Notifications are not part of this prototype.', '演示原型：通知中心尚未接入。')) ?>"><?= cf_ui_icon('bell') ?></button>
        <div class="cf-usermenu-wrap">
          <button type="button" class="cf-icon-btn cf-user-btn" id="cf-user-btn" aria-haspopup="true" aria-expanded="false" aria-label="<?= h($T('Account menu', '账户菜单')) ?>"><?= cf_ui_icon('user') ?></button>
          <div class="cf-pop cf-user-menu" id="cf-user-menu" hidden>
            <div class="cf-user-head">
              <span class="cf-user-avatar">3</span>
              <div><strong><?= h($accountName) ?></strong><small><?= h($T('Default account', '默认账户')) ?></small></div>
            </div>
            <a href="<?= h($altLangHref) ?>"><?= h($T('切换到中文', 'Switch to English')) ?></a>
            <a href="<?= h($exitPreview) ?>"><?= h($T('Back to the Preview console', '返回 Preview 简洁版')) ?></a>
            <a href="<?= h($exitFull) ?>"><?= h($T('Back to full dashboard', '返回完整版')) ?></a>
            <a href="<?= h($logoutUrl) ?>" class="cf-user-signout"><?= h($T('Sign out', '退出登录')) ?></a>
          </div>
        </div>
      </div>
    </header>
    <?php
    return ob_get_clean();
};

$sec = static fn(string $icon, string $label, ?string $href, bool $active = false, string $demo = ''): string => '';
$railItems = [
    ['search',  $T('Search', '搜索'),           $to('home'),              false, ''],
    ['home',    $T('Account home', '帐户主页'),  $to('home'),              false, ''],
    ['clock',   $T('Recents', '最近访问'),       $to('zone', $domain),     false, ''],
    ['globe',   $T('Domains', '域名'),          $to('domains'),           $view === 'domains', ''],
    ['chart',   $T('Analytics', '分析'),         $toZone,                  $view === 'zone', ''],
    ['shield',  $T('Security', '安全'),          null,                     false, 'DEMO: Security is not part of this prototype.'],
    ['zap',     $T('Speed', '速度'),             null,                     false, 'DEMO: Speed is not part of this prototype.'],
    ['network', $T('DNS', 'DNS'),                $toDns,                   $view === 'dns', ''],
    ['layers',  $T('Workers', 'Workers'),        null,                     false, 'DEMO: Workers are not part of this prototype.'],
    ['lock',    $T('SSL/TLS', 'SSL/TLS'),        null,                     false, 'DEMO: SSL/TLS is not part of this prototype.'],
    ['database',$T('Storage', '存储'),           null,                     false, 'DEMO: Storage is not part of this prototype.'],
    ['play',    $T('Stream', 'Stream'),          null,                     false, 'DEMO: Stream is not part of this prototype.'],
    ['radio',   $T('Realtime', 'Realtime'),      null,                     false, 'DEMO: Realtime is not part of this prototype.'],
    ['image',   $T('Images', 'Images'),          null,                     false, 'DEMO: Images is not part of this prototype.'],
    ['folder',  $T('Pages', 'Pages'),            null,                     false, 'DEMO: Pages is not part of this prototype.'],
    ['grid',    $T('Apps', '应用'),              null,                     false, 'DEMO: Apps is not part of this prototype.'],
    ['wrench',  $T('Tools', '工具'),             null,                     false, 'DEMO: Tools is not part of this prototype.'],
    ['rocket',  $T('Speed test', '速度测试'),    null,                     false, 'DEMO: Speed test is not part of this prototype.'],
    ['transfer',$T('Transfers', '转移'),         null,                     false, 'DEMO: Transfers are not part of this prototype.'],
    ['settings',$T('Settings', '设置'),          null,                     false, 'DEMO: Settings are not part of this prototype.'],
];

$groupDefs = [
    ['id' => 'observability', 'icon' => 'chart', 'label' => $T('Observability', 'Observability'), 'badge' => $T('New', '新'), 'open' => false, 'items' => [
        [$T('Analytics', 'Analytics'), $toZone],
        [$T('Logs', '日志'), null, 'DEMO: Logs are not part of this prototype.'],
    ]],
    ['id' => 'compute', 'icon' => 'layers', 'label' => $T('Compute', '计算'), 'badge' => '', 'open' => false, 'items' => [
        [$T('Workers', 'Workers'), null, 'DEMO: Workers are not part of this prototype.'],
        [$T('Pages', 'Pages'), null, 'DEMO: Pages are not part of this prototype.'],
    ]],
    ['id' => 'ai', 'icon' => 'sparkles', 'label' => 'AI', 'badge' => '', 'open' => false, 'items' => [
        [$T('AI Gateway', 'AI 网关'), null, 'DEMO: AI Gateway is not part of this prototype.'],
        [$T('Workers AI', 'Workers AI'), null, 'DEMO: Workers AI is not part of this prototype.'],
    ]],
    ['id' => 'storage', 'icon' => 'database', 'label' => $T('Storage & databases', '存储和数据库'), 'badge' => '', 'open' => false, 'items' => [
        ['R2', null, 'DEMO: R2 is not part of this prototype.'],
        ['D1', null, 'DEMO: D1 is not part of this prototype.'],
        ['KV', null, 'DEMO: KV is not part of this prototype.'],
    ]],
    ['id' => 'media', 'icon' => 'image', 'label' => 'Images & Stream', 'badge' => '', 'open' => false, 'items' => [
        ['Images', null, 'DEMO: Images is not part of this prototype.'],
        ['Stream', null, 'DEMO: Stream is not part of this prototype.'],
    ]],
    ['id' => 'realtime', 'icon' => 'radio', 'label' => 'Realtime', 'badge' => '', 'open' => false, 'items' => [
        [$T('Durable Objects', 'Durable Objects'), null, 'DEMO: Durable Objects are not part of this prototype.'],
    ]],
    ['id' => 'appsec', 'icon' => 'shield', 'label' => $T('Application security', '应用程序安全'), 'badge' => '', 'open' => false, 'items' => [
        ['WAF', null, 'DEMO: WAF is not part of this prototype.'],
        ['Bot Management', null, 'DEMO: Bot Management is not part of this prototype.'],
    ]],
    ['id' => 'zerotrust', 'icon' => 'lock', 'label' => 'Zero Trust', 'badge' => '', 'open' => false, 'items' => [
        ['Access', null, 'DEMO: Access is not part of this prototype.'],
        ['Gateway', null, 'DEMO: Gateway is not part of this prototype.'],
    ]],
    ['id' => 'network', 'icon' => 'network', 'label' => $T('Networking', '联网'), 'badge' => '', 'open' => false, 'items' => [
        ['DNS', $toDns],
        ['Tunnels', null, 'DEMO: Tunnels are not part of this prototype.'],
    ]],
];

$recentLinks = [
    ['dns',  $T('Records', '记录'),  '201491.xyz / DNS',                '201491.xyz'],
    ['zone', $T('Overview', '概览'), $T('Domain', '域名') . ' 201491.xyz', '201491.xyz'],
    ['dns',  $T('Records', '记录'),  'freedns.my / DNS',                 'freedns.my'],
    ['zone', $T('Overview', '概览'), $T('Domain', '域名') . ' freedns.my', 'freedns.my'],
];
$drawerRecents = [];
foreach ($recentLinks as [$rv, $rt, $rs, $rd]) {
    $drawerRecents[] = [$rv, $rt, $rs, $rd];
}

$sidebar = static function () use ($view, $domain, $railItems, $groupDefs, $drawerRecents, $T, $zh, $logoUrl, $to, $toZone, $toDns, $recentLinks): string {
    ob_start();
    ?>
    <aside class="cf-rail" aria-label="<?= h($T('Primary navigation', '主导航')) ?>">
      <button type="button" class="cf-rail-logo" id="cf-sidebar-open" title="<?= h($T('Open navigation', '展开导航')) ?>" aria-label="<?= h($T('Open navigation', '展开导航')) ?>">
        <img src="<?= h($logoUrl) ?>" alt="Cloudflare" width="38" height="38">
      </button>
      <nav class="cf-rail-nav">
        <?php if (in_array($view, ['zone', 'dns'], true)): ?>
          <a class="cf-rail-btn cf-rail-back" href="<?= h($to('domains')) ?>" title="<?= h($T('Back to domains', '返回域名列表')) ?>" aria-label="<?= h($T('Back', '返回')) ?>"><?= cf_ui_icon('arrow-left') ?></a>
        <?php endif; ?>
        <?php foreach ($railItems as [$icon, $label, $href, $active, $demo]): ?>
          <?php if ($href !== null): ?>
            <a class="cf-rail-btn<?= $active ? ' is-active' : '' ?>" href="<?= h($href) ?>" title="<?= h($label) ?>" aria-label="<?= h($label) ?>"><?= cf_ui_icon($icon) ?></a>
          <?php else: ?>
            <button type="button" class="cf-rail-btn" data-demo="<?= h($demo) ?>" title="<?= h($label) ?>" aria-label="<?= h($label) ?>"><?= cf_ui_icon($icon) ?></button>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
      <button type="button" class="cf-rail-btn cf-rail-toggle" id="cf-rail-toggle" title="<?= h($T('Open navigation', '展开导航')) ?>" aria-label="<?= h($T('Open navigation', '展开导航')) ?>"><?= cf_ui_icon('panel') ?></button>
    </aside>

    <div class="cf-sidebar-scrim" id="cf-sidebar-scrim" hidden></div>

    <aside class="cf-drawer" id="cf-drawer" aria-label="<?= h($T('Account navigation', '账户导航')) ?>" aria-hidden="true">
      <div class="cf-drawer-head">
        <a class="cf-drawer-logo" href="<?= h($to('home')) ?>" title="<?= h($T('Account home', '帐户主页')) ?>"><img src="<?= h($logoUrl) ?>" alt="Cloudflare" width="40" height="40"></a>
        <button type="button" class="cf-drawer-account" data-demo="<?= h($T('DEMO: This account switcher is only visual.', '演示原型：账户切换仅为界面展示。')) ?>">
          <span><?= h($T('Default account', '默认账户')) ?></span>
          <span class="cf-drawer-account-carets" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span>
        </button>
        <button type="button" class="cf-drawer-close" id="cf-sidebar-close" aria-label="<?= h($T('Close navigation', '收起导航')) ?>"><?= cf_ui_icon('panel') ?></button>
      </div>

      <label class="cf-quick-search">
        <span class="cf-quick-search-icon" aria-hidden="true"><?= cf_ui_icon('search') ?></span>
        <input type="search" id="cf-quick-search" placeholder="<?= h($T('Quick search...', '快速搜索...')) ?>" autocomplete="off">
        <kbd>Ctrl K</kbd>
      </label>

      <nav class="cf-drawer-nav">
        <a class="cf-dnav-link cf-dnav-top" href="<?= h($to('home')) ?>">
          <?= cf_ui_icon('home') ?><span><?= h($T('Account home', '帐户主页')) ?></span>
        </a>

        <div class="cf-dnav-group is-open" data-group="recents">
          <button type="button" class="cf-dnav-group-btn" aria-expanded="true">
            <?= cf_ui_icon('clock') ?><span><?= h($T('Recents', '最近访问')) ?></span><?= cf_ui_icon('chevron-down', 'cf-dnav-caret') ?>
          </button>
          <div class="cf-dnav-sub cf-dnav-recents">
            <?php foreach ($drawerRecents as [$rv, $rt, $rs, $rd]): ?>
              <?php
              $href = $to($rv, $rd);
              $sub  = $rs;
              $title = $rt;
              ?>
              <a class="cf-recent" href="<?= h($href) ?>" data-nav-text="<?= h($title . ' ' . $sub . ' ' . $rd) ?>">
                <span class="cf-recent-title"><?= h($title) ?></span>
                <span class="cf-recent-sub"><?= h($sub) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="cf-dnav-group is-open" data-group="domains">
          <button type="button" class="cf-dnav-group-btn" aria-expanded="true">
            <?= cf_ui_icon('globe') ?><span><?= h($T('Domains', '域名')) ?></span><?= cf_ui_icon('chevron-down', 'cf-dnav-caret') ?>
          </button>
          <div class="cf-dnav-sub">
            <a href="<?= h($to('domains')) ?>" class="cf-dnav-sublink" data-nav-text="<?= h($T('Overview Domains', '概览 域名')) ?>"><?= h($T('Overview', '概览')) ?></a>
            <button type="button" class="cf-dnav-sublink" data-demo="<?= h($T('DEMO: Registering a new domain is not part of this prototype.', '演示原型：注册新域名尚未接入。')) ?>" data-nav-text="<?= h($T('Register', '注册')) ?>"><?= h($T('Register', '注册')) ?></button>
            <button type="button" class="cf-dnav-sublink" data-demo="<?= h($T('DEMO: Transfers are not part of this prototype.', '演示原型：域名转移尚未接入。')) ?>" data-nav-text="<?= h($T('Transfer', '转移')) ?>"><?= h($T('Transfer', '转移')) ?></button>
          </div>
        </div>

        <?php foreach ($groupDefs as $g): ?>
          <div class="cf-dnav-group<?= !empty($g['open']) ? ' is-open' : '' ?>" data-group="<?= h((string)$g['id']) ?>">
            <button type="button" class="cf-dnav-group-btn" aria-expanded="<?= !empty($g['open']) ? 'true' : 'false' ?>">
              <?= cf_ui_icon((string)$g['icon']) ?><span><?= h((string)$g['label']) ?></span>
              <?php if ((string)$g['badge'] !== ''): ?><em class="cf-new-badge"><?= h((string)$g['badge']) ?></em><?php endif; ?>
              <?= cf_ui_icon('chevron-down', 'cf-dnav-caret') ?>
            </button>
            <div class="cf-dnav-sub">
              <?php foreach ($g['items'] as $it): ?>
                <?php if (($it[1] ?? null) !== null): ?>
                  <a href="<?= h((string)$it[1]) ?>" class="cf-dnav-sublink" data-nav-text="<?= h((string)$it[0]) ?>"><?= h((string)$it[0]) ?></a>
                <?php else: ?>
                  <button type="button" class="cf-dnav-sublink" data-demo="<?= h((string)($it[2] ?? 'DEMO')) ?>" data-nav-text="<?= h((string)$it[0]) ?>"><?= h((string)$it[0]) ?></button>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>
          </div>
          <?php if ((string)$g['id'] === 'network'): ?>
          <?php endif; ?>
          <?php if ((string)$g['id'] === 'observability'): ?>
          <div class="cf-dnav-heading"><?= h($T('Build', '构建')) ?></div>
          <?php elseif ((string)$g['id'] === 'realtime'): ?>
          <div class="cf-dnav-heading"><?= h($T('Protect & connect', '保护与连接')) ?></div>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>

      <div class="cf-drawer-foot">
        <button type="button" class="cf-drawer-collapse" id="cf-sidebar-collapse" title="<?= h($T('Collapse navigation', '收起导航')) ?>" aria-label="<?= h($T('Collapse navigation', '收起导航')) ?>"><?= cf_ui_icon('panel') ?></button>
      </div>
    </aside>
    <?php
    return ob_get_clean();
};

?><!doctype html>
<html lang="<?= $zh ? 'zh-CN' : 'en' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= h($title) ?></title>
  <link rel="icon" href="<?= h($logoUrl) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= h($cssUrl) ?>">
</head>
<body class="cfui cfui-<?= h($view) ?><?= $zh ? ' cfui-zh' : '' ?> cfui-<?= $view === 'home' ? 'no-rail' : 'with-rail' ?>">
<div class="cf-app">
<?php
if ($view === 'home'):
    echo $topbar();
    $homeRecents = [
        ['dns',  $T('DNS / records', 'DNS / 记录'), '201491.xyz'],
        ['zone', $T('Domain / freedns.my', '域 / freedns.my'), 'freedns.my'],
        ['zone', $T('Domain / ddns.ge', '域 / ddns.ge'), 'ddns.ge'],
    ];
?>
  <main class="cf-home-main">
    <section class="cf-home-hero">
      <a class="cf-agent-pill" href="#" data-demo="<?= h($T('DEMO: Onboarding an agent is not part of this prototype.', '演示原型：智能体接入仅为界面展示。')) ?>">
        <span><?= h($T('Onboard your agent to Cloudflare', '将你的智能体接入 Cloudflare')) ?></span>
        <span class="cf-agent-icons" aria-hidden="true">
          <i class="cf-agent-ico cf-agent-ico-1">*</i><i class="cf-agent-ico cf-agent-ico-2"></i><i class="cf-agent-ico cf-agent-ico-3"></i><i class="cf-agent-ico cf-agent-ico-4"></i>
        </span>
      </a>
      <h1><?= h($T('Pick up where you left off.', '从上次中断的地方继续。')) ?></h1>
      <div class="cf-home-search-wrap">
        <span class="cf-home-search-icon" aria-hidden="true"><?= cf_ui_icon('search') ?></span>
        <input type="search" id="cf-home-search" placeholder="<?= h($T('Search', '搜索')) ?>" autocomplete="off" aria-label="<?= h($T('Search', '搜索')) ?>">
        <div class="cf-home-suggest" id="cf-home-suggest" hidden></div>
      </div>
    </section>

    <section class="cf-home-cols">
      <div class="cf-home-col">
        <div class="cf-home-col-head">
          <a href="<?= h($to('domains')) ?>" class="cf-home-col-title"><?= h($T('Domains', '域名')) ?> <span class="cf-home-count">20</span> <span class="cf-col-chev" aria-hidden="true"><?= cf_ui_icon('chevron-right') ?></span></a>
          <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
        </div>
        <?php foreach (array_slice($domains, 0, 3) as $d): ?>
          <a class="cf-home-row" href="<?= h($to('zone', (string)$d['name'])) ?>">
            <span class="cf-home-row-ico" aria-hidden="true"><?= cf_ui_icon('globe') ?></span>
            <span class="cf-home-row-label"><?= h((string)$d['name']) ?></span>
            <span class="cf-home-row-chev" aria-hidden="true"><?= cf_ui_icon('chevron-right') ?></span>
          </a>
        <?php endforeach; ?>
      </div>

      <div class="cf-home-col">
        <div class="cf-home-col-head">
          <span class="cf-home-col-title"><?= h($T('Workers', 'Workers')) ?> <span class="cf-col-chev" aria-hidden="true"><?= cf_ui_icon('chevron-right') ?></span></span>
          <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
        </div>
        <a class="cf-home-row" href="#" data-demo="<?= h($T('DEMO: Workers are not part of this prototype.', '演示原型：Workers 尚未接入。')) ?>">
          <span class="cf-home-row-ico" aria-hidden="true"><?= cf_ui_icon('rocket') ?></span>
          <span class="cf-home-row-label"><?= h($T('Ship something new', '部署新项目')) ?></span>
          <span class="cf-home-row-chev" aria-hidden="true"><?= cf_ui_icon('chevron-right') ?></span>
        </a>
      </div>

      <div class="cf-home-col">
        <div class="cf-home-col-head">
          <span class="cf-home-col-title"><?= h($T('Recents', '最近访问')) ?></span>
          <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
        </div>
        <?php foreach ($homeRecents as [$rv, $rl, $rd]): ?>
          <a class="cf-home-row" href="<?= h($to($rv, $rd)) ?>">
            <span class="cf-home-row-ico" aria-hidden="true"><?= cf_ui_icon('clock') ?></span>
            <span class="cf-home-row-label"><?= h($rl) ?></span>
            <span class="cf-home-row-chev" aria-hidden="true"><?= cf_ui_icon('chevron-right') ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    </section>

    <div class="cf-notice" id="cf-notice">
      <div class="cf-notice-text">
        <?php if ($zh): ?>
          我们正在更新标准<a href="#" data-demo>企业订阅协议<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>、<a href="#" data-demo>自助订阅协议（“SSA”）<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>和<a href="#" data-demo>隐私政策<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>，生效日期为 2027 年 1 月 15 日。你可以在<a href="#" data-demo>博客文章<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>中了解我们作出这些更改的原因。此更新不适用于采用定制协商条款的客户。
        <?php else: ?>
          We’re updating our standard <a href="#" data-demo>Enterprise Subscription Agreement<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>, <a href="#" data-demo>Self-Serve Subscription Agreement<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a> (“SSA”), and <a href="#" data-demo>Privacy Policy<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>, effective January 15, 2027. You can read more about why we made these changes in our <a href="#" data-demo>blog post<span class="cf-ext-ico" aria-hidden="true"><?= cf_ui_icon('external') ?></span></a>. This update does not apply to customers on custom negotiated terms.
        <?php endif; ?>
      </div>
      <button type="button" class="cf-notice-close" data-close-banner aria-label="<?= h($T('Dismiss', '关闭')) ?>"><?= cf_ui_icon('close') ?></button>
    </div>

    <section class="cf-analytics">
      <div class="cf-analytics-head">
        <h2>Analytics</h2>
        <div class="cf-analytics-tools">
          <button type="button" class="cf-pill-btn" data-demo="<?= h($T('DEMO: Time range selector is only visual.', '演示原型：时间范围选择仅为界面展示。')) ?>">
            <?= cf_ui_icon('calendar') ?><span><?= h($T('Last 24 hours', '过去 24 小时')) ?></span>
          </button>
          <button type="button" class="cf-tool-ico" data-demo="<?= h($T('DEMO: Add widget is only visual.', '演示原型：添加卡片仅为界面展示。')) ?>" aria-label="<?= h($T('Add widget', '添加卡片')) ?>"><?= cf_ui_icon('plus') ?></button>
          <button type="button" class="cf-tool-ico" data-demo="<?= h($T('DEMO: Refresh is only visual.', '演示原型：刷新仅为界面展示。')) ?>" aria-label="<?= h($T('Refresh', '刷新')) ?>"><?= cf_ui_icon('refresh') ?></button>
        </div>
      </div>

      <div class="cf-home-grid cf-home-grid-big">
        <article class="cf-home-card cf-home-card-requests">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('Requests total', '请求总数')) ?></div>
              <div class="cf-home-card-value">80k <span class="cf-trend cf-trend-down">↘ 24.5%</span></div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <div class="cf-home-card-chart cf-home-requests-chart">
            <img src="<?= h($asset('cf-new-requests.png')) ?>" alt="" loading="lazy">
          </div>
        </article>
        <article class="cf-home-card">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('Worker invocations', 'Worker 调用')) ?></div>
              <div class="cf-home-card-value">0</div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <?= cf_ui_empty_chart($zh) ?>
        </article>
      </div>

      <div class="cf-home-grid cf-home-grid-small">
        <article class="cf-home-card">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('Workers errors', 'Workers 错误')) ?></div>
              <div class="cf-home-card-value">0</div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <?= cf_ui_empty_chart($zh) ?>
        </article>
        <article class="cf-home-card cf-home-card-cache">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('Cache hit ratio', '缓存命中率')) ?></div>
              <div class="cf-home-card-value">19.07% <span class="cf-trend cf-trend-up">↗ 80.2%</span></div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <div class="cf-home-card-chart cf-home-cache-chart">
            <img src="<?= h($asset('cf-new-cache.png')) ?>" alt="" loading="lazy">
          </div>
        </article>
        <article class="cf-home-card">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('CPU time P90', 'CPU 时间 P90')) ?></div>
              <div class="cf-home-card-value">0 ms</div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <?= cf_ui_empty_chart($zh) ?>
        </article>
        <article class="cf-home-card">
          <div class="cf-home-card-head">
            <div class="cf-home-card-metric">
              <div class="cf-home-card-title"><?= h($T('Build minutes', '构建分钟数')) ?></div>
              <div class="cf-home-card-value">0</div>
            </div>
            <span class="cf-dots" aria-hidden="true"><?= cf_ui_icon('dots') ?></span>
          </div>
          <?= cf_ui_empty_chart($zh) ?>
        </article>
      </div>
    </section>
    <?= $footer() ?>
  </main>
<?php
else:
    echo $sidebar();
    echo $topbar();
    $zoneData = cf_ui_zone_data($domainRow);
    $zoneSeries = $zoneData['series'];
    $recs = cf_ui_demo_records($domain);
    $recCount = count($recs);
    $spark = static fn(string $name, float $visitors): string => cf_ui_spark_svg(cf_ui_spark_values($name, $visitors));
?>
  <main class="cf-main">
    <?php if ($view === 'domains'): ?>
      <div class="cf-page-head cf-page-head-domains">
        <div class="cf-page-head-text">
          <div class="cf-page-title-row">
            <h1><?= h($T('Domains', '域名')) ?></h1>
            <a class="cf-docs-link" href="#" data-demo="<?= h($T('DEMO: Documentation is not part of this prototype.', '演示原型：文档链接仅为界面展示。')) ?>"><?= h($T('View docs', '查看文档')) ?></a>
          </div>
          <p><?= h($T('Accelerate and protect your sites and applications', '加速并保护您的站点和应用程序')) ?></p>
        </div>
        <button type="button" class="cf-btn cf-btn-blue-outline cf-add-domain" data-demo="<?= h($T('DEMO: Adding a domain is not part of this prototype.', '演示原型：添加域名尚未接入。')) ?>"><?= h($T('Add a domain', '添加域名')) ?></button>
      </div>

      <div class="cf-search-row">
        <label class="cf-search-box cf-domain-search-box">
          <span aria-hidden="true"><?= cf_ui_icon('search') ?></span>
          <input type="search" id="cf-domain-search" placeholder="<?= h($T('Search domains...', '按域名搜索...')) ?>" autocomplete="off" aria-label="<?= h($T('Search domains', '搜索域名')) ?>">
        </label>
        <button type="button" class="cf-star-btn" data-demo="<?= h($T('DEMO: Favourites are only visual.', '演示原型：收藏功能仅为界面展示。')) ?>" aria-label="<?= h($T('Favourites', '收藏')) ?>"><?= cf_ui_icon('star') ?></button>
      </div>

      <div class="cf-table-card cf-domains-card">
        <table class="cf-table cf-domains-table">
          <thead>
            <tr>
              <th class="cf-th-domain"><?= h($T('Domain', '域')) ?> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
              <th><?= h($T('Status', '状态')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span></th>
              <th><?= h($T('Security insights', '安全见解')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span></th>
              <th><?= h($T('Unique visitors', '唯一访问者')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span></th>
              <th><?= h($T('Tags', '标记')) ?></th>
              <th class="cf-th-gear"><span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('settings') ?></span></th>
            </tr>
          </thead>
          <tbody id="cf-domains-body">
            <?php foreach ($domains as $d): ?>
              <?php
              $status = (string)$d['status'];
              $label  = (string)$d['name'];
              ?>
              <tr data-domain="<?= h($label) ?>" data-status="<?= h($status) ?>">
                <td class="cf-td-domain"><a href="<?= h($to('zone', $label)) ?>"><?= h($label) ?></a></td>
                <td>
                  <?php if ($status === 'active'): ?>
                    <span class="cf-status cf-status-active"><?= cf_ui_icon('check') ?><?= h($T('Active', '活动')) ?></span>
                  <?php elseif ($status === 'setup'): ?>
                    <span class="cf-status cf-status-setup"><?= cf_ui_icon('wrench') ?><?= h($T('Finish setup', '完成设置')) ?></span>
                  <?php else: ?>
                    <span class="cf-status cf-status-invalid"><?= cf_ui_icon('alert') ?><?= h($T('Invalid nameservers', '名称服务器无效')) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($status === 'setup'): ?>
                    <span class="cf-muted"><?= h($T('Awaiting installation', '等待安装')) ?></span>
                  <?php elseif ($status === 'invalid'): ?>
                    <span class="cf-dash">—</span>
                  <?php else: ?>
                    <a class="cf-insight-pill" href="<?= h($to('zone', $label)) ?>" title="<?= h($T('Security insights', '安全见解')) ?>"><?= (int)$d['insights'] ?> insight</a>
                  <?php endif; ?>
                </td>
                <td class="cf-td-visitors">
                  <?php if ($status === 'setup'): ?>
                    <span class="cf-muted"><?= h($T('Awaiting installation', '等待安装')) ?></span>
                  <?php elseif ($status === 'invalid'): ?>
                    <span class="cf-dash">—</span>
                  <?php elseif ((int)$d['visitors'] === 0): ?>
                    <span class="cf-zero">0</span>
                  <?php else: ?>
                    <span class="cf-visitors-cell">
                      <?= $spark($label, (float)$d['visitors']) ?>
                      <span class="cf-visitors-num"><?= h((string)$d['label']) ?></span>
                    </span>
                  <?php endif; ?>
                </td>
                <td><span class="cf-dash">—</span></td>
                <td class="cf-td-actions"><button type="button" class="cf-ellipsis-btn" data-demo="<?= h($T('DEMO: Domain actions are not part of this prototype.', '演示原型：域名操作菜单仅为界面展示。')) ?>" aria-label="<?= h($T('More actions', '更多操作')) ?>"><?= cf_ui_icon('dots') ?></button></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <div class="cf-table-foot" id="cf-domains-foot">Showing 1 - <?= count($domains) ?> of <?= count($domains) ?></div>
        <div class="cf-empty-state" id="cf-domains-empty" hidden><?= h($T('No domains match that search.', '没有匹配该搜索的域名。')) ?></div>
      </div>
      <?= $footer() ?>

    <?php elseif ($view === 'zone'): ?>
      <div class="cf-page-head cf-page-head-zone">
        <div class="cf-page-head-text">
          <div class="cf-eyebrow"><?= h($T('Overview', '概述')) ?></div>
          <div class="cf-page-title-row">
            <h1><?= h($domain) ?></h1>
            <a class="cf-docs-link" href="#" data-demo="<?= h($T('DEMO: Documentation is not part of this prototype.', '演示原型：文档链接仅为界面展示。')) ?>"><?= h($T('View docs', '查看文档')) ?></a>
          </div>
          <p><?= h($T('Monitor and configure how Cloudflare handles your web traffic with the services in the menu.', '借助菜单中的服务，监控并配置 Cloudflare 处理您 Web 流量的方式。')) ?></p>
        </div>
        <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Tagging is not part of this prototype.', '演示原型：标签功能仅为界面展示。')) ?>"><?= cf_ui_icon('plus') ?><?= h($T('Add a tag', '添加标签')) ?></button>
      </div>

      <div class="cf-banners">
        <div class="cf-banner">
          <span class="cf-banner-ico" aria-hidden="true"><?= cf_ui_icon('share') ?></span>
          <div class="cf-banner-text">
            <strong><?= h($T('Share site and page insights', '分享站点和页面洞察')) ?></strong>
            <p><?= h($T('Help search and AI services discover your pages and keep them in sync as they change. You can review this setting or opt out at any time in Agent Readiness.', '帮助搜索和 AI 服务发现您的页面，并随页面变化保持同步。您可以查看此设置，或随时在智能体就绪中选择退出。')) ?></p>
          </div>
          <div class="cf-banner-actions">
            <a class="cf-banner-action-link" href="#" data-demo="<?= h($T('DEMO: Sharing settings are not part of this prototype.', '演示原型：分享设置仅为界面展示。')) ?>"><?= h($T('Manage settings', '管理设置')) ?></a>
            <button type="button" class="cf-banner-close" data-close-banner aria-label="<?= h($T('Dismiss', '关闭')) ?>"><?= cf_ui_icon('close') ?></button>
          </div>
        </div>
        <div class="cf-banner">
          <span class="cf-banner-ico" aria-hidden="true"><?= cf_ui_icon('transfer') ?></span>
          <div class="cf-banner-text">
            <strong><?= h($T('Save on domain renewal', '域名续费更省钱')) ?></strong>
            <p><?= h($T('Unlock to transfer at your current registrar. We charge zero markup. Recheck', '在当前注册商处解锁以转移。我们零加价收费。')) ?>
              <a href="#" data-demo><?= h($T('Recheck', '重新检查')) ?></a>
            </p>
          </div>
          <div class="cf-banner-actions">
            <button type="button" class="cf-btn cf-btn-blue-outline cf-btn-sm" data-demo="<?= h($T('DEMO: Transfer information is not part of this prototype.', '演示原型：转移信息仅为界面展示。')) ?>"><?= h($T('Learn more', '了解更多')) ?></button>
            <button type="button" class="cf-banner-close" data-close-banner aria-label="<?= h($T('Dismiss', '关闭')) ?>"><?= cf_ui_icon('close') ?></button>
          </div>
        </div>
      </div>

      <div class="cf-range-row">
        <div class="cf-tabs" role="tablist" aria-label="<?= h($T('Time range', '时间范围')) ?>">
          <button type="button" class="cf-tab is-active" data-range="24h" role="tab" aria-selected="true"><?= h($T('24 hours', '24 小时')) ?></button>
          <button type="button" class="cf-tab" data-range="7d" role="tab" aria-selected="false"><?= h($T('7 days', '7 天')) ?></button>
          <button type="button" class="cf-tab" data-range="30d" role="tab" aria-selected="false"><?= h($T('30 days', '30 天')) ?></button>
        </div>
        <span class="cf-date-range" id="cf-date-range">17 DECEMBER — 18 DECEMBER</span>
      </div>

      <div class="cf-zone-charts">
        <article class="cf-zone-card">
          <div class="cf-zone-metric"><div class="cf-zone-metric-label"><?= h($T('Unique visitors', '唯一访问者')) ?></div><div class="cf-zone-metric-value"><?= (int)$zoneData['unique'] ?></div></div>
          <div class="cf-zone-plot"><?= cf_ui_chart_svg($zoneSeries['unique'], ['id' => 'cfuniq', 'max' => 18, 'ticks' => ['18', '15', '12', '9', '6', '3', '0']]) ?></div>
        </article>
        <article class="cf-zone-card">
          <div class="cf-zone-metric"><div class="cf-zone-metric-label"><?= h($T('Requests total', '请求总数')) ?></div><div class="cf-zone-metric-value"><?= (int)$zoneData['requests'] ?></div></div>
          <div class="cf-zone-plot"><?= cf_ui_chart_svg($zoneSeries['requests'], ['id' => 'cfreq', 'max' => 50, 'ticks' => ['50', '40', '30', '20', '10', '0']]) ?></div>
        </article>
        <article class="cf-zone-card">
          <div class="cf-zone-metric"><div class="cf-zone-metric-label"><?= h($T('Percentage cached', '已缓存的百分比')) ?></div><div class="cf-zone-metric-value"><?= h((string)$zoneData['cache_pct']) ?></div></div>
          <div class="cf-zone-plot"><?= cf_ui_chart_svg($zoneSeries['cache_pct'], ['id' => 'cfcache', 'max' => 100, 'ticks' => ['100%', '80%', '60%', '40%', '20%', '0%']]) ?></div>
        </article>
        <article class="cf-zone-card">
          <div class="cf-zone-metric"><div class="cf-zone-metric-label"><?= h($T('Total data served', '已提供的数据总计')) ?></div><div class="cf-zone-metric-value"><?= h(cf_ui_bytes((int)$zoneData['served_kb'])) ?></div></div>
          <div class="cf-zone-plot"><?= cf_ui_chart_svg($zoneSeries['served'], ['id' => 'cfserved', 'max' => 140, 'ticks' => ['140 kB', '120 kB', '100 kB', '80 kB', '60 kB', '40 kB', '20 kB', '0 B']]) ?></div>
        </article>
        <article class="cf-zone-card">
          <div class="cf-zone-metric"><div class="cf-zone-metric-label"><?= h($T('Cached data', '已缓存数据')) ?></div><div class="cf-zone-metric-value">0 B</div></div>
          <div class="cf-zone-plot"><?= cf_ui_chart_svg($zoneSeries['cached'], ['id' => 'cfcached', 'max' => 1, 'ticks' => ['1.0', '0.8', '0.6', '0.4', '0.2', '0.0']]) ?></div>
        </article>
      </div>

      <div class="cf-analytics-links">
        <a href="#" data-demo="<?= h($T('DEMO: Full analytics is not part of this prototype.', '演示原型：完整 Analytics 页面尚未接入。')) ?>"><?= h($T('View more Analytics', '查看更多 Analytics')) ?></a>
        <a href="#" data-demo="<?= h($T('DEMO: Exporting data is not part of this prototype.', '演示原型：数据下载仅为界面展示。')) ?>"><?= h($T('Download data', '下载数据')) ?> <?= cf_ui_icon('chevron-right') ?></a>
      </div>

      <section class="cf-suggest cf-suggest-open" id="cf-suggest">
        <button type="button" class="cf-suggest-head" id="cf-suggest-toggle" aria-expanded="true">
          <span><?= h($T('Suggestions', '建议')) ?></span>
          <span class="cf-suggest-chev" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?></span>
        </button>
        <div class="cf-suggest-body">
          <span class="cf-banner-ico" aria-hidden="true"><?= cf_ui_icon('zap') ?></span>
          <div class="cf-banner-text">
            <strong><?= h($T('Speed up your website or application', '加快您的网站或应用程序的速度')) ?></strong>
            <p><?= h($T('Turn on the recommended image, content, and protocol settings.', '打开建议的图像、内容和协议设置。')) ?></p>
          </div>
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Speed optimization is not part of this prototype.', '演示原型：速度优化尚未接入。')) ?>"><?= h($T('Go to speed optimization', '转到速度优化')) ?></button>
        </div>
      </section>
      <?= $footer() ?>

    <?php else: /* dns */ ?>
      <div class="cf-page-head cf-page-head-dns">
        <div class="cf-page-head-text">
          <div class="cf-page-title-row">
            <h1><?= h($T('DNS records for ' . $domain, $domain . ' 的 DNS 记录')) ?></h1>
          </div>
          <p><?= h($T('Manage how the Internet finds your web content, verifies services, and routes traffic.', '管理 Internet 如何查找您的 Web 内容、验证服务以及路由 Traffic。')) ?></p>
        </div>
        <div class="cf-dns-head-tools">
          <span class="cf-dns-mode"><?= h($T('DNS settings: Full', 'DNS 设置: 完全')) ?></span>
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: DNS documentation is not part of this prototype.', '演示原型：DNS 文档链接仅为界面展示。')) ?>"><?= cf_ui_icon('book') ?><?= h($T('DNS docs', 'DNS 文档')) ?></button>
        </div>
      </div>

      <section class="cf-recommend cf-suggest-open" id="cf-recommend">
        <button type="button" class="cf-suggest-head" id="cf-recommend-toggle" aria-expanded="true">
          <span><?= h($T('Recommendation', '推荐')) ?> <span class="cf-recommend-count">1</span></span>
          <span class="cf-suggest-chev" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?></span>
        </button>
        <div class="cf-suggest-body cf-recommend-body">
          <span class="cf-rec-warn" aria-hidden="true"><?= cf_ui_icon('mail') ?></span>
          <div class="cf-banner-text">
            <strong><?= h($T('Email cannot be delivered to @' . $domain . ' and could be spoofed', '邮件无法送达 @' . $domain . ' 地址，且可能被欺骗')) ?></strong>
            <p><?= h($T('Add MX records to receive email. Set up SPF, DKIM and DMARC records to prevent email spoofing.', '添加 MX 记录以接收邮件。设置 SPF、DKIM 和 DMARC 记录以防止电子邮件欺骗。')) ?></p>
          </div>
        </div>
      </section>

      <div class="cf-dns-toolbar">
        <label class="cf-search-box cf-dns-search-box">
          <span aria-hidden="true"><?= cf_ui_icon('search') ?></span>
          <input type="search" id="cf-dns-search" placeholder="<?= h($T('Search DNS records', '搜索 DNS 记录')) ?>" autocomplete="off" aria-label="<?= h($T('Search DNS records', '搜索 DNS 记录')) ?>">
        </label>
        <div class="cf-dns-tools">
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Filters are only visual.', '演示原型：筛选器仅为界面展示。')) ?>"><?= cf_ui_icon('filter') ?><?= h($T('Filter', '筛选器')) ?></button>
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Display options are only visual.', '演示原型：显示选项仅为界面展示。')) ?>"><?= cf_ui_icon('sliders') ?><?= h($T('Display options', '显示选项')) ?></button>
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Import is only visual.', '演示原型：Import 仅为界面展示。')) ?>"><?= cf_ui_icon('upload') ?>Import</button>
          <button type="button" class="cf-btn cf-btn-white" data-demo="<?= h($T('DEMO: Export is only visual.', '演示原型：导出仅为界面展示。')) ?>"><?= cf_ui_icon('download') ?><?= h($T('Export', '导出')) ?></button>
          <button type="button" class="cf-btn cf-btn-blue-outline" id="cf-add-record"><?= h($T('Add record', '添加记录')) ?></button>
        </div>
      </div>

      <div class="cf-table-card cf-dns-card">
        <div class="cf-dns-count" id="cf-dns-count"><?= h($T('You are using ' . $recCount . ' of 200 available DNS records on this domain.', '您已在此域名中使用 ' . $recCount . ' / 200 条可用 DNS 记录。')) ?></div>
        <div class="cf-dns-table-wrap">
          <table class="cf-table cf-dns-table">
            <thead>
              <tr>
                <th class="cf-th-check"><span class="cf-check" aria-hidden="true"></span></th>
                <th class="cf-th-info"><span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span></th>
                <th><?= h($T('Name', '名称')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
                <th><?= h($T('Type', '类型')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
                <th><?= h($T('Content', '内容')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
                <th><?= h($T('Proxy status', '代理状态')) ?> <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
                <th>TTL <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span> <span class="cf-sort-ico" aria-hidden="true"><?= cf_ui_icon('chevron-up') ?><?= cf_ui_icon('chevron-down') ?></span></th>
                <th><?= h($T('Tags', '标签')) ?></th>
                <th><?= h($T('Comment', '注释')) ?></th>
                <th><?= h($T('Details', '详细信息')) ?></th>
                <th><?= h($T('Edit', '编辑')) ?></th>
              </tr>
            </thead>
            <tbody id="cf-dns-body">
              <?php foreach ($recs as $rec): ?>
                <?php
                $sub = (string)$rec['sub'];
                $proxied = !empty($rec['proxied']);
                $ttlKey = (string)$rec['ttl_key'];
                $ttlLabel = $zh ? (string)$rec['ttl_zh'] : (string)$rec['ttl_en'];
                ?>
                <tr data-record="1" data-sub="<?= h($sub) ?>" data-type="<?= h((string)$rec['type']) ?>" data-content="<?= h((string)$rec['content']) ?>" data-proxied="<?= $proxied ? '1' : '0' ?>" data-ttl="<?= h($ttlKey) ?>" data-tags="—" data-comment="—">
                  <td class="cf-td-check"><span class="cf-check" aria-hidden="true"></span></td>
                  <td class="cf-td-info"></td>
                  <td class="cf-td-name"><?= h(cf_ui_fqdn($domain, $sub)) ?></td>
                  <td class="cf-td-type"><?= h((string)$rec['type']) ?></td>
                  <td class="cf-td-content"><span class="cf-content-text" title="<?= h((string)$rec['content']) ?>"><?= h((string)$rec['content']) ?></span></td>
                  <td class="cf-td-proxy">
                    <span class="cf-proxy-cell<?= $proxied ? ' is-on' : ' is-off' ?>">
                      <?= cf_ui_cloud($proxied) ?><span><?= h($proxied ? $T('Proxied', '已代理') : $T('DNS only', '仅 DNS')) ?></span>
                    </span>
                  </td>
                  <td class="cf-td-ttl"><?= h($ttlLabel) ?></td>
                  <td class="cf-td-tags">—</td>
                  <td class="cf-td-comment">—</td>
                  <td class="cf-td-details">—</td>
                  <td class="cf-td-edit"><button type="button" class="cf-edit-record"><?= h($T('Edit', '编辑')) ?></button></td>
                </tr>
              <?php endforeach; ?>
              <tr id="cf-dns-empty" hidden><td colspan="11" class="cf-dns-empty-cell"><?= h($T('No DNS records match that search.', '没有匹配该搜索的 DNS 记录。')) ?></td></tr>
            </tbody>
          </table>
        </div>
        <div class="cf-table-foot" id="cf-dns-foot">Showing 1 - <?= $recCount ?> of <?= $recCount ?></div>
      </div>
      <?= $footer() ?>
    <?php endif; ?>
  </main>
<?php endif; ?>
</div>

<?php if ($view === 'dns'): ?>
<div class="cf-modal-backdrop" id="cf-record-modal" hidden>
  <div class="cf-modal" role="dialog" aria-modal="true" aria-labelledby="cf-modal-title">
    <div class="cf-modal-head">
      <h2 id="cf-modal-title"><?= h($T('Add record', '添加记录')) ?></h2>
      <button type="button" class="cf-modal-close" id="cf-modal-close" aria-label="<?= h($T('Close', '关闭')) ?>"><?= cf_ui_icon('close') ?></button>
    </div>
    <div class="cf-modal-body">
      <p class="cf-modal-desc" id="cf-modal-desc"></p>
      <div class="cf-form-row cf-form-row-1">
        <label class="cf-field cf-field-type">
          <span><?= h($T('Type', '类型')) ?></span>
          <select id="cf-rec-type" aria-label="<?= h($T('Type', '类型')) ?>">
            <option value="A">A</option>
            <option value="AAAA">AAAA</option>
            <option value="CNAME">CNAME</option>
            <option value="TXT">TXT</option>
            <option value="MX">MX</option>
          </select>
        </label>
        <label class="cf-field cf-field-name">
          <span><?= h($T('Name', '名称')) ?></span>
          <input type="text" id="cf-rec-name" placeholder="<?= h($T('Use @ for root', 'root 使用 @')) ?>" autocomplete="off" spellcheck="false">
        </label>
      </div>
      <div class="cf-form-row cf-form-row-2">
        <label class="cf-field cf-field-value">
          <span id="cf-rec-value-label"><?= h($T('IPv4 address', 'IPv4 地址')) ?></span>
          <input type="text" id="cf-rec-value" placeholder="198.51.100.1" autocomplete="off" spellcheck="false">
        </label>
        <div class="cf-field cf-field-proxy">
          <span><?= h($T('Proxy status', '代理状态')) ?></span>
          <button type="button" class="cf-proxy-toggle is-on" id="cf-rec-proxy" aria-pressed="true">
            <span class="cf-switch" aria-hidden="true"><i></i></span>
            <span class="cf-proxy-cloud" id="cf-proxy-cloud"><?= cf_ui_cloud(true) ?></span>
            <span class="cf-proxy-text" id="cf-proxy-text"><?= h($T('Proxied', '已代理')) ?></span>
          </button>
        </div>
        <label class="cf-field cf-field-ttl">
          <span>TTL</span>
          <select id="cf-rec-ttl" aria-label="TTL">
            <option value="auto"><?= h($T('Auto', '自动')) ?></option>
            <option value="1m"><?= h($T('1 min', '1 分钟')) ?></option>
            <option value="5m"><?= h($T('5 min', '5 分钟')) ?></option>
            <option value="1h"><?= h($T('1 hour', '1 小时')) ?></option>
            <option value="1d"><?= h($T('1 day', '1 天')) ?></option>
          </select>
        </label>
      </div>
      <button type="button" class="cf-attrs-toggle" id="cf-attrs-toggle" aria-expanded="false">
        <?= cf_ui_icon('chevron-down', 'cf-attrs-caret') ?><span><?= h($T('Record attributes', '记录属性')) ?></span>
        <span class="cf-info-ico" aria-hidden="true"><?= cf_ui_icon('info') ?></span>
      </button>
      <div class="cf-attrs" id="cf-attrs" hidden>
        <label class="cf-field">
          <span><?= h($T('Tags', '标签')) ?></span>
          <input type="text" id="cf-rec-tags" placeholder="<?= h($T('Optional', '可选')) ?>" autocomplete="off">
        </label>
        <label class="cf-field">
          <span><?= h($T('Comment', '注释')) ?></span>
          <input type="text" id="cf-rec-comment" placeholder="<?= h($T('Optional', '可选')) ?>" autocomplete="off">
        </label>
      </div>
      <div class="cf-modal-actions">
        <button type="button" class="cf-btn cf-btn-save" id="cf-rec-save" disabled><?= h($T('Save', '保存')) ?></button>
        <button type="button" class="cf-btn cf-btn-cancel" id="cf-rec-cancel"><?= h($T('Cancel', '取消')) ?></button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="cf-toast" id="cf-toast" role="status" aria-live="polite"></div>

<script>
window.CFUI = <?= json_encode([
    'zh' => $zh,
    'view' => $view,
    'domain' => $domain,
    'domains' => array_map(static fn(array $d): array => ['name' => $d['name'], 'status' => $d['status']], $domains),
    'toZone' => '?view=zone&domain=',
    'toDns' => '?view=dns&domain=',
    'labels' => [
        'demoDefault' => $T('NEW UI prototype: this control is only for the visual demo.', 'NEW UI 演示原型：此按钮仅用于界面展示。'),
        'recordsCount' => $T('You are using %d of 200 available DNS records on this domain.', '您已在此域名中使用 %d / 200 条可用 DNS 记录。'),
        'showing' => $T('Showing 1 - %1$d of %2$d', 'Showing 1 - %1$d of %2$d'),
        'noDomains' => $T('No domains match that search.', '没有匹配该搜索的域名。'),
        'noRecords' => $T('No DNS records match that search.', '没有匹配该搜索的 DNS 记录。'),
        'addRecordTitle' => $T('Add record', '添加记录'),
        'editRecordTitle' => $T('Edit record', '编辑记录'),
        'proxied' => $T('Proxied', '已代理'),
        'dnsOnly' => $T('DNS only', '仅 DNS'),
        'ttlAuto' => $T('Auto', '自动'),
        'ttl1m' => $T('1 min', '1 分钟'),
        'ttl5m' => $T('5 min', '5 分钟'),
        'ttl1h' => $T('1 hour', '1 小时'),
        'ttl1d' => $T('1 day', '1 天'),
        'save' => $T('Save', '保存'),
        'recordAdded' => $T('Demo record added.', '演示记录已添加。'),
        'recordSaved' => $T('Demo record updated.', '演示记录已更新。'),
        'sec' => $T('sec', '秒'),
        'ranges' => [
            '24h' => '17 DECEMBER — 18 DECEMBER',
            '7d' => '11 DECEMBER — 18 DECEMBER',
            '30d' => '18 NOVEMBER — 18 DECEMBER',
        ],
        'typeMeta' => [
            'A' => ['label' => $T('IPv4 address', 'IPv4 地址'), 'placeholder' => '198.51.100.1', 'desc' => $T('[Name] points to an [IPv4 address] and proxies traffic through Cloudflare.', '[名称] 指向 [IPv4 地址] 并通过 Cloudflare 代理其流量。')],
            'AAAA' => ['label' => $T('IPv6 address', 'IPv6 地址'), 'placeholder' => '2001:db8::1', 'desc' => $T('[Name] points to an [IPv6 address] and proxies traffic through Cloudflare.', '[名称] 指向 [IPv6 地址] 并通过 Cloudflare 代理其流量。')],
            'CNAME' => ['label' => $T('Target', '目标'), 'placeholder' => 'example.com', 'desc' => $T('[Name] points to [Target] and proxies traffic through Cloudflare.', '[名称] 指向 [目标] 并通过 Cloudflare 代理其流量。')],
            'TXT' => ['label' => $T('Content', '内容'), 'placeholder' => '"v=spf1 ..."', 'desc' => $T('[Name] contains [Content].', '[名称] 的内容为 [内容]。')],
            'MX' => ['label' => $T('Mail server', '邮件服务器'), 'placeholder' => 'mail.example.com', 'desc' => $T('[Name] uses [Mail server] to receive email.', '[名称] 使用 [邮件服务器] 接收邮件。')],
        ],
        'proxyDescSuffix' => $T(' Proxied through Cloudflare.', ' 并通过 Cloudflare 代理其流量。'),
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= h($jsUrl) ?>"></script>
</body>
</html>
