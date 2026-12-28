<?php
declare(strict_types=1);

/**
 * freedns.my - back office: the holding page and the reference codes it handed out. Owner only.
 *
 * When the site cannot serve normally, hold.php gives every visitor a code and writes down what it knows
 * about that visit. This page is where those codes are looked up: a user mails the code in, the operator
 * pastes it here and sees the time, the address, the page asked for and the browser.
 *
 * It also carries the switch itself: turning the holding page on takes the site down for visitors (the
 * back office keeps working, otherwise nobody could turn it off again).
 *
 * The back office is English-only, like the rest of it.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_ROOT . '/inc/admin-workspace.php';

$admin = require_admin();
require_owner('Holding page and codes');
$errors = [];

$ready = false;
try {
    $ready = db_one("SHOW TABLES LIKE 'hold\\_events'") !== null;
} catch (Throwable $e) {
    $ready = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'save') {
        $changed = 0;
        foreach (['hold_message', 'hold_message_zh', 'hold_eta', 'hold_eta_zh'] as $key) {
            $value = trim((string)($_POST[$key] ?? ''));
            if ((string)setting($key, '') !== $value) {
                set_setting($key, $value);
                $changed++;
            }
        }
        $mode = isset($_POST['hold_mode']) ? '1' : '0';
        if ((string)setting('hold_mode', '0') !== $mode) {
            set_setting('hold_mode', $mode);
            $changed++;
            log_action('hold_mode', 'settings', null,
                $mode === '1' ? 'The holding page was switched ON' : 'The holding page was switched off');
        }
        flash($changed === 0 ? 'Nothing changed.' : 'Saved (' . $changed . ' value(s)).', 'ok');
        redirect('holds.php');
    }

    if ($action === 'done' || $action === 'open') {
        $id   = (int)($_POST['id'] ?? 0);
        $note = trim((string)($_POST['note'] ?? ''));
        if (db_one('SELECT id FROM hold_events WHERE id = ?', [$id]) === null) {
            $errors[] = 'That record does not exist.';
        } else {
            db_query('UPDATE hold_events SET status = ?, note = ?, handled_by = ?, handled_at = NOW() WHERE id = ?',
                [$action === 'done' ? 'done' : 'open',
                 $note === '' ? null : substr($note, 0, 255), (string)$admin['username'], $id]);
            log_action('hold_' . $action, 'settings', null, 'record ' . $id . ($note === '' ? '' : ': ' . $note));
            flash('Saved.', 'ok');
            redirect('holds.php?code=' . rawurlencode((string)($_POST['code'] ?? '')));
        }
    }

    if ($action === 'prune') {
        $days = max(1, min(365, (int)($_POST['days'] ?? 7)));
        $gone = db_all('SELECT id FROM hold_events WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [$days]);
        foreach ($gone as $row) {
            db_query('DELETE FROM hold_events WHERE id = ?', [(int)$row['id']]);
        }
        log_action('hold_prune', 'settings', null, count($gone) . ' record(s) older than ' . $days . ' day(s) removed');
        flash(count($gone) . ' old record(s) removed.', 'ok');
        redirect('holds.php');
    }

    if ($action === 'test') {
        // Hand out a code exactly like a visitor would get one, so the flow can be checked without an outage.
        $code = 'HOLD-TEST-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        db_query(
            'INSERT INTO hold_events (code, reason, path, ip, agent, referer, created_at)
             VALUES (?, \'hold\', \'/selftest-of-the-operator\', ?, ?, ?, NOW())',
            [$code, client_ip(), 'back office test', rtrim(app_base_url(), '/') . '/admin/holds.php']
        );
        flash('A test code was created: ' . $code, 'ok');
        redirect('holds.php?code=' . rawurlencode($code));
    }
}

$code   = strtoupper(trim((string)($_GET['code'] ?? '')));
$single = null;
if ($ready && $code !== '') {
    $single = db_one('SELECT * FROM hold_events WHERE code = ?', [$code]);
    if ($single !== null && (string)$single['status'] === 'open') {
        db_query("UPDATE hold_events SET status = 'seen' WHERE id = ?", [(int)$single['id']]);
        $single['status'] = 'seen';
    }
}

$status = strtolower((string)($_GET['status'] ?? 'all'));
if (!in_array($status, ['all', 'open', 'seen', 'done'], true)) {
    $status = 'all';
}

$rows = [];
$counts = ['open' => 0, 'seen' => 0, 'done' => 0];
if ($ready) {
    foreach (db_all('SELECT status, COUNT(*) AS n FROM hold_events GROUP BY status') as $row) {
        $counts[(string)$row['status']] = (int)$row['n'];
    }
    $pager = paginate($status === 'all' ? array_sum($counts) : $counts[$status], 40, max(1, (int)($_GET['page'] ?? 1)));
    $rows = db_all('SELECT id, code, created_at, reason, path, ip, status FROM hold_events'
        . ($status === 'all' ? '' : ' WHERE status = ?') . ' ORDER BY id DESC LIMIT '
        . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'], $status === 'all' ? [] : [$status]);

}

$mode = setting_bool('hold_mode', false);

page_header('Holding page');
?>
<p>
When the site cannot serve normally, <code>hold.php</code> gives every visitor a reference code and writes
down the visit (time, address, page, browser) under it. A user mails the code in and you paste it below.
<strong>Turning the switch on takes the site down for visitors</strong>; the back office and the sign-in page
keep working, otherwise nobody could switch it off again.
</p>

<?php if ($mode): ?>
<div class="msg error"><strong>The holding page is ON</strong> - visitors see it right now. Switch it off below
when the site is healthy again.</div>
<?php endif; ?>
<?= error_list($errors) ?>

<?php if (!$ready): ?>
<div class="msg error">The <code>hold_events</code> table is missing; import <code>upgrade-hold.sql</code>
(the <a href="<?= h(url('selftest.php')) ?>">self test</a> can apply it for you).</div>
<?php else: ?>

<section class="adw-panel"><h2>Look up a code</h2>
<form class="adw-filter" method="get" action="holds.php">
<div class="adw-field"><label for="code">Reference code (as mailed in)</label>
<input type="text" id="code" name="code" maxlength="32" value="<?= h($code) ?>" placeholder="HOLD-XXXX-XXXX"></div>
<div class="adw-actions"><button type="submit" class="adw-btn">Look it up</button>
<a href="holds.php">all records</a></div>
</form></section>

<?php if ($code !== '' && $single === null): ?>
<div class="msg error"><span>No record matched this reference code.</span> <code><?= h($code) ?></code></div>
<?php endif; ?>

<?php if ($single !== null): ?>
<section class="adw-panel adw-settings"><h2><?= h((string)$single['code']) ?></h2>
<table>
  <tr><th>When</th><td><?= h((string)$single['created_at']) ?></td></tr>
  <tr><th>Reason</th><td><?= h((string)$single['reason']) ?></td></tr>
  <tr><th>Page asked for</th><td><code><?= h((string)($single['path'] ?? '')) ?></code></td></tr>
  <tr><th>Address</th><td><?= h((string)($single['ip'] ?? '')) ?></td></tr>
  <tr><th>Browser</th><td class="small"><?= h((string)($single['agent'] ?? '')) ?></td></tr>
  <tr><th>Came from</th><td class="small"><?= h((string)($single['referer'] ?? '')) ?></td></tr>
  <tr><th>Account</th><td><?= (int)($single['user_id'] ?? 0) > 0
      ? '<a href="users.php?edit=' . (int)$single['user_id'] . '">account #' . (int)$single['user_id'] . '</a>'
      : '<span class="small">not signed in</span>' ?></td></tr>
  <tr><th>Status</th><td><?= h((string)$single['status']) ?>
      <?= trim((string)($single['note'] ?? '')) === '' ? '' : ' &middot; ' . admin_literal((string)$single['note']) ?>
      <?= trim((string)($single['handled_by'] ?? '')) === '' ? '' : ' &middot; ' . h((string)$single['handled_by'])
          . ' ' . h((string)($single['handled_at'] ?? '')) ?></td></tr>
</table>
<form method="post" action="holds.php">
<?= csrf_field() ?>
<input type="hidden" name="code" value="<?= h((string)$single['code']) ?>">
<input type="hidden" name="id" value="<?= (int)$single['id'] ?>">
<label for="note">Note (what you found, or what you answered)</label>
<input type="text" id="note" name="note" maxlength="255" value="<?= h((string)($single['note'] ?? '')) ?>">
<p>
  <button type="submit" name="action" value="done">Mark resolved</button>
  <button type="submit" name="action" value="open">Reopen visit</button>
  <span class="hint">Closing marks this visit as resolved. Reopening sends it back to the queue.</span>
</p>
</form></section>
<?php endif; ?>

<section class="adw-panel"><h2>Recent visits</h2>
<?= adw_status_tabs(['all' => array_sum($counts)] + $counts, $status) ?>
<?php if ($rows === []): ?>
<div class="adw-empty">Nothing recorded yet.</div>
<?php else: ?>
<table class="adw-table"><thead><tr><th scope="col">Code</th><th scope="col">When</th><th scope="col">Reason</th><th scope="col">Page</th><th scope="col">Address</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($rows as $row): ?>
  <tr>
    <td data-label="<?= adw_column('Code') ?>"><a href="holds.php?code=<?= h(rawurlencode((string)$row['code'])) ?>"><code><?= h((string)$row['code']) ?></code></a></td>
    <td data-label="<?= adw_column('When') ?>"><?= h((string)$row['created_at']) ?></td>
    <td data-label="<?= adw_column('Reason') ?>"><?= h((string)$row['reason']) ?></td>
    <td data-label="<?= adw_column('Page') ?>"><code><?= h((string)($row['path'] ?? '')) ?></code></td>
    <td data-label="<?= adw_column('Address') ?>"><?= h((string)($row['ip'] ?? '')) ?></td>
    <td data-label="<?= adw_column('Status') ?>"><?= adw_status_badge((string)$row['status']) ?></td>
  </tr>
  <?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<?= adw_pager($pager, ['status' => $status]) ?>
</section>
<details class="adw-panel adw-settings"><summary>Holding page settings</summary>
<form method="post" action="holds.php">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save">
<p>
  <input type="checkbox" id="hold_mode" name="hold_mode" value="1"<?= $mode ? ' checked' : '' ?>>
  <label class="inline" for="hold_mode"><strong>Show the holding page to every visitor</strong>
  (the back office keeps working)</label>
</p>
<label for="hold_message">Message on the page (English, optional)</label>
<textarea id="hold_message" name="hold_message" rows="3"><?= h((string)setting('hold_message', '')) ?></textarea>
<label for="hold_eta">How long it may take (English, optional)</label>
<input type="text" id="hold_eta" name="hold_eta" maxlength="190" value="<?= h((string)setting('hold_eta', '')) ?>">
<label for="hold_message_zh">Message on the page (Chinese, optional)</label>
<textarea id="hold_message_zh" name="hold_message_zh" rows="3"><?= h((string)setting('hold_message_zh', '')) ?></textarea>
<label for="hold_eta_zh">How long it may take (Chinese, optional)</label>
<input type="text" id="hold_eta_zh" name="hold_eta_zh" maxlength="190" value="<?= h((string)setting('hold_eta_zh', '')) ?>">
<p class="hint">The text appears in the box under the greeting; leave it empty to show only the default wording.</p>
<p><input type="submit" value="Save"></p>
</form>

</details>
<details class="adw-panel"><summary>Visit log maintenance</summary>
<form method="post" action="holds.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="test">
  <p><input type="submit" value="Create a test code"></p>
</form>
<form method="post" action="holds.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="prune">
  <label for="days">Remove records older than (days)</label>
  <input type="text" id="days" name="days" maxlength="3" value="7">
  <input type="submit" value="Clean up">
</form></details>
<?php endif; ?>
<?php
page_footer();
