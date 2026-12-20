<?php
declare(strict_types=1);

/**
 * freedns.my - GitHub pull requests, mirrored for reading and FreeDNS-only discussion.
 *
 *   /prs.php                 list of synced PRs (all states, open first)
 *   /prs.php?number=2435     one PR: description, commits, files/diff, GitHub comments (read-only),
 *                            and FreeDNS comments (stored locally, never posted to GitHub)
 *
 * PR data is pulled from the public GitHub repository on demand (cached) and by tools-sync-prs.php
 * from cron. Comments on this page need a registry account and appear immediately; hiding/deleting
 * them is done in admin/pr-comments.php.
 */

require __DIR__ . '/inc/bootstrap.php';

$zh = function_exists('is_zh') && is_zh();
$GLOBALS['FD_EXTRA_CSS'][] = 'assets/prs.css';

$tablesOk = pr_tables_ready();
$number   = (int)($_GET['number'] ?? 0);
$user     = function_exists('current_user') ? current_user() : null;
/* Do not start a fresh session for every anonymous reader just to check the admin link. */
$isAdmin  = function_exists('is_admin') && session_status() === PHP_SESSION_ACTIVE && is_admin();

$stateKeys = ['all' => true, 'open' => true, 'merged' => true, 'closed' => true];
$listUrl = static function (array $params = []) : string {
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return url('prs.php' . ($params === [] ? '' : '?' . http_build_query($params)));
};
$detailUrl = static fn(int $n): string => url('prs.php?number=' . $n);
$repoUrl = pr_repo_url();
$repoLabel = pr_repo();

$commentError = '';
$commentBody  = '';

if (!$tablesOk) {
    $title = $zh ? 'GitHub PR 讨论' : 'GitHub pull requests';
    page_header($title);
    echo '<div class="pr-page"><p class="msg error">' . h($zh
        ? 'PR 数据表还没建：请先导入 upgrade-prs.sql，然后刷新本页。'
        : 'The PR tables are missing: import upgrade-prs.sql and reload this page.') . '</p></div>';
    page_footer();
    exit;
}

/* ------------------------------------------------------------------ POST: local comment */
if ($number > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    pr_sync_list_if_stale();
    $prRow = pr_get($number);
    if ($prRow === null) {
        pr_sync_list(true);
        $prRow = pr_get($number);
    }
    $commentBody = trim((string)($_POST['body'] ?? ''));
    if ($prRow === null) {
        http_response_code(404);
        $commentError = $zh ? '这个 PR 不存在。' : 'That pull request does not exist.';
    } elseif ($user === null) {
        $commentError = $zh ? '请先登录再评论。' : 'Please sign in before commenting.';
    } else {
        $res = pr_comment_add($number, $user, $commentBody);
        if (!empty($res['ok'])) {
            flash($zh ? '评论已发布。' : 'Comment posted.', 'ok');
            redirect($detailUrl($number));
        }
        $commentError = match ((string)($res['error'] ?? '')) {
            'too_short'  => $zh ? '评论至少 2 个字符。' : 'Write at least 2 characters.',
            'too_long'   => $zh ? '评论最多 4000 个字符。' : 'That comment is too long (4000 characters at most).',
            'rate'       => $zh ? '评论太快了，请稍等几秒再试。' : 'You are commenting too quickly; please wait a few seconds.',
            'duplicate'  => $zh ? '这条评论刚刚已经发过了。' : 'That comment was already posted.',
            'suspended'  => $zh ? '当前账号已被停用，无法评论。' : 'This account is suspended and cannot comment.',
            'unknown_pr' => $zh ? '这个 PR 不存在。' : 'That pull request does not exist.',
            'unavailable'=> $zh ? '评论功能暂时不可用。' : 'Comments are unavailable right now.',
            default      => $zh ? '评论保存失败，请稍后再试。' : 'The comment could not be saved; please try again.',
        };
    }
}

/* ------------------------------------------------------------------ load data */

