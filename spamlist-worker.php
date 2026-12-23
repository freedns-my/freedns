<?php
declare(strict_types=1);

/**
 * SpamList upload queue worker (CLI only).
 *
 * Run once a minute from cron:
 *   * * * * * /www/server/php/82/bin/php /www/wwwroot/freedns.my/spamlist-worker.php 10
 *
 * The lock below prevents overlapping runs while SpamList is slow. Admin suspensions only
 * enqueue rows, so a slow SpamList API can never block or time out an admin request again.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/inc/bootstrap.php';

if (!function_exists('spamlist_process_queue')) {
    fwrite(STDERR, "SpamList helper is not loaded.\n");
    exit(1);
}

$lockPath = sys_get_temp_dir() . '/fd_spamlist_worker.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo date('c') . " worker busy\n";
    exit(0);
}

$limit = isset($argv[1]) ? (int)$argv[1] : 10;
$result = spamlist_process_queue($limit);
echo date('c') . ' ' . json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";

flock($lock, LOCK_UN);
fclose($lock);
