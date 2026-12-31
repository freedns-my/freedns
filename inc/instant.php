<?php
declare(strict_types=1);

/**
 * freedns.my - instant registration.
 *
 * The console issues a name immediately when the account, the suffix and the records all pass the
 * checks: the local row is written in a short transaction (a "pending" placeholder so nobody else can
 * take the name while the provider is called), then the provider is called *outside* any transaction,
 * and the row becomes "active" only when the provider accepted it. A failure leaves the row in a state
 * the operator can see (rejected for a permanent conflict, pending for a temporary failure) and never
 * reports success it cannot back up.
 *
 * Everything here reuses the existing machinery: validation of names and records comes from
 * inc/functions.php, publishing from inc/publish.php, quotas from inc/users.php, the block list from
 * inc/blocklist.php and the audit log from inc/auth.php.
 */

/** Is instant registration switched on in the back office? */
function instant_enabled(): bool
{
    return function_exists('setting_bool') ? setting_bool('instant_registration', true) : true;
}

/**
 * The suffixes a name may be issued under right now: open, wired to a provider that actually answers,
 * and (when the operator filled in a whitelist) listed in it.
 *
 * @return array<string, array<string, mixed>> zone name => zone row
 */
function instant_zones(): array
{
    $out = [];
    $rows = [];

    try {
        $rows = zone_list(true);
    } catch (Throwable $e) {
        $rows = [];
    }

    foreach ($rows as $zone) {
        if (!is_array($zone)) {
            continue;
        }
        $name = strtolower(trim((string)($zone['name'] ?? '')));
        if ($name === '') {
            continue;
        }
        if (strtolower((string)($zone['provider'] ?? '')) === 'zerexa'
            && function_exists('zerexa_registration_enabled')
            && !zerexa_registration_enabled()) {
            continue;
        }
        if (function_exists('publish_zone_ready') && !publish_zone_ready($name)) {
            continue;
        }
        $out[$name] = $zone;
    }

    $raw = trim((string)(function_exists('setting') ? setting('instant_zones', '') : ''));
    if ($raw !== '') {
        $allow = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) ?: [] as $one) {
            $one = strtolower(trim($one));
            if ($one !== '') {
                $allow[$one] = true;
            }
        }
        if ($allow !== []) {
            $out = array_intersect_key($out, $allow);
        }
    }

    return $out;
}

/** The name shown for a suffix' provider, for the form's small print. */
function instant_provider_label(string $zoneName): string
{
    if (!function_exists('publish_provider') || !function_exists('publish_provider_label')) {
        return '';
    }
    try {
        return (string)publish_provider_label(publish_provider($zoneName));
    } catch (Throwable $e) {
        return '';
    }
}

/** Has this account confirmed its e-mail address? */
function user_email_verified(array $user): bool
{
    return (string)($user['status'] ?? '') === 'active'
        && trim((string)($user['verify_token'] ?? '')) === '';
}

/** MySQL limits a lock name to 64 bytes; a valid e-mail alone can be longer. */
function instant_lock_name(string $key): string
{
    // Preserve existing short keys so old and new workers still share their locks.
    return strlen($key) <= 64 ? $key : 'fd:long:' . substr(hash('sha256', $key), 0, 56);
}

/** If we cannot take the serialization lock, do not issue a parallel reservation/publish. */
function instant_lock(string $key, int $timeout = 3): bool
{
    try {
        $got = (int)db_value('SELECT GET_LOCK(?, ?)', [instant_lock_name($key), max(0, $timeout)], 0);

        return $got === 1;
    } catch (Throwable $e) {
        return false;
    }
}

function instant_unlock(string $key): void
{
    try {
        db_value('SELECT RELEASE_LOCK(?)', [instant_lock_name($key)], null);
    } catch (Throwable $e) {
        // the connection closing releases it anyway
    }
}

/** The upstream provider says this label/prefix cannot be registered at all. */
function instant_error_prefix_forbidden(string $error): bool
{
    return stripos($error, 'prefix forbidden') !== false
        || stripos($error, '前缀') !== false && (stripos($error, '禁止') !== false || stripos($error, '不支持') !== false);
}

