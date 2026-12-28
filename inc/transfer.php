<?php
declare(strict_types=1);

/**
 * freedns.my - transfer requests (tickets) for names published through DNSHE.
 *
 * The holder applies in the console, the owner answers in the back office and, when approving, pastes the
 * transfer code obtained manually in the DNSHE panel; the registry relays that code to the recipient by
 * mail and starts a 72 hour clock. The recipient redeems it at DNSHE and confirms here (with the account
 * whose e-mail the ticket names), which moves the registry's ownership. While a ticket is open or
 * approved the records of that name are locked.
 */

const FD_TRANSFER_HOURS = 72;
const FD_TRANSFER_MIN_AGE_DAYS = 30;

function transfer_table_ready(): bool
{
    if (isset($GLOBALS['FD_TRANSFER_TABLE'])) {
        return (bool)$GLOBALS['FD_TRANSFER_TABLE'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'transfer\\_requests'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_TRANSFER_TABLE'] = $ready;

    return $ready;
}

function transfer_enabled(): bool
{
    return setting_bool('transfer_enabled', true) && transfer_table_ready();
}

/** DNSHE does not allow a registered subdomain to be deleted, so a transfer is the only way out. */
function transfer_suffix_ok(string $zoneName): bool
{
    return publish_provider($zoneName) === 'dnshe';
}

/** Short localized message for the transfer page (zh/zh-hant use Chinese; others English). */
function transfer_localized(string $zh, string $en): string
{
    return function_exists('is_zh') && is_zh() ? $zh : $en;
}

/** When the name was registered: use the approval date, falling back to the request date. */
function transfer_registered_at(array $domain): string
{
    $decided = trim((string)($domain['decided_at'] ?? ''));

    return $decided !== '' ? $decided : trim((string)($domain['created_at'] ?? ''));
}

/** Whole days since registration; 0 when the date is missing or invalid. */
function transfer_age_days(array $domain): int
{
    $at = transfer_registered_at($domain);
    $ts = $at === '' ? false : strtotime($at);
    if ($ts === false || $ts > time()) {
        return 0;
    }

    return (int)floor((time() - $ts) / 86400);
}

/** DNSHE transfer-out eligibility: DNSHE suffix, active, registered >30 days, no running ticket. */
function transfer_dnshe_eligible(array $domain): bool
{
    return transfer_suffix_ok((string)($domain['zone'] ?? ''))
        && (string)($domain['status'] ?? '') === 'active'
        && transfer_age_days($domain) >= FD_TRANSFER_MIN_AGE_DAYS
        && transfer_active_for_domain((int)($domain['id'] ?? 0)) === null;
}

function transfer_by_id(int $id): ?array
{
    if (!transfer_table_ready() || $id <= 0) {
        return null;
    }

    return db_one('SELECT * FROM transfer_requests WHERE id = ?', [$id]);
}

function transfer_messages(int $requestId): array
{
    if (!transfer_table_ready()) {
        return [];
    }

    return db_all('SELECT * FROM transfer_messages WHERE request_id = ? ORDER BY id ASC', [$requestId]);
}

/** The ticket that currently holds a name (open or approved), or null. */
function transfer_active_for_domain(int $domainId): ?array
{
    if (!transfer_table_ready()) {
        return null;
    }

    return db_one(
        "SELECT * FROM transfer_requests WHERE domain_id = ? AND status IN ('open', 'approved')
         ORDER BY id DESC LIMIT 1",
        [$domainId]
    );
}

/** True while the records of that name may not be changed. */
function transfer_domain_locked(int $domainId): bool
{
    return transfer_active_for_domain($domainId) !== null;
}

function transfer_idle_message(): string
{
    return t('transfer.locked');
}

function transfer_seconds_left(?array $request): int
{
    if ($request === null || (string)$request['status'] !== 'approved' || empty($request['expires_at'])) {
        return 0;
    }
    $until = strtotime((string)$request['expires_at']);

    return ($until === false || $until <= time()) ? 0 : $until - time();
}

function transfer_status_text(string $status): string
{
    return t('transfer.status_' . $status);
}

/** Expires the tickets nobody accepted in time. */
function transfer_sweep(): int
{
    if (!transfer_table_ready()) {
        return 0;
    }

    $rows = db_all(
        "SELECT id, domain_id FROM transfer_requests WHERE status = 'approved' AND expires_at IS NOT NULL
         AND expires_at < NOW()"
    );
    foreach ($rows as $row) {
        db_query("UPDATE transfer_requests SET status = 'expired', updated_at = NOW() WHERE id = ?",
            [(int)$row['id']]);
        log_action('transfer_expired', 'domain', (int)$row['domain_id'], 'Ticket ' . (int)$row['id'] . ' expired');
    }

    return count($rows);
}

/** Adds one message to the thread and returns its id. */
function transfer_message_add(int $requestId, string $author, string $name, string $body, bool $mailed): int
{
    db_query(
        'INSERT INTO transfer_messages (request_id, author, author_name, body, mailed, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())',
        [$requestId, $author, $name, $body, $mailed ? 1 : 0]
    );

    return (int)db()->lastInsertId();
}

/** Mails one line of the thread. $to is the address that should read it. */
function transfer_mail(string $to, string $subjectKey, array $args, string $body, string $language, string $stream = 'transactional'): bool
{
    // The account may have switched transfer notices off (see inc/mailpref.php). Everything about a
    // transfer goes through here, so one check covers the whole feature.
    if (!mail_pref_allows($to, 'transfer')) {
        log_action('mail_skipped', 'transfer', null, 'transfer notice to ' . $to . ' not wanted');

        return true;
    }

    $previous = lang_switch($language);
    $subject  = t($subjectKey, ...$args);
    $lines    = array_merge(
        [t('mail.dear', $to), ''],
        [$body],
        ['', url('account/transfers.php'), '', t('mail.transfer_footer'), '', setting('site_title', 'freedns.my')]
    );
    lang_switch($previous);

    return send_mail($to, $subject, implode("\n", $lines), $stream);
}

/** The holder applies for a transfer. */
function transfer_create(array $domain, array $user, string $recipientName, string $recipientEmail, string $reason): array
{
    if (!transfer_enabled()) {
        return ['ok' => false, 'error' => t('val.transfer_off')];
    }
    if (!transfer_suffix_ok((string)$domain['zone'])) {
        return ['ok' => false, 'error' => t('val.transfer_suffix')];
    }
    if ((string)$domain['status'] !== 'active') {
        return ['ok' => false, 'error' => t('val.transfer_not_active')];
    }
    if (transfer_age_days($domain) < FD_TRANSFER_MIN_AGE_DAYS) {
        return ['ok' => false, 'error' => transfer_localized(
            '域名注册需超过 30 天才能申请 DNSHE 转出工单（当前仅注册 ' . transfer_age_days($domain) . ' 天）。',
            'The name must have been registered for more than 30 days to open a DNSHE transfer ticket (currently '
                . transfer_age_days($domain) . ' day(s) old).'
        )];
    }
    if (transfer_active_for_domain((int)$domain['id']) !== null) {
        return ['ok' => false, 'error' => t('val.transfer_pending')];
    }
    if (!valid_email_addr($recipientEmail)) {
        return ['ok' => false, 'error' => t('val.transfer_recipient')];
    }
    if (strcasecmp($recipientEmail, (string)$user['email']) === 0) {
        return ['ok' => false, 'error' => t('val.transfer_self')];
    }
    if (trim($recipientName) === '') {
        return ['ok' => false, 'error' => t('val.transfer_recipient')];
    }

    db_query(
        'INSERT INTO transfer_requests (domain_id, requester_email, requester_user, recipient_name,
            recipient_email, reason, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, \'open\', NOW(), NOW())',
        [
            (int)$domain['id'], (string)$user['email'], (int)$user['id'],
            $recipientName, $recipientEmail, $reason,
        ]
    );
    $id = (int)db()->lastInsertId();
    log_action('transfer_opened', 'domain', (int)$domain['id'],
        'Ticket ' . $id . ' for ' . (string)$domain['name'] . ' to ' . $recipientEmail);

    $admin = trim((string)setting('notify_admin_email', ''));
    if ($admin !== '') {
        transfer_mail(
            $admin,
            'mail.transfer_new_subject',
            [(string)$domain['name']],
            t('mail.transfer_new_body', (string)$domain['name'], (string)$user['email'], $recipientName, $recipientEmail),
            'en', 'management');
    }

    return ['ok' => true, 'error' => '', 'id' => $id];
}

/**
 * PUSH a name to another existing FreeDNS account. This is immediate and has no registration-age or
 * suffix restriction. The provider subdomain, records and delegation stay exactly where they are:
 * ownership follows the registrant e-mail. Outgoing holder credentials and read-only shares are revoked.
 *
 * @return array{ok:bool, error:string, recipient_username:string, recipient_email:string}
 */
function transfer_push(array $domain, array $user, string $recipient): array
{
    $fail = static function (string $zh, string $en): array {
        return ['ok' => false, 'error' => transfer_localized($zh, $en),
            'recipient_username' => '', 'recipient_email' => ''];
    };
    $domainId  = (int)($domain['id'] ?? 0);
    $recipient = trim($recipient);
    if ($domainId <= 0) {
        return $fail('找不到这个域名。', 'That name could not be found.');
    }
    if ($recipient === '') {
        return $fail('请填写接收方的 FreeDNS 用户名或注册邮箱。',
            "Enter the recipient's FreeDNS username or registered e-mail.");
    }
    if (!function_exists('users_table_ready') || !users_table_ready()) {
        return $fail('账户功能暂时不可用，请稍后再试。', 'Accounts are unavailable right now; try again shortly.');
    }

    $key = strtolower($recipient);
    try {
        $target = db_one(
            'SELECT * FROM users WHERE username_lower = ? OR email_lower = ? LIMIT 1',
            [$key, $key]
        );
    } catch (Throwable $e) {
        return $fail('PUSH 失败，请稍后再试。', 'The PUSH could not be completed; try again shortly.');
    }
    if ($target === null) {
        return $fail('未找到该 FreeDNS 账户，请确认用户名或注册邮箱。',
            'No FreeDNS account matches that username or registered e-mail.');
    }
    if ((int)$target['id'] === (int)($user['id'] ?? 0)
        || strcasecmp((string)$target['email'], (string)($user['email'] ?? '')) === 0) {
        return $fail('不能 PUSH 给自己的账户。', 'You cannot PUSH a name to your own account.');
    }
    if ((string)($target['status'] ?? '') !== 'active') {
        return $fail('接收方账户尚未激活或已被停用。',
            'The recipient account is not active (unverified or suspended).');
    }

    $pdo = db();
    $fresh = null;
    try {
        $pdo->beginTransaction();
        $fresh = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$domainId]);
        if ($fresh === null
            || strcasecmp((string)$fresh['registrant_email'], (string)($user['email'] ?? '')) !== 0) {
            $pdo->rollBack();
            return $fail('该域名不属于你的账户。', 'That name does not belong to your account.');
        }
        if ((string)$fresh['status'] !== 'active') {
            $pdo->rollBack();
            return $fail('只有生效中的域名可以 PUSH。', 'Only an active name can be PUSHed.');
        }
        if (transfer_active_for_domain($domainId) !== null) {
            $pdo->rollBack();
            return $fail('该域名有进行中的转出工单，请先撤回或等待工单结束。',
                'A transfer ticket is running for that name; withdraw or finish it first.');
        }
        $pendingChanges = 0;
        try {
            $pendingChanges = (int)db_value(
                "SELECT COUNT(*) FROM change_requests WHERE domain_id = ? AND status = 'pending'",
                [$domainId], 0
            );
        } catch (Throwable $e) {
            $pendingChanges = 0;
        }
        if ($pendingChanges > 0) {
            $pdo->rollBack();
            return $fail('该域名有待处理的记录修改，请先处理后再 PUSH。',
                'That name has a pending record change; finish it before PUSHing.');
        }

        domain_revoke_holder_access($domainId);
        db_query(
            'UPDATE domains SET registrant_name = ?, registrant_email = ?, updated_at = NOW() WHERE id = ?',
            [(string)$target['username'], (string)$target['email'], $domainId]
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return $fail('PUSH 失败，请稍后再试。', 'The PUSH could not be completed; try again shortly.');
    }

    try {
        log_action('domain_pushed', 'domain', $domainId,
            (string)($fresh['name'] ?? ('#' . $domainId)) . ': ' . (string)($user['email'] ?? '')
            . ' -> ' . (string)$target['email'] . ' (by ' . (string)($user['username'] ?? '') . ')');
    } catch (Throwable $e) {
        // Ownership already moved; the audit write must not turn that into a failure.
    }

    return ['ok' => true, 'error' => '', 'recipient_username' => (string)$target['username'],
        'recipient_email' => (string)$target['email']];
}

/** The owner approves: the code he took from DNSHE is relayed to the recipient and the clock starts. */
function transfer_approve(int $id, string $code, string $note, string $staff): array
{
    $request = transfer_by_id($id);
    if ($request === null) {
        return ['ok' => false, 'error' => 'That ticket does not exist.'];
    }
    if ((string)$request['status'] !== 'open') {
        return ['ok' => false, 'error' => 'Only an open ticket can be approved.'];
    }
    if (trim($code) === '') {
        return ['ok' => false, 'error' => 'Paste the transfer code you obtained in the DNSHE panel first.'];
    }

    $domain = db_one('SELECT * FROM domains WHERE id = ?', [(int)$request['domain_id']]);
    $until  = date('Y-m-d H:i:s', time() + FD_TRANSFER_HOURS * 3600);

    db_query(
        "UPDATE transfer_requests SET status = 'approved', transfer_code = ?, issued_at = NOW(),
            expires_at = ?, decided_by = ?, updated_at = NOW() WHERE id = ?",
        [$code, $until, $staff, $id]
    );
    if ($note !== '') {
        transfer_message_add($id, 'staff', $staff, $note, false);
    }
    log_action('transfer_approved', 'domain', (int)$request['domain_id'],
        'Ticket ' . $id . ' approved; code issued, expires ' . $until);

    $language = (string)($domain['language'] ?? 'en');
    if (mail_pref_allows((string)$request['recipient_email'], 'transfer')) {
        transfer_mail(
            (string)$request['recipient_email'],
            'mail.transfer_code_subject',
            [(string)($domain['name'] ?? '')],
            t(
                'mail.transfer_code_body',
                (string)($domain['name'] ?? ''),
                $code,
                (string)$until,
                (string)$request['requester_email']
            ),
            $language
        );
    }
    transfer_mail(
        (string)$request['requester_email'],
        'mail.transfer_approved_subject',
        [(string)($domain['name'] ?? '')],
        t('mail.transfer_approved_body', (string)($domain['name'] ?? ''), (string)$request['recipient_email'],
            (string)$until),
        $language
    );

    return ['ok' => true, 'error' => ''];
}

function transfer_reject(int $id, string $note, string $staff): array
{
    $request = transfer_by_id($id);
    if ($request === null) {
        return ['ok' => false, 'error' => 'That ticket does not exist.'];
    }
    if (!in_array((string)$request['status'], ['open', 'approved'], true)) {
        return ['ok' => false, 'error' => 'That ticket is already closed.'];
    }

    db_query(
        "UPDATE transfer_requests SET status = 'rejected', transfer_code = NULL, decided_by = ?,
            updated_at = NOW() WHERE id = ?",
        [$staff . ($note === '' ? '' : ': ' . $note), $id]
    );
    if ($note !== '') {
        transfer_message_add($id, 'staff', $staff, $note, false);
    }
    log_action('transfer_rejected', 'domain', (int)$request['domain_id'], 'Ticket ' . $id . ' rejected');

    $domain   = db_one('SELECT * FROM domains WHERE id = ?', [(int)$request['domain_id']]);
    $language = (string)($domain['language'] ?? 'en');
    transfer_mail(
        (string)$request['requester_email'],
        'mail.transfer_rejected_subject',
        [(string)($domain['name'] ?? '')],
        t('mail.transfer_rejected_body', (string)($domain['name'] ?? ''), $note),
        $language, 'management');

    return ['ok' => true, 'error' => ''];
}

/**
 * Moves the ownership to the recipient. The recipient has to be signed in with the account whose e-mail
 * the ticket names, which is exactly the address the transfer code was sent to.
 */
function transfer_complete(int $id, string $staff, bool $byRecipient): array
{
    $request = transfer_by_id($id);
    if ($request === null) {
        return ['ok' => false, 'error' => 'That ticket does not exist.'];
    }
    if ((string)$request['status'] !== 'approved') {
        return ['ok' => false, 'error' => 'That ticket is not waiting for an acceptance.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        // Domain first, just as PUSH does. Recheck the approved ticket while both
        // locks are held: a decision made for an old holder cannot move a later one.
        $domain = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [(int)$request['domain_id']]);
        $request = db_one('SELECT * FROM transfer_requests WHERE id = ? FOR UPDATE', [$id]);
        if ($domain === null || $request === null || (int)$domain['id'] !== (int)$request['domain_id']
            || $domain['status'] !== 'active' || $request['status'] !== 'approved' || transfer_seconds_left($request) <= 0
            || strcasecmp((string)$domain['registrant_email'], (string)$request['requester_email']) !== 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => t('instant.changed')];
        }
        db_query('UPDATE domains SET registrant_name = ?, registrant_email = ?, updated_at = NOW() WHERE id = ?',
            [(string)$request['recipient_name'], (string)$request['recipient_email'], (int)$domain['id']]);
        db_query("UPDATE transfer_requests SET status = 'accepted', decided_by = ?, updated_at = NOW() WHERE id = ?",
            [$staff, $id]);
        domain_revoke_holder_access((int)$domain['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_action('transfer_failed', 'transfer', $id, mb_substr($e->getMessage(), 0, 200));
        return ['ok' => false, 'error' => t('val.save_error')];
    }
    log_action('transfer_completed', 'domain', (int)$domain['id'],
        'Ticket ' . $id . ': ' . (string)$domain['name'] . ' moved to ' . (string)$request['recipient_email']
        . ($byRecipient ? ' (confirmed by the recipient)' : ' (confirmed by the operator)'));

    $language = (string)($domain['language'] ?? 'en');
    transfer_mail(
        (string)$request['recipient_email'],
        'mail.transfer_done_subject',
        [(string)$domain['name']],
        t('mail.transfer_done_body', (string)$domain['name'], (string)$request['requester_email']),
        $language
    );
    transfer_mail(
        (string)$request['requester_email'],
        'mail.transfer_done_subject',
        [(string)$domain['name']],
        t('mail.transfer_done_holder_body', (string)$domain['name'], (string)$request['recipient_email']),
        $language
    );

    return ['ok' => true, 'error' => ''];
}

/** The tickets of one address: as the holder and as the recipient. */
function transfer_list_for_email(string $email): array
{
    if (!transfer_table_ready()) {
        return [];
    }

    return db_all(
        'SELECT r.*, d.name, d.zone, d.status AS domain_status FROM transfer_requests r
         JOIN domains d ON d.id = r.domain_id
         WHERE r.requester_email = ? OR r.recipient_email = ?
         ORDER BY (r.status IN (\'open\', \'approved\')) DESC, r.id DESC LIMIT 50',
        [$email, $email]
    );
}