$listRow = null;
$detailErr = '';
$syncErr = '';
if ($number > 0) {
    pr_sync_list_if_stale();
    $pr = pr_get($number);
    if ($pr === null) {
        pr_sync_list(true);
        $pr = pr_get($number);
    }
    if ($pr !== null) {
        $detailRes = pr_sync_detail_if_stale($number);
        if (empty($detailRes['ok']) && empty($detailRes['skipped'])) {
            $detailErr = (string)($detailRes['error'] ?? '');
        }
        $pr = pr_get($number);
    }
} else {
    pr_sync_list_if_stale();
    $syncErr = trim((string)setting('pr_sync_last_error', ''));
    $state = strtolower(trim((string)($_GET['state'] ?? 'all')));
    if (!isset($stateKeys[$state])) {
        $state = 'all';
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $listData = pr_list($state, $q, $page, 20);
    $counts = pr_state_counts();
}

/* ------------------------------------------------------------------ detail page */
if ($number > 0) {
    if (!isset($pr) || $pr === null) {
        http_response_code(404);
        page_header('PR #' . $number . ' · ' . ($zh ? '未找到' : 'Not found'));
        echo '<div class="pr-page"><p><a class="pr-back" href="' . h($listUrl()) . '">← '
            . h($zh ? '返回 PR 列表' : 'Back to pull requests') . '</a></p>';
        echo '<div class="pr-empty"><strong>' . h($zh ? '找不到这个 PR' : 'Pull request not found') . '</strong>'
            . '<p>' . h($zh ? '它可能还没有同步到本站，或者编号不对。' : 'It may not be synced yet, or the number is wrong.') . '</p>'
            . '<p><a class="pr-btn" href="' . h($repoUrl . '/pulls') . '" target="_blank" rel="noopener noreferrer">'
            . h($zh ? '在 GitHub 查看' : 'View on GitHub') . '</a></p></div></div>';
        page_footer();
        exit;
    }

    $stateKey = pr_state_key($pr);
    $labels = pr_clean_labels($pr['labels_json'] ?? '[]');
    $files = json_decode((string)($pr['files_json'] ?? ''), true);
    $files = is_array($files) ? $files : [];
    $commits = json_decode((string)($pr['commits_json'] ?? ''), true);
    $commits = is_array($commits) ? $commits : [];
    $locals = pr_local_comments($number);
    $ghComments = pr_github_comments($number);
    $ghSynced = trim((string)($pr['detail_synced_at'] ?? '')) !== '';
    $pageTitle = 'PR #' . $number . ' · ' . (string)$pr['title'];
    $mdCtx = ['repo_url' => $repoUrl, 'branch' => (string)($pr['head_ref'] ?? 'main')];
    $author = (string)($pr['author_login'] ?? '');
    $prLink = (string)($pr['html_url'] ?? ($repoUrl . '/pull/' . $number));

    page_header($pageTitle);
    echo '<div class="pr-page">';
    echo '<a class="pr-back" href="' . h($listUrl()) . '">← ' . h($zh ? '返回 PR 列表' : 'Back to pull requests') . '</a>';

    if ($detailErr !== '' && !$ghSynced) {
        echo '<div class="msg info">' . h($zh
            ? 'GitHub 详情暂时无法加载，先显示已缓存的基础信息；稍后会自动重试。'
            : 'GitHub details could not be loaded right now; showing the cached basics and retrying later.') . '</div>';
    } elseif ($detailErr !== '' && $ghSynced) {
        echo '<p class="pr-subnote">' . h($zh
            ? 'GitHub 详情本次刷新失败，下面显示的是上次同步的内容。'
            : 'The latest GitHub refresh failed; the last synced details are shown below.') . '</p>';
    }

    /* head */
    echo '<div class="pr-section"><div class="pr-section-body">';
    echo '<div class="pr-detail-head"><div>';
    echo '<div class="pr-detail-meta">';
    echo '<span class="pr-badge pr-badge-' . h($stateKey) . '">' . h(pr_state_label($stateKey, $zh)) . '</span>';
    if ((int)($pr['draft'] ?? 0) === 1 && $stateKey === 'open') {
        echo '<span class="pr-badge pr-badge-draft">' . h($zh ? '草稿' : 'Draft') . '</span>';
    }
    echo '<span>#' . $number . '</span>';
    if ($author !== '') {
        echo '<span>' . h($zh ? '作者' : 'by') . ' <a href="https://github.com/' . h(rawurlencode($author)) . '" target="_blank" rel="noopener noreferrer"><code>'
            . h($author) . '</code></a></span>';
    }
    echo '<span>' . h($zh ? '创建于 ' : 'opened ') . h(pr_time($pr['created_at'] ?? null)) . '</span>';
    echo '<span>' . h($zh ? '更新于 ' : 'updated ') . h(pr_time($pr['updated_at'] ?? null)) . '</span>';
    if ($stateKey === 'merged') {
        echo '<span>' . h($zh ? '合并于 ' : 'merged ') . h(pr_time($pr['merged_at'] ?? null)) . '</span>';
    } elseif ($stateKey === 'closed') {
        echo '<span>' . h($zh ? '关闭于 ' : 'closed ') . h(pr_time($pr['closed_at'] ?? null)) . '</span>';
    }
    $headRef = (string)($pr['head_ref'] ?? '');
    $baseRef = (string)($pr['base_ref'] ?? '');
    if ($headRef !== '' && $baseRef !== '') {
        echo '<span><code>' . h($baseRef) . '</code> ← <code>' . h($headRef) . '</code></span>';
    }
    echo '</div>';
    if ($labels !== []) {
        echo '<div class="pr-row-labels">';
        foreach ($labels as $label) {
            echo '<span class="pr-label" title="' . h((string)$label['description']) . '"><i style="background:#' . h($label['color']) . '"></i>'
                . h((string)$label['name']) . '</span>';
        }
        echo '</div>';
    }
    echo '<div class="pr-stat-row" style="margin-top:10px">';
    if ($ghSynced) {
        $commitN = (int)($pr['commits_count'] ?? 0);
        $fileN = (int)($pr['changed_files'] ?? 0);
        echo '<span><strong>' . $commitN . '</strong> ' . h($zh ? '个提交' : ($commitN === 1 ? 'commit' : 'commits')) . '</span>';
        echo '<span><strong>' . $fileN . '</strong> ' . h($zh ? '个文件' : ($fileN === 1 ? 'file' : 'files')) . '</span>';
        echo '<span class="pr-add">+' . (int)($pr['additions'] ?? 0) . '</span><span class="pr-del">-' . (int)($pr['deletions'] ?? 0) . '</span>';
    } else {
        echo '<span>' . h($zh ? '详细数据正在同步…' : 'Detailed stats are being synced…') . '</span>';
    }
    echo '</div></div><div class="pr-detail-actions">';
    echo '<a class="pr-btn" href="' . h($prLink) . '" target="_blank" rel="noopener noreferrer">' . h($zh ? '在 GitHub 打开' : 'Open on GitHub') . ' ↗</a>';
    if ($isAdmin) {
        echo '<a class="pr-btn" href="' . h(url('admin/pr-comments.php?pr=' . $number)) . '">' . h($zh ? '管理评论' : 'Moderate comments') . '</a>';
    }
    echo '</div></div></div></div>';

    /* description */
    echo '<div class="pr-section"><div class="pr-section-head"><h2>' . h($zh ? 'PR 内容' : 'Description') . '</h2>'
        . '<span class="small">' . h($zh ? '来自 GitHub，只读' : 'from GitHub, read-only') . '</span></div><div class="pr-section-body">';
    $bodyText = trim((string)($pr['body'] ?? ''));
    if ($bodyText === '') {
        echo '<p class="hint">' . h($zh ? '作者没有填写描述。' : 'No description was provided.') . '</p>';
    } else {
        echo '<div class="pr-md">' . pr_markdown($bodyText, $mdCtx) . '</div>';
    }
    echo '</div></div>';

    /* commits */
    echo '<div class="pr-section"><div class="pr-section-head"><h2>' . h($zh ? '提交记录' : 'Commits') . '</h2>'
        . '<a class="small" href="' . h($prLink . '/commits') . '" target="_blank" rel="noopener noreferrer">' . h($zh ? '在 GitHub 查看全部' : 'All commits on GitHub') . ' ↗</a></div><div class="pr-section-body">';
    if ($commits === []) {
        echo '<p class="hint">' . h($ghSynced ? ($zh ? '没有同步到提交记录。' : 'No commit records were synced.') : ($zh ? '提交记录正在同步…' : 'Commits are being synced…')) . '</p>';
    } else {
        echo '<ul class="pr-commits">';
        foreach ($commits as $c) {
            $sha = (string)($c['sha'] ?? '');
            $url = (string)($c['html_url'] ?? ($prLink . '/commits/' . $sha));
            echo '<li><code>' . h(mb_substr($sha, 0, 7)) . '</code><span class="pr-commit-msg"><a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">'
                . h((string)($c['title'] ?? '')) . '</a>';
            if (trim((string)($c['body'] ?? '')) !== '') {
                echo '<small>' . h(mb_substr((string)$c['body'], 0, 500)) . '</small>';
            }
            echo '</span><span class="pr-commit-meta">' . h((string)($c['author'] ?? '')) . ' · ' . h(pr_time($c['date'] ?? null)) . '</span></li>';
        }
        echo '</ul>';
        if ((int)($pr['commits_count'] ?? 0) > count($commits)) {
            echo '<p class="pr-subnote">' . h($zh ? '只显示了前 ' . count($commits) . ' 个提交，完整列表见 GitHub。' : 'Showing the first ' . count($commits) . ' commits; see GitHub for the complete list.') . '</p>';
        }
    }
    echo '</div></div>';

    /* files */
    echo '<div class="pr-section"><div class="pr-section-head"><h2>' . h($zh ? '改动文件' : 'Files changed') . '</h2>';
    if ($ghSynced) {
        echo '<span class="pr-stat-row"><strong>' . count($files) . '</strong> ' . h($zh ? '个已加载' : 'loaded')
            . ' · <span class="pr-add">+' . (int)($pr['additions'] ?? 0) . '</span> <span class="pr-del">-' . (int)($pr['deletions'] ?? 0) . '</span></span>';
    }
    echo '</div><div class="pr-section-body">';
    if ($files === []) {
        echo '<p class="hint">' . h($ghSynced ? ($zh ? '没有文件改动数据。' : 'No file changes were synced.') : ($zh ? '文件改动正在同步…' : 'File changes are being synced…')) . '</p>';
    } else {
        foreach ($files as $idx => $file) {
            $filename = (string)($file['filename'] ?? '');
            $prev = (string)($file['previous_filename'] ?? '');
            $status = strtolower((string)($file['status'] ?? ''));
            $statusLabel = match ($status) {
                'added'    => $zh ? '新增' : 'added',
                'removed'  => $zh ? '删除' : 'removed',
                'renamed'  => $zh ? '重命名' : 'renamed',
                'copied'   => $zh ? '复制' : 'copied',
                'modified' => $zh ? '修改' : 'modified',
                default    => $status !== '' ? $status : ($zh ? '改动' : 'changed'),
            };
            $statusClass = in_array($status, ['added', 'removed', 'modified'], true) ? ' is-' . $status : '';
            $patch = isset($file['patch']) && is_string($file['patch']) ? $file['patch'] : null;
            echo '<details class="pr-file"' . ($idx === 0 ? ' open' : '') . '><summary>'
                . '<span class="pr-file-name">' . h($filename) . ($prev !== '' && $prev !== $filename ? ' ← ' . h($prev) : '') . '</span>'
                . '<span class="pr-file-status' . $statusClass . '">' . h($statusLabel) . '</span>'
                . '<span class="pr-add">+' . (int)($file['additions'] ?? 0) . '</span>'
                . '<span class="pr-del">-' . (int)($file['deletions'] ?? 0) . '</span>'
                . '<span class="pr-commit-meta">' . h($zh ? '点击展开 diff' : 'click for diff') . '</span></summary>';
            if ($patch !== null && trim($patch) !== '') {
                echo pr_diff_html($patch);
            } else {
                echo '<div class="pr-file-note">' . h($zh
                    ? '这个文件的 diff 太大或是二进制文件，本站不展示；请在 GitHub 上查看。'
                    : 'This diff is too large or binary and is not shown here; view it on GitHub.') . '</div>';
            }
            echo '</details>';
        }
        if ((int)($pr['changed_files'] ?? 0) > count($files)) {
            echo '<p class="pr-subnote">' . h($zh
                ? '只加载了前 ' . count($files) . ' 个文件；完整改动见 GitHub。'
                : 'Only the first ' . count($files) . ' files were loaded; see GitHub for the full diff.') . '</p>';
        }
    }
    echo '</div></div>';

    /* FreeDNS comments (local) */
    echo '<div class="pr-section" id="comments"><div class="pr-section-head"><h2>' . h($zh ? 'FreeDNS 评论' : 'FreeDNS comments')
        . ' <span class="hint">(' . count($locals) . ')</span></h2><span class="pr-badge pr-badge-local">' . h($zh ? '只保存在本站' : 'stored only on freedns.my') . '</span></div><div class="pr-section-body">';
    echo '<p class="pr-readonly-note" style="margin-bottom:12px">' . h($zh
        ? '这里的评论只保存在 freedns.my，不会同步到 GitHub；GitHub 上的原评论在下方单独展示（只读）。'
        : 'Comments here are stored on freedns.my only and are never posted to GitHub. The original GitHub discussion is shown below, read-only.') . '</p>';

    if ($commentError !== '') {
        echo '<div class="msg error">' . h($commentError) . '</div>';
    }
    if ($locals === []) {
        echo '<p class="hint">' . h($zh ? '还没有 FreeDNS 评论。' : 'No FreeDNS comments yet.') . '</p>';
    } else {
        foreach ($locals as $c) {
            echo '<div class="pr-comment"><div class="pr-comment-head">'
                . '<code>' . h((string)($c['username'] ?? '')) . '</code>'
                . '<span>' . h(pr_time($c['created_at'] ?? null)) . '</span>'
                . '<span class="pr-badge pr-badge-kind">' . h($zh ? 'FreeDNS 评论' : 'FreeDNS comment') . '</span>'
                . '</div><div class="pr-comment-body">' . nl2br(h((string)($c['body'] ?? ''))) . '</div></div>';
        }
    }

    if ($user === null) {
        echo '<div class="pr-login-box" style="margin-top:14px">' . h($zh ? '评论需要登录主站账号。' : 'Commenting needs a registry account.') . ' '
            . '<a href="' . h(url('account/login.php')) . '">' . h($zh ? '登录' : 'Sign in') . '</a> · '
            . '<a href="' . h(url('account/register.php')) . '">' . h($zh ? '注册' : 'Register') . '</a></div>';
    } elseif (function_exists('user_is_suspended') && user_is_suspended($user)) {
        echo '<div class="pr-login-box" style="margin-top:14px">' . h($zh ? '当前账号已被停用，无法评论。' : 'This account is suspended and cannot comment.') . '</div>';
    } else {
        echo '<form class="pr-comment-form" method="post" action="' . h($detailUrl($number) . '#comments') . '" style="margin-top:16px">';
        echo csrf_field();
        echo '<label for="pr-comment-body" style="display:block;font-weight:650;margin-bottom:6px">' . h($zh ? '写评论' : 'Write a comment') . '</label>';
        echo '<textarea id="pr-comment-body" name="body" rows="5" maxlength="4000" required placeholder="' . h($zh
            ? '以 ' . (string)($user['username'] ?? '') . ' 的身份评论（纯文本，最多 4000 字）'
            : 'Comment as ' . (string)($user['username'] ?? '') . ' (plain text, up to 4000 characters)') . '">'
            . h($commentBody) . '</textarea>';
        echo '<div class="row"><p class="hint">' . h($zh
            ? '登录用户评论会直接显示；请勿灌水或人身攻击，管理员可隐藏或删除。'
            : 'Signed-in comments appear immediately; no spam or personal attacks - admins can hide or delete them.') . '</p>';
        echo '<button type="submit" class="pr-btn pr-btn-primary">' . h($zh ? '发表评论' : 'Post comment') . '</button></div></form>';
    }
    echo '</div></div>';

    /* GitHub comments (read-only) */
    echo '<div class="pr-section" id="github-discussion"><div class="pr-section-head"><h2>' . h($zh ? 'GitHub 原评论（只读）' : 'GitHub discussion (read-only)')
        . ' <span class="hint">(' . count($ghComments) . ')</span></h2>'
        . '<a class="small" href="' . h($prLink) . '#issuecomment-new" target="_blank" rel="noopener noreferrer">' . h($zh ? '去 GitHub 参与讨论' : 'Reply on GitHub') . ' ↗</a></div><div class="pr-section-body">';
    echo '<p class="pr-readonly-note" style="margin-bottom:12px">' . h($zh
        ? '下面是从 GitHub 同步的评论、审查和行内评论，仅供查看；在 FreeDNS 的回复不会发回 GitHub。'
        : 'Comments, reviews and review threads synced from GitHub for reading; replies made on FreeDNS are not sent back to GitHub.') . '</p>';
    if ($ghComments === []) {
        echo '<p class="hint">' . h($ghSynced
            ? ($zh ? 'GitHub 上暂时没有评论或审查。' : 'There are no GitHub comments or reviews yet.')
            : ($zh ? 'GitHub 评论还没有同步；稍后会重试。' : 'GitHub comments have not been synced yet; they will be retried shortly.')) . '</p>';
    } else {
        foreach ($ghComments as $c) {
            $kind = (string)($c['kind'] ?? 'issue');
            $login = (string)($c['author_login'] ?? '');
            $kindLabel = match ($kind) {
                'review'         => $zh ? '审查' : 'Review',
                'review_comment' => $zh ? '行内评论' : 'Review comment',
                default          => $zh ? '评论' : 'Comment',
            };
            $reviewState = (string)($c['review_state'] ?? '');
            $commentUrl = (string)($c['html_url'] ?? $prLink);
            echo '<div class="pr-comment-gh"><div class="pr-comment-head">';
            if ($login !== '') {
                echo '<a href="https://github.com/' . h(rawurlencode($login)) . '" target="_blank" rel="noopener noreferrer"><code>' . h($login) . '</code></a>';
            } else {
                echo '<code>' . h($zh ? 'GitHub 用户' : 'GitHub user') . '</code>';
            }
            echo '<span class="pr-badge pr-badge-kind">' . h($kindLabel) . '</span>';
            if ($kind === 'review' && $reviewState !== '') {
                echo '<span class="pr-badge ' . (strtoupper($reviewState) === 'APPROVED' ? 'pr-badge-open' : (strtoupper($reviewState) === 'CHANGES_REQUESTED' ? 'pr-badge-closed' : 'pr-badge-draft')) . '">'
                    . h(pr_review_state_label($reviewState, $zh)) . '</span>';
            }
            echo '<span>' . h(pr_time($c['created_at'] ?? null)) . '</span>';
            echo '<a href="' . h($commentUrl) . '" target="_blank" rel="noopener noreferrer">' . h($zh ? '在 GitHub 查看' : 'View on GitHub') . ' ↗</a>';
            echo '</div>';
            if ($kind === 'review_comment' && trim((string)($c['path'] ?? '')) !== '') {
                echo '<span class="pr-comment-context">' . h((string)$c['path'])
                    . ((int)($c['line'] ?? 0) > 0 ? ':' . (int)$c['line'] : '') . '</span>';
            }
            $ghBody = trim((string)($c['body'] ?? ''));
            if ($ghBody !== '') {
                echo '<div class="pr-comment-body pr-md">' . pr_markdown($ghBody, $mdCtx) . '</div>';
            } elseif ($kind === 'review') {
                echo '<div class="pr-comment-body"><span class="hint">' . h($zh ? '（没有附加文字）' : '(no comment text)') . '</span></div>';
            }
            echo '</div>';
        }
    }
    echo '</div></div>';

    echo '<p class="pr-subnote">' . h($zh
        ? 'PR 内容来自 GitHub（' . $repoLabel . '）的公开接口；本页评论只保存在 freedns.my。'
        : 'PR content comes from the public GitHub API for ' . $repoLabel . '; comments on this page live only on freedns.my.') . '</p>';
    echo '</div>';
    page_footer();
    exit;
}

/* ------------------------------------------------------------------ list page */

$pageTitle = $zh ? 'GitHub PR 讨论' : 'GitHub pull requests';
$total = (int)$listData['total'];
$rows  = $listData['rows'];
$currentState = $state;
$paginateParams = static function (int $p) use ($currentState, $q): array {
    $params = ['page' => $p];
    if ($currentState !== 'all') {
        $params['state'] = $currentState;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return $params;
};

page_header($pageTitle);
echo '<div class="pr-page">';
echo '<p class="pr-intro">' . h($zh
    ? '这里同步 freedns.my 在 GitHub 仓库 ' : 'GitHub pull requests from ')
    . '<a href="' . h($repoUrl . '/pulls') . '" target="_blank" rel="noopener noreferrer"><code>' . h($repoLabel) . '</code></a>'
    . h($zh
        ? ' 上的 PR，方便直接查看内容并讨论。PR 本身仍在 GitHub 上创建和合并；这里的评论只保存在 freedns.my，不会写回 GitHub。'
        : '. PRs are still opened and merged on GitHub; the comments you write here are stored on freedns.my only and are never posted back to GitHub.') . '</p>';

if ($syncErr !== '' && $rows === []) {
    echo '<div class="msg error">' . h($zh
        ? '暂时无法从 GitHub 获取 PR 列表，请稍后再试。'
        : 'The PR list could not be loaded from GitHub right now; please try again shortly.') . '</div>';
} elseif ($syncErr !== '' && $rows !== []) {
    echo '<p class="pr-subnote">' . h($zh
        ? 'GitHub 刷新暂时失败，下面显示的是已缓存的内容；稍后会自动重试。'
        : 'The latest GitHub refresh failed; cached data is shown below and will be refreshed automatically.') . '</p>';
}

echo '<div class="pr-toolbar"><nav class="pr-tabs" aria-label="' . h($zh ? '按状态筛选' : 'Filter by state') . '">';
$tabs = [
    'all'    => [$zh ? '全部' : 'All', (int)$counts['total']],
    'open'   => [$zh ? '开放' : 'Open', (int)$counts['open']],
    'merged' => [$zh ? '已合并' : 'Merged', (int)$counts['merged']],
    'closed' => [$zh ? '已关闭' : 'Closed', (int)$counts['closed']],
];
foreach ($tabs as $key => [$label, $n]) {
    echo '<a class="pr-tab' . ($currentState === $key ? ' is-active' : '') . '" href="'
        . h($listUrl($key === 'all' ? [] : ['state' => $key])) . '">' . h($label) . ' <span class="n">' . $n . '</span></a>';
}
echo '</nav>';
echo '<form class="pr-search" method="get" action="' . h(url('prs.php')) . '">';
if ($currentState !== 'all') {
    echo '<input type="hidden" name="state" value="' . h($currentState) . '">';
}
echo '<input type="search" name="q" value="' . h($q) . '" placeholder="' . h($zh ? '搜索标题、作者、正文或编号…' : 'Search title, author, body or number…') . '" aria-label="' . h($zh ? '搜索 PR' : 'Search pull requests') . '">';
echo '<button type="submit">' . h($zh ? '搜索' : 'Search') . '</button></form></div>';

if ($rows === []) {
    echo '<div class="pr-card"><div class="pr-empty"><strong>' . h($zh ? '没有匹配的 PR' : 'No pull requests found') . '</strong>'
        . '<p>' . h($q !== '' ? ($zh ? '换个关键词试试，或清空搜索条件。' : 'Try another search, or clear the search.') : ($zh ? '还没有同步到 PR；稍后再来看看。' : 'No PRs have been synced yet; check back shortly.')) . '</p>'
        . '<p><a class="pr-btn" href="' . h($repoUrl . '/pulls') . '" target="_blank" rel="noopener noreferrer">' . h($zh ? '在 GitHub 查看 PR' : 'View PRs on GitHub') . ' ↗</a></p></div></div>';
} else {
    echo '<div class="pr-card"><ul class="pr-list">';
    foreach ($rows as $row) {
        $num = (int)$row['number'];
        $sk = pr_state_key($row);
        $labels = pr_clean_labels($row['labels_json'] ?? '[]');
        $excerpt = pr_excerpt((string)($row['body'] ?? ''));
        $icon = $sk === 'open' ? '●' : ($sk === 'merged' ? '✓' : '✕');
        $localCount = (int)($row['local_comments'] ?? 0);
        $ghDetail = trim((string)($row['detail_synced_at'] ?? '')) !== '';
        echo '<li class="pr-row"><span class="pr-row-icon is-' . h($sk) . '" aria-hidden="true">' . $icon . '</span><div class="pr-row-main">';
        echo '<h2 class="pr-row-title"><a href="' . h($detailUrl($num)) . '">' . h((string)$row['title']) . '</a></h2>';
        echo '<div class="pr-row-meta">';
        echo '<span class="pr-badge pr-badge-' . h($sk) . '">' . h(pr_state_label($sk, $zh)) . '</span>';
        if ((int)($row['draft'] ?? 0) === 1 && $sk === 'open') {
            echo '<span class="pr-badge pr-badge-draft">' . h($zh ? '草稿' : 'Draft') . '</span>';
        }
        echo '<span>#' . $num . '</span>';
        if ((string)($row['author_login'] ?? '') !== '') {
            echo '<span><a href="https://github.com/' . h(rawurlencode((string)$row['author_login'])) . '" target="_blank" rel="noopener noreferrer">'
                . h((string)$row['author_login']) . '</a></span>';
        }
        echo '<span>' . h($zh ? '更新于 ' : 'updated ') . h(pr_time($row['updated_at'] ?? null)) . '</span>';
        echo '</div>';
        if ($excerpt !== '') {
            echo '<p class="pr-row-excerpt">' . h($excerpt) . '</p>';
        }
        if ($labels !== []) {
            echo '<div class="pr-row-labels">';
            foreach (array_slice($labels, 0, 5) as $label) {
                echo '<span class="pr-label"><i style="background:#' . h($label['color']) . '"></i>' . h((string)$label['name']) . '</span>';
            }
            if (count($labels) > 5) {
                echo '<span class="pr-label">+' . (count($labels) - 5) . '</span>';
            }
            echo '</div>';
        }
        echo '</div><div class="pr-row-count">';
        echo '<strong>' . $localCount . '</strong> ' . h($zh ? 'FreeDNS 评论' : ($localCount === 1 ? 'FreeDNS comment' : 'FreeDNS comments'));
        if ($ghDetail) {
            $ghCount = (int)($row['github_discussion_count'] ?? 0);
            echo '<br><span>' . $ghCount . ' ' . h($zh ? 'GitHub 讨论' : ($ghCount === 1 ? 'GitHub comment' : 'GitHub comments')) . '</span>';
        }
        echo '</div></li>';
    }
    echo '</ul></div>';

    if ((int)$listData['pages'] > 1) {
        echo '<nav class="pr-pager" aria-label="' . h($zh ? '分页' : 'Pagination') . '">';
        if ((int)$listData['page'] > 1) {
            echo '<a class="pr-pager-link" href="' . h($listUrl($paginateParams((int)$listData['page'] - 1))) . '">← ' . h($zh ? '上一页' : 'Previous') . '</a>';
        }
        $maxPages = (int)$listData['pages'];
        $cur = (int)$listData['page'];
        for ($p = max(1, $cur - 2); $p <= min($maxPages, $cur + 2); $p++) {
            if ($p === $cur) {
                echo '<span class="is-current">' . $p . '</span>';
            } else {
                echo '<a class="pr-pager-link" href="' . h($listUrl($paginateParams($p))) . '">' . $p . '</a>';
            }
        }
        if ($cur < $maxPages) {
            echo '<a class="pr-pager-link" href="' . h($listUrl($paginateParams($cur + 1))) . '">' . h($zh ? '下一页' : 'Next') . ' →</a>';
        }
        echo '</nav>';
    }
}

echo '<p class="pr-subnote">' . h($zh
    ? '共 ' . $total . ' 个 PR · 数据来自 GitHub 公开仓库 ' . $repoLabel . ' · 评论只在 freedns.my 保存'
    : $total . ' pull request(s) · data from the public GitHub repository ' . $repoLabel . ' · comments live only on freedns.my') . '</p>';
echo '</div>';
page_footer();
