<?php
declare(strict_types=1);

/**
 * freedns.my - optional two-factor authentication (RFC 6238, TOTP).
 *
 * An account may switch it on for itself; nobody is forced. A secret is stored only after the account has
 * confirmed one code from it, so a half-finished setup can never lock anybody out, and switching it off
 * needs a current code. No QR image is produced: the secret and an otpauth:// address are printed, which
 * every authenticator app accepts by hand.
 */

const FD_TOTP_PERIOD = 30;
const FD_TOTP_DIGITS = 6;

function totp_columns_ready(): bool
{
    if (isset($GLOBALS['FD_TOTP_COLS'])) {
        return (bool)$GLOBALS['FD_TOTP_COLS'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM users LIKE 'totp_secret'") !== null
            && db_one("SHOW COLUMNS FROM admins LIKE 'totp_secret'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_TOTP_COLS'] = $ready;

    return $ready;
}

function totp_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits     = '';
    foreach (str_split($data) as $char) {
        $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }

    return $out;
}

function totp_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret   = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
    $bits     = '';
    foreach (str_split($secret) as $char) {
        $index = strpos($alphabet, $char);
        if ($index === false) {
            continue;
        }
        $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $out .= chr(bindec($chunk));
        }
    }

    return $out;
}

/** A fresh secret (20 random bytes, base32 - what authenticator apps expect). */
function totp_secret_new(): string
{
    return totp_base32_encode(random_bytes(20));
}

