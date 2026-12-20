<?php
declare(strict_types=1);

/**
 * freedns.my - back office: signing in with Zerexa Domains (OAuth 2.0, authorization code + PKCE).
 *
 * Zerexa is the OAuth provider. The operator registers an OAuth client for freedns.my at Zerexa,
 * with the exact redirect URI shown on this page, and pastes the client id and client secret here.
 *
 * Protocol notes confirmed against the Zerexa OpenAPI (see _work/zerexa-openapi.json in the planning
 * repository; to be re-checked with Zerexa before go-live):
 *   * GET  {issuer}/oauth/authorize  consent page; exact redirect_uri and PKCE S256 required;
 *   * POST {issuer}/oauth/token      documented as a JSON body; client authentication required when
 *                                   a client secret is configured;
 *   * GET  {issuer}/oauth/userinfo   returns sub + email/profile per granted scope.
 * The login client tries JSON with client_id/client_secret first, then JSON + HTTP Basic, then
 * form-urlencoded variants, and only retries when the answer was invalid_client.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

/* Normally loaded by inc/bootstrap.php; this guard keeps the page working during a staggered deploy. */
if (!function_exists('zerexa_login_configured')) {
    require_once dirname(__DIR__) . '/inc/zerexa-login.php';
}

$admin = require_admin();
require_owner('Zerexa sign-in');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$isHttpUrl = static function (string $url): bool {
    if ($url === '' || preg_match('/\s/', $url) === 1) {
        return false;
    }
    $parts = parse_url($url);

    return is_array($parts)
        && in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        && !empty($parts['host']);
};

$posted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower(trim((string)($_POST['action'] ?? '')));

    if ($action === 'save') {
        $posted = [
            'enabled'      => isset($_POST['enabled']) ? '1' : '0',
            'allow_signup' => isset($_POST['allow_signup']) ? '1' : '0',
            'client_id'    => trim((string)($_POST['client_id'] ?? '')),
            'client_secret' => trim((string)($_POST['client_secret'] ?? '')),
            'issuer'       => rtrim(trim((string)($_POST['issuer'] ?? '')), '/'),
            'redirect_uri' => trim((string)($_POST['redirect_uri'] ?? '')),
            'scopes'       => trim((string)($_POST['scopes'] ?? '')),
        ];

        if ($posted['issuer'] !== '' && !$isHttpUrl($posted['issuer'])) {
            $errors[] = $L(
                'The issuer must be an http(s) URL such as https://nic.fj.kg.',
                'Issuer 必须是 http(s) 地址，例如 https://nic.fj.kg。'
            );
        }
        if ($posted['redirect_uri'] !== '' && !$isHttpUrl($posted['redirect_uri'])) {
            $errors[] = $L(
                'The redirect URI must be an absolute http(s) URL.',
                '回调地址必须是完整的 http(s) 地址。'
            );
        }

        if ($errors === []) {
            set_setting('zerexa_login_enabled', $posted['enabled']);
            set_setting('zerexa_login_allow_signup', $posted['allow_signup']);
            set_setting('zerexa_login_client_id', $posted['client_id']);
            if ($posted['client_secret'] !== '') {
                set_setting('zerexa_login_client_secret', $posted['client_secret']);
            }
            set_setting('zerexa_login_issuer', $posted['issuer'] !== '' ? $posted['issuer'] : 'https://nic.fj.kg');
            set_setting('zerexa_login_redirect_uri', $posted['redirect_uri']);
            set_setting('zerexa_login_scopes', $posted['scopes'] !== '' ? $posted['scopes'] : 'openid profile email');

            log_action(
                'zerexa_login_saved',
                'settings',
                null,
                'Zerexa sign-in settings updated' . ($posted['client_secret'] !== '' ? ' (client secret replaced)' : '')
            );
            flash($L(
                'Saved. An empty secret field was left unchanged.',
                '已保存。密钥留空的不会覆盖原值。'
            ), 'ok');
            redirect('zerexa-login.php');
        }
    }

    if ($action === 'clear_secret') {
        set_setting('zerexa_login_client_secret', '');
        log_action('zerexa_login_secret_cleared', 'settings', null, 'Zerexa client secret cleared');
        flash($L('Client secret cleared.', 'client_secret 已清除。'), 'ok');
        redirect('zerexa-login.php');
    }

    if ($action === 'check') {
        $probe = zerexa_login_probe_authorize();
        if (!empty($probe['ok'])) {
            $where = $probe['status'] === 302 && $probe['location'] !== ''
                ? ' → ' . (function_exists('mb_substr') ? mb_substr($probe['location'], 0, 120) : substr($probe['location'], 0, 120))
                : '';
            log_action('zerexa_login_checked', 'settings', null, 'ok status=' . $probe['status'] . ' location=' . substr($probe['location'], 0, 160));
            flash($L(
                'Zerexa is reachable and accepted the client (HTTP ' . $probe['status'] . ').' . $where,
                'Zerexa 可达，client 已接受（HTTP ' . $probe['status'] . '）。' . $where
            ), 'ok');
            redirect('zerexa-login.php');
        }

        $detail = 'HTTP ' . $probe['status'];
        if ($probe['error_code'] !== '') {
            $detail .= ' · ' . $probe['error_code'];
        }
        if ($probe['error'] !== '') {
            $detail .= ' · ' . $probe['error'];
        }
        log_action(
            'zerexa_login_checked',
            'settings',
            null,
            'failed status=' . $probe['status'] . ' code=' . $probe['error_code'] . ' error=' . substr($probe['error'], 0, 160)
        );
        $errors[] = $L(
            'Zerexa check failed: ' . $detail . ' — register the client and the exact redirect URI at Zerexa first; 400 invalid_client means the client is unknown or the redirect URI differs.',
            'Zerexa 检查失败：' . $detail . ' —— 请先在 Zerexa 登记 client 与完全一致的 redirect URI；400 invalid_client 表示 client 未知或回调地址不一致。'
        );
    }
}

