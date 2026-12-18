<?php
declare(strict_types=1);

/**
 * freedns.my - console: the open platform, seen from the holder's side.
 *
 * Two things live here, and they are different questions:
 *   * the applications this holder wants to build ("my applications"): submitting one puts it in the queue for a
 *     human to approve, exactly like a listing on the partners page;
 *   * the applications this holder has signed in to ("connected"): who may read what, and a button that cuts it
 *     off - which revokes both the consent and every token that application holds for this account.
 *
 * A secret is shown once, at the moment the application is submitted, and never again.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$zh   = function_exists('lang') && is_zh();
$user = function_exists('current_user') ? current_user() : null;
if ($user === null) {
    // url() is required here: a bare relative path would be resolved against the current directory, and inside a
    // language wrapper (/zh/account/apps.php) that turns into /zh/account/account/login.php.
    redirect(url('account/login.php'));
}
if (function_exists('console_session_guard')) {
    console_session_guard($user, true);
}

$errors = [];
$fresh  = null;
$done   = '';
$userId = (int)$user['id'];
$ready  = function_exists('op_table_ready') && op_table_ready();
$merchantApp = function_exists('user_is_merchant') && user_is_merchant($user);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'submit') {
        $name    = trim((string)($_POST['name'] ?? ''));
        $contact = trim((string)($_POST['contact_email'] ?? ''));
        $home    = trim((string)($_POST['homepage'] ?? ''));
        $about   = trim((string)($_POST['description'] ?? ''));
        $scopes  = op_scopes_clean(implode(' ', (array)($_POST['scopes'] ?? [])));
        $public  = isset($_POST['is_public']) ? 1 : 0;

        if ($name === '' || mb_strlen($name) > 80) {
            $errors[] = $zh ? '请填写应用名称（80 字以内）。' : 'A name is needed (up to 80 characters).';
        }
        if (!valid_email_addr($contact)) {
            $errors[] = $zh ? '请填写有效的联系邮箱。' : 'A valid contact address is needed.';
        }
        if ($home !== '' && preg_match('#^https?://#i', $home) !== 1) {
            $errors[] = $zh ? '主页必须是以 http:// 或 https:// 开头的完整地址。' : 'The home page has to be a full URL.';
        }
        $clean = [];
        foreach (preg_split('/\r\n|\r|\n/', trim((string)($_POST['redirect_uris'] ?? ''))) ?: [] as $one) {
            $one = trim($one);
            if ($one === '') {
                continue;
            }
            if (preg_match('#^https://#i', $one) !== 1) {
                $errors[] = ($zh ? '回调地址必须使用 https：' : 'Every redirect address must use https://: ') . $one;
                continue;
            }
            $clean[] = $one;
        }
        if ($clean === []) {
            $errors[] = $zh ? '至少要填一个 https 回调地址。' : 'At least one https:// redirect address is required.';
        }
        if ($scopes === '') {
            $errors[] = $zh ? '至少勾选一个权限范围。' : 'Pick at least one scope.';
        }

        if ($errors === []) {
            $client = op_new_client();
            $status = $merchantApp ? 'approved' : 'pending';
            $decidedBy = $merchantApp ? 'merchant-auto' : null;
            $decidedAt = $merchantApp ? date('Y-m-d H:i:s') : null;
            $reviewNote = $merchantApp ? 'Auto-approved for merchant account' : null;
            db_query(
                'INSERT INTO oauth_apps (name, owner_user_id, contact_email, homepage, description, redirect_uris,
                    scopes, status, is_public, client_id, client_secret_hash, secret_hint, review_note,
                    decided_by, decided_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [$name, $userId, $contact, $home !== '' ? $home : null, $about !== '' ? $about : null,
                 implode("\n", $clean), $scopes, $status, $public, $client['client_id'],
                 $public === 1 ? null : $client['secret_hash'], $public === 1 ? null : $client['secret_hint'],
                 $reviewNote, $decidedBy, $decidedAt]
            );
            log_action(
                $merchantApp ? 'open_app_auto_approved' : 'open_app_request',
                'user', $userId,
                $name . ($merchantApp ? ' auto-approved for merchant' : ' submitted for review')
            );
            if ($public === 0) {
                $fresh = ['name' => $name, 'client_id' => $client['client_id'], 'secret' => $client['secret'],
                          'auto' => $merchantApp];
            } elseif ($merchantApp) {
                $done = $zh ? '应用已自动通过（商户账号），可以立即使用。' : 'Approved automatically for merchant accounts; ready to use.';
            } else {
                $done = $zh ? '已提交，等待站长审核。' : 'Submitted; the operator reviews it by hand.';
            }
        }
    }

    if ($action === 'disconnect') {
        $appId = (int)($_POST['id'] ?? 0);
        if ($appId > 0) {
            db_query('UPDATE oauth_consents SET revoked_at = NOW(), updated_at = NOW()
                      WHERE app_id = ? AND user_id = ? AND revoked_at IS NULL', [$appId, $userId]);
            db_query('UPDATE oauth_tokens SET revoked_at = NOW()
                      WHERE app_id = ? AND user_id = ? AND revoked_at IS NULL', [$appId, $userId]);
            db_query('UPDATE oauth_codes SET used_at = NOW()
                      WHERE app_id = ? AND user_id = ? AND used_at IS NULL', [$appId, $userId]);
            log_action('open_disconnect', 'user', $userId, 'disconnected application #' . $appId);
            flash($zh ? '已断开：它拿到的令牌立刻失效。' : 'Disconnected: every token it held for you is dead now.', 'ok');
            redirect(url('account/apps.php'));
        }
    }
}

$mine      = $ready ? op_apps_of_user($userId) : [];
$connected = [];
if ($ready) {
    try {
        $connected = db_all(
            'SELECT c.*, a.name AS app_name, a.client_id, a.homepage, a.status AS app_status
               FROM oauth_consents c
               JOIN oauth_apps a ON a.id = c.app_id
              WHERE c.user_id = ? AND c.revoked_at IS NULL
              ORDER BY c.updated_at DESC',
            [$userId]
        );
    } catch (Throwable $e) {
        $connected = [];
    }
}

page_header($zh ? '开放平台' : 'Open platform');
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($zh ? '开放平台' : 'Open platform') ?></h1>
    <p class="sub"><?= h($zh
      ? '让别的网站用「freedns.my 账号登录」，并读取你允许的域名、解析记录或邮箱。你的密码永远不会交给对方，授权也可以随时断开。'
      : 'Sign in to other sites with your freedns.my account, and let them read only the names, records or mailboxes you allow. Your password is never shared and access can be revoked here.') ?></p>
  </div>
  <div class="actions">
    <a class="btn btn-primary" href="<?= h(url('developers.php')) ?>"><?= h($zh ? '开发者文档' : 'Developer docs') ?></a>
  </div>
</div>

<?php if (!$ready): ?>
<div class="msg error"><?= $zh
    ? '开放平台的数据表还没建好，站长需要先导入 upgrade-openplatform.sql。'
    : 'The open platform tables are missing: the operator has to import upgrade-openplatform.sql first.' ?></div>
<?php endif; ?>

<?php if ($fresh !== null): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h(!empty($fresh['auto']) ? ($zh ? '应用已自动通过' : 'Application approved') : ($zh ? '应用已提交' : 'Application submitted')) ?></h2>
    <span class="vc-pill <?= !empty($fresh['auto']) ? 'vc-pill-ok' : 'vc-pill-warn' ?>"><?= h(!empty($fresh['auto']) ? ($zh ? '自动通过' : 'auto-approved') : ($zh ? '只显示一次' : 'shown once')) ?></span></div>
  <div class="vc-card-body">
    <?php if (!empty($fresh['auto'])): ?>
    <p><?= h($zh ? '这是商户账号，应用已自动通过审核，可以立即使用。' : 'This is a merchant account, so the application was approved automatically and can be used right away.') ?></p>
    <?php endif; ?>
    <p><strong><?= h($zh ? '请立刻复制 client_secret，关闭页面后就看不到了。' : 'Copy the client_secret now; it is not shown again after you leave this page.') ?></strong></p>
    <p><?= h($zh ? '应用' : 'Application') ?>: <strong><?= h($fresh['name']) ?></strong></p>
    <table class="data fd-secret-table">
      <tr><th>client_id</th><td><code><?= h($fresh['client_id']) ?></code></td></tr>
      <tr><th>client_secret</th><td><code><?= h($fresh['secret']) ?></code></td></tr>
    </table>
  </div>
</div>
<?php endif; ?>
<?php if ($done !== ''): ?><div class="msg ok"><?= h($done) ?></div><?php endif; ?>
<?= error_list($errors) ?>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($zh ? '已连接到你的账号' : 'Connected to your account') ?></h2>
    <span class="small"><?= count($connected) ?> <?= h($zh ? '个应用' : 'app(s)') ?></span></div>
  <div class="vc-card-body">
    <?php if ($connected === []): ?>
      <p class="vc-note"><?= h($zh ? '目前没有应用连接到你的账号。' : 'No application is connected to your account.') ?></p>
    <?php else: ?>
    <table>
      <tr>
        <th><?= h($zh ? '应用' : 'Application') ?></th>
        <th><?= h($zh ? '它能做什么' : 'What it may do') ?></th>
        <th><?= h($zh ? '授权时间' : 'Allowed') ?></th>
        <th></th>
      </tr>
      <?php foreach ($connected as $row): ?>
      <tr>
        <td>
          <strong><?= h((string)$row['app_name']) ?></strong>
          <?php if (trim((string)$row['homepage']) !== ''): ?>
          <div class="small"><a href="<?= h((string)$row['homepage']) ?>" rel="nofollow noopener" target="_blank"><?= h((string)$row['homepage']) ?></a></div>
          <?php endif; ?>
          <div class="small"><code><?= h((string)$row['client_id']) ?></code></div>
        </td>
        <td class="small"><?= h(op_scopes_text((string)$row['scopes'])) ?></td>
        <td class="small"><?= h((string)$row['updated_at']) ?></td>
        <td class="actions">
          <form method="post" action="<?= h(url('account/apps.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="disconnect">
            <input type="hidden" name="id" value="<?= (int)$row['app_id'] ?>">
            <input type="submit" class="btn btn-outline btn-sm" value="<?= h($zh ? '断开' : 'Disconnect') ?>">
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <p class="hint"><?= $zh
      ? '断开后，对方手里的令牌立刻失效；它下次想访问必须重新征求你的同意。'
      : 'Disconnecting kills its tokens immediately; it has to ask you again before it can read anything.' ?></p>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($zh ? '我的应用' : 'My applications') ?></h2>
    <span class="small"><?= $merchantApp ? ($zh ? '商户账号自动通过' : 'auto-approved for merchants') : ($zh ? '提交后由站长审核' : 'reviewed by the operator') ?></span></div>
  <div class="vc-card-body">
    <?php if ($mine === []): ?>
      <p class="vc-note"><?= h($zh ? '你还没有提交过应用。' : 'You have not submitted an application yet.') ?></p>
    <?php else: ?>
    <table>
      <tr><th><?= h($zh ? '名称' : 'Name') ?></th><th><?= h($zh ? '状态' : 'State') ?></th><th><?= h($zh ? '权限' : 'Scopes') ?></th><th><?= h($zh ? '备注' : 'Note') ?></th></tr>
      <?php foreach ($mine as $row): ?>
      <tr>
        <td><strong><?= h((string)$row['name']) ?></strong>
          <div class="small"><code><?= h((string)$row['client_id']) ?></code></div></td>
        <td><span class="vc-pill <?= (string)$row['status'] === 'approved' ? 'vc-pill-ok' : 'vc-pill-muted' ?>"><?= h((string)$row['status']) ?></span></td>
        <td class="small"><?= h(op_scopes_text((string)$row['scopes'])) ?></td>
        <td class="small"><?= h((string)($row['review_note'] ?? '')) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($zh ? '提交一个应用' : 'Submit an application') ?></h2>
    <a class="btn btn-outline btn-sm" href="<?= h(url('developers.php')) ?>"><?= h($zh ? '先读开发者文档' : 'Read the docs first') ?></a></div>
  <div class="vc-card-body">
    <p class="vc-note"><?= $zh
      ? ($merchantApp
          ? '商户账号提交后自动通过，立即生效；普通账号提交后由站长人工审核。条件不变：说明清楚用途、回调地址用 https、不索取不需要的权限。'
          : '提交后由站长人工审核（通常几天）。条件很简单：说明清楚用途、回调地址用 https、不索取不需要的权限。')
      : ($merchantApp
          ? 'Merchant applications are approved automatically and work immediately; ordinary accounts are reviewed by a human. The conditions are unchanged: say what it does, use https for the redirect address, and do not ask for scopes you do not need.'
          : 'A human reviews it (usually within days). The conditions are short: say what it does, use https for the redirect address, and do not ask for scopes you do not need.') ?></p>
    <?php if ($ready): ?>
    <form method="post" action="<?= h(url('account/apps.php')) ?>" class="fd-app-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="submit">
      <div class="fd-form-grid">
        <div class="vc-field">
          <label for="name"><?= h($zh ? '应用名称（授权页显示）' : 'Application name (shown on consent screen)') ?></label>
          <input type="text" id="name" name="name" maxlength="80" required>
        </div>
        <div class="vc-field">
          <label for="contact_email"><?= h($zh ? '联系邮箱' : 'Contact address') ?></label>
          <input type="text" id="contact_email" name="contact_email" maxlength="190" required>
        </div>
        <div class="vc-field">
          <label for="homepage"><?= h($zh ? '应用主页（可选）' : 'Home page (optional)') ?></label>
          <input type="text" id="homepage" name="homepage" maxlength="190" placeholder="https://">
        </div>
        <div class="vc-field">
          <label for="redirect_uris"><?= h($zh ? '回调地址（一行一个，https）' : 'Redirect addresses (one per line, https)') ?></label>
          <textarea id="redirect_uris" name="redirect_uris" rows="3" placeholder="https://myapp.example.org/oauth/freedns/callback" required></textarea>
        </div>
      </div>
      <div class="vc-field">
        <label for="description"><?= h($zh ? '用途说明（审核用）' : 'What it does (for the review)') ?></label>
        <textarea id="description" name="description" rows="3"></textarea>
      </div>

      <fieldset class="fd-scope-fieldset">
        <legend><?= h($zh ? '希望申请哪些权限' : 'Scopes you want to ask for') ?></legend>
        <div class="fd-scope-grid">
          <?php foreach (op_scopes() as $key => $label): ?>
          <label class="fd-scope-option">
            <input type="checkbox" name="scopes[]" value="<?= h($key) ?>">
            <span><code><?= h($key) ?></code><small><?= h($zh ? $label[1] : $label[0]) ?></small></span>
          </label>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <label class="fd-check-line"><input type="checkbox" name="is_public" value="1">
        <span><?= $zh ? '公共客户端（无密钥，仅 PKCE，适合手机 App 或纯前端）' : 'Public client (no secret: PKCE only, for a mobile or browser app)' ?></span></label>
      <p><input type="submit" class="btn btn-primary" value="<?= h($zh ? '提交审核' : 'Submit for review') ?>"></p>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($zh ? '给开发者的说明' : 'For developers') ?></h2>
    <a class="btn btn-primary btn-sm" href="<?= h(url('developers.php')) ?>"><?= h($zh ? '打开开发者文档' : 'Open developer docs') ?></a></div>
  <div class="vc-card-body">
    <p class="vc-note"><?= $zh
      ? '文档包含 OAuth 授权码 + PKCE 流程、令牌换取、各接口参数和错误码。'
      : 'The documentation covers the OAuth authorisation-code + PKCE flow, token exchange, every endpoint parameter and the error codes.' ?></p>
    <div class="fd-endpoint-list">
      <?php foreach (['/oauth/authorize.php','/oauth/token.php','/oauth/userinfo.php','/open/v1/domains.php','/open/v1/records.php','/open/v1/mailboxes.php','/open/v1/applications.php'] as $ep): ?>
        <code class="fd-endpoint"><?= h($ep) ?></code>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php
page_footer();
