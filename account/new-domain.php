<?php
declare(strict_types=1);

/**
 * freedns.my - console: get a new name, live immediately.
 *
 * This is the instant registration page. A signed-in, verified account picks a suffix, types a label
 * and one to four records; the name is reserved locally, published to the DNS provider and only then
 * called "active". No review queue, no request code to wait for - the old e-mail/request-code channel
 * (manage.php, status.php) keeps working for names that already exist.
 *
 * The layout is deliberately built from the same vc-* pieces the rest of the console uses, so the
 * page is styled by whichever interface is active and stays readable in the classic one.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
member_workspace_assets();

fd_start_session();

$user  = function_exists('current_user') ? current_user() : null;
$error = '';
$notice = '';
/* ------------------------------------------------------------------ guest */
if ($user === null) {
    $self = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), url('account/new-domain.php'));
    $_SESSION['after_user_login'] = $self;

    page_header(t('nav.request'));
    ?>
    <div class="fd-workspace"><section class="fd-work-panel fd-receipt">
      <h1><?= h(t('nav.request')) ?></h1><p><?= h(t('member.register_guest')) ?></p>
      <div class="fd-work-actions">
        <a class="btn btn-primary" href="<?= h(url('account/login.php')) ?>"><?= h(t('account.login_heading')) ?></a>
        <a class="btn btn-outline" href="<?= h(url('account/register.php')) ?>"><?= h(t('account.register_heading')) ?></a>
        <a href="<?= h(url('doc.php')) ?>"><?= h(t('nav.doc')) ?></a>
        <a href="<?= h(url('domains.php')) ?>"><?= h(t('nav.domains')) ?></a>
      </div>
    </section></div>
    <?php
    page_footer();
    exit;
}

/* TOTP and the e-mail blocklist belong to every signed-in console action, including this page. */
if (function_exists('console_session_guard')) {
    console_session_guard($user, true);
}

/* ------------------------------------------------------------------ eligibility */
$verified = function_exists('user_email_verified') ? user_email_verified($user) : ((string)$user['status'] === 'active');

if (!$verified) {
    /* Resending the verification mail is the only action possible here. */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['action'] ?? '') === 'resend') {
        csrf_verify();
        if (function_exists('user_verify_send') && user_verify_send($user)) {
            flash(t('account.resend_done', (string)$user['email']), 'ok');
        } else {
            flash(t('account.resend_failed'), 'error');
        }
        redirect(url('account/new-domain.php'));
    }

    page_header(t('account.verify_heading'));
    ?>
    <div class="fd-workspace"><section class="fd-work-panel fd-receipt">
      <h1><?= h(t('account.verify_heading')) ?></h1>
      <p><?= h(t('account.email_unverified', (string)$user['email'])) ?></p>
      <form method="post" action="<?= h(url('account/new-domain.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="resend">
        <button type="submit" class="btn btn-outline"><?= h(t('account.resend_submit')) ?></button>
      </form>
    </section></div>
    <?php
    page_footer();
    exit;
}

$instantOn = function_exists('instant_enabled') ? instant_enabled() : false;
$zones     = $instantOn && function_exists('instant_zones') ? instant_zones() : [];

