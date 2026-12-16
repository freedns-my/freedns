<?php
declare(strict_types=1);

/**
 * freedns.my - do the holding page and the rate limiter still work?
 *
 * Run from the shell:
 *   sudo -u www /www/server/php/81/bin/php tools-hold-flood-check.php
 *
 * It checks the tables, the functions, and the settings, then does ONE real rate-limit test with a
 * made-up address that can never collide with a visitor. Nothing is deleted and nothing is mailed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

function row(string $label, string $value): void
{
    printf("%-38s %s\n", $label, $value);
}

echo "=== holding page and rate limits ===\n\n";

/* ---------------- tables ---------------- */
echo "1) tables\n";
foreach (['hold_events', 'rate_limits'] as $table) {
    $exists = false;
    try {
        $exists = db_one(
            'SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table]
        ) !== null;
    } catch (Throwable $e) {
        $exists = false;
    }
    $rows = 0;
    if ($exists) {
        try {
            $rows = (int)db_value('SELECT COUNT(*) FROM ' . $table, [], 0);
        } catch (Throwable $e) {
            $rows = -1;
        }
    }
    row('   ' . $table, ($exists ? 'exists' : 'MISSING - import the matching upgrade-*.sql') . ', ' . $rows . ' row(s)');
}

/* ---------------- functions ---------------- */
echo "\n2) functions\n";
foreach (['hold_make_code', 'flood_check', 'flood_record', 'client_ip', 'page_header', 'page_footer'] as $fn) {
    row('   ' . $fn, function_exists($fn) ? 'defined' : 'MISSING');
}

/* ---------------- settings ---------------- */
echo "\n3) settings\n";
foreach (['hold_enabled', 'flood_enabled', 'flood_per_minute', 'flood_block_minutes'] as $key) {
    row('   ' . $key, (string)setting($key, '(not set - using the code default)'));
}

/* ---------------- the holding page, really ---------------- */
echo "\n4) holding page\n";
$code = function_exists('hold_make_code') ? hold_make_code() : '(no function)';
row('   code generator', (string)$code);
if (strlen((string)$code) >= 8) {
    try {
        db_query(
            'INSERT INTO hold_events (code, reason, ip, created_at) VALUES (?, ?, ?, NOW())',
            [(string)$code, 'selftest', '127.0.0.1']
        );
        row('   write to hold_events', 'OK');
        db_query('DELETE FROM hold_events WHERE code = ?', [(string)$code]);
        row('   cleanup', 'OK');
    } catch (Throwable $e) {
        row('   write to hold_events', 'FAILED: ' . $e->getMessage());
    }
}

/* ---------------- the rate limiter, really ---------------- */
echo "\n5) rate limiter\n";
$testIp = '203.0.113.' . mt_rand(2, 250);   // TEST-NET-3: never a real visitor
row('   test address', $testIp);
if (function_exists('flood_check')) {
    try {
        $before = flood_check($testIp);
        row('   first call', is_array($before) ? json_encode($before) : (string)$before);
        for ($i = 0; $i < 5; $i++) {
            if (function_exists('flood_record')) {
                flood_record($testIp);
            }
        }
        $after = flood_check($testIp);
        row('   after 5 hits', is_array($after) ? json_encode($after) : (string)$after);
        try {
            db_query('DELETE FROM rate_limits WHERE ip = ? OR ip_text = ?', [$testIp, $testIp]);
            row('   cleanup', 'OK');
        } catch (Throwable $e) {
            row('   cleanup', 'manual: DELETE FROM rate_limits WHERE ip = ' . $testIp);
        }
    } catch (Throwable $e) {
        row('   flood_check', 'FAILED: ' . $e->getMessage());
    }
} else {
    row('   flood_check', 'MISSING function');
}

echo "\n=== done. Nothing else was changed. ===\n";
