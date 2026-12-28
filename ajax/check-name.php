<?php
declare(strict_types=1);

/**
 * freedns.my - the live availability answer for the home page and the new-name form.
 *
 * Read-only; the browser must not cache the response. The server briefly reuses public availability facts.
 * The page asks here while the visitor types, so the answer has to be
 * quick and must not consume a CSRF token or a session write. One request answers three questions:
 *
 *   1. is the name free?
 *   2. if not, is it held by this registry (FreeDns) or by the upstream provider (DNSHE, ...)?
 *   3. what public WHOIS information can be shown about it?
 *
 * The response keeps the old keys (ok / available / message / detail) so existing callers keep
 * working, and adds the structured fields the home page uses:
 *   ok, available, message, detail, via, via_label, provider, provider_label,
 *   whois (object|null), register_url, whois_url, lang.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/* The home page may be under /zh/ while the endpoint always lives at the site root, so the caller
 * says which language it wants the answer in. */
$requestedLocale = $_GET['lang'] ?? $_POST['lang'] ?? '';
$requestedLocale = is_string($requestedLocale) ? strtolower(trim($requestedLocale)) : '';
if ($requestedLocale === 'zh_cn') {
    $requestedLocale = 'zh';
}
$locale = array_key_exists($requestedLocale, fd_languages()) ? $requestedLocale : lang();
// Existing provider messages are Chinese/English; navigation stays in the caller's full locale.
$zh = in_array($locale, ['zh', 'zh-hant'], true);

$zone  = strtolower(trim((string)($_GET['zone'] ?? ($_POST['zone'] ?? ''))));
$label = strtolower(trim((string)($_GET['label'] ?? ($_POST['label'] ?? ''))));

/** The URL of the page a visitor should open to claim a free name. */
$registerUrl = static function (string $zoneName, string $label) use ($locale): string {
    $signedIn = function_exists('current_user') && current_user() !== null;
    if ($signedIn) {
        return lang_url($locale, 'account/new-domain.php?zone=' . rawurlencode($zoneName) . '&label=' . rawurlencode($label));
    }

    return lang_url($locale, 'account/register.php');
};

