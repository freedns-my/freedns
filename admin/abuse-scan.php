<?php
declare(strict_types=1);

/**
 * freedns.my - back office: what the abuse scanner found, and the knobs that drive it.
 *
 * Three things live here: the scan results (filterable by verdict and by the category that matched), a
 * bulk action so twenty suspects can be suspended in one click, and the keyword lists themselves - the
 * operator should not have to hand-edit JSON to add a word.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Abuse scan');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$verdictFilter = strtolower(trim((string)($_GET['verdict'] ?? '')));
$catFilter     = strtolower(trim((string)($_GET['cat'] ?? '')));
$categories    = abuse_scan_categories();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    /* ---- settings ---- */
    if ($action === 'settings') {
        set_setting('abuse_autoban', isset($_POST['abuse_autoban']) ? '1' : '0');
        set_setting('abuse_autoban_score', (string)max(1, min(99, (int)($_POST['abuse_autoban_score'] ?? 5))));
        set_setting('abuse_scan_threshold', (string)max(1, min(50, (int)($_POST['abuse_scan_threshold'] ?? 2))));
        log_action('abuse_settings', 'settings', null, 'updated from the abuse scan page');
        flash($L('Saved.', '已保存。'), 'ok');
        redirect('abuse-scan.php');
    }

    /* ---- keyword lists ---- */
    if ($action === 'words') {
        $in  = (string)($_POST['words'] ?? '');
        $new = [];
        foreach (preg_split('/[\r\n]+/', $in) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$cat, $rest] = explode(':', $line, 2);
            $cat = preg_replace('/[^a-z_]/', '', strtolower(trim($cat)));
            if ($cat === '') {
                continue;
            }
            $words = [];
            foreach (explode(',', $rest) as $w) {
                $w = trim($w);
                if ($w !== '') {
                    $words[] = $w;
                }
            }
            if ($words !== []) {
                $new[$cat] = array_values(array_unique($words));
            }
        }
        if ($new === []) {
            $errors[] = $L('Nothing was saved: use one line per category, "name: word, word, word".',
                '没有保存：每行一个分类，格式「name: 词, 词, 词」。');
        } else {
            set_setting('abuse_scan_words', json_encode($new, JSON_UNESCAPED_UNICODE));
            log_action('abuse_words', 'settings', null, count($new) . ' categories');
            flash($L('Keyword lists saved.', '关键词表已保存。'), 'ok');
            redirect('abuse-scan.php');
        }
    }

    /* ---- bulk / single decisions ---- */
    if (in_array($action, ['suspend', 'ignore', 'whitelist', 'bulk_suspend'], true)) {
        $ids = [];
        foreach ((array)($_POST['ids'] ?? []) as $one) {
            $ids[] = (int)$one;
        }
        if ((int)($_POST['domain_id'] ?? 0) > 0) {
            $ids[] = (int)$_POST['domain_id'];
        }
        $ids = array_values(array_unique(array_filter($ids, static fn($v) => $v > 0)));
        if ($ids === []) {
            $errors[] = $L('Nothing selected.', '没有选中任何项。');
        } else {
            $done = 0;
            foreach ($ids as $id) {
                $row = db_one('SELECT id, name, status FROM domains WHERE id = ?', [$id]);
                if ($row === null) {
                    continue;
                }
                $handled = $action === 'whitelist' ? 'whitelisted' : ($action === 'ignore' ? 'ignored' : 'suspended');
                if ($handled === 'suspended') {
                    if (function_exists('suspend_domain_clear_records')) {
                        suspend_domain_clear_records($id, 'abuse scan: suspended by ' . (string)$admin['username'],
                            (string)$admin['username']);
                    }
                    db_query("UPDATE domains SET status = 'suspended', admin_note = ?, updated_at = NOW() WHERE id = ? AND status = 'active'",
                        ['abuse scan: suspended by ' . (string)$admin['username'], $id]);
                }
                db_query('UPDATE abuse_scan SET handled = ?, handled_at = NOW(), handled_by = ? WHERE domain_id = ?',
                    [$handled, (string)$admin['username'], $id]);
                log_action('abuse_' . $handled, 'domain', $id, (string)$row['name'] . ' by ' . (string)$admin['username']);
                if ($handled === 'suspended' && function_exists('spamlist_on_domain_suspended')) {
                    spamlist_on_domain_suspended(
                        $id,
                        'abuse scan: suspended by ' . (string)$admin['username'],
                        'admin:' . (string)$admin['username']
                    );
                }
                $done++;
            }
            flash($L($done . ' name(s) handled as ' . $action . '.', '已处理 ' . $done . ' 个：' . $action . '。'), 'ok');
            redirect('abuse-scan.php');
        }
    }

    if ($action === 'rescan') {
        $limit = max(1, min(50, (int)($_POST['limit'] ?? 10)));
        $r = abuse_scan_batch($limit, 0);
        flash($L('Scanned ' . (int)$r['checked'] . ', suspects ' . (int)$r['suspect'] . ', errors ' . (int)$r['error'] . '.',
            '扫描 ' . (int)$r['checked'] . ' 个，可疑 ' . (int)$r['suspect'] . '，失败 ' . (int)$r['error'] . '。'), 'ok');
        redirect('abuse-scan.php');
    }
}

