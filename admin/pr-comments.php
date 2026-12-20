<?php
declare(strict_types=1);

/**
 * freedns.my - back office: comments written on FreeDNS for mirrored GitHub pull requests.
 *
 * Comments on /prs.php appear immediately (signed-in holders only). This page is where the operator
 * can hide, restore or permanently delete one, see the sync state and trigger a GitHub refresh.
 * Comments are only ever stored locally; nothing here writes to GitHub.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

require_admin();
require_owner('PR comments');
$admin = current_admin();
$who   = is_array($admin) ? (string)($admin['username'] ?? 'admin') : 'admin';
$zh    = function_exists('is_zh') && is_zh();
$GLOBALS['FD_EXTRA_CSS'][] = 'assets/prs.css';

$tablesOk = pr_tables_ready();
if (!$tablesOk) {
    page_header($zh ? 'PR 评论' : 'PR comments');
    echo '<h1>' . h($zh ? 'PR 评论' : 'PR comments') . '</h1><hr>';
    echo '<div class="msg error">' . h($zh
        ? 'PR 数据表还没建：请先导入 upgrade-prs.sql。'
        : 'The PR tables are missing: import upgrade-prs.sql first.') . '</div>';
    page_footer();
    exit;
}

$backUrl = static function (array $params = []) : string {
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return url('admin/pr-comments.php' . ($params === [] ? '' : '?' . http_build_query($params)));
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = strtolower(trim((string)($_POST['action'] ?? '')));
    $id = (int)($_POST['id'] ?? 0);
    $returnStatus = (string)($_POST['return_status'] ?? 'all');
    $returnPr = (int)($_POST['return_pr'] ?? 0);
    $returnPage = max(1, (int)($_POST['return_page'] ?? 1));
    $returnQ = trim((string)($_POST['return_q'] ?? ''));

    if (in_array($action, ['hide', 'restore', 'delete'], true)) {
        $res = pr_comment_moderate($id, $action, $who);
        flash(!empty($res['ok'])
            ? ($zh ? '评论 #' . $id . ' 已处理。' : 'Comment #' . $id . ' updated.')
            : (string)($res['error'] ?? ($zh ? '操作失败。' : 'The action failed.')),
            !empty($res['ok']) ? 'ok' : 'error');
        redirect($backUrl(['status' => $returnStatus, 'pr' => $returnPr, 'q' => $returnQ, 'page' => $returnPage]));
    }
    if ($action === 'sync') {
        $list = pr_sync_list(true);
        $detail = pr_sync_details_batch(2, true);
        $parts = [];
        if (!empty($list['ok'])) {
            $parts[] = $zh ? '列表刷新了 ' . (int)($list['count'] ?? 0) . ' 个 PR' : 'refreshed ' . (int)($list['count'] ?? 0) . ' PR(s)';
        } else {
            $parts[] = $zh ? '列表刷新失败：' . (string)($list['error'] ?? '') : 'list failed: ' . (string)($list['error'] ?? '');
        }
        if (!empty($detail['attempted'])) {
            $parts[] = $zh ? '详情刷新 ' . (int)$detail['refreshed'] . '/' . (int)$detail['attempted'] : 'details ' . (int)$detail['refreshed'] . '/' . (int)$detail['attempted'];
        }
        $okAll = !empty($list['ok']) && empty($detail['errors']);
        flash(implode(' · ', $parts), $okAll ? 'ok' : 'info');
        redirect($backUrl(['status' => $returnStatus, 'pr' => $returnPr, 'q' => $returnQ, 'page' => $returnPage]));
    }
    flash($zh ? '未知操作。' : 'Unknown action.', 'error');
    redirect($backUrl());
}

$status = trim((string)($_GET['status'] ?? 'all'));
if (!in_array($status, ['all', 'visible', 'hidden'], true)) {
    $status = 'all';
}
$q = trim((string)($_GET['q'] ?? ''));
$prFilter = max(0, (int)($_GET['pr'] ?? 0));
$page = max(1, (int)($_GET['page'] ?? 1));
$data = pr_comments_admin($status, $q, $prFilter, $page, 50);
$current = $data['page'];
$filterParams = ['status' => $status, 'pr' => $prFilter, 'q' => $q];

$prs = [];
try {
    $prs = db_all('SELECT number, title, state, merged, detail_synced_at FROM prs ORDER BY number DESC LIMIT 200');
} catch (Throwable $e) {
    $prs = [];
}
$lastSync = (string)setting('pr_sync_last_at', '');
$lastError = trim((string)setting('pr_sync_last_error', ''));
$repoLabel = pr_repo();
$detailStats = ['synced' => 0, 'errors' => 0];
try {
    $detailStats = db_one("SELECT SUM(detail_synced_at IS NOT NULL) AS synced,
                                  SUM(detail_error IS NOT NULL AND detail_error <> '') AS errors
                           FROM prs") ?? $detailStats;
} catch (Throwable $e) {
    // best effort
}

page_header($zh ? 'PR 评论' : 'PR comments');
?>
<div class="pr-page">
<h1><?= h($zh ? 'PR 评论' : 'PR comments') ?></h1>
<hr>
<p>
  <?= h($zh ? '公开页面：' : 'Public page:') ?>
  <a href="<?= h(url('prs.php')) ?>" target="_blank" rel="noopener"><?= h(url('prs.php')) ?></a>
  &middot; <?= h($zh ? 'GitHub 仓库：' : 'GitHub repository:') ?>
  <a href="<?= h($repoUrl = pr_repo_url()) ?>/pulls" target="_blank" rel="noopener noreferrer"><code><?= h($repoLabel) ?></code></a>
</p>
<p class="hint">
  <?= h($zh
      ? '在 /prs.php 登录后发表的评论会立即显示；这里可以隐藏、恢复或永久删除。评论只保存在本站，永远不会写回 GitHub。'
      : 'Comments posted by signed-in holders on /prs.php appear immediately; hide, restore or permanently delete them here. They are stored locally and are never written back to GitHub.') ?>
</p>

<div class="msg <?= $lastError === '' ? 'info' : 'error' ?>">
  <?= h($zh ? 'PR 同步状态：' : 'PR sync:') ?>
  <?= h($zh ? '上次成功：' : 'last success: ') ?><?= h($lastSync !== '' ? pr_time($lastSync) : ($zh ? '从未' : 'never')) ?>
  <?php if ($lastError !== ''): ?>
    &middot; <?= h($zh ? '上次错误：' : 'last error: ') ?><?= h($lastError) ?>
  <?php endif; ?>
  &middot; <?= h($zh ? '已同步 PR：' : 'PRs cached: ') ?><?= count($prs) ?>
  &middot; <?= h($zh ? '详情：' : 'details: ') ?><?= (int)$detailStats['synced'] ?>/<?= count($prs) ?>
  <?php if ((int)$detailStats['errors'] > 0): ?>
    (<span title="<?= h($zh ? '详情刷新失败，已保留缓存' : 'detail refresh failed; cached data kept') ?>"><?= h($zh ? '失败 ' : 'failed ') ?><?= (int)$detailStats['errors'] ?></span>)
  <?php endif; ?>
  &middot; <?= h($zh ? 'FreeDNS 评论：' : 'FreeDNS comments: ') ?>
  <strong><?= (int)$data['counts']['visible'] ?></strong> <?= h($zh ? '显示中' : 'visible') ?> /
  <strong><?= (int)$data['counts']['hidden'] ?></strong> <?= h($zh ? '已隐藏' : 'hidden') ?>
  <form method="post" action="<?= h(url('admin/pr-comments.php')) ?>" style="display:inline;margin-left:8px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="sync">
    <input type="hidden" name="return_status" value="<?= h($status) ?>">
    <input type="hidden" name="return_pr" value="<?= (int)$prFilter ?>">
    <input type="hidden" name="return_q" value="<?= h($q) ?>">
    <input type="hidden" name="return_page" value="<?= (int)$current ?>">
    <button class="btn btn-outline btn-sm" type="submit"><?= h($zh ? '立即同步 GitHub' : 'Refresh from GitHub') ?></button>
  </form>
</div>

<form method="get" action="<?= h(url('admin/pr-comments.php')) ?>" class="pr-admin-filters" style="margin:14px 0">
  <label for="status"><?= h($zh ? '状态' : 'Status') ?></label>
  <select id="status" name="status">
    <option value="all"<?= $status === 'all' ? ' selected' : '' ?>><?= h($zh ? '全部' : 'All') ?></option>
    <option value="visible"<?= $status === 'visible' ? ' selected' : '' ?>><?= h($zh ? '显示中' : 'Visible') ?></option>
    <option value="hidden"<?= $status === 'hidden' ? ' selected' : '' ?>><?= h($zh ? '已隐藏' : 'Hidden') ?></option>
  </select>
  <label for="pr"><?= h($zh ? 'PR 编号' : 'PR number') ?></label>
  <input type="number" id="pr" name="pr" min="1" value="<?= $prFilter > 0 ? (int)$prFilter : '' ?>" style="width:8em">
  <label for="q"><?= h($zh ? '搜索' : 'Search') ?></label>
  <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="<?= h($zh ? '评论内容 / 用户名 / 标题' : 'comment / user / title') ?>" style="width:16em">
  <input type="submit" value="<?= h($zh ? '筛选' : 'Filter') ?>">
  <a href="<?= h(url('admin/pr-comments.php')) ?>"><?= h($zh ? '重置' : 'Reset') ?></a>
</form>

<?php if ($data['rows'] === []): ?>
<p class="hint"><?= h($zh ? '没有匹配的评论。' : 'No comments match.') ?></p>
<?php else: ?>
<table class="pr-admin-table">
  <tr>
    <th>#</th>
    <th><?= h($zh ? 'PR' : 'PR') ?></th>
    <th><?= h($zh ? '用户' : 'User') ?></th>
    <th><?= h($zh ? '评论内容' : 'Comment') ?></th>
    <th><?= h($zh ? '状态 / 时间' : 'State / time') ?></th>
    <th><?= h($zh ? '操作' : 'Actions') ?></th>
  </tr>
  <?php foreach ($data['rows'] as $c): ?>
  <?php
    $prNum = (int)$c['pr_number'];
    $cStatus = (string)$c['status'];
    $returnFields = '<input type="hidden" name="return_status" value="' . h($status) . '">'
        . '<input type="hidden" name="return_pr" value="' . (int)$prFilter . '">'
        . '<input type="hidden" name="return_page" value="' . (int)$current . '">'
        . '<input type="hidden" name="return_q" value="' . h($q) . '">';
  ?>
  <tr>
    <td><?= (int)$c['id'] ?></td>
    <td>
      <a href="<?= h(url('prs.php?number=' . $prNum)) ?>" target="_blank" rel="noopener"><strong>#<?= $prNum ?></strong></a><br>
      <span class="small"><?= h(mb_substr((string)($c['pr_title'] ?? ''), 0, 70)) ?></span><br>
      <?php if (trim((string)($c['pr_url'] ?? '')) !== ''): ?>
      <a class="small" href="<?= h((string)$c['pr_url']) ?>" target="_blank" rel="noopener noreferrer">GitHub ↗</a>
      <?php endif; ?>
    </td>
    <td>
      <code><?= h((string)($c['username'] ?? '')) ?></code><br>
      <span class="small"><?= h((string)($c['user_email'] ?? '')) ?></span>
    </td>
    <td><div style="white-space:pre-wrap;font-size:13px;max-width:520px"><?= h((string)$c['body']) ?></div></td>
    <td class="small">
      <?php if ($cStatus === 'visible'): ?>
        <span class="vc-pill vc-pill-ok"><?= h($zh ? '显示中' : 'visible') ?></span>
      <?php else: ?>
        <span class="vc-pill vc-pill-warn"><?= h($zh ? '已隐藏' : 'hidden') ?></span>
      <?php endif; ?>
      <br><?= h(pr_time($c['created_at'] ?? null)) ?>
      <?php if (trim((string)($c['moderated_by'] ?? '')) !== ''): ?>
        <br><?= h($zh ? '处理人：' : 'by ') ?><?= h((string)$c['moderated_by']) ?><?= trim((string)($c['moderated_at'] ?? '')) !== '' ? ' · ' . h(pr_time($c['moderated_at'])) : '' ?>
      <?php endif; ?>
    </td>
    <td>
      <div class="pr-admin-actions">
        <?php if ($cStatus === 'visible'): ?>
        <form method="post" action="<?= h(url('admin/pr-comments.php')) ?>" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="hide">
          <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <?= $returnFields ?>
          <button class="btn btn-outline btn-sm" type="submit"><?= h($zh ? '隐藏' : 'Hide') ?></button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= h(url('admin/pr-comments.php')) ?>" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="restore">
          <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <?= $returnFields ?>
          <button class="btn btn-outline btn-sm" type="submit"><?= h($zh ? '恢复显示' : 'Restore') ?></button>
        </form>
        <?php endif; ?>
        <form method="post" action="<?= h(url('admin/pr-comments.php')) ?>" style="display:inline"
              onsubmit="return confirm('<?= h($zh ? '确定永久删除这条评论吗？' : 'Delete this comment permanently?') ?>')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <?= $returnFields ?>
          <button class="btn btn-outline btn-sm" type="submit"><?= h($zh ? '删除' : 'Delete') ?></button>
        </form>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<?php if ((int)$data['pages'] > 1): ?>
<?php
$pageUrl = static function (int $p) use ($status, $q, $prFilter): string {
    return url('admin/pr-comments.php?' . http_build_query(array_filter([
        'status' => $status, 'q' => $q, 'pr' => $prFilter, 'page' => $p,
    ], static fn($v) => $v !== '' && $v !== 0)));
};
?>
<p class="pr-pager">
  <?php if ($current > 1): ?><a class="pr-pager-link" href="<?= h($pageUrl($current - 1)) ?>">← <?= h($zh ? '上一页' : 'Previous') ?></a><?php endif; ?>
  <span class="is-current"><?= (int)$current ?> / <?= (int)$data['pages'] ?></span>
  <?php if ($current < (int)$data['pages']): ?><a class="pr-pager-link" href="<?= h($pageUrl($current + 1)) ?>"><?= h($zh ? '下一页' : 'Next') ?> →</a><?php endif; ?>
</p>
<?php endif; ?>

<p class="hint">
  <?= h($zh
      ? '提示：被隐藏的评论不会出现在 /prs.php 上，但保留在数据库里供你恢复；删除则不可恢复。评论的 GitHub 原讨论在公开页单独展示，不受这里的操作影响。'
      : 'Hidden comments disappear from /prs.php but stay in the database and can be restored; deletion is permanent. The original GitHub discussion shown on the public page is not affected by these actions.') ?>
</p>
</div>
<?php page_footer(); ?>
