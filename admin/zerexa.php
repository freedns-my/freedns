<?php
declare(strict_types=1);

/**
 * freedns.my - back office: Zerexa Domains partner integration.
 *
 * One page for the partner side:
 *   * the API switch, the separate public-registration gate, partner id, API base and token (write-only);
 *   * importing the suffixes Zerexa advertises as zones;
 *   * a read-only connection test and the fj.kg lifetime ledger.
 *
 * The sign-in side ("Continue with Zerexa") lives on admin/zerexa-login.php.  No secret is ever
 * echoed back; leaving the token or secret field empty keeps the stored value.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Zerexa Domains');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = strtolower(trim((string)($_POST['action'] ?? '')));

    if ($action === 'save') {
        $enabled = isset($_POST['enabled']) ? '1' : '0';
        $registrationOpen = ($enabled === '1' && isset($_POST['registration_open'])) ? '1' : '0';
        $base    = trim((string)($_POST['base_url'] ?? ''));
        $partner = strtolower(trim((string)($_POST['partner_id'] ?? '')));
        $token   = trim((string)($_POST['token'] ?? ''));
        $once    = trim((string)($_POST['once_zones'] ?? ''));

        if ($base !== '' && preg_match('#^https?://#i', $base) !== 1) {
            $errors[] = $L('The API base must be a full http:// or https:// address.', 'API 地址必须是完整的 http:// 或 https:// 地址。');
        }
        if ($partner !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $partner) !== 1) {
            $errors[] = $L('Partner id: lower-case letters, digits and inner dashes (at most 32 characters).', '合作商 ID：小写字母、数字和中间短横线，最多 32 个字符。');
        }
        if ($errors === []) {
            set_setting('zerexa_enabled', $enabled);
            set_setting('zerexa_registration_open', $registrationOpen);
            set_setting('zerexa_api_base', $base !== '' ? rtrim($base, '/') : 'https://nic.fj.kg');
            set_setting('zerexa_partner_id', $partner !== '' ? $partner : 'freednsmy');
            set_setting('zerexa_once_zones', $once);
            if (!empty($_POST['clear_token'])) {
                set_setting('zerexa_token', '');
                log_action('zerexa_token_cleared', 'settings', null, 'Zerexa partner token cleared');
            } elseif ($token !== '') {
                set_setting('zerexa_token', $token);
                log_action('zerexa_token_saved', 'settings', null, 'Zerexa partner token updated');
            }
            // Keep the per-zone display limit in step with the once-list.
            try {
                foreach (zerexa_zones() as $zrow) {
                    $limit = zerexa_root_is_once((string)$zrow['name']) ? 1 : 0;
                    db_query('UPDATE zones SET max_domains_per_email = ?, updated_at = NOW() WHERE id = ?', [$limit, (int)$zrow['id']]);
                }
            } catch (Throwable $e) {
                // a missing provider column is reported elsewhere; settings are still saved
            }
            if (function_exists('zone_refresh')) {
                zone_refresh();
            }
            log_action('zerexa_saved', 'settings', null, 'Zerexa integration settings updated');
            flash($L('Saved. An empty token field was left unchanged.', '已保存。Token 留空表示不修改。'), 'ok');
            redirect('zerexa.php');
        }
    }

    if ($action === 'test') {
        $testEmail = (string)($admin['email'] ?? '');
        $check = zerexa_check($testEmail);
        if (!empty($check['ok'])) {
            $quota = is_array($check['quota'] ?? null) ? $check['quota'] : [];
            $detail = 'partner=' . (string)($check['partner'] ?? '')
                . ', suffixes=' . (int)($check['domains'] ?? 0)
                . ', test e-mail=' . (string)($check['email'] ?? '')
                . ', canRegister=' . (!empty($check['can']) ? 'yes' : 'no')
                . (isset($quota['unlimited']) ? ', quota=' . (!empty($quota['unlimited']) ? 'unlimited' : (string)($quota['remaining'] ?? '?')) : '');
            flash($L('Connection test passed: ', '连接测试通过：') . $detail, 'ok');
        } else {
            flash($L('Connection test failed: ', '连接测试失败：') . (string)($check['error'] ?? 'unknown error'), 'error');
        }
        log_action('zerexa_test', 'settings', null, empty($check['ok']) ? 'fail' : 'ok');
        redirect('zerexa.php');
    }

    if ($action === 'import') {
        $roots = isset($_POST['roots']) && is_array($_POST['roots']) ? array_map('strval', $_POST['roots']) : [];
        $res = zerexa_import_roots($roots);
        $bits = [];
        $bits[] = $L('imported ', '新增 ') . (int)($res['imported'] ?? 0);
        $bits[] = $L('updated ', '更新 ') . (int)($res['updated'] ?? 0);
        if (!empty($res['skipped'])) {
            $bits[] = $L(' skipped ', ' 跳过 ') . count((array)$res['skipped']);
        }
        if (!empty($res['errors'])) {
            $bits[] = $L(' errors: ', ' 错误：') . implode('; ', array_slice((array)$res['errors'], 0, 5));
        }
        flash(
            (!empty($res['ok']) ? $L('Suffix import finished: ', '后缀导入完成：') : $L('Suffix import had problems: ', '后缀导入有问题：')) . implode(', ', $bits),
            !empty($res['ok']) ? 'ok' : 'error'
        );
        log_action('zerexa_import', 'settings', null, 'imported=' . (int)($res['imported'] ?? 0) . ' updated=' . (int)($res['updated'] ?? 0));
        redirect('zerexa.php');
    }
}

$configured = zerexa_configured();
$enabled    = setting_bool('zerexa_enabled', false);
$registrationWanted = setting_bool('zerexa_registration_open', false);
$registrationEnabled = zerexa_registration_enabled();
$base       = zerexa_api_base();
$partner    = zerexa_partner_id();
$onceZones  = implode(', ', zerexa_once_zones());
$claims     = zerexa_once_claim_count();
$zones      = zerexa_zones();
$zonesByRoot = [];
foreach ($zones as $z) {
    $zonesByRoot[(string)$z['name']] = $z;
}

$available = zerexa_available_roots();
$roots = (array)($available['roots'] ?? []);

$claimsList = [];
if (zerexa_claims_ready()) {
    try {
        $claimsList = db_all(
            'SELECT g.*, u.username FROM zerexa_once_grants g LEFT JOIN users u ON u.id = g.user_id ORDER BY g.id DESC LIMIT 20'
        );
    } catch (Throwable $e) {
        $claimsList = [];
    }
}

page_header($L('Zerexa Domains', 'Zerexa 域名'));
?>
<h1><?= h($L('Zerexa Domains', 'Zerexa 域名')) ?></h1>

<p class="small">
  <?= h($L(
      'Registers Zerexa names through the partner API (/api/{partnerId}) and manages their DNS records through Zerexa DNS. '
      . 'Every Zerexa suffix other than fj.kg is unlimited and does not consume the ordinary FreeDNS quota; fj.kg is '
      . 'limited to one registration per FreeDNS account for life, even after deletion or rejection.',
      '通过合作商 API（/api/{partnerId}）注册 Zerexa 域名，并通过 Zerexa DNS 管理解析。除 fj.kg 外，其它 Zerexa 后缀不限量、'
      . '不占 FreeDNS 普通配额；fj.kg 每个 FreeDNS 账号终身只能注册一次，删除或被拒也不会恢复。'
  )) ?>
</p>
<p class="small">
  <a href="<?= h(url('admin/zerexa-login.php')) ?>"><?= h($L('Zerexa sign-in settings', 'Zerexa 登录设置')) ?></a> &middot;
  <a href="<?= h(url('admin/dns.php')) ?>"><?= h($L('DNS provider overview', 'DNS 服务商总览')) ?></a> &middot;
  <a href="<?= h(url('admin/zones.php')) ?>"><?= h($L('Zones', '后缀')) ?></a>
</p>

<?= error_list($errors) ?>

<div class="msg <?= $configured ? 'ok' : 'info' ?>">
  <strong><?= h($L('Partner status', '合作商状态')) ?>:</strong>
  <?= $enabled ? h($L('switch ON', '开关已开')) : h($L('switch OFF', '开关已关')) ?> &middot;
  <?= $configured ? h($L('token saved', 'Token 已保存')) : h($L('no token yet', '尚未填写 Token')) ?> &middot;
  <?= $registrationEnabled ? h($L('public registration OPEN', '公开注册已开放')) : h($L('public registration PAUSED', '公开注册已暂停')) ?> &middot;
  partner <code><?= h($partner) ?></code> &middot; base <code><?= h($base) ?></code>
  <?php if (!$configured): ?>
  <br><span class="err"><?= h($L('Without a token no Zerexa suffix is offered on the registration page, and the connection test will fail.', '没有 Token 时，注册页不会出现 Zerexa 后缀，连接测试也会失败。')) ?></span>
  <?php endif; ?>
  <?php if (!zerexa_provider_email_ready() || !zerexa_claims_ready()): ?>
  <br><span class="err"><?= h($L('Database columns/table are missing: import upgrade-zerexa.sql first.', '数据库缺少列/表：请先导入 upgrade-zerexa.sql。')) ?></span>
  <?php endif; ?>
</div>

<?php if ($enabled && $configured && !$registrationEnabled): ?>
<div class="msg info">
  <strong><?= h($L('Public registration is paused.', '公开注册已暂停。')) ?></strong>
  <?= h($L(
      'The partner API, record publishing, imported roots and existing requests remain configured, but no Zerexa suffix is offered to users for a new registration. Tick the registration switch below only after an end-to-end registration and DNS test succeeds.',
      '合作商 API、解析发布、已导入后缀及现有申请均保留，但不会向用户提供任何 Zerexa 新注册入口。请先完成端到端的注册与 DNS 验证，再勾选下方公开注册开关。'
  )) ?>
</div>
<?php endif; ?>

<h2><?= h($L('Partner API', '合作商 API')) ?></h2>
<form method="post" action="<?= h(url('admin/zerexa.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">

  <p>
    <label class="inline" for="enabled">
      <input type="checkbox" id="enabled" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
      <?= h($L('Enable the Zerexa partner API integration', '启用 Zerexa 合作商 API 接入')) ?>
    </label>
  </p>
  <p>
    <label class="inline" for="registration_open">
      <input type="checkbox" id="registration_open" name="registration_open" value="1"<?= $registrationWanted ? ' checked' : '' ?>>
      <?= h($L('Offer Zerexa suffixes for new registrations', '开放 Zerexa 后缀的新注册入口')) ?>
    </label>
    <span class="hint"><?= h($L(
        'Off by default. Turning it off hides every Zerexa suffix from registration immediately while keeping the API settings, imported suffixes and existing requests. Even when on, each suffix must also be open on its Zones setting.',
        '默认关闭。关闭后立即从所有注册入口隐藏 Zerexa 后缀，但保留 API 配置、已导入后缀及现有申请。即使打开，具体后缀仍需在「后缀」设置中为开放状态。'
    )) ?></span>
  </p>
  <p>
    <label for="base_url"><?= h($L('API base URL', 'API 地址')) ?></label>
    <input type="text" id="base_url" name="base_url" maxlength="190" value="<?= h($base) ?>" placeholder="https://nic.fj.kg">
  </p>
  <p>
    <label for="partner_id"><?= h($L('Partner ID', '合作商 ID')) ?></label>
    <input type="text" id="partner_id" name="partner_id" maxlength="32" value="<?= h($partner) ?>" placeholder="freednsmy">
    <span class="hint"><?= h($L('The {partnerId} in /api/{partnerId}/*.', '/api/{partnerId}/* 里的 {partnerId}。')) ?></span>
  </p>
  <p>
    <label for="token"><?= h($L('Partner Bearer token', '合作商 Bearer Token')) ?></label>
    <input type="password" id="token" name="token" maxlength="255" value="" autocomplete="new-password"
           placeholder="<?= $configured ? h($L('saved - leave blank to keep', '已保存 - 留空不修改')) : h($L('not set', '未设置')) ?>">
    <?php if ($configured): ?>
    <label class="inline"><input type="checkbox" name="clear_token" value="1"> <?= h($L('clear the stored token', '清除已保存的 Token')) ?></label>
    <?php endif; ?>
  </p>
  <p>
    <label for="once_zones"><?= h($L('Lifetime-one suffixes', '终身一次后缀')) ?></label>
    <input type="text" id="once_zones" name="once_zones" maxlength="190" value="<?= h($onceZones) ?>" placeholder="fj.kg">
    <span class="hint"><?= h($L('Comma-separated; each account may register only one name on these suffixes, ever. Everything else is unlimited.', '逗号分隔；这些后缀每个账号终身只能注册一个，其它后缀不限量。')) ?></span>
  </p>
  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<form method="post" action="<?= h(url('admin/zerexa.php')) ?>" style="margin: 1em 0">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="test">
  <input type="submit" value="<?= h($L('Test the connection (read-only)', '测试连接（只读）')) ?>">
  <span class="hint"><?= h($L('Reads /api/domains and the partner quota endpoint; creates nothing.', '只读取 /api/domains 和合作商配额接口，不会创建任何内容。')) ?></span>
</form>

<h2><?= h($L('Zerexa suffixes', 'Zerexa 后缀')) ?></h2>
<p class="small">
  <?= h($L(
      'The list comes from the public GET /api/domains endpoint. All advertised roots are checked by default; '
      . 'uncheck any you do not want to import or update. Single-label Handshake roots are supported too.',
      '列表来自公开的 GET /api/domains。默认勾选全部已公布后缀；不想导入/更新的请取消勾选。无点 Handshake 根同样支持。'
  )) ?>
</p>

<?php if (empty($available['ok'])): ?>
<div class="msg error"><?= h($L('Could not read the Zerexa suffix list: ', '读取 Zerexa 后缀列表失败：') . (string)($available['error'] ?? 'unknown error')) ?></div>
<?php elseif ($roots === []): ?>
<div class="msg info"><?= h($L('Zerexa returned no suffixes.', 'Zerexa 没有返回后缀。')) ?></div>
<?php else: ?>
<form method="post" action="<?= h(url('admin/zerexa.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="import">
  <table>
    <tr>
      <th><input type="checkbox" id="zerexa-check-all"<?= ' checked' ?>></th>
      <th><?= h($L('Suffix', '后缀')) ?></th>
      <th><?= h($L('Network / mode', '网络 / 模式')) ?></th>
      <th><?= h($L('Current zone', '当前后缀')) ?></th>
      <th><?= h($L('Note', '说明')) ?></th>
    </tr>
    <?php foreach ($roots as $r): ?>
    <?php
      $root = (string)$r['root'];
      $have = $zonesByRoot[$root] ?? null;
      $defaultChecked = true;
    ?>
    <tr>
      <td><input type="checkbox" name="roots[]" value="<?= h($root) ?>" class="zerexa-root-check"<?= $defaultChecked ? ' checked' : '' ?>></td>
      <td><code><?= h($root) ?></code></td>
      <td class="small"><?= h((string)($r['network'] ?: '-') . ' / ' . (string)($r['mode'] ?: '-')) ?></td>
      <td class="small">
        <?php if ($have !== null): ?>
          <span class="ok"><?= h($L('imported', '已导入')) ?></span>
          <?php if ((int)$have['is_open'] !== 1): ?>
            <?= h($L('closed', '关闭')) ?>
          <?php elseif (!$registrationEnabled): ?>
            <?= h($L('closed (public registration paused)', '关闭（公开注册已暂停）')) ?>
          <?php else: ?>
            <?= h($L('open', '开放')) ?>
          <?php endif; ?>
          <?php if (zerexa_root_is_once($root)): ?> &middot; <?= h($L('once per account', '每账号一次')) ?><?php endif; ?>
        <?php else: ?>
          <span class="hint"><?= h($L('not imported', '未导入')) ?></span>
        <?php endif; ?>
      </td>
      <td class="small">
        <?php if (!empty($r['third_party'])): ?><span class="vc-pill vc-pill-warn"><?= h($L('third-party', '第三方')) ?></span><?php endif; ?>
        <?php if (!empty($r['handshake'])): ?><span class="vc-pill vc-pill-muted">Handshake</span><?php endif; ?>
        <?php if ($root === 'fj.kg'): ?><span class="vc-pill vc-pill-ns"><?= h($L('lifetime limit 1', '终身限 1')) ?></span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p><button class="btn" type="submit"><?= h($L('Import / update selected suffixes', '导入 / 更新所选后缀')) ?></button></p>
  <p class="hint"><?= h($L(
      'Existing zones with another provider are never changed. Newly imported zones follow the public-registration switch: they stay closed while it is paused and open when it is on (per-zone flags still apply).',
      '已配置其它服务商的后缀不会被改动。新导入的后缀遵循公开注册总开关：暂停时保持关闭，开放时才会开放（仍受各后缀开关控制）。'
  )) ?></p>
</form>
<script>
(function () {
  var all = document.getElementById('zerexa-check-all');
  if (!all) { return; }
  var boxes = document.querySelectorAll('.zerexa-root-check');
  all.addEventListener('change', function () {
    boxes.forEach(function (b) { b.checked = all.checked; });
  });
})();
</script>
<?php endif; ?>

<h2><?= h($L('Imported Zerexa suffixes', '已导入的 Zerexa 后缀')) ?></h2>
<?php if ($zones === []): ?>
<p class="hint"><?= h($L('None yet - import some above.', '尚未导入。')) ?></p>
<?php else: ?>
<table>
  <tr><th><?= h($L('Suffix', '后缀')) ?></th><th><?= h($L('Open', '开放')) ?></th><th><?= h($L('Limit', '上限')) ?></th><th><?= h($L('Domain count', '域名数')) ?></th><th></th></tr>
  <?php foreach ($zones as $z): ?>
  <?php
    $count = 0;
    try {
        $count = (int)db_value('SELECT COUNT(*) FROM domains WHERE zone = ?', [(string)$z['name']], 0);
    } catch (Throwable $e) {
        $count = 0;
    }
  ?>
  <tr>
    <td><code><?= h((string)$z['name']) ?></code></td>
    <td><?php if ((int)$z['is_open'] !== 1): ?><span class="err">closed</span><?php elseif (!$registrationEnabled): ?><span class="err">paused</span><?php else: ?><span class="ok">open</span><?php endif; ?></td>
    <td><?= zerexa_root_is_once((string)$z['name']) ? h($L('1 per account, lifetime', '每账号终身 1 个')) : h($L('unlimited', '不限')) ?></td>
    <td><?= number_format($count) ?></td>
    <td><a href="<?= h(url('admin/dns.php')) ?>"><?= h($L('provider', '服务商')) ?></a> &middot; <a href="<?= h(url('admin/zones.php?edit=' . (int)$z['id'])) ?>"><?= h($L('edit', '编辑')) ?></a></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h($L('Lifetime claims', '终身名额记录')) ?></h2>
<p class="small">
  <?= h($L(
      'Total claims: ', '累计名额：'
  )) ?><strong><?= (int)$claims ?></strong>.
  <?= h($L('The table is append-only; deleting or rejecting the domain does not return the slot. A claim can only be removed directly in the database by the operator.', '该表只增不减；删除或被拒都不会返还名额，只有运维可直接在数据库移除。')) ?>
</p>
<?php if ($claimsList !== []): ?>
<table>
  <tr><th><?= h($L('When', '时间')) ?></th><th><?= h($L('Account', '账号')) ?></th><th><?= h($L('E-mail', '邮箱')) ?></th><th><?= h($L('Name', '域名')) ?></th></tr>
  <?php foreach ($claimsList as $c): ?>
  <tr>
    <td><?= h((string)$c['created_at']) ?></td>
    <td><?= h((string)($c['username'] ?? ('#' . (int)$c['user_id']))) ?></td>
    <td><?= h((string)$c['email']) ?></td>
    <td><code><?= h((string)$c['fqdn']) ?></code></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h($L('How registration works', '注册流程')) ?></h2>
<ol class="small">
  <li><?= h($L('The holder picks a Zerexa suffix on "Get a name"; the account e-mail is frozen into domains.provider_email.', '用户在「领一个域名」选择 Zerexa 后缀；账号邮箱会固定写入 domains.provider_email。')) ?></li>
  <li><?= h($L('The local row is reserved, the fj.kg claim (if applicable) is written in the same transaction, then Zerexa /register is called.', '先本地占位并在同一事务写入 fj.kg 名额（如适用），再调用 Zerexa /register。')) ?></li>
  <li><?= h($L('Records are reconciled against Zerexa DNS (create/delete) and read back to verify; the name becomes active only when that succeeds.', '随后对比 Zerexa DNS 记录做增删并回读校验；成功后才置为 active。')) ?></li>
  <li><?= h($L('Retries first ask /domain, so a timeout after a successful register never duplicates or rejects the name.', '重试会先查 /domain，因此注册成功但响应超时不会重复注册或被误判为冲突。')) ?></li>
</ol>
<?php
page_footer();