/* ---- list ---- */
$where  = [];
$params = [];
if (in_array($verdictFilter, ['clean', 'suspect', 'error'], true)) {
    $where[]  = 's.verdict = ?';
    $params[] = $verdictFilter;
} elseif ($verdictFilter === 'open') {
    $where[] = "s.verdict = 'suspect' AND s.handled = 'no'";
}
if ($catFilter !== '' && isset($categories[$catFilter])) {
    $where[]  = 's.reasons LIKE ?';
    $params[] = $catFilter . ':%';
}
$sql = 'SELECT s.*, d.status AS domain_status FROM abuse_scan s LEFT JOIN domains d ON d.id = s.domain_id';
if ($where !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY (s.verdict = 'suspect' AND s.handled = 'no') DESC, s.score DESC, s.id DESC LIMIT 300";

$rows   = db_all($sql, $params);
$counts = ['clean' => 0, 'suspect' => 0, 'error' => 0];
foreach (db_all('SELECT verdict, COUNT(*) AS n FROM abuse_scan GROUP BY verdict') as $c) {
    $counts[(string)$c['verdict']] = (int)$c['n'];
}
$open = (int)db_value("SELECT COUNT(*) FROM abuse_scan WHERE verdict = 'suspect' AND handled = 'no'", [], 0);

page_header($L('Abuse scan', '违规扫描'));
?>
<h1><?= h($L('Abuse scan', '违规扫描')) ?></h1>

<p class="small">
  <?= h($L(
      'Each live name is fetched (homepage plus up to three pages it advertises) and scored against the keyword '
      . 'lists. A hit is recorded; automatic suspension only happens when it is switched on below, and a name '
      . 'without a working site is never suspended.',
      '每个生效域名都会被抓取（首页 ＋ 它自己列出的最多 3 个子页）并按关键词打分。命中只记录；只有打开下面的'
      . '自动封禁才会自动处理，而且没有正常网站（抓取失败）的域名永远不会被封。'
  )) ?>
</p>

<?= error_list($errors) ?>

<h2><?= h($L('Settings', '设置')) ?></h2>
<form method="post" action="<?= h(url('admin/abuse-scan.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="settings">
  <p>
    <input type="checkbox" id="abuse_autoban" name="abuse_autoban" value="1"<?= setting_bool('abuse_autoban', false) ? ' checked' : '' ?>>
    <label class="inline" for="abuse_autoban"><?= h($L('Suspend automatically at score', '分数达到以下值时自动封禁')) ?></label>
    <input type="text" name="abuse_autoban_score" maxlength="2" style="width:3em"
           value="<?= h((string)setting('abuse_autoban_score', '5')) ?>">
    &middot; <?= h($L('mark "suspect" at score', '“可疑”阈值')) ?>
    <input type="text" name="abuse_scan_threshold" maxlength="2" style="width:3em"
           value="<?= h((string)abuse_scan_threshold()) ?>">
  </p>
  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<form method="post" action="<?= h(url('admin/abuse-scan.php')) ?>" style="margin:1em 0">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="rescan">
  <label for="limit"><?= h($L('Scan the next', '再扫描')) ?></label>
  <input type="text" id="limit" name="limit" value="10" maxlength="2" style="width:3em">
  <?= h($L('names now', '个域名')) ?>
  <input type="submit" value="<?= h($L('Run', '开始')) ?>">
</form>

<h2><?= h($L('Keyword lists', '关键词表')) ?></h2>
<p class="small"><?= h($L(
    'One line per category: "name: word, word, word". Matching is case-insensitive; each category that hits '
    . 'adds one point.',
    '每行一个分类：「name: 词, 词, 词」。不区分大小写；命中一个分类加 1 分。'
)) ?></p>
<form method="post" action="<?= h(url('admin/abuse-scan.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="words">
  <p>
    <textarea name="words" rows="12" style="width:100%"><?php
      $lines = [];
      foreach ($categories as $cat => $words) {
          $lines[] = $cat . ': ' . implode(', ', $words);
      }
      echo h(implode("\n", $lines));
    ?></textarea>
  </p>
  <p><input type="submit" value="<?= h($L('Save keyword lists', '保存关键词表')) ?>"></p>
</form>

<h2><?= h($L('Results', '扫描结果')) ?></h2>
<div class="msg info">
  <?= h($L('clean ' . (int)$counts['clean'] . ' · suspect ' . (int)$counts['suspect'] . ' · error ' . (int)$counts['error'] . ' · open ' . $open,
      '正常 ' . (int)$counts['clean'] . ' · 可疑 ' . (int)$counts['suspect'] . ' · 失败 ' . (int)$counts['error'] . ' · 待处理 ' . $open)) ?>
</div>

<p class="small">
  <?= h($L('Filter:', '筛选：')) ?>
  <a href="<?= h(url('admin/abuse-scan.php')) ?>"><?= h($L('all', '全部')) ?></a>
  &middot; <a href="<?= h(url('admin/abuse-scan.php?verdict=open')) ?>"><?= h($L('open suspects', '待处理可疑')) ?></a>
  &middot; <a href="<?= h(url('admin/abuse-scan.php?verdict=suspect')) ?>"><?= h($L('all suspects', '全部可疑')) ?></a>
  &middot; <a href="<?= h(url('admin/abuse-scan.php?verdict=clean')) ?>">clean</a>
  &middot; <a href="<?= h(url('admin/abuse-scan.php?verdict=error')) ?>">error</a>
  <br><?= h($L('By category:', '按分类：')) ?>
  <?php foreach ($categories as $cat => $w): ?>
    &middot; <a href="<?= h(url('admin/abuse-scan.php?cat=' . urlencode($cat))) ?>"><code><?= h($cat) ?></code></a>
  <?php endforeach; ?>
</p>

<?php if ($rows === []): ?>
<p class="small"><?= h($L('Nothing matches.', '没有匹配的记录。')) ?></p>
<?php else: ?>
<form method="post" action="<?= h(url('admin/abuse-scan.php')) ?>" id="scanbulk">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="bulk_suspend">
  <table>
    <tr>
      <th style="width:2em"><input type="checkbox" onclick="var b=this;document.querySelectorAll('#scanbulk input[name=&quot;ids[]&quot;]').forEach(function(c){c.checked=b.checked;});"></th>
      <th><?= h($L('Name', '域名')) ?></th>
      <th><?= h($L('Verdict', '结论')) ?></th>
      <th><?= h($L('Score', '分数')) ?></th>
      <th><?= h($L('Reasons', '命中')) ?></th>
      <th><?= h($L('Handled', '处理')) ?></th>
      <th><?= h($L('Checked', '时间')) ?></th>
      <th class="actions"></th>
    </tr>
    <?php foreach ($rows as $r): ?>
    <tr>
      <td><input type="checkbox" name="ids[]" value="<?= (int)$r['domain_id'] ?>"></td>
      <td><code><?= h((string)$r['domain_name']) ?></code></td>
      <td><?= (string)$r['verdict'] === 'suspect'
          ? '<span class="err">' . h($L('suspect', '可疑')) . '</span>' : h((string)$r['verdict']) ?></td>
      <td><?= (int)$r['score'] ?></td>
      <td class="small"><?= h((string)($r['reasons'] ?? '')) ?></td>
      <td class="small"><?= h((string)$r['handled']) ?><?= $r['handled_by'] !== null ? ' · ' . h((string)$r['handled_by']) : '' ?></td>
      <td class="small"><?= h((string)$r['checked_at']) ?></td>
      <td class="actions">
        <?php if ((string)$r['domain_status'] === 'active'): ?>
        <form class="inline" method="post" action="<?= h(url('admin/abuse-scan.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="domain_id" value="<?= (int)$r['domain_id'] ?>">
          <input type="hidden" name="action" value="suspend">
          <input type="submit" value="<?= h($L('suspend', '封禁')) ?>">
        </form>
        <?php endif; ?>
        <form class="inline" method="post" action="<?= h(url('admin/abuse-scan.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="domain_id" value="<?= (int)$r['domain_id'] ?>">
          <input type="hidden" name="action" value="ignore">
          <input type="submit" value="<?= h($L('ignore', '忽略')) ?>">
        </form>
        <form class="inline" method="post" action="<?= h(url('admin/abuse-scan.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="domain_id" value="<?= (int)$r['domain_id'] ?>">
          <input type="hidden" name="action" value="whitelist">
          <input type="submit" value="<?= h($L('whitelist', '加白')) ?>">
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p><input type="submit" value="<?= h($L('Suspend the selected', '封禁选中的')) ?>"
            onclick="return confirm(<?= h(json_encode($L('Suspend every selected name?', '确定封禁选中的所有域名吗？'), JSON_UNESCAPED_UNICODE)) ?>);"></p>
</form>
<?php endif; ?>
<?php
page_footer();
