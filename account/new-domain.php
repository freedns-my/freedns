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

fd_start_session();

$zh    = function_exists('is_zh') && is_zh();
$user  = function_exists('current_user') ? current_user() : null;
$error = '';
$notice = '';
$done  = 0;

/** Small helper: localise a pair. */
$txt = static function (string $zhText, string $enText) use ($zh): string {
    return $zh ? $zhText : $enText;
};

/* ------------------------------------------------------------------ guest */
if ($user === null) {
    $self = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), url('account/new-domain.php'));
    $_SESSION['after_user_login'] = $self;

    page_header($txt('领一个域名', 'Get a name'));
    echo '<p>' . h($txt('域名归属于控制台账号：先登录或注册一个账号，再回来选名字。', 'A name belongs to a console account. Sign in or create one, then come back and pick your name.')) . '</p>';
    echo '<div class="vc-card"><div class="vc-card-body">';
    echo '<p>' . h($txt('注册免费，只需要一个能收信的邮箱。', 'Registration is free and only needs a mailbox that works.')) . '</p>';
    echo '<p><a class="btn btn-primary" href="' . h(url('account/register.php')) . '">' . h($txt('创建账号', 'Create an account')) . '</a> ';
    echo '<a class="btn btn-outline" href="' . h(url('account/login.php')) . '">' . h(t('account.login_heading')) . '</a></p>';
    echo '<p class="small"><a href="' . h(url('doc.php')) . '">' . h(t('nav.doc')) . '</a> &middot; <a href="' . h(url('domains.php')) . '">' . h(t('nav.domains')) . '</a></p>';
    echo '</div></div>';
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
            flash($txt('验证邮件已重新发送。', 'The verification mail has been sent again.'), 'ok');
        } else {
            flash(t('account.resend_failed'), 'error');
        }
        redirect(url('account/new-domain.php'));
    }

    page_header($txt('先验证邮箱', 'Verify your e-mail first'));
    if (function_exists('fd_console_preview_active') && fd_console_preview_active()) {
        echo fd_console_preview_page_head($txt('先验证邮箱', 'Verify your e-mail first'));
    }
    echo '<div class="vc-card"><div class="vc-card-body">';
    echo '<p>' . h($txt('账号还差一步：打开注册时收到的验证邮件并点击链接。验证邮箱之后才能注册域名。', 'One step is missing: open the verification mail sent at registration and click the link. You can register a name only after the address is verified.')) . '</p>';
    echo '<form method="post" action="' . h(url('account/new-domain.php')) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="resend">'
        . '<p><input type="submit" class="btn btn-outline" value="' . h($txt('重新发送验证邮件', 'Send the verification mail again')) . '"></p></form>';
    echo '</div></div>';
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
    $status  = (string)$owned['status'];
    $failed  = $status !== 'active';
    $retryable = $status === 'pending';

    page_header($status === 'active' || $retryable
        ? $txt('域名已开通', 'Name issued')
        : $txt('域名状态', 'Name status'));
    echo '<div class="vc-page-head"><div class="vc-page-head-text">';
    echo '<h1>' . h((string)$owned['name']) . '</h1>';
    if ($retryable) {
        $statusLine = h($txt('名字已保留，但发布到 DNS 服务商时暂时失败。可以重试，或稍后由注册局自动重试。', 'The name is reserved, but publishing to the DNS provider failed for now. You can retry, or the registry will retry later.'));
    } elseif ($status === 'active') {
        $statusLine = h($txt('已在注册局生效。DNS 全球生效需要等待 TTL。', 'Issued at the registry. DNS takes effect worldwide after the TTL.'));
    } else {
        $statusLine = h($txt('这个域名当前是 ', 'This name is currently ') . strtoupper($status)
            . $txt(' 状态，不能在开通页重试发布。', '; it cannot be retried from this page.'));
    }
    echo '<p class="sub">' . $statusLine . '</p>';
    echo '</div><a class="btn btn-outline" href="' . h(url('account/domains.php')) . '">' . h($txt('我的域名', 'My domains')) . '</a></div>';

    echo '<div class="vc-card"><div class="vc-card-head"><h2>' . h($txt('状态', 'Status')) . '</h2></div><div class="vc-card-body">';
    echo '<table class="data"><tbody>';
    echo '<tr><th>' . h($txt('域名', 'Name')) . '</th><td class="mono">' . h((string)$owned['name']) . '</td></tr>';
    echo '<tr><th>Status</th><td><span class="vc-pill ' . ($status === 'active' ? 'vc-pill-ok' : 'vc-pill-warn') . '">' . h(strtoupper($status)) . '</span></td></tr>';
    echo '<tr><th>' . h($txt('申请编号', 'Request code')) . '</th><td class="mono">' . h((string)$owned['request_code']) . '</td></tr>';
    echo '</tbody></table>';
    echo '<p class="hint">' . h($txt('这个编号和注册邮箱仍可用于旧的 Manage records / Check a request 页面。', 'This code and the account e-mail still work on the old Manage records / Check a request pages.')) . '</p>';
    if (function_exists('record_zone_lines')) {
        $lines = record_zone_lines($records, (string)$owned['name']);
        if ($lines !== []) {
            echo '<pre class="code-block">' . h(implode("\n", $lines)) . '</pre>';
        }
    }
    if ($retryable) {
        echo '<form method="post" action="' . h(url('account/new-domain.php')) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="' . (int)$doneId . '">'
            . '<p><input type="submit" class="btn btn-primary" value="' . h($txt('重试发布', 'Retry publishing')) . '"></p></form>';
    }
    echo '<p><a class="btn btn-primary" href="' . h(url('account/manage.php?id=' . (int)$doneId)) . '">' . h($txt('管理解析记录', 'Manage records')) . '</a> ';
    echo '<a class="btn btn-outline" href="' . h(url('account/new-domain.php')) . '">' . h($txt('再领一个', 'Get another name')) . '</a></p>';
    echo '</div></div>';
    page_footer();
    exit;
}

