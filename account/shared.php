<?php
declare(strict_types=1);

/**
 * freedns.my - console: share a name with another account (READ-ONLY), step 1 of domain sharing.
 *
 * The holder invites an address; the account behind that address sees the name and its records in its own
 * console, and can look at them, but nothing in this feature may change a record: no write path consults
 * the table, so a mistake here cannot hand out rights over somebody else's name. Writing stays with the
 * holder (and with the operator), as before.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
member_workspace_assets();

$user   = require_user();
$errors = [];

$ready = false;
try {
    $ready = db_one("SHOW TABLES LIKE 'domain\\_access'") !== null;
} catch (Throwable $e) {
    $ready = false;
}

/** Both directions bind the grant to the current holder: it must not follow a transferred name. */
$sharesFrom = " FROM domain_access a JOIN domains d ON d.id=a.domain_id AND BINARY LOWER(a.invited_by)=BINARY LOWER(d.registrant_email)
                AND d.status NOT IN ('rejected','deleted') ";
$holderScope = member_holder_scope();
$holderArgs = member_holder_args($user);
$uid = (int)$user['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();
    $action = post_scalar($_POST['action'] ?? '');
    $domainId = (int)post_scalar($_POST['domain_id'] ?? '');
    $result = member_locked_domain($user, $domainId, static function (array $domain) use ($action, $user): array {
        if (in_array($domain['status'], ['rejected','deleted'], true)) {
            return ['error' => t('share.not_mine')];
        }
        if ($action === 'invite') {
            $email = strtolower(trim(post_scalar($_POST['email'] ?? '')));
            if (!valid_email_addr($email)) { return ['error' => t('val.email_invalid')]; }
            if ($email === strtolower((string)$user['email'])) { return ['error' => t('share.self')]; }
            $guest = db_one('SELECT * FROM users WHERE email = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AND BINARY LOWER(email) = BINARY ? LIMIT 1', [$email,$email]);
            if ($guest === null) { return ['error' => t('share.no_account', $email)]; }
            $existing = db_one('SELECT id,invited_by FROM domain_access WHERE domain_id=? AND user_id=? FOR UPDATE',
                [(int)$domain['id'], (int)$guest['id']]);
            if ($existing && strcasecmp((string)$existing['invited_by'], (string)$user['email']) === 0) {
                return ['error' => t('share.already', (string)$guest['username'])];
            }
            if ($existing) {
                // An old release may have left an obsolete grant. Only an explicit invite by this holder revives it.
                db_query('UPDATE domain_access SET invited_by=?,created_at=NOW() WHERE id=?', [(string)$user['email'], (int)$existing['id']]);
            } else {
                db_query('INSERT INTO domain_access (domain_id,user_id,invited_by,created_at) VALUES (?,?,?,NOW())',
                    [(int)$domain['id'], (int)$guest['id'], (string)$user['email']]);
            }
            log_action('share_added', 'domain', (int)$domain['id'], (string)$domain['name'] . ' shared read-only with ' . $email);
            return ['notice' => 'share.added', 'email' => $email, 'language' => (string)($guest['language'] ?? 'en'),
                'name' => (string)$domain['name']];
        }
        if ($action === 'revoke') {
            $affected = db_query('DELETE FROM domain_access WHERE id=? AND domain_id=? AND BINARY LOWER(invited_by)=BINARY ?',
                [(int)post_scalar($_POST['access_id'] ?? ''), (int)$domain['id'], strtolower((string)$user['email'])])->rowCount();
            if ($affected !== 1) { return ['error' => t('share.not_mine')]; }
            log_action('share_removed', 'domain', (int)$domain['id'], 'Read-only access revoked');
            return ['notice' => 'share.revoked'];
        }
        return ['error' => t('share.not_mine')];
    });
    if (isset($result['error'])) {
        $errors[] = $result['error'];
    } else {
        if (isset($result['email'])) {
            // Notify outside the transaction. Delivery cannot undo the saved grant.
            $previous = lang_switch($result['language']);
            try {
                send_mail($result['email'], t('mail.share_subject', $result['name']), implode("\n", [
                    t('mail.dear', $result['email']), '', t('mail.share_body', $result['name'], (string)$user['email']),
                    '', url('account/shared.php'), '', t('mail.share_footer'), '', (string)setting('site_title', 'freedns.my'),
                ]));
            } catch (Throwable $e) {
                error_log('FreeDNS: read-only share saved; notification delivery was not confirmed.');
            } finally {
                lang_switch($previous);
            }
        }
        flash(t($result['notice']), 'ok');
        redirect(url('account/shared.php'));
    }
}
$lookId = (int)post_scalar($_GET['look'] ?? '');
$look = null;
$records = [];
$mine = $granted = [];
$mPage = $gPage = $mPages = $gPages = 1;
if ($ready) {
    $mPages = max(1, (int)ceil((int)db_value('SELECT COUNT(*)' . $sharesFrom . 'WHERE a.user_id=?', [$uid], 0) / 25));
    $gPages = max(1, (int)ceil((int)db_value('SELECT COUNT(*)' . $sharesFrom . 'WHERE ' . $holderScope, $holderArgs, 0) / 25));
    $mPage = min($mPages, max(1, (int)post_scalar($_GET['received_page'] ?? '')));
    $gPage = min($gPages, max(1, (int)post_scalar($_GET['granted_page'] ?? '')));
    $mine = db_all('SELECT d.id,d.name,d.zone,d.status,a.invited_by,a.created_at AS shared_at' . $sharesFrom
        . 'WHERE a.user_id=? ORDER BY d.name,d.id LIMIT 25 OFFSET ' . (($mPage - 1) * 25), [$uid]);
    $granted = db_all('SELECT a.id,a.domain_id,a.created_at,d.name,u.username,u.email AS account_email' . $sharesFrom
        . 'LEFT JOIN users u ON u.id=a.user_id WHERE ' . $holderScope . ' ORDER BY d.name,a.id LIMIT 25 OFFSET '
        . (($gPage - 1) * 25), $holderArgs);
    if ($lookId > 0) {
        $look = db_one('SELECT d.id,d.name' . $sharesFrom . 'WHERE a.user_id=? AND d.id=?', [$uid, $lookId]);
        // Repeat authorization in the same query that reads records, including concurrent revocation.
        if ($look) {
            $records = db_all('SELECT r.sub,r.type,r.value,r.ttl' . $sharesFrom . 'JOIN records r ON r.domain_id=d.id
                WHERE a.user_id=? AND d.id=? ORDER BY r.sub,r.type,r.position,r.id', [$uid, $lookId]);
        }
    }
}
$shareLink = static function (int $mp, int $gp, int $look, string $anchor): string {
    $args = array_filter(['received_page' => $mp > 1 ? $mp : 0, 'granted_page' => $gp > 1 ? $gp : 0, 'look' => $look]);
    return url('account/shared.php' . ($args ? '?' . http_build_query($args) : '') . '#' . $anchor);
};
$canShare = $ready ? db_all("SELECT id, name FROM domains WHERE " . member_holder_scope(false) . " AND status NOT IN ('rejected','deleted') ORDER BY name, id",
    member_holder_args($user)) : [];
page_header(t('share.heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
    <h1><?= h(t('share.heading')) ?></h1><p class="fd-work-hint"><?= h(t('share.intro')) ?></p></div></header>
  <?= error_list($errors) ?>
  <?php if (!$ready): ?><p class="msg info"><?= h(t('share.no_table')) ?></p>
  <?php else: ?>
    <nav class="fd-work-tabs" aria-label="<?= h(t('share.heading')) ?>">
      <a href="#received"><?= h(t('share.with_me')) ?></a><a href="#granted"><?= h(t('share.by_me')) ?></a>
      <?php if ($canShare !== []): ?><a href="#invite"><?= h(t('share.invite')) ?></a><?php endif; ?>
    </nav>
    <?php if ($look !== null): ?>
    <section class="fd-work-panel" id="shared-records">
      <p class="fd-work-kicker"><?= h(t('share.with_me')) ?></p><h2><bdi><?= h((string)$look['name']) ?></bdi></h2>
      <p class="fd-work-hint"><?= h(t('share.readonly_note')) ?></p>
      <?php if ($records === []): ?><p><?= h(t('status.no_record')) ?></p>
      <?php else: ?><ul class="fd-object-list">
        <?php foreach ($records as $rec): ?><li><code><?= h(record_sub_display(normalize_record_sub((string)($rec['sub'] ?? ''), (string)$look['name']))) ?></code>
          <span class="vc-pill vc-pill-muted"><?= h((string)$rec['type']) ?></span>
          <p><code><?= h((string)$rec['value']) ?></code></p>
          <span class="small">TTL: <?= h(record_ttl_text($rec['ttl'])) ?></span>
        </li><?php endforeach; ?></ul>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="fd-work-panel" id="received">
      <h2><?= h(t('share.with_me')) ?></h2>
      <?php if (!$mine): ?><p><?= h(t('share.with_me_none')) ?></p>
      <?php else: ?><ul class="fd-object-list"><?php foreach ($mine as $row): ?><li>
        <a class="fd-domain-link" href="<?= h($shareLink($mPage, $gPage, (int)$row['id'], 'shared-records')) ?>"><bdi><?= h((string)$row['name']) ?></bdi></a>
        <span class="vc-pill <?= member_status_class((string)$row['status']) ?>"><?= h(status_text((string)$row['status'])) ?></span>
        <dl class="fd-object-facts">
          <div><dt><?= h(t('share.zone')) ?></dt><dd><?= h((string)$row['zone']) ?></dd></div>
          <div><dt><?= h(t('share.by')) ?></dt><dd><?= h((string)$row['invited_by']) ?></dd></div>
          <div><dt><?= h(t('share.when')) ?></dt><dd><?= h(format_date($row['shared_at'])) ?></dd></div>
        </dl></li><?php endforeach; ?></ul><?php endif; ?>

      <?php if ($mPages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('share.with_me')) ?>">
        <?php if ($mPage > 1): ?><a rel="prev" href="<?= h($shareLink($mPage - 1, $gPage, 0, 'received')) ?>"><?= h(t('member.prev')) ?></a><?php endif; ?>
        <span><?= h(t('member.page', $mPage, $mPages)) ?></span>
        <?php if ($mPage < $mPages): ?><a rel="next" href="<?= h($shareLink($mPage + 1, $gPage, 0, 'received')) ?>"><?= h(t('member.next')) ?></a><?php endif; ?>
      </nav><?php endif; ?>
    </section>
    <div class="fd-work-split">
      <section class="fd-work-panel" id="granted"><h2><?= h(t('share.by_me')) ?></h2>
        <p class="fd-work-hint"><?= h(t('share.by_me_hint')) ?></p>
        <?php if (!$granted): ?><p><?= h(t('share.by_me_none')) ?></p>
        <?php else: ?><ul class="fd-object-list"><?php foreach ($granted as $row): ?><li>
          <strong><bdi><?= h((string)$row['name']) ?></bdi></strong>
          <dl class="fd-object-facts">
            <div><dt><?= h(t('share.account')) ?></dt><dd><?= h((string)($row['username'] ?? '—')) ?><br><?= h((string)($row['account_email'] ?? '')) ?></dd></div>
            <div><dt><?= h(t('share.when')) ?></dt><dd><?= h(format_date($row['created_at'])) ?></dd></div>
          </dl>
          <form method="post" action="<?= h(url('account/shared.php#granted')) ?>"><?= csrf_field() ?>
            <input type="hidden" name="action" value="revoke"><input type="hidden" name="access_id" value="<?= (int)$row['id'] ?>">
            <input type="hidden" name="domain_id" value="<?= (int)$row['domain_id'] ?>">
            <button type="submit" class="btn btn-outline"><?= h(t('share.revoke')) ?></button>
          </form>
        </li><?php endforeach; ?></ul><?php endif; ?>

      <?php if ($gPages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('share.by_me')) ?>">
        <?php if ($gPage > 1): ?><a rel="prev" href="<?= h($shareLink($mPage, $gPage - 1, 0, 'granted')) ?>"><?= h(t('member.prev')) ?></a><?php endif; ?>
        <span><?= h(t('member.page', $gPage, $gPages)) ?></span>
        <?php if ($gPage < $gPages): ?><a rel="next" href="<?= h($shareLink($mPage, $gPage + 1, 0, 'granted')) ?>"><?= h(t('member.next')) ?></a><?php endif; ?>
      </nav><?php endif; ?>
      </section>
      <?php if ($canShare !== []): ?>
      <section class="fd-work-panel" id="invite">
        <h2><?= h(t('share.invite')) ?></h2><p class="fd-work-hint"><?= h(t('share.invite_hint')) ?></p>
        <form method="post" action="<?= h(url('account/shared.php#invite')) ?>"><?= csrf_field() ?>
          <input type="hidden" name="action" value="invite">
          <label for="domain_id"><?= h(t('share.name')) ?></label>
          <select id="domain_id" name="domain_id">
            <?php foreach ($canShare as $candidate): ?><option value="<?= (int)$candidate['id'] ?>"
              <?= (int)$candidate['id'] === (int)post_scalar($_POST['domain_id'] ?? '') ? ' selected' : '' ?>><?= h((string)$candidate['name']) ?></option><?php endforeach; ?>
          </select>
          <label for="email"><?= h(t('share.invite_email')) ?></label>
          <input type="email" id="email" name="email" maxlength="190" required spellcheck="false" autocomplete="off" value="<?= h(post_scalar($_POST['email'] ?? '')) ?>">
          <p><button type="submit" class="btn btn-primary"><?= h(t('share.invite_submit')) ?></button></p>
        </form>
      </section>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