$columns    = zerexa_login_columns_ready();
$configured = zerexa_login_configured();
$enabled    = zerexa_login_enabled();
$allow      = zerexa_login_allow_signup();
$issuer     = zerexa_login_issuer();
$clientId   = zerexa_login_client_id();
$redirect   = zerexa_login_redirect_uri();
$scopes     = zerexa_login_scopes();
$secretSaved = zerexa_login_client_secret() !== '';

$linked = 0;
if ($columns) {
    try {
        $linked = (int)db_value("SELECT COUNT(*) FROM users WHERE zerexa_id IS NOT NULL AND zerexa_id <> ''", [], 0);
    } catch (Throwable $e) {
        $linked = 0;
    }
}

/* When a save failed validation, keep what the operator typed instead of silently reverting it. */
if (is_array($posted)) {
    $enabled     = $posted['enabled'] === '1';
    $allow       = $posted['allow_signup'] === '1';
    $clientId    = $posted['client_id'];
    $issuer      = $posted['issuer'] !== '' ? $posted['issuer'] : 'https://nic.fj.kg';
    $redirect    = $posted['redirect_uri'] !== '' ? $posted['redirect_uri'] : zerexa_login_redirect_uri();
    $scopes      = $posted['scopes'] !== '' ? $posted['scopes'] : 'openid profile email';
}

page_header($L('Zerexa sign-in', 'Zerexa 登录'));
?>
<h1><?= h($L('Zerexa sign-in', 'Zerexa 登录')) ?></h1>

<p class="small">
  <?= h($L(
      'OAuth 2.0 against Zerexa Domains (authorization code + PKCE S256). Register an OAuth client for freedns.my at Zerexa with the exact redirect URI below, then paste the client id and secret here. The first sign-in creates a local account; an existing account with the same verified e-mail is linked instead of duplicated.',
      '使用 Zerexa Domains 的 OAuth 2.0（授权码 + PKCE S256）。请先在 Zerexa 为 freedns.my 登记 OAuth client，回调地址必须与下面完全一致，然后把 client_id 与密钥填到这里。第一次登录会自动建号；同一已验证邮箱已有账号时直接绑定，不会重复建号。'
  )) ?>