/* ------------------------------------------------------------------ GET ?done=<id> */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (int)($_GET['done'] ?? 0) > 0) {
    $doneId = (int)$_GET['done'];
    $owned  = function_exists('user_domain') ? user_domain($user, $doneId) : null;
    if ($owned === null) {
        flash(t('val.save_error'), 'error');
        redirect(url('account/domains.php'));
    }

    $records = domain_records($doneId);
    $status = (string)$owned['status'];
    $needsOperator = function_exists('instant_needs_reconciliation') && instant_needs_reconciliation($owned);
    $title = $status === 'active' ? 'member.issued' : ($status === 'pending' ? 'member.reserved' : 'status.status');
    page_header(t($title));
    ?>
    <div class="fd-workspace">
      <header class="fd-work-head"><div>
        <p class="fd-work-kicker"><?= h(t($title)) ?></p><h1><bdi><?= h((string)$owned['name']) ?></bdi></h1>
      </div><span class="vc-pill <?= member_status_class($status) ?>"><?= h(status_text($status)) ?></span></header>
      <section class="fd-work-panel fd-receipt">
        <h2><?= h(t('status.status')) ?></h2>
        <p><?= h(t($needsOperator ? 'instant.reconcile' : ($status === 'pending' ? 'member.receipt_pending' : ($status === 'active' ? 'member.receipt_active' : 'member.receipt_other')))) ?></p>
        <dl class="fd-work-facts"><div><dt><?= h(t('manage.code_label')) ?></dt><dd><code><?= h((string)$owned['request_code']) ?></code></dd></div></dl>
        <?php if ($records !== []): ?><h3><?= h(t('manage.records_on_file')) ?></h3>
          <pre class="wrap code-block"><?= h(implode("\n", record_zone_lines($records, (string)$owned['name']))) ?></pre><?php endif; ?>
        <?php if ($status === 'pending' && !$needsOperator): ?>
          <form method="post" action="<?= h(url('account/new-domain.php')) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= $doneId ?>">
            <button type="submit" class="btn btn-primary"><?= h(t('member.retry_publish')) ?></button>
          </form>
        <?php endif; ?>
        <div class="fd-work-actions">
          <a class="btn btn-outline" href="<?= h(url('account/manage.php?id=' . $doneId)) ?>"><?= h(t('manage.heading')) ?></a>
          <a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a>
          <a href="<?= h(url('account/new-domain.php')) ?>"><?= h(t('nav.request')) ?></a>
        </div>
      </section>
    </div>
    <?php
    page_footer();
    exit;
}

