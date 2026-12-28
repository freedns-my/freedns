<?php
declare(strict_types=1);

/** Run with php tools/tests/admin-render.php. No server, database, real session or provider required. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('FD_ROOT', dirname(__DIR__, 2));
define('FD_INC', FD_ROOT . '/inc');
require FD_INC . '/functions.php';
require FD_INC . '/admin-lang.php';
require FD_INC . '/auth.php';
require FD_INC . '/views.php';
require FD_INC . '/admin-workspace.php';

$count = 0;
$check = static function (bool $condition, string $message) use (&$count): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
    $count++;
};
$GLOBALS['FD_CONFIG'] = ['site' => ['base_url' => 'https://example.test/registry']];
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_NAME'] = '/registry/admin/domains.php';
$_GET = $_COOKIE = $_SESSION = [];

admin_lang_apply();
$check(lang() === 'zh', 'default operator language remains Chinese');
$check(session_status() !== PHP_SESSION_ACTIVE, 'choosing the default does not issue a session');
$GLOBALS['FD_ADMIN'] = ['is_owner' => 0, 'username' => 'fixture'];
$menu = vc_admin_nav();
$check(substr_count($menu, '<li>') === 2, 'only the two assigned reviewer destinations are rendered');
$check(str_contains($menu, '/registry/admin/domains.php" aria-current="page"'), 'current reviewer route');
$check(!str_contains($menu, 'logs.php') && !str_contains($menu, 'users.php'), 'no privileged menu in reviewer HTML');

$GLOBALS['FD_ADMIN']['is_owner'] = 1;
$expected = nav_admin();
$menu = vc_admin_nav();
$check(substr_count($menu, '<li>') === count($expected), 'the directory preserves the complete owner menu');
$check(array_diff_key($expected, admin_nav_zh()) === [], 'every enabled menu entry has a Chinese label');
foreach ($expected as $key => $_label) {
    $path = str_starts_with($key, '/') ? ltrim($key, '/') : 'admin/' . $key;
    $check(is_file(FD_ROOT . '/' . $path), 'menu path exists: ' . $path);
    $check(str_contains($menu, 'https://example.test/registry/' . $path . '"'), 'installation prefix: ' . $path);
}
$_SERVER['SCRIPT_NAME'] = '/registry/blog/admin/index.php';
$menu = vc_admin_nav();
$check(substr_count($menu, 'aria-current="page"') === 1, 'blog dashboard is not also the registry dashboard');
$check(str_contains($menu, '/blog/admin/index.php" aria-current="page"'), 'blog destination has the active marker');

foreach (glob(FD_ROOT . '/admin/*.php') as $file) {
    preg_match_all("/adw_column\('([^']+)'\)/", (string)file_get_contents($file), $columns);
    foreach (array_unique($columns[1]) as $label) {
        $check(adw_column($label) !== $label, 'mobile operator column is localized: ' . $label);
    }
}
$source = '<p>Dashboard</p><textarea name="announcement">Dashboard</textarea>'
    . '<pre>Dashboard</pre><code>Dashboard</code><input type="hidden" name="action" value="approve">'
    . '<input type="submit" name="action" value="approve"><button name="action" value="reject">Reject</button>'
    . '<input type="submit" value="Save">' . admin_literal("Dashboard\n<sample>", true);
$html = admin_zh_translate_html($source);
$check(str_contains($html, '<span translate="no">Dashboard<br />' . "\n" . '&lt;sample&gt;</span>'),
    'user-authored display content stays literal and escaped in a translated view');
$check(str_contains($html, '<p>仪表盘</p>'), 'display copy is localized');
$check(str_contains($html, '<textarea name="announcement">Dashboard</textarea>'), 'editable data stays literal');
$check(str_contains($html, '<pre>Dashboard</pre><code>Dashboard</code>'), 'code stays literal');
$check(substr_count($html, 'name="action" value="approve"') === 2, 'form action data stays stable');
$check(str_contains($html, '<button name="action" value="reject">'), 'button action data stays stable');

$_GET['lang'] = 'en';
admin_lang_apply();
$_GET = [];
$check(admin_lang() === 'en' && lang() === 'en', 'explicit language is remembered');
$check(admin_zh_translate_html($source) === $source, 'English markup stays unchanged');

$check(adw_return_path('index.php') === '/registry/admin/index.php', 'dashboard decision returns under the installation prefix');
$check(adw_return_path('domains.php', ['q' => 'a&b', 'page' => 2]) === '/registry/admin/domains.php?q=a%26b&page=2',
    'domain decision preserves installed path, search and page');
$tabs = adw_status_tabs(['all' => 12, 'pending' => 3], 'pending', ['q' => 'a&b', 'zone' => 'unit.test']);
$check(substr_count($tabs, 'aria-current="page"') === 1, 'one selected status');
$check(str_contains($tabs, '?status=pending&amp;q=a%26b&amp;zone=unit.test'), 'filters survive a status change');
$check(!str_contains($tabs, 'page='), 'a status change restarts pagination');
$pager = adw_pager(paginate(111, 50, 2), ['status' => 'active', 'q' => 'a&b']);
$check(str_contains($pager, 'Page 2 of 3'), 'page indicator');
$check(str_contains($pager, 'q=a%26b&amp;page=1') && str_contains($pager, 'q=a%26b&amp;page=3'),
    'both pagination links preserve encoded filters');
$check(adw_pager(paginate(0, 50, 5), []) === '', 'empty lists have no paging links');
$_GET = ['lang' => 'zh', 'q' => 'a&b', 'page' => '2'];
admin_lang_apply();
$language = admin_lang_switcher();
$check(str_contains($language, '?lang=en&amp;q=a%26b&amp;page=2'), 'language switch preserves the current view');
$check(!str_contains($language, 'https://'), 'language switch targets the current document');

echo "Admin render checks: {$count} passed.\n";