</p>

<?= error_list($errors) ?>

<div class="msg <?= ($configured && $enabled && $columns) ? 'ok' : 'info' ?>">
  <?= ($configured && $enabled && $columns)
      ? h($L('Configured and switched on.', '已配置并启用。'))
      : h($L('Not fully configured yet: fill in the client id and secret, import the SQL, then switch it on.', '还没配置完整：请填写 client_id 与密钥、导入 SQL，然后勾选启用。')) ?>
  <?php if (!$columns): ?>
    <br><span class="err"><?= h($L('Missing columns: import upgrade-zerexa.sql first.', '数据库缺列：请先导入 upgrade-zerexa.sql。')) ?></span>
  <?php endif; ?>
  <?php if ($configured && !$enabled): ?>
    <br><span class="err"><?= h($L('Credentials are stored, but sign-in is switched off.', '凭据已保存，但登录开关是关闭的。')) ?></span>
  <?php endif; ?>
</div>
<?php if ($columns): ?>
<p class="small"><?= h($L('Accounts linked:', '已绑定账号：')) ?> <strong><?= (int)$linked ?></strong></p>
<?php endif; ?>

<h2><?= h($L('Redirect URI to register at Zerexa', '要在 Zerexa 登记的回调地址')) ?></h2>
<pre class="code-block"><?= h($redirect) ?></pre>
<p class="hint">
  <?= h($L(
      'The redirect URI must match byte for byte. The visitor always comes back to the canonical English address, whatever language they started in; the language and the return target are restored from the session.',
      '回调地址必须逐字节一致。不管用户从哪种语言开始，都会回到英文规范地址，再由会话恢复原来的语言与回跳目标。'
  )) ?>
</p>

<form method="post" action="<?= h(url('admin/zerexa-login.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">

  <p>
    <input type="checkbox" id="enabled" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
    <label class="inline" for="enabled"><?= h($L('Offer "Sign in with Zerexa" in the console', '在用户控制台提供「通过 Zerexa 登录」')) ?></label>
  </p>
  <p>
    <input type="checkbox" id="allow_signup" name="allow_signup" value="1"<?= $allow ? ' checked' : '' ?>>
    <label class="inline" for="allow_signup"><?= h($L('Create a new account when the Zerexa e-mail is not registered yet', 'Zerexa 邮箱尚未注册时自动创建新账号')) ?></label>
  </p>

  <p>
    <label for="client_id"><?= h($L('Client ID', '客户端 ID')) ?></label>
    <input type="text" id="client_id" name="client_id" maxlength="190" value="<?= h($clientId) ?>">
    <span class="hint"><?= h($L('Use the OAuth client ID issued by Zerexa. The partner API id "freednsmy" is not an OAuth client.', '请填写 Zerexa 签发的 OAuth 客户端 ID；合作方 API ID「freednsmy」不是 OAuth client。')) ?></span>
  </p>
  <p>
    <label for="client_secret"><?= h($L('Client secret', '客户端密钥')) ?></label>
    <input type="password" id="client_secret" name="client_secret" maxlength="190" autocomplete="new-password"
           placeholder="<?= $secretSaved ? h($L('saved - leave blank to keep', '已保存 - 留空不修改')) : h($L('not set', '未设置')) ?>">
    <span class="hint"><?= h($L('Only written when something is typed; it is never shown again.', '只有填写新值时才覆盖；保存后不会再回显。')) ?></span>
  </p>
  <p>
    <label for="issuer"><?= h($L('Issuer (authorize / token / userinfo live under {issuer}/oauth/)', 'Issuer（授权 / 令牌 / 用户信息位于 {issuer}/oauth/ 下）')) ?></label>
    <input type="text" id="issuer" name="issuer" maxlength="190" value="<?= h($issuer) ?>">
  </p>
  <p>
    <label for="redirect_uri"><?= h($L('Redirect URI (blank = the default above)', '回调地址（留空 = 用上面的默认值）')) ?></label>
    <input type="text" id="redirect_uri" name="redirect_uri" maxlength="255" value="<?= h($redirect) ?>">
  </p>
  <p>
    <label for="scopes"><?= h($L('Scopes', '权限范围')) ?></label>
    <input type="text" id="scopes" name="scopes" maxlength="190" value="<?= h($scopes) ?>">
  </p>
  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<form method="post" action="<?= h(url('admin/zerexa-login.php')) ?>" style="margin-bottom:1em">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="check">
  <p class="hint">
    <?= h($L(
        'Opens the authorize URL with the saved client id, redirect URI, scope and a throw-away PKCE pair. HTTP 200 or 302 means the client is known; 400 invalid_client means the client or redirect URI is not registered.',
        '测试会用已保存的 client_id、回调地址、scope 与一次性 PKCE 打开授权地址。HTTP 200 或 302 表示 client 已登记；400 invalid_client 表示 client 或回调地址未登记。'
    )) ?>
  </p>
  <input type="submit" value="<?= h($L('Check the Zerexa client', '检查 Zerexa client 是否已登记')) ?>">
