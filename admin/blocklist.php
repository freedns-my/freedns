<?php
declare(strict_types=1);

/**
 * freedns.my - back office: the blocklist.
 *
 * Two lists side by side. An e-mail address here may still register (the attempt is recorded) but the
 * console answers 403; an IP here gets a 403 on the public site. The back office itself is never blocked.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Blocklist');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$ready  = blocklist_ready();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'add') {
        $kind  = strtolower(trim((string)($_POST['kind'] ?? 'email')));
        $value = trim((string)($_POST['value'] ?? ''));
        $note  = trim((string)($_POST['note'] ?? ''));

        if (!in_array($kind, blocklist_kinds(), true)) {
            $errors[] = $L('Unknown list kind.', '未知的名单类型。');
        } elseif ($kind === 'email' && !valid_email_addr($value)) {
            $errors[] = $L('That is not a valid e-mail address.', '邮箱格式不正确。');
        } elseif ($kind === 'ip' && filter_var($value, FILTER_VALIDATE_IP) === false) {
            $errors[] = $L('That is not a valid IP address.', 'IP 格式不正确。');
        } elseif ($kind === 'country' && !blocklist_valid_country($value)) {
            $errors[] = $L('That is not a valid two-letter country code.', '国家/地区代码应为两位字母。');
        } elseif ($kind === 'country' && !blocklist_country_ready()) {
            $errors[] = $L('Import upgrade-blocklist-maintenance.sql first.', '请先导入 upgrade-blocklist-maintenance.sql。');
        } elseif (!$ready) {
            $errors[] = $L('Import upgrade-blocklist.sql first.', '请先导入 upgrade-blocklist.sql。');
        } else {
            if ($kind === 'country') {
                $value = blocklist_norm_country($value);
            }
            $norm = blocklist_norm_value($kind, $value);
            try {
                db_query(
                    'INSERT INTO blocklist (kind, value, value_norm, note, active, hits, created_by, created_at)
                     VALUES (?, ?, ?, ?, 1, 0, ?, NOW())
                     ON DUPLICATE KEY UPDATE active = 1, note = VALUES(note)',
                    [$kind, $value, $norm, $note === '' ? null : mb_substr($note, 0, 180), (string)$admin['username']]
                );
                log_action('blocklist_add', 'settings', null, $kind . ' ' . $value);
                flash($L('Added.', '已加入。'), 'ok');
                redirect('blocklist.php');
            } catch (Throwable $e) {
                $errors[] = $L('Could not add it.', '加入失败。');
            }
        }
    }

    if ($action === 'toggle' || $action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0 && $ready) {
            if ($action === 'delete') {
                db_query('DELETE FROM blocklist WHERE id = ?', [$id]);
                db_query('DELETE FROM blocklist_events WHERE block_id = ?', [$id]);
                log_action('blocklist_delete', 'settings', null, 'id ' . $id);
            } else {
                db_query('UPDATE blocklist SET active = 1 - active WHERE id = ?', [$id]);
                log_action('blocklist_toggle', 'settings', null, 'id ' . $id);
            }
            flash($L('Done.', '已处理。'), 'ok');
            redirect('blocklist.php');
        }
    }
}

$rows = $ready
    ? db_all('SELECT * FROM blocklist ORDER BY active DESC, kind ASC, id DESC LIMIT 500')
    : [];
$events = $ready
    ? db_all('SELECT * FROM blocklist_events ORDER BY id DESC LIMIT 60')
    : [];

page_header($L('Blocklist', '拉黑名单'));
?>
<h1><?= h($L('Blocklist', '拉黑名单')) ?></h1>

<p class="small">
  <?= h($L(
      'E-mail addresses here can still register, but the console answers 403 with "not in our service area" '
      . 'and the attempt is recorded below. IP addresses here get a 403 on the public site; the back office '
      . 'stays reachable. Country entries use the two-letter code reported by Cloudflare and answer 403 on '
      . 'both the public site and the console.',
      '这里的邮箱仍然可以注册，但登录控制台会看到 403「并不在我们的服务范围」，并且这次注册会记录在下面。'
      . '这里的 IP 打开主站会看到 403；后台不受影响。国家/地区条目使用 Cloudflare 上报的两位代码，'
      . '主站和控制台都会返回 403。'
  )) ?>
</p>

<?= error_list($errors) ?>

<?php if (!$ready): ?>
<div class="msg error"><?= h($L('Import upgrade-blocklist.sql first.', '请先导入 upgrade-blocklist.sql。')) ?></div>
<?php else: ?>

<h2><?= h($L('Add', '添加')) ?></h2>
<form method="post" action="<?= h(url('admin/blocklist.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <p>
    <label for="kind"><?= h($L('Kind', '类型')) ?></label>
    <select id="kind" name="kind">
      <option value="email"><?= h($L('e-mail (console 403)', '邮箱（登录控制台 403）')) ?></option>
      <option value="ip"><?= h($L('IP (site 403)', 'IP（打开主站 403）')) ?></option>
      <option value="country"><?= h($L('Country code (site + console 403)', '国家/地区代码（主站与控制台 403）')) ?></option>
    </select>
    <label for="value"><?= h($L('Value', '值')) ?></label>
    <input type="text" id="value" name="value" maxlength="190" placeholder="user@example.com / 203.0.113.7 / US">
    <label for="note"><?= h($L('Note', '备注')) ?></label>
    <input type="text" id="note" name="note" maxlength="180">
  </p>
  <p><input type="submit" value="<?= h($L('Add', '添加')) ?>"></p>
</form>

<h2><?= h($L('Current entries', '当前名单')) ?></h2>
<?php if ($rows === []): ?>
<p class="small"><?= h($L('Empty.', '空。')) ?></p>
<?php else: ?>
<table>
  <tr><th>#</th><th><?= h($L('Kind', '类型')) ?></th><th><?= h($L('Value', '值')) ?></th>
      <th><?= h($L('Note', '备注')) ?></th><th><?= h($L('Hits', '命中')) ?></th>
      <th><?= h($L('Last hit', '最近')) ?></th><th><?= h($L('State', '状态')) ?></th><th class="actions"></th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><?= (int)$r['id'] ?></td>
    <td><?= h(blocklist_kind_label((string)$r['kind'])) ?></td>
    <td><code><?= h((string)$r['value']) ?></code></td>
    <td class="small"><?= h((string)($r['note'] ?? '')) ?></td>
    <td><?= (int)$r['hits'] ?></td>
    <td class="small"><?= h((string)($r['last_hit_at'] ?? '-')) ?></td>
    <td><?= (int)$r['active'] === 1 ? '<span class="ok">' . h($L('active', '生效')) . '</span>'
        : '<span class="small">' . h($L('off', '停用')) . '</span>' ?></td>
    <td class="actions">
      <form class="inline" method="post" action="<?= h(url('admin/blocklist.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="action" value="toggle">
        <input type="submit" value="<?= h((int)$r['active'] === 1 ? $L('disable', '停用') : $L('enable', '启用')) ?>">
      </form>
      <form class="inline" method="post" action="<?= h(url('admin/blocklist.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="action" value="delete">
        <input type="submit" value="<?= h($L('remove', '删除')) ?>">
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h($L('Recent hits', '最近的命中记录')) ?></h2>
<?php if ($events === []): ?>
<p class="small"><?= h($L('Nothing yet.', '暂无。')) ?></p>
<?php else: ?>
<table>
  <tr><th><?= h($L('When', '时间')) ?></th><th><?= h($L('Kind', '类型')) ?></th><th><?= h($L('Value', '值')) ?></th>
      <th><?= h($L('Event', '事件')) ?></th><th><?= h($L('Detail', '详情')) ?></th><th><?= h($L('IP', 'IP')) ?></th></tr>
  <?php foreach ($events as $e): ?>
  <tr>
    <td class="small"><?= h((string)$e['created_at']) ?></td>
    <td><?= h(blocklist_kind_label((string)$e['kind'])) ?></td>
    <td><code><?= h((string)$e['value']) ?></code></td>
    <td><?= h((string)$e['event']) ?></td>
    <td class="small"><?= h((string)($e['detail'] ?? '')) ?></td>
    <td class="small"><?= h((string)($e['ip'] ?? '')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<?php endif; ?>
<?php
page_footer();
