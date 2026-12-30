<?php
declare(strict_types=1);

/**
 * freedns.my - registrant accounts for the user console (/account/).
 *
 * An account is registered with user name + e-mail + password. Names are linked to an account by
 * the e-mail address they were requested with, so everything that arrived through the old
 * "request code + e-mail" channel shows up in the console as well, and that channel keeps working.
 */

const FD_USER_SESSION = 'fd_user_id';
const FD_USER_VERIFY_TTL = 259200;   // verification link: three days
const FD_USER_RESET_TTL  = 7200;     // password reset link: two hours

/** True when the users table exists (the console may be installed before the upgrade is imported). */
function users_table_ready(): bool
{
    if (isset($GLOBALS['FD_USERS_READY'])) {
        return (bool)$GLOBALS['FD_USERS_READY'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'users'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_USERS_READY'] = $ready;

    return $ready;
}

/**
 * Starts the session only when the visitor already has one, so the informational public pages
 * (home page, domain list, policy) keep setting no cookie at all.
 */
function user_session_available(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }

    $name = (string)(config('site', [])['session_name'] ?? 'freednssid');
    if (empty($_COOKIE[$name])) {
        return false;
    }

    fd_start_session();

    return session_status() === PHP_SESSION_ACTIVE;
}

function current_user(): ?array
{
    if (array_key_exists('FD_CURRENT_USER', $GLOBALS)) {
        return $GLOBALS['FD_CURRENT_USER'];
    }

    $GLOBALS['FD_CURRENT_USER'] = null;

    if (!user_session_available()) {
        return null;
    }

    $id = (int)($_SESSION[FD_USER_SESSION] ?? 0);
    if ($id <= 0 || !users_table_ready()) {
        return null;
    }

    $row = db_one('SELECT * FROM users WHERE id = ?', [$id]);
    if ($row !== null) {
        $GLOBALS['FD_CURRENT_USER'] = $row;
    }

    return $GLOBALS['FD_CURRENT_USER'];
}

function is_user(): bool
{
    return current_user() !== null;
}

/** Signs a name out of the console only; the old channel needs no session at all. */
function require_user(): array
{
    $user = current_user();
    if ($user === null) {
        fd_start_session();
        $_SESSION['after_user_login'] = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), '/');
        flash(t('account.please_sign_in'), 'error');
        redirect(url('account/login.php'));
    }

    // Unified panel: the role decides which pages open (capability table in inc/merchant.php).
    // merchant_guard_request() already bounced consumer-only pages for merchants; repeat the
    // check here so a page that only calls require_user() cannot skip it.
    if (function_exists('fd_panel_page_allowed')) {
        $fdPage = basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '.php');
        if (!fd_panel_page_allowed($fdPage, $user)) {
            redirect(url('account/index.php'));
        }
    }

    console_session_guard($user, true);

    if (function_exists('fd_console_preview_guard')) {
        fd_console_preview_guard($user);
    }

    return $user;
}

/**
 * The checks every signed-in console action must pass: the optional second factor and the e-mail blocklist.
 *
 * require_user() runs these, and the few pages that resolve current_user() themselves (the OAuth consent
 * screen, the application manager, instant registration) call this helper so they cannot be used to skip
 * the second factor or a blocklisted address.
 */
function console_session_guard(array $user, bool $keepReturn = false): void
{
    if (function_exists('totp_columns_ready') && totp_columns_ready()
        && function_exists('totp_user_on') && totp_user_on($user)
        && !totp_session_passed('user', (int)$user['id'])) {
        if ($keepReturn && session_status() === PHP_SESSION_ACTIVE) {
            $self = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), '');
            if ($self !== '') {
                $_SESSION['after_user_login'] = $self;
            }
        }
        totp_pending_start('user', (int)$user['id']);
        redirect(url('totp.php'));
    }

    if (function_exists('blocklist_guard_console')) {
        blocklist_guard_console($user);
    }
}

/** Names that may not be registered as a user name. */
function reserved_usernames(): array
{
    return array_values(array_unique(array_merge(reserved_labels(), [
        'admin', 'admins', 'administrator', 'administrators', 'root', 'webmaster', 'hostmaster',
        'postmaster', 'abuse', 'support', 'registry', 'nic', 'freedns', 'moderator', 'staff',
        'official', 'help', 'info', 'contact', 'security', 'billing', 'sales', 'system', 'service',
        'account', 'accounts', 'console', 'panel', 'user', 'users', 'customer', 'customers',
        'register', 'signup', 'signin', 'login', 'logout', 'password', 'domain', 'domains',
        'host', 'hosting', 'cloud', 'dns', 'database', 'db', 'mysql', 'demo', 'test', 'dev',
        'staging', 'beta', 'alpha', 'guest', 'nobody', 'everyone', 'team', 'company', 'corp',
    ])));
}

/** Returns the i18n key of the problem, or '' when the user name is acceptable. */
function username_problem(string $username, int $exceptId = 0): string
{
    $name = trim($username);
    $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);

    if ($length < 3) {
        return 'val.username_short';
    }
    if ($length > 32) {
        return 'val.username_long';
    }
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name)) {
        return 'val.username_chars';
    }
    if (in_array(strtolower($name), reserved_usernames(), true)) {
        return 'val.username_reserved';
    }
    if (!users_table_ready()) {
        return 'val.user_no_table';
    }
    if (db_one('SELECT id FROM users WHERE username_lower = ? AND id <> ?', [strtolower($name), $exceptId]) !== null) {
        return 'val.username_taken';
    }

    return '';
}

/** Returns the i18n key of the problem, or '' when the password is acceptable. */
function password_problem(string $password, string $username = '', string $email = ''): string
{
    $length = strlen($password);
    if ($length < 8) {
        return 'val.password_short';
    }
    if ($length > 200) {
        return 'val.password_long';
    }

    $lower = strtolower($password);
    $local = strtolower((string)(strstr($email, '@', true) ?: ''));
    if (($username !== '' && $lower === strtolower(trim($username)))
        || ($local !== '' && $lower === $local)) {
        return 'val.password_weak';
    }

    return '';
}