/** A short, user-safe description of a publish failure (no stack traces, no SQL). */
function instant_short_error(string $error): string
{
    $error = trim(preg_replace('/\s+/', ' ', $error) ?? '');
    if ($error === '') {
        $error = 'the DNS provider refused the request';
    }

    return function_exists('mb_substr') ? mb_substr($error, 0, 200) : substr($error, 0, 200);
}

/**
 * Classify a provider failure.
 *
 * "conflict" is reserved for errors that unambiguously say the NAME cannot be issued as asked (taken
 * upstream, a forbidden prefix, a duplicate name). Only these may reject and delete the reservation.
 *
 * Everything else - credentials, permissions, configuration, transport, rate limits, server errors and
 * ambiguous validation messages - is "temporary": the name stays pending so the holder can retry after
 * the operator repairs the provider. The old list treated words such as "invalid", "not allowed" and
 * "reserved" as conflicts, which turned "Invalid API Token" into a lost name and a false "name taken".
 * Record-level duplicates ("identical record already exists") are also temporary: the name itself is
 * fine and the publisher should reconcile the record instead of discarding the reservation.
 */
function instant_failure_kind(string $error): string
{
    $low = strtolower($error);

    /* A duplicate DNS record is a record problem, not a name conflict. */
    foreach (['identical record', 'record already exists', 'record exists', 'record already in use'] as $needle) {
        if (str_contains($low, $needle)) {
            return 'temporary';
        }
    }

    foreach ([
        'already registered', 'already exists', 'already taken', 'already in use',
        'name exists', 'domain exists', 'prefix forbidden', 'reserved prefix', 'prefix is reserved',
        'name is reserved', 'duplicate',
        '已被注册', '已被占用', '已存在', '前缀禁止', '保留前缀', '已被使用', '名称已被',
    ] as $needle) {
        if (str_contains($low, $needle)) {
            return 'conflict';
        }
    }

    return 'temporary';
}

/**
 * Registration count limits for one request.
 *
 * instant_validate_new() uses it for immediate feedback, and instant_reserve() calls it AGAIN inside the
 * transaction after locking the account row (and the client-IP lock), so two requests racing each other
 * cannot both pass the quota, per-suffix, daily, hourly or per-IP checks.
 *
 * @return array<int, string> translated messages; empty when this account may register the name
 */
function instant_limit_errors(array $user, string $zoneName, ?array $zone = null): array
{
    /* Zerexa names are allocated by a partner, not out of the FreeDNS allowance: the ordinary
     * per-suffix, quota, daily and hourly limits do not apply.  What does apply is the lifetime cap
     * for a "once" suffix (fj.kg), for every account including merchants, plus the per-IP brake. */
    if (function_exists('zerexa_is_zone') && zerexa_is_zone($zoneName)) {
        if (function_exists('zerexa_registration_enabled') && !zerexa_registration_enabled()) {
            return [function_exists('zerexa_registration_paused_message')
                ? zerexa_registration_paused_message()
                : t('val.zone_choose')];
        }
        $errors = function_exists('zerexa_once_limit_errors')
            ? zerexa_once_limit_errors($user, $zoneName)
            : [];
        $merchant = function_exists('user_is_merchant') && user_is_merchant($user);
        $maxPerIp = max(1, (int)(function_exists('setting') ? setting('max_requests_per_ip_per_day', '5') : 5));
        if (!$merchant && function_exists('count_requests_from_ip')
            && count_requests_from_ip(client_ip()) >= $maxPerIp) {
            $errors[] = t('val.limit_ip');
        }

        return $errors;
    }

    if (function_exists('user_is_merchant') && user_is_merchant($user)) {
        return [];   // merchants keep their unlimited allowance
    }
    if ($zone === null && function_exists('zone_by_name')) {
        $zone = zone_by_name($zoneName);
    }
    $zone  = is_array($zone) ? $zone : [];
    $email = (string)($user['email'] ?? '');
    $errors = [];
    $nl0Permanent = function_exists('nodeloc_nl0_is_permanent')
        && nodeloc_nl0_is_permanent($user, $zoneName);

    $maxPerEmail = function_exists('zone_max_domains_per_email')
        ? zone_max_domains_per_email($zone)
        : 5;
    if ($email !== '' && $maxPerEmail > 0
        && function_exists('count_domains_for_email')
        && count_domains_for_email($email, $zoneName) >= $maxPerEmail) {
        $errors[] = t('val.limit_email', $maxPerEmail, $zoneName);
    }

    /* nl0.net registrations by NodeLoc first-registration accounts are permanent and do not consume
     * quota, so this check must not reject them even when their ordinary quota is fully used. */
    if (!$nl0Permanent && $email !== '' && function_exists('quota_for_email')) {
        $quota = quota_for_email($email);
        if (empty($quota['unlimited']) && ((int)$quota['used'] + 1) > (int)$quota['limit']) {
            $errors[] = t('val.quota_exceeded', (string)$quota['limit'], (string)$quota['used']);
        }
    }

    $perUserDay = function_exists('max_domains_per_user_per_day') ? max_domains_per_user_per_day() : 0;
    if ($email !== '' && $perUserDay > 0 && function_exists('count_domains_for_user_today')
        && count_domains_for_user_today($user) >= $perUserDay) {
        $errors[] = t('val.limit_user_daily', (string)$perUserDay);
    }

    $perUserHour = function_exists('max_domains_per_user_per_hour') ? max_domains_per_user_per_hour() : 0;
    if ($email !== '' && $perUserHour > 0 && function_exists('count_domains_for_user_last_hour')
        && count_domains_for_user_last_hour($user) >= $perUserHour) {
        $errors[] = t('val.limit_user_hourly', (string)$perUserHour);
    }

    $maxPerIp = max(1, (int)(function_exists('setting') ? setting('max_requests_per_ip_per_day', '5') : 5));
    if (function_exists('count_requests_from_ip') && count_requests_from_ip(client_ip()) >= $maxPerIp) {
        $errors[] = t('val.limit_ip');
    }

    return $errors;
}

