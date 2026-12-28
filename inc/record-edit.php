<?php
declare(strict_types=1);

/**
 * Lock and check the record set an API/DDNS edit was built from. An index in
 * the API is a position, not a stable identity: it must not be applied to a
 * newer set, a new holder, or a name that now delegates its DNS elsewhere.
 * Call only inside a short database transaction.
 */
function record_edit_current(array $domain, array $before, bool $ddns): bool
{
    $id = (int)$domain['id'];
    $current = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$id]);
    if ($current === null || (string)$current['status'] !== 'active' || !empty($current['delegated'])) {
        return false;
    }
    foreach (['name', 'request_code', 'registrant_email', 'zone', 'proxied'] as $field) {
        if ((string)($current[$field] ?? '') !== (string)($domain[$field] ?? '')) {
            return false;
        }
    }
    if ($ddns && (empty($domain['ddns_token']) || $current['ddns_token'] !== $domain['ddns_token'])) {
        return false;
    }
    return !zone_dns_frozen((string)$current['zone'], true) && !transfer_domain_locked($id)
        && domain_records($id) === $before;
}

/**
 * Send the desired set (without exposing it as committed local data), then
 * atomically save records and provider mappings only after acknowledgement.
 * This is not a distributed transaction. On an uncertain reply or a concurrent
 * console edit, report the need to reconcile; do not roll back somebody else's
 * records and do not try the external operation again.
 *
 * @return array{ok:bool,error:string,message:string,records?:array}
 */
function publish_record_edit(array $domain, array $before, array $desired, bool $ddns = false, ?string $holderNote = null): array
{
    $id = (int)$domain['id'];
    $key = 'fd:publish:' . $id;
    $stale = ['ok' => false, 'error' => 'changed', 'message' => t('instant.edit_changed')];
    $uncertain = ['ok' => false, 'error' => 'publish_uncertain', 'message' => t('instant.edit_uncertain')];
    if (!instant_lock($key, 1)) {
        return $stale;
    }

    $pdo = db();
    $dispatched = false;
    try {
        $pdo->beginTransaction();
        if (!record_edit_current($domain, $before, $ddns)) {
            $pdo->rollBack();
            return $stale;
        }
        $pending = $ddns ? null : db_one("SELECT id, snapshot FROM change_requests WHERE domain_id = ? AND status = 'pending'", [$id]);
        $payload = publish_records_of($desired);
        // Reconciliation tools may skip unsupported types. A user edit must not
        // report that an unsupported record was published when it was dropped.
        if (function_exists('record_type_supported')) {
            foreach (array_unique(array_column($payload, 'type')) as $type) {
                if (!record_type_supported((string)$type, (string)$domain['zone'])) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => 'invalid_record', 'message' => t('instant.edit_unsupported', $type)];
                }
            }
        }
        $pdo->commit();

        $dispatched = true;
        $result = publish_sync_domain($id, (string)$domain['name'], (string)$domain['zone'], $payload, !empty($domain['proxied']));
        if (($result['ok'] ?? null) !== true) {
            log_action('record_publish_failed', 'domain', $id, mb_substr((string)($result['error'] ?? 'unknown'), 0, 200));
            if (($result['ok'] ?? null) !== false || !empty($result['uncertain']) || !empty($result['rows']) || !empty($result['created'])
                || !empty($result['updated']) || !empty($result['deleted']) || !empty($result['changed'])) {
                return $uncertain;
            }
            return ['ok' => false, 'error' => 'publish_failed', 'message' => t('instant.edit_failed')];
        }

        $pdo->beginTransaction();
        if (!record_edit_current($domain, $before, $ddns)) {
            $pdo->rollBack();
            log_action('record_publish_uncertain', 'domain', $id, 'State changed after sending records; check the provider.');
            return $uncertain;
        }
        publish_store_mapping($id, (array)($result['rows'] ?? []));
        replace_records($id, $desired);
        if ($ddns) {
            db_query('UPDATE domains SET ddns_updated_at = NOW() WHERE id = ?', [$id]);
        } elseif ($pending !== null) {
            // A new proposal submitted while the provider was responding is not superseded.
            db_query("DELETE FROM change_requests WHERE id = ? AND domain_id = ? AND status = 'pending' AND BINARY snapshot = ?",
                [$pending['id'], $id, $pending['snapshot']]);
        }
        if (!$ddns && $holderNote !== null) {
            // The web console keeps a visible, approved change history. Write
            // it only when its records and mapping can commit together.
            db_query("INSERT INTO change_requests (domain_id, status, snapshot, applicant_note,
                    admin_note, submitted_at, submitted_ip, decided_at, decided_by)
                VALUES (?, 'approved', ?, ?, 'Saved by the authenticated domain holder', NOW(), ?, NOW(), 'applicant')",
                [$id, change_snapshot_encode($desired), $holderNote === '' ? null : limit_chars($holderNote, 500), client_ip()]);
        }
        $saved = domain_records($id);
        $pdo->commit();
        return ['ok' => true, 'error' => '', 'message' => t('instant.edit_saved'), 'records' => $saved];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_action('record_publish_exception', 'domain', $id, mb_substr($e->getMessage(), 0, 200));
        return $dispatched ? $uncertain : ['ok' => false, 'error' => 'save_failed', 'message' => t('val.save_error')];
    } finally {
        instant_unlock($key);
    }
}
