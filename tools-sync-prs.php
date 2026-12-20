<?php
declare(strict_types=1);

/**
 * freedns.my - refresh the mirrored GitHub pull requests for /prs.php.
 *
 *   php tools-sync-prs.php                    refresh the list if stale and up to 1 stale detail
 *   php tools-sync-prs.php --list-only        only refresh the PR list
 *   php tools-sync-prs.php --details=2        refresh up to 2 stale details
 *   php tools-sync-prs.php --pr=2435          refresh one PR detail (and the list)
 *   php tools-sync-prs.php --force            ignore cache TTLs (still uses the API rate budget)
 *
 * Cron suggestion (every 10 minutes): one list refresh plus one incremental detail fill per run;
 * a PR page opened by a visitor fetches its own detail on demand. A public repository works without
 * a token. If the repository is private or the public API limit is reached, set the optional
 * `pr_github_token` (or `star_token`) setting to a read-only GitHub token.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$listOnly = false;
$details  = 1;
$onlyPr   = 0;
$force    = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--list-only') {
        $listOnly = true;
    } elseif ($arg === '--force') {
        $force = true;
    } elseif (str_starts_with($arg, '--details=')) {
        $details = max(0, min(20, (int)substr($arg, 10)));
    } elseif (str_starts_with($arg, '--pr=')) {
        $onlyPr = max(0, (int)substr($arg, 5));
    }
}

if (!pr_tables_ready()) {
    fwrite(STDERR, "The PR tables are missing; import upgrade-prs.sql first.\n");
    exit(2);
}

$out = ['list' => null, 'detail' => null, 'batch' => null];
$ok = true;

if ($onlyPr > 0) {
    $out['list'] = pr_sync_list($force);
    if (empty($out['list']['ok'])) {
        $ok = false;
    }
    $out['detail'] = pr_sync_detail($onlyPr, true);
    if (empty($out['detail']['ok'])) {
        $ok = false;
    }
} else {
    $out['list'] = pr_sync_list($force);
    if (empty($out['list']['ok'])) {
        $ok = false;
    }
    if (!$listOnly && $details > 0) {
        $out['batch'] = pr_sync_details_batch($details, $force);
        if (empty($out['batch']['ok'])) {
            $ok = false;
        }
    }
}

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($ok ? 0 : 1);
