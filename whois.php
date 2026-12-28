<?php
declare(strict_types=1);

/**
 * freedns.my - WHOIS query page.
 *
 * Two independent answers are collected:
 *   - the FreeDns register (names handed out by this registry), and
 *   - DNSHE's WHOIS service, which also knows names registered on DNSHE but never registered here.
 *
 * Both are shown when both exist; when FreeDns has no answer the DNSHE answer is shown with its
 * source label. Public RDAP / port 43 remains the fallback when DNSHE cannot answer.
 */

require __DIR__ . '/inc/bootstrap.php';

$input = is_string($_GET['domain'] ?? null) ? trim($_GET['domain']) : '';
$domain   = whois_normalize($input);
$errors   = [];
$notices  = [];
$sections = [];
$isZh     = function_exists('is_zh') && is_zh();

// Filled in below only when a valid name was queried; the page reads them either way, so they start empty.
$ownZone      = '';
$isSuffixRoot = false;
$suffixOwner  = '';

if ($input !== '') {
    if (!setting_bool('whois_enabled', true)) {
        $errors[] = t('whois.disabled');
    } elseif (!whois_valid_domain($domain)) {
        $errors[] = t('whois.invalid', $input);
    } else {
        $ownZone   = whois_own_zone($domain);
        $localText = $ownZone !== '' ? whois_internal_text($domain) : null;
        $suffixZone     = $ownZone !== '' ? zone_by_name($ownZone) : null;
        $suffixProvider = $ownZone !== '' && function_exists('publish_provider') ? publish_provider($ownZone) : '';
        $suffixThird    = $suffixZone !== null && (int)($suffixZone['third_party'] ?? 0) === 1;
        $suffixOwner    = $ownZone !== '' && function_exists('zone_public_owner') ? zone_public_owner($ownZone) : ($suffixThird ? 'third_party' : ($suffixProvider === 'dnshe' ? 'dnshe' : 'freedns'));
        $isSuffixRoot   = $ownZone !== '' && strcasecmp($domain, $ownZone) === 0;

        if ($localText !== null) {
            $sections[] = [
                'source' => 'freedns',
                'label'  => t('whois.source_freedns'),
                'text'   => $localText,
                'note'   => t('whois.internal_note'),
            ];
        }

        $externalOn = setting_bool('whois_external', true);
        $limit      = max(1, (int)setting('whois_external_per_hour', '20'));
        $recent     = function_exists('whois_queries_recent') ? whois_queries_recent(client_ip()) : 0;
        $canQuery   = $externalOn && $recent < $limit;
        $dnshe      = null;

        if (!$externalOn) {
            if ($sections === []) {
                $errors[] = t('whois.external_off');
            }
        } elseif (!$canQuery) {
            $errors[] = t('whois.limit', (string)$limit);
        } else {
            whois_query_record(client_ip(), $domain);

            // First: DNSHE (it may know a name that FreeDns never issued).
            $dnshe = whois_dnshe_lookup($domain);
            if (!empty($dnshe['ok']) && !empty($dnshe['registered'])) {
                $sections[] = [
                    'source' => 'dnshe',
                    'label'  => t('whois.source_dnshe'),
                    'text'   => whois_dnshe_text((array)$dnshe['data'], $domain, $isZh),
                    'note'   => t('whois.dnshe_note'),
                ];
            }

            // A suffix itself is also looked up in the public registry (RDAP, or port 43 when the
            // TLD has no RDAP), so the root registration can be shown next to the DNSHE answer.
            if ($isSuffixRoot) {
                $cacheMinutes = max(0, (int)setting('whois_cache_minutes', '15'));
                $cached       = whois_cache_get($domain, $cacheMinutes);
                if ($cached !== null) {
                    $sections[] = [
                        'source' => (string)$cached['source'],
                        'label'  => (string)$cached['source'] === 'rdap'
                            ? t('whois.source_rdap') : t('whois.source_whois43'),
                        'text'   => (string)$cached['payload'],
                        'note'   => t('whois.external_note'),
                    ];
                    $notices[] = t('whois.cached', (string)$cached['fetched_at']);
                } else {
                    $publicRoot = whois_external_text($domain);
                    if (!empty($publicRoot['ok'])) {
                        $sections[] = [
                            'source' => (string)$publicRoot['source'],
                            'label'  => (string)$publicRoot['source'] === 'rdap'
                                ? t('whois.source_rdap') : t('whois.source_whois43'),
                            'text'   => (string)$publicRoot['text'],
                            'note'   => t('whois.external_note'),
                        ];
                        whois_cache_put($domain, (string)$publicRoot['source'], (string)$publicRoot['text']);
                    }
                }
            }

            // Public RDAP / port-43 only for domains OUTSIDE our suffixes. A second-level name
            // under one of our suffixes is authoritative in DNSHE; the .ci registry's public WHOIS
            // knows nothing about it and must not be asked (it answers "No Object Found").
            if ($sections === [] && $ownZone === '') {
                $cacheMinutes = max(0, (int)setting('whois_cache_minutes', '15'));
                $cached       = whois_cache_get($domain, $cacheMinutes);
                if ($cached !== null) {
                    $sections[] = [
                        'source' => (string)$cached['source'],
                        'label'  => (string)$cached['source'] === 'rdap'
                            ? t('whois.source_rdap') : t('whois.source_whois43'),
                        'text'   => (string)$cached['payload'],
                        'note'   => t('whois.external_note'),
                    ];
                    $notices[] = t('whois.cached', (string)$cached['fetched_at']);
                } else {
                    $external = whois_external_text($domain);
                    if (!empty($external['ok'])) {
                        $sections[] = [
                            'source' => (string)$external['source'],
                            'label'  => (string)$external['source'] === 'rdap'
                                ? t('whois.source_rdap') : t('whois.source_whois43'),
                            'text'   => (string)$external['text'],
                            'note'   => t('whois.external_note'),
                        ];
                        whois_cache_put($domain, (string)$external['source'], (string)$external['text']);
                    }
                }
            }
        }

        $publicWhois43 = false;
        foreach ($sections as $sectionRow) {
            if ((string)($sectionRow['source'] ?? '') === 'whois43') {
                $publicWhois43 = true;
                break;
            }
        }
        if ($publicWhois43) {
            $notices[] = $isZh
                ? '该后缀的公共注册局没有可用的 RDAP，公共查询已使用 43 端口 WHOIS。'
                : 'No public RDAP is available for this TLD, so the public query used port-43 WHOIS.';
        }

        if ($sections === []) {
            if ($ownZone !== '') {
                if ($dnshe !== null && !empty($dnshe['ok']) && empty($dnshe['registered'])) {
                    $notices[] = t('whois.not_registered_both', $domain, $ownZone);
                } else {
                    $notices[] = t('whois.not_registered', $domain, $ownZone);
                }
            }
            if ($dnshe !== null && empty($dnshe['ok']) && (string)($dnshe['error'] ?? '') !== '') {
                $notices[] = t('whois.lookup_failed', $domain, (string)$dnshe['error']);
            }
        }
    }
}

