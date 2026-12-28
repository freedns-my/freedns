<?php
declare(strict_types=1);

// Offline renderer tests. No database access, external requests, real users or provider credentials.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('FD_ROOT', dirname(__DIR__, 2));
define('FD_INC', FD_ROOT . '/inc');
require FD_INC . '/functions.php';
require FD_INC . '/publish.php';
require FD_INC . '/theme.php';
require FD_INC . '/zerexa.php';
require FD_INC . '/views.php';
require FD_INC . '/views-vc.php';

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

function current_user(): ?array
{
    return $GLOBALS['fixture_holder'] ? ['id' => 1] : null;
}

function db_all(string $query): array
{
    check(str_contains($query, "WHERE status = 'active' GROUP BY zone"), 'Only the active-zone summary should be read');
    $GLOBALS['count_queries']++;
    return [['zone' => 'atlas.example', 'n' => 13], ['zone' => 'another.example', 'n' => 7]];
}

function nodes(string $fragment): DOMXPath
{
    $doc = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    try {
        $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'
            . $fragment . '</body></html>', LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($old);
    }
    return new DOMXPath($doc);
}

$_SERVER['HTTP_HOST'] = 'registry.example';
$GLOBALS['FD_CONFIG'] = ['site' => ['base_url' => 'https://registry.example/prefix']];
$GLOBALS['FD_SETTINGS'] = ['site_title' => 'FreeDNS'];
$GLOBALS['fixture_holder'] = false;
$GLOBALS['count_queries'] = 0;
$zone = ['title' => 'Example', 'description' => '', 'provider' => '', 'is_open' => 1, 'allow_ns' => 1,
    'max_domains_per_email' => 0];
$GLOBALS['FD_ZONES'] = [
    ['name' => 'atlas.example'] + $zone,
    ['name' => 'partner.example', 'provider' => 'dnshe'] + $zone,
    ['name' => 'closed.example', 'is_open' => 0] + $zone,
    ['name' => 'vc.ci'] + $zone,
];
$full = theme_files_for_page('vc');
$lookup = theme_files_for_page('vc', '/whois.php');
$home = theme_files_for_page('vc', '/');
check(!in_array('assets/registry-public.css', $full, true), 'No public workbench CSS on account or auth pages');
check(in_array('assets/theme-vc-preview.css', $full, true) && in_array('assets/theme-vc-app.css', $full, true),
    'Console styling stays available in signed-in and Preview shells');
check(array_slice($lookup, -1) === ['assets/registry-public.css'] && !in_array('assets/theme-vc-preview.css', $lookup, true)
    && !in_array('assets/theme-vc-app.css', $lookup, true), 'Lookup ships only its own components');
check(in_array('assets/partner-ratings.css', $home, true) && !in_array('assets/partner-ratings.css', $lookup, true),
    'Rating cards keep their styling on the homepage, not on unrelated lookup forms');
check(theme_files_for_page('vc', '/extension.php') === array_merge($full, ['assets/registry-public.css']),
    'Unknown public extension templates retain their original full stack');
check(theme_files_for_page('classic', '/') === theme_files_for_page('classic'), 'Classic stack unchanged');
check(array_sum(registry_active_counts()) === 20, 'Total includes active names from all zones');

