<?php
declare(strict_types=1);

/**
 * freedns.my - console: switching the interface.
 *
 * Two interfaces remain:
 *
 *   vc       the Modern UI: white cards on a slate page, one blue for actions.
 *   classic  the site as it has always looked - the original interface.
 *
 * The choice is per session and per browser (theme_store), and signing out returns to the
 * default. The UI 2.0 and EU.org / plain interfaces have been withdrawn.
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
      ? '本站提供两种界面。你的选择只对当前会话和当前浏览器生效；退出登录后恢复默认。'
      : 'This site offers two interfaces. Your choice applies to this session and this browser; signing out brings the default back.') ?>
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
</table>

<?= error_list($errors) ?>

<p class="small">
  <a href="<?= h(url('account/index.php')) ?>"><?= h($zh ? '返回控制台' : 'Back to the console') ?></a>
</p>
<?php
page_footer();
