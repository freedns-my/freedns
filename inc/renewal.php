<?php
declare(strict_types=1);

/**
 * freedns.my - domain validity: the 360-day renewal policy, notices and expiry.
 *
 * The policy was introduced on 2026-12-06. Accounts created before the cutoff keep what they had:
 * their names never expire and they are not limited by the registration quota. Accounts created on or
 * after the cutoff get a fixed starting quota (10 names by default) and every name they register is valid for
 * renewal_days (360 by default). Names under the suffixes in renewal_permanent_zones() are exempt from the
 * renewal cycle for every account, whatever its age. A name is renewed manually from the console, free of charge; before it
 * expires the holder gets three warnings (30/7/1 days by default). When a name is not renewed in time it
 * is suspended - its records are removed from the DNS provider, so the name stops resolving - and after
 * the grace period it is deleted and the label returns to the pool.
 *
 * Accounts that bind GitHub and star the configured GitHub repository can lift the quota limit
 * permanently (see inc/upgrade.php); a NodeLoc link is not required. That does not remove the renewal
 * cycle: only the number of names changes.
 *
 * Nothing here runs on its own: renewal-cron.php (or a manual request to it) drives renewal_process().
 */

/** Cached answer to "do the domains rows have the renewal columns?". */
function renewal_columns_ready(): bool
{
    if (isset($GLOBALS['FD_RENEWAL_COLS'])) {
        return (bool)$GLOBALS['FD_RENEWAL_COLS'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM domains LIKE 'expires_at'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_RENEWAL_COLS'] = $ready;

    return $ready;
}

function renewal_enabled(): bool
{
    return setting_bool('renewal_enabled', true) && renewal_columns_ready();
}

/** The moment the new policy starts; accounts registered earlier keep permanent names and no quota. */
function renewal_cutoff(): string
{
    $cutoff = trim((string)setting('renewal_cutoff', ''));
    if ($cutoff === '') {
        $cutoff = '2026-12-07 00:00:00';
    }

    return $cutoff;
}

/**
 * Suffixes whose names never enter the renewal cycle, whichever account registers them.  The list is
 * configurable in settings ("permanent_zones", comma/space separated); the three suffixes below are the
 * default for this registry.
 *
 * @return string[]
 */
function renewal_permanent_zones(): array
{
    $raw = strtolower(trim((string)setting('permanent_zones', 'new.tg,bbroot.com,ccwu.cc')));
    $out = [];
    foreach (preg_split('/[,\s]+/', $raw) ?: [] as $zone) {
        $zone = trim($zone, " \t\n\r\0\x0B.");
        if ($zone !== '') {
            $out[$zone] = true;
        }
    }

    return array_keys($out);
}

/** True when a name under this suffix is always permanent, regardless of who registers it. */
function renewal_zone_is_permanent(string $zoneName): bool
{
    return in_array(strtolower(trim($zoneName)), renewal_permanent_zones(), true);
}

function renewal_days(): int
{
    return max(1, min(3650, (int)setting('renewal_days', '360')));
}

function renewal_grace_days(): int
{
    return max(0, min(365, (int)setting('renewal_grace_days', '14')));
}

/** @return int[] highest threshold first, e.g. [30, 7, 1] */
function renewal_notice_days(): array
{
    $raw   = trim((string)setting('renewal_notice_days', '30,7,1'));
    $days  = [];
    foreach (explode(',', $raw) as $part) {
        $day = (int)trim($part);
        if ($day > 0 && $day < 3650) {
            $days[$day] = $day;
        }
    }
    if ($days === []) {
        $days = [30 => 30, 7 => 7, 1 => 1];
    }
    rsort($days);

    return array_values($days);
}

/**
 * True when this account was registered before the cutoff: its names never expire and it has no quota
 * limit. The policy_permanent column is written once by the migration, so changing the cutoff later
 * does not silently move accounts between the two policies.
 */
function user_policy_permanent(array $user): bool
{
    if (function_exists('user_is_merchant') && user_is_merchant($user)) {
        return true;
    }
    if (array_key_exists('policy_permanent', $user) && (string)$user['policy_permanent'] !== '') {
        return (int)$user['policy_permanent'] === 1;
    }

    $created = trim((string)($user['created_at'] ?? ''));

    return $created !== '' && $created < renewal_cutoff();
}

/** 'permanent' or 'renewable' - what a name registered by this account gets. */
function user_domain_policy(array $user): string
{
    return user_policy_permanent($user) ? 'permanent' : 'renewable';
}

/** The expires_at value for a name this account registers now; null means "never expires". */
function renewal_expiry_for_user(array $user, string $zoneName = ''): ?string
{
    $nl0NodelocPermanent = function_exists('nodeloc_nl0_is_permanent')
        && nodeloc_nl0_is_permanent($user, $zoneName);
    if (!renewal_enabled() || user_policy_permanent($user)
        || $nl0NodelocPermanent
        || ($zoneName !== '' && renewal_zone_is_permanent($zoneName))) {
        return null;
    }

    return date('Y-m-d H:i:s', time() + renewal_days() * 86400);
}

/** True when this row is subject to the renewal cycle (legacy rows carry no expiry). */
function domain_is_renewable(array $domain): bool
{
    return trim((string)($domain['expires_at'] ?? '')) !== '';
}

/** Whole days until the name expires; null for permanent names, negative when overdue. */
function renewal_days_left(array $domain): ?int
{
    $expires = trim((string)($domain['expires_at'] ?? ''));
    if ($expires === '') {
        return null;
    }
    $ts = strtotime($expires);
    if ($ts === false) {
        return null;
    }

    return (int)ceil(($ts - time()) / 86400);
}

/** A short state line for the console: "Renews on 2027-06-04", "Renews in 12 days", "Permanent". */
function renewal_state_text(array $domain, bool $zh): string
{
    $expires = trim((string)($domain['expires_at'] ?? ''));
    if ($expires === '') {
        return $zh ? '永久有效' : 'Permanent';
    }
    $ts = strtotime($expires);
    if ($ts === false) {
        return $zh ? '到期时间未知' : 'Renewal date unknown';
    }
    $days = renewal_days_left($domain);

    if ((string)($domain['status'] ?? '') === 'suspended') {
        $graceEnd = $ts + renewal_grace_days() * 86400;
        $graceLeft = (int)ceil(($graceEnd - time()) / 86400);

        return $zh
            ? '已过期 · 宽限期还剩 ' . max(0, $graceLeft) . ' 天'
            : 'Expired · ' . max(0, $graceLeft) . ' day(s) of grace left';
    }
    if ($days !== null && $days < 0) {
        return $zh ? '已过期' : 'Expired';
    }

    return $zh
        ? '续期日 ' . date('Y-m-d', $ts) . '（还剩 ' . max(0, (int)$days) . ' 天）'
        : 'Renews ' . date('Y-m-d', $ts) . ' (' . max(0, (int)$days) . ' day(s) left)';
}

/** Minimum number of days between two manual renewals. 0 disables the cooldown. */
function renewal_interval_days(): int
{
    return max(0, min(3650, (int)setting('renewal_interval_days', '60')));
}

/**
 * Whether the holder may renew this name now.
 *
 * The first renewal has no previous stamp and is allowed; after that the name waits renewal_interval_days
 * from renewed_at. Permanent names are reported separately so the UI can show the explanatory notice.
 *
 * @return array{ok:bool,reason:string,next_at:string,last_at:string}
 */
function domain_renewal_gate(array $domain): array
{
    if (!domain_is_renewable($domain)) {
        return ['ok' => false, 'reason' => 'permanent', 'next_at' => '', 'last_at' => ''];
    }
    $interval = renewal_interval_days();
    if ($interval <= 0) {
        return ['ok' => true, 'reason' => '', 'next_at' => '', 'last_at' => ''];
    }
    $last = trim((string)($domain['renewed_at'] ?? ''));
    if ($last === '') {
        // Never renewed before: the first manual renewal is allowed right away.
        return ['ok' => true, 'reason' => '', 'next_at' => '', 'last_at' => ''];
    }
    $lastTs = strtotime($last);
    if ($lastTs === false) {
        return ['ok' => true, 'reason' => '', 'next_at' => '', 'last_at' => $last];
    }
    $nextTs = $lastTs + $interval * 86400;
    $ok = time() >= $nextTs;

    return ['ok' => $ok, 'reason' => $ok ? '' : 'cooldown',
        'next_at' => $ok ? '' : date('Y-m-d H:i:s', $nextTs), 'last_at' => $last];
}

/**
 * Extends a name by renewal_days from today (or from the current expiry when that lies further in the
 * future). A suspended name is switched back on and republished. Free of charge.
 *
 * @return array{ok: bool, error: string, expires_at: string}
 */
function renew_domain(array $domain): array
{
    $id = (int)($domain['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'domain missing', 'expires_at' => ''];
    }
    if (!domain_is_renewable($domain)) {
        return ['ok' => false, 'error' => 'permanent', 'expires_at' => ''];
    }
    $gate = domain_renewal_gate($domain);
    if (empty($gate['ok'])) {
        return ['ok' => false, 'error' => (string)$gate['reason'], 'expires_at' => '',
            'next_at' => (string)$gate['next_at']];
    }

    $now     = time();
    $current = strtotime((string)($domain['expires_at'] ?? ''));
    $base    = $current === false ? $now : max($now, $current);
    $newTs   = $base + renewal_days() * 86400;
    $newAt   = date('Y-m-d H:i:s', $newTs);

    db_query(
        'UPDATE domains
            SET expires_at = ?, renewed_at = NOW(), renew_count = renew_count + 1, renewal_notices = ?,
                status = CASE WHEN status = \'suspended\' THEN \'active\' ELSE status END, updated_at = NOW()
          WHERE id = ?',
        [$newAt, '', $id]
    );

    $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$id]);
    /*
     * Only a suspended name was switched back on here and needs its records restored. An active
     * name keeps its published records untouched; renewing only moves the expiry date, so
     * republishing would spend provider requests for no DNS change (and must not overwrite a
     * delegation's NS records either).
     */
    $wasSuspended = (string)($domain['status'] ?? '') === 'suspended';
    if ($wasSuspended && $fresh !== null && (string)$fresh['status'] === 'active') {
        $records = function_exists('domain_records') ? domain_records($id) : [];
        $sync    = publish_sync_domain(
            $id,
            (string)$fresh['name'],
            (string)$fresh['zone'],
            $records,
            !empty($fresh['proxied'])
        );
        if (empty($sync['ok'])) {
            log_action('domain_renew_publish_failed', 'domain', $id,
                (string)$fresh['name'] . ': ' . (string)($sync['error'] ?? ''));
        }
    }

    log_action('domain_renewed', 'domain', $id,
        (string)$fresh['name'] . ' renewed until ' . $newAt);

    return ['ok' => true, 'error' => '', 'expires_at' => $newAt];
}

/** Collects the notice stages already mailed, as a list of ints. */
function renewal_notices_sent(array $domain): array
{
    $out = [];
    foreach (explode(',', (string)($domain['renewal_notices'] ?? '')) as $part) {
        $day = (int)trim($part);
        if ($day > 0) {
            $out[] = $day;
        }
    }

    return $out;
}

/** A bilingual plain-text mail; the account language decides which half comes first. */
function renewal_mail_body(string $kind, array $domain, int $daysLeft, int $graceDays): string
{
    $name    = (string)($domain['name'] ?? '');
    $expires = (string)($domain['expires_at'] ?? '');
    $date    = $expires !== '' ? date('Y-m-d', strtotime($expires)) : '';
    $dash    = rtrim(app_base_url(), '/') . '/account/domains.php';
    $title   = (string)setting('site_title', 'freedns.my');

    $en = [
        'soon' => "Hello,\n\nYour free name {$name} on {$title} will expire on {$date} (in {$daysLeft} day(s)).\n"
            . "Renew it for free from the console: {$dash}\n\n"
            . "Renewal is free of charge and extends the name by " . renewal_days() . " days. If it is not renewed in time, "
            . "the name stops resolving and after a {$graceDays}-day grace period it is deleted and the label returns to the pool.\n\n"
            . "If you no longer need the name, simply ignore this mail; no action is required.\n",
        'expired' => "Hello,\n\nYour free name {$name} on {$title} expired on {$date} and its records were removed, "
            . "so it no longer resolves.\nRenew it within {$graceDays} days to restore it: {$dash}\n\n"
            . "After the grace period the name is deleted and the label returns to the pool.\n",
        'deleted' => "Hello,\n\nYour free name {$name} on {$title} was not renewed after its expiry on {$date}, "
            . "so it has been deleted and the label returns to the pool.\nYou can register it again if it is still free: "
            . rtrim(app_base_url(), '/') . "/\n",
    ];
    $zh = [
        'soon' => "你好，\n\n你在 {$title} 的免费域名 {$name} 将于 {$date} 到期（还剩 {$daysLeft} 天）。\n"
            . "可以到控制台免费续期：{$dash}\n\n"
            . "续期不收费，每次延长 " . renewal_days() . " 天。若到期未续，域名会停止解析；"
            . "继续保留 {$graceDays} 天宽限期后删除，名字回到可注册池。\n\n"
            . "如果不再需要这个域名，忽略本邮件即可，无需操作。\n",
        'expired' => "你好，\n\n你在 {$title} 的免费域名 {$name}（{$date} 到期）已过期，解析记录已移除，"
            . "域名暂时无法解析。\n请在 {$graceDays} 天宽限期内续期恢复：{$dash}\n\n"
            . "宽限期结束后域名会被删除，名字回到可注册池。\n",
        'deleted' => "你好，\n\n你在 {$title} 的免费域名 {$name} 在 {$date} 到期后未续期，已被删除，名字回到可注册池。\n"
            . "如果仍然可用，欢迎重新注册：" . rtrim(app_base_url(), '/') . "/\n",
    ];

    return trim((string)($domain['_user_lang'] ?? 'en')) === 'zh' ? $zh[$kind] : $en[$kind];
}

/** Mails one renewal notice; failures are logged, never thrown. */
function renewal_send_mail(array $domain, string $event, int $daysLeft): bool
{
    $to = trim((string)($domain['_user_email'] ?? $domain['registrant_email'] ?? ''));
    if ($to === '' || !valid_email_addr($to)) {
        return false;
    }
    $title = (string)setting('site_title', 'freedns.my');
    $name  = (string)($domain['name'] ?? '');
    $zh    = trim((string)($domain['_user_lang'] ?? 'en')) === 'zh';
    $days  = renewal_notice_days();
    $soon  = $days !== [] ? (int)$days[0] : 0;

    $subject = $zh
        ? (($event === 'soon' ? "[{$title}] {$name} 将在 {$daysLeft} 天后到期"
            : ($event === 'expired' ? "[{$title}] {$name} 已过期" : "[{$title}] {$name} 已被删除")))
        : (($event === 'soon' ? "[{$title}] {$name} expires in {$daysLeft} day(s)"
            : ($event === 'expired' ? "[{$title}] {$name} has expired" : "[{$title}] {$name} was deleted")));

    $body = renewal_mail_body($event, $domain, $daysLeft, renewal_grace_days());
    try {
        return send_mail($to, $subject, $body);
    } catch (Throwable $e) {
        log_action('renewal_mail_failed', 'domain', (int)($domain['id'] ?? 0), $to . ': ' . $e->getMessage());

        return false;
    }
}

/**
 * Runs the renewal cycle: warnings, suspension at expiry, deletion after the grace period.
 *
 * @return array{checked:int, notices:int, suspended:int, deleted:int, errors:array<int,string>}
 */
function renewal_process(int $limit = 200): array
{
    $stats = ['checked' => 0, 'notices' => 0, 'suspended' => 0, 'deleted' => 0, 'errors' => []];
    if (!renewal_enabled()) {
        return $stats;
    }

    $limit = max(1, min(1000, $limit));
    $rows  = db_all(
        "SELECT d.*, u.email AS user_email, u.language AS user_language, u.policy_permanent AS user_permanent
           FROM domains d
           LEFT JOIN users u ON LOWER(u.email_lower) = LOWER(d.registrant_email)
          WHERE d.expires_at IS NOT NULL
            AND d.status IN ('active', 'suspended')
          ORDER BY d.expires_at ASC
          LIMIT " . $limit
    ) ?: [];

    $noticeDays = renewal_notice_days();
    $grace      = renewal_grace_days();
    $now        = time();

    foreach ($rows as $domain) {
        $stats['checked']++;
        $domain['_user_email'] = (string)($domain['user_email'] ?? $domain['registrant_email'] ?? '');
        $domain['_user_lang']  = str_starts_with(strtolower((string)($domain['user_language'] ?? '')), 'zh')
            ? 'zh' : 'en';

        $expiresTs = strtotime((string)$domain['expires_at']);
        if ($expiresTs === false) {
            continue;
        }
        $id     = (int)$domain['id'];
        $status = (string)$domain['status'];

        if ($status === 'active' && $now >= $expiresTs) {
            db_query("UPDATE domains SET status = 'suspended', updated_at = NOW() WHERE id = ?", [$id]);
            if (function_exists('suspend_domain_clear_records')) {
                suspend_domain_clear_records($id, 'domain expired', 'renewal');
            }
            $remove = publish_remove_domain($id, (string)$domain['zone'], false);
            if (empty($remove['ok'])) {
                $stats['errors'][] = $domain['name'] . ': ' . (string)($remove['error'] ?? 'remove failed');
            }
            log_action('domain_expired', 'domain', $id,
                (string)$domain['name'] . ' expired on ' . (string)$domain['expires_at'] . ', suspended');
            renewal_send_mail($domain, 'expired', 0);
            $stats['suspended']++;
            continue;
        }

        if ($status === 'suspended') {
            if ($now >= $expiresTs + $grace * 86400) {
                db_query("UPDATE domains SET status = 'deleted', updated_at = NOW() WHERE id = ?", [$id]);
                publish_remove_domain($id, (string)$domain['zone'], true);
                log_action('domain_deleted_after_expiry', 'domain', $id,
                    (string)$domain['name'] . ' deleted after the ' . $grace . '-day grace period');
                renewal_send_mail($domain, 'deleted', 0);
                $stats['deleted']++;
            }
            continue;
        }

        // Active and not yet expired: send at most one warning per run, highest threshold first.
        $daysLeft = (int)ceil(($expiresTs - $now) / 86400);
        $sent     = renewal_notices_sent($domain);
        foreach ($noticeDays as $threshold) {
            if ($daysLeft > $threshold || in_array($threshold, $sent, true)) {
                continue;
            }
            if (renewal_send_mail($domain, 'soon', $daysLeft)) {
                $sent[] = $threshold;
                db_query('UPDATE domains SET renewal_notices = ? WHERE id = ?', [implode(',', $sent), $id]);
                log_action('renewal_notice', 'domain', $id,
                    (string)$domain['name'] . ': ' . $threshold . '-day warning mailed to ' . $domain['_user_email']);
                $stats['notices']++;
            }
            break;
        }
    }

    return $stats;
}


/**
 * Applies the policy cutoff once: every account created before the cutoff becomes permanent and
 * unlimited, its names never expire; names already held by newer accounts get their first expiry.
 * Idempotent, so the back-office button can be pressed again after a mistake.
 *
 * @return array{legacy:int, permanent:int, renewable:int}
 */
function renewal_apply_legacy_policy(): array
{
    $cutoff = renewal_cutoff();
    $days   = renewal_days();
    $permZones = renewal_permanent_zones();

    $legacy = (int)db_value('SELECT COUNT(*) FROM users WHERE created_at < ?', [$cutoff], 0);
    db_query(
        'UPDATE users SET policy_permanent = 1, quota_unlimited = 1, quota_limit = NULL WHERE created_at < ?',
        [$cutoff]
    );

    $zonePermanent = 0;
    if (renewal_columns_ready() && $permZones !== []) {
        $ph = implode(',', array_fill(0, count($permZones), '?'));
        db_query(
            "UPDATE domains SET expires_at = NULL, renewal_notices = ''
              WHERE status NOT IN ('rejected', 'deleted') AND zone IN ($ph)",
            $permZones
        );
        $zonePermanent = (int)db_value(
            "SELECT COUNT(*) FROM domains
              WHERE status NOT IN ('rejected', 'deleted') AND zone IN ($ph)",
            $permZones,
            0
        );
    }

    $permanent = 0;
    if (renewal_columns_ready()) {
        db_query(
            "UPDATE domains d SET d.expires_at = NULL
              WHERE d.status NOT IN ('rejected', 'deleted') AND d.expires_at IS NOT NULL
                AND EXISTS (SELECT 1 FROM users u
                             WHERE u.email_lower = LOWER(d.registrant_email)
                               AND u.policy_permanent = 1)",
            []
        );
        $permSql = '';
        $permParams = [];
        if ($permZones !== []) {
            $permSql = ' AND d.zone NOT IN (' . implode(',', array_fill(0, count($permZones), '?')) . ')';
            $permParams = $permZones;
        }
        /* NodeLoc first-registration accounts keep permanent nl0.net names even when this
         * idempotent migration is pressed again: do not give those rows a new expiry. */
        $nodelocNl0Sql = '';
        if (function_exists('nodeloc_first_signup_column_ready') && nodeloc_first_signup_column_ready()) {
            $nodelocNl0Sql = " AND NOT (d.zone = 'nl0.net' AND EXISTS (
                                  SELECT 1 FROM users u2
                                   WHERE u2.email_lower = LOWER(d.registrant_email)
                                     AND u2.nodeloc_first_signup = 1))";
        }
        db_query(
            'UPDATE domains d
                SET d.expires_at = DATE_ADD(COALESCE(d.created_at, NOW()), INTERVAL ' . $days . ' DAY)
              WHERE d.expires_at IS NULL
                AND d.status NOT IN (\'rejected\', \'deleted\')
                AND d.zone NOT IN (SELECT z.name FROM zones z WHERE z.provider = \'zerexa\')' . $permSql . '
                AND EXISTS (SELECT 1 FROM users u
                             WHERE u.email_lower = LOWER(d.registrant_email)
                               AND u.policy_permanent = 0)' . $nodelocNl0Sql,
            $permParams
        );
        $permanent = (int)db_value(
            "SELECT COUNT(*) FROM domains WHERE expires_at IS NULL AND status NOT IN ('rejected', 'deleted')",
            [],
            0
        );
    }

    $renewable = renewable_count();

    set_setting('quota_grandfather_at', $cutoff);
    log_action('policy_cutoff_applied', 'settings', null,
        'legacy accounts before ' . $cutoff . ': ' . $legacy . '; permanent names: ' . $permanent
        . ' (always-permanent suffixes: ' . $zonePermanent . '); renewable names: ' . $renewable);

    return ['legacy' => $legacy, 'permanent' => $permanent, 'renewable' => $renewable];
}

/** How many names follow the renewal cycle. */
function renewable_count(): int
{
    if (!renewal_columns_ready()) {
        return 0;
    }

    return (int)db_value("SELECT COUNT(*) FROM domains WHERE expires_at IS NOT NULL AND status NOT IN ('rejected', 'deleted')", [], 0);
}
