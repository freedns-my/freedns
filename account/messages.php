<?php
declare(strict_types=1);

/** Per-account inbox. Older messages remain reachable through server-rendered pagination. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
fd_start_session();
$user = require_user();
member_workspace_assets();
$uid = (int)$user['id'];
$ready = site_message_table_ready();
$filter = post_scalar($_GET['tab'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'read'], true)) { $filter = 'all'; }
$makeUrl = static function (string $tab, int $page = 1, int $opened = 0): string {
    $query = ['tab' => $tab];
    if ($page > 1) { $query['page'] = $page; }
    if ($opened > 0) { $query['open'] = $opened; }
    return url('account/messages.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if ($ready && post_scalar($_POST['action'] ?? '') === 'mark_all') {
        site_message_mark_all_read($uid);
        flash(t('member.marked_all'), 'ok');
        redirect($makeUrl($filter));
    }
}
$open = null;
$counts = ['all' => 0, 'read' => 0, 'unread' => 0];
$page = 1;
$pages = 1;
$rows = [];
if ($ready) {
    $openId = (int)post_scalar($_GET['open'] ?? '');
    $open = $openId > 0 ? site_message_get($uid, $openId) : null;
    if ($open !== null && empty($open['read_at'])) {
        site_message_mark_read($uid, $openId);
    }
    $counts = site_message_counts($uid);
    $counts['read'] = max(0, $counts['all'] - $counts['unread']);
    $pages = max(1, (int)ceil($counts[$filter] / 25));
    $page = min($pages, max(1, (int)post_scalar($_GET['page'] ?? '')));
    $rows = site_message_list($uid, $filter, 25, ($page - 1) * 25);
}
page_header(t('member.messages'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
    <h1><?= h(t('member.messages')) ?></h1><p class="fd-work-hint"><?= h(t('member.inbox_intro')) ?></p></div>
    <?php if ($counts['unread'] > 0): ?>
      <form method="post" action="<?= h($makeUrl($filter)) ?>"><?= csrf_field() ?>
        <button type="submit" class="btn btn-outline" name="action" value="mark_all"><?= h(t('member.mark_all')) ?></button>
      </form>
    <?php endif; ?>
  </header>
  <?php if (!$ready): ?><div class="msg info"><?= h(t('member.inbox_unavailable')) ?></div>
  <?php else: ?>
    <?php if ($open !== null): ?>
      <article class="fd-work-panel fd-inbox-open" aria-labelledby="message-title">
        <p class="fd-work-kicker"><?= h(format_date($open['created_at'])) ?></p>
        <h2 id="message-title"><?= h((string)$open['title']) ?></h2>
        <p><?= nl2br(h((string)($open['body'] ?? ''))) ?></p>
        <div class="fd-work-actions">
          <?php $href = site_message_safe_url((string)($open['url'] ?? '')); if ($href !== ''): ?>
            <a class="btn btn-outline" href="<?= h($href) ?>" rel="noreferrer"><?= h(t('member.open_link')) ?></a>
          <?php endif; ?>
          <a href="<?= h($makeUrl($filter, $page)) ?>"><?= h(t('member.back_inbox')) ?></a>
        </div>
      </article>
    <?php endif; ?>
    <section class="fd-work-panel">
      <nav class="fd-work-tabs" aria-label="<?= h(t('member.messages')) ?>">
        <?php foreach (['all', 'unread', 'read'] as $tab): ?>
          <a href="<?= h($makeUrl($tab)) ?>"<?= $filter === $tab ? ' aria-current="page"' : '' ?>>
            <?= h(t('member.tab_' . $tab)) ?> (<?= (int)$counts[$tab] ?>)</a>
        <?php endforeach; ?>
      </nav>
      <?php if ($rows === []): ?><p><?= h(t('member.no_messages')) ?></p>
      <?php else: ?><ul class="fd-object-list fd-message-list">
        <?php foreach ($rows as $row): ?>
          <li><a href="<?= h($makeUrl($filter, $page, (int)$row['id'])) ?>">
            <strong><?= h((string)$row['title']) ?></strong>
            <time><?= h(format_date((string)$row['created_at'])) ?></time></a>
            <?php if ($row['read_at'] === null): ?><span class="vc-pill vc-pill-ok"><?= h(t('member.tab_unread')) ?></span><?php endif; ?>
            <?php $excerpt = site_message_excerpt((string)$row['body'], 150); if ($excerpt !== ''): ?><p class="fd-work-hint"><?= h($excerpt) ?></p><?php endif; ?>
          </li>
        <?php endforeach; ?></ul>
      <?php endif; ?>
      <?php if ($pages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('member.messages')) ?>">
        <?php if ($page > 1): ?><a href="<?= h($makeUrl($filter, $page - 1)) ?>" rel="prev"><?= h(t('member.prev')) ?></a><?php endif; ?>
        <span aria-current="page"><?= h(t('member.page', $page, $pages)) ?></span>
        <?php if ($page < $pages): ?><a href="<?= h($makeUrl($filter, $page + 1)) ?>" rel="next"><?= h(t('member.next')) ?></a><?php endif; ?>
      </nav><?php endif; ?>
    </section>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
