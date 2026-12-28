<?php
declare(strict_types=1);

/**
 * freedns.my - the directory of other free-name platforms.
 *
 * The cards are built from partner_catalog(): the built-in list in inc/partners-data.php, the entries an
 * operator added in the back office, and any address that is only used in the featured setting. Each
 * card carries the same 1-5 star widget as the home page; the score itself is stored per user and per
 * platform key, so a rename in the back office does not throw the ratings away.
 *
 * The application form at the bottom is unchanged in spirit: it is not stored in a table, it is mailed
 * to the registry. A listing is free and no link back is required.
 */

require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/partners.php';

$zh     = function_exists('is_zh') && is_zh();
$errors = [];
$done   = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();

    $name  = trim((string)($_POST['name'] ?? ''));
    $url   = trim((string)($_POST['url'] ?? ''));
    $note  = trim((string)($_POST['note'] ?? ''));
    $mail  = trim((string)($_POST['email'] ?? ''));
    $kind  = strtolower(trim((string)($_POST['category'] ?? '')));

    if ($name === '' || preg_match('/^.{1,80}$/usD', $name) !== 1) {
        $errors[] = $zh ? '请填写平台名称（80 字以内）。' : 'A name is needed (up to 80 characters).';
    }
    if (preg_match('#^https?://#i', $url) !== 1) {
        $errors[] = $zh ? '链接必须是以 http:// 或 https:// 开头的完整地址。'
                        : 'The link has to be a full http:// or https:// address.';
    }
    if (!valid_email_addr($mail)) {
        $errors[] = $zh ? '请填写有效的联系邮箱。' : 'A valid contact address is needed.';
    }
    if (!array_key_exists($kind, partner_categories())) {
        $errors[] = $zh ? '请选择一个分类。' : 'Please pick a category.';
    }

    if ($errors === []) {
        $to = trim((string)setting('notify_admin_email', ''));
        if ($to !== '' && function_exists('send_mail')) {
            $previous = lang_switch('en');
            send_mail($to, 'freedns.my: a listing request arrived', implode("\n", [
                'A site would like to be listed on /partners.php.', '',
                'Name:     ' . $name,
                'Link:     ' . $url,
                'Category: ' . $kind . ' (' . partner_categories()[$kind][0] . ')',
                'About:    ' . $note,
                'Contact:  ' . $mail, '',
                'Nothing is stored in the database: this mail is the only record.', '',
                rtrim(app_base_url(), '/') . '/admin/partners.php',
            ]), 'management');
            lang_switch($previous);
        }
        log_action('partner_request', 'settings', null, 'listing request from ' . $mail . ' for ' . $url);

        $done = $zh
            ? '申请已收到，我们会通过你留下的邮箱回复。上榜完全免费，也不要求互链。'
            : 'Your request was received; we answer to the address you gave. Being listed costs nothing and no '
              . 'link back is required.';
    }
}

$catalog = partner_catalog();
$total   = count($catalog);
$query = registry_query_text('q', 80);
$scope = registry_query_text('scope', 12);
if (!in_array($scope, ['open', 'github'], true)) {
    $scope = '';
}
$filtered = $query !== '' || $scope !== '';
if ($filtered) {
    $catalog = array_filter($catalog, static function (array $partner) use ($query, $scope, $zh): bool {
        if (($scope === 'open' && empty($partner['open']))
            || ($scope === 'github' && partner_repo_url((string)($partner['repo'] ?? '')) === '')) {
            return false;
        }
        $text = implode(' ', [$partner['name'], $partner['url'], partner_blurb($partner, $zh), $partner['repo'] ?? '']);
        return registry_text_contains($text, $query);
    });
}
$stats   = partner_rating_stats();
$user    = function_exists('current_user') ? current_user() : null;
$mine    = partner_rating_mine($user !== null ? (int)$user['id'] : null);
$canRate = $user !== null;

$intro = trim((string)setting_lang('partners_intro'));
if ($intro === '') {
    $intro = $zh
        ? 'freedns.my 不是唯一的选择，我们也不打算假装是。下面是独立运营的免费二级域名平台，按名称排列；点开名字会直接到对方网站。评分来自已登录用户，仅供参考。'
        : 'freedns.my is not the only place to get a name, and it would be dishonest to pretend otherwise. '
          . 'Below are independently run free-name services; the name opens their site. Scores come from '
          . 'signed-in users and are a reference, not a promise.';
}

/*
 * Two stylesheets: the directory layout, and the rating widget. Under the vc interface the widget is
 * already part of theme_head(); every other interface needs it attached here, before page_header().
 */
