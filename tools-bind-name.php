<?php
declare(strict_types=1);

/**
 * freedns.my - put a name into an account, creating the account when the address has none.
 *
 *   php tools-bind-name.php --name=blog.kz.ci --email=admin@example.com --send
 *   php tools-bind-name.php --name=blog.kz.ci --email=admin@example.com --dry-run
 *
 * The name keeps working exactly as before; what changes is who owns it in the console. When the account
 * did not exist it is created active with a random password, and --send mails the holder the way in
 * through the normal password-reset link (sent from the noreply mailbox rotation).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$name  = '';
$email = '';
$send  = in_array('--send', $argv ?? [], true);
$dry   = in_array('--dry-run', $argv ?? [], true);

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--name=')) {
        $name = strtolower(trim(substr($arg, 7)));
    }
    if (str_starts_with($arg, '--email=')) {
        $email = strtolower(trim(substr($arg, 8)));
    }
}

if ($name === '' || $email === '') {
    echo "usage: php tools-bind-name.php --name=<fqdn> --email=<address> [--send] [--dry-run]\n";
    exit(1);
}
if (!valid_email_addr($email)) {
    echo "not a valid e-mail address: " . $email . "\n";
    exit(1);
}

$domain = db_one('SELECT * FROM domains WHERE name = ? LIMIT 1', [$name]);
if ($domain === null) {
    echo "no such name: " . $name . "\n";
    exit(1);
}

$user = db_one('SELECT * FROM users WHERE email_lower = ? LIMIT 1', [$email]);
$created = false;

if ($user === null) {
    if ($dry) {
        echo "would create an account for " . $email . "\n";
        exit(0);
    }
    $base = preg_replace('/[^a-z0-9_\-]+/', '', strtolower(strstr($email, '@', true) ?: 'user')) ?: 'user';
    $base = substr($base, 0, 16);
    $username = $base;
    for ($i = 1; $i < 60; $i++) {
        if (db_one('SELECT id FROM users WHERE username_lower = ?', [strtolower($username)]) === null) {
            break;
        }
        $username = $base . $i;
    }
    db_query(
        'INSERT INTO users (username, username_lower, email, email_lower, password_hash, status, language, created_at)
         VALUES (?, ?, ?, ?, ?, \'active\', ?, NOW())',
        [$username, strtolower($username), $email, $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'en']
    );
    $userId = (int)db()->lastInsertId();
    $user = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    $created = true;
    log_action('admin_user_created', 'user', $userId, $email . ' created by tools-bind-name');
    echo "created account " . $username . " for " . $email . "\n";
} else {
    echo "existing account " . $user['username'] . " (" . $user['status'] . ")\n";
    if ((string)$user['status'] !== 'active') {
        db_query("UPDATE users SET status = 'active', updated_at = NOW() WHERE id = ?", [(int)$user['id']]);
        echo "  -> status set to active\n";
    }
}

if ($dry) {
    echo "would bind " . $name . " to " . $email . "\n";
    exit(0);
}

$pdo = db();
$pdo->beginTransaction();
try {
    $fresh = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [(int)$domain['id']]);
    if ($fresh === null || $fresh['request_code'] !== $domain['request_code']
        || $fresh['registrant_email'] !== $domain['registrant_email']) {
        throw new RuntimeException('The name changed while preparing the binding. Rerun the dry run.');
    }
    if (strcasecmp((string)$fresh['registrant_email'], $email) !== 0) {
        domain_revoke_holder_access((int)$domain['id']);
        db_query('UPDATE domains SET registrant_email = ?, updated_at = NOW() WHERE id = ?', [$email, (int)$domain['id']]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Could not complete the binding. No domain changes were committed.\n");
    exit(1);
}
log_action('name_bound', 'domain', (int)$domain['id'], $name . ' -> ' . $email . ($created ? ' (new account)' : ''));
echo "bound " . $name . " to " . $email . "\n";

if (!$send) {
    echo "no mail sent (add --send)\n";
    exit(0);
}

/* The way in: a password-reset link through the normal channel, so no password travels by mail. */
$token = bin2hex(random_bytes(24));
$okCol = false;
try {
    db_query('UPDATE users SET reset_token = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 3 DAY) WHERE id = ?',
        [$token, (int)$user['id']]);
    $okCol = true;
} catch (Throwable $e) {
    echo "could not store a reset token: " . $e->getMessage() . "\n";
}

$resetUrl = url('account/reset.php?token=' . $token);
$subject  = 'blog name ' . $name . ' is now in your freedns.my account';

$body = "Hello,\n\n"
    . "The free name " . $name . " is now part of the freedns.my account that uses this address.\n"
    . "Nothing about the name itself changes: it keeps resolving exactly as before. What is new is that you\n"
    . "can now manage it from the console - records, name servers, renewals.\n\n"
    . "Signing in\n"
    . "  Address:  " . url('account/login.php') . "\n"
    . "  Account:  " . $email . "\n"
    . "  Password: set one here (valid for 3 days):\n"
    . "            " . $resetUrl . "\n\n"
    . "If you would rather use GitHub or NodeLoc, both can be linked from the console after signing in:\n"
    . "  " . url('account/connections.php') . "\n\n"
    . "The name in the console:\n"
    . "  " . url('account/index.php') . "\n\n"
    . "If you did not expect this message, reply to it or write to " . (string)setting('contact_email', 'support@freedns.my')
    . " and we will sort it out.\n\n"
    . "-- \nfreedns.my\n";

$sent = send_mail($email, $subject, $body, 'management');
echo $sent ? "mail accepted for " . $email . "\n" : "mail FAILED: " . (string)($GLOBALS['FD_MAIL_ERROR'] ?? '') . "\n";
echo "from: " . (string)(mail_settings()['user'] ?? '') . "\n";
log_action('name_bind_mail', 'domain', (int)$domain['id'], $email . ' ' . ($sent ? 'sent' : 'failed'));
