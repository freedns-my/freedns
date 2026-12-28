<?php
declare(strict_types=1);

/**
 * Account-state integration checks for a disposable MariaDB. No production config or mail transport is read.
 * Import schema.sql, upgrade-invites.sql, upgrade-password-change.sql, upgrade-totp.sql and
 * upgrade-totp-recovery.sql first. Use a NEW local DB matching
 * fd_test_* or fd_astra_*; see CONTRIBUTING.md. This script refuses a database with accounts/invites.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$name = (string)getenv('FD_TEST_DB');
if (getenv('FD_TEST_ACCOUNT_ACCESS') !== '1' || !preg_match('/^fd_(?:test|astra)_[a-z0-9_]+$/D', $name)
    || ((getenv('FD_TEST_HOST') ?: '127.0.0.1') !== '127.0.0.1')) {
    fwrite(STDERR, "Use FD_TEST_ACCOUNT_ACCESS=1 and a fresh loopback FD_TEST_DB.\n");
    exit(2);
}
define('FD_ROOT', dirname(__DIR__, 2));
define('FD_INC', FD_ROOT . '/inc');
$GLOBALS['FD_CONFIG'] = [
    'db' => ['host' => '127.0.0.1', 'port' => (int)(getenv('FD_TEST_PORT') ?: 3306), 'name' => $name,
        'user' => (string)getenv('FD_TEST_DB_USER'), 'pass' => (string)getenv('FD_TEST_DB_PASS'), 'charset' => 'utf8mb4'],
    'site' => ['base_url' => 'http://registry.example.invalid', 'session_name' => 'fdtest'],
];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SCRIPT_NAME'] = '/account/register.php';
date_default_timezone_set('UTC');
require FD_INC . '/functions.php';
require FD_INC . '/db.php';
require FD_INC . '/users.php';
require FD_INC . '/auth.php';
require FD_INC . '/github.php';
require FD_INC . '/invites.php';
require FD_INC . '/password-change.php';
require FD_INC . '/totp.php';
require FD_INC . '/totp-recovery.php';
require FD_INC . '/nodeloc.php';
require FD_INC . '/vcci.php';
require FD_INC . '/cloudflare-oauth.php';
require FD_INC . '/zerexa-login.php';

$checks = 0;
function expect_test(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

/** Capture only synthetic mail in memory; do not load inc/mail.php or contact a provider. */
function send_mail(string $to, string $subject, string $text): bool
{
    expect_test(str_ends_with($to, '@example.invalid'), 'Refusing a non-test e-mail address');
    $GLOBALS['test_messages'][] = ['to' => $to, 'text' => $text];
    return true;
}

expect_test((string)db_value('SELECT DATABASE()') === $name, 'Wrong database');
foreach (['users', 'invites', 'password_changes', 'admins', 'login_attempts', 'totp_recovery_codes'] as $table) {
    expect_test((int)db_value("SELECT COUNT(*) FROM $table") === 0, "Database must be a fresh test fixture: $table");
}
expect_test(invites_ready() && password_change_table_ready(), 'Missing account test schema');
fd_start_session();

