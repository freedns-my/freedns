<?php
declare(strict_types=1);

/** Choose a language without saving a preference, starting a session, or losing a search. */
require __DIR__ . '/inc/bootstrap.php';

[$page, $filters] = lang_destination();
page_header(t('langpicker.title'));
?>
<p><?= h(t('langpicker.intro')) ?></p>

<ul class="language-list">
<?php foreach (fd_languages() as $code => [$name, $english]):
    $href = lang_destination_url($code, $page, $filters);
    if ($href === '') {
        continue;
    }
?>
  <li>
    <?php if ($code === lang()): ?>
      <strong lang="<?= h($code) ?>" aria-current="true"><?= h($name) ?></strong>
      <span class="small">(<?= h(t('langpicker.current')) ?>)</span>
    <?php else: ?>
      <a href="<?= h($href) ?>" hreflang="<?= h($code) ?>" lang="<?= h($code) ?>"><?= h($name) ?></a>
    <?php endif; ?>
    <?php if ($name !== $english): ?><span lang="en" class="small"><?= h($english) ?></span><?php endif; ?>
  </li>
<?php endforeach; ?>
</ul>
<p><a href="<?= h(lang_destination_url(lang(), $page, $filters) ?: url('index.php')) ?>"><?= h(t('langpicker.back')) ?></a></p>
<p class="hint"><?= h(t('langpicker.bookmark')) ?></p>
<p><?= h(t('langpicker.help')) ?> <a href="<?= h(url('jobs.php')) ?>"><?= h(t('langpicker.contribute')) ?></a></p>
<?php page_footer(); ?>
