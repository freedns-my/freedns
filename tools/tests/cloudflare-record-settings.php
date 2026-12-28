<?php
declare(strict_types=1);

/** No API token or network: php -d disable_functions=curl_init tools/tests/cloudflare-record-settings.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (function_exists('curl_init')) {
    fwrite(STDERR, "Run with -d disable_functions=curl_init to use the offline transport.\n");
    exit(2);
}
require dirname(__DIR__, 2) . '/inc/functions.php';
require dirname(__DIR__, 2) . '/inc/cloudflare.php';
require dirname(__DIR__, 2) . '/inc/publish.php';
$GLOBALS['FD_ZONES'] = [['name' => 'fixture.test','provider' => 'cloudflare', 'cf_zone_id'=>'test','cf_token'=>'test']];
$GLOBALS['FD_SETTINGS'] = ['cf_enabled'=>'1','default_ttl'=>'3600'];
$GLOBALS['FD_CF_MAPPING'] = true;
$GLOBALS['mapped'] = [];

function db_all(string $sql, array $args): array {
    if (!str_contains($sql, 'FROM dns_records') || $args !== [1]) { throw new LogicException('Unexpected database lookup'); }
    return $GLOBALS['mapped'];
}
function demand(bool $condition, string $what): void {
    if (!$condition) { throw new RuntimeException($what); }
}

// The real adapter builds and parses its ordinary HTTP request/response. The
// HTTPS stream wrapper below is a local, in-memory transport with no sockets.
final class FixtureCloudflare {
    public $context;
    public static array $rows = [], $writes = [];
    public static bool $noList = false, $noRead = false;
    private string $body = '';
    private int $offset = 0;
    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
        $parsed = parse_url($path);
        demand(($parsed['host'] ?? '') === 'api.cloudflare.com', 'Unexpected destination');
        $prefix = '/client/v4/zones/test/dns_records';
        demand(str_starts_with($parsed['path'], $prefix), 'Unexpected route');
        $id = trim(substr($parsed['path'], strlen($prefix)), '/');
        $params = stream_context_get_options($this->context)['http'];
        $method = $params['method'] ?? 'GET';
        $data = json_decode($params['content'] ?? '', true);
        $ok = true;
        if ($method === 'GET' && $id === '') {
            parse_str($parsed['query'] ?? '', $query);
            $ok = !self::$noList;
            $result = array_values(array_filter(self::$rows, fn($r) => $r['name'] === $query['name']));
        } elseif ($method === 'GET') {
            $ok = !self::$noRead && isset(self::$rows[$id]);
            $result = self::$rows[$id] ?? null;
        } else {
            self::$writes[] = [$method, $id, $data];
            $ok = $data['content'] !== 'refuse-me';
            if ($method === 'POST') { $id = 'r' . (count(self::$rows)+1); }
            elseif ($method === 'PATCH') { demand(isset(self::$rows[$id]), 'Unexpected update'); }
            else { throw new RuntimeException('Unexpected write'); }
            $result = ['id'=>$id] + $data;
            if ($ok) { self::$rows[$id] = $result; }
        }
        if ($method === 'POST' && ($data['content'] ?? '') === 'lost-ack') {
            $this->body = ''; // Fixture stored the row but connection returned an incomplete body.
            return true;
        }
        $this->body = json_encode(['success'=>$ok,'result'=>$result,'errors'=>$ok ? [] : [['message'=>'fixture refusal']]]);
        return true;
    }
    public function stream_read(int $count): string {
        $s = substr($this->body, $this->offset, $count); $this->offset += strlen($s); return $s;
    }
    public function stream_eof(): bool { return $this->offset >= strlen($this->body); }
    public function stream_stat(): array { return []; }
}
demand(stream_wrapper_unregister('https') && stream_wrapper_register('https', FixtureCloudflare::class), 'Cannot isolate transport');

function dnshe_sync_domain(int $id, string $name, string $zone, array $records, bool $proxy): array {
    return ['ok'=>true, 'records'=>$records]; // External provider is not loaded.
}
$name = 'sundial.fixture.test';
$records = [
    ['sub'=>'','type'=>'A','value'=>'192.0.2.1','ttl'=>1800,'proxied'=>0],
    ['sub'=>'web','type'=>'AAAA','value'=>'2001:db8::3','ttl'=>7200,'proxied'=>1],
    ['sub'=>'memo','type'=>'TXT','value'=>'sample','ttl'=>1,'proxied'=>1],
];
$sync = static fn(array $rr, bool $force=false) => publish_sync_domain(1, $name, 'fixture.test', publish_records_of($rr), $force);
$first = $sync($records); demand($first['ok'] && $first['created'] === 3, 'Initial publication');
$GLOBALS['mapped'] = $first['rows'];
demand(FixtureCloudflare::$rows['r1']['ttl'] === 1800 && FixtureCloudflare::$rows['r1']['proxied'] === false, 'Independent DNS-only TTL');
demand(FixtureCloudflare::$rows['r2']['ttl'] === 1 && FixtureCloudflare::$rows['r2']['proxied'] === true, 'Proxied Auto');
demand(FixtureCloudflare::$rows['r3']['ttl'] === 1 && !isset(FixtureCloudflare::$rows['r3']['proxied']), 'Auto/TXT restrictions');
FixtureCloudflare::$writes = [];
demand($sync($records)['ok'] && FixtureCloudflare::$writes === [], 'Unchanged record set caused writes');
$records[0]['ttl'] = 7200;
demand($sync($records)['updated'] === 1 && FixtureCloudflare::$rows['r1']['ttl'] === 7200, 'TTL-only change');
$records[0]['ttl'] = 900;
$bad = [...$records, ['sub'=>'bad','type'=>'TXT','value'=>'refuse-me']];
demand(!$sync($bad)['ok'] && FixtureCloudflare::$rows['r1']['ttl'] === 7200, 'Refusal did not restore prior TTL');
demand($sync($records, true)['ok'] && FixtureCloudflare::$rows['r1']['proxied'] && FixtureCloudflare::$rows['r1']['ttl'] === 1,
    'Legacy domain-wide proxy lost precedence');
FixtureCloudflare::$noList = true;
demand($sync($records)['ok'] && !FixtureCloudflare::$rows['r1']['proxied'] && FixtureCloudflare::$rows['r1']['ttl'] === 900,
    'Mapped record individual lookup/automatic to DNS-only transition');
FixtureCloudflare::$noRead = true; FixtureCloudflare::$writes = [];
demand(!$sync($records)['ok'] && !FixtureCloudflare::$writes, 'Unverifiable existing TTL should not be guessed');
FixtureCloudflare::$noList = false; FixtureCloudflare::$noRead = false;
$GLOBALS['mapped'] = []; FixtureCloudflare::$rows['r1']['ttl'] = 800;
demand(!$sync($records)['ok'] && !FixtureCloudflare::$writes, 'Unmapped remote record settings must not be overwritten');
$lost = $sync([['sub'=>'lost','type'=>'TXT','value'=>'lost-ack']]);
demand(!$lost['ok'] && $lost['created'] === 0 && $lost['uncertain'], 'Lost first response treated as a definite refusal');
$GLOBALS['FD_ZONES'][0]['provider'] = 'dnshe';
demand($sync($records)['records'][2]['ttl'] === 60, 'Non-Cloudflare numeric floor changed');
echo "Cloudflare payloads, DNS-only and proxied TTL, idempotency, readback, rollback, and legacy proxy passed (offline fixture).\n";
