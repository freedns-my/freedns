<?php
declare(strict_types=1);

/**
 * freedns.my - deleting a name from the console.
 *
 * A name owner may delete an active name. The rule differs by DNS provider:
 *
 *   - DNSHE: the provider only releases a subdomain when it has carried no DNS records for six months
 *     and was never transferred between FreeDns accounts. The registry checks both conditions itself
 *     (records_empty_since / transfer_requests) before calling the API, and any refusal from DNSHE is
 *     shown to the owner.
 *   - Cloudflare / Spaceship / ANYNS: the records are removed and the name is released directly.
 *
 * Deletion marks the local row 'deleted' (so the label returns to the pool), removes the records and
 * clears the provider references. The audit log keeps the history.
 */

function domain_delete_columns_ready(): bool
{
    if (isset($GLOBALS['FD_DELETE_COLS'])) {
        return (bool)$GLOBALS['FD_DELETE_COLS'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM domains LIKE 'records_empty_since'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_DELETE_COLS'] = $ready;

    return $ready;
}

function domain_delete_enabled(): bool
{
    return setting_bool('domain_delete_enabled', true) && domain_delete_columns_ready();
}

/** How many days a DNSHE name has to be without records before it can be deleted. */
function domain_delete_empty_days(): int
{
    return max(0, min(3650, (int)setting('domain_delete_empty_days', '180')));
}

/** The DNSHE subdomain id of a name, when the registry created it itself. */
function domain_delete_dnshe_ref(array $domain): int
{
    if (publish_provider((string)$domain['zone']) !== 'dnshe') {
        return 0;
    }
    if ((int)($domain['provider_owned'] ?? 0) !== 1) {
        return 0;
    }

    return max(0, (int)($domain['provider_ref'] ?? 0));
}

/** Has the name ever been transferred to another FreeDns account (status accepted)? */
function domain_delete_was_transferred(int $domainId): bool
{
    try {
        if (function_exists('transfer_table_ready') && !transfer_table_ready()) {
            return false;
        }

        return db_one("SELECT id FROM transfer_requests WHERE domain_id = ? AND status = 'accepted' LIMIT 1",
            [$domainId]) !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Everything the page needs to show: is deletion possible, and if not why.
 *
 * @return array{ok: bool, provider: string, dnshe: bool, records: int, empty_since: string,
 *               empty_days: int, transferred: bool, provider_owned: bool, reasons: string[],
 *               allowed_at: string}
 */
function domain_delete_assess(array $domain): array
{
    $id       = (int)($domain['id'] ?? 0);
    $zone     = (string)($domain['zone'] ?? '');
    $provider = function_exists('publish_provider') ? (string)publish_provider($zone) : '';
    $dnshe    = $provider === 'dnshe';
    $records  = 0;
    try {
        $records = (int)db_value('SELECT COUNT(*) FROM records WHERE domain_id = ?', [$id], 0);
    } catch (Throwable $e) {
        $records = 0;
    }

    $emptySince = trim((string)($domain['records_empty_since'] ?? ''));
    $emptyDays  = domain_delete_empty_days();
    $transferred = domain_delete_was_transferred($id);
    $owned       = $dnshe ? domain_delete_dnshe_ref($domain) > 0 : true;
    $reasons     = [];
    $allowedAt   = '';

    if ((string)($domain['status'] ?? '') !== 'active') {
        $reasons[] = 'status';
    }
    if (!domain_delete_enabled()) {
        $reasons[] = 'off';
    }
    if ($dnshe) {
        if ($records > 0) {
            $reasons[] = 'records';
        } elseif ($emptySince === '') {
            $reasons[] = 'timer';
        } else {
            $stamp = strtotime($emptySince);
            if ($stamp === false) {
                $reasons[] = 'timer';
            } else {
                $allowedAt = date('Y-m-d H:i:s', $stamp + $emptyDays * 86400);
                if ((time() - $stamp) < $emptyDays * 86400) {
                    $reasons[] = 'grace';
                }
            }
        }
        if ($transferred) {
            $reasons[] = 'transfer';
        }
        if (!$owned) {
            $reasons[] = 'not_owned';
        }
        if (!dnshe_zone_ready($zone)) {
            $reasons[] = 'provider';
        }
    }

    return [
        'ok' => $reasons === [],
        'provider' => $provider,
        'dnshe' => $dnshe,
        'records' => $records,
        'empty_since' => $emptySince,
        'empty_days' => $emptyDays,
        'transferred' => $transferred,
        'provider_owned' => $owned,
        'reasons' => $reasons,
        'allowed_at' => $allowedAt,
    ];
}

/**
 * Deletes the name at the provider and marks the local row deleted.
 *
 * @return array{ok: bool, error: string, message: string}
 */
function domain_delete_execute(array $domain): array
{
    $id   = (int)($domain['id'] ?? 0);
    $zone = (string)($domain['zone'] ?? '');
    $name = (string)($domain['name'] ?? '');
    $assessment = domain_delete_assess($domain);

    if (empty($assessment['ok'])) {
        return ['ok' => false, 'error' => 'not_eligible', 'message' => ''];
    }

    // DNSHE: release the subdomain itself; a refusal from the provider is reported, not hidden.
    if ($assessment['dnshe']) {
        $ref = domain_delete_dnshe_ref($domain);
        $answer = dnshe_request('subdomains', 'delete', ['subdomain_id' => $ref], 'POST', $zone);
        if (empty($answer['ok']) && (int)($answer['status'] ?? 0) !== 404) {
            log_action('domain_delete_failed', 'domain', $id,
                $name . ': DNSHE refused the deletion: ' . (string)($answer['error'] ?? 'unknown'));
            db_query('UPDATE domains SET updated_at = NOW() WHERE id = ?', [$id]);

            return ['ok' => false, 'error' => 'provider', 'message' => (string)($answer['error'] ?? '')];
        }
    } else {
        $removed = publish_remove_domain($id, $zone, true);
        if (empty($removed['ok'])) {
            log_action('domain_delete_failed', 'domain', $id,
                $name . ': removing the records at the provider failed: ' . (string)($removed['error'] ?? ''));
            db_query('UPDATE domains SET updated_at = NOW() WHERE id = ?', [$id]);

            return ['ok' => false, 'error' => 'provider', 'message' => (string)($removed['error'] ?? '')];
        }
    }

    db_query('DELETE FROM records WHERE domain_id = ?', [$id]);
    db_query(
        "UPDATE domains
            SET status = 'deleted', nameservers = NULL, glue = NULL, delegated = 0,
                ddns_token = NULL, ddns_updated_at = NULL, records_empty_since = NULL,
                provider_ref = NULL, provider_owned = 0, updated_at = NOW()
          WHERE id = ?",
        [$id]
    );
    log_action('domain_deleted', 'domain', $id,
        $name . ' deleted by its holder; provider=' . $assessment['provider']);

    return ['ok' => true, 'error' => '', 'message' => ''];
}

/**
 * A rejected application is not kept: remove the provider allocation (when one was made), the local
 * DNS records/mappings, any queued change and the domains row itself. The audit log keeps the name,
 * request code and reason. This is used by every rejection path (manual and automatic).
 *
 * @return array{ok:bool,error:string,deleted:bool}
 */
function domain_reject_delete(int $domainId, string $actor = 'system',
    string $logAction = 'domain_rejected_deleted', string $verb = 'rejected and deleted'): array
{
    $domain = $domainId > 0 ? db_one('SELECT * FROM domains WHERE id = ?', [$domainId]) : null;
    if ($domain === null) {
        return ['ok' => true, 'error' => '', 'deleted' => false];
    }
    $id     = (int)$domain['id'];
    $name   = (string)$domain['name'];
    $zone   = (string)$domain['zone'];
    $ref    = (int)($domain['provider_ref'] ?? 0);
    $owned  = (int)($domain['provider_owned'] ?? 0) === 1;
    $errors = [];

    // Best-effort provider cleanup. DNSHE allocates a subdomain object, so only our own allocation is
    // deleted there. Spaceship, ANYNS and Cloudflare publish records by name, and they keep no
    // provider_ref/provider_owned marker: always ask them to remove the records for this name, even when
    // the markers are empty (for example after a partial publish or a name that was only active upstream).
    try {
        $provider = function_exists('publish_provider') ? publish_provider($zone) : '';
        if ($provider === 'dnshe') {
            if ($owned && $ref > 0 && function_exists('dnshe_request')) {
                $answer = dnshe_request('subdomains', 'delete', ['subdomain_id' => $ref], 'POST', $zone);
                if (empty($answer['ok']) && (int)($answer['status'] ?? 0) !== 404) {
                    $errors[] = 'provider: ' . (string)($answer['error'] ?? 'unknown');
                }
            }
        } elseif (in_array($provider, ['spaceship', 'anyns', 'cloudflare'], true)
            && function_exists('publish_remove_domain')) {
            $removed = publish_remove_domain($id, $zone, true);
            if (empty($removed['ok'])) {
                $errors[] = 'provider: ' . (string)($removed['error'] ?? 'unknown');
            }
        } elseif (function_exists('publish_remove_domain') && ($ref > 0 || $owned)) {
            $removed = publish_remove_domain($id, $zone, true);
            if (empty($removed['ok'])) {
                $errors[] = 'provider: ' . (string)($removed['error'] ?? 'unknown');
            }
        }
    } catch (Throwable $e) {
        $errors[] = 'provider: ' . $e->getMessage();
    }

    try {
        db_query('DELETE FROM records WHERE domain_id = ?', [$id]);
    } catch (Throwable $e) {
        $errors[] = 'records: ' . $e->getMessage();
    }
    try {
        db_query('DELETE FROM dns_records WHERE domain_id = ?', [$id]);
    } catch (Throwable $e) {
        $errors[] = 'dns_records: ' . $e->getMessage();
    }
    try {
        db_query('DELETE FROM change_requests WHERE domain_id = ?', [$id]);
    } catch (Throwable $e) {
        $errors[] = 'change_requests: ' . $e->getMessage();
    }

    log_action($logAction, 'domain', $id,
        $name . ' (' . (string)($domain['request_code'] ?? '') . ') ' . $verb . ' by ' . $actor
        . ($errors === [] ? '' : '; cleanup: ' . implode('; ', $errors)));

    try {
        db_query('DELETE FROM domains WHERE id = ?', [$id]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'deleted' => false];
    }

    return ['ok' => true, 'error' => '', 'deleted' => true];
}

/**
 * Delete every domain record owned by one account, whatever its status (active, suspended, pending,
 * deleted...), and clean up its records at the provider on a best-effort basis. Used when an operator
 * deletes a user account: account removal and domain removal are one operation.
 *
 * Only domains whose registrant e-mail matches the account are touched. Shared names (domain_access)
 * belong to another holder and are not matched by registrant_email.
 *
 * @return array{total:int,deleted:int,failed:int,names:string[],errors:string[]}
 */
function domains_delete_all_for_user(array $user, string $actor = 'admin'): array
{
    $out = ['total' => 0, 'deleted' => 0, 'failed' => 0, 'names' => [], 'errors' => []];
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '' || !function_exists('domain_reject_delete')) {
        return $out;
    }
    try {
        $domains = db_all(
            'SELECT * FROM domains WHERE LOWER(registrant_email) = LOWER(?) ORDER BY id ASC',
            [$email]
        );
    } catch (Throwable $e) {
        $out['errors'][] = $e->getMessage();
        return $out;
    }

    foreach ($domains as $domain) {
        $out['total']++;
        $id   = (int)$domain['id'];
        $name = (string)$domain['name'];
        // Tables without a cascade foreign key would otherwise keep orphan rows pointing at this name.
        try {
            $requests = db_all('SELECT id FROM transfer_requests WHERE domain_id = ?', [$id]);
            foreach ($requests as $request) {
                db_query('DELETE FROM transfer_messages WHERE request_id = ?', [(int)$request['id']]);
            }
            db_query('DELETE FROM transfer_requests WHERE domain_id = ?', [$id]);
        } catch (Throwable $e) {
            // optional table
        }
        try {
            db_query('DELETE FROM abuse_scan WHERE domain_id = ?', [$id]);
        } catch (Throwable $e) {
            // optional table
        }
        try {
            db_query('DELETE FROM abuse_robot_flags WHERE domain_id = ?', [$id]);
        } catch (Throwable $e) {
            // optional table
        }

        try {
            $result = domain_reject_delete($id, $actor, 'domain_deleted_with_user', 'deleted with its account');
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage(), 'deleted' => false];
        }
        if (!empty($result['deleted'])) {
            $out['deleted']++;
            $out['names'][] = $name;
        } else {
            $out['failed']++;
            $out['errors'][] = $name . ': ' . (string)($result['error'] ?? 'could not be deleted');
        }
    }

    if ($out['total'] > 0) {
        try {
            log_action(
                'user_domains_deleted',
                'user',
                (int)($user['id'] ?? 0) > 0 ? (int)$user['id'] : null,
                'removed ' . $out['deleted'] . '/' . $out['total'] . ' domain(s) with account'
                    . ($out['failed'] > 0 ? '; failed: ' . implode('; ', array_slice($out['errors'], 0, 10)) : '')
            );
        } catch (Throwable $e) {
            // audit failure must not abort account deletion
        }
    }

    return $out;
}
