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
          <svg width="22" height="22" focusable="false" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .5C5.65.5.5 5.65.5 12c0 5.08 3.29 9.39 7.86 10.91.58.11.79-.25.79-.56 0-.28-.01-1.02-.02-2-3.2.7-3.88-1.54-3.88-1.54-.52-1.33-1.28-1.68-1.28-1.68-1.04-.71.08-.7.08-.7 1.15.08 1.76 1.18 1.76 1.18 1.02 1.75 2.68 1.25 3.33.96.1-.74.4-1.25.73-1.54-2.55-.29-5.23-1.28-5.23-5.7 0-1.26.45-2.29 1.18-3.1-.12-.29-.51-1.46.11-3.05 0 0 .96-.31 3.15 1.18a10.9 10.9 0 0 1 2.87-.39c.97 0 1.96.13 2.87.39 2.19-1.49 3.15-1.18 3.15-1.18.62 1.59.23 2.76.11 3.05.74.81 1.18 1.84 1.18 3.1 0 4.43-2.69 5.41-5.25 5.69.41.35.78 1.05.78 2.12 0 1.53-.01 2.76-.01 3.14 0 .31.21.67.8.56A11.5 11.5 0 0 0 23.5 12C23.5 5.65 18.35.5 12 .5Z"/></svg>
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