/* ------------------------------------------------------------------ POST */
$values = [
    'zone'  => strtolower(trim(post_scalar($_POST['zone'] ?? $_GET['zone'] ?? ''))),
    'label' => strtolower(trim(post_scalar($_POST['label'] ?? $_GET['label'] ?? $_GET['name'] ?? ''))),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? 'create');

    /* ---- a publish retry on a name this account already holds ---- */
    if ($action === 'retry') {
        $id    = (int)($_POST['id'] ?? 0);
        $owned = function_exists('user_domain') ? user_domain($user, $id) : null;
        if ($owned === null) {
            flash(t('val.save_error'), 'error');
            redirect(url('account/domains.php'));
        }
        $pub = instant_publish($id, (string)$owned['request_code']);
        if (!empty($pub['ok'])) {
            flash(t('member.receipt_active'), 'ok');
        } elseif (($pub['kind'] ?? '') === 'reconcile') {
            flash((string)$pub['error'], 'info');
        } else {
            $pubError = (string)$pub['error'];
            flash(instant_error_prefix_forbidden($pubError)
                ? t('member.prefix_refused')
                : t('member.publish_error', instant_short_error($pubError)), 'error');
        }
        redirect(url('account/new-domain.php?done=' . $id));
    }

    /* ---- a dry run: only answer whether the name looks free ---- */
    if ($action === 'check') {
        $errors = [];
        if ($values['zone'] === '' || !isset($zones[$values['zone']])) {
            $errors[] = t('val.zone_choose');
        }
        $label = $values['zone'] !== '' ? normalize_label($values['label'], $values['zone']) : '';
        if ($label === '') {
            $errors[] = t('val.name_required');
        } elseif (!valid_label($label)) {
            $errors[] = t('val.name_invalid');
        } elseif (strlen($label) < max(1, (int)setting('min_label_length', '2')) || strlen($label) > 63) {
            $errors[] = t('val.name_length');
        } elseif (in_array($label, reserved_labels(), true)
            || (reserved_table_ready() && reserved_name_is_listed($values['zone'], $label))) {
            $errors[] = t('val.name_reserved', $label);
        } elseif (in_array($label, forbidden_prefixes(), true)) {
            $errors[] = t('val.name_forbidden', $label);
        }
        if ($errors === []) {
            $fqdn = $label . '.' . $values['zone'];
            $existing = db_one('SELECT * FROM domains WHERE name = ? LIMIT 1', [$fqdn]);
            if ($existing !== null && (!in_array($existing['status'], ['rejected', 'deleted'], true)
                || !empty($existing['provider_owned']) || trim((string)($existing['provider_ref'] ?? '')) !== '')) {
                $errors[] = t('val.name_taken', $fqdn);
            } else {
                try {
                    $probe = publish_name_available($values['zone'], $fqdn);
                } catch (Throwable $e) {
                    $probe = ['ok' => false, 'available' => null, 'reason' => $e->getMessage()];
                }
                if (!empty($probe['ok']) && ($probe['available'] ?? null) === false) {
                    $errors[] = t('val.name_taken', $fqdn);
                } elseif (!empty($probe['ok']) && ($probe['available'] ?? null) === true) {
                    $notice = t('member.available', $fqdn);
                } else {
                    $notice = t('member.check_unknown');
                }
            }
        }
        if ($errors !== []) {
            $error = implode(' ', $errors);
        }
        $values['label'] = $label !== '' ? $label : $values['label'];
    } elseif ($action === 'create') {
        if (!$instantOn) {
            $error = t('member.no_suffix');
        } elseif (trim((string)($_POST['website'] ?? '')) !== '') {
            $error = t('val.spam');
        } elseif (!isset($_POST['policy'])) {
            $error = t('val.policy_required');
        } else {
            $errors = [];
            $validated = instant_validate_new($_POST, $user, $zones, $errors);
            if ($errors !== []) {
                $error = implode(' ', $errors);
            } else {
                $reserved = instant_reserve($user, $validated);
                if (empty($reserved['ok'])) {
                    $error = (string)$reserved['error'];
                } else {
                    $domainId = (int)$reserved['domain_id'];
                    // Older installations returned only the ID. Never derive the expected
                    // generation from the browser or start a retry for another holder.
                    $generation = (string)($reserved['request_code'] ?? '');
                    if ($generation === '') {
                        $justReserved = user_domain($user, $domainId);
                        if ($justReserved === null || (string)$justReserved['name'] !== (string)$validated['name']) {
                            flash(t('account.manage_not_found'), 'error');
                            redirect(url('account/domains.php'));
                        }
                        $generation = (string)$justReserved['request_code'];
                    }
                    $pub = instant_publish($domainId, $generation);
                    if (!empty($pub['ok'])) {
                        log_action('instant_registration', 'domain', $domainId, (string)$validated['name'] . ' from ' . client_ip());
                        flash(t('member.issued_name', (string)$validated['name']), 'ok');
                        redirect(url('account/new-domain.php?done=' . $domainId));
                    }
                    if (($pub['kind'] ?? '') === 'reconcile') {
                        flash((string)$pub['error'], 'info');
                        redirect(url('account/new-domain.php?done=' . $domainId));
                    }
                    if ((string)($pub['kind'] ?? '') === 'conflict') {
                        $pubError = (string)$pub['error'];
                        $error = instant_error_prefix_forbidden($pubError)
                            ? t('member.prefix_refused')
                            : t('member.publish_error', instant_short_error($pubError));
                    } else {
                        /* The name is reserved; the publish step will be retried from the status page. */
                        flash(t('member.publish_error', instant_short_error((string)$pub['error'])), 'error');
                        redirect(url('account/new-domain.php?done=' . $domainId));
                    }
                }
            }
        }
    }
} else {
    /* Prefill from the query string; a label that normalises to nothing stays empty. */
    if ($values['zone'] === '' && $zones !== []) {
        $first = array_keys($zones);
        $values['zone'] = (string)$first[0];
    }
    if ($values['zone'] !== '' && isset($zones[$values['zone']])) {
        $values['label'] = normalize_label($values['label'], $values['zone']);
    }
}

