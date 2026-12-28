<?php
declare(strict_types=1);

/** CLI-only; pure seller form boundaries. No site configuration, DB, mail or provider calls. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('FD_INC', dirname(__DIR__, 2) . '/inc');
require FD_INC . '/functions.php';
require FD_INC . '/market.php';
$tests = 0;
$expect = static function ($actual, $wanted, string $why) use (&$tests): void {
    if ($actual !== $wanted) { throw new RuntimeException($why); }
    $tests++;
};
foreach ([['0','0.00'],['00.01','0.01'],['12.3','12.30'],['99999999.99','99999999.99'],
    ['100000000',null],['-2',null],['5.317',null],['unknown',null],[[],null]] as [$value, $expected]) {
    $expect(market_decimal($value), $expected, 'A seller price must fit DECIMAL(10,2) without rounding');
}
foreach ([['2024-02-29','2024-02-29'],['2025-02-29',null],['2034-04-31',null],['2026-12-25','2026-12-25'],
    ['0000-00-00',null],['invalid',null],[[],null]] as [$value,$expected]) {
    $expect(market_date($value), $expected, 'Only calendar dates should be saved');
}
$expect(market_form_problem(['price'=>'0']), '', 'Zero price is valid');
$expect(market_form_problem(['price'=>'']), 'member.market_price', 'An asking price is required');
$expect(market_form_problem(['price'=>'13.5','transfer_price'=>'']), '', 'Transfer fee is optional');
$expect(market_form_problem(['price'=>'13.5','transfer_price'=>'100000000']), 'member.market_price', 'Optional fee cannot exceed storage');
$expect(market_form_problem(['price'=>'13.5','registered_on'=>'2034-04-31']), 'member.market_date', 'Invalid date must not clear a saved field');
echo "OK: $tests marketplace input checks.\n";
