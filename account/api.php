<?php
declare(strict_types=1);

/** Signed-in API credentials. Only the issuing account sees a newly created token, once. */
require dirname(__DIR__) . '/inc/bootstrap.php';
require_once FD_INC . '/member-workspace.php';

$user = require_user();
member_workspace_assets();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$uid = (int)$user['id'];
$ready = api_table_ready();
$enabled = $ready && api_enabled();
$errors = [];
$label = trim(post_scalar($_POST['label'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = post_scalar($_POST['action'] ?? '');
    if ($action === 'create' && $enabled) {
        if (limit_chars($label, 64) !== $label) {
            $errors[] = t('member.label_max', 64);
        } else {
            $issued = api_token_create($uid, $label);
            $_SESSION['fd_api_fresh'] = ['owner' => $uid, 'value' => $issued['token']];
            flash(t('api.created'), 'ok');
            redirect(url('account/api.php'));
        }
    } elseif ($action === 'revoke' && $ready) {
        $revoked = api_token_revoke($uid, (int)post_scalar($_POST['id'] ?? ''));
        flash(t($revoked ? 'api.revoked' : 'api.not_yours'), $revoked ? 'ok' : 'error');
        redirect(url('account/api.php'));
    }
}

$issued = $_SESSION['fd_api_fresh'] ?? null;
unset($_SESSION['fd_api_fresh']);
$fresh = is_array($issued) && ($issued['owner'] ?? 0) === $uid ? (string)($issued['value'] ?? '') : '';
$total = $ready ? (int)db_value('SELECT COUNT(*) FROM api_tokens WHERE user_id=?', [$uid], 0) : 0;
$pages = max(1, (int)ceil($total / 25));
$page = min($pages, max(1, (int)post_scalar($_GET['page'] ?? '')));
$apiPage = static fn(int $n): string => url('account/api.php' . ($n > 1 ? '?page=' . $n : ''));
$tokens = $total === 0 ? [] : db_all('SELECT id,label,token_hint,calls,last_used_at,revoked_at FROM api_tokens
    WHERE user_id=? ORDER BY id DESC LIMIT 25 OFFSET ' . (($page - 1) * 25), [$uid]);
$apiBase = rtrim(app_base_url(), '/') . '/api.php';
page_header(t('api.heading'));
?>
<div class="fd-workspace">
  <header class="fd-work-head"><div><p class="fd-work-kicker"><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.console_heading')) ?></a></p>
    <h1><?= h(t('api.heading')) ?></h1><p class="fd-work-hint"><?= h(t('api.intro')) ?></p></div></header>
  <p class="fd-work-hint"><?= h(t('member.experimental')) ?> <a href="<?= h(url('experimental.php')) ?>"><?= h(t('member.experimental_link')) ?></a></p>
  <p class="fd-work-hint"><?= h(t('member.per_minute', fd_api_rate_limit_for($user))) ?></p>
  <?= error_list($errors) ?>
  <?php if (!$ready): ?><div class="msg error"><?= h(t('api.no_table')) ?></div>
  <?php else: ?>
  <?php if (!$enabled): ?><div class="msg info"><?= h(t('api.off')) ?></div><?php endif; ?>
  <?php if ($fresh !== ''): ?>
    <section class="fd-work-panel fd-secret-once" aria-labelledby="new-secret">
      <h2 id="new-secret"><?= h(t('api.token_once')) ?></h2>
      <label for="issued-token"><?= h(t('api.heading')) ?></label>
      <input id="issued-token" type="text" readonly value="<?= h($fresh) ?>" autocomplete="off" spellcheck="false">
    </section>
  <?php endif; ?>
  <div class="fd-work-split">
    <section class="fd-work-panel">
      <h2><?= h(t('api.mine')) ?></h2>
      <?php if (!$tokens): ?><p><?= h(t('api.none')) ?></p>
      <?php else: ?><ul class="fd-object-list">
        <?php foreach ($tokens as $token): $live = $token['revoked_at'] === null; ?>
        <li><div class="fd-work-section-head">
          <strong><?= h((string)($token['label'] ?: '#' . (int)$token['id'])) ?></strong>
          <span class="vc-pill <?= $live ? 'vc-pill-ok' : 'vc-pill-muted' ?>"><?= h($live ? t('api.active') : t('api.revoked_state', (string)$token['revoked_at'])) ?></span>
        </div>
        <dl class="fd-object-facts">
          <div><dt><?= h(t('api.hint')) ?></dt><dd><code>…<?= h((string)$token['token_hint']) ?></code></dd></div>
          <div><dt><?= h(t('api.calls')) ?></dt><dd><?= (int)$token['calls'] ?></dd></div>
          <div><dt><?= h(t('api.last')) ?></dt><dd><?= h((string)($token['last_used_at'] ?? '—')) ?></dd></div>
        </dl>
        <?php if ($live): ?>
          <details class="fd-work-details"><summary><?= h(t('api.revoke')) ?></summary>
            <form method="post" action="<?= h(url('account/api.php')) ?>"><?= csrf_field() ?>
              <input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= (int)$token['id'] ?>">
              <p><?= h(t('member.revoke_warning', (string)$token['token_hint'])) ?></p>
              <button class="btn btn-outline" type="submit"><?= h(t('api.revoke')) ?></button>
            </form>
          </details>
        <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul><?php endif; ?>
      <?php if ($pages > 1): ?><nav class="fd-work-pages" aria-label="<?= h(t('api.mine')) ?>">
        <?php if ($page > 1): ?><a href="<?= h($apiPage($page - 1)) ?>" rel="prev"><?= h(t('member.prev')) ?></a><?php endif; ?>
        <span><?= h(t('member.page', $page, $pages)) ?></span>
        <?php if ($page < $pages): ?><a href="<?= h($apiPage($page + 1)) ?>" rel="next"><?= h(t('member.next')) ?></a><?php endif; ?>
      </nav><?php endif; ?>
    </section>
    <?php if ($enabled): ?>
    <section class="fd-work-panel"><h2><?= h(t('api.new')) ?></h2>
      <form method="post" action="<?= h(url('account/api.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <label for="label"><?= h(t('api.label')) ?></label>
        <input type="text" id="label" name="label" maxlength="64" value="<?= h($label) ?>" placeholder="<?= h(t('api.label_hint')) ?>">
        <p><button type="submit" class="btn btn-primary"><?= h(t('api.create')) ?></button></p>
      </form>
    </section>
    <?php endif; ?>
  </div>
  <?php if ($enabled): ?>
    <section class="fd-work-panel"><h2><?= h(t('api.docs')) ?></h2>
      <p><?= h(t('api.docs_auth')) ?></p>
      <pre class="wrap code-block"><?= h(api_example_curl('$FD_API_TOKEN', 'myname.example.test')) ?></pre>
      <details class="fd-work-details"><summary><?= h(t('member.api_examples')) ?></summary>
        <pre class="wrap code-block"><?= h(t('api.docs_body', $apiBase, $apiBase, $apiBase, $apiBase, $apiBase)) ?></pre>
        <pre class="wrap code-block"><?= h(t('api.docs_create', $apiBase, $apiBase)) ?></pre>
        <pre class="wrap code-block"><?= h(t('api.docs_nameservers', $apiBase, $apiBase, $apiBase, $apiBase, $apiBase, $apiBase)) ?></pre>
      </details><p class="fd-work-hint"><?= h(t('api.rules')) ?></p>
    </section>
  <?php endif; endif; ?>
</div>
<?php page_footer(); ?>