function user_by_login(string $login): ?array
{
    if (!users_table_ready()) {
        return null;
    }

    $login = trim($login);
    if ($login === '') {
        return null;
    }

    if (str_contains($login, '@')) {
        return db_one('SELECT * FROM users WHERE email_lower = ?', [strtolower($login)]);
    }

    return db_one('SELECT * FROM users WHERE username_lower = ?', [strtolower($login)]);
}

/** How many accounts were opened from one address in the last day. */
function user_registrations_from_ip(string $ip): int
{
    if (!users_table_ready()) {
        return 0;
    }

    try {
        return (int)db_value(
            'SELECT COUNT(*) FROM users WHERE created_ip = ? AND created_at >= ?',
            [$ip, date('Y-m-d H:i:s', time() - 86400)],
            0
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/** Registers a pending account and sends the verification mail. */
/* ---------------------------------------------------------------- daily registration cap */

/** How many accounts may be created per calendar day; 0 switches the cap off. */
function user_register_daily_limit(): int
{
    $raw = trim((string)setting('register_daily_limit', '45'));
    if ($raw === '') {
        return 45;
    }
    $n = (int)$raw;

    return $n > 0 ? $n : 0;
}

/** Accounts created today (the server's day, which is what the operators think in). */
function user_registrations_today(): int
{
    if (!function_exists('users_table_ready') || !users_table_ready()) {
        return 0;
    }

    return (int)db_value('SELECT COUNT(*) FROM users WHERE created_at >= CURDATE()', [], 0);
}

/** True when today's allowance is used up. */
function user_registrations_full(): bool
{
    $limit = user_register_daily_limit();
    if ($limit <= 0) {
        return false;
    }

    return user_registrations_today() >= $limit;
}

function user_register(string $username, string $email, string $password, string $language = 'en', string $inviteCode = ''): array
{
    $username = trim($username);
    $email    = trim($email);

    if (!users_table_ready()) {
        return ['ok' => false, 'error' => 'val.user_no_table', 'user' => null, 'mailed' => false];
    }

    // Daily allowance: the count is global, not per address, so a hundred fresh addresses cannot
    // walk past it. Checked here as well as on the form, because a hand-made POST never sees the form.
    if (user_registrations_full()) {
        log_action('register_daily_full', 'user', null, 'refused: daily limit ' . user_register_daily_limit() . ' reached');

        return ['ok' => false, 'error' => 'val.register_daily_full', 'user' => null, 'mailed' => false];
    }

    // Invitation gate, enforced here as well as on the form: every path that creates an account goes
    // through this function, so a sign-up route added later cannot slip past it.
    $invite = null;
    if (function_exists('invite_required') && invite_required()) {
        $inviteCheck = invite_check($inviteCode);
        if (!$inviteCheck['ok']) {
            return ['ok' => false, 'error' => $inviteCheck['error'], 'user' => null, 'mailed' => false];
        }
        $invite = $inviteCheck['row'];
    }

    $error = username_problem($username);
    if ($error !== '') {
        return ['ok' => false, 'error' => $error, 'user' => null, 'mailed' => false];
    }
    if ($email === '') {
        return ['ok' => false, 'error' => 'val.email_required', 'user' => null, 'mailed' => false];
    }
    if (!valid_email_addr($email)) {
        return ['ok' => false, 'error' => 'val.email_invalid', 'user' => null, 'mailed' => false];
    }
    if (db_one('SELECT id FROM users WHERE email_lower = ?', [strtolower($email)]) !== null) {
        return ['ok' => false, 'error' => 'val.user_email_taken', 'user' => null, 'mailed' => false];
    }
    $error = password_problem($password, $username, $email);
    if ($error !== '') {
        return ['ok' => false, 'error' => $error, 'user' => null, 'mailed' => false];
    }

    $token   = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', time() + FD_USER_VERIFY_TTL);
    // Keep the expensive password operation and any mail/provider I/O outside database locks.
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo = db();
    try {
        $pdo->beginTransaction();
        if ($invite !== null && !invite_consume((int)$invite['id'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'val.invite_spent', 'user' => null, 'mailed' => false];
        }
        $inviteField = $invite === null ? '' : ', invite_used';
        $inviteValue = $invite === null ? '' : ', ?';
        $params = [$username, strtolower($username), $email, strtolower($email), $hash,
            $language === '' ? 'en' : $language, $token, $expires, client_ip()];
        if ($invite !== null) {
            $params[] = (string)$invite['code'];
        }
        db_query(
            "INSERT INTO users (username, username_lower, email, email_lower, password_hash, status,
                 language, verify_token, verify_expires, verify_sent_at, created_at, created_ip$inviteField)
             VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, ?, NOW(), NOW(), ?$inviteValue)",
            $params
        );
        $id = (int)$pdo->lastInsertId();
        $user = db_one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($user === null) {
            throw new RuntimeException('Could not read the newly created account.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
            $key = db_one('SELECT id FROM users WHERE username_lower = ?', [strtolower($username)]) !== null
                ? 'val.username_taken' : 'val.user_email_taken';
            return ['ok' => false, 'error' => $key, 'user' => null, 'mailed' => false];
        }
        throw $e;
    }

    if ($invite !== null) {
        log_action('invite_used', 'user', $id, 'Registration with invitation #' . (int)$invite['id']);
    }
    $mailed = user_send_verification($user, $token);
    // A blocked registration is recorded; the existing console blocklist guard is unchanged.
    if (function_exists('blocklist_lookup')) {
        $fdBlock = blocklist_lookup('email', $email);
        if ($fdBlock !== null) {
            blocklist_record($fdBlock, 'registered', $username, client_ip());
            log_action('blocklist_registration', 'user', $id, $email . ' registered while blocked');
        }
    }
    if (function_exists('claim_activate_for_user')) {
        claim_activate_for_user($user);
    }
    log_action('user_registered', 'user', $id, $username . ' <' . $email . '>');

    return ['ok' => true, 'error' => '', 'user' => $user, 'mailed' => $mailed];
}

/** "http://…/account/verify.php?u=<id>&token=<token>" in the user's language. */
function user_verify_url(array $user, string $token): string
{
    return url('account/verify.php')
        . '?u=' . (int)$user['id'] . '&token=' . rawurlencode($token);
}

function user_reset_url(array $user, string $token): string
{
    return url('account/reset.php')
        . '?u=' . (int)$user['id'] . '&token=' . rawurlencode($token);
}

function user_send_verification(array $user, string $token): bool
{
    $previous = lang_switch((string)($user['language'] ?? 'en'));

    $subject = t('mail.user_verify_subject', (string)setting('site_title', 'freedns.my'));
    $lines   = [
        t('mail.dear', (string)$user['username']),
        '',
        t('mail.user_verify_intro', (string)$user['username']),
        '',
        user_verify_url($user, $token),
        '',
        t('mail.user_verify_expire'),
        '',
        t('mail.user_verify_ignore'),
        '',
        setting('site_title', 'freedns.my'),
    ];

    lang_switch($previous);

    return send_mail((string)$user['email'], $subject, implode("\n", $lines));
}

/** Creates a fresh token and mails it; used by the register page and the "resend" link. */
function user_verify_send(array $user, bool $public = false): bool
{
    if (!users_table_ready()) {
        return false;
    }

    $token   = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', time() + FD_USER_VERIFY_TTL);

    // Staff and the authenticated change-of-address flow may need an immediate new link.
    $condition = $public
        ? " AND status = 'pending' AND (verify_sent_at IS NULL OR verify_sent_at < DATE_SUB(NOW(), INTERVAL 1 MINUTE))"
        : '';
    $updated = db_query(
        "UPDATE users SET verify_token = ?, verify_expires = ?, verify_sent_at = NOW()
         WHERE id = ? AND email_lower = ? AND status <> 'suspended'$condition",
        [$token, $expires, (int)$user['id'], (string)$user['email_lower']]
    );
    if ($updated->rowCount() !== 1) {
        return false;
    }

    return user_send_verification($user, $token);
}

/** Checks a verification link. Returns true when the account was activated. */
function user_verify(int $userId, string $token): bool
{
    if (!users_table_ready() || $userId <= 0 || $token === '') {
        return false;
    }

    // Consume the capability and change the state in the same write. A later request
    // cannot repeat the confirmation (or its side effects) from an earlier read.
    $updated = db_query(
        "UPDATE users SET status = 'active', verify_token = NULL, verify_expires = NULL
         WHERE id = ? AND status IN ('pending', 'active') AND BINARY verify_token = ?
           AND verify_expires >= ?",
        [$userId, $token, date('Y-m-d H:i:s')]
    );
    if ($updated->rowCount() !== 1) {
        return false;
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    $fresh = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    log_action('user_verified', 'user', $userId, (string)($fresh['username'] ?? ''));
    if ($fresh !== null && function_exists('welcome_voucher_grant')) {
        welcome_voucher_grant($fresh);
    }

    return true;
}

function user_login(string $login, string $password): array
{
    if (!users_table_ready()) {
        return ['ok' => false, 'error' => 'val.user_no_table', 'user' => null];
    }

    $key = portal_key('user-login', strtolower(trim($login)) . '|' . client_ip());
    if (portal_throttled($key)) {
        return ['ok' => false, 'error' => 'val.throttled', 'user' => null];
    }

    $user = user_by_login($login);
    if ($user === null) {
        record_portal_attempt($key, false);

        return ['ok' => false, 'error' => 'val.user_credentials', 'user' => null];
    }
    if (!password_verify($password, (string)$user['password_hash'])) {
        record_portal_attempt($key, false);

        return ['ok' => false, 'error' => 'val.user_credentials', 'user' => $user];
    }
    /* Suspended accounts may sign in so they can read the console and the red notice; a separate
     * guard freezes every account and domain change. Pending accounts still cannot sign in. */
    if (!in_array((string)$user['status'], ['active', 'suspended'], true)) {
        return ['ok' => false, 'error' => 'val.user_pending', 'user' => $user];
    }

    record_portal_attempt($key, true);
    user_establish_session((int)$user['id']);
    db_query(
        'UPDATE users SET last_login_at = NOW(), last_login_ip = ?, language = ? WHERE id = ?',
        [client_ip(), lang(), (int)$user['id']]
    );
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_signed_in', 'user', (int)$user['id'], (string)$user['username'] . ' from ' . client_ip());

    return ['ok' => true, 'error' => '', 'user' => $user];
}

/** Establish the first factor only. Every provider uses the same identity-bound session transition. */
function user_establish_session(int $userId): void
{
    fd_start_session();
    if ($userId <= 0 || session_status() !== PHP_SESSION_ACTIVE || !session_regenerate_id(true)) {
        throw new RuntimeException('Could not establish the sign-in session.');
    }
    user_clear_provider_handoffs();
    $_SESSION[FD_USER_SESSION] = $userId;
    $_SESSION['fd_csrf'] = bin2hex(random_bytes(32));
    // Preserve a safe return destination, but not another identity's factor/setup state.
    unset($_SESSION['fd_totp_done_user'], $_SESSION['fd_totp_new'], $_SESSION['fd_totp_recovery_once'], $_SESSION['fd_security_owner']);
    if (($_SESSION['fd_totp_kind'] ?? '') === 'user') {
        totp_pending_clear();
    }
    unset($GLOBALS['FD_CURRENT_USER']);
}

/** Pending provider handoffs belong to the browser identity that began them, not the next sign-in. */
function user_clear_provider_handoffs(): void
{
    // Stable session keys; optional providers need not be loaded to retire their pending state.
    unset($_SESSION['fd_github'], $_SESSION['fd_github_return'], $_SESSION['FD_NODELOC'],
        $_SESSION['FD_VCCI'], $_SESSION['FD_CLOUDFLARE'], $_SESSION[defined('FD_ZEREXA_SESSION') ? FD_ZEREXA_SESSION : 'FD_ZEREXA']);
}

/** Protect a callback query even on the 302 response that never renders a page. */
function user_provider_callback_headers(): void
{
    if (isset($_GET['code']) || isset($_GET['state']) || isset($_GET['error']) || isset($_GET['error_description'])) {
        $GLOBALS['FD_PRIVATE_PROVIDER_CALLBACK'] = true;
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }
    }
}

/** Local URL helpers also support installations under a path, e.g. /registry/zh/account/. */
function user_provider_local_target(string $target, string $fallback = ''): string
{
    $base = rtrim(app_base_url(), '/');
    if ($base !== '' && str_starts_with($target, $base . '/')) {
        $parts = parse_url($target);
        $target = (string)($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
    return safe_relative_url($target, $fallback);
}

/** Consume the page that originally requested sign-in only after the account is authenticated. */
function user_provider_login_return(string $fallback): string
{
    $next = user_provider_local_target((string)($_SESSION['after_user_login'] ?? ''), $fallback);
    unset($_SESSION['after_user_login']);
    return $next;
}

/**
 * Accept the most recent matching local handoff once, before any provider call. An old browser
 * tab cannot cancel a newer one. A link is specific to this active account and its second factor.
 * Existing login-only records can finish anonymously; existing link records must name the owner.
 *
 * @return array{saved:?array,error:string}
 */
function user_take_provider_handoff(string $key, string $state): array
{
    if (!user_session_available()) {
        return ['saved' => null, 'error' => 'authflow.handoff_expired'];
    }
    $saved = $_SESSION[$key] ?? null;
    if (!is_array($saved) || (int)($saved['at'] ?? 0) < time() - 900 || empty($saved['state'])) {
        unset($_SESSION[$key]);
        return ['saved' => null, 'error' => 'authflow.handoff_expired'];
    }
    if ($state === '' || !hash_equals((string)$saved['state'], $state)) {
        return ['saved' => null, 'error' => 'authflow.handoff_mismatch'];
    }
    unset($_SESSION[$key]);
    $user = current_user();
    $currentId = (int)($user['id'] ?? 0);
    $link = ($saved['mode'] ?? 'login') === 'link';
    $expected = (int)($saved['actor'] ?? ($link ? ($saved['user'] ?? 0) : 0));
    if ($currentId !== $expected || ($link && ($currentId < 1 || (int)($saved['user'] ?? 0) !== $currentId
        || ($user['status'] ?? '') !== 'active'
        || (function_exists('totp_user_on') && totp_user_on($user) && !totp_session_passed('user', $currentId))))) {
        return ['saved' => null, 'error' => 'authflow.handoff_changed'];
    }
    return ['saved' => $saved, 'error' => ''];
}

function user_logout(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        user_clear_provider_handoffs();
        unset($_SESSION[FD_USER_SESSION], $_SESSION['after_user_login'], $_SESSION['fd_totp_done_user'],
            $_SESSION['fd_totp_new'], $_SESSION['fd_totp_recovery_once'], $_SESSION['fd_security_owner']);
        if (($_SESSION['fd_totp_kind'] ?? '') === 'user') {
            totp_pending_clear();
        }
        $_SESSION['fd_csrf'] = bin2hex(random_bytes(32));
        session_regenerate_id(true);
    }
    unset($GLOBALS['FD_CURRENT_USER']);
}

/**
 * Count a public account-mail request regardless of whether the address exists.
 * Use the login window, but not its failure count: asking for mail is not a failed sign-in.
 */
function user_mail_request_allowed(string $purpose): bool
{
    $key = portal_key('account-mail-' . $purpose, client_ip());
    $count = (int)db_value(
        'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at > ?',
        [$key, login_window_cutoff()], 0
    );
    if ($count >= 5 || portal_throttled($key)) {
        return false;
    }
    record_portal_attempt($key, true);

    return true;
}

/** Sends a reset link. Always silent: it must not reveal whether an address is registered. */
function user_reset_send(string $email): void
{
    if (!users_table_ready()) {
        return;
    }

    if (!user_mail_request_allowed('reset')) {
        return;
    }

    $email = trim($email);
    if (!valid_email_addr($email)) {
        return;
    }

    $user = db_one('SELECT * FROM users WHERE email_lower = ?', [strtolower($email)]);
    if ($user === null || (string)$user['status'] === 'suspended') {
        return;
    }

    user_reset_send_now($user, true);
}

/**
 * Creates a reset token and mails it. Used by the operator from the back office (no throttling,
 * the operator knows what he is doing) and by user_reset_send() after its own throttle.
 */
function user_reset_send_now(array $user, bool $public = false): bool
{
    if (!users_table_ready()) {
        return false;
    }

    $token   = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', time() + FD_USER_RESET_TTL);
    $condition = $public ? ' AND (reset_expires IS NULL OR reset_expires < ?)' : '';
    $params = [$token, $expires, (int)$user['id'], (string)$user['email_lower']];
    if ($public) {
        $params[] = date('Y-m-d H:i:s', time() + FD_USER_RESET_TTL - 60);
    }
    $updated = db_query(
        "UPDATE users SET reset_token = ?, reset_expires = ?
         WHERE id = ? AND email_lower = ? AND status <> 'suspended'$condition",
        $params
    );
    if ($updated->rowCount() !== 1) {
        return false;
    }
    log_action('user_reset_requested', 'user', (int)$user['id'], (string)$user['username']);

    $previous = lang_switch((string)($user['language'] ?? 'en'));
    $subject  = t('mail.user_reset_subject', (string)setting('site_title', 'freedns.my'));
    $lines    = [
        t('mail.dear', (string)$user['username']),
        '',
        t('mail.user_reset_intro'),
        '',
        user_reset_url($user, $token),
        '',
        t('mail.user_reset_expire'),
        '',
        t('mail.user_reset_ignore'),
        '',
        setting('site_title', 'freedns.my'),
    ];
    lang_switch($previous);

    return send_mail((string)$user['email'], $subject, implode("\n", $lines));
}

function user_by_reset_token(int $userId, string $token): ?array
{
    if (!users_table_ready() || $userId <= 0 || $token === '') {
        return null;
    }

    $user = db_one(
        "SELECT * FROM users WHERE id = ? AND status <> 'suspended'
         AND BINARY reset_token = ? AND reset_expires >= ?",
        [$userId, $token, date('Y-m-d H:i:s')]
    );

    return $user;
}

/** Sets a new password from a reset link. Returns the i18n key of the problem or ''. */
function user_reset_apply(array $user, string $token, string $password): string
{
    $error = password_problem($password, (string)$user['username'], (string)$user['email']);
    if ($error !== '') {
        return $error;
    }

    $hasPendingChanges = function_exists('password_change_table_ready') && password_change_table_ready();
    $marker = users_has_password_column() ? ', has_password = 1' : '';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $id = (int)$user['id'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $updated = db_query(
            "UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL, status = 'active'$marker
             WHERE id = ? AND BINARY reset_token = ? AND reset_expires >= ? AND status <> 'suspended'
               AND email_lower = ?",
            [$hash, $id, $token, date('Y-m-d H:i:s'), (string)$user['email_lower']]
        );
        if ($updated->rowCount() !== 1) {
            $pdo->rollBack();
            return 'val.user_token';
        }
        if ($hasPendingChanges) {
            db_query('DELETE FROM password_changes WHERE user_id = ?', [$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_password_reset', 'user', (int)$user['id'], (string)$user['username']);

    return '';
}

/** The names of one account, with the number of records and queued changes. */
/** Does the users table carry the has_password flag (added by upgrade-github.sql)? */
function users_has_password_column(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $ready = db_one("SHOW COLUMNS FROM users LIKE 'has_password'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Change the address of an account and keep every row that uses the address as its owner key.
 *
 * Domains, transfer requests, market rows and similar records historically identify the holder by
 * e-mail, not by users.id.  Updating users.email alone therefore makes the console lose the names:
 * the rows still carry the old address.  Do both writes in one transaction.
 *
 * @return array{ok: bool, error: string, moved: array<string,int>}
 */
function user_email_change(int $userId, string $newEmail): array
{
    $newEmail = trim($newEmail);
    $user     = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if ($user === null) {
        return ['ok' => false, 'error' => 'user_missing', 'moved' => []];
    }
    $oldEmail = trim((string)$user['email']);
    if (!valid_email_addr($newEmail)) {
        return ['ok' => false, 'error' => 'email_invalid', 'moved' => []];
    }
    if (strcasecmp($oldEmail, $newEmail) === 0) {
        return ['ok' => true, 'error' => '', 'moved' => []];
    }
    if (db_one('SELECT id FROM users WHERE email_lower = ? AND id <> ?', [strtolower($newEmail), $userId]) !== null) {
        return ['ok' => false, 'error' => 'email_taken', 'moved' => []];
    }

    /* Tables that store an address as the account key.  Columns are checked because older
       installations may not have every upgrade applied yet. */
    $targets = [
        ['domains', 'registrant_email'],
        ['transfer_requests', 'requester_email'],
        ['transfer_requests', 'recipient_email'],
        ['batch_requests', 'email'],
        ['batch_requests', 'email_lower'],
        ['market_listings', 'seller_email'],
        ['market_listings', 'contact_email'],
        ['market_enquiries', 'buyer_email'],
        ['market_applications', 'email'],
        ['mt_applications', 'email'],
        ['mt_listings', 'from_email'],
        ['developer_requests', 'email'],
        ['chat_threads', 'email'],
        ['shop_promos', 'user_email'],
        ['oauth_apps', 'contact_email'],
    ];

    $moved = [];
    $pdo = db();
    try {
        $hasChanges = function_exists('password_change_table_ready') && password_change_table_ready();
        // Resolve optional upgrades with one metadata query, instead of two trips per target.
        $tables = array_values(array_unique(array_merge(array_column($targets, 0), ['domain_access'])));
        $columns = array_values(array_unique(array_merge(array_column($targets, 1), ['invited_by', 'domain_id'])));
        $markers = static fn(array $items): string => implode(',', array_fill(0, count($items), '?'));
        $present = [];
        foreach (db_all('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name IN (' . $markers($tables)
            . ') AND column_name IN (' . $markers($columns) . ')', array_merge($tables, $columns)) as $row) {
            $present[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']] = true;
        }
        $pdo->beginTransaction();
        // Mark the new address unconfirmed even if delivery is interrupted after commit.
        $changed = db_query('UPDATE users SET email = ?, email_lower = ?, reset_token = NULL,
            reset_expires = NULL, verify_token = ?, verify_expires = ?, verify_sent_at = NULL
            WHERE id = ? AND email_lower = ?',
            [$newEmail, strtolower($newEmail), bin2hex(random_bytes(24)), date('Y-m-d H:i:s', time() + FD_USER_VERIFY_TTL),
                $userId, strtolower($oldEmail)]);
        if ($changed->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'database', 'moved' => []];
        }
        if ($hasChanges) {
            db_query('DELETE FROM password_changes WHERE user_id = ?', [$userId]);
        }
        if (isset($present['domain_access']['invited_by'], $present['domain_access']['domain_id'],
            $present['domains']['registrant_email'])) {
            // Only the current holder's invitations travel with their identity. A historical
            // invitation already bearing the new address must not become current by coincidence.
            $holder = strtolower($oldEmail);
            $where = user_domain_holder_match(true) . ' AND BINARY LOWER(a.invited_by) = BINARY ?';
            db_query('DELETE a FROM domain_access a JOIN domains d ON d.id = a.domain_id WHERE ' . $where,
                [$holder, $holder, strtolower($newEmail)]);
            $updated = db_query('UPDATE domain_access a JOIN domains d ON d.id = a.domain_id
                SET a.invited_by = ? WHERE ' . $where, [$newEmail, $holder, $holder, $holder]);
            if ($updated->rowCount() > 0) {
                $moved['domain_access.invited_by'] = $updated->rowCount();
            }
        }
        foreach ($targets as [$table, $column]) {
            if (!isset($present[$table][$column])) {
                continue;
            }
            $params = [$column === 'email_lower' ? strtolower($newEmail) : $newEmail, strtolower($oldEmail)];
            $where = 'BINARY LOWER(`' . $column . '`) = BINARY ?';
            if ($table === 'domains') {
                $where = user_domain_holder_match();
                $params[] = strtolower($oldEmail);
            }
            $stmt = db_query('UPDATE `' . $table . '` SET `' . $column . '` = ? WHERE ' . $where, $params);
            $n = $stmt->rowCount();
            if ($n > 0) {
                $moved[$table . '.' . $column] = $n;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'database', 'moved' => []];
    }

    unset($GLOBALS['FD_CURRENT_USER']);
    $summary = [];
    foreach ($moved as $key => $count) {
        $summary[] = $key . '=' . $count;
    }
    log_action('user_email_changed', 'user', $userId,
        $oldEmail . ' -> ' . $newEmail . ($summary === [] ? '' : ' | moved: ' . implode(', ', $summary)));

    return ['ok' => true, 'error' => '', 'moved' => $moved];
}

/** Use the holder index to find candidates, then distinguish addresses the database collation regards as alike. */
function user_domain_holder_match(bool $aliased = false): string
{
    $column = $aliased ? 'd.registrant_email' : 'registrant_email';
    return $column . ' = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AND BINARY LOWER(' . $column . ') = BINARY ?';
}

/** A profile needs a count, not the domain rows or their records and queued changes. */
function user_held_domain_count(array $user): int
{
    $email = strtolower(trim((string)($user['email'] ?? '')));
    return $email === '' ? 0 : (int)db_value('SELECT COUNT(*) FROM domains WHERE ' . user_domain_holder_match(), [$email, $email], 0);
}

function user_domains(array $user): array
{
    $email = strtolower(trim((string)($user['email'] ?? '')));
    if ($email === '' || !users_table_ready()) {
        return [];
    }

    return db_all(
        'SELECT d.*,
                (SELECT COUNT(*) FROM records r WHERE r.domain_id = d.id) AS record_count,
                (SELECT COUNT(*) FROM change_requests c WHERE c.domain_id = d.id AND c.status = \'pending\')
                    AS change_count
         FROM domains d
         WHERE ' . user_domain_holder_match(true) . '
         ORDER BY FIELD(d.status, \'active\', \'pending\', \'suspended\', \'rejected\', \'deleted\'),
                  d.name ASC',
        [$email, $email]
    );
}

function user_owns_domain(array $user, array $domain): bool
{
    return strcasecmp(
        trim((string)($domain['registrant_email'] ?? '')),
        trim((string)($user['email'] ?? ''))
    ) === 0;
}

/** Loads one of the account's names; null when it does not exist or belongs to somebody else. */
function user_domain(array $user, int $id): ?array
{
    if ($id <= 0 || !users_table_ready()) {
        return null;
    }

    $domain = db_one('SELECT * FROM domains WHERE id = ?', [$id]);
    if ($domain === null || !user_owns_domain($user, $domain)) {
        return null;
    }

    return $domain;
}

/* ------------------------------------------------------------------ *
 * Registration quota                                                  *
 *                                                                     *
 * One total per e-mail address, counted across every suffix. A name   *
 * the applicant still holds (pending, active or suspended) counts; a  *
 * rejected or deleted one does not. An account may be unlimited, may  *
 * carry a personal number, or falls back to the global default.       *
 * ------------------------------------------------------------------ */

/** True when the users table carries the quota columns. */
function quota_columns_ready(): bool
{
    if (isset($GLOBALS['FD_QUOTA_COLS'])) {
        return (bool)$GLOBALS['FD_QUOTA_COLS'];
    }

    $ready = false;
    try {
        $ready = users_table_ready() && db_one("SHOW COLUMNS FROM users LIKE 'quota_unlimited'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_QUOTA_COLS'] = $ready;

    return $ready;
}

function quota_enabled(): bool
{
    return setting_bool('quota_enabled', false);
}

function quota_default_limit(): int
{
    return max(1, min(1000, (int)setting('quota_per_email', '10')));
}

/** The date from which new accounts start with the fixed starting quota (ten names by default). */
function quota_policy_start(): string
{
    $raw = trim((string)setting('quota_new_user_start', '2027-12-01 00:00:00'));
    $ts  = $raw !== '' ? strtotime($raw) : false;

    return $ts === false ? '2027-12-01 00:00:00' : date('Y-m-d H:i:s', $ts);
}

function quota_policy_has_started(): bool
{
    return time() >= (int)strtotime(quota_policy_start());
}

function quota_new_user_limit(): int
{
    $raw = trim((string)setting('quota_new_user_limit', '10'));

    return max(1, min(1000, $raw === '' ? 10 : (int)$raw));
}

/** STAR price of one extra permanent slot in the quota shop. */
function quota_star_price(): int
{
    return max(1, min(1000, (int)setting('quota_star_price', '1')));
}

/** Buys extra domain quota with STARs; the account quota is stored as quota_bonus. */
function quota_buy(int $userId, int $qty): array
{
    $qty = max(1, min(100, $qty));
    if (!quota_enabled() || !quota_columns_ready()) {
        return ['ok' => false, 'error' => 'disabled', 'added' => 0, 'cost' => 0];
    }
    $user = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if ($user === null) {
        return ['ok' => false, 'error' => 'user', 'added' => 0, 'cost' => 0];
    }
    $current = quota_for_email((string)$user['email']);
    if (!empty($current['unlimited'])) {
        return ['ok' => false, 'error' => 'unlimited', 'added' => 0, 'cost' => 0];
    }
    $cost = $qty * quota_star_price();
    if (star_balance($userId) < $cost) {
        return ['ok' => false, 'error' => 'balance', 'added' => 0, 'cost' => $cost];
    }
    $spend = stars_change($userId, -$cost, 'quota_purchase', 'user', $userId, '+' . $qty . ' domain quota');
    if (empty($spend['ok'])) {
        return ['ok' => false, 'error' => 'balance', 'added' => 0, 'cost' => $cost];
    }
    try {
        db_query('UPDATE users SET quota_bonus = quota_bonus + ? WHERE id = ?', [$qty, $userId]);
    } catch (Throwable $e) {
        stars_change($userId, $cost, 'refund', 'user', $userId, 'quota purchase failed');
        return ['ok' => false, 'error' => 'save', 'added' => 0, 'cost' => $cost];
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('quota_purchased', 'user', $userId,
        '+' . $qty . ' quota for ' . $cost . ' STAR by user #' . $userId);

    return ['ok' => true, 'error' => '', 'added' => $qty, 'cost' => $cost];
}

/** Names this address still holds. */
function quota_used(string $email): int
{
    $email = trim($email);
    if ($email === '') {
        return 0;
    }

    try {
        $exclude = function_exists('zerexa_zone_exclusion_sql') ? zerexa_zone_exclusion_sql('zone') : '';
        $user = users_table_ready()
            ? db_one('SELECT * FROM users WHERE email_lower = ?', [strtolower($email)])
            : null;
        /* NodeLoc first-registration accounts have permanent nl0.net names; those names do not
         * consume their ordinary quota.  A later NodeLoc link must not affect this. */
        $nl0Free = $user !== null
            && function_exists('user_first_registered_via_nodeloc')
            && user_first_registered_via_nodeloc($user);
        $nl0Sql = $nl0Free ? " AND LOWER(zone) <> 'nl0.net'" : '';

        return (int)db_value(
            "SELECT COUNT(*) FROM domains WHERE LOWER(registrant_email) = ?
             AND status IN ('pending', 'active', 'suspended')" . $exclude . $nl0Sql,
            [strtolower($email)],
            0
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * The quota that applies to an e-mail address.
 *
 * @return array{unlimited: bool, limit: int, used: int, source: string, bonus: int}
 */
function quota_for_email(string $email): array
{
    $used = quota_used($email);

    if (!quota_enabled()) {
        return ['unlimited' => true, 'limit' => 0, 'used' => $used, 'source' => 'disabled', 'bonus' => 0];
    }

    $global = [
        'unlimited' => false,
        'limit'     => quota_default_limit(),
        'used'      => $used,
        'source'    => 'global',
        'bonus'     => 0,
    ];

    $email = trim($email);
    if ($email === '' || !quota_columns_ready() || !users_table_ready()) {
        return $global;
    }

    $user = db_one('SELECT * FROM users WHERE email_lower = ?', [strtolower($email)]);
    if ($user === null) {
        return $global;
    }

    // A merchant always has an unlimited allowance, whatever the quota switches say.
    if (function_exists('user_is_merchant') && user_is_merchant($user)) {
        return [
            'unlimited' => true, 'limit' => 0, 'used' => $used,
            'source' => 'merchant', 'bonus' => (int)($user['quota_bonus'] ?? 0),
        ];
    }

    // The bonus earned by starring the repository is added on top of whatever else applies.
    $bonus = (int)($user['quota_bonus'] ?? 0);

    if ((int)($user['quota_unlimited'] ?? 0) === 1) {
        return [
            'unlimited' => true, 'limit' => 0, 'used' => $used,
            'source' => 'account-unlimited', 'bonus' => $bonus,
        ];
    }

    // From the published date on, a new account starts with the fixed quota (ten slots by default) plus
    // anything it bought
    // or earned; older accounts keep the quota they already have.
    $policyStart = quota_policy_start();
    $createdAt   = trim((string)($user['created_at'] ?? ''));
    if ($createdAt !== '' && strtotime($createdAt) !== false && strtotime($createdAt) >= strtotime($policyStart)) {
        return [
            'unlimited' => false,
            'limit'     => quota_new_user_limit() + $bonus,
            'used'      => $used,
            'source'    => 'new-policy',
            'bonus'     => $bonus,
        ];
    }

    $own = $user['quota_limit'] ?? null;
    if ($own !== null && (string)$own !== '' && (int)$own > 0) {
        return [
            'unlimited' => false, 'limit' => (int)$own + $bonus, 'used' => $used,
            'source' => 'account', 'bonus' => $bonus,
        ];
    }

    $global['limit'] += $bonus;
    $global['bonus'] = $bonus;

    return $global;
}

/** How many more names this address may still register (a big number while unlimited). */
function quota_remaining(string $email): int
{
    $quota = quota_for_email($email);

    return $quota['unlimited'] ? 999999 : max(0, $quota['limit'] - $quota['used']);
}

/** Marks every account that exists right now as unlimited: the grandfathering step. */
function quota_grandfather_existing(): int
{
    if (!quota_columns_ready()) {
        return 0;
    }

    $before = (int)db_value('SELECT COUNT(*) FROM users WHERE quota_unlimited = 1', [], 0);
    db_query('UPDATE users SET quota_unlimited = 1, quota_limit = NULL');
    set_setting('quota_grandfather_at', date('Y-m-d H:i:s'));
    log_action(
        'quota_grandfathered',
        'settings',
        null,
        'All accounts that existed at this moment were set to unlimited'
    );

    $after = (int)db_value('SELECT COUNT(*) FROM users WHERE quota_unlimited = 1', [], 0);

    return max(0, $after - $before);
}

/* ------------------------------------------------------------------ *
 * How an account was created                                          *
 * ------------------------------------------------------------------ */

/** Audit actions written when an account is created, mapped to a source code. */
function user_signup_actions(): array
{
    return [
        'github_signup'           => 'github',
        'user_registered'         => 'email',
        'user_created_nodeloc'    => 'nodeloc',
        'user_created_cloudflare' => 'cloudflare',
        'user_created_vcci'       => 'vcci',
        'user_created_zerexa'     => 'zerexa',
        'merchant_created'        => 'merchant',
        'test_user_created'       => 'test',
        'user_created_legacy'     => 'legacy',
    ];
}

function user_signup_labels(): array
{
    return [
        'github'     => 'GitHub',
        'nodeloc'    => 'NodeLoc',
        'invite'     => 'Invite Code',
        'cloudflare' => 'Cloudflare',
        'vcci'       => 'VC.CI NIC',
        'zerexa'     => 'Zerexa',
        'email'      => 'Email',
        'merchant'   => 'Merchant',
        'test'       => 'Test account',
        'legacy'     => 'Legacy account',
        'unknown'    => 'Unknown',
    ];
}

/**
 * Look up the creation action (and whether an invitation was used) for a set of user ids.
 * One query covers a whole admin page; accounts without a creation record are left empty for
 * the field-based fallback in user_signup_source().
 *
 * @return array<int, array{action:string, invite:bool}>
 */
function user_signup_meta(array $userIds): array
{
    $ids = [];
    foreach ($userIds as $value) {
        $id = (int)$value;
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    $ids = array_keys($ids);
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = ['action' => '', 'invite' => false];
    }
    if ($ids === []) {
        return $out;
    }

    $creation = user_signup_actions();
    $actions  = array_keys($creation);
    $actions[] = 'invite_used';
    $actionMarks = implode(',', array_fill(0, count($actions), '?'));
    foreach (array_chunk($ids, 200) as $chunk) {
        $idMarks = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $rows = db_all(
                "SELECT target_id, action FROM audit_log
                  WHERE target_type = 'user' AND action IN ($actionMarks) AND target_id IN ($idMarks)
                  ORDER BY id ASC",
                array_merge($actions, $chunk)
            );
        } catch (Throwable $e) {
            continue;
        }
        foreach ($rows as $row) {
            $id     = (int)$row['target_id'];
            $action = (string)$row['action'];
            if (!isset($out[$id])) {
                continue;
            }
            if ($action === 'invite_used') {
                $out[$id]['invite'] = true;
            } elseif ($out[$id]['action'] === '' && isset($creation[$action])) {
                $out[$id]['action'] = $action;
            }
        }
    }

    return $out;
}

/**
 * Source code for one account: the creation audit event wins, keeping the original signup method
 * even if GitHub/NodeLoc/Cloudflare is linked later. A few pre-audit accounts fall back to the
 * linked-provider fields, then to invite_used/unknown.
 */
function user_signup_source(array $user, ?array $meta = null): string
{
    if ($meta === null) {
        $id    = (int)($user['id'] ?? 0);
        $found = user_signup_meta([$id]);
        $meta  = $found[$id] ?? ['action' => '', 'invite' => false];
    }
    $action  = (string)($meta['action'] ?? '');
    $actions = user_signup_actions();
    if ($action !== '' && isset($actions[$action])) {
        $code = $actions[$action];
        if ($code === 'email'
            && (!empty($meta['invite']) || trim((string)($user['invite_used'] ?? '')) !== '')) {
            return 'invite';
        }

        return $code;
    }
    if (trim((string)($user['github_id'] ?? '')) !== '') {
        return 'github';
    }
    if (trim((string)($user['nodeloc_id'] ?? '')) !== '') {
        return 'nodeloc';
    }
    if (trim((string)($user['cloudflare_id'] ?? '')) !== '') {
        return 'cloudflare';
    }
    if (trim((string)($user['vcci_id'] ?? '')) !== '') {
        return 'vcci';
    }
    if (trim((string)($user['zerexa_id'] ?? '')) !== '') {
        return 'zerexa';
    }
    if (trim((string)($user['invite_used'] ?? '')) !== '') {
        return 'invite';
    }

    return 'unknown';
}

function user_signup_source_label(string $code): string
{
    return user_signup_labels()[$code] ?? 'Unknown';
}

/**
 * Display labels for a page of user rows, keyed by user id.
 *
 * @return array<int, string>
 */
function user_signup_labels_for(array $users): array
{
    $ids = [];
    foreach ($users as $user) {
        if (is_array($user) && (int)($user['id'] ?? 0) > 0) {
            $ids[] = (int)$user['id'];
        }
    }
    $meta = user_signup_meta($ids);
    $out  = [];
    foreach ($users as $user) {
        if (!is_array($user)) {
            continue;
        }
        $id = (int)($user['id'] ?? 0);
        $out[$id] = user_signup_source_label(
            user_signup_source($user, $meta[$id] ?? ['action' => '', 'invite' => false])
        );
    }

    return $out;
}