/* ------------------------------------------------------------------ render */
page_header(t('nav.request'));
$rows = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($_POST['new_value'] ?? null)) {
    // Keep the actual row positions, including an empty first row, after a dry run.
    $types = is_array($_POST['new_type'] ?? null) ? $_POST['new_type'] : [];
    for ($i = 0; $i < 4; $i++) {
        $rows[] = ['type' => post_scalar($types[$i] ?? 'A'), 'value' => post_scalar($_POST['new_value'][$i] ?? '')];
    }
} else {
    $rows = array_fill(0, 4, ['type' => 'A', 'value' => '']);
}
$zoneName = isset($zones[$values['zone']]) ? $values['zone'] : '';
$groups = [];
$zoneNotes = [];
foreach ($zones as $name => $zone) {
    $owner = zone_public_owner((string)$name);
    $group = $owner === 'zerexa' ? 'Zerexa Domains' : (in_array($owner, ['dnshe', 'third_party'], true) ? 'DNSHE' : 'FreeDNS');
    $groups[$group][] = $name;
    if ($owner === 'zerexa' && ($hint = zerexa_zone_ui_note((string)$name)) !== '') {
        $zoneNotes[$name] = $hint;
    }
}
$quota = null;
try {
    $quota = quota_for_email((string)$user['email']);
} catch (Throwable $e) {
    // Missing optional quota data must not block a registration or imply unlimited access.
}
$zoneLimit = $zoneName === '' ? 0 : zone_max_domains_per_email($zones[$zoneName]);
?>
<div class="fd-workspace fd-registration">
  <header class="fd-work-head">
    <div><p class="fd-work-kicker"><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a></p>
      <h1><?= h(t('nav.request')) ?></h1>
      <p class="fd-work-hint"><?= h(t('member.registration_intro')) ?></p>
    </div>
  </header>
  <?php if ($zones === []): ?>
    <section class="fd-work-empty"><h2><?= h(t('member.no_suffix')) ?></h2>
      <p><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a>
        &middot; <a href="<?= h(url('doc.php')) ?>"><?= h(t('nav.doc')) ?></a></p>
    </section>
  <?php else: ?>
  <div class="fd-work-split">
  <form method="post" class="fd-registration-form" action="<?= h(url('account/new-domain.php')) ?>">
    <?= csrf_field() ?>
    <section class="fd-work-panel" aria-labelledby="choose-name">
      <p class="fd-work-index" aria-hidden="true">01 / 03</p>
      <h2 id="choose-name"><?= h(t('list.col_name')) ?></h2>
      <div class="fd-work-name-group">
        <label for="label"><?= h(t('ns.name')) ?>
          <input id="label" name="label" type="text" value="<?= h($values['label']) ?>" maxlength="63"
                 autocomplete="off" spellcheck="false" autocapitalize="none" required aria-describedby="name-hint"></label>
        <label for="zone"><?= h(t('ns.zone')) ?>
          <select name="zone" id="zone">
            <?php foreach ($groups as $group => $names): ?><optgroup label="<?= h($group) ?>">
              <?php foreach ($names as $name): ?><option value="<?= h((string)$name) ?>"<?= $name === $zoneName ? ' selected' : '' ?>>
                .<?= h((string)$name) ?></option><?php endforeach; ?>
            </optgroup><?php endforeach; ?>
          </select></label>
      </div>
      <p class="fd-work-hint" id="name-hint"><?= h(t('member.label_hint')) ?></p>
      <button class="btn btn-outline" type="submit" name="action" value="check" formnovalidate><?= h(t('member.check')) ?></button>
      <?php if (($_POST['action'] ?? '') === 'check' && ($error !== '' || $notice !== '')): ?>
        <p class="msg <?= $error !== '' ? 'error' : 'info' ?>" role="status"><?= h($error !== '' ? $error : $notice) ?></p>
      <?php endif; ?>
      <?php if ($zoneNotes !== []): ?>
        <details class="fd-work-details"><summary><?= h(t('member.suffix_notes')) ?></summary><dl>
          <?php foreach ($zoneNotes as $name => $hint): ?><dt><code>.<?= h((string)$name) ?></code></dt><dd><?= h($hint) ?></dd><?php endforeach; ?>
        </dl></details>
      <?php endif; ?>
    </section>
    <section class="fd-work-panel" aria-labelledby="initial-records">
      <p class="fd-work-index" aria-hidden="true">02 / 03</p>
      <h2 id="initial-records"><?= h(t('status.records')) ?></h2>
      <p class="fd-work-hint"><?= h(t('member.initial_records')) ?></p>
      <?php foreach ($rows as $i => $row): ?>
        <?php if ($i === 1): ?><details class="fd-work-details fd-extra-records"<?= count(array_filter(array_column(array_slice($rows, 1), 'value'), static fn($v) => $v !== '')) ? ' open' : '' ?>>
          <summary><?= h(t('member.more_rows')) ?></summary><?php endif; ?>
        <fieldset class="fd-record-card">
          <legend><?= h(t('member.row', $i + 1)) ?></legend>
          <div class="fd-record-grid fd-record-grid--initial">
            <label><?= h(t('manage.col_type')) ?>
              <select name="new_type[<?= $i ?>]">
                <?php foreach (['A','AAAA','CNAME','TXT'] as $type): ?><option value="<?= h($type) ?>"<?= $type === $row['type'] ? ' selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?>
              </select>
            </label>
            <input type="hidden" name="new_sub[<?= $i ?>]" value="">
            <label><?= h(t('manage.col_value')) ?>
              <input type="text" name="new_value[<?= $i ?>]" value="<?= h($row['value']) ?>" maxlength="255"
                     spellcheck="false" autocomplete="off" placeholder="<?= h(t('manage.value_placeholder')) ?>">
            </label>
          </div>
        </fieldset>
      <?php endforeach; ?>
      </details>
    </section>
    <section class="fd-work-panel" aria-labelledby="policy">
      <p class="fd-work-index" aria-hidden="true">03 / 03</p>
      <h2 id="policy"><?= h(t('request.policy_link')) ?></h2>
      <input type="text" name="website" value="" class="vc-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
      <p><label class="fd-work-check"><input type="checkbox" name="policy" value="1"<?= isset($_POST['policy']) ? ' checked' : '' ?> required>
        <?= t('request.policy_accept', '<a href="' . h(url('doc.php')) . '">' . h(t('request.policy_link')) . '</a>') ?></label></p>
      <?php if (($_POST['action'] ?? '') !== 'check' && $error !== ''): ?><p class="msg error" role="alert"><?= h($error) ?></p><?php endif; ?>
      <button type="submit" name="action" value="create" class="btn btn-primary"><?= h(t('request.submit')) ?></button>
    </section>
  </form>
  <aside class="fd-work-panel fd-registration-rail">
    <h2><?= h(t('shop.current')) ?></h2>
    <dl class="fd-work-facts">
      <div><dt><?= h(t('account.username')) ?></dt><dd><?= h((string)$user['username']) ?></dd></div>
      <div><dt><?= h(t('account.email')) ?></dt><dd><?= h((string)$user['email']) ?></dd></div>
      <?php if (is_array($quota)): ?><div><dt><?= h(t('account.my_domains')) ?></dt>
        <dd><?= h(!empty($quota['unlimited']) ? t('member.unlimited') : t('member.allowance', (int)$quota['used'], (int)$quota['limit'])) ?></dd></div><?php endif; ?>
      <?php if ($zoneLimit > 0): ?><div><dt><?= h(t('member.suffix_limit', $zoneName)) ?></dt><dd><?= $zoneLimit ?></dd></div><?php endif; ?>
      <?php if ($zoneName !== ''): ?><div><dt>DNS · <?= h($zoneName) ?></dt><dd><?= h(instant_provider_label($zoneName)) ?></dd></div><?php endif; ?>
    </dl>
    <p><a href="<?= h(url('domains.php')) ?>"><?= h(t('nav.domains')) ?></a> &middot; <a href="<?= h(url('whois.php')) ?>">WHOIS</a></p>
  </aside>
  </div>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
