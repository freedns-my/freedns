<?php
declare(strict_types=1);

/**
 * freedns.my - SpamList integration.
 *
 * Account and domain suspensions are reported to the SpamList API (POST /api/v1/abuse).
 * Suspending an account reports its e-mail address and all of its non-deleted domains;
 * suspending a domain reports that domain. Expiry suspensions, self-closed accounts and
 * other non-abuse status changes deliberately do not call this file.
 *
 * SpamList is pre-moderated: a new report starts unreviewed and its entity stays pending
 * until a SpamList moderator confirms it. The API key lives only in the settings table
 * (`spamlist_api_key`), never in the repository. A failed upload is recorded and never
 * stops the local suspension.
 */

function spamlist_api_key(): string
{
    return trim((string)setting('spamlist_api_key', ''));
}

function spamlist_api_url(): string
{
    $url = trim((string)setting('spamlist_api_url', 'https://spamlist.my/api/v1/abuse'));

    return $url !== '' ? $url : 'https://spamlist.my/api/v1/abuse';
}

function spamlist_enabled(): bool
{
    return setting_bool('spamlist_enabled', false) && spamlist_api_key() !== '';
}

function spamlist_uploads_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = db_one("SHOW TABLES LIKE 'spamlist\\_uploads'") !== null;
        } catch (Throwable $e) {
            $ready = false;
        }
    }

    return $ready;
}

function spamlist_norm_target(string $type, string $value): string
{
    $value = trim($value);
    if ($type === 'email') {
        return strtolower($value);
    }
    if ($type === 'domain') {
        return strtolower(rtrim($value, '.'));
    }

    return $value;
}

function spamlist_target_hash(string $type, string $value): string
{
    return hash('sha256', $type . ':' . spamlist_norm_target($type, $value));
}

/** Best-effort SpamList category from the operator's suspension reason; defaults to "other". */
function spamlist_category_for_reason(string $reason): string
{
    $r = strtolower($reason);
    if (str_contains($r, 'phish')) {
        return 'phishing';
    }
    if (str_contains($r, 'malware') || str_contains($r, 'virus') || str_contains($r, 'trojan')) {
        return 'malware';
    }
    if (str_contains($r, 'scam')) {
        return 'scam';
    }
    if (str_contains($r, 'fraud')) {
        return 'fraud';
    }
    if (preg_match('/\bspam\b/i', $reason) === 1) {
        return 'spam';
    }
    if (str_contains($r, 'botnet') || str_contains($r, 'ddos') || str_contains($r, 'brute')
        || str_contains($r, 'attack')) {
        return 'botnet';
    }

    return 'other';
}

function spamlist_clean_reason(string $reason): string
{
    $reason = trim((string)preg_replace('/\s+/', ' ', $reason));
    if ($reason === '') {
        $reason = 'Suspended by the FreeDNS administrator.';
    }
    if (mb_strlen($reason, 'UTF-8') > 500) {
        $reason = mb_substr($reason, 0, 500, 'UTF-8');
    }

    return $reason;
}

/**
 * Build the exact SpamList report payload. $ctx accepts actor, source_type, source_id,
 * zone and username so the evidence points back at the local audit record.
 *
 * @param array<string,mixed> $ctx
 * @return array<string,mixed>
 */
