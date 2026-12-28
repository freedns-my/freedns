<?php
declare(strict_types=1);

/** The seller's own external-domain listings. Trading remains between the parties; no payment is taken here. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
$user = require_user();
member_workspace_assets();
$errors = [];
$uid = (int)$user['id'];
$live = market_enabled();
$action = post_scalar($_POST['action'] ?? '');
$id = (int)post_scalar($_GET['id'] ?? $_POST['id'] ?? '');
$fields = ['domain','registered_on','expires_on','registrar','transfer_price','price','currency','negotiable','contact_email','description'];
$input = [];
foreach ($fields as $field) { $input[$field] = trim(post_scalar($_POST[$field] ?? '')); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$live) {
        $errors[] = t('val.market_off');
    } elseif (in_array($action, ['create','update'], true)) {
        $result = $action === 'create' ? market_create($user, $input) : market_update($id, $user, $input);
        if (!empty($result['ok'])) {
            flash(t($action === 'create' ? 'market.created' : 'market.updated'), 'ok');
            redirect(url('account/market.php?id=' . ($action === 'create' ? (int)$result['id'] : $id)));
        }
        $errors[] = (string)$result['error'];
    } elseif (in_array($action, ['sold','withdraw'], true)) {
        $result = market_seller_status($id, $user, $action === 'sold' ? 'sold' : 'withdrawn');
        if (!empty($result['ok'])) {
            flash(t($action === 'sold' ? 'market.marked_sold' : 'market.withdrawn_ok'), 'ok');
            redirect(url('account/market.php?id=' . $id));
        }
        $errors[] = (string)$result['error'];
    }
}
$current = $live && $id > 0 ? db_one('SELECT * FROM market_listings WHERE user_id=? AND id=?', [$uid,$id]) : null;
$missing = $live && $id > 0 && $current === null;
$edit = $current === null || in_array($current['status'], ['active','pending','rejected'], true);
$draft = $current ?? ['currency' => 'USD', 'contact_email' => (string)$user['email']];
if ($errors !== [] && in_array($action, ['create','update'], true)) { $draft = $input; }
$val = static fn(string $key): string => (string)($draft[$key] ?? '');
$marketLink = static function (int $listing, int $p, int $ep, string $anchor = ''): string {
    $q = array_filter(['id'=>$listing,'page'=>$p > 1 ? $p : 0,'enquiries'=>$ep > 1 ? $ep : 0]);
    return url('account/market.php' . ($q ? '?' . http_build_query($q) : '') . ($anchor === '' ? '' : '#' . $anchor));
};
$mine = $requests = [];
$page = $pages = $epage = $epages = 1;
if ($live && !$missing) {
    if ($current === null) {
        $pages = max(1,(int)ceil((int)db_value('SELECT COUNT(*) FROM market_listings WHERE user_id=?', [$uid], 0) / 20));
        $page = min($pages,max(1,(int)post_scalar($_GET['page'] ?? '')));
        // Count enquiries, do not materialize up to 100 private messages for each listing just to count them.
        $mine = db_all("SELECT l.id,l.domain,l.price,l.currency,l.status,
              (SELECT COUNT(*) FROM market_enquiries e WHERE e.listing_id=l.id) AS enquiries
            FROM market_listings l WHERE l.user_id=? ORDER BY (l.status='pending') DESC,l.id DESC LIMIT 20 OFFSET "
            . (($page - 1) * 20), [$uid]);
    }
    $join = ' FROM market_enquiries e JOIN market_listings l ON l.id=e.listing_id WHERE l.user_id=?';
    $args = [$uid];
    if ($current) { $join .= ' AND l.id=?'; $args[] = $id; }
    $epages = max(1,(int)ceil((int)db_value('SELECT COUNT(*)' . $join,$args,0) / 20));
    $epage = min($epages,max(1,(int)post_scalar($_GET['enquiries'] ?? '')));
    $requests = db_all('SELECT e.id,e.created_at,e.buyer_name,e.buyer_email,e.message,l.domain' . $join
        . ' ORDER BY e.id DESC LIMIT 20 OFFSET ' . (($epage - 1) * 20), $args);
}
page_header(t('market.mine_heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
    <h1><?= $current ? '<bdi>' . h((string)$current['domain']) . '</bdi>' : h(t('market.mine_heading')) ?></h1>
    <p class="fd-work-hint"><?= h($current ? market_status_text((string)$current['status']) : t('market.mine_intro')) ?></p>
  </div>
  <?php if ($current || $missing): ?><a class="btn btn-outline" href="<?= h($marketLink(0,1,1)) ?>"><?= h(t('market.back_mine')) ?></a>
  <?php elseif ($live): ?><a class="btn btn-outline" href="#offer"><?= h(t('market.new_heading')) ?></a><?php endif; ?>
  </header>
  <?= error_list($errors) ?>
  <?php if (!$live): ?><p class="msg info"><?= h(t('market.off')) ?></p>
  <?php elseif ($missing): ?><p class="msg info"><?= h(t('val.market_own')) ?></p>
  <?php else: ?>
  <aside class="fd-work-panel fd-market-disclaimer"><strong><?= h(t('market.disclaimer_heading')) ?></strong><p><?= h(market_disclaimer()) ?></p></aside>
  <?php if (!$current): ?>
    <section class="fd-work-panel" id="listings">
      <h2><?= h(t('market.mine_heading')) ?></h2>
      <?php if (!$mine): ?><p><?= h(t('market.none')) ?></p>
      <?php else: ?><ul class="fd-object-list"><?php foreach ($mine as $row): ?>
        <li><div class="fd-work-section-head">
          <a class="fd-domain-link" href="<?= h($marketLink((int)$row['id'],1,1)) ?>"><bdi><?= h((string)$row['domain']) ?></bdi></a>
          <span class="vc-pill <?= member_status_class((string)$row['status']) ?>"><?= h(market_status_text((string)$row['status'])) ?></span></div>
          <dl class="fd-object-facts">
            <div><dt><?= h(t('market.price')) ?></dt><dd><?= h(market_money($row['price'])) ?> <?= h(market_currency_text((string)$row['currency'])) ?></dd></div>
            <div><dt><?= h(t('market.enquiries_count')) ?></dt><dd><?= (int)$row['enquiries'] ?></dd></div>
          </dl></li><?php endforeach; ?></ul><?php endif; ?>
      <?php if ($pages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('market.mine_heading')) ?>">
        <?php if ($page > 1): ?><a rel="prev" href="<?= h($marketLink(0,$page-1,$epage,'listings')) ?>"><?= h(t('member.prev')) ?></a><?php endif; ?>
        <span><?= h(t('member.page',$page,$pages)) ?></span>
        <?php if ($page < $pages): ?><a rel="next" href="<?= h($marketLink(0,$page+1,$epage,'listings')) ?>"><?= h(t('member.next')) ?></a><?php endif; ?>
      </nav><?php endif; ?>
    </section>
  <?php elseif ($current['status'] === 'rejected' && trim((string)$current['reject_reason']) !== ''): ?>
    <p class="msg error"><?= h(t('market.reject_reason')) ?>: <?= h((string)$current['reject_reason']) ?></p>
  <?php endif; ?>
  <?php if ($edit): ?>
    <section class="fd-work-panel" id="offer"><h2><?= h(t($current ? 'market.save' : 'market.new_heading')) ?></h2>
      <?php if (!$current): ?><p class="fd-work-hint"><?= h(t('market.new_intro')) ?></p><?php endif; ?>
      <form method="post" action="<?= h($marketLink($id,1,1,'offer')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="<?= $current ? 'update' : 'create' ?>">
        <?php if ($current): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>
        <label for="market-domain"><?= h(t('market.domain')) ?></label>
        <input id="market-domain" name="domain" type="text" maxlength="190" value="<?= h($val('domain')) ?>" required spellcheck="false" autocomplete="off" placeholder="example.com" aria-describedby="market-domain-hint">
        <p id="market-domain-hint" class="fd-work-hint"><?= h(t('market.domain_hint')) ?></p>
        <div class="fd-market-fields">
        <?php foreach (['registered_on','expires_on'] as $date): ?><div>
          <label for="m-<?= $date ?>"><?= h(t('market.' . $date)) ?></label>
          <input id="m-<?= $date ?>" type="date" name="<?= $date ?>" value="<?= h($val($date)) ?>" placeholder="YYYY-MM-DD">
        </div><?php endforeach; ?>
        </div>
        <label for="m-registrar"><?= h(t('market.registrar')) ?></label>
        <input id="m-registrar" name="registrar" maxlength="190" value="<?= h($val('registrar')) ?>">
        <div class="fd-market-fields">
        <?php foreach (['price','transfer_price'] as $money): ?><div>
          <label for="m-<?= $money ?>"><?= h(t('market.' . $money)) ?></label>
          <input id="m-<?= $money ?>" name="<?= $money ?>" type="text" inputmode="decimal" maxlength="11" value="<?= h($val($money)) ?>"<?= $money==='price' ? ' required' : '' ?>>
        </div><?php endforeach; ?>
        <div><label for="m-currency"><?= h(t('market.currency')) ?></label><select id="m-currency" name="currency">
          <?php foreach (market_currencies() as $code=>$label): ?><option value="<?= h($code) ?>"<?= $val('currency') === $code ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
        </select></div>
        </div>
        <p><label class="fd-work-check"><input type="checkbox" name="negotiable" value="1"<?= $val('negotiable') === '1' ? ' checked' : '' ?>> <?= h(t('market.negotiable')) ?></label></p>
        <label for="m-contact"><?= h(t('market.contact_email')) ?></label>
        <input id="m-contact" name="contact_email" type="email" maxlength="190" value="<?= h($val('contact_email')) ?>" aria-describedby="m-contact-help">
        <p class="fd-work-hint" id="m-contact-help"><?= h(t('market.contact_hint')) ?></p>
        <label for="m-description"><?= h(t('market.description')) ?></label>
        <textarea id="m-description" name="description" rows="5" maxlength="10000"><?= h($val('description')) ?></textarea>
        <p><button class="btn btn-primary" type="submit"><?= h(t($current ? 'market.save' : 'market.submit')) ?></button></p>
      </form><p class="fd-work-hint"><?= h(t('market.review_hint')) ?></p>
    </section>
  <?php elseif ($current): ?>
    <section class="fd-work-panel"><h2><?= h(t('market.price')) ?></h2>
      <p><?= h(market_money($current['price'])) ?> <?= h(market_currency_text((string)$current['currency'])) ?></p>
      <?php if (trim((string)$current['description']) !== ''): ?><p><?= nl2br(h((string)$current['description'])) ?></p><?php endif; ?>
    </section>
  <?php endif; ?>
  <?php if ($current && in_array($current['status'],['active','pending'],true)): ?>
    <section class="fd-work-panel"><h2><?= h(t('market.status_heading')) ?></h2><div class="fd-work-actions">
      <?php foreach (['sold'=>'market.mark_sold','withdraw'=>'market.withdraw'] as $op=>$key): ?>
      <details class="fd-work-details"><summary><?= h(t($key)) ?></summary>
        <form method="post" action="<?= h($marketLink($id,1,1)) ?>"><?= csrf_field() ?>
          <input name="id" type="hidden" value="<?= $id ?>"><input name="action" type="hidden" value="<?= $op ?>">
          <p><button class="btn btn-outline" type="submit"><?= h(t($key)) ?></button></p>
        </form>
      </details><?php endforeach; ?>
    </div>
      <?php if ($current['status'] === 'active'): ?><p><a href="<?= h(url('market.php?id=' . $id)) ?>"><?= h(t('market.view_public')) ?></a></p><?php endif; ?>
    </section>
  <?php endif; ?>
  <section class="fd-work-panel" id="enquiries">
    <h2><?= h(t($current ? 'market.enquiries' : 'market.all_enquiries')) ?></h2>
    <?php if (!$requests): ?><p><?= h(t('market.no_enquiries')) ?></p>
    <?php else: ?><ul class="fd-object-list"><?php foreach ($requests as $r): ?><li>
      <div class="fd-work-section-head"><strong><bdi><?= h((string)$r['domain']) ?></bdi></strong><time><?= h(format_date($r['created_at'])) ?></time></div>
      <dl class="fd-object-facts"><div><dt><?= h(t('market.buyer')) ?></dt><dd><?= h((string)$r['buyer_name']) ?><br><?= h((string)$r['buyer_email']) ?></dd></div></dl>
      <?php if (trim((string)$r['message']) !== ''): ?><p><?= nl2br(h((string)$r['message'])) ?></p><?php endif; ?>
    </li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($epages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('market.enquiries')) ?>">
      <?php if ($epage > 1): ?><a rel="prev" href="<?= h($marketLink($id,$page,$epage-1,'enquiries')) ?>"><?= h(t('member.prev')) ?></a><?php endif; ?>
      <span><?= h(t('member.page',$epage,$epages)) ?></span>
      <?php if ($epage < $epages): ?><a rel="next" href="<?= h($marketLink($id,$page,$epage+1,'enquiries')) ?>"><?= h(t('member.next')) ?></a><?php endif; ?>
    </nav><?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
