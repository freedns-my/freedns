<?php
declare(strict_types=1);

/** Public, read-only availability hint. Registration still verifies ownership and availability on submission. */
require dirname(__DIR__) . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$input = static function (string $key): string {
    $value = $_GET[$key] ?? $_POST[$key] ?? '';
    return is_string($value) ? strtolower(trim($value)) : '';
};
$requested = $input('lang');
$requested = $requested === 'zh_cn' ? 'zh' : $requested;
$locale = array_key_exists($requested, fd_languages()) ? $requested : lang();
lang_switch($locale);

$send = static function (array $payload) use ($locale): void {
    echo json_encode($payload + [
        'ok' => true, 'available' => null, 'message' => '', 'detail' => '',
        'via' => null, 'via_label' => '', 'provider' => '', 'provider_label' => '',
        'whois' => null, 'register_url' => '', 'whois_url' => '', 'lang' => $locale,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};
$invalid = static function (string $key, ...$args) use ($send): void {
    $send(['ok' => false, 'message' => t($key, ...$args)]);
};

$zone = $input('zone');
$zoneInfo = zone_by_name($zone);
if ($zoneInfo === null) {
    $invalid('namecheck.suffix');
}
$zone = (string)$zoneInfo['name'];
$label = normalize_label($input('label'), $zone);
if ($label === '') {
    $invalid('public.type_name');
}
$min = max(1, (int)setting('min_label_length', '2'));
if (strlen($label) < $min || strlen($label) > 63) {
    $invalid('namecheck.length', $min);
}
if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/D', $label)) {
    $invalid('namecheck.syntax');
}
if (in_array($label, forbidden_prefixes(), true) || in_array($label, reserved_labels(), true)) {
    $invalid('namecheck.reserved');
}

$fqdn = $label . '.' . $zone;
$whoisUrl = lang_url($locale, 'whois.php?domain=' . rawurlencode($fqdn));
$registerUrl = current_user() === null ? lang_url($locale, 'account/register.php')
    : lang_url($locale, 'account/new-domain.php?zone=' . rawurlencode($zone) . '&label=' . rawurlencode($label));
$links = ['register_url' => $registerUrl, 'whois_url' => $whoisUrl];

// Always consult the local authority before an upstream cache hit. A new
// reservation, closed suffix or paused provider must take effect immediately.
$domain = db_one("SELECT id, name, status, created_at, updated_at FROM domains
                  WHERE name = ? AND status IN ('pending', 'active', 'suspended') LIMIT 1", [$fqdn]);
if ($domain !== null) {
    $result = ['available' => false, 'message' => t('namecheck.taken', $fqdn),
        'detail' => t('namecheck.local'), 'via' => 'freedns', 'via_label' => 'FreeDns',
        'provider' => 'freedns', 'provider_label' => 'FreeDns'];
    // A reservation is unavailable, not a public registration. Only publish the
    // same WHOIS data that the registry itself exposes for an active name.
    if ($domain['status'] === 'active') {
        $records = domain_records((int)$domain['id']);
        $types = array_values(array_unique(array_column($records, 'type')));
        sort($types);
        $result['whois'] = [
            'domain' => $fqdn, 'status' => 'active', 'registered_at' => $domain['created_at'],
            'updated_at' => $domain['updated_at'], 'records' => count($records), 'types' => $types,
            'provider' => 'FreeDns', 'text' => whois_format_internal_text($domain, $records), 'url' => $whoisUrl,
        ];
    }
    $send($result + $links);
}

$provider = publish_provider($zone);
$providerLabel = $provider === '' ? '' : publish_provider_label($provider);
$about = ['provider' => $provider, 'provider_label' => $providerLabel];
if (!(int)$zoneInfo['is_open'] || ($provider === 'zerexa' && !zerexa_registration_enabled())
    || !publish_zone_ready($zone)) {
    $send(['message' => t('namecheck.paused', $zone), 'detail' => t('namecheck.paused_detail'),
        'whois_url' => $whoisUrl] + $about);
}

// Store only the provider's tri-state observation, never session links, a
// translated sentence, credentials or local WHOIS results. Hash keeps the key
// within the legacy cache table's 190-character limit for long names.
$key = 'namecheck2:' . hash('sha256', $provider . ':' . $fqdn);
try {
    $cache = whois_cache_get($key, 1);
} catch (Throwable $e) {
    $cache = null;
}
$fact = ($cache['source'] ?? '') === 'namecheck' ? ($cache['payload'] ?? '') : '';
if (!in_array($fact, ['yes', 'no', 'unknown'], true)) {
    $answer = publish_name_available($zone, $fqdn);
    $available = !empty($answer['ok']) ? ($answer['available'] ?? null) : null;
    $fact = $available === true ? 'yes' : ($available === false ? 'no' : 'unknown');
    try {
        whois_cache_put($key, 'namecheck', $fact);
    } catch (Throwable $e) {
        // A cache failure must not change the provider's answer.
    }
}

if ($fact === 'no') {
    $source = $provider === 'dnshe' ? 'DNSHE (dnshe.com)' : $providerLabel;
    $detail = t('namecheck.external', $source);
    $providerUrl = $provider === 'dnshe' ? 'https://dnshe.com/'
        : ($provider === 'zerexa' ? 'https://nic.fj.kg/api/whois?domain=' . rawurlencode($fqdn) : $whoisUrl);
    $send(['available' => false, 'message' => t('namecheck.taken', $fqdn), 'detail' => $detail,
        'via' => in_array($provider, ['dnshe', 'zerexa'], true) ? $provider : 'provider',
        'via_label' => $source,
        'whois' => ['domain' => $fqdn, 'status' => '', 'registered_at' => '', 'updated_at' => '',
            'records' => 0, 'types' => [], 'provider' => $source, 'text' => $fqdn . "\n\n" . $detail, 'url' => $providerUrl],
    ] + $about + $links);
}
if ($fact === 'yes') {
    $send(['available' => true, 'message' => t('namecheck.free', $fqdn),
        'detail' => t($provider === 'zerexa' ? 'namecheck.zerexa' : 'namecheck.request'),
        'via_label' => t('public.available'),
    ] + $about + $links);
}
$send(['message' => t('namecheck.unknown', $fqdn), 'detail' => t('namecheck.unknown_detail')] + $about + $links);