/**
 * Validate a new domain request without writing anything.
 *
 * @param array<string, mixed>              $post    the POST data
 * @param array<string, array<string, mixed>> $zones instant_zones()
 * @param array<int, array<string, mixed>>|null $records pre-parsed apex records (API callers); null reads the form
 * @return array{zone: string, label: string, name: string, records: array, reuse: array|null, name_taken: bool}
 */
function instant_validate_new(array $post, array $user, array $zones, array &$errors, ?array $records = null): array
{
    $out = ['zone' => '', 'label' => '', 'name' => '', 'records' => [], 'reuse' => null, 'name_taken' => false];

    if (function_exists('user_email_verified') && !user_email_verified($user)) {
        $errors[] = t('val.email_verify_first');
        return $out;
    }

    $zoneName = strtolower(trim((string)($post['zone'] ?? '')));
    if ($zoneName === '' || !isset($zones[$zoneName])) {
        $errors[] = t('val.zone_choose');
        return $out;
    }
    $zone = $zones[$zoneName];
    $out['zone'] = $zoneName;

    $label = normalize_label((string)($post['label'] ?? ''), $zoneName);
    $out['label'] = $label;
    if ($label === '') {
        $errors[] = t('val.name_required');
        return $out;
    }
    $name = $label . '.' . $zoneName;
    $out['name'] = $name;

    if (str_contains($label, '.')) {
        $errors[] = t('val.name_dots', $label, $label);
    }
    $minLabelLength = max(1, (int)(function_exists('setting') ? setting('min_label_length', '2') : 2));
    if (strlen($label) < $minLabelLength || strlen($label) > 63) {
        $errors[] = t('val.name_length');
    }
    if (!valid_label($label)) {
        $errors[] = t('val.name_invalid');
    } elseif (in_array($label, forbidden_prefixes(), true)) {
        $errors[] = t('val.name_forbidden', $label);
    } elseif (in_array($label, reserved_labels(), true)) {
        $errors[] = t('val.name_reserved', $label);
    } elseif (function_exists('reserved_table_ready') && reserved_table_ready() && reserved_name_is_listed($zoneName, $label)) {
        $errors[] = t('val.reserved_use_channel', $label);
    }

    // ---- the records: 1-4 rows for the name itself, A/AAAA/CNAME/TXT ----
    if ($records !== null) {
        /* API clients hand in the same record rows collect_records_from_post() builds; validate them with
         * the same rules so an API registration cannot be looser than the web form. */
        $collected = validate_record_set($records, $name, $zoneName, 4, ['A', 'AAAA', 'CNAME', 'TXT'], true);
        $out['records'] = $collected['records'];
        foreach ($collected['errors'] as $error) {
            $errors[] = $error;
        }
    } elseif (function_exists('collect_records_from_post')) {
        $collected = collect_records_from_post(
            $name,
            $zoneName,
            4,
            ['A', 'AAAA', 'CNAME', 'TXT'],
            true
        );
        $out['records'] = $collected['records'];
        foreach ($collected['errors'] as $error) {
            $errors[] = $error;
        }
    } else {
        $errors[] = t('val.save_error');
    }

    // ---- a duplicate in the registry ----
    $existing = null;
    if ($name !== '') {
        $existing = db_one('SELECT * FROM domains WHERE name = ? LIMIT 1', [$name]);
    }
    if ($existing !== null) {
        $status = (string)($existing['status'] ?? '');
        if (!in_array($status, ['rejected', 'deleted'], true)) {
            $out['name_taken'] = true;
            // A request code and review state are for the holder, not for every
            // member checking whether a label is available.
            $errors[] = user_owns_domain($user, $existing)
                ? t('val.dup_domain', $name, status_text($status), (string)$existing['request_code'])
                : t('instant.name_unavailable', $name);
        } elseif (!domain_recyclable($existing)) {
            $out['name_taken'] = true;
            $errors[] = t('val.name_taken', $name);
        } else {
            $out['reuse'] = $existing;
        }
    }

    // ---- quotas and limits ----
    if ($errors === []) {
        /* Merchants are exempt from every registration count limit; ordinary accounts keep all checks.
         * The same helper runs again inside instant_reserve() under lock. */
        foreach (instant_limit_errors($user, $zoneName, $zone) as $limitError) {
            $errors[] = $limitError;
        }
    }

    // ---- the provider: is the name already used upstream? ----
    if ($errors === [] && $name !== '' && function_exists('publish_name_available')) {
        try {
            $probe = publish_name_available($zoneName, $name);
        } catch (Throwable $e) {
            $probe = ['ok' => false, 'available' => null, 'reason' => $e->getMessage()];
        }
        if (!empty($probe['ok']) && ($probe['available'] ?? null) === false) {
            $out['name_taken'] = true;
            log_action('instant_precheck_conflict', 'domain', null, $name . ': ' . (string)($probe['reason'] ?? ''));
            $errors[] = t('val.name_taken', $name);
        } elseif (empty($probe['ok'])) {
            log_action('instant_precheck_unknown', 'domain', null, $name . ': ' . (string)($probe['reason'] ?? ''));
        }
    }

    return $out;
}

