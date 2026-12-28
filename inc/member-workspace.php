<?php
declare(strict_types=1);

/** Presentation helpers for a signed-in holder's domain workspace. */

function member_workspace_assets(): void
{
    $GLOBALS['FD_EXTRA_CSS'][] = 'assets/member-workspace.css';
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
    $owner = strtolower((string)$user['email']);
    $scope = 'LOWER(d.registrant_email) = ?';
    $args = [$owner];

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
    $owner = strtolower((string)$user['email']);
    $registrations = db_all("SELECT d.name, d.created_at AS happened, d.status
        FROM domains d WHERE LOWER(d.registrant_email) = ? ORDER BY d.created_at DESC, d.id DESC LIMIT 6", [$owner]);
    $changes = db_all("SELECT d.name, c.submitted_at AS happened
        FROM change_requests c JOIN domains d ON d.id = c.domain_id
        WHERE LOWER(d.registrant_email) = ? AND c.status = 'pending'
        ORDER BY c.submitted_at DESC, c.id DESC LIMIT 6", [$owner]);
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
            ? $action($domain) : ['error' => t('share.not_mine')];
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}
