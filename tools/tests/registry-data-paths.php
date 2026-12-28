<?php
declare(strict_types=1);

/**
 * CLI integration checks for the registry read/write path. Requires PHP + PDO
 * MySQL and an EMPTY, disposable local database already initialized with schema.sql.
 * No installation config, provider credentials or HTTP/DNS transport is loaded.
 *
 * FD_TEST_DB=fd_test_registry FD_TEST_HOST=127.0.0.1 FD_TEST_PORT=3306 \
 * FD_TEST_DB_USER=test FD_TEST_DB_PASS=... php tools/tests/registry-data-paths.php
 * FD_TEST_PHP optionally selects the php executable used for concurrent workers.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$dbName = (string)getenv('FD_TEST_DB');
if (!preg_match('/^fd_(test|astra)_[a-z0-9_]+$/D', $dbName)
    || getenv('FD_TEST_HOST') !== '127.0.0.1' || !(int)getenv('FD_TEST_PORT')) {
    fwrite(STDERR, "Set FD_TEST_* to a disposable local fd_test_* database initialized with schema.sql.\n");
    exit(2);
}
define('FD_INC', dirname(__DIR__, 2) . '/inc');
$GLOBALS['FD_CONFIG'] = ['db' => ['host' => '127.0.0.1', 'port' => (int)getenv('FD_TEST_PORT'),
    'name' => $dbName, 'user' => (string)getenv('FD_TEST_DB_USER'), 'pass' => (string)getenv('FD_TEST_DB_PASS')]];
foreach (['functions', 'db', 'auth', 'users', 'merchant', 'ns', 'market-transfer', 'transfer', 'ddns', 'record-edit', 'cloudflare', 'renewal', 'instant', 'api'] as $lib) {
    require FD_INC . '/' . $lib . '.php';
}
$_SERVER['REMOTE_ADDR'] = '192.0.2.123';
$GLOBALS['FD_ADMIN'] = null; // CLI, no PHP session or real administrator.

// All fixture holders opt out of transfer notices; send_mail() is intentionally not loaded.
function mail_pref_allows(string $email, string $stream): bool
{
    return false;
}

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

/** A provider double: exactly one fake adapter call is recorded per attempted external write. */
function publish_records_of(array $records): array
{
    return cf_records_of($records);
}