/**
 * Write the local placeholder row and its records (short transaction, no network inside), then leave.
 *
 * @param array{zone: string, label: string, name: string, records: array, reuse: array|null} $validated
 * @return array{ok: bool, domain_id: int, error: string, request_code?: string, code?: string}
 */
function instant_reserve(array $user, array $validated): array
{
    $name = (string)$validated['name'];
    $zoneName = (string)$validated['zone'];
    $label = (string)$validated['label'];

    if (function_exists('user_email_verified') && !user_email_verified($user)) {
        return ['ok' => false, 'domain_id' => 0, 'error' => t('val.email_verify_first')];
    }

    $key = 'fd:new:' . strtolower((string)($user['email'] ?? ($user['id'] ?? '')));
    if (!instant_lock($key)) {
        return ['ok' => false, 'domain_id' => 0, 'code' => 'throttled', 'error' => t('val.throttled')];
    }

    /* The e-mail lock serialises one account. The per-IP allowance is shared by every account using the
     * same address, so it needs its own lock; otherwise two different accounts behind one IP could both
     * pass count_requests_from_ip() and exceed the limit together. */
    $ipKey    = '';
    $clientIp = client_ip();
    if ($clientIp !== '') {
        $ipKey = 'fd:new-ip:' . $clientIp;
        if (!instant_lock($ipKey, 2)) {
            instant_unlock($key);

            return ['ok' => false, 'domain_id' => 0, 'code' => 'throttled', 'error' => t('val.throttled')];
        }
    }

    $attempts = 3;
    try {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $pdo = db();
            try {
                $pdo->beginTransaction();

                // Serialise this account's quota, then re-check every count while holding the row lock.
                // The pre-lock check in instant_validate_new() is only for fast feedback.
                $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([(int)$user['id']]);
                $limitErrors = instant_limit_errors($user, $zoneName);
                if ($limitErrors !== []) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    return ['ok' => false, 'domain_id' => 0, 'code' => 'limit_reached', 'error' => implode(' ', $limitErrors)];
                }

                $domainId = 0;
                $email = (string)($user['email'] ?? '');
                $isZerexa = function_exists('zerexa_is_zone') && zerexa_is_zone($zoneName);
                // Zerexa names and the always-permanent suffixes do not enter the renewal cycle.
                $isPermanentZone = function_exists('renewal_zone_is_permanent') && renewal_zone_is_permanent((string)$zoneName);
                $fdExpiry = ($isZerexa || $isPermanentZone)
                    ? null
                    : (function_exists('renewal_expiry_for_user') ? renewal_expiry_for_user($user, (string)$zoneName) : null);
                $reuse = $validated['reuse'];
                $requestCode = generate_request_code();
                $hasExpiry = function_exists('renewal_columns_ready') && renewal_columns_ready();
                if (!$hasExpiry && setting_bool('renewal_enabled', true) && !$isZerexa && !$isPermanentZone
                    && !user_policy_permanent($user)
                    && !(function_exists('nodeloc_nl0_is_permanent') && nodeloc_nl0_is_permanent($user, $zoneName))) {
                    // Never turn an intended renewable registration into a permanent one
                    // because its expiration cannot be stored on this installation.
                    $pdo->rollBack();
                    log_action('instant_renewal_unavailable', 'domain', null, $name);
                    return ['ok' => false, 'domain_id' => 0, 'error' => t('val.save_error')];
                }

                if ($reuse !== null) {
                    $domainId = (int)$reuse['id'];
                    // Validation was only a snapshot. A different holder may have
                    // already reclaimed this very row while we waited for a lock.
                    $current = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$domainId]);
                    if ($current === null || (string)$current['name'] !== $name
                        || (string)$current['request_code'] !== (string)$reuse['request_code']
                        || !domain_recyclable($current)) {
                        $pdo->rollBack();
                        return ['ok' => false, 'domain_id' => 0, 'code' => 'name_taken', 'error' => t('val.dup_race', $name)];
                    }
                    domain_reset_recycled_holder($current, $requestCode);
                    db_query(
                        "UPDATE domains SET name = ?, label = ?, zone = ?, language = ?, reserved = 0, proxied = 0,
                            status = 'pending', request_code = ?, registrant_name = ?, registrant_email = ?,
                            created_ip = ?, created_at = NOW(), updated_at = NOW()"
                            . ($hasExpiry ? ', expires_at = ?' : '') . " WHERE id = ?",
                        array_merge([
                            $name, $label, $zoneName, lang(), $requestCode,
                            (string)($user['username'] ?? ''), $email, client_ip(),
                        ], $hasExpiry ? [$fdExpiry] : [], [$domainId])
                    );
                } else {
                    $pdo->prepare(
                        "INSERT INTO domains (name, label, zone, language, reserved, proxied, status, request_code,
                            registrant_name, registrant_email, created_ip, created_at, updated_at"
                            . ($hasExpiry ? ', expires_at' : '') . ")
                         VALUES (?, ?, ?, ?, 0, 0, 'pending', ?, ?, ?, ?, NOW(), NOW()" . ($hasExpiry ? ', ?' : '') . ")"
                    )->execute(array_merge([
                        $name, $label, $zoneName, lang(), $requestCode,
                        (string)($user['username'] ?? ''), $email, client_ip(),
                    ], $hasExpiry ? [$fdExpiry] : []));
                    $domainId = (int)$pdo->lastInsertId();
                }

                replace_records($domainId, (array)$validated['records']);

                if ($isZerexa) {
                    /* Freeze the address Zerexa knows this name by.  A later change of the holder's
                     * FreeDNS e-mail must not lock the registry out of the upstream name. */
                    if (function_exists('zerexa_provider_email_ready') && zerexa_provider_email_ready()) {
                        db_query('UPDATE domains SET provider_email = ? WHERE id = ?', [$email, $domainId]);
                    }
                    if (function_exists('zerexa_root_is_once') && zerexa_root_is_once($zoneName)) {
                        $claim = function_exists('zerexa_once_claim')
                            ? zerexa_once_claim($user, $zoneName, $name, $label, $domainId)
                            : ['ok' => false, 'error' => 'The lifetime-limit ledger is unavailable.'];
                        if (empty($claim['ok'])) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }

                            return ['ok' => false, 'domain_id' => 0, 'error' => (string)($claim['error'] ?? t('val.quota_exceeded', '1', '1'))];
                        }
                    }
                }
                $pdo->commit();

                return ['ok' => true, 'domain_id' => $domainId, 'request_code' => $requestCode, 'error' => ''];
            } catch (Throwable $e) {
                try {
                    if (db()->inTransaction()) {
                        db()->rollBack();
                    }
                } catch (Throwable $ignored) {
                }

                $mysqlErr = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
                $sqlState = $e instanceof PDOException
                    ? (string)($e->errorInfo[0] ?? $e->getCode())
                    : '';
                $deadlock = in_array($mysqlErr, [1213, 1205], true)
                    || $sqlState === '40001'
                    || stripos($e->getMessage(), 'deadlock') !== false
                    || stripos($e->getMessage(), 'lock wait timeout') !== false;
                if ($deadlock && $attempt < $attempts) {
                    log_action('instant_reserve_deadlock', 'domain', null,
                        $name . ': attempt ' . $attempt . ' from ' . $clientIp);
                    usleep(random_int(20000, 80000) * $attempt);
                    continue;
                }

                $dup = $e instanceof PDOException
                    && ((int)($e->errorInfo[1] ?? 0) === 1062
                        || stripos($e->getMessage(), 'Duplicate entry') !== false
                        || (string)$e->getCode() === '23000');
                if ($dup) {
                    log_action('instant_name_race', 'domain', null, $name . ' from ' . $clientIp);

                    return ['ok' => false, 'domain_id' => 0, 'code' => 'name_taken', 'error' => t('val.dup_race', $name)];
                }

                log_action('instant_reserve_failed', 'domain', null,
                    $name . ': ' . limit_chars($e->getMessage(), 200));

                return ['ok' => false, 'domain_id' => 0, 'error' => t('val.save_error')];
            }
        }

        return ['ok' => false, 'domain_id' => 0, 'error' => t('val.save_error')];
    } finally {
        if ($ipKey !== '') {
            instant_unlock($ipKey);
        }
        instant_unlock($key);
    }
}

