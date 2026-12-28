<?php
declare(strict_types=1);

/**
 * freedns.my - policy and documentation, both editable from the administration area.
 */

require __DIR__ . '/inc/bootstrap.php';

$zones    = zone_list();
$example  = default_zone();
$exampleZ = $example === null ? 'example.org' : (string)$example['name'];
$sections = ['policy' => 'doc.policy', 'documentation' => 'doc.documentation', 'reference' => 'doc.quickref',
    'example' => 'doc.example', 'delegation' => 'doc.why'];

page_header(t('doc.heading'));
?>
<div class="registry-guide">
<p class="registry-guide-intro"><?= h(t('doc.intro')) ?></p>
<div class="registry-guide-grid">
    <nav class="registry-outline" aria-label="<?= h(t('doc.heading')) ?>">
        <?php foreach ($sections as $id => $key): ?>
            <a href="#<?= h($id) ?>"><?= h(t($key)) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="registry-chapters">

<section id="policy" aria-labelledby="policy-title">
<h2 id="policy-title"><?= h(t('doc.policy')) ?></h2>
<?= text_block((string)setting_lang('policy')) ?>

</section>
<section id="documentation" aria-labelledby="documentation-title">
<h2 id="documentation-title"><?= h(t('doc.documentation')) ?></h2>
<?= text_block((string)setting_lang('documentation')) ?>

</section>
<section id="reference" aria-labelledby="reference-title">
<h2 id="reference-title"><?= h(t('doc.quickref')) ?></h2>
<table class="registry-reference-table">
  <tr>
    <th scope="row"><?= h(t('doc.zones_offered')) ?></th>
    <td>
      <?php if ($zones === []): ?>
      <?= h(t('doc.none_configured')) ?>
      <?php else: ?>
      <?php
      $parts = [];
      foreach ($zones as $zone) {
          $parts[] = '<code>' . h((string)$zone['name']) . '</code>'
              . ((int)$zone['is_open'] === 1 ? '' : h(t('doc.closed')));
      }
      echo implode(', ', $parts);
      ?>
      <?php endif; ?>
    </td>
  </tr>
  <tr><th scope="row"><?= h(t('doc.records_required')) ?></th><td><?= t('doc.records_value') ?></td></tr>
  <tr>
    <th scope="row"><?= h(t('doc.record_types')) ?></th>
    <td><?= t('doc.record_types_v', max_records_per_domain()) ?></td>
  </tr>
  <tr><th scope="row"><?= h(t('doc.subnames')) ?></th><td><?= t('doc.subnames_v', h($exampleZ)) ?></td></tr>
  <tr>
    <th scope="row"><?= h(t('doc.changes')) ?></th>
    <td><?= t('doc.changes_v', '<a href="' . h(url('manage.php')) . '">' . h(t('nav.manage')) . '</a>') ?></td>
  </tr>
  <tr><th scope="row"><?= h(t('doc.nameservers')) ?></th><td><?= t('doc.nameservers_v') ?></td></tr>
  <tr><th scope="row"><?= h(t('doc.cost')) ?></th><td><?= h(t('doc.cost_v')) ?></td></tr>
</table>

</section>
<section id="example" aria-labelledby="example-title">
<h2 id="example-title"><?= h(t('doc.example')) ?></h2>
<p><?= t('doc.example_intro', h($exampleZ)) ?></p>
<pre class="wrap code-block">example.<?= h($exampleZ) ?>.        IN A      203.0.113.10
www.example.<?= h($exampleZ) ?>.    IN CNAME  example.net.
example.<?= h($exampleZ) ?>.        IN TXT    "v=spf1 -all"</pre>
<p class="small"><?= t('doc.docrange') ?></p>
<p><?= h(t('doc.tell')) ?></p>

</section>
<section id="delegation" aria-labelledby="delegation-title">
<h2 id="delegation-title"><?= h(t('doc.why')) ?></h2>
<p><?= t('doc.why_1') ?></p>
<p><?= t('doc.why_2') ?></p>
</section>
    </div>
</div>
</div>
<?php
page_footer();