function spamlist_build_report(string $type, string $value, string $reason, array $ctx = []): array
{
    $type   = strtolower($type);
    $value  = spamlist_norm_target($type, $value);
    $reason = spamlist_clean_reason($reason);
    $actor  = trim((string)($ctx['actor'] ?? 'admin'));
    if ($actor === '') {
        $actor = 'admin';
    }
    $actor   = mb_substr($actor, 0, 80, 'UTF-8');
    $sourceId = (int)($ctx['source_id'] ?? 0);
    $zone     = trim((string)($ctx['zone'] ?? ''));
    $username = trim((string)($ctx['username'] ?? ''));
    $at       = gmdate('Y-m-d H:i:s') . ' UTC';
    $when     = gmdate('Y-m-d\TH:i:s\Z');

    if ($type === 'email') {
        $label = 'account' . ($sourceId > 0 ? ' #' . $sourceId : '')
            . ($username !== '' ? ' (' . $username . ')' : '');
        $description = 'FreeDNS administrator suspended ' . $label . ' (' . $value . '). Reason: ' . $reason;
        $evidence = [
            'FreeDNS admin action: account suspension for ' . $value . ' at ' . $at,
            'Reason: ' . $reason,
            'FreeDNS actor: ' . $actor . ($sourceId > 0 ? ' | account #' . $sourceId : ''),
        ];
    } else {
        $label = 'domain ' . $value . ($sourceId > 0
            ? ' (#' . $sourceId . ($zone !== '' ? ', ' . $zone : '') . ')'
            : '');
        $description = 'FreeDNS administrator suspended ' . $label . '. Reason: ' . $reason;
        $evidence = [
            'FreeDNS admin action: domain suspension for ' . $value . ' at ' . $at,
            'Reason: ' . $reason,
            'FreeDNS actor: ' . $actor . ($sourceId > 0 ? ' | domain #' . $sourceId : ''),
        ];
    }
    if (mb_strlen($description, 'UTF-8') > 4000) {
        $description = mb_substr($description, 0, 4000, 'UTF-8');
    }

    $lowerActor = strtolower($actor);
    $sourceLabel = (str_contains($lowerActor, 'robot') || str_contains($lowerActor, 'scanner')
        || str_contains($lowerActor, 'auto'))
        ? 'FreeDNS abuse robot'
        : 'FreeDNS admin';

    return [
        'target'       => $value,
        'target_type'  => $type,
        'category'     => spamlist_category_for_reason($reason),
        'severity'     => 'high',
        'description'  => $description,
        'evidence'     => $evidence,
        'observed_at'  => $when,
        'source'       => $sourceLabel,
    ];
}

function spamlist_idempotency_key(string $type, string $value, string $reason): string
{
    // SpamList allows 1-100 characters of letters, numbers and . _ : -. Keep it deterministic
    // for the same target/reason/day so a lost response can be safely replayed.
    $hash = hash('sha256', $type . '|' . $value . '|' . $reason);

    return 'fd-' . $type . '-' . substr($hash, 0, 32) . '-' . gmdate('Ymd');
}

/**
 * @return array{ok:bool,http:int,error:string,body:string,json:mixed}
 */
function spamlist_http_post(array $payload, string $idempotencyKey): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'http' => 0, 'error' => 'cURL is not available', 'body' => '', 'json' => null];
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return ['ok' => false, 'http' => 0, 'error' => 'Could not encode the report', 'body' => '', 'json' => null];
    }
    $timeout = max(3, min(60, (int)setting('spamlist_timeout', '20')));
    $ch = curl_init(spamlist_api_url());
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . spamlist_api_key(),
            'Idempotency-Key: ' . $idempotencyKey,
            'User-Agent: FreeDNS-Admin/1.0',
        ],
    ]);
    // Optional loopback fast path for installations that host SpamList on the same server.
    // It is only used when the origin certificate is readable, so TLS verification stays on.
    $resolve = trim((string)setting('spamlist_resolve', ''));
    $cafile  = trim((string)setting('spamlist_cafile', ''));
    if ($resolve !== '' && $cafile !== '' && is_readable($cafile)) {
        curl_setopt($ch, CURLOPT_RESOLVE, array_values(array_filter(array_map('trim', explode(',', $resolve)))));
        curl_setopt($ch, CURLOPT_CAINFO, $cafile);
    }
    $body   = curl_exec($ch);
    $errno  = curl_errno($ch);
    $error  = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $decoded = is_string($body) ? json_decode($body, true) : null;
    $ok = ($status === 200 || $status === 201) && is_array($decoded) && isset($decoded['id']);
    $message = '';
    if (!$ok) {
        if ($errno !== 0) {
            $message = 'cURL ' . $errno . ': ' . $error;
        } elseif (is_array($decoded) && isset($decoded['error'])) {
            $errVal = $decoded['error'];
            $message = is_array($errVal)
                ? (string)($errVal['message'] ?? $errVal['code'] ?? 'SpamList error')
                : (string)$errVal;
        } else {
            $message = 'HTTP ' . $status;
        }
    }

    return [
        'ok'    => $ok,
        'http'  => $status,
        'error' => $message,
        'body'  => is_string($body) ? $body : '',
        'json'  => $decoded,
    ];
}

