<?php
declare(strict_types=1);

// Pure calendar/query contract; the HTTP test suite may also run against a disposable database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/inc/blog.php';

function expect(bool $ok, string $context): void
{
    if (!$ok) {
        throw new RuntimeException($context);
    }
}

function db_one(string $sql): array
{
    expect($sql === "SHOW TABLES LIKE 'blog_posts'", 'Unexpected table lookup');
    return ['blog_posts'];
}

function setting(string $key, string $default): string
{
    expect($key === 'blog_per_page', 'Unexpected setting');
    return '2';
}

function db_value(string $sql, array $args): int
{
    $GLOBALS['archiveCount'] = [$sql, $args];
    return 3;
}

function db_all(string $sql, array $args): array
{
    $GLOBALS['archiveRows'] = [$sql, $args];
    return [];
}

$jan = ['2025-01-01 00:00:00', '2025-01-31 23:59:59.999999'];
expect(blog_archive_bounds('2025', '1') === $jan && blog_archive_bounds('2025', '01') === $jan, 'January URL');
expect(blog_archive_bounds('2024', '2')[1] === '2024-02-29 23:59:59.999999', 'Leap day');
expect(blog_archive_bounds('2025', '02')[1] === '2025-02-28 23:59:59.999999', 'Non-leap February');
foreach ([['2025', '0'], ['2025', '13'], ['not-a-year', '1'], ['2025', '1 '], ['', '']] as [$year, $month]) {
    expect(blog_archive_bounds($year, $month) === null, 'Invalid archive period');
}
$page = blog_posts(2, ['status' => 'published', 'published_between' => $jan]);
foreach ([$GLOBALS['archiveCount'], $GLOBALS['archiveRows']] as [$sql, $args]) {
    expect(str_contains($sql, 'p.status = ? AND p.published_at BETWEEN ? AND ?'), 'Filter before counting/paging');
    expect($args === ['published', ...$jan], 'Identical bound values for count and rows');
}
expect($page['page'] === 2 && str_contains($GLOBALS['archiveRows'][0], 'LIMIT 2 OFFSET 2'), 'Second archive page');
expect(blog_category_id('13') === 13 && blog_category_id('1') === 1, 'Positive category IDs');
foreach ([null, [], '00', '01', '0', '-1', '+2', '2pages', '4294967296', '99999999999'] as $badCategory) {
    expect(blog_category_id($badCategory) === null, 'Invalid category');
}
$page = blog_posts(2, ['status' => 'published', 'category' => blog_category_id('13')]);
foreach ([$GLOBALS['archiveCount'], $GLOBALS['archiveRows']] as [$sql, $args]) {
    expect(str_contains($sql, 'p.status = ? AND p.category_id = ?') && $args === ['published', 13],
        'Category filter applies before both count and pagination');
}
expect(blog_excerpt(['body' => '<b>一二三四</b>'], 3) === '一二三…', 'UTF-8 excerpt works without mbstring');
expect(blog_excerpt(['body' => 'complete'], 8) === 'complete', 'Exact excerpt length is not shortened');
echo "Archive and category filters passed.\n";
