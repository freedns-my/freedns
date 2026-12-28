<?php
declare(strict_types=1);

/**
 * freedns.my - password changes that need the registered mailbox.
 *
 * A signed-in holder who already has a password must confirm the change from the registration
 * address. Accounts that have never had a local password (GitHub/NodeLoc only) can set one directly.
 */

function password_change_table_ready(): bool
{
    if (isset($GLOBALS['FD_PASSWORD_CHANGES'])) {
        return (bool)$GLOBALS['FD_PASSWORD_CHANGES'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'password_changes'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_PASSWORD_CHANGES'] = $ready;

    return $ready;
}

function password_change_normalize_token(string $token): string
{
    return trim($token);
}

function password_change_lookup(string $token): ?array
{
    $token = password_change_normalize_token($token);
    if ($token === '' || !password_change_table_ready()) {
        return null;
    }
    return db_one('SELECT * FROM password_changes WHERE token_hash = ? AND expires_at > NOW() LIMIT 1',
        [hash('sha256', $token)]);
}

/**
 * Start a password change: verify the current password, keep only a hash of the proposed new password
 * and mail a confirmation link to the registered address.
 *
 * @return array{ok:bool,error:string}
 */
function password_change_request(array $user, string $current, string $new, string $confirm): array
{
    if (!password_change_table_ready()) {
        return ['ok' => false, 'error' => 'schema'];
    }
    if (!user_has_password($user)) {
        return ['ok' => false, 'error' => 'no_password'];
    }
    if (!password_verify($current, (string)$user['password_hash'])) {
        return ['ok' => false, 'error' => 'current'];
    }
    if ($new !== $confirm) {
        return ['ok' => false, 'error' => 'mismatch'];
    }
    $problem = password_problem($new, (string)$user['username'], (string)$user['email']);
    if ($problem !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    if (password_verify($new, (string)$user['password_hash'])) {
        return ['ok' => false, 'error' => 'same'];
    }

    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    $newHash = password_hash($new, PASSWORD_DEFAULT);
    $pdo = db();
    $id = (int)$user['id'];
    try {
        $pdo->beginTransaction();
        // Serialize credential writes on the account, then recheck the snapshot used above.
        $fresh = db_one('SELECT email_lower, password_hash, status FROM users WHERE id = ? FOR UPDATE', [$id]);
        if ($fresh === null || $fresh['status'] === 'suspended' || $fresh['email_lower'] !== $user['email_lower']
            || !hash_equals((string)$fresh['password_hash'], (string)$user['password_hash'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'current'];
        }
        db_query('DELETE FROM password_changes WHERE user_id = ?', [$id]);
        db_query(
            'INSERT INTO password_changes (user_id, token_hash, password_hash, expires_at, created_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), NOW())',
            [$id, $hash, $newHash]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'save'];
    }

    $site = (string)setting('site_title', 'freedns.my');
    $previous = lang_switch((string)($user['language'] ?? 'en'));
    try {
        $link = url('account/password.php?token=' . rawurlencode($token));
        $subject = t('authflow.change_subject', $site);
        $body = implode("\n\n", [t('mail.dear', (string)$user['username']), t('authflow.change_mail'),
            $link, t('authflow.change_ignore'), $site]);
    } finally {
        lang_switch($previous);
    }
    $sent = send_mail((string)$user['email'], $subject, $body);
    if (!$sent) {
        db_query('DELETE FROM password_changes WHERE user_id = ? AND token_hash = ?', [(int)$user['id'], $hash]);
        return ['ok' => false, 'error' => 'mail'];
    }
    log_action('password_change_requested', 'user', (int)$user['id'], (string)$user['username']);

    return ['ok' => true, 'error' => ''];
}

/** Apply a confirmed token. The caller may be signed in or arriving from the mail link. */
function password_change_confirm(string $token): array
{
    $row = password_change_lookup($token);
    if ($row === null) {
        return ['ok' => false, 'error' => 'invalid'];
    }
    $id = (int)$row['user_id'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $user = db_one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$id]);
        if ($user === null || $user['status'] === 'suspended') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'user'];
        }
        // Re-read the pending operation after acquiring the user lock, not before it.
        $change = db_one('SELECT password_hash FROM password_changes
            WHERE id = ? AND user_id = ? AND token_hash = ? AND expires_at > NOW() FOR UPDATE',
            [(int)$row['id'], $id, hash('sha256', password_change_normalize_token($token))]);
        if ($change === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'invalid'];
        }
        $marker = users_has_password_column() ? ', has_password = 1' : '';
        db_query("UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL$marker WHERE id = ?",
            [$change['password_hash'], $id]);
        db_query('DELETE FROM password_changes WHERE user_id = ?', [$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'save'];
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_password_changed', 'user', (int)$user['id'],
        (string)$user['username'] . ' (e-mail confirmed)');

    return ['ok' => true, 'error' => '', 'user' => $user];
}

/** First password on a GitHub/NodeLoc-only account: no e-mail confirmation needed. */
function password_set_direct(array $user, string $new, string $confirm): array
{
    if (user_has_password($user)) {
        return ['ok' => false, 'error' => 'has_password'];
    }
    if ($new !== $confirm) {
        return ['ok' => false, 'error' => 'mismatch'];
    }
    $problem = password_problem($new, (string)$user['username'], (string)$user['email']);
    if ($problem !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    try {
        $set = db_query("UPDATE users SET password_hash = ?, has_password = 1, reset_token = NULL, reset_expires = NULL
            WHERE id = ? AND has_password = 0 AND status <> 'suspended' AND email_lower = ?",
            [password_hash($new, PASSWORD_DEFAULT), (int)$user['id'], (string)$user['email_lower']]);
        if ($set->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'has_password'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'save'];
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_password_set', 'user', (int)$user['id'], (string)$user['username']);

    return ['ok' => true, 'error' => ''];
}
