<?php
declare(strict_types=1);

/**
 * freedns.my - console record manager for one name.
 *
 * Signed-in holders can edit pending records locally and request direct publication
 * for active names. A successful database write is not proof of publication.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';
member_workspace_assets();

fd_start_session();

$user = require_user();

$id      = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$domain  = user_domain($user, $id);

if ($domain === null) {
    page_header(t('account.manage_heading'));
    echo '<div class="msg error">' . h(t('account.manage_not_found')) . '</div>';
    echo '<p><a href="' . h(url('account/index.php')) . '">' . h(t('account.console_heading')) . '</a></p>';
    page_footer();
    exit;
}

$errors        = [];
$notice        = '';
$fdDnsFrozen   = $domain !== null && function_exists('zone_dns_frozen') && zone_dns_frozen((string)$domain['zone']);
$proposed      = null;
$liveRecords   = domain_records($id);
$pendingChange = pending_change_for_domain($id);
$note          = '';
$holdDraft = false;
$revision = member_record_revision($domain,$liveRecords,$pendingChange);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = post_scalar($_POST['action'] ?? 'propose');
    $note   = trim(post_scalar($_POST['applicant_note'] ?? ''));

    if ($fdDnsFrozen && in_array($action, ['propose', 'ns_apply', 'ns_clear', 'undelegate'], true)) {
        flash(t('member.frozen'), 'error');
        redirect(url('account/manage.php?id=' . $id));
    }

    if ($action === 'renew') {
        $fdRenewGate = domain_renewal_gate($domain ?? []);
        if (!in_array((string)$domain['status'], ['active', 'suspended'], true)) {
            flash(t('account.renewed_failed'), 'error');
        } elseif ($fdRenewGate['reason'] === 'permanent') {
            flash(t('account.renewed_permanent'), 'info');
        } elseif (empty($fdRenewGate['ok']) && $fdRenewGate['reason'] === 'cooldown') {
            flash(t('member.next_renewal', (string)$fdRenewGate['next_at']), 'info');
        } else {
            $renewed = renew_domain($domain ?? []);
            if (!empty($renewed['ok'])) {
                flash(t('account.renewed_ok', (string)$renewed['expires_at']), 'ok');
            } else {
                flash(t('account.renewed_failed'), 'error');
            }
        }
        redirect(url('account/manage.php?id=' . (int)$id));
    }

    if ($action === 'ns_apply' || $action === 'ns_clear') {
        if ($domain === null) {
            flash(t('val.ns_own'), 'error');
        } elseif ($action === 'ns_clear') {
            $result = ns_clear($domain);
            flash(!empty($result['ok']) ? ns_cleared_message((string)$domain['zone']) : (string)($result['error'] ?? t('val.save_error')),
                !empty($result['ok']) ? 'ok' : 'error');
        } else {
            $check = ns_validate(
                $domain,
                (array)($_POST['ns'] ?? [])
            );
            if (empty($check['ok'])) {
                flash((string)$check['error'], 'error');
            } else {
                $result = ns_apply($domain, (string)$check['nameservers']);
                flash(!empty($result['ok']) ? t('ns.applied') : (string)($result['error'] ?? t('val.save_error')),
                    !empty($result['ok']) ? 'ok' : 'error');
            }
        }
        redirect(url('account/manage.php?id=' . (int)$id));
    }

    if ($action === 'delete_domain') {
        if (post_scalar($_POST['confirm_delete'] ?? '') !== '1') {
            flash(t('member.delete_check'), 'error');
        } else {
            $deleted = domain_delete_execute($domain);
            if (!empty($deleted['ok'])) {
                flash(t('member.delete_done'), 'ok');
                redirect(url('account/domains.php'));
            }
            flash($deleted['error'] === 'provider'
                ? t('member.delete_refused', (string)$deleted['message']) : t('member.delete_denied'), 'error');
        }
        redirect(url('account/manage.php?id=' . $id . '#delete-domain'));
    }

    if ($action === 'undelegate') {
        /* Switch this name back to the registry's own DNS. The records the third party held are not copied;
         * the holder fills them in again, which is exactly what the notice on the page says. */
        if ($domain !== null) {
            $clear = ns_clear($domain);
            if (empty($clear['ok'])) {
                $errors[] = (string)($clear['error'] ?? 'could not switch');
            } else {
                flash(ns_cleared_message((string)$domain['zone']), 'ok');
                redirect(url('account/manage.php?id=' . (int)$domain['id']));
            }
        }
    }

    if ($action === 'withdraw') {
        $intent = post_scalar($_POST['withdraw_form'] ?? '');
        if ($pendingChange === null) {
            $errors[] = t('change.nothing_pending');
        } elseif (!member_take_edit_intent($intent,(int)$user['id'],$id,$revision . ':withdraw')) {
            $errors[] = t('instant.edit_changed');
        } else {
            $withdrawn = member_locked_domain($user,$id,static function (array $fresh) use ($revision,$pendingChange,$id): array {
                if (member_record_revision($fresh,domain_records($id),pending_change_for_domain($id)) !== $revision) {
                    return ['error'=>t('instant.edit_changed')];
                }
                $n = db_query("DELETE FROM change_requests WHERE id=? AND domain_id=? AND status='pending'
                    AND BINARY snapshot=?", [$pendingChange['id'],$id,$pendingChange['snapshot']])->rowCount();
                if ($n !== 1) { return ['error'=>t('change.nothing_pending')]; }
                log_action('change_withdrawn','domain',$id,'Holder withdrew change request ' . (int)$pendingChange['id']);
                return ['ok'=>true];
            });
            if (empty($withdrawn['ok'])) { $errors[] = $withdrawn['error']; }
            else {
                flash(t('change.withdrawn'), 'ok');
                redirect(url('account/manage.php?id=' . $id));
            }
        }
    }

    if ($action === 'propose') {
        $status = (string)$domain['status'];
        if (!member_take_edit_intent(post_scalar($_POST['edit_form'] ?? ''), (int)$user['id'], $id, $revision)) {
            $errors[] = t('instant.edit_changed');
            $holdDraft = true;
        } elseif (!setting_bool('self_service', true)) {
            $errors[] = t('change.disabled');
        } elseif (ns_domain_delegated($id)) {
            $errors[] = t('ns.read_only');
        } elseif (transfer_domain_locked($id)) {
            $errors[] = t('transfer.locked');
        } elseif (!in_array($status, ['pending','active'], true)) {
            $errors[] = t('change.not_editable', status_text($status));
        } else {
            $collected = collect_records_from_post((string)$domain['name'], (string)$domain['zone'],
                max_records_per_domain((string)$domain['zone']));
            $candidate = $collected['records'];
            $errors = array_merge($errors, $collected['errors']);
            if ($errors === []) {
                $managed = $status === 'active' && publish_provider((string)$domain['zone']) !== '';
                try {
                    if ($managed) {
                        // Same checked provider path as API/DDNS. A denied/uncertain replacement is never
                        // presented to another client as locally active, and this form dispatches only once.
                        $saved = !publish_zone_ready((string)$domain['zone'])
                            ? ['ok' => false, 'error' => 'provider_unavailable', 'message' => t('member.managed_off')]
                            : publish_record_edit($domain, $liveRecords, $candidate, false, $note);
                    } else {
                        // Pending registrations and explicitly manual suffixes have no provider to call.
                        $saved = member_locked_domain($user,$id,static function (array $fresh) use ($id,$revision,$candidate,$note): array {
                            $before = domain_records($id);
                            $pending = pending_change_for_domain($id);
                            if (member_record_revision($fresh,$before,$pending) !== $revision || !empty($fresh['delegated'])
                                || zone_dns_frozen((string)$fresh['zone'],true) || transfer_domain_locked($id)) {
                                return ['ok'=>false,'error'=>'changed','message'=>t('instant.edit_changed')];
                            }
                            replace_records($id,$candidate);
                            if ($pending !== null) {
                                db_query("DELETE FROM change_requests WHERE id=? AND domain_id=? AND status='pending'
                                    AND BINARY snapshot=?",[$pending['id'],$id,$pending['snapshot']]);
                            }
                            db_query("INSERT INTO change_requests(domain_id,status,snapshot,applicant_note,admin_note,
                                submitted_at,submitted_ip,decided_at,decided_by) VALUES(?,'approved',?,?,
                                'Saved by the authenticated domain holder',NOW(),?,NOW(),'applicant')",
                                [$id,change_snapshot_encode($candidate),$note === '' ? null : limit_chars($note,500),client_ip()]);
                            return ['ok'=>true];
                        });
                    }
                    if (empty($saved['ok'])) {
                        $errors[] = (string)($saved['message'] ?? $saved['error'] ?? t('change.save_error'));
                        $holdDraft = in_array($saved['error'] ?? '', ['changed','publish_uncertain'], true);
                    } else {
                        log_action('records_updated', 'domain', $id, (string)$domain['name'] . ': holder updated records');
                        flash(t($managed ? 'member.saved_published' : ($status === 'pending' ? 'member.saved_pending' : 'member.saved_manual')),
                            $managed ? 'ok' : 'info');
                        redirect(url('account/manage.php?id=' . $id));
                    }
                } catch (Throwable $e) {
                    $errors[] = t('change.save_error');
                    $holdDraft = true;
                }
            }
        }
    }
}