$invites = invite_create('Integration test', 1, 3, 'fixture');
expect_test(count($invites) === 3, 'Failed to create fixture invites');
$password = 'Fixture-only access password 73';
$register = user_register('ExampleUser', 'first@example.invalid', $password, 'zh-hant', $invites[0]);
expect_test($register['ok'] && $register['mailed'], 'Normal invited registration');
$user = $register['user'];
$id = (int)$user['id'];
expect_test($user['language'] === 'zh-hant' && $user['status'] === 'pending', 'Locale and pending status retained');
expect_test($user['invite_used'] === $invites[0] && (int)invite_by_code($invites[0])['used_count'] === 1, 'Account and invitation linked');
expect_test(!user_register('NextUser', 'second@example.invalid', $password, 'en', $invites[0])['ok'], 'Spent invitation leaves account list unchanged');
expect_test(!user_register('ExampleUser', 'other@example.invalid', $password, 'en', $invites[1])['ok'], 'Conflicting registration rejected');
expect_test((int)invite_by_code($invites[1])['used_count'] === 0 && (int)db_value('SELECT COUNT(*) FROM users') === 1, 'Failed registration did not spend invitation');
expect_test(!user_login('first@example.invalid', $password)['ok'], 'Confirmation required');
$verify = (string)$user['verify_token'];
expect_test(!user_verify_send($user, true), 'Fresh invitation mail is not immediately replaced');
expect_test(user_verify($id, $verify), 'Confirmation accepted');
expect_test(!user_verify($id, $verify), 'Completed confirmation not reusable');
expect_test(current_user() === null, 'Confirmation is separate from sign-in');
fd_start_session();
$pre = csrf_token();
expect_test(user_login('ExampleUser', $password)['ok'], 'Password sign-in accepted');
expect_test(csrf_token() !== $pre && (int)current_user()['id'] === $id, 'Signed-in session rotates form token');
user_logout();
expect_test(current_user() === null, 'Sign-out clears account identity');

user_reset_send('first@example.invalid');
$reset = (string)db_value('SELECT reset_token FROM users WHERE id = ?', [$id]);
expect_test($reset !== '', 'An eligible reset mail was prepared');
$count = count($GLOBALS['test_messages']);
user_reset_send('first@example.invalid');
expect_test((string)db_value('SELECT reset_token FROM users WHERE id = ?', [$id]) === $reset && count($GLOBALS['test_messages']) === $count, 'Rapid duplicate reset preserves latest usable message');
for ($n = 0; $n < 6; $n++) {
    user_reset_send('unknown' . $n . '@example.invalid');
}
expect_test((int)db_value('SELECT COUNT(*) FROM login_attempts WHERE username = ?', [portal_key('account-mail-reset', client_ip())]) === 5, 'Anonymous requests share a bounded per-purpose window');
expect_test(count($GLOBALS['test_messages']) === $count, 'Unknown addresses get no mail');
$owner = user_by_reset_token($id, $reset);
expect_test($owner !== null, 'Valid reset token matches owner');
expect_test(user_reset_apply($owner, $reset, 'Replacement password 84') === '', 'Password reset completed');
expect_test(user_reset_apply($owner, $reset, 'Unused password 93') === 'val.user_token', 'Used link cannot replace newer password');
expect_test(password_verify('Replacement password 84', (string)db_value('SELECT password_hash FROM users WHERE id = ?', [$id])), 'Requested password preserved');
expect_test(user_by_reset_token($id, $reset) === null, 'No reset credential left to consume');
// Use only the mail fixture captured by this process; never read a real mailbox.
function last_change_token(): string
{
    $mail = end($GLOBALS['test_messages']);
    preg_match('/account\/password\.php\?token=([a-f0-9]+)/', $mail['text'], $match);
    expect_test(isset($match[1]), 'Expected a password-change link in local mail');
    return $match[1];
}
$owner = user_by_login('ExampleUser');
$oldPassword = 'Replacement password 84';
$nextPassword = 'Email confirmed password 104';
expect_test(password_change_request($owner, $oldPassword, $nextPassword, $nextPassword)['ok'], 'Existing-password change prepared');
expect_test(password_verify($oldPassword, (string)db_value('SELECT password_hash FROM users WHERE id = ?', [$id])), 'Proposed password not yet applied');
$change = last_change_token();
expect_test(password_change_lookup($change) !== null, 'Mail preview leaves pending change available');
expect_test(password_change_confirm($change)['ok'], 'Mailbox confirmation applies proposed password');
expect_test(!password_change_confirm($change)['ok'], 'Completed change not offered again');
expect_test(!password_change_request($owner, $oldPassword, 'Another password 123','Another password 123')['ok'], 'Stale credential snapshots cannot enqueue a change');
$owner = user_by_login('ExampleUser');
expect_test(password_change_request($owner, $nextPassword, 'Unused proposal 123', 'Unused proposal 123')['ok'], 'Fresh password accepted for next request');
$prior = last_change_token();
expect_test(user_reset_send_now($owner), 'Operator-triggered reset remains available');
$rt = (string)db_value('SELECT reset_token FROM users WHERE id = ?', [$id]);
expect_test(user_reset_apply($owner, $rt, 'New reset password 238') === '' && password_change_lookup($prior) === null, 'Reset supersedes older change request');