$send = static function (array $payload) use ($zh): void {
    $payload += [
        'ok' => true,
        'available' => null,
        'message' => '',
        'detail' => '',
        'via' => null,
        'via_label' => '',
        'provider' => '',
        'provider_label' => '',
        'whois' => null,
        'register_url' => '',
        'whois_url' => '',
        'lang' => $zh ? 'zh' : 'en',
    ];
    $cacheKey = (string)($GLOBALS['FD_NAMECHECK_CACHE_KEY'] ?? '');
    if ($cacheKey !== '' && function_exists('whois_cache_put')) {
        try {
            whois_cache_put($cacheKey, 'namecheck', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            // A cache failure must not break the answer.
        }
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$refuse = static function (string $message) use ($send): void {
    $send(['ok' => false, 'available' => null, 'message' => $message]);
};

/* ------------------------------------------------------------------ zone and label */

$zoneRows = function_exists('zone_list') ? (zone_list(true) ?: zone_list()) : [];
$zoneInfo = null;
foreach ($zoneRows as $row) {
    if (is_array($row) && strtolower((string)($row['name'] ?? '')) === $zone) {
        $zoneInfo = $row;
        break;
    }
}
if ($zone === '' || $zoneInfo === null) {
    $refuse($zh ? '请先选择后缀。' : 'Pick a suffix first.');
}

$label = normalize_label($label, $zone);
if ($label === '') {
    $refuse($zh ? '请填写域名前缀（不含后缀）。' : 'Type the name (without the suffix).');
}
if (mb_strlen($label) < max(1, (int)setting('min_label_length', '2'))) {
    $refuse($zh ? '前缀太短了。' : 'That name is too short.');
}
if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label)) {
    $refuse($zh
        ? '只能用字母、数字和中间的短横线，且不能以短横线开头或结尾。'
        : 'Use lower-case letters, digits and inner dashes only; no dash at either end.');
}
if (function_exists('forbidden_prefixes') && in_array($label, forbidden_prefixes(), true)) {
    $refuse($zh
        ? '这个前缀被域名服务商保留，无法注册。'
        : 'The domain provider reserves that prefix, so it cannot be registered.');
}
if (function_exists('reserved_labels') && in_array($label, reserved_labels(), true)) {
    $refuse($zh
        ? '这个名称由注册局保留，请联系我们。'
        : 'The registry keeps that name for itself; please contact us.');
}

$fqdn        = $label . '.' . $zone;
$whoisUrl = lang_url($locale, 'whois.php?domain=' . rawurlencode($fqdn));
$registerUrl = $registerUrl($zone, $label);
// Availability checks are the page's hottest endpoint; a one-minute cache absorbs repeat clicks and bots.
$cacheKey    = 'namecheck:' . ($zh ? 'zh' : 'en') . ':' . $zone . ':' . $label;
$GLOBALS['FD_NAMECHECK_CACHE_KEY'] = $cacheKey;
if (function_exists('whois_cache_get') && function_exists('whois_cache_put')) {
    try {
        $cached = whois_cache_get($cacheKey, 1);
        if ($cached !== null && (string)($cached['source'] ?? '') === 'namecheck') {
            $payload = json_decode((string)($cached['payload'] ?? ''), true);
            if (is_array($payload)) {
                // Actions are request-specific, not part of the shared availability result.
                if (!empty($payload['register_url'])) {
                    $payload['register_url'] = $registerUrl;
                }
                if (!empty($payload['whois_url'])) {
                    // Local nested links follow the same locale; external provider links stay untouched.
                    if (isset($payload['whois']['url']) && $payload['whois']['url'] === $payload['whois_url']) {
                        $payload['whois']['url'] = $whoisUrl;
                    }
                    $payload['whois_url'] = $whoisUrl;
                }
                echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
    } catch (Throwable $e) {
        // Fall through to a fresh check.
    }
}
$provider    = function_exists('publish_provider') ? (string)publish_provider($zone) : '';
$providerLabel = function_exists('publish_provider_label') ? (string)publish_provider_label($provider) : $provider;
$isDnshe     = $provider === 'dnshe';
$isZerexa    = $provider === 'zerexa';

/* ------------------------------------------------------------------ 1. the registry's own table */

$local = db_one(
    "SELECT id, name, status, created_at, updated_at
       FROM domains
      WHERE name = ? AND status IN ('pending', 'active', 'suspended')
      LIMIT 1",
    [$fqdn]
);

if ($local !== null) {
    $recordRows = db_all(
        'SELECT type, COUNT(*) AS n FROM records WHERE domain_id = ? GROUP BY type ORDER BY type',
        [(int)$local['id']]
    ) ?: [];
    $recordTotal = 0;
    $types = [];
    foreach ($recordRows as $row) {
        $recordTotal += (int)$row['n'];
        $types[] = (string)$row['type'];
    }

    $text = function_exists('whois_internal_text') ? whois_internal_text($fqdn) : null;
    $send([
        'available' => false,
        'message' => $zh ? $fqdn . ' 已被注册' : $fqdn . ' is taken',
        'detail' => $zh
            ? '这个域名通过 FreeDns 注册，解析也由 FreeDns 管理。'
            : 'This name is registered through FreeDns and its DNS is managed by FreeDns.',
        'via' => 'freedns',
        'via_label' => $zh ? '通过 FreeDns 注册' : 'Registered through FreeDns',
        'provider' => 'freedns',
        'provider_label' => 'FreeDns',
        'whois' => [
            'domain' => (string)$local['name'],
            'status' => (string)$local['status'],
            'registered_at' => (string)$local['created_at'],
            'updated_at' => (string)$local['updated_at'],
            'records' => $recordTotal,
            'types' => $types,
            'provider' => 'FreeDns',
            'text' => $text,
            'url' => $whoisUrl,
        ],
        'register_url' => $registerUrl,
        'whois_url' => $whoisUrl,
    ]);
}

/* Public registration can be paused independently of the partner API and per-zone flags.  Do this
 * after the local lookup so existing holders still get the normal "taken" answer, but never advertise
 * a Zerexa name as available to register while the gate is closed. */
if ($isZerexa && function_exists('zerexa_registration_enabled') && !zerexa_registration_enabled()) {
    $send([
        'available' => null,
        'message' => $zh ? '该后缀暂时不接受新注册' : 'That suffix is not accepting new registrations',
        'detail' => function_exists('zerexa_registration_paused_message')
            ? zerexa_registration_paused_message()
            : ($zh ? '请稍后再试。' : 'Please try again later.'),
        'provider' => 'zerexa',
        'provider_label' => 'Zerexa Domains',
        'whois' => null,
        'register_url' => '',
        'whois_url' => $whoisUrl,
    ]);
}

/* ------------------------------------------------------------------ 2. the upstream provider */

if (function_exists('publish_zone_ready') && !publish_zone_ready($zone)) {
    $send([
        'available' => null,
        'message' => $zh ? $fqdn . ' 暂时无法确认' : $fqdn . ' could not be confirmed',
        'detail' => $zh
            ? '这个后缀目前不接受新注册，请稍后再试。'
            : 'That suffix is not accepting new names right now.',
        'provider' => $provider,
        'provider_label' => $providerLabel,
        'register_url' => $registerUrl,
        'whois_url' => $whoisUrl,
    ]);
}

$probe = function_exists('publish_name_available') ? publish_name_available($zone, $fqdn) : ['ok' => false, 'available' => null];
$available = $probe['available'] ?? null;

if ($available === false) {
    if ($isDnshe) {
        $send([
            'available' => false,
            'message' => $zh ? $fqdn . ' 已被注册' : $fqdn . ' is taken',
            'detail' => $zh
                ? '这个域名是在 DNSHE（dnshe.com）注册的，不由 FreeDns 管理；请到 DNSHE 查询或联系其支持。'
                : 'This name is registered at DNSHE (dnshe.com) and is not managed by FreeDns; look it up there or contact their support.',
            'via' => 'dnshe',
            'via_label' => $zh ? '在 DNSHE（dnshe.com）注册' : 'Registered at DNSHE (dnshe.com)',
            'provider' => 'dnshe',
            'provider_label' => 'DNSHE',
            'whois' => [
                'domain' => $fqdn,
                'status' => '',
                'registered_at' => '',
                'updated_at' => '',
                'records' => 0,
                'types' => [],
                'provider' => 'DNSHE (dnshe.com)',
                'text' => $zh
                    ? $fqdn . "\n\n这个域名在 DNSHE（dnshe.com）注册，FreeDns 只负责本注册局的域名。\n"
                      . "要查询或处理它，请使用 DNSHE 的面板/支持渠道。\n"
                    : $fqdn . "\n\nThis name is registered at DNSHE (dnshe.com); FreeDns only manages its own names.\n"
                      . "Use the DNSHE panel or their support to look it up.\n",
                'url' => 'https://dnshe.com/',
            ],
            'register_url' => $registerUrl,
            'whois_url' => $whoisUrl,
        ]);
    }

    if ($isZerexa) {
        $send([
            'available' => false,
            'message' => $zh ? $fqdn . ' 已被占用' : $fqdn . ' is taken',
            'detail' => $zh
                ? '这个域名已在 Zerexa Domains 注册，不在 FreeDns 名下；请到 Zerexa 查询或联系其支持。'
                : 'This name is registered at Zerexa Domains and is not held by FreeDns; look it up there or contact their support.',
            'via' => 'zerexa',
            'via_label' => $zh ? '已在 Zerexa Domains 注册' : 'Registered at Zerexa Domains',
            'provider' => 'zerexa',
            'provider_label' => 'Zerexa Domains',
            'whois' => [
                'domain' => $fqdn,
                'status' => '',
                'registered_at' => '',
                'updated_at' => '',
                'records' => 0,
                'types' => [],
                'provider' => 'Zerexa Domains',
                'text' => $fqdn . "\n\nThis name is registered at Zerexa Domains (nic.fj.kg); FreeDns only manages its own names.\n",
                'url' => 'https://nic.fj.kg/api/whois?domain=' . rawurlencode($fqdn),
            ],
            'register_url' => $registerUrl,
            'whois_url' => $whoisUrl,
        ]);
    }

    $send([
        'available' => false,
        'message' => $zh ? $fqdn . ' 已被占用' : $fqdn . ' is taken',
        'detail' => $zh
            ? '这个名字在 DNS 服务商（' . $providerLabel . '）那边已经存在，因此不能再注册。'
            : 'The DNS provider (' . $providerLabel . ') already holds this name, so it cannot be registered.',
        'via' => 'provider',
        'via_label' => $zh
            ? '已被 DNS 服务商（' . $providerLabel . '）占用'
            : 'Held by the DNS provider (' . $providerLabel . ')',
        'provider' => $provider,
        'provider_label' => $providerLabel,
        'whois' => [
            'domain' => $fqdn,
            'status' => '',
            'registered_at' => '',
            'updated_at' => '',
            'records' => 0,
            'types' => [],
            'provider' => $providerLabel,
            'text' => $zh
                ? $fqdn . "\n\n这个名字在 DNS 服务商（" . $providerLabel . "）那边已经存在，FreeDns 无法签发它。\n"
                : $fqdn . "\n\nThis name already exists at the DNS provider (" . $providerLabel . "), so FreeDns cannot issue it.\n",
            'url' => $whoisUrl,
        ],
        'register_url' => $registerUrl,
        'whois_url' => $whoisUrl,
    ]);
}

if ($available === true) {
    $availableDetail = $isZerexa
        ? ($zh
            ? '由 Zerexa Domains 提供，注册后由 Zerexa DNS 托管解析；不占用本站普通名额。'
            : 'Provided through Zerexa Domains and hosted by Zerexa DNS; it does not consume the ordinary FreeDNS allowance.')
        : ($zh
            ? '免费注册，续期免费；注册后立即开通，解析记录马上生效。'
            : 'Free to register and free to renew; the name is issued right away and its records go live at once.');
    $send([
        'available' => true,
        'message' => $zh ? $fqdn . ' 可以注册' : $fqdn . ' is available',
        'detail' => $availableDetail,
        'via' => null,
        'via_label' => $zh ? '可用 · 免费注册' : 'Available · free to register',
        'provider' => $provider,
        'provider_label' => $providerLabel,
        'whois' => null,
        'register_url' => $registerUrl,
        'whois_url' => $whoisUrl,
    ]);
}

$send([
    'available' => null,
    'message' => $zh ? $fqdn . ' 暂时无法确认' : $fqdn . ' could not be confirmed',
    'detail' => $zh
        ? 'DNS 服务商没有给出答复，无法确认是否可注册；仍可以提交，最终以发布结果为准。'
        : 'The DNS provider did not answer, so availability is unconfirmed; you can still submit and the publish result is final.',
    'provider' => $provider,
    'provider_label' => $providerLabel,
    'register_url' => $registerUrl,
    'whois_url' => $whoisUrl,
]);