// A proposal that failed validation: show the submitted rows again so nothing is lost.
if ($errors !== [] && (string)($_POST['action'] ?? '') === 'propose') {
    $proposed = raw_records_from_post();
}
if ($proposed === null && $pendingChange !== null) {
    // Continue from the change that is already waiting.
    $proposed = change_snapshot_decode((string)$pendingChange['snapshot']);
}

$source     = $proposed === null ? $liveRecords : $proposed;
$editorRows = [];
foreach ($source as $record) {
    $editorRows[] = [
        'sub'   => (string)($record['sub'] ?? ''),
        'type'  => strtoupper((string)($record['type'] ?? 'A')),
        'value' => (string)($record['value'] ?? ''),
        'ttl'   => (string)($record['ttl'] ?? default_ttl()),
        'proxied' => (int)($record['proxied'] ?? 0),
    ];
}
$blankRows = max(3, 10 - count($editorRows));

/* Only offer the record types the suffix's provider really accepts.  Zerexa, for example, takes
 * A/AAAA/CNAME/TXT/MX/CAA/SRV but not PTR; saving a type it will refuse only fails later. */
$fdRecordTypes = record_types();
$fdProviderTypes = function_exists('zone_record_types') ? zone_record_types((string)$domain['zone']) : [];
if ($fdProviderTypes !== []) {
    $fdSupported = array_values(array_intersect($fdRecordTypes, $fdProviderTypes));
    if ($fdSupported !== []) {
        $fdRecordTypes = $fdSupported;
    }
}