$GLOBALS['FD_EXTRA_CSS'][] = 'assets/partners.css';
if (!function_exists('theme_active') || theme_active() !== 'vc') {
    $GLOBALS['FD_EXTRA_CSS'][] = 'assets/partner-ratings.css';
}

// The application form at the bottom needs a CSRF token, and a token needs a session before the first
// byte of output. This page is a form page, so starting one here is expected (the informational pages
// still never set a cookie).
fd_start_session();

page_header(t('public.partners'));
?>
<div class="pd-page">
  <p><?= h($intro) ?></p>

  <div class="msg info"><?= $zh
      ? '免责声明：这些平台与 freedns.my <strong>没有隶属或合作关系</strong>。收录只代表我们看过一眼，不对其稳定性、政策、数据处理或收费作任何担保。请自行阅读对方条款，也不要把我们当成它们的客服；平台图标归各平台所有。'
      : 'Disclaimer: these services are <strong>not affiliated with freedns.my</strong>. A listing means we looked '
        . 'at them once; it is not a guarantee of their uptime, policies, handling of your data or prices. Read '
        . 'their terms yourself, and please do not ask us to act as their support desk. Platform icons belong to '
        . 'their respective owners.' ?></div>

  <form class="registry-panel registry-search-grid" method="get" action="<?= h(url('partners.php')) ?>">
    <div><label for="pd-search"><?= h(t('public.provider_filter')) ?></label>
      <input type="search" id="pd-search" name="q" maxlength="80" value="<?= h($query) ?>" autocomplete="off">
    </div>
    <div><label for="pd-scope"><?= h(t('public.coverage')) ?></label>
      <select id="pd-scope" name="scope">
        <option value=""><?= h(t('public.all')) ?></option>
        <option value="open"<?= $scope === 'open' ? ' selected' : '' ?>><?= h(t('public.open_registration')) ?></option>
        <option value="github"<?= $scope === 'github' ? ' selected' : '' ?>>GitHub</option>
      </select>
    </div>
    <button type="submit" class="btn btn-outline"><?= h(t('list.search_btn')) ?></button>
  </form>
  <div class="pd-collection-head">
    <div><h2><?= h(t('public.platforms')) ?></h2>
      <p class="pd-showing" id="pd-count"><?= h(t('public.matches', count($catalog), $total)) ?></p>
    </div>
    <?php if ($filtered): ?><a class="registry-reset" href="<?= h(url('partners.php')) ?>"><?= h(t('list.reset')) ?></a><?php endif; ?>
  </div>
  <div class="pd-grid" id="pd-grid">
    <?php foreach ($catalog as $partner): ?>
    <?php
    $key     = (string)$partner['key'];
    $name    = (string)$partner['name'];
    $url     = (string)$partner['url'];
    $desc    = partner_blurb($partner, $zh);
    $repoUrl = partner_repo_url((string)($partner['repo'] ?? ''));
    $open    = !empty($partner['open']);
    $cost    = strtolower((string)($partner['cost'] ?? 'free'));
    $costLabel = $cost === 'paid'
        ? ($zh ? '收费' : 'Paid')
        : ($cost === 'free' ? ($zh ? '免费' : 'Free') : ($zh ? '以对方页面为准' : 'See their site'));
    $limits  = trim((string)($partner['limits'] ?? ''));
    $icon    = partner_icon_url($partner);
    $iconMark = $icon !== ''
        ? '<span class="pd-icon"><img src="' . h($icon) . '" alt="" width="30" height="30"'
          . ' loading="lazy" decoding="async"></span>'
        : '<span class="pd-icon pd-icon-letter" style="--pc-hue:' . partner_hue($partner) . '" aria-hidden="true">'
          . h(partner_initial($partner)) . '</span>';
    $search  = strtolower($name . ' ' . $url . ' ' . $desc . ' ' . (string)($partner['repo'] ?? ''));
    ?>
    <article class="pd-card" id="p-<?= h($key) ?>" data-name="<?= h($search) ?>"
             data-open="<?= $open ? '1' : '0' ?>" data-github="<?= $repoUrl !== '' ? '1' : '0' ?>">
      <div class="pd-card-top">
        <?= $iconMark ?>
        <a class="pd-name" href="<?= h($url) ?>" target="_blank" rel="nofollow noopener noreferrer"><?= h($name) ?>
          <span class="pd-arrow" aria-hidden="true">↗</span></a>
        <span class="pd-pill <?= $open ? 'pd-pill-on' : 'pd-pill-off' ?>"><?= h($open
            ? ($zh ? '开放' : 'Open')
            : ($zh ? '暂停' : 'Closed')) ?></span>
      </div>
      <p class="pd-desc"><?= h($desc) ?></p>
      <div class="pd-divider"></div>
      <?php if ($repoUrl !== ''): ?>
      <div class="pd-repo"><?= $zh ? '注册仓库' : 'Registration repo' ?>:
        <a href="<?= h($repoUrl) ?>" target="_blank" rel="nofollow noopener noreferrer"><?= h((string)$partner['repo']) ?></a>
      </div>
      <?php else: ?>
      <div class="pd-repo pd-none"><?= $zh ? '没有公开的注册仓库' : 'No public registration repo' ?></div>
      <?php endif; ?>
      <?php if ($limits !== ''): ?>
      <div class="pd-repo"><?= $zh ? '限制' : 'Limits' ?>: <?= h($limits) ?></div>
      <?php endif; ?>
      <div class="pd-rating"><?= partner_rating_html($partner, $stats, $mine, $canRate, $zh) ?></div>
      <div class="pd-chips">
        <span class="pd-chip"><?= h($costLabel) ?></span>
        <?php if ($repoUrl !== ''): ?><span class="pd-chip">GitHub</span><?php endif; ?>
        <?php if (!$open): ?><span class="pd-chip"><?= $zh ? '暂停注册' : 'Closed' ?></span><?php endif; ?>
      </div>
      <a class="pd-open" href="<?= h($url) ?>" target="_blank" rel="nofollow noopener noreferrer"><?= $zh
          ? '访问该平台 →' : 'Visit the platform →' ?></a>
    </article>
    <?php endforeach; ?>
  </div>

  <p class="registry-empty" id="pd-none"<?= $catalog !== [] ? ' hidden' : '' ?>><?= h(t('public.no_platform')) ?></p>

  <h2><?= $zh ? '希望上榜？' : 'Would you like to be listed?' ?></h2>
  <p><?= $zh
      ? '免费，不要求互链。条件很简单：与域名、DNS 或主机相关，内容合法，不弹窗、不追踪，而且真的能用。'
      : 'It costs nothing and no link back is required. The conditions are short: related to domains, DNS or '
        . 'hosting, lawful, free of pop-ups and tracking, and actually working.' ?></p>

  <?php if ($done !== ''): ?><div class="msg ok"><?= h($done) ?></div><?php endif; ?>
  <?= error_list($errors) ?>

  <form method="post" action="<?= h(url('partners.php')) ?>">
    <?= csrf_field() ?>
    <label for="category"><?= $zh ? '分类' : 'Category' ?></label>
    <select id="category" name="category">
      <?php foreach (partner_categories() as $key => $label): ?>
      <option value="<?= h($key) ?>"><?= h($zh ? $label[1] : $label[0]) ?></option>
      <?php endforeach; ?>
    </select>
    <label for="name"><?= $zh ? '名称' : 'Name' ?></label>
    <input type="text" id="name" name="name" maxlength="80">
    <label for="url"><?= $zh ? '网址' : 'Address' ?></label>
    <input type="text" id="url" name="url" maxlength="190" placeholder="https://">
    <label for="note"><?= $zh ? '一句话介绍' : 'One line about it' ?></label>
    <input type="text" id="note" name="note" maxlength="190">
    <label for="email"><?= $zh ? '你的联系邮箱' : 'Your contact address' ?></label>
    <input type="text" id="email" name="email" maxlength="190">
    <p class="hint"><?= $zh
        ? '申请不会存进数据库，而是直接发到注册局的邮箱，由人工回复与上架。'
        : 'The request is not stored in a database: it is mailed to the registry, which answers by hand and '
          . 'adds the entry.' ?></p>
    <p><input type="submit" value="<?= $zh ? '申请上榜' : 'Ask to be listed' ?>"></p>
  </form>

  <p class="pd-note"><?= $zh
      ? '评分是登录用户的个人看法，不代表 freedns.my 的推荐或担保；每个平台每人一条，可随时修改。'
      : 'Scores are signed-in users’ opinions, not a recommendation or a guarantee by freedns.my. One rating '
        . 'per person per platform, and it can be changed at any time.' ?></p>
</div>
<?php
$jsPath = (defined('FD_ROOT') ? FD_ROOT : __DIR__) . '/assets/partners.js';
$jsUrl  = app_base_url() . '/assets/partners.js' . (is_file($jsPath) ? '?v=' . (int)filemtime($jsPath) : '');
?>
<?php // An unfiltered list can still be searched as you type. GET results can be broadened by re-submitting. ?>
<?php if (!$filtered): ?><script src="<?= h($jsUrl) ?>" defer></script><?php endif; ?>
<?= partner_rating_assets($canRate, $zh) ?>
<?php
page_footer();
