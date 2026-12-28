<?php
declare(strict_types=1);

/** freedns.my - console: use my own name servers (delegation) for a name. */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
member_workspace_assets();

$user   = require_user();
$errors = [];
$action = (string)($_POST['action'] ?? '');

/* ------------------------------------------------------------------ POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $domain = user_domain($user, (int)post_scalar($_POST['domain_id'] ?? 0));

    if ($domain === null) {
        $errors[] = t('val.ns_own');
    } elseif (function_exists('zone_dns_frozen') && zone_dns_frozen((string)$domain['zone'])) {
        $errors[] = t('member.frozen');
    } elseif ($action === 'clear') {
        $result = ns_clear($domain);
        if ($result['ok']) {
            flash(ns_cleared_message((string)$domain['zone']), 'ok');
            redirect(url('account/nameservers.php?zone=' . rawurlencode((string)$domain['zone']) . '&domain=' . (int)$domain['id']));
        }
        $errors[] = $result['error'];
    } elseif ($action === 'apply') {
        $check = ns_validate(
            $domain,
            (array)($_POST['ns'] ?? [])
        );
        if (!$check['ok']) {
            $errors[] = $check['error'];
        } else {
            $result = ns_apply($domain, $check['nameservers']);
            if ($result['ok']) {
                flash(t('ns.applied'), 'ok');
                redirect(url('account/nameservers.php?zone=' . rawurlencode((string)$domain['zone']) . '&domain=' . (int)$domain['id']));
            }
            $errors[] = $result['error'];
        }
    }
}

/* Ownership was checked above for the POST. For the picker we only need active
 * names, not two correlated record/change counts for every domain the holder has. */
