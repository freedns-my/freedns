<?php
declare(strict_types=1);

/** freedns.my - public market place: domains offered for sale by console accounts. */

require __DIR__ . '/inc/bootstrap.php';

$user   = user_session_available() ? current_user() : null;
$errors = [];

$id      = (int)($_GET['id'] ?? 0);
$listing = $id > 0 ? market_by_id($id) : null;
if ($listing !== null && !in_array((string)$listing['status'], ['active', 'sold'], true)) {
    $listing = null;
}
if ($listing !== null && $user !== null && (int)$listing['user_id'] === (int)$user['id']) {
    // The seller looking at his own offer: fine, just no "apply to buy".
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'enquire') {
    csrf_verify();
    $target = market_by_id((int)($_POST['id'] ?? 0));
    if ($user === null) {
        flash(t('market.login_first'), 'error');
        redirect(url('account/login.php'));
    }
    if ($target === null) {
        $errors[] = t('val.market_closed');
    } else {
        $result = market_enquire(
            $target,
            $user,
            trim((string)($_POST['contact_email'] ?? '')),
            trim((string)($_POST['contact_name'] ?? '')),
            trim((string)($_POST['message'] ?? ''))
        );
        if ($result['ok']) {
            flash(t('market.sent'), 'ok');
            redirect(url('market.php?id=' . (int)$target['id']));
        }
        $errors[] = $result['error'];
    }
}

$filters = [
    'q' => registry_query_text('q', 190),
    'suffix' => registry_query_text('suffix', 63),
    'max' => registry_query_text('max', 12),
];
$enabled = market_enabled();
$offers = [];
if ($enabled && $listing === null) {
    $page = max(1, (int)registry_query_text('page', 10));
    $pager = paginate(market_public_count($filters), 25, $page);
    $offers = market_public($filters, 25, (int)$pager['offset']);
}

page_header($listing === null ? t('market.heading') : (string)$listing['domain']);
?>
<div class="registry-market">
<div class="msg info"><strong><?= h(t('market.disclaimer_heading')) ?></strong>
  <div><?= h(market_disclaimer()) ?></div>
</div>

<?php if (!$enabled): ?>
<div class="msg info"><?= h(t('market.off')) ?></div>
<?php elseif ($listing !== null): ?>

<div class="registry-panel">
<table class="registry-reference-table">
  <tr><th scope="row"><?= h(t('market.price')) ?></th><td><strong><?= h(market_money((string)$listing['price'])) ?>
      <?= h(market_currency_text((string)$listing['currency'])) ?></strong>
      <?= (int)$listing['negotiable'] === 1 ? ' &middot; ' . h(t('market.negotiable')) : '' ?></td></tr>
  <tr><th scope="row"><?= h(t('market.transfer_price')) ?></th>
      <td><?= h(market_money((string)$listing['transfer_price'])) ?> <?= h((string)$listing['currency']) ?></td></tr>
  <tr><th scope="row"><?= h(t('market.registered_on')) ?></th><td><?= h((string)($listing['registered_on'] ?? '-')) ?></td></tr>
  <tr><th scope="row"><?= h(t('market.expires_on')) ?></th><td><?= h((string)($listing['expires_on'] ?? '-')) ?></td></tr>
  <tr><th scope="row"><?= h(t('market.registrar')) ?></th><td><?= h((string)($listing['registrar'] ?? '-')) ?></td></tr>
  <tr><th scope="row"><?= h(t('market.status_heading')) ?></th><td><?= h(market_status_text((string)$listing['status'])) ?></td></tr>
  <tr><th scope="row"><?= h(t('market.listed')) ?></th><td><?= h(format_date((string)$listing['created_at'])) ?></td></tr>
</table>
</div>
<p class="small">
<a href="<?= h(url('abuse.php?domain=' . rawurlencode((string)$listing['domain']))) ?>">
  <?= h(t('market.report_link')) ?></a>
</p>

<?php if (trim((string)($listing['description'] ?? '')) !== ''): ?>
<h3><?= h(t('market.description')) ?></h3>
<p><?= nl2br(h((string)$listing['description'])) ?></p>
<?php endif; ?>

<?php if ((string)$listing['status'] === 'sold'): ?>
<div class="msg info"><?= h(t('market.sold_note')) ?></div>
<?php elseif ($user !== null && (int)$listing['user_id'] === (int)$user['id']): ?>
<div class="msg info"><?= h(t('market.own_offer')) ?></div>
<?php elseif ($user === null): ?>
<h3><?= h(t('market.buy_heading')) ?></h3>
<p><?= t('market.login_first_help', '<a href="' . h(url('account/login.php')) . '">'
    . h(t('account.login_heading')) . '</a>', '<a href="' . h(url('account/register.php')) . '">'
    . h(t('account.register_heading')) . '</a>') ?></p>
<?php else: ?>
<h3><?= h(t('market.buy_heading')) ?></h3>
<p><?= h(t('market.buy_intro', (string)$listing['contact_email'] === (string)$listing['seller_email']
    ? t('market.buy_intro_account')
    : t('market.buy_intro_custom'))) ?></p>
<?= error_list($errors) ?>
<form method="post" action="<?= h(url('market.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="enquire">
<input type="hidden" name="id" value="<?= (int)$listing['id'] ?>">
<label for="contact_name"><?= h(t('market.your_name')) ?></label>
<input type="text" id="contact_name" name="contact_name" maxlength="190"
       value="<?= h((string)$user['username']) ?>">