page_header(t('whois.heading'));
?>
<div class="registry-lookup">
    <section class="registry-panel" aria-labelledby="lookup-label">
        <form class="registry-search-grid" method="get" action="<?= h(url('whois.php')) ?>">
            <div><label id="lookup-label" for="domain"><?= h(t('whois.label')) ?></label>
                <input type="search" id="domain" name="domain" maxlength="190" value="<?= h($input) ?>"
                       placeholder="myname.freedns.my" autocapitalize="none" autocomplete="off"
                       spellcheck="false" aria-describedby="lookup-hint" required>
            </div>
            <button class="btn btn-primary" type="submit"><?= h(t('whois.submit')) ?></button>
        </form>
        <p class="registry-hint" id="lookup-hint"><?= h(t('whois.intro')) ?></p>
        <?php if ($input !== ''): ?><a href="<?= h(url('whois.php')) ?>"><?= h(t('list.reset')) ?></a><?php endif; ?>
    </section>

    <?= error_list($errors) ?>
    <?php foreach ($notices as $notice): ?>
        <p class="msg info"><?= h($notice) ?></p>
    <?php endforeach; ?>

<?php if ($ownZone !== ''): ?>
<div class="msg info whois-suffix-meta">
  <strong><?= h($ownZone) ?></strong>
  <?php if ($isSuffixRoot): ?>
    <?= h($isZh ? '是 FreeDns 的本站后缀，当前查询的是后缀本身。' : 'is a FreeDns suffix; you are querying the suffix itself.') ?>
  <?php else: ?>
    <?= h($isZh ? '是 FreeDns 的本站后缀。' : 'is a FreeDns suffix.') ?>
  <?php endif; ?>
  <?php if ($suffixOwner === 'third_party'): ?>
    <p class="registry-provider-note">
      <strong><?= h($isZh ? 'DNSHE 第三方托管：' : 'DNSHE third-party hosting: ') ?></strong>
      <?= h($isZh
          ? '该后缀疑似由个人向 DNSHE 平台托管并开放注册；DNSHE 和 FreeDns 不对该域名进行任何保证。'
          : 'this suffix appears to be a personal domain hosted on the DNSHE platform and opened for registration; neither DNSHE nor FreeDns makes any guarantee for it.') ?>
    </p>
  <?php elseif ($suffixOwner === 'dnshe'): ?>
    <p class="registry-provider-note"><?= h($isZh
        ? '该后缀由 DNSHE 提供，并已授权 FreeDns 注册其二级域名。'
        : 'This suffix is provided by DNSHE and FreeDns is authorised to register names under it.') ?></p>
  <?php elseif ($suffixOwner === 'zerexa'): ?>
    <p class="registry-provider-note"><?= h($isZh
        ? '该后缀由 Zerexa Domains（nic.fj.kg）提供；FreeDns 通过合作商 API 代注册，解析记录由 Zerexa DNS 托管。'
        : 'This suffix is provided through Zerexa Domains (nic.fj.kg); FreeDns registers names through the partner API and Zerexa DNS hosts the records.') ?></p>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($sections !== []): ?>
<h2><?= h($domain) ?></h2>
<?php foreach ($sections as $section): ?>
<section class="whois-result registry-source">
  <h3><?= h((string)$section['label']) ?></h3>
  <pre class="wrap code-block"><?= h((string)$section['text']) ?></pre>
  <p class="hint"><?= h((string)$section['note']) ?></p>
</section>
<?php endforeach; ?>
<?php endif; ?>

<details class="registry-reference"><summary><?= h(t('whois.help_heading')) ?></summary>
<ul>
  <li><?= t('whois.help_1', '<code>myname.' . h(zone_list() === []
      ? 'freedns.my'
      : (string)(zone_list()[0]['name'])) . '</code>') ?></li>
  <li><?= t('whois.help_2') ?></li>
  <li><?= t('whois.help_3', (string)max(1, (int)setting('whois_external_per_hour', '20'))) ?></li>
</ul>
</details>
</div>
<?php
page_footer();
