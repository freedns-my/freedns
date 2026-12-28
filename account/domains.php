<?php
declare(strict_types=1);

/** The signed-in holder's domain portfolio. Searching, filtering and paging need no JavaScript. */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';

fd_start_session();
$user = require_user();
member_workspace_assets();
$filter = member_portfolio_filter($_GET);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (post_scalar($_POST['action'] ?? '') === 'renew') {
        $target = user_domain($user, (int)post_scalar($_POST['id'] ?? 0));
        if ($target === null) {
            flash(t('account.manage_not_found'), 'error');
        } elseif (!in_array($target['status'], ['active', 'suspended'], true)) {
            flash(t('account.renewed_failed'), 'error');
        } else {
            $gate = domain_renewal_gate($target);
            if (!$gate['ok'] && $gate['reason'] === 'permanent') {
                flash(t('account.renewed_permanent'), 'info');
            } elseif (!$gate['ok']) {
                flash(t('member.next_renewal', (string)$gate['next_at']), 'info');
            } else {
                $renewed = renew_domain($target);
                flash(!empty($renewed['ok'])
                    ? t('account.renewed_ok', (string)$renewed['expires_at'])
                    : t('account.renewed_failed'), !empty($renewed['ok']) ? 'ok' : 'error');
            }
        }
        redirect(member_portfolio_link($filter));
    }
}

$list = member_portfolio($user, $filter);
$filter['page'] = $list['page'];
$filtering = $filter['q'] !== '' || $filter['status'] !== '';
$selfService = setting_bool('self_service', true);
$deleteEnabled = function_exists('domain_delete_enabled') && domain_delete_enabled();