$owner = user_by_login('ExampleUser');
expect_test(password_change_request($owner, 'New reset password 238', 'Unused proposal 88', 'Unused proposal 88')['ok'], 'New mail confirmation available');
$prior = last_change_token();
expect_test(user_reset_send_now($owner), 'Prepared reset before address update');
expect_test(user_email_change($id, 'changed@example.invalid')['ok'], 'Address change saves with optional historical tables absent');
$owner = user_by_login('ExampleUser');
expect_test($owner['email'] === 'changed@example.invalid' && $owner['reset_token'] === null
    && $owner['verify_token'] !== null && password_change_lookup($prior) === null, 'New mailbox requires proof and prior-mail credentials are retired');
expect_test(user_verify($id, (string)$owner['verify_token']), 'New address can be confirmed by a fresh link');

// Check only the local handoff after providers authenticate; no external OAuth exchange is simulated.
foreach (['user_sign_in', 'nodeloc_sign_in', 'vcci_sign_in', 'cfl_sign_in', 'zerexa_login_sign_in'] as $establish) {
    $_SESSION['fd_totp_done_user'] = $id;
    $_SESSION['fd_totp_new'] = 'setup fixture';
    $_SESSION['fd_totp_recovery_once'] = ['test only'];
    $_SESSION['after_user_login'] = '/account/security.php';
    $before = csrf_token();
    $establish($owner);
    expect_test((int)current_user()['id'] === $id && csrf_token() !== $before && !isset($_SESSION['fd_totp_done_user'])
        && !isset($_SESSION['fd_totp_new']) && !isset($_SESSION['fd_totp_recovery_once'])
        && $_SESSION['after_user_login'] === '/account/security.php', "$establish starts a clean account-bound session");
}
$syntheticSecret = totp_secret_new();
expect_test(totp_user_enable($id, $syntheticSecret), 'Authenticator enrollment stored');
expect_test(!totp_user_enable($id, totp_secret_new()), 'A second enrollment does not replace a configured factor');
$codes = totp_recovery_generate($id, 10, $syntheticSecret);
expect_test(count($codes) === 10 && totp_recovery_remaining($id) === 10, 'Full set of recovery codes saved');
expect_test(totp_recovery_generate($id, 10, 'different local fixture') === [] && totp_recovery_remaining($id) === 10, 'Failed replacement preserves prior generation');
expect_test(totp_recovery_consume($id, $codes[0]) && !totp_recovery_consume($id, $codes[0]), 'A recovery code is accepted once');
$newCodes = totp_recovery_generate($id, 10, $syntheticSecret);
expect_test(count($newCodes) === 10 && !totp_recovery_consume($id, $codes[1]) && totp_recovery_remaining($id) === 10, 'Replacement works and retires old codes');
expect_test(totp_user_disable($id, $syntheticSecret) && totp_recovery_remaining($id) === 0, 'Disabling the factor removes recovery material');
user_logout();

// A local password can only be set directly on an account without one.
db_query("UPDATE users SET has_password = 0 WHERE id = ?", [$id]);
$without = user_by_login('ExampleUser');
expect_test(password_set_direct($without, 'First local password 38', 'First local password 38')['ok'], 'First local password set');
expect_test(!password_set_direct($without, 'Duplicate password 38', 'Duplicate password 38')['ok'], 'A stale first-password form cannot replace an existing password');

echo "account-access: $checks assertions passed (local MariaDB, in-memory mail only)\n";