/**
 * A durable marker for an in-flight/uncertain external write. It uses the existing
 * internal note (not the public note). A worker that died after the provider call
 * must not cause a second, unobserved write on the next click. The operator can
 * reconcile it via the existing domain review screen.
 */
const FD_INSTANT_UNCONFIRMED = '[instant:unconfirmed] Check provider state before retrying.';

function instant_needs_reconciliation(array $domain): bool
{
    return (string)($domain['status'] ?? '') === 'pending'
        && str_starts_with((string)($domain['admin_note'] ?? ''), FD_INSTANT_UNCONFIRMED);
}

/**
 * Publish one reservation, not simply whichever holder now occupies the numeric ID.
 * The named lock spans provider I/O and settlement, but neither SQL transaction
 * does. Other tools can still edit the row during the call: compare the generation,
 * holder and saved records again before accepting the reply.
 *
 * @return array{ok: bool, kind: string, error: string}
 */
function instant_publish(int $domainId, ?string $expectedRequestCode = null): array
{
    $key = 'fd:publish:' . $domainId;
    if (!instant_lock($key, 1)) {
        return ['ok' => false, 'kind' => 'temporary', 'error' => t('val.throttled')];
    }

    $reconcile = ['ok' => false, 'kind' => 'reconcile', 'error' => t('instant.reconcile')];
    $changed = ['ok' => false, 'kind' => 'changed', 'error' => t('instant.changed')];
    $pdo = db();
    $dispatched = false;
    try {
        $pdo->beginTransaction();
        $domain = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$domainId]);
        if ($domain === null || ($expectedRequestCode !== null && (string)$domain['request_code'] !== $expectedRequestCode)) {
            $pdo->rollBack();
            return $changed;
        }
        if ((string)$domain['status'] !== 'pending') {
            $pdo->rollBack();
            // Another request successfully finished this exact reservation while we waited.
            return $expectedRequestCode !== null && (string)$domain['status'] === 'active'
                ? ['ok' => true, 'kind' => 'ok', 'error' => ''] : $changed;
        }
        if (instant_needs_reconciliation($domain)) {
            $pdo->rollBack();
            return $reconcile;
        }
        $records = domain_records($domainId);
        $payload = publish_records_of($records);
        $name = (string)$domain['name'];
        $note = FD_INSTANT_UNCONFIRMED;
        if ((string)($domain['admin_note'] ?? '') !== '') {
            $note .= "\n" . $domain['admin_note'];
        }
        db_query('UPDATE domains SET admin_note = ?, updated_at = NOW() WHERE id = ?', [$note, $domainId]);
        $pdo->commit();

        $dispatched = true;
        $result = publish_sync_domain($domainId, $name, (string)$domain['zone'], $payload, false);

        $pdo->beginTransaction();
        $current = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$domainId]);
        if ($current === null || $current['request_code'] !== $domain['request_code']
            || $current['registrant_email'] !== $domain['registrant_email']
            || $current['name'] !== $name || $current['status'] !== 'pending'
            || $current['admin_note'] !== $note || domain_records($domainId) !== $records) {
            $pdo->rollBack();
            log_action('instant_publish_state_changed', 'domain', $domainId, $name . ': provider outcome requires review');
            return $reconcile;
        }

        if (($result['ok'] ?? null) === true) {
            // A mapping failure must roll back activation *and* any partial local mapping.
            publish_store_mapping($domainId, (array)($result['rows'] ?? []));
            db_query("UPDATE domains SET status = 'active', decided_at = NOW(), decided_by = 'auto-instant',
                admin_note = NULL, updated_at = NOW() WHERE id = ?", [$domainId]);
            $pdo->commit();
            log_action('instant_published', 'domain', $domainId, $name);
            return ['ok' => true, 'kind' => 'ok', 'error' => ''];
        }

        $error = instant_short_error((string)($result['error'] ?? ''));
        $kind = instant_failure_kind($error);
        $partial = ($result['ok'] ?? null) !== false || !empty($result['uncertain']) || !empty($result['rows'])
            || !empty($result['created']) || !empty($result['updated']) || !empty($result['deleted'])
            || !empty($result['changed']);
        // A name conflict is not permission to erase somebody else's remote DNS.
        // Preserve any existing allocation/mapping for the operator to reconcile.
        if ($partial || ($kind === 'conflict' && (!empty($current['provider_owned'])
            || trim((string)$current['provider_ref']) !== ''
            || db_value('SELECT 1 FROM dns_records WHERE domain_id = ? LIMIT 1', [$domainId], 0)))) {
            $pdo->rollBack();
            log_action('instant_publish_uncertain', 'domain', $domainId, $name . ': ' . $error);
            return $reconcile;
        }
        if ($kind === 'conflict') {
            // Only this unpublished local reservation is discarded. Its records and
            // pending changes follow the existing foreign keys; do not call a remote delete.
            db_query('DELETE FROM domains WHERE id = ?', [$domainId]);
        } else {
            db_query("UPDATE domains SET admin_note = ?, updated_at = NOW() WHERE id = ?",
                ['publish pending: ' . $error, $domainId]);
        }
        $pdo->commit();
        log_action('instant_publish_failed', 'domain', $domainId, $name . ': ' . $kind . ': ' . $error);
        return ['ok' => false, 'kind' => $kind, 'error' => $error];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_action('instant_publish_exception', 'domain', $domainId, limit_chars($e->getMessage(), 200));
        return $dispatched ? $reconcile : ['ok' => false, 'kind' => 'temporary', 'error' => t('val.save_error')];
    } finally {
        instant_unlock($key);
    }
}

