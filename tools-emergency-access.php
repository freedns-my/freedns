<?php
declare(strict_types=1);

/**
 * freedns.my - arm, inspect or disarm the owner emergency administrator entrance.
 *
 * CLI only. Everything is off until this tool is run; no credential is built into the code.
 *
 *   php tools-emergency-access.php enable --ips="203.0.113.7,2001:db8::/32" --minutes=30
 *   php tools-emergency-access.php enable --ips="203.0.113.7" --admin=admin --reusable
 *   php tools-emergency-access.php status
 *   php tools-emergency-access.php disable
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

function emergency_cli_option(array $argv, string $name): ?string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--' . $name . '=')) {
            return substr($arg, strlen($name) + 3);
        }
    }

    return null;
}

function emergency_cli_fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$command = strtolower(trim((string)($argv[1] ?? 'status')));

if ($command === 'enable') {
    $rawIps = (string)(emergency_cli_option($argv, 'ips') ?? '');
    $ips = [];
    foreach (preg_split('/[\s,;]+/', $rawIps) ?: [] as $entry) {
        $entry = trim((string)$entry);
        if ($entry === '') {
            continue;
        }
        if (!emergency_access_valid_ip_entry($entry)) {
            emergency_cli_fail('Invalid IP/CIDR entry: ' . $entry);
        }
        $ips[$entry] = true;
    }
    $ips = array_keys($ips);
    if ($ips === []) {
        emergency_cli_fail('--ips is required (comma-separated IPs or CIDRs; the entrance is never open to every address).');
    }

    $minutesRaw = emergency_cli_option($argv, 'minutes') ?? '30';
    if (!ctype_digit($minutesRaw) || (int)$minutesRaw < 1 || (int)$minutesRaw > 1440) {
        emergency_cli_fail('--minutes must be between 1 and 1440.');
    }
    $minutes = (int)$minutesRaw;
    $reusable = in_array('--reusable', $argv, true);

    $ref = trim((string)(emergency_cli_option($argv, 'admin') ?? ''));
    if ($ref === '') {
        $admin = db_one('SELECT * FROM admins WHERE is_owner = 1 ORDER BY id ASC LIMIT 1');
    } elseif (ctype_digit($ref)) {
        $admin = db_one('SELECT * FROM admins WHERE id = ? LIMIT 1', [(int)$ref]);
    } else {
        $admin = db_one('SELECT * FROM admins WHERE username = ? LIMIT 1', [$ref]);
    }
    if ($admin === null || (int)($admin['is_owner'] ?? 0) !== 1) {
        emergency_cli_fail('The emergency entrance can only sign in as an existing owner administrator (use --admin=<owner username or id>).');
    }

    $accessKey = bin2hex(random_bytes(24)); // 192 bits; shown once, stored only as a password_hash.
    $secret    = totp_secret_new();
    $expires   = date('Y-m-d H:i:s', time() + $minutes * 60);
    $now       = date('Y-m-d H:i:s');

    set_setting('emergency_access_enabled', '1');
    set_setting('emergency_access_admin_id', (string)(int)$admin['id']);
    set_setting('emergency_access_key_hash', password_hash($accessKey, PASSWORD_DEFAULT));
    set_setting('emergency_access_totp_secret', $secret);
    set_setting('emergency_access_ips', implode("\n", $ips));
    set_setting('emergency_access_expires_at', $expires);
    set_setting('emergency_access_reusable', $reusable ? '1' : '0');
    set_setting('emergency_access_created_at', $now);
    set_setting('emergency_access_used_at', '');
    set_setting('emergency_access_last_used_at', '');
    log_action(
        'emergency_access_issued',
        'admin',
        (int)$admin['id'],
        'Emergency access issued for owner ' . (string)$admin['username'] . '; expires ' . $expires
            . '; addresses ' . implode(', ', $ips) . '; ' . ($reusable ? 'reusable' : 'single-use')
    );

    $base = function_exists('app_base_url') ? rtrim((string)app_base_url(), '/') : '';
    echo "Emergency access armed.\n\n";
    echo "URL:            " . $base . "/emergency-access.php\n";
    echo "Owner account:  " . (string)$admin['username'] . " (#" . (int)$admin['id'] . ")\n";
    echo "Access key:     " . $accessKey . "   (shown once; only its hash is stored)\n";
    echo "TOTP secret:    " . $secret . "\n";
    echo "TOTP URI:       " . totp_uri('emergency', $secret) . "\n";
    echo "Allowed IPs:    " . implode(', ', $ips) . "\n";
    echo "Expires:        " . $expires . " (" . $minutes . " minutes)\n";
    echo "Credential use: " . ($reusable ? 'reusable until expiry' : 'single-use (disarmed automatically after a successful sign-in)') . "\n\n";
    echo "Open the URL, enter the access key and current 6-digit authenticator code. The page is unlinked and returns 404 while unarmed or from another address.\n";
    echo "Disarm: php tools-emergency-access.php disable\n";
    exit(0);
}

if ($command === 'disable') {
    set_setting('emergency_access_enabled', '0');
    set_setting('emergency_access_key_hash', '');
    set_setting('emergency_access_totp_secret', '');
    set_setting('emergency_access_admin_id', '0');
    set_setting('emergency_access_ips', '');
    set_setting('emergency_access_expires_at', '');
    set_setting('emergency_access_reusable', '0');
    set_setting('emergency_access_disabled_at', date('Y-m-d H:i:s'));
    log_action('emergency_access_disabled', 'settings', null, 'Emergency access disarmed from CLI');
    echo "Emergency access disarmed and its credential material cleared.\n";
    exit(0);
}

if ($command === 'status') {
    $adminId = (int)setting('emergency_access_admin_id', 0);
    $admin   = $adminId > 0 ? db_one('SELECT id, username, is_owner FROM admins WHERE id = ? LIMIT 1', [$adminId]) : null;
    echo "enabled:      " . (setting_bool('emergency_access_enabled', false) ? 'yes' : 'no') . "\n";
    echo "armed/active: " . (emergency_access_active() ? 'yes' : 'no') . "\n";
    echo "owner admin:  " . ($admin !== null ? (string)$admin['username'] . ' (#' . (int)$admin['id'] . ')' : '-') . "\n";
    echo "allowed IPs:  " . (emergency_access_ips() === [] ? '-' : implode(', ', emergency_access_ips())) . "\n";
    echo "expires:      " . (string)(setting('emergency_access_expires_at', '') ?: '-') . "\n";
    echo "reusable:     " . (emergency_access_reusable() ? 'yes' : 'no') . "\n";
    echo "created:      " . (string)(setting('emergency_access_created_at', '') ?: '-') . "\n";
    echo "used:         " . (string)(setting('emergency_access_used_at', '') ?: '-') . "\n";
    echo "last used:    " . (string)(setting('emergency_access_last_used_at', '') ?: '-') . "\n";
    echo "secret material is never printed by status.\n";
    exit(0);
}

echo "Usage:\n";
echo "  php tools-emergency-access.php enable --ips=\"IP[,IP|CIDR...]\" [--minutes=30] [--admin=owner] [--reusable]\n";
echo "  php tools-emergency-access.php status\n";
echo "  php tools-emergency-access.php disable\n";
exit($command === 'help' || $command === '--help' ? 0 : 1);
