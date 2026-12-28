<?php
declare(strict_types=1);

/** Shared presentation only. Provider eligibility and callback handling stay in the existing integrations. */
$GLOBALS['FD_EXTRA_CSS'][] = 'assets/auth-flow.css';

function auth_flow_providers(bool $signup = false): void
{
    if (fd_merchant_host()) {
        return;
    }
    $providers = [];
    if (github_available() && (!$signup || setting_bool('github_allow_signup', true))) {
        $providers[] = ['GitHub', 'account/github.php', null];
    }
    if (nodeloc_configured() && nodeloc_columns_ready()) {
        $providers[] = ['NodeLoc', 'account/nodeloc.php?do=login', 'logo-nodeloc.png'];
    }
    if (vcci_configured() && vcci_columns_ready()) {
        $providers[] = ['VC.CI NIC', 'account/vcci-callback.php?do=login', 'logo-vc-nic.svg'];
    }
    if (cfl_available() && (!$signup || setting_bool('cloudflare_allow_signup', true))) {
        $providers[] = ['Cloudflare', 'account/cloudflare-callback.php?do=login', 'logo-cloudflare.svg'];
    }
    if (!$signup && function_exists('zerexa_login_available') && zerexa_login_available()) {
        $providers[] = ['Zerexa', 'account/zerexa-callback.php?do=login', 'logo-zerexa.svg'];
    }
    if ($providers === []) {
        return;
    }
    ?>
    <section class="af-providers" aria-labelledby="af-providers-title">
      <h2 id="af-providers-title"><?= h(t('authflow.methods')) ?></h2>
      <ul>
      <?php foreach ($providers as [$name, $route, $asset]): ?>
        <li><a class="af-provider" href="<?= h(url($route)) ?>">
          <?php if ($asset !== null): ?>
          <img src="<?= h(app_base_url() . '/assets/' . $asset) ?>" alt="" width="22" height="22">
          <?php else: ?>
          <span class="af-initials" aria-hidden="true">GH</span>
          <?php endif; ?>
          <span><?= h(t('authflow.continue', $name)) ?></span>
        </a></li>
      <?php endforeach; ?>
      </ul>
    </section>
    <?php
}

/** Render labeled secondary actions as a wrapping list; no scripting or disclosure state required. */
function auth_flow_links(array $links): void
{
    echo '<ul class="af-links">';
    foreach ($links as [$href, $text]) {
        echo '<li><a href="' . h($href) . '">' . h($text) . '</a></li>';
    }
    echo '</ul>';
}
