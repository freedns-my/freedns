<?php
declare(strict_types=1);

/** Offline catalogue and routing contracts. No bootstrap, database, session, DNS or network. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('FD_ROOT', dirname(__DIR__, 2));
define('FD_INC', FD_ROOT . '/inc');
require FD_INC . '/functions.php';
require FD_INC . '/ui-strings.php';

$failures = [];
$checks = 0;
function check_i18n(bool $ok, string $message): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures[] = $message;
    }
}

/** Compare which argument is formatted as which type, not word order or number of percent signs. */
function format_args(string $value): array
{
    preg_match_all('/%%|%(?:(\d+)\$)?[-+0-9.]*([bcdeEfFgGosuxX])/', $value, $matches, PREG_SET_ORDER);
    $args = [];
    $next = 1;
    foreach ($matches as $match) {
        if ($match[0] !== '%%') {
            $position = $match[1] === '' ? $next++ : (int)$match[1];
            $args[] = $position . ':' . $match[2];
        }
    }
    sort($args, SORT_STRING);

    return $args;
}

$locales = array_keys(fd_languages());
$english = lang_catalogue_for('en');
check_i18n($english !== [], 'English catalogue is empty');
check_i18n(format_args('%s: %d (100%%)') === format_args('%2$d : %1$s (100%%)'), 'Positional translation');
check_i18n(format_args('%s: %d') !== format_args('%1$d: %2$s'), 'Argument type drift');
foreach ($locales as $lang) {
    $catalogue = lang_catalogue_for($lang);
    foreach (array_diff_key($english, $catalogue) as $key => $_) {
        check_i18n(false, "$lang missing $key");
    }
    foreach (array_diff_key($catalogue, $english) as $key => $_) {
        check_i18n(false, "$lang unknown key $key");
    }
    foreach ($catalogue as $key => $value) {
        check_i18n(is_string($value) && $value !== '' && (bool)preg_match('//u', $value), "$lang invalid text: $key");
        if (isset($english[$key]) && is_string($value)) {
            check_i18n(format_args($english[$key]) === format_args($value), "$lang format arguments: $key");
        }
    }
    lang_switch($lang);
    check_i18n(lang() === $lang && !lang_incomplete(), "$lang incomplete or wrong active locale");
}
foreach (ui_table() as $key => $row) {
    check_i18n(!array_diff($locales, array_keys($row)) && !array_diff(array_keys($row), $locales), "ui: $key locales");
    foreach ($locales as $lang) {
        $s = $row[$lang] ?? '';
        check_i18n(is_string($s) && $s !== '' && (bool)preg_match('//u', $s), "ui: $key $lang invalid");
        check_i18n(format_args($row['en']) === format_args($s), "ui: $key $lang format arguments");
    }
}
// Validate every shipped wrapper without executing logouts, OAuth handlers or operator actions.
$wrappers = 0;
foreach (array_diff($locales, ['en']) as $code) {
    $dir = FD_ROOT . '/' . $code . '/';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $wrappers++;
        $relative = substr($file->getPathname(), strlen($dir));
        $source = file_get_contents($file->getPathname());
        check_i18n(str_contains($source, "\$FD_FORCE_LANG = '$code';"), "$code/$relative: wrong language selector");
        $pattern = "~^require (?:dirname\\(__DIR__(?:, (\\d+))?\\)|(__DIR__)) \\. '([^']+)';~m";
        if (!preg_match($pattern, $source, $include)) {
            check_i18n(false, "$code/$relative: expected a wrapper require");
            continue;
        }
        $base = $include[2] === '__DIR__' ? $file->getPath() : dirname($file->getPath(), (int)($include[1] ?: 1));
        $target = realpath($base . $include[3]);
        check_i18n($target !== false && $target === realpath(FD_ROOT . '/' . $relative), "$code/$relative: wrong entry point");
    }
}
check_i18n(lang_catalogue_for('unsupported') === [], 'Unknown locale');
lang_switch('unsupported');
check_i18n(lang() === 'en' && t('not.a.known.key') === 'not.a.known.key', 'Missing key fallback');
$GLOBALS['FD_SETTINGS'] = []; // Do not query the database for proxy/host settings.
$GLOBALS['FD_CONFIG'] = ['site' => ['base_url' => '']];
$_SERVER['HTTP_HOST'] = 'registry.test';
$_SERVER['HTTPS'] = 'on';
foreach (['', '/registry', '/sites/registry'] as $mount) {
    foreach ($locales as $lang) {
        $prefix = $lang === 'en' ? '' : $lang . '/';
        lang_switch($lang);
        foreach (['index.php','domains.php','account/login.php','account/manage.php','account/redeem.php'] as $page) {
            $relative = $prefix . $page;
            $_SERVER['SCRIPT_NAME'] = $mount . '/' . $relative;
            $_SERVER['SCRIPT_FILENAME'] = FD_ROOT . '/' . $relative;
            $_GET = ['q' => 'a & 字', 'token' => 'fixture-no-forward', 'id' => '23', 'slug' => 'one-post'];
            check_i18n(detected_base_url() === 'https://registry.test' . $mount, "Detect $mount/$relative");
            check_i18n(lang_request_page() === $page, "Strip wrapper $mount/$relative");
            [$target, $filters] = lang_destination();
            check_i18n($target === $page && !isset($filters['token']), "Safe destination $relative");
            $chooser = lang_chooser_url();
            check_i18n(strpos($chooser, 'fixture-no-forward') === false, "Private query in chooser $relative");
            foreach ($locales as $other) {
                $href = lang_destination_url($other, $target, $filters);
                $expected = 'https://registry.test' . $mount . '/' . ($other === 'en' ? '' : $other . '/') . $page;
                $path = explode('?', $href, 2)[0];
                check_i18n($expected === $path, "Missing or misrouted $relative => $other: $href");
            }
        }
    }
}