/* ------------------------------------------------------------------ POST */
$values = [
    'zone'  => strtolower(trim((string)($_POST['zone'] ?? ($_GET['zone'] ?? '')))),
    'label' => strtolower(trim((string)($_POST['label'] ?? ($_GET['label'] ?? ($_GET['name'] ?? ''))))),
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
        $pub = instant_publish($id);
        if (!empty($pub['ok'])) {
            flash($txt('发布成功，域名已生效。', 'Published: the name is live.'), 'ok');
        } else {
            $pubError = (string)$pub['error'];
            flash(instant_error_prefix_forbidden($pubError)
                ? $txt('上游 DNS 不支持注册这个前缀，请换一个名字。', 'The upstream DNS does not allow this prefix; choose another name.')
                : $txt('发布仍然失败：', 'Publishing failed again: ') . instant_short_error($pubError), 'error');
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
        } elseif (in_array($label, forbidden_prefixes(), true)) {
            $errors[] = t('val.name_forbidden', $label);
        }
        if ($errors === []) {
            $fqdn = $label . '.' . $values['zone'];
            if (db_one("SELECT id FROM domains WHERE name = ? AND status NOT IN ('rejected','deleted') LIMIT 1", [$fqdn]) !== null) {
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
                    $notice = $txt('看起来可以注册：', 'Looks available: ') . $fqdn
                        . $txt('（服务商当前状态，最终以提交时的发布结果为准）', ' (current provider state; the publish result at submit time is final)');
                } else {
                    $notice = $txt('未能从服务商确认，仍可提交，以发布结果为准。', 'The provider could not confirm; you can still submit and the publish result is final.');
                }
            }
        }
        if ($errors !== []) {
            $error = implode(' ', $errors);
        }
        $values['label'] = $label !== '' ? $label : $values['label'];
    } elseif ($action === 'create') {
        if (!$instantOn) {
            $error = $txt('即时开通目前暂停，请稍后再试或联系注册局。', 'Instant registration is paused right now; try again later or contact the registry.');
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
                    $pub = instant_publish($domainId);
                    if (!empty($pub['ok'])) {
                        log_action('instant_registration', 'domain', $domainId, (string)$validated['name'] . ' from ' . client_ip());
                        flash($txt('域名已开通：', 'Name issued: ') . (string)$validated['name'], 'ok');
                        redirect(url('account/new-domain.php?done=' . $domainId));
                    }
                    if ((string)($pub['kind'] ?? '') === 'conflict') {
                        $pubError = (string)$pub['error'];
                        $error = instant_error_prefix_forbidden($pubError)
                            ? $txt('上游 DNS 不支持注册这个前缀，请换一个名字。', 'The upstream DNS does not allow this prefix; choose another name.')
                            : $txt('这个名字无法开通：', 'This name could not be issued: ') . instant_short_error($pubError)
                                . ' ' . $txt('可以换一个名字再试。', 'Try a different name.');
                    } else {
                        /* The name is reserved; the publish step will be retried from the status page. */
                        flash($txt('名字已保留，发布暂时失败：', 'The name is reserved; publishing failed for now: ') . instant_short_error((string)$pub['error']), 'error');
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
page_header($txt('领一个域名', 'Get a name'));

$rows = [];
if (function_exists('raw_records_from_post') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $rows = raw_records_from_post();
}
if ($rows === []) {
    $rows = [['sub' => '', 'type' => 'A', 'value' => '']];
}
while (count($rows) < 4) {
    $rows[] = ['sub' => '', 'type' => 'A', 'value' => ''];
}
$rows = array_slice($rows, 0, 4);

$zoneName = $values['zone'];
$provider = $zoneName !== '' ? instant_provider_label($zoneName) : '';
$isZerexaZone = $zoneName !== '' && function_exists('zerexa_is_zone') && zerexa_is_zone($zoneName);
$quotaNote = instant_quota_note($user);
$zoneLimit = 0;
if ($zoneName !== '' && isset($zones[$zoneName]) && function_exists('zone_max_domains_per_email')) {
    $zoneLimit = zone_max_domains_per_email($zones[$zoneName]);
}
?>
<div class="vc-page-head">
  <div class="vc-page-head-text">
    <h1><?= h($txt('领一个域名', 'Get a name')) ?></h1>
    <p class="sub"><?= h($txt('选一个后缀，填一个名字和它的解析记录，提交后立即开通。', 'Pick a suffix, type a name and its records; the name is live as soon as you submit.')) ?></p>
  </div>
  <a class="btn btn-outline" href="<?= h(url('account/domains.php')) ?>"><?= h($txt('我的域名', 'My domains')) ?></a>
</div>

<?php if ($error !== ''): ?>
<div class="msg error"><?= h($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
<div class="msg info"><?= h($notice) ?></div>
<?php endif; ?>

<div class="vc-two">
  <div>
    <form method="post" action="<?= h(url('account/new-domain.php')) ?>" class="vc-card vc-newdomain">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">

      <div class="vc-card-head"><h2><?= h($txt('名字', 'The name')) ?></h2></div>
      <div class="vc-card-body">
        <div class="vc-field vc-field-name">
          <label for="label"><?= h($txt('你想要的名字', 'The label you want')) ?></label>
          <div class="vc-input-group">
            <input id="label" name="label" type="text" value="<?= h((string)$values['label']) ?>"
                   maxlength="63" autocomplete="off" spellcheck="false" required
                   pattern="[A-Za-z0-9-]+" placeholder="yourname">
            <?php
              $zoneGroups = ['freedns' => '', 'dnshe' => '', 'zerexa' => ''];
              foreach ($zones as $name => $zone) {
                  $zoneOwner = function_exists('zone_public_owner') ? zone_public_owner((string)$name) : ((int)($zone['third_party'] ?? 0) === 1 ? 'third_party' : 'freedns');
                  $zoneTag = '';
                  if ($zoneOwner === 'zerexa') {
                      $zoneTag = ' [Zerexa]' . (function_exists('zerexa_root_is_once') && zerexa_root_is_once((string)$name)
                          ? $txt(' · 每账号限一次', ' · once per account') : '');
                  } elseif ($zoneOwner === 'third_party') {
                      $zoneTag = $txt(' [DNSHE 第三方]', ' [DNSHE third-party]');
                  } elseif ($zoneOwner === 'dnshe') {
                      $zoneTag = ' [DNSHE]';
                  }
                  $groupKey = $zoneOwner === 'zerexa' ? 'zerexa' : (($zoneOwner === 'dnshe' || $zoneOwner === 'third_party') ? 'dnshe' : 'freedns');
                  $zoneGroups[$groupKey] .= '<option value="' . h((string)$name) . '"' . ((string)$name === $zoneName ? ' selected' : '') . '>.' . h((string)$name) . h($zoneTag) . '</option>';
              }
              $zoneGroupTitles = [
                  'freedns' => $txt('FreeDNS 后缀', 'FreeDNS'),
                  'dnshe'   => $txt('DNSHE 后缀', 'DNSHE'),
                  'zerexa'  => $txt('Zerexa Domains 后缀', 'Zerexa Domains'),
              ];
            ?>
            <select name="zone" id="zone" aria-label="<?= h($txt('后缀', 'Suffix')) ?>">
              <?php foreach ($zoneGroups as $groupKey => $groupHtml): ?>
              <?php if ($groupHtml !== ''): ?>
              <optgroup label="<?= h($zoneGroupTitles[$groupKey]) ?>"><?= $groupHtml ?></optgroup>
              <?php endif; ?>
              <?php endforeach; ?>
            </select>
          </div>
          <p class="hint"><?= h($txt('只能是字母、数字和中间的短横线；提交后立即校验并开通。', 'Letters, digits and inner dashes only; it is checked and issued the moment you submit.')) ?></p>
          <div id="availability" class="vc-availability" aria-live="polite"></div>
        </div>
      </div>

      <div class="vc-card-head"><h2><?= h($txt('解析记录', 'DNS records')) ?></h2></div>
      <div class="vc-card-body">
        <p class="hint"><?= h($txt('至少一条 A / AAAA / CNAME 记录，TXT 可选。开通后可以在控制台随时修改，立即生效。', 'At least one A / AAAA / CNAME record; TXT is optional. After the name is issued you can change records in the console, and changes apply immediately.')) ?></p>
        <table class="data">
          <thead><tr><th><?= h($txt('类型', 'Type')) ?></th><th><?= h($txt('值', 'Value')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($rows as $i => $row): ?>
            <tr>
              <td>
                <select name="new_type[<?= (int)$i ?>]">
                  <?php foreach (['A', 'AAAA', 'CNAME', 'TXT'] as $type): ?>
                  <option value="<?= h($type) ?>"<?= strtoupper((string)($row['type'] ?? 'A')) === $type ? ' selected' : '' ?>><?= h($type) ?></option>
                  <?php endforeach; ?>
                </select>
                <input type="hidden" name="new_sub[<?= (int)$i ?>]" value="">
              </td>
              <td><input type="text" name="new_value[<?= (int)$i ?>]" value="<?= h((string)($row['value'] ?? '')) ?>" maxlength="255" placeholder="<?= h($i === 0 ? '1.2.3.4' : '') ?>"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <input type="text" name="website" value="" class="vc-hp" tabindex="-1" autocomplete="off" aria-hidden="true">
        <p><label class="vc-check"><input type="checkbox" name="policy" value="1"<?= ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['policy']) ? ' checked' : '' ?>> <?= h($txt('我已阅读并同意注册政策。', 'I have read and agree to the registration policy.')) ?></label>
          <a class="small" href="<?= h(url('doc.php')) ?>"><?= h(t('nav.doc')) ?></a></p>
        <p>
          <input type="submit" class="btn btn-primary" value="<?= h($txt('立即开通', 'Issue it now')) ?>">
          <button type="submit" class="btn btn-outline" name="action" value="check"><?= h($txt('先检查一下', 'Check first')) ?></button>
        </p>
      </div>
    </form>
  </div>

  <aside class="vc-rail-card">
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('账号与名额', 'Account & allowance')) ?></h2></div>
      <div class="vc-card-body">
        <table class="data"><tbody>
          <tr><th><?= h($txt('账号', 'Account')) ?></th><td><?= h((string)($user['username'] ?? '')) ?></td></tr>
          <tr><th><?= h(t('account.email')) ?></th><td class="mono"><?= h((string)($user['email'] ?? '')) ?></td></tr>
          <?php if ($quotaNote !== ''): ?><tr><th><?= h($txt('名额', 'Allowance')) ?></th><td><?= h($quotaNote) ?></td></tr><?php endif; ?>
          <?php if ($zoneLimit > 0): ?><tr><th><?= h($txt('每个后缀上限', 'Per suffix')) ?></th><td><?= (int)$zoneLimit ?></td></tr><?php endif; ?>
          <?php if ($isZerexaZone): ?><tr><th>Zerexa</th><td><?= h($txt(
              'Zerexa 后缀不占用上面的本站名额；其它 Zerexa 后缀不限量，fj.kg 每个账号终身限 1 个（删除或被拒也不恢复）。',
              'Zerexa suffixes do not consume the FreeDNS allowance above; every Zerexa suffix other than fj.kg is unlimited, and fj.kg is limited to one per account for life (not restored after deletion or rejection).'
          )) ?></td></tr><?php endif; ?>
          <?php if ($provider !== ''): ?><tr><th>DNS</th><td><?= h($provider) ?></td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($zones !== [] && array_filter(array_keys($zones), static fn($z) => function_exists('zerexa_is_zone') && zerexa_is_zone((string)$z)) !== []): ?>
        <p class="hint"><?= h($txt(
            'Zerexa 后缀不占用上表的本站名额；其它 Zerexa 后缀不限量，fj.kg 每个账号终身限 1 个（删除或被拒也不恢复）。',
            'Zerexa suffixes do not consume the FreeDNS allowance above; every Zerexa suffix except fj.kg is unlimited, and fj.kg is limited to one per account for life (not restored after deletion or rejection).'
        )) ?></p>
        <?php endif; ?>
        <p class="hint"><?= h($txt('开通后名字立即归到这个账号下，解析记录会同步到服务商。', 'Once issued the name belongs to this account and its records are pushed to the provider.')) ?></p>
        <p><a class="btn btn-outline btn-sm" href="<?= h(url('account/domains.php')) ?>"><?= h($txt('查看我的域名', 'See my names')) ?></a></p>
      </div>
    </div>
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('先看看别的', 'Looking around?')) ?></h2></div>
      <div class="vc-card-body">
        <p class="small"><a href="<?= h(url('domains.php')) ?>"><?= h(t('nav.domains')) ?></a> &middot;
          <a href="<?= h(url('doc.php')) ?>"><?= h(t('nav.doc')) ?></a> &middot;
          <a href="<?= h(url('whois.php')) ?>">WHOIS</a></p>
      </div>
    </div>
  </aside>
</div>

<?php if ($zones === []): ?>
<div class="msg info"><?= h($txt('目前没有可以即时开通的后缀。请稍后再看，或联系我们。', 'No suffix can be issued instantly at the moment. Check again later or contact us.')) ?></div>
<?php endif; ?>

<script>
(function () {
  var label = document.getElementById('label');
  var zone = document.getElementById('zone');
  var box = document.getElementById('availability');
  if (!label || !zone || !box) { return; }
  var timer = 0;
  function check() {
    var v = label.value.trim(), z = zone.value;
    if (v === '' || z === '') { box.textContent = ''; box.className = 'vc-availability'; return; }
    box.textContent = '…';
    box.className = 'vc-availability';
    fetch('<?= h((function_exists('app_base_url') ? rtrim(app_base_url(), '/') : '') . '/ajax/check-name.php') ?>?zone=' + encodeURIComponent(z) + '&label=' + encodeURIComponent(v) + '&lang=<?= h(function_exists('is_zh') && is_zh() ? 'zh' : 'en') ?>')
      .then(function (r) { return r.json(); })
      .then(function (data) {
        box.textContent = (data.message || '') + (data.via_label ? ' · ' + data.via_label : '') + (data.detail ? ' — ' + data.detail : '');
        box.className = 'vc-availability ' + (data.available ? 'is-ok' : 'is-err');
      })
      .catch(function () { box.textContent = ''; box.className = 'vc-availability'; });
  }
  function later() { clearTimeout(timer); timer = setTimeout(check, 420); }
  label.addEventListener('input', later);
  label.addEventListener('blur', check);
  zone.addEventListener('change', check);
})();
</script>
<?php
page_footer();
