<?php
declare(strict_types=1);

/**
 * freedns.my - GitHub pull requests mirrored into the site for /prs.php.
 *
 * The mirror is read-only towards GitHub: PR metadata, descriptions, commits, files/patches and the
 * original GitHub comments/reviews are pulled from the public repository. Comments written on
 * freedns.my live in pr_comments and are never posted back to GitHub.
 *
 * Pulling is done on demand (when /prs.php or a PR page is opened and the cache is stale) and by
 * tools-sync-prs.php from cron. No server-side GitHub token is required for a public repository; an
 * optional token can be supplied through the `pr_github_token` setting (falls back to `star_token`).
 */

const PR_LIST_TTL          = 540;    // list is refreshed at most every ~10 minutes; cron keeps it warm
const PR_DETAIL_TTL_OPEN   = 900;    // open PR detail (files, commits, GitHub comments) every 15 minutes
const PR_DETAIL_TTL_CLOSED = 21600;  // merged/closed PR detail every 6 hours
const PR_RETRY_AFTER       = 180;    // do not hammer GitHub after a failure

/** The mirrored repository. */
function pr_repo(): string
{
    $repo = trim((string)setting('pr_repo', ''));
    if ($repo === '' && function_exists('upgrade_repo')) {
        $repo = upgrade_repo();
    }
    if ($repo === '' && function_exists('star_bonus_repo')) {
        $repo = star_bonus_repo();
    }
    if ($repo === '') {
        $repo = 'freedns-my/freedns';
    }

    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 ? $repo : 'freedns-my/freedns';
}

function pr_repo_path(): string
{
    return implode('/', array_map('rawurlencode', explode('/', pr_repo())));
}

function pr_repo_url(): string
{
    return 'https://github.com/' . pr_repo();
}

/**
 * Optional GitHub token for the sync; public reads work without one.
 *
 * The CLI accepts FD_PR_GITHUB_TOKEN in the environment for a one-off backfill or a private repo
 * without storing the token in the settings table; otherwise pr_github_token/star_token is used.
 */
function pr_github_token(): string
{
    $env = getenv('FD_PR_GITHUB_TOKEN');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    $token = trim((string)setting('pr_github_token', ''));
    if ($token === '') {
        $token = trim((string)setting('star_token', ''));
    }

    return $token;
}