</form>

<?php if ($secretSaved): ?>
<form method="post" action="<?= h(url('admin/zerexa-login.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="clear_secret">
  <input type="submit" value="<?= h($L('Clear the stored client secret', '清除已保存的客户端密钥')) ?>">
</form>
<?php endif; ?>

<h2><?= h($L('To do on the Zerexa side', 'Zerexa 侧待办清单')) ?></h2>
<ol class="small">
  <li><?= h($L(
      'Create or confirm an OAuth client for freedns.my and register the redirect URI shown above byte for byte.',
      '为 freedns.my 创建/确认 OAuth client，并把上面显示的回调地址逐字节登记为允许的回调地址。'
  )) ?></li>
  <li><?= h($L(
      'Copy the client id and client secret into this page and save; keep at least the scopes openid profile email.',
      '把 client_id 与 client_secret 填到本页并保存；scope 至少保留 openid profile email。'
  )) ?></li>
  <li><?= h($L(
      'Confirm the token endpoint contract (JSON body and how the client authenticates) and the userinfo fields (sub, email, email_verified, name).',
      '确认令牌端点约定（JSON 请求体、客户端认证方式）与 userinfo 字段（sub、email、email_verified、name）。'
  )) ?></li>
  <li><?= h($L(
      'Press "Check the Zerexa client": HTTP 200/302 means the client is known; 400 invalid_client means the client or redirect URI is not registered.',
      '点击「检查 Zerexa client」：HTTP 200/302 表示 client 已登记；400 invalid_client 表示 client 或回调地址未登记。'
  )) ?></li>
  <li><?= h($L(
      'Test with a throw-away Zerexa account: first sign-in (new account), sign-in with the same account (bound account), link/unlink from Linked accounts, and unlink protection on a passwordless account.',
      '用一个测试 Zerexa 账号验证：首次登录（自动建号）、同一账号再次登录（已绑定）、在「关联账户」里绑定/解绑，以及无密码账号的解绑保护。'
  )) ?></li>
</ol>

