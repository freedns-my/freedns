<?php
declare(strict_types=1);

/** Run with php tools/tests/portfolio.php. No config, DB, account or network access. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('FD_INC', dirname(__DIR__, 2) . '/inc');
require FD_INC . '/functions.php';
require FD_INC . '/renewal.php';
require FD_INC . '/member-workspace.php';

$GLOBALS['FD_CONFIG'] = ['site' => ['base_url' => 'http://registry.test/subpath']];
$_SERVER['HTTP_HOST'] = 'registry.test';
date_default_timezone_set('UTC');
$assert = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
};
$assert(account_avatar_initial('member') === 'M' && account_avatar_initial('花园') === '花'
    && account_avatar_initial('') === '' && account_avatar_initial("\xFF") === '?', 'avatar initials without a byte-sliced Unicode label');
$assert(member_portfolio_filter([]) === ['q' => '', 'status' => '', 'page' => 1], 'default filter');
$assert(member_portfolio_filter(['q' => [], 'status' => ['active'], 'page' => -4]) === ['q' => '', 'status' => '', 'page' => 1], 'malformed filter');
$assert(member_portfolio_filter(['q' => str_repeat('x', 250), 'status' => 'unknown', 'page' => 700]) === ['q' => str_repeat('x',190), 'status' => '', 'page' => 700], 'filter bounds');
$GLOBALS['FD_FORCE_LANG'] = 'ja';
$state = member_portfolio_filter(['q' => '  alpha%&猫_  ', 'status' => 'active', 'page' => 4]);
$assert(member_portfolio_link($state) === 'http://registry.test/subpath/ja/account/domains.php?q=alpha%25%26%E7%8C%AB_&status=active&page=4', 'literal filter encoded in localized return path');
$assert(!str_contains(member_portfolio_link($state, 1), 'page='), 'first page does not retain higher page');
$assert(member_status_class('bogus') === 'vc-pill-muted', 'unknown status is neutral');
// Tickets belong to one holder, one concrete generation, one complete set (including TTL/proxy), once.
$domain = ['id'=>2,'name'=>'test.example.invalid','request_code'=>'fixture-a','registrant_email'=>'holder@example.invalid','status'=>'active'];
$rows = [['id'=>1,'sub'=>'','type'=>'A','value'=>'192.0.2.1','ttl'=>300,'proxied'=>0]];
$revision = member_record_revision($domain,$rows,null);
$assert($revision !== member_record_revision(array_replace($domain,['request_code'=>'fixture-b']),$rows,null), 're-registrations cannot reuse an edit');
$assert($revision !== member_record_revision($domain,[array_replace($rows[0],['ttl'=>320])],null), 'TTL counts in revisions');
$assert($revision !== member_record_revision($domain,[array_replace($rows[0],['proxied'=>1])],null), 'proxy state counts in revisions');
$assert($revision !== member_record_revision($domain,$rows,['id'=>3,'snapshot'=>'[]']), 'pending review change counts in revisions');
$_SESSION = [];
$one = member_edit_intent(9,2,$revision); $two = member_edit_intent(9,2,$revision);
$assert(!member_take_edit_intent($one,8,2,$revision), 'another owner may not use a form');
$assert(member_take_edit_intent($two,9,2,$revision) && !member_take_edit_intent($two,9,2,$revision), 'one-shot per tab');
$three = member_edit_intent(9,2,$revision);
$assert(!member_take_edit_intent($three,9,2,'obsolete'), 'a stale form cannot submit');
for ($i=0;$i<55;$i++) { member_edit_intent(9,2,$revision); }
$assert(count($_SESSION['fd_record_forms'])===40, 'idle and parallel tabs do not grow sessions without bound');
foreach (['en','zh','zh-hant','ja','ko','ms'] as $lang) {
    $GLOBALS['FD_FORCE_LANG'] = $lang;
    $catalogue = lang_catalogue_for($lang);
    $assert(member_expiry_text([]) === $catalogue['member.permanent'], 'permanent ' . $lang);
    $assert(member_expiry_text(['expires_at' => 'not a date']) === $catalogue['member.unknown_expiry'], 'unknown expiry ' . $lang);
    $assert(member_expiry_text(['expires_at' => '2000-01-02 01:02:03']) === sprintf($catalogue['member.expired_on'], '2000-01-02'), 'past expiry ' . $lang);
    $assert(member_expiry_text(['expires_at' => '2095-03-04 01:02:03']) === sprintf($catalogue['member.expires_on'], '2095-03-04'), 'future expiry ' . $lang);
    $baseline = array_filter(lang_catalogue_for('en'), static fn($k) => str_starts_with($k, 'member.'), ARRAY_FILTER_USE_KEY);
    $translated = array_filter($catalogue, static fn($k) => str_starts_with($k, 'member.'), ARRAY_FILTER_USE_KEY);
    $assert(count($translated) === count($baseline), 'member catalogue size ' . $lang);
    foreach ($baseline as $key => $english) {
        $assert(isset($translated[$key]) && $translated[$key] !== '', 'missing ' . $key . ' in ' . $lang);
        preg_match_all('/%(?:[0-9]+\$)?[ds]/', $english, $enArgs);
        preg_match_all('/%(?:[0-9]+\$)?[ds]/', $translated[$key], $args);
        $assert($args[0] === $enArgs[0], 'incorrect placeholders for ' . $key . ' in ' . $lang);
    }
}
echo "OK: localized portfolio filters, expiry and six catalogues\n";