$ready = ns_columns_ready();
$eligible = [];
$zones = [];
$permissions = [];
if ($ready) {
    $candidates = db_all("SELECT id, name, zone, nameservers, delegated FROM domains
        WHERE LOWER(registrant_email) = ? AND status = 'active' ORDER BY zone, name, id", [strtolower((string)$user['email'])]);
    foreach ($candidates as $candidate) {
        $zoneName = (string)$candidate['zone'];
        if (!array_key_exists($zoneName, $permissions)) {
            $permissions[$zoneName] = ns_zone_allows($zoneName) && !zone_dns_frozen($zoneName);
        }
        if ($permissions[$zoneName]) {
            $eligible[(int)$candidate['id']] = $candidate;
            $zones[$zoneName] = true;
        }
    }
}
$zone = post_scalar($_GET['zone'] ?? '');
if (!isset($zones[$zone])) {
    $zone = (string)(array_key_first($zones) ?? '');
}
$wantId = (int)post_scalar($_POST['domain_id'] ?? $_GET['domain'] ?? $_GET['id'] ?? '');
$one = $eligible[$wantId] ?? null;
if ($one !== null) {
    $zone = (string)$one['zone'];
}
$pageUrl = url('account/nameservers.php?zone=' . rawurlencode($zone));
page_header(t('ns.heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker">
    <a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a></p>
    <h1><?= h(t('ns.heading')) ?></h1>
    <p class="fd-work-hint"><?= h(t('ns.intro')) ?></p>
  </div></header>
  <?= error_list($errors) ?>
  <?php if (!$ready || $eligible === []): ?>
  <div class="fd-work-empty"><p><?= h(t(!$ready ? 'ns.no_table' : 'ns.none')) ?></p></div>
  <?php else: ?>
  <section class="fd-work-panel" aria-labelledby="eligible-suffixes">
    <h2 id="eligible-suffixes"><?= h(t('ns.zone')) ?></h2>
    <nav class="fd-work-tabs" aria-labelledby="eligible-suffixes">
    <?php foreach (array_keys($zones) as $name): ?>
      <a href="<?= h(url('account/nameservers.php?zone=' . rawurlencode((string)$name))) ?>"<?= $name === $zone ? ' aria-current="true"' : '' ?>>
        .<?= h((string)$name) ?></a>
    <?php endforeach; ?>
    </nav>
  </section>
  <?php if ($one === null): ?>
  <section class="fd-work-panel" aria-labelledby="eligible-domains">
    <h2 id="eligible-domains"><?= h(t('account.my_domains')) ?> <code>.<?= h($zone) ?></code></h2>
    <ul class="fd-ns-choices">
      <?php foreach ($eligible as $candidate): if ($candidate['zone'] !== $zone) { continue; } ?>
        <li><div><strong><bdi><?= h((string)$candidate['name']) ?></bdi></strong>
          <p class="fd-work-hint"><?= h(t((int)$candidate['delegated'] === 1 ? 'ns.state_delegated' : 'ns.state_here')) ?></p>
          <?php if ($stored = ns_of_domain($candidate)): ?><code><?= h(implode(', ', $stored)) ?></code><?php endif; ?>
        </div>
        <a class="btn btn-outline" href="<?= h($pageUrl . '&domain=' . (int)$candidate['id']) ?>">
          <?= h(t('ns.open')) ?><span class="fd-visually-hidden"><?= h((string)$candidate['name']) ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php else: ?>
  <?php
    $delegated = (int)$one['delegated'] === 1;
    $current = ns_effective_of_domain($one);
    $formServers = $errors !== [] && $action === 'apply' && is_array($_POST['ns'] ?? null)
        ? array_map('post_scalar', array_slice(array_values($_POST['ns']), 0, 4)) : ns_of_domain($one);
  ?>
  <section class="fd-work-panel" aria-labelledby="custom-ns">
    <p class="fd-work-kicker"><a href="<?= h($pageUrl) ?>">.<?= h($zone) ?></a></p>
    <h2 id="custom-ns"><bdi><?= h((string)$one['name']) ?></bdi></h2>
    <p class="vc-pill <?= $delegated ? 'vc-pill-warn' : 'vc-pill-ok' ?>"><?= h(t($delegated ? 'ns.state_delegated' : 'ns.state_here')) ?></p>
    <h3><?= h(t('ns.servers')) ?></h3>
    <?php if ($current === []): ?><p class="fd-work-hint"><?= h(t('member.ns_auto')) ?></p>
    <?php else: ?><ul class="fd-work-hosts"><?php foreach ($current as $host): ?><li><code><?= h($host) ?></code></li><?php endforeach; ?></ul><?php endif; ?>
    <form method="post" action="<?= h($pageUrl . '&domain=' . (int)$one['id']) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="apply">
      <input type="hidden" name="domain_id" value="<?= (int)$one['id'] ?>">
      <p class="fd-work-hint" id="ns-help"><?= h(t('ns.glue_hint')) ?></p>
      <div class="fd-work-ns-fields">
        <?php for ($i = 0; $i < 4; $i++): ?>
          <label for="ns<?= $i ?>"><?= h(t('ns.server', (string)($i + 1))) ?>
            <input type="text" id="ns<?= $i ?>" name="ns[]" value="<?= h((string)($formServers[$i] ?? '')) ?>" maxlength="190"
                   autocomplete="off" spellcheck="false" aria-describedby="ns-help"<?= $i < 2 ? ' required' : '' ?>></label>
        <?php endfor; ?>
      </div>
      <button type="submit" class="btn btn-primary"><?= h(t('ns.apply')) ?></button>
    </form>
    <?php if ($delegated): ?>
    <form method="post" action="<?= h($pageUrl . '&domain=' . (int)$one['id']) ?>" class="fd-work-details">
      <?= csrf_field() ?><input type="hidden" name="action" value="clear">
      <input type="hidden" name="domain_id" value="<?= (int)$one['id'] ?>">
      <p class="fd-work-hint"><?= h(ns_switch_warning_text((string)$one['zone'])) ?></p>
      <button type="submit" class="btn btn-outline"><?= h(t('ns.clear')) ?></button>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <p class="fd-work-hint"><?= h(t('ns.note')) ?></p>
  <?php endif; ?>
  <p><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.back_to_console')) ?></a></p>
</div>
<?php page_footer(); ?>
