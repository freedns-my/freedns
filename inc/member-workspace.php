<?php
declare(strict_types=1);

/** Presentation helpers for a signed-in holder's domain workspace. */

function member_workspace_assets(): void
{
    $GLOBALS['FD_EXTRA_CSS'][] = 'assets/member-workspace.css';
}

/** First use the holder index, then enforce the same exact case-folded identity as detail screens. */
function member_holder_scope(bool $aliased = true): string
{
    $column = $aliased ? 'd.registrant_email' : 'registrant_email';
    return $column . ' = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AND BINARY LOWER(' . $column . ') = BINARY ?';
}

function member_holder_args(array $user): array
{
    $email = strtolower((string)$user['email']);
    return [$email, $email];
}

/** Normalize requests once and never use an untrusted return URL after a POST. */
function member_portfolio_filter(array $query): array
{
    $q = limit_chars(trim(post_scalar($query['q'] ?? '')), 190);
    $status = post_scalar($query['status'] ?? '');
    if (!in_array($status, ['active', 'pending', 'suspended', 'rejected', 'deleted'], true)) {
        $status = '';
    }

    return ['q' => $q, 'status' => $status, 'page' => max(1, (int)post_scalar($query['page'] ?? 1))];
}

function member_portfolio_link(array $filter, ?int $page = null): string
{
    $args = array_filter([
        'q' => $filter['q'],
        'status' => $filter['status'],
        'page' => ($page ?? $filter['page']) > 1 ? ($page ?? $filter['page']) : '',
    ], static fn($value): bool => $value !== '');

    return url('account/domains.php' . ($args ? '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986) : ''));
}

/**
 * Use exactly the ownership and ordering contract of user_domains(). Do not
 * load the entire portfolio (including records and change counts) to render
 * one screen. Wildcards in the search box are always literal characters.
 */
function member_portfolio(array $user, array $filter, int $pageSize = 20): array
{
    $pageSize = max(1, min(100, $pageSize));
    $scope = member_holder_scope();
    $args = member_holder_args($user);

    $groups = db_all('SELECT d.status, COUNT(*) AS n FROM domains d WHERE ' . $scope . ' GROUP BY d.status', $args);
    $counts = [];
    foreach ($groups as $group) {
        $counts[(string)$group['status']] = (int)$group['n'];
    }
    $total = array_sum($counts);
    $records = $total > 0 ? (int)db_value('SELECT COUNT(*) FROM records r
        JOIN domains d ON d.id = r.domain_id WHERE ' . $scope, $args, 0) : 0;

    if ($filter['status'] !== '') {
        $scope .= ' AND d.status = ?';
        $args[] = $filter['status'];
    }
    if ($filter['q'] !== '') {
        $scope .= ' AND LOCATE(?, d.name) > 0';
        $args[] = $filter['q'];
        $matched = (int)db_value('SELECT COUNT(*) FROM domains d WHERE ' . $scope, $args, 0);
    } else {
        $matched = $filter['status'] === '' ? $total : ($counts[$filter['status']] ?? 0);
    }
    $pages = max(1, (int)ceil($matched / $pageSize));
    $page = min($filter['page'], $pages);
    $offset = ($page - 1) * $pageSize;
    // LIMIT and OFFSET are derived exclusively from the counts and integers above.
    $rows = $matched === 0 ? [] : db_all(
        "SELECT d.*,
            (SELECT COUNT(*) FROM records r WHERE r.domain_id = d.id) AS record_count,
            (SELECT COUNT(*) FROM change_requests c WHERE c.domain_id = d.id AND c.status = 'pending') AS change_count
         FROM domains d WHERE " . $scope . "
         ORDER BY FIELD(d.status, 'active', 'pending', 'suspended', 'rejected', 'deleted'), d.name, d.id
         LIMIT " . $pageSize . ' OFFSET ' . $offset, $args
    );

    return compact('rows', 'counts', 'total', 'records', 'matched', 'page', 'pages');
}

function member_status_class(string $status): string
{
    return match ($status) {
        'active' => 'vc-pill-ok',
        'pending' => 'vc-pill-warn',
        'rejected' => 'vc-pill-err',
        default => 'vc-pill-muted',
    };
}

/** Expiry is a property of the name, not a guess based on the user's sign-up date. */
function member_expiry_text(array $domain): string
{
    if (!domain_is_renewable($domain)) {
        return t('member.permanent');
    }
    $ts = strtotime((string)$domain['expires_at']);
    if ($ts === false) {
        return t('member.unknown_expiry');
    }
    $date = date('Y-m-d', $ts);
    return t($ts < time() ? 'member.expired_on' : 'member.expires_on', $date);
}

/** The newest six account events do not require sorting the holder's entire portfolio in PHP. */
function member_dashboard_activity(array $user): array
{
    $scope = member_holder_scope();
    $args = member_holder_args($user);
    $registrations = db_all("SELECT d.name, d.created_at AS happened, d.status
        FROM domains d WHERE " . $scope . " ORDER BY d.created_at DESC, d.id DESC LIMIT 6", $args);
    $changes = db_all("SELECT d.name, c.submitted_at AS happened
        FROM change_requests c JOIN domains d ON d.id = c.domain_id
        WHERE " . $scope . " AND c.status = 'pending'
        ORDER BY c.submitted_at DESC, c.id DESC LIMIT 6", $args);
    $events = [];
    if (!empty($user['last_login_at'])) {
        $events[] = ['label' => t('member.signed_in'), 'when' => (string)$user['last_login_at'], 'status' => ''];
    }
    foreach ($registrations as $row) {
        $events[] = ['label' => t('member.registered', (string)$row['name']), 'when' => $row['happened'], 'status' => $row['status']];
    }
    foreach ($changes as $row) {
        $events[] = ['label' => t('member.changed', (string)$row['name']), 'when' => $row['happened'], 'status' => 'pending'];
    }
    usort($events, static fn($left, $right) => strcmp($right['when'], $left['when']));
    return array_slice($events, 0, 6);
}

/**
 * Serialize short, database-only holder actions with ownership transfers.
 * Always re-check the current row, not the account's earlier portfolio snapshot.
 * Never call a provider, send mail or redirect from inside the callback.
 */
function member_locked_domain(array $user, int $id, callable $action): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $domain = db_one('SELECT * FROM domains WHERE id = ? FOR UPDATE', [$id]);
        $result = $domain !== null && user_owns_domain($user, $domain)
            ? $action($domain) : ['error' => t('account.manage_not_found')];
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/** Fingerprint the concrete rows the editor displays, not mutable timestamps or a user's whole account. */
function member_record_revision(array $domain, array $records, ?array $pending): string
{
    $stamp = [];
    foreach (['id','name','zone','request_code','registrant_email','status','delegated','proxied'] as $key) {
        $stamp[] = (string)($domain[$key] ?? '');
    }
    $stamp[] = $pending === null ? null : [(int)$pending['id'], (string)$pending['snapshot']];
    foreach ($records as $record) {
        $row = [];
        foreach (['id','sub','type','value','ttl','proxied'] as $key) { $row[] = (string)($record[$key] ?? ''); }
        $stamp[] = $row;
    }
    return hash('sha256', serialize($stamp));
}

/** One confirmed submit per rendered form. Multiple tabs have independent, bounded tickets. */
function member_edit_intent(int $uid, int $id, string $revision): string
{
    $all = (array)($_SESSION['fd_record_forms'] ?? []);
    $all = array_filter($all, static fn($value): bool => is_array($value) && ($value[3] ?? 0) > time());
    $token = bin2hex(random_bytes(18));
    $all[$token] = [$uid,$id,$revision,time()+7200];
    $_SESSION['fd_record_forms'] = array_slice($all,-40,null,true);
    return $token;
}

function member_take_edit_intent(string $token, int $uid, int $id, string $revision): bool
{
    $saved = $_SESSION['fd_record_forms'][$token] ?? null;
    unset($_SESSION['fd_record_forms'][$token]);
    return is_array($saved) && $saved[0] === $uid && $saved[1] === $id && $saved[2] === $revision && $saved[3] > time();
}