$fdDom = $domain;
$fdDomName = (string)$domain['name'];
$fdDomStatus = (string)$domain['status'];
$formUrl = url('account/manage.php?id=' . $id);
$nsReady = ns_columns_ready();
$delegated = $nsReady && (int)($domain['delegated'] ?? 0) === 1;
$nsServers = $nsReady ? ns_effective_of_domain($domain) : [];
$nsCustom = $delegated ? ns_of_domain($domain) : [];
$nsAllows = $nsReady && !$fdDnsFrozen && $fdDomStatus === 'active' && ns_zone_allows((string)$domain['zone']);
$renew = domain_renewal_gate($domain);
$showDelete = domain_delete_enabled() && $fdDomStatus === 'active';
$editMessage = '';
if (!setting_bool('self_service', true)) {
    $editMessage = t('manage.disabled');
} elseif ($fdDnsFrozen) {
    $editMessage = t('member.frozen');
} elseif ($delegated) {
    $editMessage = t('ns.read_only');
} elseif (transfer_domain_locked($id)) {
    $editMessage = t('transfer.locked');
} elseif (!in_array($fdDomStatus, ['pending', 'active'], true)) {
    $editMessage = t('change.not_editable', status_text($fdDomStatus));
}
if ($holdDraft) {
    $editMessage = t('instant.edit_changed');
}
page_header(t('account.manage_heading'));
?>
<div class="fd-workspace fd-detail">
  <header class="fd-work-head">
    <div><p class="fd-work-kicker"><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a></p>
      <h1><bdi><?= h($fdDomName) ?></bdi></h1>
    </div>
    <span class="vc-pill <?= member_status_class($fdDomStatus) ?>"><?= h(status_text($fdDomStatus)) ?></span>
  </header>
  <?php if ($holdDraft && $proposed !== null): ?>
    <aside class="fd-work-panel"><h2><?= h(t('member.unsaved_draft')) ?></h2>
      <pre class="wrap code-block"><?= h((string)json_encode($proposed,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
      <a class="btn btn-outline" href="<?= h($formUrl . '#records') ?>"><?= h(t('member.open_current')) ?></a>
    </aside>
  <?php endif; ?>
  <dl class="fd-domain-overview">
    <div><dt><?= h(t('status.records')) ?></dt><dd><?= count($liveRecords) ?></dd></div>
    <div><dt><?= h(t('list.col_registered')) ?></dt><dd><?= h(format_date((string)$domain['created_at'])) ?></dd></div>
    <div><dt><?= h(t('member.renewal')) ?></dt><dd><?= h(member_expiry_text($domain)) ?></dd></div>
    <div><dt><?= h(t('manage.code_label')) ?></dt><dd><code><?= h((string)$domain['request_code']) ?></code></dd></div>
  </dl>
  <nav class="fd-work-tabs" aria-label="<?= h(t('account.manage_heading')) ?>">
    <a href="#records"><?= h(t('status.records')) ?></a>
    <?php if ($nsReady): ?><a href="#nameservers"><?= h(t('ns.heading')) ?></a><?php endif; ?>
    <a href="#renewal"><?= h(t('member.renewal')) ?></a>
    <a href="#snapshot"><?= h(t('manage.records_on_file')) ?></a>
    <?php if ($showDelete): ?><a href="#delete-domain"><?= h(t('member.delete')) ?></a><?php endif; ?>
  </nav>

  <section class="fd-work-panel" id="records" aria-labelledby="record-heading">
    <h2 id="record-heading"><?= h(t('manage.heading')) ?></h2>
    <?= error_list($errors) ?>
    <?php if ($notice !== ''): ?><p class="msg ok" role="status"><?= h($notice) ?></p><?php endif; ?>
    <?php if ($pendingChange !== null): ?>
    <div class="msg info">
      <?= t('manage.queued_notice', h((string)$pendingChange['submitted_at'])) ?>
      <form method="post" action="<?= h($formUrl) ?>">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="action" value="withdraw">
        <input type="hidden" name="withdraw_form" value="<?= h(member_edit_intent((int)$user['id'],$id,$revision . ':withdraw')) ?>">
        <button class="btn btn-outline" type="submit"><?= h(t('manage.withdraw_queued')) ?></button>
      </form>
    </div>
    <?php endif; ?>
    <?php if ($editMessage !== ''): ?>
      <p class="msg info"><?= h($editMessage) ?> <a href="#snapshot"><?= h(t('manage.records_on_file')) ?></a></p>
      <?php if ($delegated && $nsReady): ?><a href="#nameservers"><?= h(t('ns.servers')) ?></a><?php endif; ?>
    <?php else: ?>
    <p class="fd-work-hint"><?= h(t($fdDomStatus === 'pending' ? 'member.edit_pending' : (publish_provider((string)$domain['zone']) === '' ? 'member.manual_records' : 'member.edit_active'))) ?></p>
    <form method="post" action="<?= h($formUrl . '#records') ?>">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="propose">
      <input type="hidden" name="edit_form" value="<?= h(member_edit_intent((int)$user['id'],$id,$revision)) ?>">
      <?php foreach ($editorRows as $i => $row): ?>
      <fieldset class="fd-record-card">
        <legend><span class="fd-work-index"><?= sprintf('%02d', $i + 1) ?></span>
          <code><?= h(record_sub_display((string)$row['sub'])) ?></code></legend>
        <input type="hidden" name="row_sub[]" value="<?= h((string)$row['sub']) ?>">
        <div class="fd-record-grid">
          <label><?= h(t('manage.col_type')) ?>
            <select name="row_type[]">
              <?php foreach (array_unique(array_merge($fdRecordTypes, [$row['type']])) as $type): ?>
              <option value="<?= h($type) ?>"<?= $type === $row['type'] ? ' selected' : '' ?>><?= h($type) ?></option>
              <?php endforeach; ?>
            </select></label>
          <label><?= h(t('manage.col_value')) ?>
            <input type="text" name="row_value[]" value="<?= h($row['value']) ?>" maxlength="255" spellcheck="false"></label>
          <label><?= h(t('manage.col_ttl')) ?>
            <input type="text" name="row_ttl[<?= $i ?>]" value="<?= h((string)$row['ttl']) ?>" maxlength="5" aria-describedby="ttl-hint"></label>
        </div>
        <div class="fd-record-toggles">
          <label><input type="checkbox" name="row_proxied[<?= $i ?>]" value="1"<?= $row['proxied'] ? ' checked' : '' ?>> <?= h(t('manage.col_proxy')) ?></label>
          <label><input type="checkbox" name="row_delete[]" value="<?= $i ?>"> <?= h(t('manage.col_remove')) ?></label>
        </div>
      </fieldset>
      <?php endforeach; ?>
      <?php if ($editorRows !== []): ?><p class="fd-work-hint" id="ttl-hint"><?= h(t('rec.ttl_hint')) ?></p><?php endif; ?>

      <h3><?= h(t('manage.add_records')) ?></h3>
      <p class="fd-work-hint"><?= t('manage.rows_hint') ?></p>
      <?php for ($i = 0; $i < $blankRows; $i++): ?>
        <?php if ($i === 1): ?><details class="fd-work-details fd-extra-records"><summary><?= h(t('member.more_rows')) ?></summary><?php endif; ?>
        <fieldset class="fd-record-card">
          <legend><?= h(t('member.row', $i + 1)) ?></legend>
          <div class="fd-record-grid fd-record-grid--new">
            <label><?= h(t('manage.col_name')) ?><input type="text" name="new_sub[]" maxlength="63" spellcheck="false" placeholder="<?= h(t('manage.name_placeholder')) ?>"></label>
            <label><?= h(t('manage.col_type')) ?><select name="new_type[]">
              <?php foreach ($fdRecordTypes as $type): ?><option value="<?= h($type) ?>"><?= h($type) ?></option><?php endforeach; ?>
            </select></label>
            <label><?= h(t('manage.col_value')) ?><input type="text" name="new_value[]" maxlength="255" spellcheck="false" placeholder="<?= h(t('manage.value_placeholder')) ?>"></label>
          </div>
        </fieldset>
      <?php endfor; ?>
      <?php if ($blankRows > 1): ?></details><?php endif; ?>
      <p class="fd-work-hint"><?= h(t('member.limit', max_records_per_domain((string)$domain['zone']))) ?></p>
      <label for="applicant_note"><?= h(t('member.note')) ?></label>
      <input type="text" id="applicant_note" name="applicant_note" value="<?= h($note) ?>" maxlength="500">
      <p><button type="submit" class="btn btn-primary"><?= h(t('member.save_records')) ?></button></p>
    </form>
    <?php endif; ?>
  </section>

  <section class="fd-work-panel" id="snapshot" aria-labelledby="snapshot-heading">
    <h2 id="snapshot-heading"><?= h(t('manage.records_on_file')) ?></h2>
    <pre class="wrap code-block"><?= h($liveRecords === [] ? t('status.no_record') : implode("\n", record_zone_lines($liveRecords, $fdDomName))) ?></pre>
    <?php if ($pendingChange !== null): ?>
    <h3><?= h(t('status.change_title')) ?></h3>
    <p><?= t('status.change_text', h((string)$pendingChange['submitted_at'])) ?></p>
    <pre class="wrap code-block"><?= h(implode("\n", record_zone_lines(change_snapshot_decode((string)$pendingChange['snapshot']), $fdDomName))) ?></pre>
    <?php endif; ?>
  </section>

  <?php if ($nsReady): ?>
  <section class="fd-work-panel" id="nameservers" aria-labelledby="ns-heading">
    <h2 id="ns-heading"><?= h(t('ns.servers')) ?></h2>
    <p class="vc-pill <?= $delegated ? 'vc-pill-warn' : 'vc-pill-ok' ?>"><?= h(t($delegated ? 'ns.state_delegated' : 'ns.state_here')) ?></p>
    <?php if ($nsServers === []): ?><p class="fd-work-hint"><?= h(t('member.ns_auto')) ?></p>
    <?php else: ?><ul class="fd-work-hosts"><?php foreach ($nsServers as $host): ?><li><code><?= h($host) ?></code></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($delegated && !$fdDnsFrozen): ?>
      <form method="post" action="<?= h($formUrl . '#nameservers') ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="ns_clear">
        <p class="fd-work-hint"><?= h(ns_switch_warning_text((string)$domain['zone'])) ?></p>
        <button type="submit" class="btn btn-outline"><?= h(t('ns.clear')) ?></button>
      </form>
    <?php endif; ?>
    <?php if ($nsAllows): ?>
    <details class="fd-work-details"<?= $delegated ? ' open' : '' ?>>
      <summary><?= h(t('ns.open')) ?></summary>
      <form method="post" action="<?= h($formUrl . '#nameservers') ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="ns_apply">
        <p class="fd-work-hint"><?= h(t('ns.intro')) ?> <?= h(t('ns.glue_hint')) ?></p>
        <div class="fd-work-ns-fields">
          <?php for ($i = 0; $i < 4; $i++): ?>
          <label><?= h(t('ns.server', (string)($i + 1))) ?>
            <input type="text" name="ns[]" maxlength="190" value="<?= h((string)($nsCustom[$i] ?? '')) ?>"
                   autocomplete="off" spellcheck="false"<?= $i < 2 ? ' required' : '' ?>></label>
          <?php endfor; ?>
        </div>
        <button type="submit" class="btn btn-primary"><?= h(t('ns.apply')) ?></button>
      </form>
    </details>
    <?php else: ?><p class="fd-work-hint"><?= h(t($fdDnsFrozen ? 'member.frozen' : 'member.ns_unavailable')) ?></p><?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="fd-work-panel" id="renewal" aria-labelledby="renewal-heading">
    <h2 id="renewal-heading"><?= h(t('member.renewal')) ?></h2>
    <p><strong><?= h(member_expiry_text($domain)) ?></strong></p>
    <?php if (domain_is_renewable($domain)): ?>
    <p class="fd-work-hint"><?= h(t('member.renewal_terms', renewal_days(), renewal_interval_days(), renewal_grace_days())) ?></p>
    <?php if ($renew['ok'] && in_array($fdDomStatus, ['active','suspended'], true)): ?>
      <form method="post" action="<?= h($formUrl . '#renewal') ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="renew">
        <button type="submit" class="btn btn-outline"><?= h(t('member.renew')) ?></button>
      </form>
    <?php elseif ($renew['reason'] === 'cooldown'): ?><p><?= h(t('member.next_renewal', $renew['next_at'])) ?></p>
    <?php endif; endif; ?>
  </section>

<?php if ($showDelete):
    $fdDel = domain_delete_assess($fdDom);
    $explain = static function (string $reason) use ($fdDel): string {
        return match ($reason) {
            'off' => t('member.delete_off'),
            'records' => t('member.delete_records', (int)$fdDel['records'], (int)$fdDel['empty_days']),
            'grace' => t('member.delete_grace', (int)$fdDel['empty_days'], $fdDel['empty_since'], $fdDel['allowed_at']),
            'timer' => t('member.delete_timer'), 'transfer' => t('member.delete_transfer'),
            'not_owned' => t('member.delete_source'), 'provider' => t('member.delete_provider'),
            'status' => t('member.delete_status'), default => t('member.delete_denied'),
        };
    };
?>
<section class="fd-work-panel" id="delete-domain">
  <h2><?= h(t('member.delete')) ?></h2>
  <?php if ($fdDel['ok']): ?>
    <details class="fd-work-details"><summary><?= h(t('member.delete')) ?></summary>
      <p><?= h(t('member.delete_warn')) ?></p>
      <form method="post" action="<?= h($formUrl . '#delete-domain') ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_domain">
        <p><label class="fd-work-check"><input type="checkbox" name="confirm_delete" value="1" required>
          <?= h(t('member.delete_confirm')) ?></label></p>
        <button type="submit" class="btn btn-outline"><?= h(t('member.delete')) ?></button>
      </form>
    </details>
  <?php else: ?><ul><?php foreach ($fdDel['reasons'] as $why): ?><li><?= h($explain((string)$why)) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<p><a href="<?= h(url('account/domains.php')) ?>"><?= h(t('account.my_domains')) ?></a></p>
</div>
<?php
page_footer();