$_SERVER['SCRIPT_NAME'] = '/registry/ja/language.php';
$_SERVER['SCRIPT_FILENAME'] = FD_ROOT . '/ja/language.php';
lang_switch('ja');
$_GET = ['from'=>'domains.php','q'=>'<"&>','page'=>'2','zone'=>['bad'],'next'=>'https://elsewhere.invalid'];
[$page, $filters] = lang_destination();
check_i18n($page === 'domains.php' && $filters === ['q'=>'<"&>', 'page'=>'2'], 'Chooser keeps only display filters');
$picker = lang_switcher_html();
check_i18n(strpos($picker, 'q=%3C%22%26%3E&amp;page=2') !== false, 'URL encoding and HTML escaping');
check_i18n(strpos($picker, 'elsewhere') === false && strpos($picker, 'bad') === false, 'Chooser rejects unrelated values');
foreach (['/account/manage.php','no-such.php','../inc/config.php','account/logout.php', ['not a string']] as $bad) {
    $_GET = ['from'=>$bad, 'suffix'=>'never-forward','token'=>'private-token'];
    check_i18n(lang_destination() === ['index.php', []], 'Invalid return target');
}

// Faceted public views must remain the same, but form actions and member secrets never travel.
foreach ([
    'index.php' => ['suffix'=>'example.invalid'],
    'market.php' => ['q'=>'demo', 'suffix'=>'example.invalid', 'max'=>'25', 'page'=>'2'],
    'partners.php' => ['q'=>'lab', 'scope'=>'all'],
    'prs.php' => ['number'=>'7', 'state'=>'open', 'q'=>'docs', 'page'=>'2'],
    'account/messages.php' => ['tab'=>'unread', 'page'=>'2'],
    'account/shared.php' => ['look'=>'7', 'received_page'=>'2', 'granted_page'=>'4'],
    'account/market.php' => ['id'=>'7', 'page'=>'3', 'enquiries'=>'2'],
] as $readingPage => $expected) {
    $_SERVER['SCRIPT_NAME'] = '/registry/ja/' . $readingPage;
    $_SERVER['SCRIPT_FILENAME'] = FD_ROOT . '/ja/' . $readingPage;
    $_GET = $expected + ['open'=>'9', 'token'=>'never-forward', 'action'=>'ignore'];
    [$actualPage, $actualFilters] = lang_destination();
    check_i18n($actualPage === $readingPage && $actualFilters == $expected, "Cross-language controls: $readingPage");
}

$_SERVER['SCRIPT_NAME'] = '/registry/ja/account/verify.php';
$_SERVER['SCRIPT_FILENAME'] = FD_ROOT . '/ja/account/verify.php';
$_GET = ['token'=>'private-token'];
check_i18n(lang_destination() === ['account/index.php', []], 'Verification URL never copied');
check_i18n(strpos(lang_line_html(), 'private-token') === false, 'Footer contains no credential');
check_i18n(lang_destination_url('unknown','index.php') === '', 'Do not link an unsupported locale');
check_i18n(lang_destination_url('en','../inc/config.php') === '', 'Only allow known reading pages');
$_SERVER['SCRIPT_NAME'] = '/registry-extra/ja/domains.php';
$GLOBALS['FD_CONFIG']['site']['base_url'] = 'https://registry.test/registry';
check_i18n(lang_request_page() !== 'domains.php', 'Strip whole mount segments only');

// A sub-name is stored in VARCHAR(63) columns, so validation must refuse a
// multi-label name longer than that instead of letting it reach the provider.
check_i18n(valid_sub_label('_sip._tcp'), 'Multi-label sub-name within the stored width');
check_i18n(valid_sub_label(str_repeat('a', 63)), 'Single 63-character label');
check_i18n(!valid_sub_label(str_repeat('a', 63) . '.x'), 'Sub-name longer than the stored width');
check_i18n(!valid_sub_label(str_repeat('a', 40) . '.' . str_repeat('b', 40)), 'Two long labels over the stored width');

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo count($locales) . ' catalogues × ' . count($english) . ' effective keys; ' . count(ui_table())
    . " UI rows; $wrappers wrappers; $checks catalogue, formatting and route checks passed.\n";