/* ------------------------------------------------------------------ *
 * Opt-in periodic retry for pending registrations                     *
 * ------------------------------------------------------------------ */

function pending_retry_enabled(): bool
{
    return setting_bool('pending_retry_enabled', false);
}

function pending_retry_min_age_minutes(): int
{
    return max(1, min(1440, (int)setting('pending_retry_min_age_minutes', '10')));
}

function pending_retry_max_attempts(): int
{
    return max(1, min(100, (int)setting('pending_retry_max_attempts', '5')));
}

function pending_retry_batch_size(): int
{
    return max(1, min(50, (int)setting('pending_retry_batch_size', '5')));
}

/** How many automatic retry attempts this domain has already had (manual passes do not count). */
function pending_retry_attempts(int $domainId): int
{
    try {
        return (int)db_value(
            "SELECT COUNT(*) FROM audit_log
              WHERE target_type = 'domain' AND target_id = ? AND action = 'pending_retry_attempt'",
            [$domainId],
            0
        );
    } catch (Throwable $e) {
        return 0;
    }
}

function pending_retry_pending_count(): int
{
    try {
        return (int)db_value(
            "SELECT COUNT(*) FROM domains WHERE status = 'pending' AND admin_note LIKE 'publish pending:%'",
            [],
            0
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Retry registrations whose immediate publish failed temporarily (admin_note starts with
 * "publish pending:"). It never touches ordinary pending applications or rows marked
 * "[instant:unconfirmed]" (those need operator reconciliation first).
 *
 * The switch is OFF by default. $force is for the manual "Retry pending now" button: it bypasses
 * the switch, cooldown and attempt cap for that pass. Automatic passes obey all three.
 *
 * @return array{enabled:bool,attempted:int,published:int,still_pending:int,skipped:int,messages:string[]}
 */
function pending_retry_run(int $limit = 0, bool $force = false): array
{
    $out = [
        'enabled'       => pending_retry_enabled(),
        'attempted'     => 0,
        'published'     => 0,
        'still_pending' => 0,
        'skipped'       => 0,
        'messages'      => [],
    ];
    if (!$out['enabled'] && !$force) {
        return $out;
    }
    if (!function_exists('instant_publish')) {
        return $out;
    }

    $limit = $limit > 0 ? min(50, $limit) : pending_retry_batch_size();
    $minAge = pending_retry_min_age_minutes();
    $maxAttempts = pending_retry_max_attempts();
    $cutoff = time() - $minAge * 60;
    $rows = db_all(
        "SELECT id, request_code, name, admin_note, updated_at
           FROM domains
          WHERE status = 'pending' AND admin_note LIKE 'publish pending:%'
          ORDER BY updated_at ASC, id ASC
          LIMIT 200"
    );

    foreach ($rows as $row) {
        if ($out['attempted'] >= $limit) {
            break;
        }
        $id = (int)$row['id'];
        $attempts = pending_retry_attempts($id);
        if (!$force && $attempts >= $maxAttempts) {
            $out['skipped']++;
            continue;
        }
        $updated = strtotime((string)$row['updated_at']);
        if (!$force && $updated !== false && $updated > $cutoff) {
            continue;
        }

        $out['attempted']++;
        log_action(
            'pending_retry_attempt',
            'domain',
            $id,
            'automatic attempt ' . ($attempts + 1) . '/' . $maxAttempts . ': ' . (string)$row['name']
        );
        try {
            $result = instant_publish($id, (string)$row['request_code']);
        } catch (Throwable $e) {
            $result = ['ok' => false, 'kind' => 'temporary', 'error' => limit_chars($e->getMessage(), 200)];
        }
        if (!empty($result['ok'])) {
            $out['published']++;
            log_action('pending_retry_result', 'domain', $id, 'published: ' . (string)$row['name']);
        } else {
            $out['still_pending']++;
            $kind = (string)($result['kind'] ?? '');
            $error = limit_chars((string)($result['error'] ?? ''), 180);
            log_action('pending_retry_result', 'domain', $id, 'still pending (' . $kind . '): ' . $error);
            $out['messages'][] = (string)$row['name'] . ': ' . $error;
        }
    }

    return $out;
}

/**
 * A short quota line for the page: "2 of 10 names used for this address", or '' when quotas are off.
 */
function instant_quota_note(array $user): string
{
    $email = (string)($user['email'] ?? '');
    if ($email === '' || !function_exists('quota_for_email')) {
        return '';
    }
    try {
        $quota = quota_for_email($email);
    } catch (Throwable $e) {
        return '';
    }
    if (!empty($quota['unlimited'])) {
        return t('instant.quota_unlimited');
    }

    return t('instant.quota_used', (int)$quota['used'], (int)$quota['limit']);
}
