<?php
declare(strict_types=1);

/**
 * freedns.my - administration: the zones (suffixes) names are handed out under.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin  = require_admin();
require_owner('The suffix list');
$errors = [];
// Older stock installs have the full zone editor but not these two optional controls.
// Detect actual columns; never guess that an unavailable flag means "off".
$zones = zone_list();
$zoneColumns = $zones ? array_keys($zones[0]) : array_column(db_all('SHOW COLUMNS FROM zones'), 'Field');
$zoneOptions = [];
foreach (['third_party', 'dns_frozen'] as $option) {
    $zoneOptions[$option] = in_array($option, $zoneColumns, true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id            = (int)($_POST['id'] ?? 0);
        $name          = strtolower(trim((string)($_POST['name'] ?? '')));
        $title         = trim((string)($_POST['title'] ?? ''));
        $titleZh       = trim((string)($_POST['title_zh'] ?? ''));
        $description   = trim((string)($_POST['description'] ?? ''));
        $descriptionZh = trim((string)($_POST['description_zh'] ?? ''));
        $cfZoneId      = trim((string)($_POST['cf_zone_id'] ?? ''));
        $maxPerEmail   = (int)($_POST['max_domains_per_email'] ?? 0);
        $sortOrder     = (int)($_POST['sort_order'] ?? 0);

        /* A suffix normally has at least two labels, but Handshake roots such as "3fmc" are single-label
         * TLDs; they are valid zones too. */
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $name)
            || strlen($name) > 190) {
            $errors[] = 'The zone name must be a domain name such as freedns.my or asia.ci (a single-label Handshake suffix is accepted too).';
        } else {
            $clash = db_one('SELECT id FROM zones WHERE name = ? AND id <> ?', [$name, $id]);
            if ($clash !== null) {
                $errors[] = 'The zone ' . $name . ' already exists.';
            }
        }
        if (strlen($title) > 190 || strlen($titleZh) > 190) {
            $errors[] = 'The title is too long.';
        }
        if ($cfZoneId !== '' && !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $cfZoneId)) {
            $errors[] = 'The Cloudflare zone id does not look like a zone id (32 hexadecimal characters). '
                . 'Copy it from the DNS page or from the Cloudflare dashboard.';
        }
        if ($maxPerEmail < 0 || $maxPerEmail > 1000) {
            $errors[] = 'The per-mailbox limit must be between 0 and 1000 (0 = use the global limit).';
        }

        if ($errors === []) {
            $fields = [
                'name' => $name, 'title' => $title === '' ? null : $title,
                'title_zh' => $titleZh === '' ? null : $titleZh,
                'description' => $description === '' ? null : $description,
                'description_zh' => $descriptionZh === '' ? null : $descriptionZh,
                'cf_zone_id' => $cfZoneId === '' ? null : $cfZoneId,
                'is_open' => isset($_POST['is_open']) ? 1 : 0,
                'allow_subdomains' => isset($_POST['allow_subdomains']) ? 1 : 0,
                'max_domains_per_email' => $maxPerEmail,
                'sort_order' => $sortOrder,
            ];
            foreach ($zoneOptions as $column => $available) {
                // A marker distinguishes an unchecked control from one this form never offered.
                if (!isset($_POST['offered_' . $column]) && !isset($_POST[$column])) {
                    continue;
                }
                if (!$available) {
                    $errors[] = 'The requested optional setting is unavailable. Reload the zone editor.';
                    break;
                }
                $fields[$column] = isset($_POST[$column]) ? 1 : 0;
            }
            $params = array_values($fields);
            // Only source-defined identifiers from the allowlist above enter these SQL fragments.
            $columns = array_keys($fields);
            $existing = $id > 0 ? db_one('SELECT * FROM zones WHERE id = ?', [$id]) : null;
            if ($id > 0 && $existing === null) {
                $errors[] = 'That zone does not exist.';
            }
            $oldName  = $existing === null ? '' : (string)$existing['name'];
            $renamed  = $id > 0 && $oldName !== '' && strcasecmp($oldName, $name) !== 0;

            // A rename must not collide with names that already exist in the target suffix.
            if ($renamed) {
                $clash = (int)db_value(
                    "SELECT COUNT(*) FROM domains d WHERE d.zone = ? AND EXISTS (
                        SELECT 1 FROM domains x WHERE x.name = CONCAT(d.label, '.', ?))",
                    [$oldName, $name],
                    0
                );
                if ($clash > 0) {
                    $errors[] = $clash . ' name(s) of ' . $oldName . ' would collide with existing names in '
                        . $name . '; the zone was not renamed.';
                }
            }

            if ($errors === []) {
                $pdo = db();
                $savedId = $id;
                $pdo->beginTransaction();
                try {
                    if ($id > 0) {
                        db_query(
                            'UPDATE zones SET ' . implode(' = ?, ', $columns)
                                . ' = ?, updated_at = NOW() WHERE id = ?',
                            array_merge($params, [$id])
                        );
                        if ($renamed) {
                            // Move the names of the zone with it, name column included.
                            db_query(
                                "UPDATE domains SET zone = ?, name = CONCAT(label, '.', ?) WHERE zone = ?",
                                [$name, $name, $oldName]
                            );
                        }
                    } else {
                        db_query(
                            'INSERT INTO zones (' . implode(', ', $columns) . ', created_at, updated_at)'
                                . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ', NOW(), NOW())',
                            $params
                        );
                        $savedId = (int)$pdo->lastInsertId();
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $errors[] = 'The zone could not be saved because of a server error.';
                }
            }

            if ($errors === []) {
                if ($id > 0) {
                    log_action(
                        'zone_updated',
                        'zone',
                        $id,
                        'Zone ' . $oldName . ' -> ' . $name . ($renamed ? ' (names moved)' : '')
                    );
                    flash('Zone ' . $name . ' saved.' . ($renamed ? ' The names of the zone were renamed too.' : ''), 'ok');
                } else {
                    log_action('zone_added', 'zone', $savedId, 'Zone ' . $name);
                    flash('Zone ' . $name . ' created.', 'ok');
                }
                zone_refresh();
                redirect('zones.php');
            }
        }
    }

    if ($action === 'delete') {
        $id   = (int)($_POST['id'] ?? 0);
        $zone = $id > 0 ? db_one('SELECT * FROM zones WHERE id = ?', [$id]) : null;

        if (!isset($_POST['confirm_remove'])) {
            $errors[] = 'Confirm the zone removal before continuing.';
        } elseif ($zone === null) {
            $errors[] = 'That zone does not exist.';
        } else {
            $used = (int)db_value('SELECT COUNT(*) FROM domains WHERE zone = ?', [(string)$zone['name']], 0);
            if ($used > 0) {
                $errors[] = 'The zone ' . (string)$zone['name'] . ' still has ' . $used
                    . ' domain record(s); it cannot be removed while names are registered in it.';
            } else {
                db_query('DELETE FROM zones WHERE id = ?', [$id]);
                log_action('zone_deleted', 'zone', $id, 'Zone ' . (string)$zone['name']);
                zone_refresh();
                flash('Zone ' . (string)$zone['name'] . ' removed.', 'ok');
                redirect('zones.php');
            }
        }
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$edit   = $editId > 0 ? db_one('SELECT * FROM zones WHERE id = ?', [$editId]) : null;

// A rejected form: keep the typed values so the operator does not have to enter them again.
if ($errors !== [] && (string)($_POST['action'] ?? '') === 'save') {
    $edit = [
        'id'                    => (int)($_POST['id'] ?? 0),
        'name'                  => strtolower(trim((string)($_POST['name'] ?? ''))),
        'title'                 => trim((string)($_POST['title'] ?? '')),
        'title_zh'              => trim((string)($_POST['title_zh'] ?? '')),
        'description'           => trim((string)($_POST['description'] ?? '')),
        'description_zh'        => trim((string)($_POST['description_zh'] ?? '')),
        'cf_zone_id'            => trim((string)($_POST['cf_zone_id'] ?? '')),
        'third_party'           => isset($_POST['third_party']) ? 1 : 0,
        'dns_frozen'            => isset($_POST['dns_frozen']) ? 1 : 0,
        'is_open'               => isset($_POST['is_open']) ? 1 : 0,
        'allow_subdomains'      => isset($_POST['allow_subdomains']) ? 1 : 0,
        'max_domains_per_email' => (int)($_POST['max_domains_per_email'] ?? 0),
        'sort_order'            => (int)($_POST['sort_order'] ?? 0),
    ];
}
$isNewZone = $edit === null || (int)($edit['id'] ?? 0) === 0;

$counts = [];
foreach (db_all("SELECT zone, status, COUNT(*) AS n FROM domains GROUP BY zone, status") as $row) {
    $counts[(string)$row['zone']][(string)$row['status']] = (int)$row['n'];
}

page_header('Zones');
?>
<p class="adw-intro">Manage the suffixes offered on the registration form. This list does not create or publish a DNS zone.</p>
<?= error_list($errors) ?>
<nav class="adw-anchor-nav" aria-label="<?= h(is_zh() ? '后缀管理' : 'Zone tools') ?>">
  <a href="#zone-directory">Zone directory</a>
  <a href="#zone-editor"><?= h($isNewZone ? admin_zh_text('Add a zone') : admin_zh_text('Zone editor')) ?></a>
  <a href="export.php">Export records</a>
</nav>
<section class="adw-panel" aria-labelledby="zone-directory">
<div class="adw-heading"><h2 id="zone-directory">Zone directory</h2><span class="adw-note"><span>Total</span>: <?= number_format(count($zones)) ?></span></div>
<?php if (!$zones): ?><div class="adw-empty">No registry zones are configured.</div>
<?php else: ?>
<table class="adw-table">
  <thead><tr><th scope="col">Suffix</th><th scope="col">Requests</th><th scope="col">Sub-names</th><th scope="col">Mailbox limit</th><th scope="col">Order</th>
      <th scope="col">Domains</th><th scope="col">Actions</th></tr></thead><tbody>
  <?php foreach ($zones as $zone): ?>
  <?php
  $zoneName = (string)$zone['name'];
  $byStatus = $counts[$zoneName] ?? [];
  $total    = array_sum($byStatus);
  ?>
  <tr>
    <td data-label="<?= adw_column('Suffix') ?>"><div><a href="zones.php?edit=<?= (int)$zone['id'] ?>#zone-editor"><code><?= h($zoneName) ?></code></a>
      <span class="adw-secondary">#<?= (int)$zone['id'] ?><?= trim((string)($zone['title'] ?? '')) !== '' ? ' · ' . h((string)$zone['title']) : '' ?></span>
      <?php if (!empty($zone['third_party'])): ?><span class="adw-status">DNSHE third-party suffix</span><?php endif; ?></div></td>
    <td data-label="<?= adw_column('Requests') ?>"><?= adw_status_badge((int)$zone['is_open'] === 1 ? 'accepting' : 'closed') ?></td>
    <td data-label="<?= adw_column('Sub-names') ?>"><?= h(admin_zh_text((int)$zone['allow_subdomains'] === 1 ? 'Yes' : 'No')) ?></td>
    <td data-label="<?= adw_column('Mailbox limit') ?>"><?= (int)$zone['max_domains_per_email'] === 0
        ? h(admin_zh_text('Global')) . ' (' . (int)setting('max_domains_per_email', '5') . ')' : (int)$zone['max_domains_per_email'] ?></td>
    <td data-label="<?= adw_column('Order') ?>"><?= (int)$zone['sort_order'] ?></td>
    <td data-label="<?= adw_column('Domains') ?>"><span><?= number_format($total) ?></span></td>
    <td data-label="<?= adw_column('Actions') ?>"><div class="adw-zone-actions">
      <a href="zones.php?edit=<?= (int)$zone['id'] ?>#zone-editor">Edit</a>
      <?php if ($total === 0): ?>
      <details class="adw-row-tools"><summary>Remove</summary>
        <form method="post" action="zones.php">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$zone['id'] ?>">
          <label class="adw-check"><input type="checkbox" name="confirm_remove" value="1" required>
            <span><?= h((is_zh() ? '确认删除：' : 'Confirm removal: ') . $zoneName) ?></span></label>
          <button type="submit">Remove empty zone</button>
        </form></details><?php endif; ?></div>
    </td>
  </tr>
  <?php endforeach; ?>
</tbody></table><?php endif; ?></section>
<section class="adw-panel adw-settings" aria-labelledby="zone-editor">
<div class="adw-heading"><h2 id="zone-editor"><?= h($isNewZone ? admin_zh_text('Add a zone') : admin_zh_text('Zone editor') . ': ' . (string)$edit['name']) ?></h2></div>
<p class="adw-note">Host the zone at your DNS provider before publishing records. Name-server delegation also requires a supported public suffix.</p>
<form method="post" action="zones.php#zone-editor">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= $isNewZone ? 0 : (int)$edit['id'] ?>">

  <label for="name">Zone name *</label>
  <input type="text" id="name" name="name" maxlength="190" required
         value="<?= h((string)($edit['name'] ?? '')) ?>" placeholder="freedns.my">
  <p class="hint">Lower case, no wildcard, no leading dot.</p>

  <label for="title">Title (optional)</label>
  <input type="text" id="title" name="title" maxlength="190" value="<?= h((string)($edit['title'] ?? '')) ?>">
  <p class="hint">Shown next to the zone on the request form, for example "Asia community names".</p>

  <label for="title_zh">中文标题（可选）</label>
  <input type="text" id="title_zh" name="title_zh" maxlength="190" value="<?= h((string)($edit['title_zh'] ?? '')) ?>">
  <p class="hint">中文页面 (/zh/) 上显示的后缀标题，留空则使用上面的英文标题。</p>

  <label for="description">Description (optional, plain text)</label>
  <textarea id="description" name="description" rows="4"><?= h((string)($edit['description'] ?? '')) ?></textarea>

  <label for="description_zh">中文说明（可选，纯文本）</label>
  <textarea id="description_zh" name="description_zh" rows="4"><?= h((string)($edit['description_zh'] ?? '')) ?></textarea>

  <label for="cf_zone_id">Cloudflare zone id (optional)</label>
  <input type="text" id="cf_zone_id" name="cf_zone_id" maxlength="64"
         value="<?= h((string)($edit['cf_zone_id'] ?? '')) ?>" placeholder="for example 1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d">
  <p class="hint">
    Fill this in to let the registry publish approved names of this suffix in Cloudflare automatically
    (see the <a href="dns.php">DNS</a> page). Leave it empty to keep publishing by hand through the
    export.
  </p>

  <?php if ($zoneOptions['third_party']): ?>
  <input type="hidden" name="offered_third_party" value="1">
  <p>
    <input type="checkbox" id="third_party" name="third_party" value="1"
        <?= !empty($edit['third_party']) ? 'checked' : '' ?>>
    <label class="inline" for="third_party">DNSHE third-party suffix (hosted on DNSHE only; not owned by DNSHE or FreeDns)</label>
  </p>
  <?php else: ?><p class="adw-note">DNSHE third-party tagging is unavailable on this schema.</p><?php endif; ?>
  <?php if ($zoneOptions['dns_frozen']): ?>
  <input type="hidden" name="offered_dns_frozen" value="1">
  <p>
    <input type="checkbox" id="dns_frozen" name="dns_frozen" value="1"
        <?= !empty($edit['dns_frozen']) ? 'checked' : '' ?>>
    <label class="inline" for="dns_frozen">Freeze DNS records for holders (view-only; admins can still edit)</label>
  </p>
  <?php else: ?><p class="adw-note">DNS freeze is unavailable on this schema.</p><?php endif; ?>
  <p>
    <input type="checkbox" id="is_open" name="is_open" value="1"
        <?= $edit === null || (int)$edit['is_open'] === 1 ? 'checked' : '' ?>>
    <label class="inline" for="is_open">Accept new requests in this zone</label>
  </p>
  <p>
    <input type="checkbox" id="allow_subdomains" name="allow_subdomains" value="1"
        <?= $edit === null || (int)$edit['allow_subdomains'] === 1 ? 'checked' : '' ?>>
    <label class="inline" for="allow_subdomains">Let registrants add sub-names (www.name.zone)</label>
  </p>

  <label for="max_domains_per_email">Per-mailbox limit (0 = use the global limit)</label>
  <input type="number" id="max_domains_per_email" name="max_domains_per_email" min="0" max="1000" step="1"
         value="<?= (int)($edit['max_domains_per_email'] ?? 0) ?>">

  <label for="sort_order">Sort order (lower comes first on the request form)</label>
  <input type="text" id="sort_order" inputmode="numeric" name="sort_order" maxlength="6" value="<?= (int)($edit['sort_order'] ?? 0) ?>">

  <p><input type="submit" value="<?= $isNewZone ? 'Create zone' : 'Save zone' ?>">
  <?php if (!$isNewZone): ?> <a href="zones.php">cancel</a><?php endif; ?></p>
</form></section>
<?php
page_footer();
