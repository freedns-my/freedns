<?php
declare(strict_types=1);

/**
 * freedns.my - owner-configured emergency administrator access.
 *
 * This is a deliberately narrow recovery path for the rare case where the normal admin entry,
 * sign-in or second factor cannot be used. It is OFF by default and has no built-in credential:
 * the owner must arm it from the server with tools-emergency-access.php, which shows a one-time
 * access key and an authenticator secret. The page is not linked anywhere, answers 404 when it
 * is not armed (or from an address outside the allowlist), and signs the owner into the normal
 * back office, where every existing permission and audit rule applies.
 *
 * Controls: bcrypt-hashed access key, independent TOTP second factor, required IP/CIDR allowlist,
 * a short expiry, single-use by default, CSRF, throttled attempts, no-store/noindex headers and
 * an audit entry for every attempt. It stays reachable when the public site is in holding mode,
 * a flood block or the public blocklist, because it has its own credential gate.
 */

function emergency_access_ips(): array
{
    $raw = preg_split('/[\r\n,;]+/', (string)setting('emergency_access_ips', '')) ?: [];
    $out = [];
    foreach ($raw as $entry) {
        $entry = trim((string)$entry);
        if ($entry !== '' && emergency_access_valid_ip_entry($entry)) {
            $out[$entry] = true;
        }
    }

    return array_keys($out);
}

function emergency_access_valid_ip_entry(string $entry): bool
{
    $entry = trim($entry);
    if ($entry === '') {
        return false;
    }
    [$ip, $bits] = array_pad(explode('/', $entry, 2), 2, null);
    $ip = trim((string)$ip);
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    if ($bits !== null) {
        $bits = trim((string)$bits);
        $max  = str_contains($ip, ':') ? 128 : 32;
        if ($bits === '' || !ctype_digit($bits) || (int)$bits < 1 || (int)$bits > $max) {
            return false;
        }
    }

    return true;
}

function emergency_access_ip_allowed(string $ip): bool
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    foreach (emergency_access_ips() as $entry) {
        if (strcasecmp($ip, $entry) === 0) {
            return true;
        }
        if (str_contains($entry, '/') && function_exists('flood_ip_matches') && flood_ip_matches($ip, $entry)) {
            return true;
        }
    }

    return false;
}

function emergency_access_admin(): ?array
{
    $id = (int)setting('emergency_access_admin_id', 0);
    if ($id <= 0) {
        return null;
    }
    try {
        $admin = db_one('SELECT * FROM admins WHERE id = ? LIMIT 1', [$id]);
    } catch (Throwable $e) {
        return null;
    }
    if ($admin === null || (int)($admin['is_owner'] ?? 0) !== 1) {
        return null;
    }

    return $admin;
}

function emergency_access_reusable(): bool
{
    return setting_bool('emergency_access_reusable', false);
}

function emergency_access_active(): bool
{
    if (!setting_bool('emergency_access_enabled', false)) {
        return false;
    }
    if (trim((string)setting('emergency_access_key_hash', '')) === ''
        || trim((string)setting('emergency_access_totp_secret', '')) === '') {
        return false;
    }
    if (emergency_access_admin() === null || emergency_access_ips() === []) {
        return false;
    }
    if (!emergency_access_reusable() && trim((string)setting('emergency_access_used_at', '')) !== '') {
        return false;
    }
    $expires = trim((string)setting('emergency_access_expires_at', ''));
    if ($expires === '') {
        return false;
    }
    $ts = strtotime($expires);

    return $ts !== false && $ts > time();
}

function emergency_access_attempt_key(): string
{
    return 'emergency:' . substr(hash('sha256', 'emergency-admin|' . client_ip()), 0, 24);
}

function emergency_access_throttled(string $key): bool
{
    $cutoff = date('Y-m-d H:i:s', time() - 900);
    try {
        $failures = (int)db_value(
            'SELECT COUNT(*) FROM login_attempts
              WHERE success = 0 AND created_at > ? AND username = ?',
            [$cutoff, $key],
            0
        );
    } catch (Throwable $e) {
        return false;
    }

    return $failures >= 8;
}

function emergency_access_audit(string $action, string $detail): void
{
    try {
        log_action($action, 'settings', null, mb_substr($detail, 0, 500, 'UTF-8'));
    } catch (Throwable $e) {
        // The gate must stay deterministic even if the audit table is unavailable.
    }
}

/** Sign the configured owner into the normal back office and consume the credential. */
function emergency_access_complete(array $admin): void
{
    $id       = (int)$admin['id'];
    $reusable = emergency_access_reusable();
    fd_start_session();
    session_regenerate_id(true);
    $_SESSION['admin_id']      = $id;
    $_SESSION['fd_csrf']       = bin2hex(random_bytes(32));
    $_SESSION['fd_totp_done_admin'] = $id;
    unset($_SESSION['fd_logout_token'], $_SESSION['fd_emergency_access_used']);
    admin_gate_open($id);
    $GLOBALS['FD_ADMIN'] = $admin;

    db_query('UPDATE admins SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [client_ip(), $id]);
    $now = date('Y-m-d H:i:s');
    if ($reusable) {
        set_setting('emergency_access_last_used_at', $now);
    } else {
        set_setting('emergency_access_enabled', '0');
        set_setting('emergency_access_used_at', $now);
    }
    log_action(
        'emergency_login',
        'admin',
        $id,
        'Emergency access used from ' . client_ip()
            . ' (' . ($reusable ? 'reusable credential' : 'single-use credential consumed') . ')'
    );
    flash('Signed in through emergency access. Review the audit log and disable or replace the emergency credential when you are back in.', 'ok');
    redirect('admin/index.php');
}
