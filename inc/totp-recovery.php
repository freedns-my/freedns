<?php
declare(strict_types=1);

/**
 * freedns.my - one-time recovery codes for TOTP.
 *
 * Codes are shown once when two-factor authentication is enabled or regenerated. Only hashes are
 * stored; each code unlocks one sign-in and is marked used afterwards.
 */

function totp_recovery_ready(): bool
{
    if (isset($GLOBALS['FD_TOTP_RECOVERY'])) {
        return (bool)$GLOBALS['FD_TOTP_RECOVERY'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'totp_recovery_codes'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_TOTP_RECOVERY'] = $ready;

    return $ready;
}

function totp_recovery_normalize(string $code): string
{
    return strtoupper((string)preg_replace('/[^A-Z0-9]/i', '', trim($code)));
}

/** @return string[] the plaintext codes, shown only once by the caller */
function totp_recovery_generate(int $userId, int $count = 10, ?string $expectedSecret = null): array
{
    if (!totp_recovery_ready() || $userId <= 0) {
        return [];
    }
    $count = max(1, min(20, $count));
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $codes[] = 'RC-' . implode('-', str_split(strtoupper(bin2hex(random_bytes(10))), 4));
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $owner = db_one('SELECT totp_secret, totp_at, status FROM users WHERE id = ? FOR UPDATE', [$userId]);
        if ($owner === null || !totp_user_on($owner) || $owner['status'] === 'suspended'
            || ($expectedSecret !== null && !hash_equals((string)$owner['totp_secret'], $expectedSecret))) {
            $pdo->rollBack();
            return [];
        }
        // Only replace the old generation if the entire new set can be saved.
        db_query('DELETE FROM totp_recovery_codes WHERE user_id = ?', [$userId]);
        foreach ($codes as $code) {
            db_query('INSERT INTO totp_recovery_codes (user_id, code_hash, used_at, created_at)
                VALUES (?, ?, NULL, NOW())', [$userId, hash('sha256', totp_recovery_normalize($code))]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [];
    }
    log_action('totp_recovery_generated', 'user', $userId, count($codes) . ' recovery code(s)');
    return $codes;
}

/** Consume one recovery code for this user. */
function totp_recovery_consume(int $userId, string $code): bool
{
    if (!totp_recovery_ready() || $userId <= 0) {
        return false;
    }
    $canonical = totp_recovery_normalize($code);
    if (strlen($canonical) < 8) {
        return false;
    }
    $stmt = db_query(
        'UPDATE totp_recovery_codes SET used_at = NOW()
          WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
        [$userId, hash('sha256', $canonical)]
    );
    if ($stmt->rowCount() < 1) {
        return false;
    }
    log_action('totp_recovery_used', 'user', $userId, 'A recovery code was used for sign-in');

    return true;
}

function totp_recovery_remaining(int $userId): int
{
    if (!totp_recovery_ready() || $userId <= 0) {
        return 0;
    }
    try {
        return (int)db_value('SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = ? AND used_at IS NULL',
            [$userId], 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function totp_recovery_clear(int $userId): void
{
    if (!totp_recovery_ready() || $userId <= 0) {
        return;
    }
    try {
        db_query('DELETE FROM totp_recovery_codes WHERE user_id = ?', [$userId]);
    } catch (Throwable $e) {
        // never block disabling 2FA
    }
}