foreach (array_keys(fd_languages()) as $locale) {
    lang_switch($locale);
    $x = nodes(vcs_hero('FreeDNS', 20, $GLOBALS['FD_ZONES']));
    check($x->evaluate('count(//h1)') === 1.0, 'One hero heading: ' . $locale);
    check($x->evaluate('string(//form/@action)') === url('account/new-domain.php'), 'Localized no-script GET action');
    check($x->evaluate('count(//select/optgroup/option)') === 1.0, 'Only open, locally available and visible suffixes are offered to guests');
    check($x->evaluate('count(//select/optgroup/option[@value="closed.example"])') === 0.0, 'Closed suffix omitted');
    check($x->evaluate('count(//label[@for="vcs-name"]|//label[@for="vcs-zone"])') === 2.0, 'Both controls labelled');
    $tools = nodes(vcs_features());
    check($tools->evaluate('count(//article/a)') === 3.0, 'All three public tools are navigable');
    check($tools->evaluate('string(//article[last()]/a/@href)') === url('whois.php'), 'Localized WHOIS tool');
    $steps = nodes(vcs_steps());
    check($steps->evaluate('count(//ol/li)') === 3.0 && $steps->evaluate('string(//ol/li[1]/h3)') === t('public.step_signin'),
        'Getting started is an ordered, translated list');
    $cta = nodes(vcs_cta());
    check($cta->evaluate('string(//a/@href)') === url('account/register.php'), 'New visitors see account registration');
    $payload = json_decode($x->evaluate('string(//script[@id="vcs-check-data"])'), true, 512, JSON_THROW_ON_ERROR);
    check($payload['lang'] === $locale && $payload['i18n']['checking'] === t('public.checking'), 'Finder locale');
    check($x->evaluate('string(//dt[1])') === t('index.active_names'), 'Localized statistics');
}
$GLOBALS['FD_SETTINGS']['user_registration_open'] = '0';
check(nodes(vcs_cta())->evaluate('string(//a/@href)') === url('account/login.php'), 'Closed registration offers sign-in');
$GLOBALS['fixture_holder'] = true;
$holderOptions = nodes(vcs_hero('FreeDNS', 20, $GLOBALS['FD_ZONES']));
check($holderOptions->evaluate('count(//option[@value="partner.example"])') === 1.0
    && $holderOptions->evaluate('count(//option[@value="vc.ci"])') === 0.0,
    'Signed-in holders see supported partner suffixes; offsite registration still uses the directory');
check(nodes(vcs_cta())->evaluate('string(//a/@href)') === url('account/index.php'), 'Existing holders get the console');
$GLOBALS['fixture_holder'] = false;
lang_switch('en');
$x = nodes(vcs_hero('FreeDNS', null, []));
check($x->evaluate('count(//form)') === 0.0, 'No submit action when no suffix is open');
check($x->evaluate('string(//dd[1])') === '—', 'Unknown count never shown as zero');

$_GET = [];
$x = nodes(vc_directory());
check($x->evaluate('count(//article[@data-suffix])') === 3.0, 'Anonymous directory excludes hidden providers');
check($x->evaluate('count(//article[@data-suffix="vc.ci"]/a[contains(@href,"yunamo.com")])') === 1.0, 'External exception');
check($x->evaluate('count(//article[@data-suffix="closed.example"]/a)') === 0.0, 'Closed cards have no register link');
$_GET = ['suffix' => 'ATLAS'];
$x = nodes(vc_directory());
check($x->evaluate('count(//article)') === 1.0 && $x->evaluate('string(//article/@data-suffix)') === 'atlas.example',
    'Search matches visible names, case-insensitively');
$_GET = ['suffix' => 'partner'];
check(nodes(vc_directory())->evaluate('count(//article)') === 0.0, 'A filter cannot reveal a hidden partner');
$GLOBALS['fixture_holder'] = true;
check(nodes(vc_directory())->evaluate('count(//article)') === 1.0, 'Signed-in directory follows its visibility policy');
$_GET = ['q' => ['nested'], 'suffix' => str_repeat('界', 100)];
check(registry_query_text('q', 10) === '' && registry_query_text('suffix', 80) === str_repeat('界', 80), 'Bounded text input');
check(registry_text_contains('Überblick', 'ÜBEr') && registry_text_contains('有点心意', '心意'), 'Unicode text search');
check(!registry_text_contains('Example only', '.*'), 'User text is not a regular expression');
check($GLOBALS['count_queries'] === 1, 'Home total and every rendered card share one grouped read');
$_GET = ['suffix' => 'lab', 'theme' => 'dark'];
$_SERVER['SCRIPT_NAME'] = '/prefix/zh/index.php';
check(theme_switch_url('auto') === '/prefix/zh/index.php?suffix=lab&theme=auto',
    'Following the system explicitly clears the theme and keeps the local filtered route');
echo "Public registry renderer contracts passed in six locales.\n";
