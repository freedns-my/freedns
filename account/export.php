<?php
declare(strict_types=1);

/** Export only the current holder's public record fields and private request references. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
fd_start_session();
$user = require_user();
$format = post_scalar($_GET['format'] ?? '');
$json = $format === 'json';
// Keep the existing CSV contract for existing scripts/bookmarks. The workspace links the spreadsheet variant.
$sheet = $format === 'spreadsheet';
$filename = 'freedns-' . preg_replace('/[^A-Za-z0-9_.-]/', '', (string)$user['username']) . ($json ? '.json' : '.csv');
header('Content-Type: ' . ($json ? 'application/json' : 'text/csv') . '; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
session_write_close(); // Long exports must not hold the holder's other tabs behind the session lock.
$out = fopen('php://output', 'w');
if ($out === false) { exit; }
$keys = ['domain','zone','status','request_code','name','type','value','ttl'];
$db = db();
$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$stmt = null;
try {
    // One statement, one consistent ownership/record snapshot, no per-domain query or all-record array.
    $stmt = db_query("SELECT d.name AS domain,d.zone,d.status,d.request_code,
        r.id AS record_id,r.sub,r.type,r.value,r.ttl FROM domains d LEFT JOIN records r ON r.domain_id=d.id
        WHERE " . member_holder_scope() . " ORDER BY FIELD(d.status,'active','pending','suspended','rejected','deleted'),
        d.name,d.id,r.sub,r.type,r.position,r.id", member_holder_args($user));
    if ($json) { fwrite($out, '['); }
    else { fwrite($out, "\xEF\xBB\xBF"); fputcsv($out,$keys,',','"',''); }
    $first = true;
    while ($r = $stmt->fetch()) {
        $row = [$r['domain'],$r['zone'],$r['status'],$r['request_code'],
            $r['record_id'] === null ? '' : record_sub_display((string)$r['sub']),
            (string)$r['type'],(string)$r['value'],(string)$r['ttl']];
        if ($json) {
            if (!$first) { fwrite($out, ','); }
            fwrite($out, (string)json_encode(array_combine($keys,$row), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $first = false;
        } else {
            if ($sheet) {
                foreach ($row as &$cell) {
                    // The root marker "@" alone is data, not a formula. JSON retains every technical value exactly.
                    if ($cell !== '@' && preg_match('/^(?:[\r\n\t]|[\x00-\x20]*[=+@-])/',(string)$cell)) {
                        $cell = "'" . $cell;
                    }
                }
                unset($cell);
            }
            fputcsv($out,$row,',','"','');
        }
    }
    if ($json) { fwrite($out, "]\n"); }
} finally {
    if ($stmt !== null) { $stmt->closeCursor(); }
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    fclose($out);
}
log_action('user_export', 'user', (int)$user['id'], (string)$user['username']);