function pr_tables_ready(): bool
{
    if (isset($GLOBALS['FD_PRS_READY'])) {
        return (bool)$GLOBALS['FD_PRS_READY'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'prs'") !== null
            && db_one("SHOW TABLES LIKE 'pr_github_comments'") !== null
            && db_one("SHOW TABLES LIKE 'pr_comments'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_PRS_READY'] = $ready;

    return $ready;
}

/* ------------------------------------------------------------------ *
 * GitHub sync                                                        *
 * ------------------------------------------------------------------ */

function pr_lock_name(string $name): string
{
    return 'fd_pr_' . substr(sha1($name), 0, 24);
}

/** One named MySQL lock so cron and page requests do not sync the same thing at once. */
function pr_lock(string $name): bool
{
    try {
        $got = db_value('SELECT GET_LOCK(?, 0)', [pr_lock_name($name)], 0);
        return (int)$got === 1;
    } catch (Throwable $e) {
        return true;    // no lock service: carry on rather than break the page
    }
}

function pr_unlock(string $name): void
{
    try {
        db_value('SELECT RELEASE_LOCK(?)', [pr_lock_name($name)], 0);
    } catch (Throwable $e) {
        // best effort
    }
}

/** One GET against the GitHub API (the existing helper; token is optional for public data). */
function pr_gh_get(string $path, int $timeout = 12): array
{
    if (!function_exists('github_api')) {
        return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'GitHub client is not available.'];
    }

    return github_api($path, pr_github_token(), $timeout);
}

function pr_gh_error(array $response): string
{
    $data = $response['data'] ?? [];
    $msg  = is_array($data) ? (string)($data['message'] ?? '') : '';
    if ($msg === '') {
        $msg = (string)($response['error'] ?? 'GitHub request failed.');
    }
    if (stripos($msg, 'rate limit') !== false) {
        $msg = 'GitHub API rate limit reached; will retry automatically.';
    }
    $msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);

    return mb_substr($msg !== '' ? $msg : 'GitHub request failed.', 0, 240);
}

/**
 * Fetch one or more pages of a list endpoint. Stops after $maxPages pages so a broken response cannot
 * run forever; a full page at the cap marks the result as truncated.
 *
 * @return array{ok:bool, rows:array<int,array>, error:string, truncated:bool, status:int}
 */
function pr_gh_pages(string $basePath, int $maxPages = 3, int $timeout = 12): array
{
    $rows      = [];
    $truncated = false;
    $page      = 1;
    $sep       = str_contains($basePath, '?') ? '&' : '?';

    while ($page <= $maxPages) {
        $res = pr_gh_get($basePath . $sep . 'page=' . $page, $timeout);
        if (empty($res['ok'])) {
            return ['ok' => false, 'rows' => $rows, 'error' => pr_gh_error($res), 'truncated' => $truncated,
                'status' => (int)($res['status'] ?? 0)];
        }
        $data = $res['data'] ?? null;
        if (!is_array($data)) {
            return ['ok' => false, 'rows' => $rows, 'error' => 'GitHub answered an unexpected payload.',
                'truncated' => $truncated, 'status' => (int)($res['status'] ?? 0)];
        }
        $batch = array_values($data);
        foreach ($batch as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        if (count($batch) < 100) {
            break;
        }
        if ($page >= $maxPages) {
            $truncated = true;
            break;
        }
        $page++;
    }

    return ['ok' => true, 'rows' => $rows, 'error' => '', 'truncated' => $truncated, 'status' => 200];
}

function pr_iso_to_local(?string $iso): ?string
{
    $iso = trim((string)$iso);
    if ($iso === '') {
        return null;
    }
    $ts = strtotime($iso);
    if ($ts === false) {
        return null;
    }

    return date('Y-m-d H:i:s', $ts);
}

function pr_time(?string $stored): string
{
    $stored = trim((string)$stored);
    if ($stored === '') {
        return '—';
    }
    $ts = strtotime($stored);

    return $ts === false ? $stored : date('Y-m-d H:i', $ts);
}

/** A short human excerpt of a PR description for the list. */
function pr_excerpt(string $body, int $limit = 190): string
{
    $body = trim($body);
    if ($body === '') {
        return '';
    }
    $text = preg_replace('/<[^>]+>/', ' ', pr_markdown($body)) ?? '';
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if (mb_strlen($text) <= $limit) {
        return $text;
    }

    return rtrim(mb_substr($text, 0, $limit)) . '…';
}

function pr_clean_labels($raw): array
{
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $label) {
        if (!is_array($label)) {
            continue;
        }
        $name = trim((string)($label['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $color = ltrim((string)($label['color'] ?? ''), '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $color) !== 1) {
            $color = '94a3b8';
        }
        $out[] = ['name' => mb_substr($name, 0, 60), 'color' => strtolower($color),
            'description' => mb_substr((string)($label['description'] ?? ''), 0, 200)];
    }

    return $out;
}

/** Upsert the list view of one PR (metadata only; detail fields are preserved). */
function pr_upsert_list_row(array $item): bool
{
    $number = (int)($item['number'] ?? 0);
    if ($number <= 0) {
        return false;
    }
    $head = is_array($item['head'] ?? null) ? $item['head'] : [];
    $base = is_array($item['base'] ?? null) ? $item['base'] : [];
    $user = is_array($item['user'] ?? null) ? $item['user'] : [];
    $title = trim((string)($item['title'] ?? ''));
    $state = strtolower(trim((string)($item['state'] ?? 'open')));
    if (!in_array($state, ['open', 'closed'], true)) {
        $state = 'closed';
    }
    $mergedAt = pr_iso_to_local($item['merged_at'] ?? null);
    $now = date('Y-m-d H:i:s');

    db_query(
        "INSERT INTO prs
            (number, title, body, author_login, author_avatar, state, merged, draft, labels_json,
             head_ref, head_sha, base_ref, html_url, created_at, updated_at, closed_at, merged_at,
             synced_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            title = VALUES(title), body = VALUES(body), author_login = VALUES(author_login),
            author_avatar = VALUES(author_avatar), state = VALUES(state), merged = VALUES(merged),
            draft = VALUES(draft), labels_json = VALUES(labels_json), head_ref = VALUES(head_ref),
            head_sha = VALUES(head_sha), base_ref = VALUES(base_ref), html_url = VALUES(html_url),
            created_at = VALUES(created_at), updated_at = VALUES(updated_at),
            closed_at = VALUES(closed_at), merged_at = VALUES(merged_at), synced_at = VALUES(synced_at)",
        [
            $number,
            mb_substr($title !== '' ? $title : ('PR #' . $number), 0, 500),
            (string)($item['body'] ?? ''),
            mb_substr((string)($user['login'] ?? ''), 0, 100),
            mb_substr((string)($user['avatar_url'] ?? ''), 0, 255),
            $state,
            $mergedAt !== null ? 1 : 0,
            !empty($item['draft']) ? 1 : 0,
            json_encode(pr_clean_labels($item['labels'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            mb_substr((string)($head['ref'] ?? ''), 0, 250),
            mb_substr((string)($head['sha'] ?? ''), 0, 64),
            mb_substr((string)($base['ref'] ?? ''), 0, 250),
            mb_substr((string)($item['html_url'] ?? ''), 0, 255),
            pr_iso_to_local($item['created_at'] ?? null),
            pr_iso_to_local($item['updated_at'] ?? null),
            pr_iso_to_local($item['closed_at'] ?? null),
            $mergedAt,
            $now,
        ]
    );

    return true;
}

/**
 * Refresh the PR list from GitHub. Always respects locks; on failure the old cache is kept.
 *
 * @return array{ok:bool, skipped:bool, count:int, error:string}
 */
function pr_sync_list(bool $force = false): array
{
    if (!pr_tables_ready()) {
        return ['ok' => false, 'skipped' => false, 'count' => 0, 'error' => 'The PR tables are missing.'];
    }

    $last    = strtotime((string)setting('pr_sync_last_at', '')) ?: 0;
    $attempt = strtotime((string)setting('pr_sync_last_try', '')) ?: 0;
    if (!$force && $last > 0 && time() - $last < PR_LIST_TTL) {
        return ['ok' => true, 'skipped' => true, 'count' => 0, 'error' => ''];
    }
    if (!$force && $attempt > 0 && time() - $attempt < 45) {
        return ['ok' => true, 'skipped' => true, 'count' => 0, 'error' => ''];
    }
    if (!pr_lock('list')) {
        return ['ok' => true, 'skipped' => true, 'count' => 0, 'error' => ''];
    }

    set_setting('pr_sync_last_try', date('Y-m-d H:i:s'));
    try {
        $res = pr_gh_pages('/repos/' . pr_repo_path() . '/pulls?state=all&per_page=100&sort=updated&direction=desc', 10, 15);
        if (empty($res['ok'])) {
            $err = 'List sync failed: ' . $res['error'];
            set_setting('pr_sync_last_error', mb_substr($err, 0, 250));
            return ['ok' => false, 'skipped' => false, 'count' => 0, 'error' => $err];
        }

        $count = 0;
        $pdo = db();
        try {
            $pdo->beginTransaction();
            foreach ($res['rows'] as $item) {
                if (pr_upsert_list_row($item)) {
                    $count++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $err = 'List sync could not be saved: ' . mb_substr($e->getMessage(), 0, 180);
            set_setting('pr_sync_last_error', mb_substr($err, 0, 250));
            return ['ok' => false, 'skipped' => false, 'count' => 0, 'error' => $err];
        }

        set_setting('pr_sync_last_at', date('Y-m-d H:i:s'));
        set_setting('pr_sync_last_error', '');

        return ['ok' => true, 'skipped' => false, 'count' => $count, 'error' => ''];
    } finally {
        pr_unlock('list');
    }
}

function pr_sync_list_if_stale(): array
{
    try {
        return pr_sync_list(false);
    } catch (Throwable $e) {
        return ['ok' => false, 'skipped' => false, 'count' => 0, 'error' => mb_substr($e->getMessage(), 0, 180)];
    }
}

/** True when a PR's cached detail should be fetched again. */
function pr_detail_stale(array $pr, bool $force = false): bool
{
    if ($force) {
        return true;
    }
    $syncedAt = strtotime((string)($pr['detail_synced_at'] ?? '')) ?: 0;
    $attempt  = strtotime((string)($pr['detail_attempt_at'] ?? '')) ?: 0;
    $ttl      = pr_state_key($pr) === 'open' ? PR_DETAIL_TTL_OPEN : PR_DETAIL_TTL_CLOSED;
    if ($syncedAt > 0 && time() - $syncedAt < $ttl) {
        return false;
    }
    if ($attempt > 0 && time() - $attempt < PR_RETRY_AFTER) {
        return false;
    }

    return true;
}

/**
 * Refresh one PR's detail: description/metadata, files/patches, commits, and the read-only GitHub
 * comments/reviews. All data is replaced in one transaction; a failed fetch leaves the previous
 * cached detail in place.
 *
 * @return array{ok:bool, skipped:bool, error:string}
 */
function pr_sync_detail(int $number, bool $force = false): array
{
    if (!pr_tables_ready() || $number <= 0) {
        return ['ok' => false, 'skipped' => false, 'error' => 'The PR tables are missing.'];
    }
    $pr = pr_get($number);
    if ($pr === null) {
        pr_sync_list(true);
        $pr = pr_get($number);
        if ($pr === null) {
            return ['ok' => false, 'skipped' => false, 'error' => 'Unknown pull request #' . $number . '.'];
        }
    }
    if (!pr_detail_stale($pr, $force)) {
        return ['ok' => true, 'skipped' => true, 'error' => ''];
    }
    $lock = 'detail-' . $number;
    if (!pr_lock($lock)) {
        return ['ok' => true, 'skipped' => true, 'error' => ''];
    }

    $now = date('Y-m-d H:i:s');
    $fail = static function (string $message) use ($number, $now): array {
        try {
            db_query('UPDATE prs SET detail_attempt_at = ?, detail_error = ? WHERE number = ?',
                [$now, mb_substr($message, 0, 250), $number]);
        } catch (Throwable $e) {
            // best effort
        }
        return ['ok' => false, 'skipped' => false, 'error' => $message];
    };

    try {
        db_query('UPDATE prs SET detail_attempt_at = ? WHERE number = ?', [$now, $number]);
        $repoPath = pr_repo_path();
        $basePath = '/repos/' . $repoPath . '/pulls/' . $number;

        $res = pr_gh_get($basePath, 15);
        if (empty($res['ok'])) {
            return $fail('PR detail failed: ' . pr_gh_error($res));
        }
        $data = $res['data'] ?? null;
        if (!is_array($data) || (int)($data['number'] ?? 0) !== $number) {
            return $fail('GitHub answered an unexpected payload for PR #' . $number . '.');
        }

        $changedFiles  = (int)($data['changed_files'] ?? 0);
        $commitsCount  = (int)($data['commits'] ?? 0);
        $commentsCount = (int)($data['comments'] ?? 0);
        $reviewCommentsCount = (int)($data['review_comments'] ?? 0);

        $filesRes = ['ok' => true, 'rows' => [], 'truncated' => false];
        if ($changedFiles > 0) {
            $filesRes = pr_gh_pages($basePath . '/files?per_page=100', 3, 15);
            if (empty($filesRes['ok'])) {
                return $fail('Files failed: ' . $filesRes['error']);
            }
        }
        $commitsRes = ['ok' => true, 'rows' => [], 'truncated' => false];
        if ($commitsCount > 0) {
            $commitsRes = pr_gh_pages($basePath . '/commits?per_page=100', 3, 15);
            if (empty($commitsRes['ok'])) {
                return $fail('Commits failed: ' . $commitsRes['error']);
            }
        }
        $issueRes = ['ok' => true, 'rows' => [], 'truncated' => false];
        if ($commentsCount > 0) {
            $issueRes = pr_gh_pages('/repos/' . $repoPath . '/issues/' . $number . '/comments?per_page=100', 3, 15);
            if (empty($issueRes['ok'])) {
                return $fail('GitHub comments failed: ' . $issueRes['error']);
            }
        }
        $reviewCommentsRes = ['ok' => true, 'rows' => [], 'truncated' => false];
        if ($reviewCommentsCount > 0) {
            $reviewCommentsRes = pr_gh_pages($basePath . '/comments?per_page=100', 3, 15);
            if (empty($reviewCommentsRes['ok'])) {
                return $fail('GitHub review comments failed: ' . $reviewCommentsRes['error']);
            }
        }
        $reviewsRes = pr_gh_pages($basePath . '/reviews?per_page=100', 3, 15);
        if (empty($reviewsRes['ok'])) {
            return $fail('GitHub reviews failed: ' . $reviewsRes['error']);
        }

        $files = [];
        foreach ($filesRes['rows'] as $row) {
            $files[] = [
                'filename'          => (string)($row['filename'] ?? ''),
                'previous_filename' => (string)($row['previous_filename'] ?? ''),
                'status'            => (string)($row['status'] ?? ''),
                'additions'         => (int)($row['additions'] ?? 0),
                'deletions'         => (int)($row['deletions'] ?? 0),
                'changes'           => (int)($row['changes'] ?? 0),
                'patch'             => isset($row['patch']) && is_string($row['patch']) ? $row['patch'] : null,
            ];
        }

        $commits = [];
        foreach ($commitsRes['rows'] as $row) {
            $commit = is_array($row['commit'] ?? null) ? $row['commit'] : [];
            $author = is_array($commit['author'] ?? null) ? $commit['author'] : [];
            $ghUser = is_array($row['author'] ?? null) ? $row['author'] : [];
            $message = (string)($commit['message'] ?? '');
            $parts = preg_split('/\r?\n/', $message, 2) ?: [];
            $commits[] = [
                'sha'       => mb_substr((string)($row['sha'] ?? ''), 0, 64),
                'title'     => trim((string)($parts[0] ?? '')),
                'body'      => trim((string)($parts[1] ?? '')),
                'author'    => (string)($ghUser['login'] ?? ($author['name'] ?? '')),
                'date'      => pr_iso_to_local($author['date'] ?? null),
                'html_url'  => (string)($row['html_url'] ?? ''),
            ];
        }

        $prHtmlUrl = (string)($data['html_url'] ?? '');
        $discussionRows = [];
        foreach ($issueRes['rows'] as $row) {
            $user = is_array($row['user'] ?? null) ? $row['user'] : [];
            $discussionRows[] = [
                'kind' => 'issue', 'github_id' => (int)($row['id'] ?? 0),
                'author' => (string)($user['login'] ?? ''), 'body' => (string)($row['body'] ?? ''),
                'review_state' => '', 'path' => '', 'line' => 0,
                'html_url' => (string)($row['html_url'] ?? ($prHtmlUrl . '#issuecomment-' . (int)($row['id'] ?? 0))),
                'created_at' => pr_iso_to_local($row['created_at'] ?? null),
                'updated_at' => pr_iso_to_local($row['updated_at'] ?? null),
            ];
        }
        foreach ($reviewCommentsRes['rows'] as $row) {
            $user = is_array($row['user'] ?? null) ? $row['user'] : [];
            $line = (int)($row['line'] ?? ($row['original_line'] ?? 0));
            $discussionRows[] = [
                'kind' => 'review_comment', 'github_id' => (int)($row['id'] ?? 0),
                'author' => (string)($user['login'] ?? ''), 'body' => (string)($row['body'] ?? ''),
                'review_state' => '', 'path' => (string)($row['path'] ?? ''), 'line' => $line,
                'html_url' => (string)($row['html_url'] ?? ($prHtmlUrl . '#discussion_r' . (int)($row['id'] ?? 0))),
                'created_at' => pr_iso_to_local($row['created_at'] ?? null),
                'updated_at' => pr_iso_to_local($row['updated_at'] ?? null),
            ];
        }
        foreach ($reviewsRes['rows'] as $row) {
            $user = is_array($row['user'] ?? null) ? $row['user'] : [];
            $discussionRows[] = [
                'kind' => 'review', 'github_id' => (int)($row['id'] ?? 0),
                'author' => (string)($user['login'] ?? ''), 'body' => (string)($row['body'] ?? ''),
                'review_state' => strtoupper((string)($row['state'] ?? '')),
                'path' => '', 'line' => 0,
                'html_url' => (string)($row['html_url'] ?? ($prHtmlUrl . '#pullrequestreview-' . (int)($row['id'] ?? 0))),
                'created_at' => pr_iso_to_local($row['submitted_at'] ?? $row['created_at'] ?? null),
                'updated_at' => pr_iso_to_local($row['submitted_at'] ?? $row['created_at'] ?? null),
            ];
        }
        // De-duplicate by (kind, github_id), keeping the last occurrence (page order is stable).
        $dedup = [];
        foreach ($discussionRows as $row) {
            if ($row['github_id'] <= 0) {
                continue;
            }
            $dedup[$row['kind'] . ':' . $row['github_id']] = $row;
        }
        $discussionRows = array_values($dedup);

        $head = is_array($data['head'] ?? null) ? $data['head'] : [];
        $base = is_array($data['base'] ?? null) ? $data['base'] : [];
        $user = is_array($data['user'] ?? null) ? $data['user'] : [];
        $title = trim((string)($data['title'] ?? ''));
        $state = strtolower(trim((string)($data['state'] ?? 'open')));
        if (!in_array($state, ['open', 'closed'], true)) {
            $state = 'closed';
        }
        $mergedAt = pr_iso_to_local($data['merged_at'] ?? null);

        $filesJson  = json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $commitsJson = json_encode($commits, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($filesJson === false) {
            $filesJson = '[]';
        }
        if ($commitsJson === false) {
            $commitsJson = '[]';
        }

        $pdo = db();
        try {
            $pdo->beginTransaction();
            db_query(
                "UPDATE prs SET
                    title = ?, body = ?, author_login = ?, author_avatar = ?, state = ?, merged = ?,
                    draft = ?, labels_json = ?, head_ref = ?, head_sha = ?, base_ref = ?, html_url = ?,
                    created_at = ?, updated_at = ?, closed_at = ?, merged_at = ?,
                    commits_count = ?, additions = ?, deletions = ?, changed_files = ?,
                    github_comments_count = ?, github_review_comments_count = ?,
                    files_json = ?, commits_json = ?, github_discussion_count = ?,
                    detail_synced_at = ?, detail_attempt_at = ?, detail_error = NULL
                 WHERE number = ?",
                [
                    mb_substr($title !== '' ? $title : ('PR #' . $number), 0, 500),
                    (string)($data['body'] ?? ''),
                    mb_substr((string)($user['login'] ?? ''), 0, 100),
                    mb_substr((string)($user['avatar_url'] ?? ''), 0, 255),
                    $state,
                    $mergedAt !== null ? 1 : 0,
                    !empty($data['draft']) ? 1 : 0,
                    json_encode(pr_clean_labels($data['labels'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
                    mb_substr((string)($head['ref'] ?? ''), 0, 250),
                    mb_substr((string)($head['sha'] ?? ''), 0, 64),
                    mb_substr((string)($base['ref'] ?? ''), 0, 250),
                    mb_substr($prHtmlUrl, 0, 255),
                    pr_iso_to_local($data['created_at'] ?? null),
                    pr_iso_to_local($data['updated_at'] ?? null),
                    pr_iso_to_local($data['closed_at'] ?? null),
                    $mergedAt,
                    $commitsCount,
                    (int)($data['additions'] ?? 0),
                    (int)($data['deletions'] ?? 0),
                    $changedFiles,
                    $commentsCount,
                    $reviewCommentsCount,
                    $filesJson,
                    $commitsJson,
                    count($discussionRows),
                    $now,
                    $now,
                    $number,
                ]
            );
            db_query('DELETE FROM pr_github_comments WHERE pr_number = ?', [$number]);
            foreach ($discussionRows as $row) {
                db_query(
                    'INSERT INTO pr_github_comments
                        (pr_number, github_id, kind, author_login, body, review_state, path, line, html_url, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $number, $row['github_id'], $row['kind'],
                        mb_substr((string)$row['author'], 0, 100),
                        (string)$row['body'],
                        $row['review_state'] !== '' ? mb_substr((string)$row['review_state'], 0, 32) : null,
                        $row['path'] !== '' ? mb_substr((string)$row['path'], 0, 500) : null,
                        (int)$row['line'] > 0 ? (int)$row['line'] : null,
                        mb_substr((string)$row['html_url'], 0, 255),
                        $row['created_at'], $row['updated_at'],
                    ]
                );
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $fail('PR detail could not be saved: ' . mb_substr($e->getMessage(), 0, 180));
        }

        return ['ok' => true, 'skipped' => false, 'error' => ''];
    } catch (Throwable $e) {
        return $fail('PR detail failed: ' . mb_substr($e->getMessage(), 0, 180));
    } finally {
        pr_unlock($lock);
    }
}

function pr_sync_detail_if_stale(int $number): array
{
    try {
        return pr_sync_detail($number, false);
    } catch (Throwable $e) {
        return ['ok' => false, 'skipped' => false, 'error' => mb_substr($e->getMessage(), 0, 180)];
    }
}

/**
 * Refresh at most $limit stale PR details (cron). Open PRs and PRs never detailed come first.
 *
 * @return array{ok:bool, attempted:int, refreshed:int, skipped:int, errors:array<int,string>}
 */
function pr_sync_details_batch(int $limit = 1, bool $force = false): array
{
    $out = ['ok' => true, 'attempted' => 0, 'refreshed' => 0, 'skipped' => 0, 'errors' => []];
    if (!pr_tables_ready() || $limit <= 0) {
        return $out;
    }
    try {
        $rows = db_all("SELECT * FROM prs
                        ORDER BY CASE WHEN state = 'open' THEN 0 ELSE 1 END,
                                 CASE WHEN detail_synced_at IS NULL THEN 0 ELSE 1 END,
                                 detail_synced_at ASC, updated_at DESC, number DESC");
    } catch (Throwable $e) {
        $out['ok'] = false;
        $out['errors'][] = $e->getMessage();
        return $out;
    }
    foreach ($rows as $row) {
        if ($out['attempted'] >= $limit) {
            break;
        }
        if (!pr_detail_stale($row, $force)) {
            continue;
        }
        $out['attempted']++;
        $r = pr_sync_detail((int)$row['number'], $force);
        if (!empty($r['skipped'])) {
            $out['skipped']++;
        } elseif (!empty($r['ok'])) {
            $out['refreshed']++;
        } else {
            $out['errors'][] = '#' . (int)$row['number'] . ': ' . (string)($r['error'] ?? 'failed');
        }
    }

    return $out;
}

/* ------------------------------------------------------------------ *
 * Data access                                                        *
 * ------------------------------------------------------------------ */

function pr_state_key(array $pr): string
{
    if ((string)($pr['state'] ?? '') === 'open') {
        return 'open';
    }
    if ((int)($pr['merged'] ?? 0) === 1 || !empty($pr['merged_at'])) {
        return 'merged';
    }

    return 'closed';
}

function pr_state_label(string $key, bool $zh): string
{
    return match ($key) {
        'open'   => $zh ? '开放' : 'Open',
        'merged' => $zh ? '已合并' : 'Merged',
        default  => $zh ? '已关闭' : 'Closed',
    };
}

function pr_review_state_label(string $state, bool $zh): string
{
    return match (strtoupper($state)) {
        'APPROVED'          => $zh ? '已批准' : 'Approved',
        'CHANGES_REQUESTED' => $zh ? '要求修改' : 'Changes requested',
        'COMMENTED'         => $zh ? '已评论' : 'Commented',
        'DISMISSED'         => $zh ? '已驳回' : 'Dismissed',
        'PENDING'           => $zh ? '待处理' : 'Pending',
        default             => $zh ? '审查' : 'Review',
    };
}

function pr_get(int $number): ?array
{
    if ($number <= 0 || !pr_tables_ready()) {
        return null;
    }
    try {
        return db_one('SELECT * FROM prs WHERE number = ?', [$number]);
    } catch (Throwable $e) {
        return null;
    }
}

/** @return array{total:int, open:int, merged:int, closed:int} */
function pr_state_counts(): array
{
    $out = ['total' => 0, 'open' => 0, 'merged' => 0, 'closed' => 0];
    if (!pr_tables_ready()) {
        return $out;
    }
    try {
        $row = db_one("SELECT COUNT(*) AS total,
                              SUM(CASE WHEN state = 'open' THEN 1 ELSE 0 END) AS open_count,
                              SUM(CASE WHEN merged = 1 THEN 1 ELSE 0 END) AS merged_count,
                              SUM(CASE WHEN state = 'closed' AND merged = 0 THEN 1 ELSE 0 END) AS closed_count
                       FROM prs");
        if ($row !== null) {
            $out['total']  = (int)($row['total'] ?? 0);
            $out['open']   = (int)($row['open_count'] ?? 0);
            $out['merged'] = (int)($row['merged_count'] ?? 0);
            $out['closed'] = (int)($row['closed_count'] ?? 0);
        }
    } catch (Throwable $e) {
        // empty
    }

    return $out;
}

/**
 * List cached PRs, with the visible FreeDNS comment count attached.
 *
 * @return array{rows:array<int,array>, total:int, page:int, pages:int, per_page:int}
 */
function pr_list(string $state = 'all', string $q = '', int $page = 1, int $perPage = 20): array
{
    $out = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => $perPage];
    if (!pr_tables_ready()) {
        return $out;
    }
    $state = in_array($state, ['all', 'open', 'merged', 'closed'], true) ? $state : 'all';
    $page  = max(1, $page);
    $perPage = max(1, min(100, $perPage));

    $where = [];
    $args  = [];
    if ($state === 'open') {
        $where[] = "p.state = 'open'";
    } elseif ($state === 'merged') {
        $where[] = 'p.merged = 1';
    } elseif ($state === 'closed') {
        $where[] = "p.state = 'closed' AND p.merged = 0";
    }
    $q = trim($q);
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        if (ctype_digit($q)) {
            $where[] = '(p.number = ? OR p.title LIKE ? OR p.author_login LIKE ? OR p.body LIKE ?)';
            $args[] = (int)$q;
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        } else {
            $where[] = '(p.title LIKE ? OR p.author_login LIKE ? OR p.body LIKE ?)';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }
    }
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    try {
        $total = (int)db_value('SELECT COUNT(*) FROM prs p' . $whereSql, $args, 0);
        $pages = max(1, (int)ceil($total / $perPage));
        $page  = min($page, $pages);
        $offset = ($page - 1) * $perPage;
        $rows = db_all(
            "SELECT p.number, p.title, p.body, p.author_login, p.state, p.merged, p.draft, p.labels_json,
                    p.html_url, p.created_at, p.updated_at, p.closed_at, p.merged_at,
                    p.github_comments_count, p.github_review_comments_count, p.github_discussion_count,
                    p.detail_synced_at,
                    (SELECT COUNT(*) FROM pr_comments c WHERE c.pr_number = p.number AND c.status = 'visible') AS local_comments
             FROM prs p" . $whereSql . "
             ORDER BY CASE WHEN p.state = 'open' THEN 0 WHEN p.merged = 1 THEN 1 ELSE 2 END,
                      p.updated_at DESC, p.number DESC
             LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset,
            $args
        );
    } catch (Throwable $e) {
        $rows = [];
        $total = 0;
        $pages = 1;
        $page = 1;
    }

    $out['rows'] = $rows;
    $out['total'] = $total;
    $out['page'] = $page;
    $out['pages'] = $pages;

    return $out;
}

/** Visible comments written on freedns.my for one PR. */
function pr_local_comments(int $number, bool $includeHidden = false): array
{
    if ($number <= 0 || !pr_tables_ready()) {
        return [];
    }
    try {
        $sql = 'SELECT c.*, u.username FROM pr_comments c JOIN users u ON u.id = c.user_id
                WHERE c.pr_number = ?' . ($includeHidden ? '' : " AND c.status = 'visible'") . '
                ORDER BY c.id ASC LIMIT 500';
        return db_all($sql, [$number]);
    } catch (Throwable $e) {
        return [];
    }
}

function pr_local_comment_count(int $number): int
{
    if ($number <= 0 || !pr_tables_ready()) {
        return 0;
    }
    try {
        return (int)db_value("SELECT COUNT(*) FROM pr_comments WHERE pr_number = ? AND status = 'visible'", [$number], 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/** The read-only GitHub discussion (comments, reviews, review comments) for one PR. */
function pr_github_comments(int $number): array
{
    if ($number <= 0 || !pr_tables_ready()) {
        return [];
    }
    try {
        return db_all('SELECT * FROM pr_github_comments WHERE pr_number = ? ORDER BY created_at ASC, id ASC LIMIT 500', [$number]);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Add a FreeDNS-only comment. Signed-in users only; the comment is visible immediately.
 *
 * @return array{ok:bool, error:string, message:string, id:int}
 */
function pr_comment_add(int $prNumber, array $user, string $body): array
{
    $fail = static fn(string $error, string $message): array => ['ok' => false, 'error' => $error, 'message' => $message, 'id' => 0];
    if (!pr_tables_ready()) {
        return $fail('unavailable', 'The PR comment tables are missing.');
    }
    $pr = pr_get($prNumber);
    if ($pr === null) {
        return $fail('unknown_pr', 'That pull request is not available.');
    }
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0) {
        return $fail('login', 'Please sign in first.');
    }
    if (function_exists('user_is_suspended') && user_is_suspended($user)) {
        return $fail('suspended', 'This account is suspended.');
    }
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $body = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $body) ?? $body);
    if ($body === '') {
        return $fail('too_short', 'Write a little more.');
    }
    $length = function_exists('mb_strlen') ? mb_strlen($body) : strlen($body);
    if ($length < 2) {
        return $fail('too_short', 'Write a little more.');
    }
    if ($length > 4000) {
        return $fail('too_long', 'That comment is too long (4000 characters at most).');
    }

    $now = date('Y-m-d H:i:s');
    try {
        $recent = (int)db_value(
            'SELECT COUNT(*) FROM pr_comments WHERE user_id = ? AND created_at > ?',
            [$userId, date('Y-m-d H:i:s', time() - 10)], 0
        );
        if ($recent > 0) {
            return $fail('rate', 'Please wait a few seconds before posting again.');
        }
        $hourly = (int)db_value(
            'SELECT COUNT(*) FROM pr_comments WHERE user_id = ? AND created_at > ?',
            [$userId, date('Y-m-d H:i:s', time() - 3600)], 0
        );
        if ($hourly >= 30) {
            return $fail('rate', 'You have posted many comments in the last hour; try again later.');
        }
        $duplicate = db_one(
            'SELECT id FROM pr_comments WHERE user_id = ? AND pr_number = ? AND body = ?
             AND created_at > ? LIMIT 1',
            [$userId, $prNumber, $body, date('Y-m-d H:i:s', time() - 300)]
        );
        if ($duplicate !== null) {
            return $fail('duplicate', 'That comment was already posted.');
        }
        db_query(
            'INSERT INTO pr_comments (pr_number, user_id, body, status, created_at, created_ip)
             VALUES (?, ?, ?, \'visible\', ?, ?)',
            [$prNumber, $userId, $body, $now, client_ip()]
        );
        $id = (int)db()->lastInsertId();
    } catch (Throwable $e) {
        return $fail('save_failed', 'Could not save the comment.');
    }

    log_action('pr_comment_added', 'pr', $prNumber,
        'comment #' . $id . ' by ' . (string)($user['username'] ?? ('user #' . $userId)));

    return ['ok' => true, 'error' => '', 'message' => 'Comment posted.', 'id' => $id];
}

/** Hide, restore or permanently delete a FreeDNS comment (back office). */
function pr_comment_moderate(int $id, string $action, string $admin = 'admin'): array
{
    if (!pr_tables_ready() || $id <= 0) {
        return ['ok' => false, 'error' => 'Unknown comment.'];
    }
    $row = null;
    try {
        $row = db_one('SELECT * FROM pr_comments WHERE id = ?', [$id]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read the comment.'];
    }
    if ($row === null) {
        return ['ok' => false, 'error' => 'That comment does not exist.'];
    }
    $now = date('Y-m-d H:i:s');
    try {
        if ($action === 'hide') {
            db_query("UPDATE pr_comments SET status = 'hidden', moderated_by = ?, moderated_at = ? WHERE id = ?",
                [mb_substr($admin, 0, 64), $now, $id]);
            log_action('pr_comment_hidden', 'pr', (int)$row['pr_number'], 'comment #' . $id . ' hidden by ' . $admin);
        } elseif ($action === 'restore') {
            db_query("UPDATE pr_comments SET status = 'visible', moderated_by = ?, moderated_at = ? WHERE id = ?",
                [mb_substr($admin, 0, 64), $now, $id]);
            log_action('pr_comment_restored', 'pr', (int)$row['pr_number'], 'comment #' . $id . ' restored by ' . $admin);
        } elseif ($action === 'delete') {
            db_query('DELETE FROM pr_comments WHERE id = ?', [$id]);
            log_action('pr_comment_deleted', 'pr', (int)$row['pr_number'], 'comment #' . $id . ' deleted by ' . $admin);
        } else {
            return ['ok' => false, 'error' => 'Unknown action.'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not update the comment.'];
    }

    return ['ok' => true, 'error' => ''];
}

/**
 * Comments for the back office, newest first.
 *
 * @return array{rows:array<int,array>, total:int, page:int, pages:int, counts:array{visible:int,hidden:int}}
 */
function pr_comments_admin(string $status = 'all', string $q = '', int $prFilter = 0, int $page = 1, int $perPage = 50): array
{
    $out = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'counts' => ['visible' => 0, 'hidden' => 0]];
    if (!pr_tables_ready()) {
        return $out;
    }
    $status = in_array($status, ['all', 'visible', 'hidden'], true) ? $status : 'all';
    $page = max(1, $page);
    $perPage = max(1, min(200, $perPage));

    $where = [];
    $args = [];
    if ($status !== 'all') {
        $where[] = 'c.status = ?';
        $args[] = $status;
    }
    if ($prFilter > 0) {
        $where[] = 'c.pr_number = ?';
        $args[] = $prFilter;
    }
    $q = trim($q);
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = '(c.body LIKE ? OR u.username LIKE ? OR p.title LIKE ?)';
        $args[] = $like;
        $args[] = $like;
        $args[] = $like;
    }
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    $from = ' FROM pr_comments c JOIN users u ON u.id = c.user_id LEFT JOIN prs p ON p.number = c.pr_number';

    try {
        $counts = db_one("SELECT SUM(CASE WHEN c.status = 'visible' THEN 1 ELSE 0 END) AS visible_count,
                                 SUM(CASE WHEN c.status = 'hidden' THEN 1 ELSE 0 END) AS hidden_count
                          FROM pr_comments c");
        $out['counts']['visible'] = (int)($counts['visible_count'] ?? 0);
        $out['counts']['hidden']  = (int)($counts['hidden_count'] ?? 0);

        $total = (int)db_value('SELECT COUNT(*)' . $from . $whereSql, $args, 0);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;
        $out['rows'] = db_all(
            'SELECT c.*, u.username, u.email AS user_email, p.title AS pr_title, p.html_url AS pr_url' . $from . $whereSql . '
             ORDER BY c.id DESC LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset,
            $args
        );
        $out['total'] = $total;
        $out['page'] = $page;
        $out['pages'] = $pages;
    } catch (Throwable $e) {
        // leave empty
    }

    return $out;
}

/* ------------------------------------------------------------------ *
 * Safe Markdown rendering for PR descriptions and GitHub comments     *
 * ------------------------------------------------------------------ */

function pr_md_escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Validate a Markdown destination; only http(s), mailto and site-local/GitHub-relative links. */
function pr_md_safe_url(string $url, array $ctx): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://[^\s<>"\'`]+$#i', $url) === 1) {
        return $url;
    }
    if (preg_match('#^mailto:[^\s<>"\'`]+$#i', $url) === 1) {
        return $url;
    }
    if (str_starts_with($url, '//')) {
        return 'https:' . $url;
    }
    if (str_starts_with($url, '#')) {
        return $url;
    }
    $repo = rtrim((string)($ctx['repo_url'] ?? ''), '/');
    if ($repo !== '' && str_starts_with($url, '/')) {
        return $repo . $url;
    }
    if ($repo !== '' && preg_match('#^[A-Za-z0-9_./-]+$#', $url) === 1) {
        $branch = rawurlencode((string)($ctx['branch'] ?? 'main'));

        return $repo . '/blob/' . ($branch !== '' ? $branch : 'main') . '/' . ltrim($url, '/');
    }

    return '';
}

/** Parse [label](url "title") / ![alt](url) starting at $pos. */
function pr_md_parse_link(string $s, int $pos): ?array
{
    $len = strlen($s);
    $image = false;
    if ($pos < $len && $s[$pos] === '!') {
        $image = true;
        $pos++;
    }
    if ($pos >= $len || $s[$pos] !== '[') {
        return null;
    }
    $labelStart = $pos + 1;
    $i = $labelStart;
    $depth = 0;
    while ($i < $len) {
        $ch = $s[$i];
        if ($ch === '\\') {
            $i += 2;
            continue;
        }
        if ($ch === '[') {
            $depth++;
        } elseif ($ch === ']') {
            if ($depth === 0) {
                break;
            }
            $depth--;
        }
        $i++;
    }
    if ($i >= $len || $s[$i] !== ']') {
        return null;
    }
    $label = substr($s, $labelStart, $i - $labelStart);
    $j = $i + 1;
    if ($j >= $len || $s[$j] !== '(') {
        return null;
    }
    $j++;
    while ($j < $len && ctype_space($s[$j])) {
        $j++;
    }
    $urlStart = $j;
    if ($j < $len && $s[$j] === '<') {
        $urlStart = ++$j;
        while ($j < $len && $s[$j] !== '>') {
            $j++;
        }
        if ($j >= $len) {
            return null;
        }
        $url = substr($s, $urlStart, $j - $urlStart);
        $j++;
    } else {
        $paren = 0;
        while ($j < $len) {
            $ch = $s[$j];
            if ($ch === '\\') {
                $j += 2;
                continue;
            }
            if ($ch === '(') {
                $paren++;
            } elseif ($ch === ')') {
                if ($paren === 0) {
                    break;
                }
                $paren--;
            } elseif (ctype_space($ch) && $paren === 0) {
                break;
            }
            $j++;
        }
        $url = substr($s, $urlStart, $j - $urlStart);
    }
    while ($j < $len && ctype_space($s[$j])) {
        $j++;
    }
    $title = '';
    if ($j < $len && ($s[$j] === '"' || $s[$j] === "'")) {
        $quote = $s[$j++];
        $titleStart = $j;
        while ($j < $len && $s[$j] !== $quote) {
            $j++;
        }
        $title = substr($s, $titleStart, $j - $titleStart);
        if ($j < $len) {
            $j++;
        }
    }
    while ($j < $len && ctype_space($s[$j])) {
        $j++;
    }
    if ($j >= $len || $s[$j] !== ')') {
        return null;
    }

    return ['image' => $image, 'label' => $label, 'url' => $url, 'title' => $title, 'end' => $j + 1];
}

/** Emphasis inside already-escaped text. */
function pr_md_emphasis(string $escaped): string
{
    $s = $escaped;
    $s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s) ?? $s;
    $s = preg_replace('/__(.+?)__/', '<strong>$1</strong>', $s) ?? $s;
    $s = preg_replace('/~~(.+?)~~/', '<del>$1</del>', $s) ?? $s;
    $s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $s) ?? $s;
    $s = preg_replace('/(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])/', '<em>$1</em>', $s) ?? $s;

    return $s;
}

function pr_md_text(string $text, array $ctx): string
{
    return pr_md_emphasis(pr_md_escape($text));
}

/** Inline Markdown for one line: code spans, links/images, autolinks and emphasis; raw HTML is escaped. */
function pr_md_inline(string $text, array $ctx): string
{
    $out = '';
    $plain = '';
    $len = strlen($text);
    $i = 0;

    $flush = static function () use (&$plain, &$out, $ctx): void {
        if ($plain !== '') {
            $out .= pr_md_text($plain, $ctx);
            $plain = '';
        }
    };

    while ($i < $len) {
        $ch = $text[$i];

        /* code span */
        if ($ch === '`') {
            $run = 1;
            while ($i + $run < $len && $text[$i + $run] === '`') {
                $run++;
            }
            $fence = str_repeat('`', $run);
            $end = strpos($text, $fence, $i + $run);
            if ($end !== false) {
                $flush();
                $code = substr($text, $i + $run, $end - ($i + $run));
                if (strlen($code) > 1 && $code[0] === ' ' && substr($code, -1) === ' ') {
                    $code = substr($code, 1, -1);
                }
                $out .= '<code>' . pr_md_escape($code) . '</code>';
                $i = $end + $run;
                continue;
            }
        }

        /* image or link */
        if ($ch === '!' || $ch === '[') {
            $parsed = pr_md_parse_link($text, $i);
            if ($parsed !== null) {
                $flush();
                $url = pr_md_safe_url($parsed['url'], $ctx);
                $label = (string)$parsed['label'];
                $title = trim((string)$parsed['title']);
                if ($parsed['image'] && $url !== '' && preg_match('#^https?://#i', $url) === 1) {
                    $out .= '<img src="' . pr_md_escape($url) . '" alt="' . pr_md_escape($label) . '"'
                        . ($title !== '' ? ' title="' . pr_md_escape($title) . '"' : '')
                        . ' loading="lazy" referrerpolicy="no-referrer">';
                } elseif ($url !== '') {
                    $out .= '<a href="' . pr_md_escape($url) . '" target="_blank" rel="noopener noreferrer nofollow"'
                        . ($title !== '' ? ' title="' . pr_md_escape($title) . '"' : '') . '>'
                        . pr_md_text($label, $ctx) . '</a>';
                } else {
                    $out .= pr_md_text($label, $ctx);
                }
                $i = (int)$parsed['end'];
                continue;
            }
        }

        /* autolink <https://…> */
        if ($ch === '<' && preg_match('#^<((?:https?://|mailto:)[^>\s]+)>#i', substr($text, $i), $m) === 1) {
            $url = pr_md_safe_url($m[1], $ctx);
            if ($url !== '') {
                $flush();
                $out .= '<a href="' . pr_md_escape($url) . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . pr_md_escape($m[1]) . '</a>';
                $i += strlen($m[0]);
                continue;
            }
        }

        /* bare URL */
        if (($ch === 'h' || $ch === 'H') && preg_match('#^https?://[^\s<>"\'`]+#i', substr($text, $i), $m) === 1) {
            $prev = $i > 0 ? $text[$i - 1] : ' ';
            if (ctype_space($prev) || in_array($prev, ['(', '[', '{'], true)) {
                $url = preg_replace('/[.,;:!?]+$/', '', $m[0]) ?? $m[0];
                $safe = pr_md_safe_url($url, $ctx);
                if ($safe !== '') {
                    $flush();
                    $out .= '<a href="' . pr_md_escape($safe) . '" target="_blank" rel="noopener noreferrer nofollow">'
                        . pr_md_escape($url) . '</a>';
                    $i += strlen($url);
                    continue;
                }
            }
        }

        $plain .= $ch;
        $i++;
    }
    $flush();

    return $out;
}

/** Block Markdown for PR bodies and GitHub comments. HTML in the input is always shown as text. */
function pr_markdown(string $text, array $ctx = []): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? $text;
    $lines = explode("\n", $text);
    $count = count($lines);
    $i = 0;
    $out = '';

    $isBlockStart = static function (string $line): bool {
        return trim($line) === ''
            || preg_match('/^\s*```/', $line) === 1
            || preg_match('/^#{1,6}\s+/', $line) === 1
            || preg_match('/^\s*([-*_])(?:\s*\1){2,}\s*$/', $line) === 1
            || preg_match('/^\s*>/', $line) === 1
            || preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/', $line) === 1;
    };

    while ($i < $count) {
        $line = $lines[$i];

        /* fenced code */
        if (preg_match('/^\s*```\s*([A-Za-z0-9_+#.-]*)\s*$/', $line, $m) === 1) {
            $lang = strtolower($m[1]);
            $i++;
            $code = [];
            while ($i < $count && preg_match('/^\s*```\s*$/', $lines[$i]) !== 1) {
                $code[] = $lines[$i];
                $i++;
            }
            if ($i < $count) {
                $i++;
            }
            $out .= '<pre class="pr-code"><code' . ($lang !== '' ? ' class="language-' . pr_md_escape($lang) . '"' : '')
                . '>' . pr_md_escape(implode("\n", $code)) . "</code></pre>\n";
            continue;
        }

        if (trim($line) === '') {
            $i++;
            continue;
        }

        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m) === 1) {
            $level = min(6, strlen($m[1]) + 1); // body h1 becomes h2; the page owns the only h1
            $out .= '<h' . $level . '>' . pr_md_inline($m[2], $ctx) . '</h' . $level . ">\n";
            $i++;
            continue;
        }

        if (preg_match('/^\s*([-*_])(?:\s*\1){2,}\s*$/', $line) === 1) {
            $out .= "<hr>\n";
            $i++;
            continue;
        }

        /* blockquote */
        if (preg_match('/^\s*>\s?(.*)$/', $line, $m) === 1) {
            $inner = [];
            while ($i < $count && preg_match('/^\s*>\s?(.*)$/', $lines[$i], $mm) === 1) {
                $inner[] = $mm[1];
                $i++;
            }
            $out .= '<blockquote>' . pr_markdown(implode("\n", $inner), $ctx) . "</blockquote>\n";
            continue;
        }

        /* pipe table */
        if (str_contains($line, '|') && $i + 1 < $count
            && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/', $lines[$i + 1]) === 1) {
            $split = static function (string $row): array {
                $row = trim($row);
                $row = preg_replace('/^\|/', '', $row) ?? $row;
                $row = preg_replace('/\|$/', '', $row) ?? $row;
                $cells = preg_split('/(?<!\\\\)\|/', $row) ?: [];
                return array_map(static fn($c) => trim(str_replace('\\|', '|', (string)$c)), $cells);
            };
            $header = $split($line);
            $i += 2;
            $rows = [];
            while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                $rows[] = $split($lines[$i]);
                $i++;
            }
            $out .= '<div class="pr-table-wrap"><table class="pr-table"><thead><tr>';
            foreach ($header as $cell) {
                $out .= '<th>' . pr_md_inline($cell, $ctx) . '</th>';
            }
            $out .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $out .= '<tr>';
                for ($c = 0; $c < count($header); $c++) {
                    $out .= '<td>' . pr_md_inline((string)($row[$c] ?? ''), $ctx) . '</td>';
                }
                $out .= '</tr>';
            }
            $out .= "</tbody></table></div>\n";
            continue;
        }

        /* lists (one level; nested lists are rendered flat) */
        if (preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/', $line) === 1) {
            $ordered = preg_match('/^\s*\d+[.)]\s+/', $line) === 1;
            $items = [];
            while ($i < $count) {
                $cur = $lines[$i];
                if (preg_match('/^\s*(?:[-*+]|\d+[.)])\s+(.*)$/', $cur, $m) === 1) {
                    $items[] = trim($m[1]);
                    $i++;
                    continue;
                }
                if (trim($cur) !== '' && (str_starts_with($cur, '  ') || str_starts_with($cur, "\t")) && $items !== []) {
                    $items[count($items) - 1] .= ' ' . trim($cur);
                    $i++;
                    continue;
                }
                break;
            }
            $tag = $ordered ? 'ol' : 'ul';
            $out .= '<' . $tag . '>';
            foreach ($items as $item) {
                $task = '';
                if (preg_match('/^\[([ xX])\]\s+(.*)$/', $item, $tm) === 1) {
                    $task = $tm[1] === ' ' ? '☐ ' : '☑ ';
                    $item = $tm[2];
                }
                $out .= '<li>' . ($task !== '' ? '<span aria-hidden="true">' . $task . '</span>' : '')
                    . pr_md_inline($item, $ctx) . '</li>';
            }
            $out .= '</' . $tag . ">\n";
            continue;
        }

        /* paragraph */
        $para = [];
        while ($i < $count && !$isBlockStart($lines[$i])) {
            $para[] = $lines[$i];
            $i++;
        }
        if ($para === []) {
            $para[] = $line;
            $i++;
        }
        $out .= '<p>' . implode('<br>', array_map(static fn($l) => pr_md_inline($l, $ctx), $para)) . "</p>\n";
    }

    return $out;
}

/** Render a unified diff patch with line classes; empty/invalid input returns an empty string. */
function pr_diff_html(?string $patch): string
{
    $patch = (string)$patch;
    if (trim($patch) === '') {
        return '';
    }
    $patch = str_replace(["\r\n", "\r"], "\n", $patch);
    $out = '<pre class="pr-diff" tabindex="0">';
    foreach (explode("\n", $patch) as $line) {
        $cls = '';
        if (str_starts_with($line, '+++') || str_starts_with($line, '---')) {
            $cls = 'pr-diff-meta';
        } elseif (str_starts_with($line, '@@')) {
            $cls = 'pr-diff-hunk';
        } elseif (str_starts_with($line, '+')) {
            $cls = 'pr-diff-add';
        } elseif (str_starts_with($line, '-')) {
            $cls = 'pr-diff-del';
        } elseif (str_starts_with($line, '\\')) {
            $cls = 'pr-diff-meta';
        }
        $out .= '<span' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>'
            . pr_md_escape($line === '' ? ' ' : $line) . "</span>\n";
    }

    return $out . '</pre>';
}