<label for="contact_email"><?= h(t('market.your_email')) ?></label>
<input type="email" autocapitalize="none" spellcheck="false" id="contact_email" name="contact_email" maxlength="190" value="<?= h((string)$user['email']) ?>">
<p class="hint"><?= h(t('market.email_hint')) ?></p>
<label for="message"><?= h(t('market.message')) ?></label>
<textarea id="message" name="message" rows="4"></textarea>
<p><input type="submit" value="<?= h(t('market.send')) ?>"></p>
</form>
<?php endif; ?>

<p><a href="<?= h(url('market.php')) ?>"><?= h(t('market.back')) ?></a></p>

<?php else: ?>

<p><?= h(t('market.intro')) ?></p>

<div class="registry-panel">
    <form class="registry-search-grid registry-market-filter" method="get" action="<?= h(url('market.php')) ?>">
        <div><label for="q"><?= h(t('market.search')) ?></label>
            <input type="search" id="q" name="q" maxlength="190" value="<?= h($filters['q']) ?>">
        </div>
        <div><label for="suffix"><?= h(t('market.suffix')) ?></label>
            <input type="text" id="suffix" name="suffix" maxlength="63" value="<?= h($filters['suffix']) ?>"
                   autocapitalize="none" spellcheck="false" placeholder="com">
        </div>
        <div><label for="max"><?= h(t('market.max_price')) ?></label>
            <input type="text" id="max" name="max" maxlength="12" inputmode="decimal" value="<?= h($filters['max']) ?>">
        </div>
        <button class="btn btn-primary" type="submit"><?= h(t('market.filter')) ?></button>
    </form>
    <?php if ($filters['q'] !== '' || $filters['suffix'] !== '' || $filters['max'] !== ''): ?>
        <a class="registry-reset" href="<?= h(url('market.php')) ?>"><?= h(t('market.reset')) ?></a>
    <?php endif; ?>
</div>

<?= error_list($errors) ?>

<?php if ($offers === []): ?>
<p class="registry-empty"><?= h(t('market.empty')) ?></p>
<?php elseif (theme_active() === 'classic'): ?>
<table>
    <thead><tr>
        <?php foreach (['domain', 'price', 'transfer_price', 'expires_on', 'registrar'] as $column): ?>
            <th scope="col"><?= h(t('market.' . $column)) ?></th>
        <?php endforeach; ?>
    </tr></thead>
    <tbody>
        <?php foreach ($offers as $offer): ?>
            <tr>
                <td>
                    <?php if ($offer['pinned']): ?><span class="pill"><?= h(t('market.pinned')) ?></span><?php endif; ?>
                    <a href="<?= h(url('market.php?id=' . (int)$offer['id'])) ?>"><code><?= h($offer['domain']) ?></code></a>
                    <?php if ($offer['negotiable']): ?><span class="small"><?= h(t('market.negotiable')) ?></span><?php endif; ?>
                    <br><span class="small"><?= h(shorten((string)($offer['description'] ?? ''), 90)) ?></span>
                </td>
                <td><?= h(market_money((string)$offer['price'])) ?> <?= h(market_currency_text($offer['currency'])) ?></td>
                <td><?= h(market_money((string)$offer['transfer_price'])) ?> <?= h($offer['currency']) ?></td>
                <td><?= h($offer['expires_on'] ?? '-') ?></td><td><?= h($offer['registrar'] ?? '-') ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<ul class="registry-results">
    <?php foreach ($offers as $offer): ?>
        <li class="registry-offer">
            <div class="registry-identity">
                <a href="<?= h(url('market.php?id=' . (int)$offer['id'])) ?>"><strong><?= h($offer['domain']) ?></strong></a>
                <?php if ((int)$offer['pinned'] === 1): ?><span class="pill"><?= h(t('market.pinned')) ?></span><?php endif; ?>
                <?php if ($offer['description'] !== ''): ?><p class="registry-hint">
                    <?= h(shorten((string)($offer['description'] ?? ''), 90)) ?>
                </p><?php endif; ?>
            </div>
            <dl class="registry-facts">
                <div><dt><?= h(t('market.price')) ?></dt>
                    <dd><?= h(market_money((string)$offer['price'])) ?> <?= h(market_currency_text($offer['currency'])) ?>
                        <?php if ((int)$offer['negotiable'] === 1): ?><small><?= h(t('market.negotiable')) ?></small><?php endif; ?>
                    </dd></div>
                <div><dt><?= h(t('market.transfer_price')) ?></dt>
                    <dd><?= h(market_money((string)$offer['transfer_price'])) ?> <?= h($offer['currency']) ?></dd></div>
                <div><dt><?= h(t('market.expires_on')) ?></dt><dd><?= h($offer['expires_on'] ?? '-') ?></dd></div>
                <div><dt><?= h(t('market.registrar')) ?></dt><dd><?= h($offer['registrar'] ?? '-') ?></dd></div>
            </dl>
        </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
<?php if ($offers !== []): ?>
<?= page_links($pager, $filters) ?>
<?php endif; ?>

<p class="hint">
<?= t('market.sell_hint', '<a href="' . h(url('account/market.php')) . '">' . h(t('market.sell_link')) . '</a>') ?>
</p>
<?php endif; ?>
</div>
<?php
page_footer();
