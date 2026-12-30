<?php
declare(strict_types=1);

/* Single-entry panel: capability table, role menu and page gating (no DB, stubs only). */
function users_table_ready(): bool { return true; }
function db_one(string $sql, array $params = []): ?array { return ['Field' => 'is_merchant']; }

require dirname(__DIR__, 2) . '/inc/merchant.php';

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $label\n");
    }
};

$merchant = ['id' => 1, 'is_merchant' => 1];
$user = ['id' => 2, 'is_merchant' => 0];

$check(fd_panel_role($merchant) === 'merchant', 'merchant role');
$check(fd_panel_role($user) === 'user', 'user role');
$check(fd_panel_role(null) === 'guest', 'guest role');

// Consumer-only pages stay closed to merchants, open to ordinary accounts.
foreach (['shop', 'market', 'forward', 'upgrade', 'theme', 'close'] as $page) {
    $check(!fd_panel_page_allowed($page, $merchant), "merchant blocked from $page");
    $check(fd_panel_page_allowed($page, $user), "user allowed $page");
}
// Shared workspace and auth pages open to both.
foreach (['index', 'domains', 'api', 'apps', 'developer', 'profile', 'login', 'register'] as $page) {
    $check(fd_panel_page_allowed($page, $merchant), "merchant allowed $page");
    $check(fd_panel_page_allowed($page, $user), "user allowed $page");
}

// Menus are generated from the same table: merchant menu has no consumer-only links.
$pagesOf = static function (array $groups): array {
    $pages = [];
    foreach ($groups as [, $items]) {
        foreach ($items as $item) {
            $pages[] = (string)$item[0];
        }
    }
    return $pages;
};
$merchantPages = $pagesOf(fd_panel_menu_groups(true, true));
$userPages = $pagesOf(fd_panel_menu_groups(true, false));
foreach (['shop', 'market', 'upgrade', 'theme', 'close', 'shared'] as $page) {
    $check(!in_array($page, $merchantPages, true), "merchant menu hides $page");
}
foreach (['index', 'domains', 'api', 'apps', 'developer'] as $page) {
    $check(in_array($page, $merchantPages, true), "merchant menu has $page");
}
foreach (['shop', 'market', 'upgrade'] as $page) {
    $check(in_array($page, $userPages, true), "user menu has $page");
}

if ($fail > 0) {
    fwrite(STDERR, "$fail panel capability check(s) failed\n");
    exit(1);
}
echo "panel capabilities ok\n";
