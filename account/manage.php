<?php
declare(strict_types=1);

/**
 * freedns.my - console record manager for one name.
 *
 * Same rules as the old page: while a request is still pending the records are saved at once,
 * once the name is active a change is queued for review. The applicant is identified by the
 * console session instead of a request code.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = (string)($_POST['action'] ?? 'propose');
    $note   = trim((string)($_POST['applicant_note'] ?? ''));

    if ($fdDnsFrozen && in_array($action, ['propose', 'ns_apply', 'ns_clear', 'undelegate'], true)) {
        flash($fdZhDnsFrozen ?? (function_exists('is_zh') && is_zh()
            ? '该后缀的解析已冻结，只能查看，不能编辑。'
            : 'DNS is frozen for this suffix: it is view-only.'), 'error');
        redirect(url('account/manage.php?id=' . $id));
    }

    if ($action === 'renew') {
        $fdZhRenew = function_exists('is_zh') && is_zh();
        $fdRenewGate = domain_renewal_gate($domain ?? []);
        if ($fdRenewGate['reason'] === 'permanent') {
            flash(t('account.renewed_permanent'), 'info');
        } elseif (empty($fdRenewGate['ok']) && $fdRenewGate['reason'] === 'cooldown') {
            flash($fdZhRenew
                ? '每 ' . (int)renewal_interval_days() . ' 天只能手动续期一次；下次可续期：' . $fdRenewGate['next_at'] . '。'
                : 'Manual renewal is limited to once every ' . (int)renewal_interval_days() . ' days; next possible: ' . $fdRenewGate['next_at'] . '.',
                'info');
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
        $fdZhD = function_exists('is_zh') && is_zh();
        if ($domain === null) {
            flash($fdZhD ? '找不到这个域名。' : 'That domain was not found.', 'error');
        } elseif (empty($_POST['confirm_delete'])) {
            flash($fdZhD ? '请先勾选“我确认要删除这个域名”。' : 'Tick the confirmation box first.', 'error');
        } else {
            $deleted = domain_delete_execute($domain);
            if (!empty($deleted['ok'])) {
                flash($fdZhD ? '域名已删除。' : 'The domain has been deleted.', 'ok');
                redirect(url('account/domains.php'));
            }
            flash($deleted['error'] === 'provider'
                ? ($fdZhD ? '服务商拒绝删除：' . (string)$deleted['message']
                    : 'The provider refused the deletion: ' . (string)$deleted['message'])
                : ($fdZhD ? '当前不满足删除条件。' : 'The deletion conditions are not met yet.'),
                'error');
        }
        redirect(url('account/manage.php?id=' . (int)$id . '#delete-domain'));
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
        if ($pendingChange === null) {
            $errors[] = t('change.nothing_pending');
        } else {
            db_query('DELETE FROM change_requests WHERE id = ?', [(int)$pendingChange['id']]);
            log_action(
                'change_withdrawn',
                'domain',
                $id,
                (string)$domain['name'] . ': ' . (string)$user['username'] . ' withdrew change request '
                    . (int)$pendingChange['id']
            );
            flash(t('change.withdrawn'), 'ok');
            redirect(url('account/manage.php?id=' . $id));
        }
    }

    if ($action === 'propose') {
        $status     = (string)$domain['status'];
        // Record review is gone: an approved (active) name is edited directly, exactly like a
        // pending one. The queue below is kept only as a fallback for future use.
        $directEdit = in_array($status, ['pending', 'active'], true);
        $mayEdit    = in_array($status, ['pending', 'active'], true);

        if (!setting_bool('self_service', true)) {
            $errors[] = t('change.disabled');
        } elseif (ns_domain_delegated((int)$domain['id'])) {
            // The name uses its own name servers, so this registry must not touch its records.
            $errors[] = t('ns.read_only');
        } elseif (transfer_domain_locked((int)$domain['id'])) {
            // A transfer is running: the records stay untouched until it is done or expired.
            $errors[] = t('transfer.locked');
        } elseif (!$mayEdit) {
            $errors[] = t('change.not_editable', status_text($status));
        } else {
            $collected = collect_records_from_post(
                (string)$domain['name'],
                (string)$domain['zone'],
                max_records_per_domain((string)$domain['zone'])
            );
            $candidate = $collected['records'];
            foreach ($collected['errors'] as $error) {
                $errors[] = $error;
            }

            if ($errors === [] && $directEdit) {
                $pdo = db();
                try {
                    $pdo->beginTransaction();
                    db_query('SELECT id FROM domains WHERE id = ? FOR UPDATE', [$id]);
                    replace_records($id, $candidate);
                    db_query(
                        "INSERT INTO change_requests (domain_id, status, snapshot, applicant_note,
                            admin_note, submitted_at, submitted_ip, decided_at, decided_by)
                         VALUES (?, 'approved', ?, ?,
                            'Saved by the applicant while the request was still pending',
                            NOW(), ?, NOW(), 'applicant')",
                        [
                            $id,
                            change_snapshot_encode($candidate),
                            $note === '' ? null : limit_chars($note, 500),
                            client_ip(),
                        ]
                    );
                    $pdo->commit();
                    $liveRecords = domain_records($id);

                    /* Publish immediately: with record review gone there is no admin step left that
                     * would push the change, so the console does what admin/decision.php used to do. */
                    if ($status === 'active' && function_exists('publish_zone_ready')
                        && publish_zone_ready((string)$domain['zone'])) {
                        try {
                            $pubResult = publish_sync_domain(
                                $id,
                                (string)$domain['name'],
                                (string)$domain['zone'],
                                publish_records_of($liveRecords),
                                !empty($domain['proxied'])
                            );
                            if (empty($pubResult['ok'])) {
                                log_action('publish_failed', 'domain', $id,
                                    (string)$domain['name'] . ': '
                                    . substr((string)($pubResult['error'] ?? 'provider refused the update'), 0, 300));
                            }
                        } catch (Throwable $e) {
                            /* The records are saved; a publish failure must not undo that. The next
                             * reconcile run picks it up again. */
                            log_action('publish_failed', 'domain', $id,
                                (string)$domain['name'] . ': ' . $e->getMessage());
                        }
                    }
                    log_action(
                        'records_updated',
                        'domain',
                        $id,
                        (string)$domain['name'] . ': ' . (string)$user['username']
                            . ' updated the records of a pending request'
                    );
                    flash(t('change.updated_live'), 'ok');
                    redirect(url('account/manage.php?id=' . $id));
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $errors[] = t('change.save_error');
                }
            }

            if ($errors === [] && !$directEdit) {
                $pdo = db();
                try {
                    $pdo->beginTransaction();
                    db_query('SELECT id FROM domains WHERE id = ? FOR UPDATE', [$id]);
                    if ($pendingChange !== null) {
                        db_query('DELETE FROM change_requests WHERE id = ?', [(int)$pendingChange['id']]);
                    }
                    db_query(
                        "INSERT INTO change_requests (domain_id, status, snapshot, applicant_note,
                            submitted_at, submitted_ip)
                         VALUES (?, 'pending', ?, ?, NOW(), ?)",
                        [
                            $id,
                            change_snapshot_encode($candidate),
                            $note === '' ? null : limit_chars($note, 500),
                            client_ip(),
                        ]
                    );
                    $changeId = (int)$pdo->lastInsertId();
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $changeId = 0;
                    $errors[] = t('change.save_error');
                }

                if ($errors === []) {
                    $pendingChange = change_request_by_id($changeId);
                    log_action(
                        'change_submitted',
                        'domain',
                        $id,
                        (string)$domain['name'] . ': change request ' . $changeId . ' from '
                            . (string)$user['username']
                    );
                    if ($pendingChange !== null) {
                        notify_admin_new_change($domain, $pendingChange, $candidate);
                    }
                    $notice = t('manage.submitted_title');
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
        'ttl'   => (int)($record['ttl'] ?? default_ttl()),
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

page_header(t('account.manage_heading'));
$fdZhM = function_exists('lang') && is_zh();
$fdDom = $domainRow ?? ($domain ?? []);
$fdDomName = (string)($fdDom['name'] ?? '');
$fdDomStatus = (string)($fdDom['status'] ?? '');
$fdPill = match ($fdDomStatus) {
    'active'    => 'vc-pill-ok',
    'pending'   => 'vc-pill-warn',
    'rejected'  => 'vc-pill-err',
    default     => 'vc-pill-muted',
};
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($fdDomName !== '' ? $fdDomName : t('account.manage_heading')) ?></h1>
    <p class="sub">
      <?php if ($fdDomName !== ''): ?>
        <span class="vc-pill <?= $fdPill ?>"><?= h(status_text($fdDomStatus)) ?></span>
        &middot; <?= (int)($fdDom['record_count'] ?? 0) ?> <?= h($fdZhM ? '条记录' : 'record(s)') ?>
        &middot; <?= h(t('account.member_since')) ?>: <?= h(format_date((string)($fdDom['created_at'] ?? ''))) ?>
      <?php endif; ?>
      &middot; <a href="<?= h(url('account/domains.php')) ?>"><?= h($fdZhM ? '返回域名列表' : 'Back to my domains') ?></a>
    </p>
  </div>
  <?php if ($fdDomStatus === 'active'): ?>
  <a class="btn btn-outline" href="<?= h(url('account/nameservers.php?domain=' . (int)($fdDom['id'] ?? 0))) ?>">
    <?= h(t('ns.heading')) ?></a>
  <?php endif; ?>
</div>

<?php
/* Name servers, editable right here: the holder sees what the name really resolves through (the
 * suffix's provider pair, or a custom delegation) and can switch between the two without leaving the
 * DNS editor. */
$fdNsReady   = function_exists('ns_columns_ready') && ns_columns_ready();
$fdNsCustom  = $fdNsReady && ns_domain_delegated((int)($fdDom['id'] ?? 0));
$fdNsServers = $fdNsReady ? ns_effective_of_domain($fdDom) : [];
$fdNsCustomServers = $fdNsCustom ? ns_of_domain($fdDom) : [];
$fdNsProvider = function_exists('ns_zone_provider_label') ? ns_zone_provider_label((string)($fdDom['zone'] ?? '')) : '';
$fdNsIsZerexa = function_exists('zerexa_is_zone') && zerexa_is_zone((string)($fdDom['zone'] ?? ''));
$fdNsAllows  = $fdNsReady && ns_zone_allows((string)($fdDom['zone'] ?? '')) && $fdDomStatus === 'active'
    && !(function_exists('zone_dns_frozen') && zone_dns_frozen((string)($fdDom['zone'] ?? '')));
$fdNsZh      = function_exists('lang') && is_zh();
?>
<?php if ($fdNsReady): ?>
<div class="vc-card" id="nameservers">
  <div class="vc-card-head">
    <h3><?= h($fdNsZh ? '名称服务器' : 'Name servers') ?></h3>
    <span class="vc-pill <?= $fdNsCustom ? 'vc-pill-warn' : 'vc-pill-ok' ?>">
      <?= h($fdNsCustom ? ($fdNsZh ? '自定义委派' : 'Custom delegation') : ($fdNsZh ? '服务商默认' : 'Provider default')) ?></span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note">
      <?= h($fdNsZh
          ? '这个域名当前通过下面的名称服务器解析。' . ($fdNsProvider !== '' ? '后缀由 ' . $fdNsProvider . ' 提供 DNS。' : '')
            . ($fdNsCustom ? '自定义委派时解析记录由你自己的 DNS 服务负责。' : '')
          : 'The name currently resolves through the name servers below.'
            . ($fdNsProvider !== '' ? ' The suffix is served by ' . $fdNsProvider . '.' : '')
            . ($fdNsCustom ? ' With a custom delegation your own DNS service answers for it.' : '')) ?>
    </p>

    <?php if ($fdNsServers !== []): ?>
    <ul class="fd-ns-list fd-ns-list--inline">
      <?php foreach ($fdNsServers as $fdNsHost): ?>
      <li><code><?= h($fdNsHost) ?></code></li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <p class="vc-note"><?= h($fdNsZh
        ? '该服务商会自动分配名称服务器，这里没有固定的主机名可以显示。'
        : 'The provider assigns the name servers automatically; there is no fixed host name to show.') ?></p>
    <?php endif; ?>

    <?php if (!$fdNsAllows): ?>
      <p class="vc-note"><?= h($fdDomStatus !== 'active'
          ? ($fdNsZh ? '域名生效后才能修改名称服务器。' : 'Name servers can be changed once the name is active.')
          : ($fdNsZh ? '这个后缀不允许自定义名称服务器。' : 'This suffix does not allow custom name servers.')) ?></p>
    <?php else: ?>
      <?php if ($fdNsCustom): ?>
      <form method="post" action="<?= h(url('account/manage.php?id=' . (int)($fdDom['id'] ?? 0))) ?>" style="margin:10px 0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ns_clear">
        <input type="submit" class="btn btn-outline" value="<?= h($fdNsZh ? '恢复服务商默认名称服务器' : 'Restore the provider name servers') ?>">
      </form>
      <?php endif; ?>

      <details class="fd-ns-custom"<?= $fdNsCustom ? ' open' : '' ?>>
        <summary><?= h($fdNsZh ? '使用自定义名称服务器' : 'Use custom name servers') ?></summary>
        <form method="post" action="<?= h(url('account/manage.php?id=' . (int)($fdDom['id'] ?? 0))) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="ns_apply">
          <p class="vc-note"><?= h($fdNsZh
              ? ($fdNsIsZerexa
                  ? '填 2–4 个外部名称服务器主机名（如 Cloudflare 的名称服务器；名称服务器不能在本域名下面）。保存后解析记录会交给你的 DNS 服务，注册局不再代为解析；恢复默认后会自动重新发布控制台现有记录。'
                  : '填 2–4 个外部名称服务器主机名（如 Cloudflare 的名称服务器；名称服务器不能在本域名下面）。保存后解析记录会交给你的 DNS 服务，注册局不再代为解析（切回默认后需要重新填写记录）。')
              : 'Enter 2–4 external name-server host names (for example Cloudflare\'s; a name server cannot live under this name). Your own DNS service takes over the records; restore the default to come back' . ($fdNsIsZerexa ? ' (the console records are republished automatically).' : ' (records must be entered again).')) ?></p>
          <div class="fd-ns-grid">
            <?php for ($fdI = 0; $fdI < 4; $fdI++): ?>
            <input type="text" name="ns[]" maxlength="190" autocomplete="off"
                   value="<?= h((string)($fdNsCustomServers[$fdI] ?? '')) ?>"
                   placeholder="<?= h($fdI < 2 ? 'ns' . ($fdI + 1) . '.example.net' : ($fdNsZh ? '（可选）' : '(optional)')) ?>">
            <?php endfor; ?>
          </div>
          <p><input type="submit" class="btn btn-primary" value="<?= h($fdNsZh ? '保存名称服务器' : 'Save name servers') ?>"></p>
        </form>
      </details>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php $fdRenewGate = domain_renewal_gate($fdDom); ?>
<?php if (domain_is_renewable($fdDom)): ?>
<div class="vc-card">
  <div class="vc-card-head">
    <h3><?= h($fdZhM ? '续期' : 'Renewal') ?></h3>
    <span class="small"><?= h(renewal_state_text($fdDom, $fdZhM)) ?></span>
  </div>
  <div class="vc-card-body">
    <p class="vc-note"><?= h($fdZhM
        ? '续期免费，每次延长 ' . (int)renewal_days() . ' 天，每 ' . (int)renewal_interval_days() . ' 天可手动续期一次；到期前会发邮件提醒。到期未续会停止解析，'
          . (int)renewal_grace_days() . ' 天宽限期后删除。'
        : 'Renewal is free and extends the name by ' . (int)renewal_days() . ' days; one manual renewal is allowed every '
          . (int)renewal_interval_days() . ' days. Reminders are mailed before '
          . 'the expiry; an unrenewed name stops resolving and is deleted after '
          . (int)renewal_grace_days() . ' days of grace.') ?></p>
    <?php if ($fdRenewGate['ok'] === false && $fdRenewGate['reason'] === 'cooldown'): ?>
      <p class="vc-note"><strong><?= h($fdZhM ? '下次可续期：' : 'Next possible: ') ?><?= h((string)$fdRenewGate['next_at']) ?></strong></p>
    <?php endif; ?>
    <form method="post" action="<?= h(url('account/manage.php?id=' . (int)$fdDom['id'])) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="renew">
      <p><input type="submit" class="btn btn-primary" value="<?= h($fdZhM ? '免费续期 ' . (int)renewal_days() . ' 天' : 'Renew for free (' . (int)renewal_days() . ' days)') ?>"></p>
    </form>
  </div>
</div>
<?php else: ?>
<div class="vc-card">
  <div class="vc-card-body">
    <p><span class="vc-pill vc-pill-ok"><?= h($fdZhM ? '永久有效' : 'Permanent') ?></span>
      <?= h($fdZhM ? '这个域名不需要续期。' : 'This name never expires and needs no renewal.') ?></p>
    <form method="post" action="<?= h(url('account/manage.php?id=' . (int)$fdDom['id'])) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="renew">
      <p><input type="submit" class="btn btn-outline" value="<?= h($fdZhM ? '续期' : 'Renew') ?>"></p>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="vc-card">
  <div class="vc-card-head">
    <h3><?= t('manage.records_of', h($fdDomName)) ?></h3>
    <span class="small"><?= (int)($fdDom['record_count'] ?? 0) ?> <?= h($fdZhM ? '条' : 'record(s)') ?></span>
  </div>
  <div class="vc-card-body vc-record-editor">
<p>
<?= h(t('manage.name_label')) ?> <code><?= h((string)$domain['name']) ?></code> &middot;
<?= h(t('manage.code_label')) ?> <strong><?= h((string)$domain['request_code']) ?></strong> &middot;
<?= h(t('status.status')) ?> <?= h(status_text((string)$domain['status'])) ?> &middot;
<a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a>
</p>

<?= error_list($errors) ?>

<?php /* Delegation notice: a delegated name is answered elsewhere, so its records are read-only here. */ ?>
<?php $fdDelegatedNow = ($domain !== null && function_exists('ns_domain_delegated') && ns_domain_delegated((int)$domain['id'])); ?>
<?php if ($fdDelegatedNow): ?>
<?php $fdNsList = function_exists('ns_of_domain') ? ns_of_domain($domain) : []; ?>
<div class="msg error">
  <p><strong><?= h(t('ns.not_ours_title')) ?></strong></p>
  <p><?= h(t('ns.not_ours_body', $fdNsList === [] ? '—' : implode(', ', $fdNsList))) ?></p>
  <p class="small"><?= h(t('ns.not_ours_where')) ?></p>
  <form method="post" action="<?= h(url('account/manage.php?id=' . (int)$domain['id'])) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$domain['id'] ?>">
    <input type="hidden" name="action" value="undelegate">
    <p class="small"><?= h(ns_switch_warning_text((string)$domain['zone'])) ?></p>
    <p><input type="submit" value="<?= h(t('ns.switch_to_ours')) ?>"></p>
  </form>
</div>
<?php endif; ?>

<?php if ($notice !== ''): ?>
<div class="msg ok"><strong><?= h($notice) ?></strong></div>
<?php endif; ?>

<?php if ($pendingChange !== null): ?>
<div class="msg info">
  <?= t('manage.queued_notice', h((string)$pendingChange['submitted_at'])) ?>
  <form method="post" action="<?= h(url('account/manage.php?id=' . $id)) ?>" style="margin-top:.5em">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="withdraw">
    <input type="submit" value="<?= h(t('manage.withdraw_queued')) ?>">
  </form>
</div>
<?php endif; ?>

<?php if (!setting_bool('self_service', true)): ?>
<div class="msg error"><?= h(t('manage.disabled')) ?></div>
<?php elseif ($fdDnsFrozen): ?>
<div class="msg info"><strong><?= h(function_exists('is_zh') && is_zh() ? '解析已冻结' : 'DNS is frozen') ?></strong>
  <?= h(function_exists('is_zh') && is_zh()
      ? '该后缀已停止接受解析修改，你仍然可以查看现有记录，但不能新增、修改或删除。'
      : 'This suffix no longer accepts DNS changes. Existing records are visible, but cannot be added to, edited or removed.') ?></div>
<?php elseif (!in_array((string)$domain['status'], ['pending', 'active'], true)): ?>
<div class="msg error"><?= t('manage.not_editable', h(status_text((string)$domain['status']))) ?></div>
<?php else: ?>

<?php if ((string)$domain['status'] === 'pending'): ?>
<div class="msg info"><?= h(t('manage.pending_notice')) ?></div>
<?php else: ?>
<div class="msg info"><?= h(t('manage.active_notice')) ?></div>
<?php endif; ?>

<form method="post" action="<?= h(url('account/manage.php?id=' . $id)) ?>">
<?= csrf_field() ?>
<input type="hidden" name="id" value="<?= $id ?>">
<input type="hidden" name="action" value="propose">

<h3><?= t('manage.records_of', h((string)$domain['name'])) ?></h3>
<p class="hint"><?= t('manage.rows_hint') ?></p>

<table>
  <tr>
    <th>#</th>
    <th><?= h(t('manage.col_name')) ?></th>
    <th><?= h(t('manage.col_type')) ?></th>
    <th><?= h(t('manage.col_value')) ?></th>
    <th><?= h(t('manage.col_ttl')) ?></th>
    <th><?= h(t('manage.col_proxy')) ?></th>
    <th><?= h(t('manage.col_remove')) ?></th>
  </tr>
  <?php foreach ($editorRows as $index => $row): ?>
  <tr>
    <td><?= $index + 1 ?></td>
    <td>
      <input type="hidden" name="row_sub[]" value="<?= h((string)$row['sub']) ?>">
      <code><?= h(record_sub_display((string)$row['sub'])) ?></code>
    </td>
    <td>
      <select name="row_type[]">
        <?php foreach ($fdRecordTypes as $type): ?>
        <option value="<?= h($type) ?>"<?= strtoupper((string)$row['type']) === $type ? ' selected' : '' ?>>
          <?= h($type) ?>
        </option>
        <?php endforeach; ?>
      </select>
    </td>
    <td><input type="text" name="row_value[]" value="<?= h((string)$row['value']) ?>" maxlength="255"></td>
    <td><input type="text" name="row_ttl[<?= $index ?>]" value="<?= (int)($row['ttl'] ?? 0) ?>"
               maxlength="5" size="5" title="<?= h(t('rec.ttl_hint')) ?>"></td>
    <td><input type="checkbox" name="row_proxied[<?= $index ?>]" value="1"
               <?= empty($row['proxied']) ? '' : 'checked' ?>></td>
    <td><input type="checkbox" name="row_delete[]" value="<?= $index ?>"></td>
  </tr>
  <?php endforeach; ?>
  <?php for ($i = 0; $i < $blankRows; $i++): ?>
  <tr>
    <td><?= count($editorRows) + $i + 1 ?></td>
    <td><input type="text" name="new_sub[]" maxlength="63"
               placeholder="<?= h(t('manage.name_placeholder')) ?>"></td>
    <td>
      <select name="new_type[]">
        <?php foreach ($fdRecordTypes as $type): ?>
        <option value="<?= h($type) ?>"><?= h($type) ?></option>
        <?php endforeach; ?>
      </select>
    </td>
    <td><input type="text" name="new_value[]" maxlength="255"
               placeholder="<?= h(t('manage.value_placeholder')) ?>"></td>
    <td></td>
  </tr>
  <?php endfor; ?>
</table>
<p class="hint"><?= t('manage.limits', max_records_per_domain((string)$domain['zone'])) ?></p>

<label for="applicant_note"><?= h(t('manage.note_label')) ?></label>
<input type="text" id="applicant_note" name="applicant_note" value="<?= h($note) ?>" maxlength="500">

<p><input type="submit" value="<?= h(t('manage.submit')) ?>"></p>
</form>
  </div>
</div>
<?php endif; ?>

<h3><?= h(t('account.records_now')) ?></h3>
<pre class="wrap code-block"><?= h($liveRecords === []
    ? t('status.no_record')
    : implode("\n", record_zone_lines($liveRecords, (string)$domain['name']))) ?></pre>

<?php if ($pendingChange !== null): ?>
<h3><?= h(t('status.change_title')) ?></h3>
<p><?= t('status.change_text', h((string)$pendingChange['submitted_at'])) ?></p>
<pre class="wrap code-block"><?= h(implode("\n", record_zone_lines(
    change_snapshot_decode((string)$pendingChange['snapshot']),
    (string)$domain['name']
))) ?></pre>
<?php endif; ?>

<?php
if (function_exists('domain_delete_enabled') && domain_delete_enabled() && $fdDomStatus === 'active'):
    $fdDel = domain_delete_assess($fdDom);
    $fdDelReason = static function (string $code) use ($fdDel, $fdZhM): string {
        switch ($code) {
            case 'off':
                return $fdZhM ? '删除功能当前已关闭。' : 'Deletion is currently switched off.';
            case 'records':
                return $fdZhM
                    ? '这个域名还有 ' . (int)$fdDel['records'] . ' 条解析记录；先清空全部记录，并保持 6 个月无记录后才能删除。'
                    : 'This name still has ' . (int)$fdDel['records'] . ' record(s). Remove every record and keep the name empty for 6 months first.';
            case 'grace':
                return $fdZhM
                    ? '记录已清空，但无记录状态还不满 ' . (int)$fdDel['empty_days'] . ' 天（自 ' . $fdDel['empty_since']
                      . ' 起；最早可在 ' . $fdDel['allowed_at'] . ' 删除）。'
                    : 'The records are gone, but the empty period is shorter than ' . (int)$fdDel['empty_days']
                      . ' days (since ' . $fdDel['empty_since'] . '; the earliest deletion date is ' . $fdDel['allowed_at'] . ').';
            case 'timer':
                return $fdZhM
                    ? '还没有“无记录持续 6 个月”的计时数据，暂时不能删除。'
                    : 'The empty-period timer has not started yet, so the name cannot be deleted now.';
            case 'transfer':
                return $fdZhM
                    ? '这个域名在 FreeDns 账户之间发生过转让，按 DNSHE 规则不能删除。'
                    : 'This name was transferred between FreeDns accounts, so DNSHE does not allow its deletion.';
            case 'not_owned':
                return $fdZhM
                    ? '这个域名在 DNSHE 那边不是本站创建的，无法由本站删除。'
                    : 'The DNSHE record was not created by this registry, so it cannot be deleted from here.';
            case 'provider':
                return $fdZhM ? 'DNSHE API 当前不可用，暂时无法删除。' : 'The DNSHE API is unavailable right now; try later.';
            case 'status':
                return $fdZhM ? '只有生效中的域名可以删除。' : 'Only an active name can be deleted.';
            default:
                return $fdZhM ? '当前不满足删除条件。' : 'The deletion conditions are not met yet.';
        }
    };
?>
<div class="vc-card" id="delete-domain">
  <div class="vc-card-head">
    <h3><?= h($fdZhM ? '删除域名' : 'Delete this domain') ?></h3>
    <span class="vc-pill vc-pill-muted"><?= h($fdZhM ? '危险操作' : 'danger zone') ?></span>
  </div>
  <div class="vc-card-body">
    <?php if ($fdDel['ok']): ?>
      <p class="vc-note"><?= h($fdZhM
          ? '删除后这个域名会释放回可注册池，所有解析记录会从服务商移除，且无法恢复。'
          : 'Deleting releases the name back to the pool and removes its records at the provider; this cannot be undone.') ?></p>
      <form method="post" action="<?= h(url('account/manage.php?id=' . (int)$fdDom['id'])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete_domain">
        <p><label class="inline"><input type="checkbox" name="confirm_delete" value="1" required>
          <?= h($fdZhM ? '我确认要删除这个域名' : 'I confirm that I want to delete this domain') ?></label></p>
        <p><input type="submit" class="btn btn-danger" value="<?= h($fdZhM ? '删除域名' : 'Delete domain') ?>"></p>
      </form>
    <?php else: ?>
      <ul class="fd-ns-list">
        <?php foreach ($fdDel['reasons'] as $fdReason): ?>
          <li><?= h($fdDelReason((string)$fdReason)) ?></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($fdDel['dnshe']): ?>
      <p class="vc-note"><?= h($fdZhM
          ? 'DNSHE 规则：域名需要连续 6 个月没有解析记录，且从未在 FreeDns 账户之间转让，才能释放。'
          : 'DNSHE rule: a subdomain is released only after six months without records and only when it was never transferred between FreeDns accounts.') ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<p><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
<?php
page_footer();
