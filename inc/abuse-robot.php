<?php
declare(strict_types=1);

/**
 * freedns.my - strict abuse robot.
 *
 * Hard bans (account + all domains + DNS + all observed IPs):
 *   - abuse scanner verdict "suspect"
 *   - any open abuse report
 *
 * Review flags (no ban, operator informed):
 *   - one label registered on many suffixes in a short window
 *   - vague / generic registration reason (e.g. "自己的小网站")
 *   - NSFW wording in the registration reason
 */

function abuse_robot_flags_ready(): bool
{
    if (isset($GLOBALS['FD_ABUSE_ROBOT_FLAGS'])) {
        return (bool)$GLOBALS['FD_ABUSE_ROBOT_FLAGS'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'abuse_robot_flags'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_ABUSE_ROBOT_FLAGS'] = $ready;

    return $ready;
}

function abuse_robot_admin_email(): string
{
    $email = trim((string)setting('notify_admin_email', ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return $email;
    }

    return 'support@freedns.my';
}

function abuse_robot_notify(string $subject, string $body): void
{
    try {
        send_mail(abuse_robot_admin_email(), '[freedns.my robot] ' . $subject, $body, 'management');
    } catch (Throwable $e) {
        log_action('abuse_robot_mail_failed', 'settings', null, $e->getMessage());
    }
}

/** @return bool true when this is a newly created flag */
function abuse_robot_flag(string $kind, int $userId, int $domainId, string $fingerprint, string $detail, bool $notify = true): bool
{
    if (!abuse_robot_flags_ready()) {
        return false;
    }
    $fingerprint = mb_substr($fingerprint, 0, 190);
    try {
        $stmt = db_query(
            "INSERT IGNORE INTO abuse_robot_flags (kind, fingerprint, user_id, domain_id, detail, status, created_at)
             VALUES (?, ?, ?, ?, ?, 'open', NOW())",
            [$kind, $fingerprint, $userId, $domainId ?: null, mb_substr($detail, 0, 500)]
        );
        if ($stmt->rowCount() < 1) {
            return false;
        }
    } catch (Throwable $e) {
        return false;
    }
    log_action('abuse_robot_flag', 'user', $userId > 0 ? $userId : null, $kind . ': ' . $detail);
    if ($notify) {
        abuse_robot_notify('需人工核查：' . $kind, "类型：{$kind}\n用户 ID：{$userId}\n域名 ID：{$domainId}\n\n{$detail}");
    }

    return true;
}

/** Scans a small batch of active domains that have not been checked recently. */
function abuse_robot_scan_active(int $limit = 10, int $staleHours = 12): array
{
    if (!function_exists('abuse_scan_batch')) {
        return ['checked' => 0, 'suspect' => 0, 'clean' => 0, 'error' => 0];
    }
    try {
        return abuse_scan_batch($limit, $staleHours);
    } catch (Throwable $e) {
        log_action('abuse_robot_scan_failed', 'settings', null, $e->getMessage());
        return ['checked' => 0, 'suspect' => 0, 'clean' => 0, 'error' => 0];
    }
}

/** Suspends one domain even when its owner account is gone or not found. */
function abuse_robot_suspend_domain(int $domainId, string $reason): bool
{
    $domain = db_one('SELECT * FROM domains WHERE id = ? LIMIT 1', [$domainId]);
    if ($domain === null || !in_array((string)$domain['status'], ['active', 'pending'], true)) {
        return false;
    }
    try {
        $name = (string)$domain['name'];
        $zone = (string)$domain['zone'];
        if (function_exists('ns_domain_delegated') && ns_domain_delegated($domainId)) {
            ns_clear($domain);
        }
        if (function_exists('publish_remove_domain')) {
            publish_remove_domain($domainId, $zone, false);
        }
        if (function_exists('publish_forget_mapping')) {
            publish_forget_mapping($domainId);
        }
        db_query('DELETE FROM records WHERE domain_id = ?', [$domainId]);
        try {
            db_query('DELETE FROM change_requests WHERE domain_id = ?', [$domainId]);
        } catch (Throwable $e) {
            // optional table
        }
        db_query(
            "UPDATE domains SET status = 'suspended', delegated = 0, nameservers = NULL, glue = NULL,
                admin_note = ?, updated_at = NOW() WHERE id = ?",
            [mb_substr($reason, 0, 250), $domainId]
        );
        log_action('abuse_robot_domain_suspended', 'domain', $domainId, $name . ': ' . $reason);
        if (function_exists('spamlist_on_domain_suspended')) {
            spamlist_on_domain_suspended($domainId, $reason, 'robot');
        }

        return true;
    } catch (Throwable $e) {
        log_action('abuse_robot_domain_suspend_failed', 'domain', $domainId, (string)$domain['name'] . ': ' . $e->getMessage());
        return false;
    }
}

/** @return array{checked:int,banned:int,domains_banned:int,errors:string[]} */
function abuse_robot_process_scans(int $limit = 50): array
{
    $out = ['checked' => 0, 'banned' => 0, 'domains_banned' => 0, 'errors' => []];
    $rows = db_all(
        "SELECT * FROM abuse_scan
          WHERE verdict = 'suspect'
            AND handled NOT IN ('ignored','whitelisted')
            AND (handled_by IS NULL OR handled_by <> 'robot')
          ORDER BY id ASC LIMIT " . max(1, min(200, $limit))
    );
    foreach ($rows as $scan) {
        $out['checked']++;
        $domainId = (int)($scan['domain_id'] ?? 0);
        $domain = db_one('SELECT * FROM domains WHERE id = ? LIMIT 1', [$domainId]);
        $user = null;
        if ($domain !== null) {
            $user = db_one('SELECT * FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1',
                [(string)$domain['registrant_email']]);
        }
        if ($user !== null) {
            $ban = account_ban_user((int)$user['id'],
                'abuse scan: score ' . (int)$scan['score'] . ' (' . mb_substr((string)$scan['reasons'], 0, 150) . ')',
                'robot');
            if (!empty($ban['ok']) && empty($ban['already'])) {
                $out['banned']++;
            }
            if (empty($ban['ok'])) {
                $out['errors'][] = (string)($domain['name'] ?? '#' . $domainId) . ': ' . implode('; ', (array)$ban['errors']);
            }
        } elseif ($domain !== null && abuse_robot_suspend_domain($domainId,
            'abuse scan without a reachable owner: score ' . (int)$scan['score'])) {
            $out['domains_banned']++;
        } else {
            $out['errors'][] = 'scan #' . (int)$scan['id'] . ': domain/owner not found';
        }
        db_query("UPDATE abuse_scan SET handled = 'suspended', handled_at = NOW(), handled_by = 'robot' WHERE id = ?",
            [(int)$scan['id']]);
    }

    return $out;
}

/** @return array{checked:int,banned:int,errors:string[]} */
function abuse_robot_process_reports(int $limit = 50): array
{
    $out = ['checked' => 0, 'banned' => 0, 'domains_banned' => 0, 'errors' => []];
    $rows = db_all("SELECT * FROM abuse_reports WHERE status = 'open' ORDER BY id ASC LIMIT " . max(1, min(200, $limit)));
    foreach ($rows as $report) {
        $out['checked']++;
        $name = trim((string)($report['domain'] ?? ''));
        $domain = $name !== '' ? db_one('SELECT * FROM domains WHERE LOWER(name) = LOWER(?) LIMIT 1', [$name]) : null;
        $user = $domain !== null
            ? db_one('SELECT * FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1', [(string)$domain['registrant_email']])
            : null;
        if ($user !== null) {
            $ban = account_ban_user((int)$user['id'],
                'abuse report #' . (int)$report['id'] . ': ' . mb_substr((string)$report['kind'], 0, 60),
                'robot');
            if (!empty($ban['ok']) && empty($ban['already'])) {
                $out['banned']++;
            }
        } elseif ($domain !== null && (string)$domain['status'] === 'active'
            && abuse_robot_suspend_domain((int)$domain['id'],
                'abuse report without a reachable owner: ' . mb_substr((string)$report['kind'], 0, 60))) {
            $out['domains_banned']++;
        } else {
            $out['errors'][] = 'report #' . (int)$report['id'] . ': domain/owner not found';
        }
        db_query(
            "UPDATE abuse_reports SET status = 'resolved', note = ?, decided_by = 'robot', updated_at = NOW() WHERE id = ? AND status = 'open'",
            ['auto-ban robot: ' . mb_substr((string)($report['message'] ?? ''), 0, 120), (int)$report['id']]
        );
    }

    return $out;
}

/** Flags bulk same-label registrations and unclear/NSFW application reasons; never bans by itself. */
function abuse_robot_flags(): array
{
    $out = ['bulk' => 0, 'vague' => 0, 'nsfw' => 0, 'errors' => []];
    if (!abuse_robot_flags_ready()) {
        return $out;
    }

    // Same label on many suffixes by one account in the last 24 hours.
    $bulk = db_all(
        "SELECT u.id AS uid, u.username, u.email, d.label,
                COUNT(*) AS n, GROUP_CONCAT(d.name ORDER BY d.name SEPARATOR ', ') AS names
           FROM domains d JOIN users u ON LOWER(u.email) = LOWER(d.registrant_email)
          WHERE d.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            AND d.status NOT IN ('deleted','rejected')
            AND u.status = 'active'
          GROUP BY u.id, u.username, u.email, d.label
         HAVING COUNT(*) >= 3
          ORDER BY n DESC, u.id ASC
          LIMIT 100"
    );
    foreach ($bulk as $row) {
        $detail = '用户 ' . (string)$row['username'] . ' <' . (string)$row['email'] . '> 在 24 小时内注册了 '
            . (int)$row['n'] . ' 个同前缀“' . (string)$row['label'] . '”域名：' . (string)$row['names'];
        if (abuse_robot_flag('bulk_prefix', (int)$row['uid'], 0,
            'bulk:' . (int)$row['uid'] . ':' . strtolower((string)$row['label']) . ':' . date('Ymd'), $detail, false)) {
            $out['bulk']++;
        }
    }

    // Vague or NSFW registration reasons, limited to recently created names.
    $vagueWords = ['自己的小网站', '个人网站', '我的网站', '做个小网站', '随便', '测试', '自用', '个人使用',
        '学习', '玩玩', '小网站', 'my website', 'personal website', 'my site', 'test', 'just testing', 'playing'];
    $nsfwWords = [];
    if (function_exists('abuse_scan_categories')) {
        $cats = abuse_scan_categories();
        $nsfwWords = array_map('strtolower', (array)($cats['adult'] ?? []));
    }
    $rows = db_all(
        "SELECT d.id, d.name, d.justification, u.id AS uid, u.username, u.email
           FROM domains d JOIN users u ON LOWER(u.email) = LOWER(d.registrant_email)
          WHERE d.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            AND d.status IN ('active','pending')
            AND u.status = 'active'
          ORDER BY d.id DESC LIMIT 300"
    );
    foreach ($rows as $row) {
        $reason = strtolower(trim((string)($row['justification'] ?? '')));
        $isNsfw = false;
        foreach ($nsfwWords as $word) {
            if ($word !== '' && str_contains($reason, $word)) {
                $isNsfw = true;
                break;
            }
        }
        if ($isNsfw) {
            $detail = '域名 ' . (string)$row['name'] . ' 的申请说明含 NSFW/成人关键词：' . (string)$row['justification'];
            if (abuse_robot_flag('nsfw_reason', (int)$row['uid'], (int)$row['id'],
                'reason:' . (int)$row['id'], $detail, false)) {
                $out['nsfw']++;
            }
            continue;
        }
        $isVague = $reason === '' || mb_strlen($reason) < 10;
        if (!$isVague) {
            foreach ($vagueWords as $word) {
                if ($word !== '' && str_contains($reason, $word)) {
                    $isVague = true;
                    break;
                }
            }
        }
        if ($isVague) {
            $detail = '域名 ' . (string)$row['name'] . ' 的申请说明不清晰：'
                . ($reason === '' ? '（空）' : (string)$row['justification']);
            if (abuse_robot_flag('vague_reason', (int)$row['uid'], (int)$row['id'],
                'reason:' . (int)$row['id'], $detail, false)) {
                $out['vague']++;
            }
        }
    }

    return $out;
}

/** @return array<string,mixed> */
function abuse_robot_run(bool $notify = true): array
{
    $out = ['scan_batch' => [], 'scans' => [], 'reports' => [], 'flags' => [], 'notification' => $notify];
    // Scan a few active names first; a fresh suspect row is then handled by the same run.
    $out['scan_batch'] = abuse_robot_scan_active(50, 6);
    $out['scans'] = abuse_robot_process_scans();
    $out['reports'] = abuse_robot_process_reports();
    $out['flags'] = abuse_robot_flags();
    if ($notify && ((int)$out['scans']['banned'] + (int)$out['reports']['banned']) > 0) {
        abuse_robot_notify('自动封禁执行',
            '滥用扫描封禁=' . (int)$out['scans']['banned']
            . '，举报封禁=' . (int)$out['reports']['banned']
            . "\n账户、全部域名/DNS 和历史 IP 已按最严格策略处理。");
    }
    if ($notify && ((int)$out['flags']['bulk'] + (int)$out['flags']['vague'] + (int)$out['flags']['nsfw']) > 0) {
        abuse_robot_notify('新增人工核查标记',
            '同前缀批量注册=' . (int)$out['flags']['bulk']
            . '，说明不清=' . (int)$out['flags']['vague']
            . '，NSFW 说明=' . (int)$out['flags']['nsfw']
            . "\n请到 abuse_robot_flags 表查看。");
    }

    return $out;
}