function publish_sync_domain(int $id, string $name, string $zone, array $rows, bool $proxied): array
{
    check(!db()->inTransaction(), 'network call inside database transaction');
    db_query('INSERT INTO fd_test_provider_calls (domain_id) VALUES (?)', [$id]);
    switch ($GLOBALS['fake_reply'] ?? 'ok') {
        case 'slow':
            // This simulates the provider taking a moment to acknowledge the write.
            usleep(300000);
            break;
        case 'refused':
            return ['ok' => false, 'error' => 'API token not configured', 'rows' => []];
        case 'no-ack':
            return ['ok'=>false, 'uncertain'=>true, 'error'=>'Could not read provider acknowledgement', 'created'=>0];
        case 'conflict':
            return ['ok' => false, 'error' => 'the name is already registered', 'rows' => []];
        case 'partial':
            return ['ok' => false, 'error' => 'creating second record failed', 'created' => 1, 'rows' => []];
        case 'throw':
            throw new RuntimeException('fixture: response was lost');
        case 'change-state':
            db_query("UPDATE domains SET status = 'suspended' WHERE id = ?", [$id]);
            break;
        case 'new-proposal':
            db_query("INSERT INTO change_requests (domain_id,status,snapshot,submitted_at) VALUES (?,'pending',?,NOW())
                ON DUPLICATE KEY UPDATE snapshot = VALUES(snapshot)", [$id, 'revised-proposal']);
            break;
        case 'update-record':
            $rows[0]['value'] = '192.0.2.222';
            replace_records($id, $rows);
            break;
    }
    return ['ok' => true, 'rows' => [['sub' => '', 'type' => 'A', 'value' => '192.0.2.1',
        'remote_id' => 'test-' . $id, 'fqdn' => $name, 'proxied' => 0]]];
}

function publish_store_mapping(int $id, array $rows): void
{
    cf_store_mapping($id, $rows);
    if (($GLOBALS['fake_reply'] ?? '') === 'mapping-failure') {
        throw new RuntimeException('fixture: could not finish mapping');
    }
}

function seedUser(string $name): array
{
    $email = $name . '@example.test';
    db_query("INSERT INTO users (username,username_lower,email,email_lower,password_hash,status,is_merchant,created_at)
        VALUES (?,?,?,?,?,'active',1,NOW())", [$name, $name, $email, $email, 'test/no-login']);
    return db_one('SELECT * FROM users WHERE id = ?', [(int)db()->lastInsertId()]);
}

function seedDomain(string $label, array $user, string $status = 'active'): array
{
    $code = generate_request_code();
    db_query('INSERT INTO domains (name,label,zone,status,request_code,registrant_name,registrant_email,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,NOW(),NOW())',
        [$label . '.example.test', $label, 'example.test', $status, $code, $user['username'], $user['email']]);
    return domain_by_id((int)db()->lastInsertId());
}

function recordSet(string $group, int $count): array
{
    $out = [];
    for ($i = 0; $i < $count; ++$i) {
        $out[] = ['sub' => sprintf('%s%03d', $group, $i), 'type' => 'A', 'value' => '192.0.2.' . ($i + 1),
            'ttl' => $i === 0 ? 1 : 600, 'proxied' => (int)($i === 0)];
    }
    return $out;
}

function counter(string $status): int
{
    $queries = ['Com_select' => "SHOW SESSION STATUS LIKE 'Com_select'", 'Com_insert' => "SHOW SESSION STATUS LIKE 'Com_insert'",
        'Handler_read_next' => "SHOW SESSION STATUS LIKE 'Handler_read_next'",
        'Handler_read_rnd_next' => "SHOW SESSION STATUS LIKE 'Handler_read_rnd_next'"];
    return (int)db_one($queries[$status])['Value'];
}

function calls(int $id): int
{
    return (int)db_value('SELECT COUNT(*) FROM fd_test_provider_calls WHERE domain_id = ?', [$id]);
}

function launch(array $args): array
{
    $process = proc_open(array_merge([getenv('FD_TEST_PHP') ?: 'php', __FILE__], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'worker failed to start');
    fclose($pipes[0]);
    return [$process, $pipes[1], $pipes[2]];
}

function awaitWorker(array $worker)
{
    [$process, $stdout, $stderr] = $worker;
    $result = stream_get_contents($stdout);
    $errors = stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);
    check(proc_close($process) === 0, 'worker failed: ' . $errors);
    return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
}

if (($argv[1] ?? '') === 'worker-publish') {
    $GLOBALS['fake_reply'] = 'slow';
    echo json_encode(instant_publish((int)$argv[2], $argv[3]), JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === 'worker-replace') {
    replace_records((int)$argv[2], recordSet($argv[3], 40));
    echo 'true';
    exit;
}

check((int)db_value('SELECT COUNT(*) FROM domains') === 0
    && (int)db_value('SELECT COUNT(*) FROM users') === 0, 'refusing a nonempty database');
db_query('CREATE TABLE fd_test_provider_calls (domain_id INT NOT NULL) ENGINE=InnoDB');
$owner = seedUser('fixture-owner');

// Indexed VIRTUAL pending_domain is compatible with the domain_id delete
// cascade on both MySQL and MariaDB. Resolved history must not use a slot.
$first = (int)seedDomain('pending-slot-a', $owner)['id'];
$second = (int)seedDomain('pending-slot-b', $owner)['id'];
$insert = "INSERT INTO change_requests (domain_id,status,snapshot,submitted_at) VALUES(?,?, '[]', NOW())";
db_query($insert, [$first, 'pending']);
try {
    db_query($insert, [$first, 'pending']);
    throw new RuntimeException('second pending change was accepted');
} catch (PDOException $expected) {
    check((int)$expected->errorInfo[1] === 1062, 'expected unique pending index');
}
foreach ([[$first,'approved'], [$first,'approved'], [$second,'pending']] as $pair) {
    db_query($insert, $pair);
}
db_query("UPDATE change_requests SET status='rejected' WHERE domain_id=? AND status='pending'", [$first]);
db_query($insert, [$first, 'pending']);
db_query('DELETE FROM domains WHERE id=?', [$first]);
check(!(int)db_value('SELECT COUNT(*) FROM change_requests WHERE domain_id=?', [$first])
    && (int)db_value('SELECT COUNT(*) FROM change_requests WHERE pending_domain=?', [$second]) === 1,
    'pending uniqueness or scoped delete cascade was lost');
db_query('DELETE FROM domains WHERE id=?', [$second]);
echo "Pending-slot uniqueness, resolved history, release and scoped delete cascade passed.\n";
$other = seedUser('fixture-other');
for ($i = 0; $i < 64; ++$i) {
    $d = seedDomain(sprintf('d%02d', $i), $owner);
    replace_records((int)$d['id'], recordSet('r', $i % 4));
}
$stranger = seedDomain('other', $other);
users_table_ready();

// Compare against the former query path, using actual session counters rather than timing assertions.
$start = counter('Com_select');
$old = [];
foreach (user_domains($owner) as $row) {
    $old[$row['name']] = count(domain_records((int)$row['id']));
}
$before = counter('Com_select') - $start;
$start = counter('Com_select');
$list = api_domains_of($owner);
$after = counter('Com_select') - $start;
check(array_column($list, 'records', 'name') === $old && count($list) === 64, 'wrong counts/order, incl zero');
check($before === 65 && $after === 1, 'domain listing did not use one query');
check(api_domain_of_user($owner, strtoupper($d['name']))['id'] === $d['id'], 'owned mixed-case lookup');
check(api_domain_of_user($owner, $stranger['name']) === null && api_domain_of_user($owner, '') === null, 'unowned lookup');
check(api_domain_shape($d)['records'] === 3, 'single-row fallback count');
$plan = db_one('EXPLAIN SELECT * FROM domains WHERE name = ? AND LOWER(registrant_email) = ? LIMIT 1',
    [$d['name'], $owner['email']]);
check($plan['key'] === 'uniq_domain_name', 'single-name lookup missed unique index');
printf("List: %d -> %d SELECTs (64 domains, zero-to-three records); detail index: %s.\n", $before, $after, $plan['key']);

// Old schema and caller-owned rollback. Old schema did not have proxied/empty-since columns.
$id = (int)$d['id'];
$set = recordSet('s', 96);
$pdo = db();
$pdo->beginTransaction();
db_query('DELETE FROM records WHERE domain_id = ?', [$id]);
$start = counter('Com_insert');
foreach ($set as $i => $row) {
    db_query('INSERT INTO records (domain_id,sub,type,value,ttl,position,created_at,updated_at)
        VALUES (?,?,?,?,?,?,NOW(),NOW())', [$id, $row['sub'], $row['type'], $row['value'], $row['ttl'], $i + 1]);
}
$oldWrites = counter('Com_insert') - $start;
$pdo->rollBack();
$start = counter('Com_insert');
replace_records($id, $set);
$batchWrites = counter('Com_insert') - $start;
check($oldWrites === 96 && $batchWrites === 3, '96 records should take 3 INSERTs');
$saved = domain_records($id);
check(count($saved) === 96 && (int)$saved[0]['ttl'] === 1 && (int)$saved[95]['position'] === 96, 'record order/Auto TTL');
$bad = $set;
$bad[90] = $bad[0];
try {
    replace_records($id, $bad);
    throw new RuntimeException('late duplicate erroneously accepted');
} catch (PDOException $expected) {
    check((int)$expected->errorInfo[1] === 1062, 'unexpected failure');
}
check(domain_records($id) === $saved && !db()->inTransaction(), 'partial delete/insert survived');
db()->beginTransaction();
replace_records($id, []);
check(db()->inTransaction() && domain_records($id) === [], 'nested ownership lost');
db()->rollBack();
check(domain_records($id) === $saved, 'outer rollback did not restore exact original rows');
printf("Replace: %d -> %d INSERTs for %d records. Late batch failure restores original row IDs.\n", $oldWrites, $batchWrites, count($saved));

// The race requires two different database sessions (never fork a PHP process with a live PDO).
db()->beginTransaction();
db_one('SELECT id FROM domains WHERE id = ? FOR UPDATE', [$id]);
$writer1 = launch(['worker-replace', (string)$id, 'x']);
$writer2 = launch(['worker-replace', (string)$id, 'y']);
db()->commit();
check(awaitWorker($writer1) === true && awaitWorker($writer2) === true, 'concurrent replacement failed');
$final = domain_records($id);
check(count($final) === 40 && count(array_unique(array_map(static fn($r) => $r['sub'][0], $final))) === 1,
    'concurrent replacements mixed record sets');

// Two holders observed the same reusable row; only the first one still owns that observation.
$oldRow = seedDomain('reused', $owner, 'deleted');
$validated = ['name' => $oldRow['name'], 'zone' => $oldRow['zone'], 'label' => $oldRow['label'],
    'reuse' => $oldRow, 'records' => recordSet('a', 1)];
$first = instant_reserve($owner, $validated);
check($first['ok'] && $first['request_code'] !== $oldRow['request_code'], 'could not reclaim on base schema: ' . $first['error']);
$late = instant_reserve($other, $validated);
check(!$late['ok'] && domain_by_id((int)$oldRow['id'])['request_code'] === $first['request_code'], 'stale reservation replaced');
check(api_read_reservation($other, $first['domain_id'], $first['request_code']) === null, 'wrong account can read reservation');
$errors = [];
instant_validate_new(['zone' => $oldRow['zone'], 'label' => $oldRow['label']], $other, [$oldRow['zone'] => []], $errors,
    [['sub' => '', 'type' => 'A', 'value' => '192.0.2.12']]);
check($errors !== [] && strpos(implode(' ', $errors), $first['request_code']) === false, 'duplicate reveals holder code');
check(strlen(instant_lock_name('fd:new:' . str_repeat('a', 65) . '@example.test')) <= 64, 'long advisory key');

// Both retries start before acknowledgement; only one is allowed to contact the fake provider.
$pending = seedDomain('parallel', $owner, 'pending');
$pid = (int)$pending['id'];
$one = launch(['worker-publish', (string)$pid, $pending['request_code']]);
$two = launch(['worker-publish', (string)$pid, $pending['request_code']]);
check(awaitWorker($one)['ok'] && awaitWorker($two)['ok'], 'concurrent retries must converge');
check(domain_by_id($pid)['status'] === 'active' && calls($pid) === 1, 'duplicate provider submission');
check(!instant_publish($pid, $oldRow['request_code'])['ok'] && calls($pid) === 1, 'stale generation contacted provider');

foreach (['refused', 'conflict', 'no-ack', 'partial', 'mapping-failure', 'throw', 'change-state', 'update-record'] as $i => $mode) {
    $pending = seedDomain('case' . $i, $owner, 'pending');
    $pid = (int)$pending['id'];
    replace_records($pid, recordSet('p', 1));
    $GLOBALS['fake_reply'] = $mode;
    $out = instant_publish($pid, $pending['request_code']);
    $current = domain_by_id($pid);
    check(!$out['ok'] && calls($pid) === 1, 'unexpected success: ' . $mode);
    if ($mode === 'conflict') {
        check($out['kind'] === 'conflict' && $current === null, 'unpublished local reservation was not discarded');
    } elseif ($mode === 'refused') {
        check($out['kind'] === 'temporary' && !instant_needs_reconciliation($current), 'known refusal is not retryable');
        $GLOBALS['fake_reply'] = 'ok';
        check(instant_publish($pid, $pending['request_code'])['ok'] && calls($pid) === 2, 'configuration repair retry');
    } elseif ($mode === 'change-state') {
        check($out['kind'] === 'reconcile' && $current['status'] === 'suspended', 'state change overwritten');
    } else {
        check($out['kind'] === 'reconcile' && instant_needs_reconciliation($current), 'uncertain outcome lost: ' . $mode);
        check(!instant_publish($pid, $pending['request_code'])['ok'] && calls($pid) === 1, 'ambiguous change repeated');
        check(!(int)db_value('SELECT COUNT(*) FROM dns_records WHERE domain_id = ?', [$pid]), 'partial mapping committed');
    }
}
echo "Concurrent, stale, partial, mapping-failure and operator-review cases passed (fake provider only).\n";

// Exercise the optional columns in a second schema configuration, after the old one.
$ordinary = seedUser('fixture-regular');
db_query('UPDATE users SET is_merchant = 0 WHERE id = ?', [$ordinary['id']]);
$ordinary['is_merchant'] = 0;
$ordinary['policy_permanent'] = 0;
$new = ['name' => 'renewable.example.test', 'label' => 'renewable', 'zone' => 'example.test', 'reuse' => null,
    'records' => [['sub' => '', 'type' => 'A', 'value' => '192.0.2.8']]];
if (!renewal_columns_ready()) {
    $refused = instant_reserve($ordinary, $new);
    check(!$refused['ok'] && !db_value('SELECT 1 FROM domains WHERE name = ?', [$new['name']], 0),
        'missing expiry storage must not grant a permanent name');
}
$columns = ['domains' => ['records_empty_since' => 'DATETIME NULL', 'expires_at' => 'DATETIME NULL',
    'renewed_at' => 'DATETIME NULL', 'renew_count' => 'INT NOT NULL DEFAULT 0',
    'renewal_notices' => "VARCHAR(64) NOT NULL DEFAULT ''", 'ddns_token' => 'VARCHAR(64) NULL',
    'ddns_updated_at' => 'DATETIME NULL'], 'records' => ['proxied' => 'TINYINT NOT NULL DEFAULT 0']];
foreach ($columns as $table => $definitions) {
    foreach ($definitions as $column => $definition) {
        if (db_one("SHOW COLUMNS FROM $table LIKE '$column'") === null) {
            db_query("ALTER TABLE $table ADD COLUMN $column $definition");
        }
    }
}
unset($GLOBALS['FD_REC_PROXIED'], $GLOBALS['FD_REC_EMPTY_COL'], $GLOBALS['FD_RENEWAL_COLS']);
$registered = instant_reserve($ordinary, $new);
check($registered['ok'] && domain_by_id($registered['domain_id'])['expires_at'] !== null,
    'renewable registration did not get an expiry');
$reservation = seedDomain('clean-reuse', $owner, 'deleted');
db_query("UPDATE domains SET delegated=1, nameservers='ns.example.test', glue='192.0.2.1', ddns_token='fixture',
    ddns_updated_at=NOW(), ref_code='old-ref', provider_email='prior@example.test' WHERE id=?", [$reservation['id']]);
$reuse = instant_reserve($other, ['name' => $reservation['name'], 'zone' => $reservation['zone'],
    'label' => $reservation['label'], 'reuse' => $reservation, 'records' => recordSet('f', 1)]);
check($reuse['ok'], 'could not reuse migrated domain');
$row = domain_by_id($reuse['domain_id']);
foreach (['ddns_token', 'ddns_updated_at', 'nameservers', 'glue', 'ref_code', 'provider_email'] as $field) {
    check($row[$field] === null, "old $field survived reassignment");
}
check(!(int)$row['delegated'] && (int)domain_records($reuse['domain_id'])[0]['proxied'] === 1, 'delegation/proxy');
replace_records($reuse['domain_id'], []);
$emptySince = domain_by_id($reuse['domain_id'])['records_empty_since'];
check($emptySince !== null, 'no empty-since marker');
db()->beginTransaction();
replace_records($reuse['domain_id'], recordSet('z', 1));
check(domain_by_id($reuse['domain_id'])['records_empty_since'] === null, 'nonempty marker not cleared');
db()->rollBack();
check(domain_by_id($reuse['domain_id'])['records_empty_since'] === $emptySince && domain_records($reuse['domain_id']) === [],
    'rolled-back nonempty write changed marker');
echo "Base + extended schema: expiry policy, recycling cleanup, proxy/TTL, empty marker and rollback passed.\n";

// Record editing: don't expose unconfirmed changes or restore an older snapshot over a concurrent write.
$GLOBALS['FD_SETTINGS']['ddns_zones'] = 'example.test';
$apiZone = seedDomain('edit', $owner);
$id = (int)$apiZone['id'];
db_query("UPDATE domains SET ddns_token='fixture-ddns' WHERE id = ?", [$id]);
$apiZone = domain_by_id($id);
$rr = static fn(string $value): array => [['sub' => '', 'type' => 'A', 'value' => $value, 'ttl' => 600]];
replace_records($id, $rr('192.0.2.11'));
$original = domain_records($id);
$GLOBALS['fake_reply'] = 'refused';
foreach (['192.0.2.21', '192.0.2.21'] as $ip) {
    $res = ddns_apply($apiZone, $ip, '');
    check($res['status'] === '911' && domain_records($id) === $original, 'DDNS refused retry returned success or changed data');
}
check(calls($id) === 2 && domain_by_id($id)['ddns_updated_at'] === null, 'DDNS failure advanced throttle');
$beforeCalls = calls($id);
$stale = $apiZone;
$stale['request_code'] = 'earlier-generation';
check(api_save_records($stale, $rr('1.1.1.1'), $original)['error'] === 'changed' && calls($id) === $beforeCalls,
    'record edit for stale reservation reached provider');
$staleSet = $original;
$staleSet[0]['id'] += 1;
check(api_save_records($apiZone, $rr('1.1.1.1'), $staleSet)['error'] === 'changed' && calls($id) === $beforeCalls,
    'stale record position reached provider');
foreach (['partial', 'throw', 'no-ack', 'mapping-failure'] as $mode) {
    $GLOBALS['fake_reply'] = $mode;
    $r = api_save_records($apiZone, $rr('8.8.8.8'), $original);
    check($r['error'] === 'publish_uncertain' && domain_records($id) === $original, 'incorrect local commit: ' . $mode);
    check(!(int)db_value('SELECT COUNT(*) FROM dns_records WHERE domain_id = ?', [$id]), 'partial API mapping committed');
}
$GLOBALS['fake_reply'] = 'update-record';
$result = api_save_records($apiZone, $rr('8.8.8.8'), $original);
check($result['error'] === 'publish_uncertain' && domain_records($id)[0]['value'] === '192.0.2.222',
    'API failed compare-and-set replaced a newer record');
$before = domain_records($id);
$GLOBALS['fake_reply'] = 'new-proposal';
db_query("INSERT INTO change_requests (domain_id,status,snapshot,submitted_at) VALUES (?,'pending',?,NOW())", [$id, 'old']);
$result = api_save_records($apiZone, $rr('9.9.9.9'), $before);
check($result['ok'] && $result['records'][0]['value'] === '9.9.9.9', 'successful API write missing confirmed response');
check(db_value("SELECT snapshot FROM change_requests WHERE domain_id = ? AND status = 'pending'", [$id]) === 'revised-proposal',
    'newer manual proposal was discarded during concurrent publish');
$GLOBALS['fake_reply'] = 'ok';
$result = ddns_apply($apiZone, '192.0.2.88', '');
check($result['status'] === 'good' && domain_records($id)[0]['value'] === '192.0.2.88', 'confirmed DDNS update failed');
$apiZone = domain_by_id($id);
$beforeCalls = calls($id);
check(ddns_apply($apiZone, '192.0.2.88', '')['status'] === 'nochg'
    && ddns_apply($apiZone, '192.0.2.89', '')['status'] === 'throttled' && calls($id) === $beforeCalls,
    'DDNS heartbeat/throttle confirmed an unsaved change');
$beforeEdit = domain_records($id);
$GLOBALS['fake_reply'] = 'refused';
check(!publish_record_edit(domain_by_id($id), $beforeEdit, $rr('1.0.0.1'), false, 'web fixture')['ok']
    && !(int)db_value("SELECT COUNT(*) FROM change_requests WHERE domain_id=? AND applicant_note=?", [$id,'web fixture']),
    'declined web publish created an approved history entry');
$GLOBALS['fake_reply'] = 'ok';
check(publish_record_edit(domain_by_id($id), $beforeEdit, $rr('1.0.0.1'), false, 'web fixture')['ok']
    && (int)db_value("SELECT COUNT(*) FROM change_requests WHERE domain_id=? AND applicant_note=? AND status='approved' AND decided_by='applicant'", [$id,'web fixture']) === 1,
    'approved web history did not commit with the records');
echo "Record edit: stale/partial/refused/confirmed outcomes, pending proposals, DDNS retries and rate limit passed.\n";

// Read-only shares and legacy/DDNS credentials follow a holder, not a reusable numeric ID.
foreach (['upgrade-sharing.sql', 'upgrade-market-transfer.sql'] as $migration) {
    db()->exec(file_get_contents(dirname(FD_INC) . '/' . $migration));
}
$observer = seedUser('fixture-viewer');
$fixtureHolder = static function (string $label) use ($owner, $observer): array {
    $d = seedDomain($label, $owner);
    replace_records((int)$d['id'], [['sub'=>'', 'type'=>'A', 'value'=>'192.0.2.101']]);
    db_query("UPDATE domains SET ddns_token=?,delegated=1,nameservers='ns.example.test',provider_ref='owned-1',provider_owned=1 WHERE id=?",
        [bin2hex(random_bytes(16)), $d['id']]);
    db_query('INSERT INTO domain_access (domain_id,user_id,invited_by,created_at) VALUES (?,?,?,NOW())',
        [$d['id'], $observer['id'], $owner['email']]);
    return domain_by_id((int)$d['id']);
};
$assertMoved = static function(array $old, array $recipient): void {
    $fresh = domain_by_id((int)$old['id']);
    check($fresh['registrant_email'] === $recipient['email'] && $old['request_code'] !== $fresh['request_code'],
        'recipient or replacement code wrong');
    check($fresh['ddns_token'] === null && $fresh['provider_ref'] === $old['provider_ref']
        && $fresh['nameservers'] === $old['nameservers'] && domain_records((int)$fresh['id'])[0]['value'] === '192.0.2.101',
        'old credential survived or DNS configuration was lost');
    check(!(int)db_value('SELECT COUNT(*) FROM domain_access WHERE domain_id=?', [$fresh['id']]), 'old share survived');
};
$push = $fixtureHolder('push');
check(transfer_push($push, $owner, $other['email'])['ok'], 'ordinary PUSH failed');
$assertMoved($push, $other);
$ticketDomain = $fixtureHolder('ticket');
db_query("INSERT INTO transfer_requests (domain_id,requester_email,recipient_name,recipient_email,status,expires_at,created_at,updated_at)
    VALUES (?,?,?,?,'approved',DATE_ADD(NOW(),INTERVAL 1 HOUR),NOW(),NOW())",
    [$ticketDomain['id'], $owner['email'], $other['username'], $other['email']]);
$tId = (int)db()->lastInsertId();
check(transfer_complete($tId, 'fixture-recipient', true)['ok'] && !transfer_complete($tId, 'fixture-recipient', true)['ok'],
    'approved ticket did not complete exactly once');
$assertMoved($ticketDomain, $other);
check(transfer_by_id($tId)['status'] === 'accepted', 'transfer marked incorrectly');
$market = $fixtureHolder('market');
check(mt_list($market['name'], $owner['email'], (int)$owner['id'], 'Fixture', '')[0], 'listing failed');
$listing = mt_open_listing($market['name']);
check(mt_apply((int)$listing['id'], $other, 'fixture')[0], 'market application failed');
$app = db_one('SELECT * FROM mt_applications WHERE listing_id = ?', [$listing['id']]);
check(mt_approve((int)$app['id'], $owner['email'])[0] && !mt_approve((int)$app['id'], $owner['email'])[0],
    'market application did not complete exactly once');
$assertMoved($market, $other);
check(db_value('SELECT status FROM mt_listings WHERE id=?', [$listing['id']]) === 'closed', 'market listing not closed');
echo "PUSH, accepted transfer, and marketplace: grants rotated without losing DNS records/delegation/provider refs.\n";


// Representative owner index fixture: no vendor-specific sequence or timing assumptions.
for ($batch = 0; $batch < 128; ++$batch) {
    $params = [];
    for ($i = 0; $i < 64; ++$i) {
        $label = 'idx-' . ($batch * 64 + $i);
        array_push($params, $label . '.example.test', $label, $label, 'person' . $i . '@example.test');
    }
    db_query("INSERT INTO domains(name,label,zone,status,request_code,registrant_name,registrant_email,created_at,updated_at)
        VALUES " . implode(',', array_fill(0, 64, "(?,?,'example.test','active',?,'test',?,NOW(),NOW())")), $params);
}
db_query("ANALYZE TABLE domains")->fetchAll();
$steps = static fn(): int => counter('Handler_read_next') + counter('Handler_read_rnd_next');
$perfUser = ['email' => 'Person7@example.test'];
$start = $steps();
// Pin the pre-change query rather than calling today's user_domains():
// the member UI now uses an indexed owner query too.
$legacyList = db_all("SELECT d.*,
        (SELECT COUNT(*) FROM records r WHERE r.domain_id = d.id) AS record_count,
        (SELECT COUNT(*) FROM change_requests c WHERE c.domain_id = d.id AND c.status = 'pending') AS change_count
    FROM domains d WHERE LOWER(d.registrant_email) = ?
    ORDER BY FIELD(d.status, 'active','pending','suspended','rejected','deleted'), d.name",
    [strtolower($perfUser['email'])]);
$oldReads = $steps() - $start;
$start = $steps();
$compact = api_domains_of($perfUser, true);
$newReads = $steps() - $start;
check(count($compact) === 128 && array_column($legacyList, 'name') === array_column($compact, 'name')
    && $compact[0]['reserved'] === false, 'indexed lookup changed held-name results');
printf("Historical and current API owner list: %d -> %d index/scan steps for %d names among 8,192 extra records.\n",
    $oldReads, $newReads, count($compact));
