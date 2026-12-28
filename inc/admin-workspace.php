<?php
declare(strict_types=1);

/** Rendering helpers for the server-rendered operator lists. No user or provider values are markup. */
function adw_status_label(string $state): string
{
    $labels = [
        'all' => ['All', '全部'], 'pending' => ['Pending', '待处理'], 'active' => ['Active', '已生效'],
        'suspended' => ['Suspended', '已暂停'], 'rejected' => ['Rejected', '已拒绝'],
        'open' => ['Open', '待处理'], 'seen' => ['Seen', '已查看'], 'done' => ['Done', '已完成'],
        'accepting' => ['Accepting requests', '接受申请'], 'closed' => ['Closed', '已关闭'],
        'resolved' => ['Resolved', '已处理'], 'sold' => ['Sold', '已售出'], 'withdrawn' => ['Withdrawn', '已撤回'],
        'accepted' => ['Completed', '已完成'], 'expired' => ['Expired', '已过期'],
        'cancelled' => ['Cancelled', '已取消'],
        'deleted' => ['Deleted', '已删除'], 'approved' => ['Approved', '已批准'],
    ];
    return isset($labels[$state]) ? $labels[$state][is_zh() ? 1 : 0] : status_text($state);
}

function adw_status_badge(string $state): string
{
    $known = in_array($state, ['pending', 'active', 'suspended', 'rejected', 'deleted', 'approved'], true);
    return '<span class="adw-status' . ($known ? ' adw-status-' . $state : '') . '">'
        . h(adw_status_label($state)) . '</span>';
}

/** GET filters, not scripted tabs. Keep the other filters and restart at page one. */
function adw_status_tabs(array $counts, string $selected, array $query = []): string
{
    $out = '<nav class="adw-tabs" aria-label="' . h(is_zh() ? '按状态筛选' : 'Filter by status') . '">';
    foreach ($counts as $state => $count) {
        $out .= '<a href="?' . h(http_build_query(['status' => $state] + $query)) . '"'
            . ($selected === $state ? ' aria-current="page"' : '') . '><span>' . h(adw_status_label($state))
            . '</span><span class="adw-count">' . number_format((int)$count) . '</span></a>';
    }
    return $out . '</nav>';
}

function adw_pager(array $pager, array $query): string
{
    $page = (int)$pager['page'];
    $pages = (int)$pager['pages'];
    if ($pages <= 1) {
        return '';
    }
    $link = static fn(int $n, string $label) => '<a href="?'
        . h(http_build_query($query + ['page' => $n])) . '">' . h($label) . '</a>';
    $zh = is_zh();
    return '<nav class="adw-pager" aria-label="' . h($zh ? '分页' : 'Pagination') . '">'
        . ($page > 1 ? $link($page - 1, $zh ? '上一页' : 'Previous') : '')
        . '<span>' . h($zh ? "第 {$page} / {$pages} 页" : "Page {$page} of {$pages}") . '</span>'
        . ($page < $pages ? $link($page + 1, $zh ? '下一页' : 'Next') : '') . '</nav>';
}

/** The semantic column header remains in the table; the mobile visual label is localized too. */
function adw_column(string $label): string
{
    return h(admin_zh_text($label));
}

/** A decision handler accepts site-local return paths, not absolute URLs. Keep the installation
 * prefix, use a canonical /admin/ route and preserve only the list's normalized filter values. */
function adw_return_path(string $script, array $query = []): string
{
    $base = rtrim((string)parse_url(app_base_url(), PHP_URL_PATH), '/');
    return $base . '/admin/' . $script . ($query ? '?' . http_build_query($query) : '');
}

/** A stale operator link or form must not fetch another suffix's proposal. */
function adw_scoped_change(int $id): ?array
{
    [$scope, $params] = admin_scope_sql('d.zone');
    return db_one('SELECT c.* FROM change_requests c JOIN domains d ON d.id = c.domain_id WHERE c.id = ?'
        . $scope, [$id, ...$params]);
}
