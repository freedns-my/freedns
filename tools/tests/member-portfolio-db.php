<?php
declare(strict_types=1);

/**
 * Supply an empty schema.sql MariaDB via the same FD_TEST_* variables as registry-data-paths.php.
 * No installation config, HTTP client, sessions, mail or provider code is loaded.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$name = (string)getenv('FD_TEST_DB');
if (!preg_match('/^fd_(test|astra)_[a-z0-9_]+$/D', $name) || getenv('FD_TEST_HOST') !== '127.0.0.1' || !((int)getenv('FD_TEST_PORT'))) {
    fwrite(STDERR, "An isolated local fd_test_* database initialized with schema.sql is required.\n");
    exit(2);
}
define('FD_INC', dirname(__DIR__, 2) . '/inc');
$GLOBALS['FD_CONFIG'] = ['db' => ['host' => '127.0.0.1', 'port' => (int)getenv('FD_TEST_PORT'), 'name' => $name,
    'user' => (string)getenv('FD_TEST_DB_USER'), 'pass' => (string)getenv('FD_TEST_DB_PASS')]];
$GLOBALS['FD_FORCE_LANG'] = 'en';
foreach (['functions','db','member-workspace'] as $file) { require FD_INC . '/' . $file . '.php'; }
if ((int)db_value('SELECT COUNT(*) FROM domains') !== 0) { throw new RuntimeException('Only run against an empty disposable domain fixture.'); }
$insert = 'INSERT INTO domains(name,label,zone,status,request_code,registrant_name,registrant_email,created_at,updated_at) VALUES ';
$row = "(?,?,'example.test','active',?,'Test',?,NOW(),NOW())";
for ($batch = 0; $batch < 32; ++$batch) {
    $args = [];
    for ($i = 0; $i < 32; ++$i) {
        $id = 'context-' . ($batch * 32 + $i);
        array_push($args, $id . '.example.test', $id, $id, 'other' . $i . '@example.test');
    }
    db_query($insert . implode(',', array_fill(0,32,$row)), $args);
}
foreach (['directory'=>'Ana@example.test','lab'=>'ANA@EXAMPLE.TEST','unrelated'=>'Ána@example.test'] as $id => $holder) {
    db_query($insert . $row, [$id . '.example.test', $id, $id, $holder]);
    db_query("INSERT INTO records(domain_id,sub,type,value,ttl,position,created_at,updated_at) VALUES (?,'','A','192.0.2.18',300,1,NOW(),NOW())",
        [(int)db()->lastInsertId()]);
}
db_query('ANALYZE TABLE domains')->fetchAll();
$steps = static fn(): int => (int)db_one("SHOW SESSION STATUS LIKE 'Handler_read_next'")['Value']
    + (int)db_one("SHOW SESSION STATUS LIKE 'Handler_read_rnd_next'")['Value'];
$user = ['email' => 'ana@example.test'];
foreach (['stock','binary'] as $collation) {
    if ($collation === 'binary') {
        db_query('ALTER TABLE domains MODIFY registrant_email VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
    }
    $start = $steps();
    $list = member_portfolio($user, member_portfolio_filter([]));
    $reads = $steps() - $start;
    if ($list['total'] !== 2 || $list['records'] !== 2 || array_column($list['rows'],'name') !== ['directory.example.test','lab.example.test']) {
        throw new RuntimeException('Holder identity disagrees with details in ' . $collation . ' collation');
    }
    if ($collation === 'stock' && $reads > 200) { throw new RuntimeException('Small portfolio unexpectedly scanned ' . $reads . ' rows'); }
    $events = member_dashboard_activity($user);
    if (count($events) !== 2 || str_contains(json_encode($events,JSON_THROW_ON_ERROR),'unrelated.example.test')) {
        throw new RuntimeException('Activity must use the same holder identity as the portfolio');
    }
    printf("%s: selected exactly two names and their records; %d database scan/index steps among 1,027 names.\n", $collation, $reads);
}
