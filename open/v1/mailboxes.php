<?php
declare(strict_types=1);

/**
 * freedns.my - open platform: the mailboxes a holder has on this registry.
 *
 *   GET /open/v1/mailboxes.php          scope: mailboxes
 *   Authorization: Bearer <access token>
 *
 * Addresses, state and quota - never a password, never a message. The mailbox tables are only read when they are
 * actually there: an installation that never used the mail feature answers with an empty list and a note, instead
 * of an error a client would have to special-case.
 */

require dirname(__DIR__, 2) . '/inc/bootstrap.php';

if (op_unavailable()) {
    op_error('temporarily_unavailable', 'The open platform is not set up yet.', 503);
}

$input = op_input();
$plain = op_token_from_request($input);
if ($plain === '') {
    header('WWW-Authenticate: Bearer realm="freedns.my"');
    op_error('invalid_token', 'Send the access token: Authorization: Bearer <token>.', 401);
}

$reason = '';
$auth = op_token_verify($plain, 'mailboxes', $reason);
if ($auth === null) {
    if ($reason === 'insufficient_scope') {
        header('WWW-Authenticate: Bearer realm="freedns.my", error="insufficient_scope"');
        op_error('insufficient_scope', 'This token may not read the mailboxes of this account.', 403);
    }
    header('WWW-Authenticate: Bearer realm="freedns.my", error="invalid_token"');
    op_error('invalid_token', 'The access token is unknown, expired or revoked.', 401);
}

$user   = $auth['user'];
$userId = (int)$user['id'];
$email  = strtolower((string)$user['email']);
$scopes = (string)($auth['token']['scopes'] ?? '');

/** Is there a table with this name? (Nothing here may explode on an installation without the mail feature.) */
$has = static function (string $table): bool {
    try {
        return db_one(
            'SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table]
        ) !== null;
    } catch (Throwable $e) {
        return false;
    }
};

$out   = [];
$notes = [];

// The mailboxes themselves. Column names differ between releases, so each row is shaped defensively.
if ($has('mail_boxes')) {
    try {
        $rows = db_all(
            "SELECT b.*, d.name AS domain_name
               FROM mail_boxes b
               LEFT JOIN domains d ON d.id = b.domain_id
              WHERE b.user_id = ? AND b.status <> 'deleted'
              ORDER BY b.address ASC",
            [$userId]
        );
        foreach ($rows as $row) {
            $out[] = [
                'address'    => (string)($row['address'] ?? $row['email'] ?? ''),
                'local_part' => (string)($row['local_part'] ?? ''),
                'domain'     => (string)($row['domain_name'] ?? ($row['domain'] ?? '')),
                'status'     => (string)($row['status'] ?? ''),
                'quota_mb'   => isset($row['size_mb']) ? (int)$row['size_mb']
                    : (isset($row['quota_mb']) ? (int)$row['quota_mb'] : null),
                'used_mb'    => isset($row['used_mb']) ? (int)$row['used_mb'] : null,
                'created_at' => (string)($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        $notes[] = 'The mailbox table could not be read.';
    }
} else {
    $notes[] = 'This installation has no mailbox table.';
}

// Requests for a mailbox that are still being reviewed, so a client can show "waiting".
$requests = [];
if ($has('mail_box_requests')) {
    try {
        $rows = db_all(
            "SELECT r.*, d.name AS domain_name
               FROM mail_box_requests r
               LEFT JOIN domains d ON d.id = r.domain_id
              WHERE r.user_id = ? AND r.status = 'pending'
              ORDER BY r.id DESC LIMIT 50",
            [$userId]
        );
        foreach ($rows as $row) {
            $requests[] = [
                'address'    => (string)($row['address'] ?? $row['email'] ?? ''),
                'domain'     => (string)($row['domain_name'] ?? ''),
                'wanted'     => (int)($row['wanted'] ?? 0),
                'quota'      => (int)($row['quota'] ?? 0),
                'size_mb'    => (int)($row['size_mb'] ?? 0),
                'status'     => (string)($row['status'] ?? ''),
                'purpose'    => (string)($row['purpose'] ?? ''),
                'note'       => (string)($row['reason'] ?? ($row['note'] ?? '')),
                'created_at' => (string)($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        $notes[] = 'The mailbox request table could not be read.';
    }
}

// Forwarding addresses that this account owns, when that feature is in use.
$forwards = [];
if ($has('mail_routes')) {
    try {
        foreach (db_all('SELECT * FROM mail_routes WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$userId]) as $row) {
            $forwards[] = [
                'local_part' => (string)($row['local_part'] ?? ''),
                'forward_to' => (string)($row['forward_to'] ?? ''),
                'status'     => (string)($row['status'] ?? ''),
                'created_at' => (string)($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        $notes[] = 'The forwarding table could not be read.';
    }
}

// Which addresses on this registry belong to the account's own names: useful when there is no mailbox table.
$addresses = [];
foreach (user_domains($user) as $domain) {
    if ((int)($domain['id'] ?? 0) > 0) {
        $addresses[] = (string)$domain['name'];
    }
}

$payload = [
    'ok'         => true,
    'mailboxes'  => $out,
    'requests'   => $requests,
    'forwarding' => $forwards,
    'notes'      => $notes,
];
/* The account e-mail belongs to "profile" and the names to "domains"; a mailboxes-only token gets neither. */
if (op_has($scopes, 'profile')) {
    $payload['email'] = $email;
}
if (op_has($scopes, 'domains')) {
    $payload['names'] = $addresses;
}
op_send($payload);
