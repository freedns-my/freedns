<?php
declare(strict_types=1);

/**
 * freedns.my - console: switching the interface.
 *
 * Three interfaces are offered:
 *
 *   vc       the Modern UI: white cards on a slate page, one blue for actions.
 *   classic  the site as it has always looked - the original interface.
 *   minimal  极简UI (Minimal UI): the restored EU.org-style pages at /minimal/. It is not a skin;
 *            this page only opens it, and its own footer links back to the standard interfaces.
 *
 * The choice is per session and per browser (theme_store), and signing out returns to the
 * default. The UI 2.0 card interface and the plain-text / dark skins have been withdrawn.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$user   = require_user();
$zh     = function_exists('lang') && is_zh();
$errors = [];

$active  = theme_active();
$choices = theme_choices();

/* ?back=1 is kept for old links: it goes straight to the classic interface. */
if (strtolower(trim((string)($_GET['back'] ?? ''))) === '1') {
    theme_store('classic');
    log_action('theme_switch', 'settings', null, 'back to the classic interface');
    flash($zh ? '已切回经典界面。' : 'Back on the classic interface.', 'ok');
    redirect(url('account/theme.php'));
}

/* One click to switch: the choice is not a secret and carries no data. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $pick = strtolower(trim((string)($_GET['set'] ?? '')));
    if (in_array($pick, ['minimal', 'plain', 'euorg'], true)) {
        log_action('theme_switch', 'settings', null, 'opened the minimal interface');
        redirect(url('minimal/index.php'));
    }
    if (in_array($pick, ['classic', 'vc'], true)) {
        theme_store($pick);
        log_action('theme_switch', 'settings', null, 'interface set to ' . $pick);
        flash($zh ? '已切换界面：' . theme_label($pick) : 'Interface switched to: ' . theme_label($pick), 'ok');
        redirect(url('account/theme.php'));
    }
}

/* ------------------------------------------------------------------ render */

page_header($zh ? '界面' : 'Interface');
?>
<?php if ($active === 'vc'): ?>
<h1><?= h($zh ? '界面' : 'Interface') ?></h1>
<?php endif; ?>

<p>
  <?= h($zh
      ? '本站提供三种界面：现代界面与经典界面可一键切换，选择只对当前会话和当前浏览器生效；极简UI 是独立的简约页面，打开后可随时从其页脚返回。'
      : 'This site offers three interfaces. Modern UI and Classic switch with one click, and the choice applies to this session and browser; Minimal UI is a set of standalone minimal pages you can open here and leave from its footer at any time.') ?>
</p>

<table>
  <tr><th><?= h($zh ? '界面' : 'Interface') ?></th><th><?= h($zh ? '样式' : 'What it looks like') ?></th><th></th></tr>
  <?php foreach ($choices as $key => $info): ?>
  <tr>
    <td><strong><?= h(theme_label($key)) ?></strong></td>
    <td class="small">
      <?php if ($key === 'classic'): ?>
        <?= h($zh
            ? '本站最早的界面：等宽字体、横线和表格。'
            : 'The original interface: monospace type, rules and tables.') ?>
      <?php else: ?>
        <?= h($zh
            ? '现代界面：石板色背景、白色卡片，操作按钮使用统一蓝色。'
            : 'The Modern UI: white cards on a slate page, one blue for actions.') ?>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($active === $key): ?>
        <strong><?= h($zh ? '当前' : 'current') ?></strong>
      <?php else: ?>
        <a href="<?= h(url('account/theme.php?set=' . $key)) ?>"><?= h($zh ? '切换到此界面' : 'switch to this') ?></a>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
  <tr>
    <td><strong><?= h($zh ? '极简UI' : 'Minimal UI') ?></strong></td>
    <td class="small">
      <?= h($zh
          ? 'EU.org 风格的极简界面：独立页面、无站点顶栏与脚本；邮箱 + 密码登录、简洁的域名列表。'
          : 'The EU.org-style minimal interface: standalone pages with no site header or scripts, e-mail and password sign-in and a plain domain list.') ?>
    </td>
    <td>
      <a href="<?= h(url('account/theme.php?set=minimal')) ?>"><?= h($zh ? '打开' : 'open it') ?></a>
    </td>
  </tr>
</table>

<?= error_list($errors) ?>

<p class="small">
  <a href="<?= h(url('account/index.php')) ?>"><?= h($zh ? '返回控制台' : 'Back to the console') ?></a>
</p>
<?php
page_footer();