/** Record one target's upload state (used for de-duplication and operator diagnostics). */
function spamlist_save_upload(string $type, string $value, array $ctx, string $status,
    string $reportId, string $entityId, int $httpStatus, string $errorText,
    string $payloadJson = '', string $idempotencyKey = ''): void
{
    if (!spamlist_uploads_ready()) {
        return;
    }
    $sourceId = (int)($ctx['source_id'] ?? 0);
    try {
        db_query(
            'INSERT INTO spamlist_uploads
                (target_type, target_value, target_hash, source_type, source_id, report_public_id,
                 entity_public_id, http_status, status, error_text, payload_json, idempotency_key,
                 created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                source_type = VALUES(source_type), source_id = VALUES(source_id),
                report_public_id = VALUES(report_public_id), entity_public_id = VALUES(entity_public_id),
                http_status = VALUES(http_status), status = VALUES(status),
                error_text = VALUES(error_text),
                payload_json = IF(VALUES(payload_json) = \'\', payload_json, VALUES(payload_json)),
                idempotency_key = IF(VALUES(idempotency_key) = \'\', idempotency_key, VALUES(idempotency_key)),
                updated_at = NOW()',
            [
                $type, $value, spamlist_target_hash($type, $value),
                (string)($ctx['source_type'] ?? ''), $sourceId > 0 ? $sourceId : null,
                $reportId !== '' ? $reportId : null, $entityId !== '' ? $entityId : null,
                $httpStatus, $status, $errorText !== '' ? mb_substr($errorText, 0, 500, 'UTF-8') : null,
                $payloadJson !== '' ? $payloadJson : null, $idempotencyKey !== '' ? $idempotencyKey : null,
            ]
        );
    } catch (Throwable $e) {
        // A local bookkeeping failure must not turn a submitted report into an error.
    }
}

/**
 * Submit one e-mail/domain target to SpamList. Never throws.
 *
 * @return array{ok:bool,skipped:bool,report_id:string,entity_id:string,http:int,error:string}
 */
function spamlist_upload_target(string $type, string $value, string $reason, array $ctx = []): array
{
    $type  = strtolower($type);
    $value = spamlist_norm_target($type, $value);
    $out   = ['ok' => false, 'skipped' => false, 'report_id' => '', 'entity_id' => '', 'http' => 0, 'error' => ''];
    if (!in_array($type, ['email', 'domain'], true) || $value === '') {
        $out['error'] = 'invalid target';
        return $out;
    }
    if (!spamlist_enabled()) {
        $out['skipped'] = true;
        $out['error'] = 'SpamList integration is off';
        return $out;
    }

    $hash = spamlist_target_hash($type, $value);
    $existing = null;
    if (spamlist_uploads_ready()) {
        try {
            $existing = db_one('SELECT * FROM spamlist_uploads WHERE target_hash = ? LIMIT 1', [$hash]);
            if ($existing !== null && in_array((string)$existing['status'], ['submitted', 'replayed'], true)) {
                $out['ok'] = true;
                $out['skipped'] = true;
                $out['report_id'] = (string)($existing['report_public_id'] ?? '');
                $out['entity_id'] = (string)($existing['entity_public_id'] ?? '');
                return $out;
            }
        } catch (Throwable $e) {
            // Fall through and submit; the unique target still protects the normal path.
        }
    }

    // A previous attempt may have been accepted by SpamList even though its response timed
    // out here. Re-use the exact payload and Idempotency-Key of that failed row so a retry
    // replays the existing report instead of creating a second one.
    $payload = null;
    $idempotencyKey = '';
    if ($existing !== null) {
        $storedKey = (string)($existing['idempotency_key'] ?? '');
        $storedPayload = json_decode((string)($existing['payload_json'] ?? ''), true);
        if ($storedKey !== '' && is_array($storedPayload) && $storedPayload !== []) {
            $payload = $storedPayload;
            $idempotencyKey = $storedKey;
        }
    }
    $reason = spamlist_clean_reason($reason);
    try {
        if ($payload === null) {
            $payload = spamlist_build_report($type, $value, $reason, $ctx);
            $idempotencyKey = spamlist_idempotency_key($type, $value, $reason);
        }
        $payloadJson = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = spamlist_http_post($payload, $idempotencyKey);
    } catch (Throwable $e) {
        $payloadJson = $payloadJson ?? '';
        $res = ['ok' => false, 'http' => 0, 'error' => $e->getMessage(), 'body' => '', 'json' => null];
    }

    $out['http'] = (int)$res['http'];
    if (!empty($res['ok'])) {
        $reportId = (string)($res['json']['id'] ?? '');
        $entityId = (string)($res['json']['target']['entity_id'] ?? '');
        $out['ok'] = true;
        $out['report_id'] = $reportId;
        $out['entity_id'] = $entityId;
        spamlist_save_upload($type, $value, $ctx, 'submitted', $reportId, $entityId, (int)$res['http'], '', $payloadJson, $idempotencyKey);
    } else {
        $out['error'] = (string)$res['error'];
        spamlist_save_upload($type, $value, $ctx, 'failed', '', '', (int)$res['http'], $out['error'], $payloadJson, $idempotencyKey);
    }

    try {
        $targetType = (string)($ctx['source_type'] ?? '');
        $targetId   = (int)($ctx['source_id'] ?? 0);
        if (!in_array($targetType, ['user', 'domain'], true)) {
            $targetType = 'spamlist';
        }
        $detail = 'SpamList ' . $type . ' ' . $value . ' => '
            . ($out['ok'] ? 'report ' . $out['report_id'] . ' (pending review)' : 'FAILED: ' . $out['error']);
        log_action($out['ok'] ? 'spamlist_report' : 'spamlist_report_failed',
            $targetType, $targetId > 0 ? $targetId : null, $detail);
    } catch (Throwable $e) {
        // Audit logging must not break the admin action either.
    }

    return $out;
}

/**
 * Queue one target for the background worker. This only touches the local database and is
 * deliberately network-free so an admin suspend never waits on the slow SpamList API.
 *
 * @return array{ok:bool,skipped:bool,error:string,id:int,status:string}
 */
function spamlist_enqueue_target(string $type, string $value, string $reason, array $ctx = []): array
{
    $type  = strtolower($type);
    $value = spamlist_norm_target($type, $value);
    $out   = ['ok' => false, 'skipped' => false, 'error' => '', 'id' => 0, 'status' => ''];
    if (!in_array($type, ['email', 'domain'], true) || $value === '') {
        $out['error'] = 'invalid target';
        return $out;
    }
    if (!spamlist_enabled()) {
        $out['skipped'] = true;
        $out['error'] = 'SpamList integration is off';
        return $out;
    }
    if (!spamlist_uploads_ready()) {
        $out['error'] = 'spamlist_uploads table is missing';
        return $out;
    }

    $hash       = spamlist_target_hash($type, $value);
    $sourceType = (string)($ctx['source_type'] ?? '');
    if (!in_array($sourceType, ['user', 'domain'], true)) {
        $sourceType = 'spamlist';
    }
    $sourceId = (int)($ctx['source_id'] ?? 0);
    try {
        $existing = db_one('SELECT * FROM spamlist_uploads WHERE target_hash = ? LIMIT 1', [$hash]);
        if ($existing !== null) {
            $status = (string)$existing['status'];
            if (in_array($status, ['submitted', 'replayed', 'queued'], true)) {
                $out['ok'] = true;
                $out['skipped'] = true;
                $out['id'] = (int)$existing['id'];
                $out['status'] = $status;
                return $out;
            }
            // A previous attempt failed (or was left pending): retry it with the exact
            // stored payload and Idempotency-Key so a timed-out-but-accepted report replays.
            $payload = json_decode((string)($existing['payload_json'] ?? ''), true);
            $idem    = (string)($existing['idempotency_key'] ?? '');
            if (!is_array($payload) || $payload === [] || $idem === '') {
                $payload = spamlist_build_report($type, $value, $reason, $ctx);
                $idem    = spamlist_idempotency_key($type, $value, spamlist_clean_reason($reason));
            }
            $payloadJson = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            db_query(
                "UPDATE spamlist_uploads
                    SET status = 'queued', source_type = ?, source_id = ?, report_public_id = NULL,
                        entity_public_id = NULL, http_status = 0, error_text = NULL,
                        payload_json = ?, idempotency_key = ?, attempts = 0, updated_at = NOW()
                  WHERE id = ?",
                [$sourceType, $sourceId > 0 ? $sourceId : null, $payloadJson, $idem, (int)$existing['id']]
            );
            $out['ok'] = true;
            $out['id'] = (int)$existing['id'];
            $out['status'] = 'queued';
            return $out;
        }

        $payload     = spamlist_build_report($type, $value, $reason, $ctx);
        $idem        = spamlist_idempotency_key($type, $value, spamlist_clean_reason($reason));
        $payloadJson = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        db_query(
            "INSERT INTO spamlist_uploads
                (target_type, target_value, target_hash, source_type, source_id, http_status, status,
                 error_text, payload_json, idempotency_key, attempts, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 0, 'queued', NULL, ?, ?, 0, NOW(), NOW())",
            [$type, $value, $hash, $sourceType, $sourceId > 0 ? $sourceId : null, $payloadJson, $idem]
        );
        $out['ok'] = true;
        $out['id'] = (int)db()->lastInsertId();
        $out['status'] = 'queued';
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Background queue worker: submit queued rows (and retry failed rows after a short delay,
 * up to five attempts). Safe to run from cron; the CLI entry point takes a lock.
 *
 * @return array{processed:int,submitted:int,failed:int}
 */
function spamlist_process_queue(int $limit = 10): array
{
    $out = ['processed' => 0, 'submitted' => 0, 'failed' => 0];
    if (!spamlist_enabled() || !spamlist_uploads_ready()) {
        return $out;
    }
    $limit = max(1, min(50, $limit));
    $rows = db_all(
        "SELECT * FROM spamlist_uploads
          WHERE status = 'queued'
             OR (status = 'failed' AND attempts < 5 AND updated_at < DATE_SUB(NOW(), INTERVAL 2 MINUTE))
          ORDER BY id ASC LIMIT " . $limit
    );
    foreach ($rows as $row) {
        $out['processed']++;
        $type  = (string)$row['target_type'];
        $value = (string)$row['target_value'];
        $id    = (int)$row['id'];
        $sourceType = in_array((string)$row['source_type'], ['user', 'domain'], true)
            ? (string)$row['source_type'] : 'spamlist';
        $sourceId = (int)($row['source_id'] ?? 0);
        $attempts = (int)($row['attempts'] ?? 0) + 1;
        try {
            $payload = json_decode((string)($row['payload_json'] ?? ''), true);
            $idem    = (string)($row['idempotency_key'] ?? '');
            if (!is_array($payload) || $payload === [] || $idem === '') {
                $fallback = 'Suspended by the FreeDNS administrator.';
                $payload  = spamlist_build_report($type, $value, $fallback, []);
                $idem     = spamlist_idempotency_key($type, $value, $fallback);
                db_query(
                    'UPDATE spamlist_uploads SET payload_json = ?, idempotency_key = ?, updated_at = NOW() WHERE id = ?',
                    [(string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $idem, $id]
                );
            }
            $res = spamlist_http_post($payload, $idem);
            if (!empty($res['ok'])) {
                $reportId = (string)($res['json']['id'] ?? '');
                $entityId = (string)($res['json']['target']['entity_id'] ?? '');
                db_query(
                    "UPDATE spamlist_uploads
                        SET status = 'submitted', report_public_id = ?, entity_public_id = ?,
                            http_status = ?, error_text = NULL, attempts = ?, updated_at = NOW()
                      WHERE id = ?",
                    [$reportId, $entityId, (int)$res['http'], $attempts, $id]
                );
                try {
                    log_action('spamlist_report', $sourceType, $sourceId > 0 ? $sourceId : null,
                        'SpamList ' . $type . ' ' . $value . ' => report ' . $reportId . ' (pending review)');
                } catch (Throwable $e) {
                    // logging must never abort the queue
                }
                $out['submitted']++;
            } else {
                $err = (string)$res['error'];
                db_query(
                    "UPDATE spamlist_uploads
                        SET status = 'failed', http_status = ?, error_text = ?, attempts = ?, updated_at = NOW()
                      WHERE id = ?",
                    [(int)$res['http'], mb_substr($err, 0, 500, 'UTF-8'), $attempts, $id]
                );
                try {
                    log_action('spamlist_report_failed', $sourceType, $sourceId > 0 ? $sourceId : null,
                        'SpamList ' . $type . ' ' . $value . ' => FAILED: ' . $err);
                } catch (Throwable $e) {
                    // logging must never abort the queue
                }
                $out['failed']++;
            }
        } catch (Throwable $e) {
            $out['failed']++;
            try {
                db_query(
                    "UPDATE spamlist_uploads SET status = 'failed', error_text = ?, attempts = ?, updated_at = NOW() WHERE id = ?",
                    [mb_substr($e->getMessage(), 0, 500, 'UTF-8'), $attempts, $id]
                );
            } catch (Throwable $ignored) {
                // keep draining the rest of the queue
            }
        }
    }

    return $out;
}

/**
 * A domain was suspended. Queue that domain for SpamList. Never throws.
 *
 * @return array{ok:bool,queued:int,skipped:int,failed:int}
 */
function spamlist_on_domain_suspended(int $domainId, string $reason = '', string $actor = 'admin'): array
{
    $summary = ['ok' => false, 'queued' => 0, 'skipped' => 0, 'failed' => 0];
    try {
        $domain = db_one('SELECT * FROM domains WHERE id = ? LIMIT 1', [$domainId]);
        if ($domain === null) {
            return $summary;
        }
        $res = spamlist_enqueue_target('domain', (string)$domain['name'], $reason, [
            'actor' => $actor, 'source_type' => 'domain', 'source_id' => $domainId,
            'zone' => (string)($domain['zone'] ?? ''),
        ]);
        if ($res['skipped']) {
            $summary['skipped']++;
        } elseif ($res['ok']) {
            $summary['queued']++;
        } else {
            $summary['failed']++;
        }
        $summary['ok'] = $res['ok'] || $res['skipped'];
    } catch (Throwable $e) {
        $summary['failed']++;
    }

    return $summary;
}

/**
 * An account was suspended. Queue the account e-mail; with $includeDomains also queue every
 * non-deleted domain it owns (used when an automatic ban cascades to the domains). Never throws.
 *
 * @return array{ok:bool,queued:int,skipped:int,failed:int}
 */
function spamlist_on_user_suspended(int $userId, string $reason = '', string $actor = 'admin',
    bool $includeDomains = false): array
{
    $summary = ['ok' => false, 'queued' => 0, 'skipped' => 0, 'failed' => 0];
    try {
        $user = db_one('SELECT * FROM users WHERE id = ? LIMIT 1', [$userId]);
        if ($user === null) {
            return $summary;
        }
        $email = spamlist_norm_target('email', (string)($user['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $res = spamlist_enqueue_target('email', $email, $reason, [
                'actor' => $actor, 'source_type' => 'user', 'source_id' => $userId,
                'username' => (string)($user['username'] ?? ''),
            ]);
            if ($res['skipped']) {
                $summary['skipped']++;
            } elseif ($res['ok']) {
                $summary['queued']++;
            } else {
                $summary['failed']++;
            }
        }
        $domains = $includeDomains ? db_all(
            "SELECT id, name, zone FROM domains
              WHERE LOWER(registrant_email) = LOWER(?) AND status NOT IN ('deleted', 'rejected')
              ORDER BY id ASC",
            [(string)($user['email'] ?? '')]
        ) : [];
        foreach ($domains as $domain) {
            $res = spamlist_enqueue_target('domain', (string)$domain['name'], $reason, [
                'actor' => $actor, 'source_type' => 'domain', 'source_id' => (int)$domain['id'],
                'zone' => (string)($domain['zone'] ?? ''),
            ]);
            if ($res['skipped']) {
                $summary['skipped']++;
            } elseif ($res['ok']) {
                $summary['queued']++;
            } else {
                $summary['failed']++;
            }
        }
        $summary['ok'] = $summary['failed'] === 0;
    } catch (Throwable $e) {
        $summary['failed']++;
    }

    return $summary;
}
