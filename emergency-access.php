<?php
declare(strict_types=1);

/**
 * Owner-configured emergency administrator access (see inc/emergency-access.php).
 *
 * This page is intentionally unlinked, plain, no-store and noindex. It does not exist for
 * visitors until the operator arms it from the server with tools-emergency-access.php.
 */

if (PHP_SAPI === 'cli') {
    fwrite(STDERR, "Web only.\n");
    exit(1);
}

require __DIR__ . '/inc/bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$ip = (string)client_ip();

if (!emergency_access_active() || !emergency_access_ip_allowed($ip)) {
    emergency_access_audit('emergency_access_denied', 'inactive or address not allowed: ' . $ip);
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "404 Not Found\n";
    exit;
}

fd_start_session();
$error  = '';
$status = 200;
$key    = emergency_access_attempt_key();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    if (emergency_access_throttled($key)) {
        $status = 429;
        $error  = 'Too many attempts. Try again later.';
        emergency_access_audit('emergency_access_denied', 'throttled from ' . $ip);
    } else {
        $accessKey = trim((string)($_POST['access_key'] ?? ''));
        $totpCode  = preg_replace('/\D+/', '', (string)($_POST['totp_code'] ?? '')) ?? '';
        $admin     = emergency_access_admin();
        $hash      = (string)setting('emergency_access_key_hash', '');
        $secret    = (string)setting('emergency_access_totp_secret', '');
        $keyOk     = $admin !== null && $hash !== '' && password_verify($accessKey, $hash);
        $totpOk    = $secret !== '' && function_exists('totp_verify') && totp_verify($secret, $totpCode);
        if ($keyOk && $totpOk && $admin !== null) {
            record_portal_attempt($key, true);
            emergency_access_complete($admin);
        }
        record_portal_attempt($key, false);
        emergency_access_audit('emergency_access_denied', 'invalid credentials from ' . $ip);
        $status = 403;
        $error  = 'Access denied.';
    }
}

http_response_code($status);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Emergency access</title>
</head>
<body>
<h1>Emergency access</h1>
<?php if ($error !== ''): ?><p><strong><?= h($error) ?></strong></p><?php endif; ?>
<form method="post" action="">
<?= csrf_field() ?>
<p><label for="access_key">Access key</label><br>
<input type="password" id="access_key" name="access_key" autocomplete="off" autocapitalize="none" spellcheck="false" required></p>
<p><label for="totp_code">Authenticator code</label><br>
<input type="text" id="totp_code" name="totp_code" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" required></p>
<p><input type="submit" value="Enter"></p>
</form>
</body>
</html>