page_header(t('account.my_domains'));
?>
<div class="fd-workspace">
  <header class="fd-work-head">
    <div><p class="fd-work-kicker"><?= h(t('account.console_heading')) ?></p>
      <h1><?= h(t('account.my_domains')) ?></h1>
    </div>
    <a class="btn btn-primary" href="<?= h(url('account/new-domain.php')) ?>"><?= h(t('nav.request')) ?></a>
  </header>
  <dl class="fd-work-metrics">
    <div><dt><?= h(t('account.my_domains')) ?></dt><dd><?= $list['total'] ?></dd></div>
    <div><dt><?= h(status_text('active')) ?></dt><dd><?= $list['counts']['active'] ?? 0 ?></dd></div>
    <div><dt><?= h(status_text('pending')) ?></dt><dd><?= $list['counts']['pending'] ?? 0 ?></dd></div>
    <div><dt><?= h(t('status.records')) ?></dt><dd><?= $list['records'] ?></dd></div>
  </dl>

  <section class="fd-work-panel" aria-labelledby="portfolio-filter">
    <h2 id="portfolio-filter"><?= h(t('member.find_domain')) ?></h2>
    <form class="fd-work-filter" method="get" action="<?= h(url('account/domains.php')) ?>">
      <label for="portfolio-query"><?= h(t('list.search')) ?>
        <input type="search" id="portfolio-query" name="q" value="<?= h($filter['q']) ?>"
               maxlength="190" autocomplete="off" spellcheck="false">
      </label>
      <label for="portfolio-status"><?= h(t('status.status')) ?>
        <select id="portfolio-status" name="status">
          <option value=""><?= h(t('member.all_status')) ?></option>
          <?php foreach (['active', 'pending', 'suspended', 'rejected', 'deleted'] as $status): ?>
          <option value="<?= h($status) ?>"<?= $filter['status'] === $status ? ' selected' : '' ?>>
            <?= h(status_text($status)) ?> (<?= $list['counts'][$status] ?? 0 ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit" class="btn btn-outline"><?= h(t('list.search_btn')) ?></button>
      <?php if ($filtering): ?><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('list.reset')) ?></a><?php endif; ?>
    </form>
  </section>

  <?php if ($list['matched'] === 0): ?>
    <div class="fd-work-empty">
      <h2><?= h(t($filtering ? 'list.none' : 'member.empty')) ?></h2>
      <a href="<?= h(url($filtering ? 'account/domains.php' : 'account/new-domain.php')) ?>">
        <?= h(t($filtering ? 'list.reset' : 'nav.request')) ?>
      </a>
    </div>
  <?php else: ?>
    <h2 class="fd-work-list-title"><?= h(t('member.results', $list['matched'])) ?></h2>
    <ul class="fd-domain-list">
      <?php foreach ($list['rows'] as $domain): ?>
        <?php
        $id = (int)$domain['id'];
        $status = (string)$domain['status'];
        $canManage = $selfService && in_array($status, ['active', 'pending'], true);
        $renew = domain_renewal_gate($domain);
        ?>
        <li class="fd-domain-row">
          <div class="fd-domain-id">
            <span class="vc-pill <?= member_status_class($status) ?>"><?= h(status_text($status)) ?></span>
            <?php if (!empty($domain['reserved'])): ?>
              <span class="small"><?= h(t('account.reserved_mark')) ?></span>
            <?php endif; ?>
            <h3><bdi><?= h((string)$domain['name']) ?></bdi></h3>
          </div>
          <dl class="fd-domain-meta">
            <div><dt><?= h(t('status.records')) ?></dt><dd><?= (int)$domain['record_count'] ?></dd></div>
            <div><dt><?= h(t('account.col_change')) ?></dt><dd><?= (int)$domain['change_count'] ?></dd></div>
            <div><dt><?= h(t('list.col_registered')) ?></dt><dd><?= h(format_date((string)$domain['created_at'])) ?></dd></div>
            <div><dt><?= h(t('member.updated')) ?></dt><dd><?= h(format_date((string)($domain['updated_at'] ?? $domain['created_at']))) ?></dd></div>
          </dl>
          <div class="fd-domain-renewal">
            <strong><?= h(member_expiry_text($domain)) ?></strong>
            <?php if (in_array($status, ['active', 'suspended'], true) && domain_is_renewable($domain)): ?>
              <?php if ($renew['ok']): ?>
                <form method="post" action="<?= h(member_portfolio_link($filter)) ?>">
                  <?= csrf_field() ?><input type="hidden" name="action" value="renew">
                  <input type="hidden" name="id" value="<?= $id ?>">
                  <button type="submit" class="btn btn-outline btn-sm"
                          aria-label="<?= h(t('member.renew_named', (string)$domain['name'])) ?>"><?= h(t('member.renew')) ?></button>
                </form>
              <?php else: ?>
                <span class="small"><?= h(t('member.next_renewal', $renew['next_at'])) ?></span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <div class="fd-domain-actions">
            <a class="btn btn-outline btn-sm"
               href="<?= h(url('account/manage.php?id=' . $id)) ?>">
              <?= h(t($canManage ? 'account.action_manage' : 'member.view')) ?>
              <span class="fd-visually-hidden"><?= h((string)$domain['name']) ?></span>
            </a>
            <?php if ($status === 'active' && $deleteEnabled): ?>
              <a class="fd-work-secondary" href="<?= h(url('account/manage.php?id=' . $id . '#delete-domain')) ?>">
                <?= h(t('member.delete')) ?><span class="fd-visually-hidden"><?= h((string)$domain['name']) ?></span>
              </a>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($list['pages'] > 1): ?>
      <nav class="fd-work-pages" aria-label="<?= h(t('member.pages')) ?>">
        <?php if ($list['page'] > 1): ?>
          <a rel="prev" href="<?= h(member_portfolio_link($filter, $list['page'] - 1)) ?>"><?= h(t('member.prev')) ?></a>
        <?php endif; ?>
        <span aria-current="page"><?= h(t('member.page', $list['page'], $list['pages'])) ?></span>
        <?php if ($list['page'] < $list['pages']): ?>
          <a rel="next" href="<?= h(member_portfolio_link($filter, $list['page'] + 1)) ?>"><?= h(t('member.next')) ?></a>
        <?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
  <details class="fd-work-details">
    <summary><?= h(t('member.renewal_policy')) ?></summary>
    <p><?= h(t('member.renewal_terms', renewal_days(), renewal_interval_days(), renewal_grace_days())) ?></p>
    <p><?= h(t('member.release_terms')) ?></p>
  </details>
</div>
<?php page_footer(); ?>
