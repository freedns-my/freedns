<?php
declare(strict_types=1);

/** Dynamic DNS credentials: select the name explicitly; no write or secret exposure on list views. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
$user = require_user();
member_workspace_assets();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$ready = ddns_columns_ready();
$enabled = $ready && ddns_enabled();
$zones = ddns_zones();
$errors = [];
$showSecret = false;
$allowed = static function (array $domain) use ($enabled, $zones): bool {
    return $enabled && $domain['status'] === 'active' && in_array(strtolower((string)$domain['zone']), $zones, true)
        && empty($domain['delegated']) && !zone_dns_frozen((string)$domain['zone']);
};
$id = (int)post_scalar($_GET['id'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)post_scalar($_POST['domain_id'] ?? '');
    $action = post_scalar($_POST['action'] ?? '');
    $result = !$ready ? ['error' => t('val.ddns_own')] : member_locked_domain($user, $id,
        static function (array $domain) use ($allowed, $action): array {
            if ($action === 'revoke' && trim((string)($domain['ddns_token'] ?? '')) !== '') {
                ddns_revoke_token($domain);
                return ['notice' => 'ddns.revoked_done', 'list' => true];
            }
            if (!$allowed($domain)) { return ['error' => t('member.ddns_unavailable')]; }
            if ($action === 'create' || $action === 'reset') {
                if ($action === 'create') { ddns_token($domain, true); } else { ddns_reset_token($domain); }
                return ['notice' => $action === 'create' ? 'ddns.created' : 'ddns.reset_done'];
            }
            return $action === 'reveal' ? ['reveal' => true] : ['error' => t('val.ddns_own')];
        });
    if (isset($result['error'])) {
        $errors[] = $result['error'];
    } elseif (isset($result['notice'])) {
        if (empty($result['list'])) { $_SESSION['fd_ddns_reveal'] = [(int)$user['id'], $id]; }
        flash(t($result['notice']), 'ok');
        redirect(url('account/ddns.php' . (empty($result['list']) ? '?id=' . $id : '')));
    } elseif (!empty($result['reveal'])) {
        $showSecret = true;
    }
}
$reveal = $_SESSION['fd_ddns_reveal'] ?? null;
unset($_SESSION['fd_ddns_reveal']);
if ($reveal === [(int)$user['id'], $id]) {
    $showSecret = true;
}
$current = $ready && $id > 0 ? user_domain($user, $id) : null;
$names = [];
$otherCount = 0;
if ($ready && $current === null) {
    // The listing needs only the existence of a credential, never the token itself.
    foreach (db_all("SELECT id,name,zone,status,delegated,ddns_updated_at,
        (COALESCE(ddns_token, '') <> '') AS has_token FROM domains
        WHERE LOWER(registrant_email) = ? AND (status = 'active' OR COALESCE(ddns_token,'') <> '') ORDER BY name,id",
        [strtolower((string)$user['email'])]) as $row) {
        if ($allowed($row) || (int)$row['has_token'] === 1) { $names[] = $row; } else { $otherCount++; }
    }
}
page_header(t('ddns.heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
    <h1><?= h(t('ddns.heading')) ?></h1><p class="fd-work-hint"><?= h(t('ddns.intro')) ?></p></div></header>
  <?= error_list($errors) ?>
  <?php if (!$ready): ?><p class="msg error"><?= h(t('ddns.no_table')) ?></p>
  <?php else: ?>
    <?php if (!$enabled): ?><p class="msg info"><?= h(t('ddns.off')) ?></p><?php endif; ?>
    <p class="fd-work-hint"><?= h(t('member.ddns_zones', implode(', ', $zones))) ?></p>
    <?php if ($current !== null): $canUse = $allowed($current); $token = ddns_token($current, false); ?>
    <section class="fd-work-panel"><p class="fd-work-kicker"><a href="<?= h(url('account/ddns.php')) ?>"><?= h(t('ddns.all')) ?></a></p>
      <h2><bdi><?= h((string)$current['name']) ?></bdi></h2>
      <dl class="fd-object-facts">
        <div><dt><?= h(t('ddns.state')) ?></dt><dd><?= h(t($token === '' ? 'ddns.state_off' : 'ddns.state_on')) ?></dd></div>
        <div><dt><?= h(t('ddns.last')) ?></dt><dd><?= h((string)($current['ddns_updated_at'] ?? '—')) ?></dd></div>
      </dl>
      <?php if (!$canUse): ?><p class="msg info"><?= h(t('member.ddns_unavailable')) ?></p><?php endif; ?>
      <?php if ($token === '' && $canUse): ?>
        <p><?= h(t('ddns.no_token')) ?></p>
        <form method="post" action="<?= h(url('account/ddns.php?id=' . $id)) ?>"><?= csrf_field() ?>
          <input type="hidden" name="domain_id" value="<?= $id ?>"><button type="submit" name="action" value="create" class="btn btn-primary"><?= h(t('ddns.create')) ?></button>
        </form>
      <?php elseif ($token !== ''): ?>
        <?php if ($canUse && $showSecret): ?>
          <label for="ddns-token"><?= h(t('ddns.token')) ?></label>
          <input id="ddns-token" type="text" readonly autocomplete="off" value="<?= h($token) ?>" spellcheck="false">
          <label for="update-url"><?= h(t('ddns.url')) ?></label>
          <input id="update-url" type="text" readonly autocomplete="off" value="<?= h(ddns_url($token, (string)$current['name'])) ?>" spellcheck="false">
          <details class="fd-work-details"><summary><?= h(t('ddns.examples')) ?></summary>
            <pre class="wrap code-block"><?= h(t('ddns.example_curl', ddns_url($token, (string)$current['name']) . '&ip=1.2.3.4')) ?>

<?= h(t('ddns.example_router')) ?></pre>
          </details>
        <?php elseif ($canUse): ?>
          <form method="post" action="<?= h(url('account/ddns.php?id=' . $id)) ?>"><?= csrf_field() ?>
            <input type="hidden" name="domain_id" value="<?= $id ?>"><button type="submit" name="action" value="reveal" class="btn btn-outline"><?= h(t('member.show_ddns')) ?></button>
          </form>
        <?php endif; ?>
        <details class="fd-work-details"><summary><?= h(t('member.manage_credential')) ?></summary>
          <p><?= h(t('member.ddns_rotate_notice')) ?></p>
          <form method="post" class="fd-work-actions" action="<?= h(url('account/ddns.php?id=' . $id)) ?>"><?= csrf_field() ?>
            <input type="hidden" name="domain_id" value="<?= $id ?>">
            <?php if ($canUse): ?><button type="submit" name="action" value="reset" class="btn btn-outline"><?= h(t('ddns.reset')) ?></button><?php endif; ?>
            <button type="submit" name="action" value="revoke" class="btn btn-outline"><?= h(t('ddns.revoke')) ?></button>
          </form>
        </details>
      <?php endif; ?>
      <p class="fd-work-hint"><?= h(t('ddns.rules')) ?></p>
    </section>
    <?php else: ?>
    <section class="fd-work-panel"><h2><?= h(t('ddns.mine')) ?></h2>
      <?php if ($names): ?><ul class="fd-object-list"><?php foreach ($names as $row): ?>
        <li><a class="fd-domain-link" href="<?= h(url('account/ddns.php?id=' . (int)$row['id'])) ?>"><bdi><?= h((string)$row['name']) ?></bdi></a>
          <p class="fd-work-hint"><?= h(t((int)$row['has_token'] === 1 ? 'ddns.state_on' : 'ddns.state_off')) ?>
            &middot; <?= h(t('ddns.last')) ?>: <?= h((string)($row['ddns_updated_at'] ?? '—')) ?></p></li>
      <?php endforeach; ?></ul><?php else: ?><p><?= h(t('ddns.none')) ?></p><?php endif; ?>
      <?php if ($otherCount): ?><p class="fd-work-hint"><?= h(t('member.ddns_count', $otherCount)) ?></p><?php endif; ?>
    </section>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