<h2><?= h($L('Protocol and assumptions to confirm with Zerexa', '需要与 Zerexa 确认的协议与假设')) ?></h2>
<ul class="small">
  <li><?= h($L(
      'Token endpoint: the OpenAPI documents a JSON body and says client authentication is required when a secret is configured. The login code tries JSON + client_secret, JSON + HTTP Basic, form + client_secret, then form + HTTP Basic — but ONLY retries on invalid_client; a single-use code is never replayed after invalid_grant.',
      '令牌端点：OpenAPI 写的是 JSON 请求体，并说明配置密钥时要求客户端认证。登录代码按 JSON + client_secret、JSON + HTTP Basic、form + client_secret、form + HTTP Basic 依次尝试，但只在 invalid_client 时重试；遇到 invalid_grant 绝不重复使用授权码。'
  )) ?></li>
  <li><?= h($L(
      'Userinfo fields: sub, email, email_verified and name/preferred_username (user/data envelopes are unwrapped). email_verified === false is refused for sign-in and linking. When the field is absent, Zerexa is currently treated as a trusted provider — confirm this with Zerexa. No e-mail means no account creation or e-mail linking; an already bound sub can still sign in.',
      '用户信息字段：sub、email、email_verified、name/preferred_username（兼容 user/data 嵌套）。email_verified 为 false 时拒绝登录与绑定；字段缺失时目前按“Zerexa 为可信身份提供方”处理——请与 Zerexa 确认。没有邮箱不能建号或按邮箱绑定；已绑定 sub 的用户仍可登录。'
  )) ?></li>
  <li><?= h($L(
      'Authorize parameters: response_type=code, client_id, redirect_uri, scope, state, code_challenge, code_challenge_method=S256. No nonce is sent, because the Zerexa OpenAPI does not list one.',
      '授权参数：response_type=code、client_id、redirect_uri、scope、state、code_challenge、code_challenge_method=S256。Zerexa OpenAPI 未列出 nonce，因此不发送。'
  )) ?></li>
  <li><?= h($L(
      'Client registration: the OpenAPI example only shows client_id "zerexa-dns-console". freedns.my needs its own client (possibly "freednsmy") with the exact redirect URI above and a secret.',
      'Client 登记：OpenAPI 示例里只有 client_id「zerexa-dns-console」。freedns.my 需要自己的 client（可能是「freednsmy」），登记上面的精确回调地址并取得密钥。'
  )) ?></li>
  <li><?= h($L(
      'Registration policy: like the GitHub, Cloudflare, NodeLoc and vc.ci OAuth paths, Zerexa sign-up does NOT require an invitation code and is not counted against the daily/per-IP registration caps; it does respect maintenance mode and Admin → Settings → "Accept new accounts", and records created_ip. Invitation codes are still required for the ordinary registration form.',
      '注册策略：与 GitHub、Cloudflare、NodeLoc、vc.ci 的 OAuth 路径一致，Zerexa 建号不强制邀请码，也不计入每日/每 IP 注册上限；但会遵守维护模式与后台「接受新账号」开关，并记录 created_ip。普通注册表单仍然要求邀请码。'
  )) ?></li>
  <li><?= h($L(
      'Unlinking: an account with no local password and no other linked sign-in method (GitHub, NodeLoc, Cloudflare, vc.ci) cannot unlink Zerexa; set a password first.',
      '解绑：若账号没有本地密码，也没有其他已绑登录方式（GitHub、NodeLoc、Cloudflare、vc.ci），则不能解绑 Zerexa；请先设置密码。'
  )) ?></li>
</ul>

<h2><?= h($L('Endpoints used', '使用的端点')) ?></h2>
<pre class="code-block" style="overflow:auto"><?php
    $lines = [
        'issuer      ' . $issuer,
        'authorize   ' . zerexa_login_authorize_url(),
        'token       ' . zerexa_login_token_url(),
        'userinfo    ' . zerexa_login_userinfo_url(),
        'redirect    ' . $redirect,
        'scopes      ' . $scopes,
        'client_id   ' . $clientId,
    ];
    echo h(implode("\n", $lines));
?></pre>

<p class="small">
  <?= h($L(
      'Sign-in entry: /account/zerexa-callback.php (status, link and unlink live there too). Linked accounts: /account/connections.php.',
      '登录入口：/account/zerexa-callback.php（状态、绑定、解绑都在这里）。关联账户：/account/connections.php。'
  )) ?>
</p>
<?php
page_footer();