function totp_code(string $secret, ?int $slice = null): string
{
    $slice = $slice ?? (int)floor(time() / FD_TOTP_PERIOD);
    $key   = totp_base32_decode($secret);
    $hash  = hash_hmac('sha1', pack('N*', 0) . pack('N*', $slice), $key, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $part   = substr($hash, $offset, 4);
    $value  = unpack('N', $part)[1] & 0x7FFFFFFF;

    return str_pad((string)($value % (10 ** FD_TOTP_DIGITS)), FD_TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/** True when the code matches now, one step before or one step after (clock drift). */
function totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if ($secret === '' || strlen($code) !== FD_TOTP_DIGITS) {
        return false;
    }
    $now = (int)floor(time() / FD_TOTP_PERIOD);
    for ($step = -$window; $step <= $window; $step++) {
        if (hash_equals(totp_code($secret, $now + $step), $code)) {
            return true;
        }
    }

    return false;
}

function totp_uri(string $account, string $secret): string
{
    $issuer = (string)setting('site_title', 'freedns.my');
    $label  = rawurlencode($issuer . ':' . $account);

    return 'otpauth://totp/' . $label . '?secret=' . $secret
        . '&issuer=' . rawurlencode($issuer) . '&digits=' . FD_TOTP_DIGITS . '&period=' . FD_TOTP_PERIOD;
}

/* ------------------------------------------------------------------ *
 * The account of the visitor (console)                                *
 * ------------------------------------------------------------------ */

function totp_user_secret(array $user): string
{
    return trim((string)($user['totp_secret'] ?? ''));
}

function totp_user_on(array $user): bool
{
    return totp_user_secret($user) !== '' && trim((string)($user['totp_at'] ?? '')) !== '';
}

function totp_user_enable(int $userId, string $secret): bool
{
    $changed = db_query("UPDATE users SET totp_secret = ?, totp_at = NOW() WHERE id = ?
        AND (totp_secret IS NULL OR totp_secret = '' OR totp_at IS NULL) AND status <> 'suspended'",
        [$secret, $userId]);
    if ($changed->rowCount() !== 1) {
        return false;
    }
    log_action('totp_enabled', 'user', $userId, 'Two-factor authentication switched on');
    unset($GLOBALS['FD_CURRENT_USER']);
    return true;
}

function totp_user_disable(int $userId, ?string $expectedSecret = null): bool
{
    $pdo = db();
    try {
        $hasRecovery = function_exists('totp_recovery_ready') && totp_recovery_ready();
        $pdo->beginTransaction();
        $params = [$userId];
        $expected = '';
        if ($expectedSecret !== null) {
            $expected = ' AND BINARY totp_secret = ?';
            $params[] = $expectedSecret;
        }
        $changed = db_query("UPDATE users SET totp_secret = NULL, totp_at = NULL
            WHERE id = ? AND status <> 'suspended' AND totp_at IS NOT NULL$expected", $params);
        if ($changed->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        if ($hasRecovery) {
            db_query('DELETE FROM totp_recovery_codes WHERE user_id = ?', [$userId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
    log_action('totp_disabled', 'user', $userId, 'Two-factor authentication switched off');
    unset($GLOBALS['FD_CURRENT_USER']);
    return true;
}

/* ------------------------------------------------------------------ *
 * The account of the operator (back office)                           *
 * ------------------------------------------------------------------ */

function totp_admin_on(array $admin): bool
{
    return trim((string)($admin['totp_secret'] ?? '')) !== '' && trim((string)($admin['totp_at'] ?? '')) !== '';
}

function totp_admin_enable(int $adminId, string $secret): void
{
    db_query('UPDATE admins SET totp_secret = ?, totp_at = NOW() WHERE id = ?', [$secret, $adminId]);
    log_action('totp_enabled', 'admin', $adminId, 'Two-factor authentication switched on');
}

function totp_admin_disable(int $adminId): void
{
    db_query('UPDATE admins SET totp_secret = NULL, totp_at = NULL WHERE id = ?', [$adminId]);
    log_action('totp_disabled', 'admin', $adminId, 'Two-factor authentication switched off');
}

/* ------------------------------------------------------------------ *
 * The pending step of a sign-in                                       *
 * ------------------------------------------------------------------ */

/** After the password was accepted: remember who is half way in and ask for the code. */
function totp_pending_start(string $kind, int $id): void
{
    fd_start_session();
    $_SESSION['fd_totp_kind'] = $kind;
    $_SESSION['fd_totp_id']   = $id;
    $_SESSION['fd_totp_at']   = time();
}

function totp_pending_kind(): string
{
    fd_start_session();
    $kind = (string)($_SESSION['fd_totp_kind'] ?? '');
    $at   = (int)($_SESSION['fd_totp_at'] ?? 0);

    return ($at > 0 && (time() - $at) < 600) ? $kind : '';
}

function totp_pending_id(): int
{
    fd_start_session();

    return (int)($_SESSION['fd_totp_id'] ?? 0);
}

function totp_pending_clear(): void
{
    fd_start_session();
    unset($_SESSION['fd_totp_kind'], $_SESSION['fd_totp_id'], $_SESSION['fd_totp_at']);
}

/** True once this session has already given the code of that account. */
function totp_session_passed(string $kind, int $id): bool
{
    fd_start_session();

    return (int)($_SESSION['fd_totp_done_' . $kind] ?? 0) === $id;
}

/** A bounded attempt window per pending identity and address, separate from password entry. */
function totp_attempt_key(string $kind, int $id): string
{
    return portal_key('second-factor-' . $kind, $id . '|' . client_ip());
}

function totp_may_attempt(string $key): bool
{
    return (int)db_value('SELECT COUNT(*) FROM login_attempts
        WHERE username = ? AND success = 0 AND created_at > ?', [$key, login_window_cutoff()], 0) < 5;
}

/** The account that is waiting for its code, or null. */
function totp_pending_user(): ?array
{
    if (totp_pending_kind() !== 'user' || !totp_columns_ready()) {
        return null;
    }

    $user = current_user();
    return $user !== null && (int)$user['id'] === totp_pending_id() && totp_user_on($user) ? $user : null;
}

function totp_pending_admin(): ?array
{
    if (totp_pending_kind() !== 'admin' || !totp_columns_ready()) {
        return null;
    }

    $admin = current_admin();
    return $admin !== null && (int)$admin['id'] === totp_pending_id() && totp_admin_on($admin) ? $admin : null;
}

/**
 * Enforce the second factor for every browser-session endpoint, before its own code runs.
 *
 * Password login (and the OAuth sign-in helpers) establish FD_USER_SESSION after the first factor.
 * A page that calls current_user() directly - reviews, ratings, chat, advertisements, account-linking
 * callbacks - used to skip the console guard while TOTP was still pending.  This bootstrap-level gate
 * closes that whole class: only the second-factor page, sign-out/password-recovery pages and stateless
 * bearer-token endpoints are exempt.  The admin area has its own require_admin/TOTP gate.
 */
function fd_totp_pending_guard(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === '' || str_contains($script, '/admin/')) {
        return;
    }
    $lang = '(?:zh|zh-hant|ja|ko|ms)/';
    if (preg_match(
        '#^/(?:' . $lang . ')?(?:'
        . 'totp\.php'
        . '|account/(?:login|logout|forgot|reset|verify)\.php'
        . '|api\.php'
        . '|oauth/(?:token|userinfo)\.php'
        . '|open/v1/.+'
        . ')$#i',
        $script
    ) === 1) {
        return;
    }
    if (!function_exists('user_session_available') || !user_session_available()) {
        return;
    }
    $user = current_user();
    if ($user === null) {
        return;
    }

    // Handles both the pending TOTP step and the e-mail blocklist used by the console.
    console_session_guard($user, true);
}
