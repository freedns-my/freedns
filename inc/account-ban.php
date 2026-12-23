<?php
declare(strict_types=1);

/**
 * freedns.my - account-level ban used by the abuse robot.
 *
 * One account is suspended; every domain it owns is suspended, its local and remote DNS is removed,
 * and every IP address seen for the account is added to the IP blocklist. The operation is idempotent:
 * a second run on an already-suspended account does nothing.
 */

/**
 * @return array{ok:bool,user_id:int,domains:int,ips:int,already:bool,errors:string[]}
 */
function account_ban_user(int $userId, string $reason, string $actor = 'robot'): array
{
    $out = ['ok' => false, 'user_id' => $userId, 'domains' => 0, 'ips' => 0, 'already' => false, 'errors' => []];
    $user = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
    if ($user === null) {
        $out['errors'][] = 'user not found';
        return $out;
    }
    if ((string)$user['status'] === 'suspended') {
        if (trim($reason) !== '' && function_exists('users_ban_reason_column') && users_ban_reason_column()) {
            db_query('UPDATE users SET ban_reason = ? WHERE id = ?', [mb_substr($reason, 0, 500), $userId]);
        }
        $out['already'] = true;
        $out['ok'] = true;
        if (function_exists('spamlist_on_user_suspended')) {
            $out['spamlist'] = spamlist_on_user_suspended($userId, $reason, 'robot:' . $actor, true);
        }
        return $out;
    }

    // Never let an automated check ban an operator account.
    try {
        $admin = db_one('SELECT id FROM admins WHERE LOWER(email) = LOWER(?) OR username = ? LIMIT 1',
            [(string)$user['email'], (string)$user['username']]);
        if ($admin !== null) {
            $out['errors'][] = 'protected admin account';
            log_action('abuse_robot_admin_skipped', 'user', $userId, (string)$user['username']);
            return $out;
        }
    } catch (Throwable $e) {
        // admins table optional; carry on
    }

    $email = (string)$user['email'];
    $domains = db_all(
        "SELECT * FROM domains WHERE LOWER(registrant_email) = LOWER(?) AND status NOT IN ('deleted','rejected')",
        [$email]
    );
    foreach ($domains as $domain) {
        $id    = (int)$domain['id'];
        $name  = (string)$domain['name'];
        $zone  = (string)$domain['zone'];
        $ref   = (int)($domain['provider_ref'] ?? 0);
        try {
            if (function_exists('ns_domain_delegated') && ns_domain_delegated($id)) {
                ns_clear($domain);
            }
            // Remove every remote DNSHE record, including an NS delegation that ns_clear cannot erase.
            if ($ref > 0 && function_exists('dnshe_records_of_subdomain')
                && function_exists('publish_provider') && publish_provider($zone) === 'dnshe') {
                $label = function_exists('dnshe_label') ? dnshe_label($name, $zone) : '';
                $list = dnshe_records_of_subdomain($ref, $zone, $label);
                foreach ((array)($list['records'] ?? []) as $record) {
                    dnshe_request('dns_records', 'delete', ['id' => (int)$record['id']], 'POST', $zone);
                }
            }
            if (function_exists('publish_remove_domain')) {
                publish_remove_domain($id, $zone, false);
            }
            if (function_exists('publish_forget_mapping')) {
                publish_forget_mapping($id);
            }
            db_query('DELETE FROM records WHERE domain_id = ?', [$id]);
            try {
                db_query('DELETE FROM dns_records WHERE domain_id = ?', [$id]);
            } catch (Throwable $e) {
                // table may be absent on an old installation
            }
            try {
                db_query('DELETE FROM change_requests WHERE domain_id = ?', [$id]);
            } catch (Throwable $e) {
                // optional table
            }
            db_query(
                "UPDATE domains
                    SET status = 'suspended', delegated = 0, nameservers = NULL, glue = NULL,
                        admin_note = ?, decided_at = NOW(), decided_by = ?, updated_at = NOW()
                  WHERE id = ?",
                [mb_substr($reason, 0, 250), $actor, $id]
            );
            log_action('account_ban_domain', 'domain', $id, $name . ': ' . $reason);
            $out['domains']++;
        } catch (Throwable $e) {
            $out['errors'][] = $name . ': ' . $e->getMessage();
            log_action('account_ban_domain_failed', 'domain', $id, $name . ': ' . $e->getMessage());
        }
    }

    if (function_exists('users_ban_reason_column') && users_ban_reason_column()) {
        db_query("UPDATE users SET status = 'suspended', ban_reason = ? WHERE id = ?",
            [mb_substr($reason, 0, 500), $userId]);
    } else {
        db_query("UPDATE users SET status = 'suspended' WHERE id = ?", [$userId]);
    }
    log_action('account_auto_banned', 'user', $userId,
        (string)$user['username'] . ' <' . $email . '>: ' . $reason);

    // Add every observed IP address to the exact-IP blocklist.
    $ips = [];
    foreach (['created_ip', 'last_login_ip'] as $key) {
        $ip = trim((string)($user[$key] ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $ips[$ip] = true;
        }
    }
    foreach ($domains as $domain) {
        $ip = trim((string)($domain['created_ip'] ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $ips[$ip] = true;
        }
    }
    try {
        foreach (db_all(
            "SELECT detail FROM audit_log WHERE target_type = 'user' AND target_id = ?
              AND action = 'user_signed_in' AND created_at > DATE_SUB(NOW(), INTERVAL 365 DAY)
              ORDER BY id DESC LIMIT 500",
            [$userId]
        ) as $row) {
            if (preg_match('/\b(?:[0-9a-f]{1,4}:){2,7}[0-9a-f]{1,4}\b/i', (string)$row['detail'], $m)) {
                $ip = strtolower($m[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[$ip] = true;
                }
            }
        }
    } catch (Throwable $e) {
        // audit table optional
    }
    try {
        foreach (array_keys($ips) as $ip) {
            if (db_one('SELECT id FROM blocklist WHERE kind = ? AND value_norm = ? LIMIT 1', ['ip', $ip]) !== null) {
                continue;
            }
            db_query(
                "INSERT INTO blocklist (kind, value, value_norm, note, active, hits, created_by, created_at)
                 VALUES ('ip', ?, ?, ?, 1, 0, ?, NOW())",
                [$ip, $ip, 'auto-ban: ' . $reason, $actor]
            );
            $out['ips']++;
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'blocklist: ' . $e->getMessage();
    }

    if (function_exists('spamlist_on_user_suspended')) {
        $out['spamlist'] = spamlist_on_user_suspended($userId, $reason, 'robot:' . $actor, true);
    }
    $out['ok'] = true;
    return $out;
}
