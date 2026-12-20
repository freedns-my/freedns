<?php
declare(strict_types=1);

/**
 * freedns.my - own name servers (delegation) for the suffixes whose upstream allows it.
 *
 * When a holder switches on his own name servers, the registry stops answering for that name: the
 * records it pushed upstream are removed and only the NS records are published. From then on the name
 * resolves through the holder's own DNS service. Name servers must live outside the delegated name
 * (glue records are not supported), which covers the usual external DNS providers.
 * Switching back removes the delegation - the records have to be entered again, because they were taken
 * down when the delegation started.
 */

/** True when the columns of this release exist. */
function ns_columns_ready(): bool
{
    if (isset($GLOBALS['FD_NS_COLS'])) {
        return (bool)$GLOBALS['FD_NS_COLS'];
    }

    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM domains LIKE 'delegated'") !== null
            && db_one("SHOW COLUMNS FROM zones LIKE 'allow_ns'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_NS_COLS'] = $ready;

    return $ready;
}

/** Does this suffix allow its holders to bring their own name servers? */
function ns_zone_allows(string $zoneName): bool
{
    $zone = zone_by_name($zoneName);

    return ns_columns_ready() && $zone !== null && (int)($zone['allow_ns'] ?? 0) === 1;
}

function ns_domain_delegated(int $domainId): bool
{
    if (!ns_columns_ready() || $domainId <= 0) {
        return false;
    }

    return (int)db_value('SELECT delegated FROM domains WHERE id = ?', [$domainId], 0) === 1;
}

/** The stored name servers of one name, as a list. */
function ns_of_domain(array $domain): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string)($domain['nameservers'] ?? '')) ?: [] as $entry) {
        $entry = strtolower(trim($entry, " \t\n\r."));
        if ($entry !== '') {
            $out[] = $entry;
        }
    }

    return $out;
}

/**
 * Checks a submitted delegation and returns the cleaned data.
 *
 * Glue is not supported: a name server that lives inside the delegated name itself cannot be reached
 * without it, so it is refused with a message pointing at external name servers instead.
 *
 * @return array{ok: bool, error: string, nameservers: string}
 */
function ns_validate(array $domain, array $nameservers): array
{
    $name = strtolower((string)$domain['name']);
    $zone = strtolower((string)$domain['zone']);

    $clean = [];
    foreach ($nameservers as $entry) {
        $host = strtolower(trim((string)$entry, " \t\n\r."));
        if ($host === '') {
            continue;
        }
        if (!whois_valid_domain($host)) {
            return ['ok' => false, 'error' => t('val.ns_host', $host), 'nameservers' => ''];
        }
        if ($host === $name || !str_contains($host, '.')) {
            return ['ok' => false, 'error' => t('val.ns_host', $host), 'nameservers' => ''];
        }
        if (str_ends_with($host, '.' . $name)) {
            return ['ok' => false, 'error' => t('val.ns_inside', $host), 'nameservers' => ''];
        }
        // Never let a name point back at this registry: that would resolve in a circle.
        if ($host === 'ns1.' . $zone || $host === 'ns2.' . $zone || whois_own_zone($host) !== '') {
            return ['ok' => false, 'error' => t('val.ns_ours'), 'nameservers' => ''];
        }
        if (!in_array($host, $clean, true)) {
            $clean[] = $host;
        }
    }

    if (count($clean) < 2) {
        return ['ok' => false, 'error' => t('val.ns_few'), 'nameservers' => ''];
    }
    if (count($clean) > 4) {
        return ['ok' => false, 'error' => t('val.ns_many'), 'nameservers' => ''];
    }

    return ['ok' => true, 'error' => '', 'nameservers' => implode("\n", $clean)];
}

/**
 * True when two NS lists (newline/comma separated) contain the same set of host names.
 * Order, case and a trailing dot do not matter.
 */
function ns_same_delegation(string $stored, string $requested): bool
{
    $clean = static function (string $value): array {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim($value))) ?: [] as $host) {
            $host = rtrim(trim($host), '.');
            if ($host !== '') {
                $out[$host] = true;
            }
        }
        $hosts = array_keys($out);
        sort($hosts);

        return $hosts;
    };
    $a = $clean($stored);
    $b = $clean($requested);

    return $a !== [] && $a === $b;
}

/** Publishes the delegation (NS records) and takes the registry's own records down. */
function ns_apply(array $domain, string $nameservers): array
{
    $domainId = (int)$domain['id'];
    $name     = (string)$domain['name'];
    $zone     = (string)$domain['zone'];

    if (!ns_zone_allows($zone)) {
        return ['ok' => false, 'error' => t('val.ns_zone_off')];
    }
    if ((string)$domain['status'] !== 'active') {
        return ['ok' => false, 'error' => t('val.ns_not_active')];
    }
    if (!publish_zone_ready($zone)) {
        return ['ok' => false, 'error' => t('val.ns_publish')];
    }

    // Zerexa keeps its own authoritative NS setting: partner /update changes the delegation
    // directly, so the generic "publish NS records" route (which Zerexa DNS does not accept) is
    // bypassed here.
    if (function_exists('publish_provider') && publish_provider($zone) === 'zerexa' && function_exists('zerexa_ns_apply')) {
        return zerexa_ns_apply($domain, $nameservers);
    }

    // The provider has to be able to publish NS records at all. DNSHE and ANYNS cannot, so a
    // delegation there would be saved and then silently dropped at publish time - refuse it here
    // instead, with a message that says why.
    $nsProvider = function_exists('publish_provider') ? publish_provider($zone) : '';
    $nsTypes    = function_exists('provider_record_types_for') ? provider_record_types_for($nsProvider) : [];
    if ($nsProvider !== '' && !in_array('NS', $nsTypes, true)) {
        return ['ok' => false, 'error' => t('val.ns_provider', publish_provider_label($nsProvider))];
    }
    /*
     * Applying the same delegation again is a no-op. Clients sometimes retry a slow request or
     * submit the form twice; without this check every retry would read all records and re-write
     * the same NS set at the provider. Check the saved state before making any API request.
     */
    $freshDomain = db_one('SELECT id, delegated, nameservers, glue FROM domains WHERE id = ?', [$domainId]);
    if ($freshDomain !== null
        && (int)($freshDomain['delegated'] ?? 0) === 1
        && trim((string)($freshDomain['glue'] ?? '')) === ''
        && ns_same_delegation((string)($freshDomain['nameservers'] ?? ''), $nameservers)) {
        return ['ok' => true, 'error' => '', 'created' => 0, 'updated' => 0, 'deleted' => 0];
    }
    // The delegation itself, in the shape the publishing layer expects.
    /* A name keeps working only if the provider accepts the new NS set. It refuses any write to a name that
     * still carries a conflicting record - most often the CNAME the registry itself pushed while the name was
     * proxied - so those apex records are removed first. Records on sub-names are left alone. */
    $nsClean = function_exists('dnshe_records_of_subdomain') && publish_provider($zone) === 'dnshe'
        ? dnshe_records_of_subdomain((int)($domain['provider_ref'] ?? 0), $zone, dnshe_label($name, $zone))
        : ['ok' => false, 'records' => []];
    if (!empty($nsClean['ok'])) {
        foreach ((array)($nsClean['records'] ?? []) as $row) {
            $rowName = strtolower((string)($row['name'] ?? ''));
            $rowType = strtoupper((string)($row['type'] ?? ''));
            if ($rowType === 'NS' || ($rowName !== '@' && $rowName !== '')) {
                continue;
            }
            $gone = dnshe_request('dns_records', 'delete', ['id' => (int)($row['id'] ?? 0)], 'POST', $zone);
            log_action('ns_apex_cleared', 'domain', $domainId, $rowType . ' ' . (string)($row['content'] ?? '')
                . ': ' . (!empty($gone['ok']) ? 'deleted' : 'failed'));
            usleep(200000);
        }
    }

    $records = [];
    foreach (preg_split('/[\r\n]+/', $nameservers) ?: [] as $host) {
        $host = trim($host);
        if ($host !== '') {
            $records[] = ['sub' => '', 'type' => 'NS', 'value' => $host];
        }
    }
    $sync = publish_sync_domain($domainId, $name, $zone, $records, false);
    if (!$sync['ok']) {
        return ['ok' => false, 'error' => $sync['error'], 'log' => $sync['log'] ?? []];
    }

    publish_store_mapping($domainId, $sync['rows']);
    db_query('UPDATE domains SET delegated = 1, nameservers = ?, glue = NULL, updated_at = NOW() WHERE id = ?',
        [$nameservers, $domainId]);
    log_action('ns_delegated', 'domain', $domainId,
        $name . ' -> ' . str_replace("\n", ', ', $nameservers));

    return ['ok' => true, 'error' => '', 'created' => (int)$sync['created'], 'updated' => (int)$sync['updated'],
        'deleted' => (int)$sync['deleted']];
}

/** Withdraws the delegation: the name returns to this registry, its records have to be filled in again. */
function ns_clear(array $domain): array
{
    $domainId = (int)$domain['id'];
    $name     = (string)$domain['name'];
    $zone     = (string)$domain['zone'];

    if (!ns_domain_delegated($domainId)) {
        return ['ok' => true, 'error' => ''];
    }

    if (function_exists('publish_provider') && publish_provider($zone) === 'zerexa' && function_exists('zerexa_ns_clear')) {
        return zerexa_ns_clear($domain);
    }

    // Publish the (empty) registry record set: that removes the NS and glue records we pushed.
    $sync = publish_sync_domain($domainId, $name, $zone, [], false);
    if (!$sync['ok']) {
        return ['ok' => false, 'error' => $sync['error']];
    }

    /*
     * Do not treat "zero NS records upstream" as a failed clear. Publishing the empty set is exactly
     * how the delegation is withdrawn, so a DNSHE name that really had NS now reports none - which
     * is success. Keeping `delegated = 1` locally after the upstream NS are gone used to leave the
     * console and the API with a name that looked delegated while its live NS were empty, and made
     * every further clear fail the same way.
     */

    publish_forget_mapping($domainId);
    db_query('UPDATE domains SET delegated = 0, nameservers = NULL, glue = NULL, updated_at = NOW() WHERE id = ?',
        [$domainId]);
    log_action('ns_delegation_removed', 'domain', $domainId, $name . ' answers through this registry again');

    return ['ok' => true, 'error' => ''];
}


/**
 * The authoritative name servers of a suffix: what the parent zone delegates it to.
 *
 * That is exactly what the holder sees as "the provider's name servers": pvf.cc is served by
 * ns1.freedns.my / ns2.freedns.my, kz.ci by DNSHE's a.ns.dnshe.org / b.ns.dnshe.org, a Cloudflare
 * suffix by its Cloudflare pair, and so on. The answer is resolved from DNS, so a provider changing
 * its name servers does not need a code change; a small provider fallback covers a resolver hiccup.
 *
 * @return string[] lower-case host names, sorted
 */
function ns_zone_default_servers(string $zoneName): array
{
    static $cache = [];
    $zone = strtolower(trim($zoneName, " \t."));
    if ($zone === '') {
        return [];
    }
    if (isset($cache[$zone])) {
        return $cache[$zone];
    }

    /* vc.ci is a special case: its parent zone is delegated to DNSHE's own resolver names, not to the
     * generic ns.dnshe.org pair, and the holder asked for those two explicitly. */
    $forced = [
        'vc.ci' => ['ns1.dnshe.org', 'ns2.dnshe.org'],
    ];
    if (isset($forced[$zone])) {
        $cache[$zone] = $forced[$zone];

        return $cache[$zone];
    }

    $found = [];
    if (function_exists('dns_get_record')) {
        $rows = @dns_get_record($zone, DNS_NS);
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $host = rtrim(strtolower((string)($row['target'] ?? '')), '.');
                if ($host !== '' && str_contains($host, '.')) {
                    $found[$host] = true;
                }
            }
        }
    }

    if ($found === []) {
        $provider = function_exists('publish_provider') ? (string)publish_provider($zone) : '';
        $byProvider = [
            'dnshe'      => ['a.ns.dnshe.org', 'b.ns.dnshe.org'],
            'spaceship'  => ['launch1.spaceship.net', 'launch2.spaceship.net'],
            'anyns'      => ['ns1.freedns.my', 'ns2.freedns.my'],
            'zerexa'     => ['ns1.dns.zerexa.net', 'ns2.dns.zerexa.net'],
        ];
        if ($zone === 'pvf.cc') {
            $byProvider['anyns'] = ['ns1.freedns.my', 'ns2.freedns.my'];
        }
        foreach (($byProvider[$provider] ?? []) as $host) {
            $found[$host] = true;
        }
    }

    $list = array_keys($found);
    sort($list, SORT_STRING);
    $cache[$zone] = $list;

    return $list;
}

/** What the name actually resolves through: the custom delegation, or the suffix's provider set. */
function ns_effective_of_domain(array $domain): array
{
    if (ns_domain_delegated((int)($domain['id'] ?? 0))) {
        return ns_of_domain($domain);
    }

    return ns_zone_default_servers((string)($domain['zone'] ?? ''));
}

/**
 * Human-readable DNS service behind a suffix. The database provider is only the fallback: pvf.cc is
 * published through DNSHE's API but resolves through ns1.freedns.my / ns2.freedns.my, so the answer
 * follows the actual name servers the suffix delegates to.
 */
function ns_zone_provider_label(string $zoneName): string
{
    $known = [
        'freedns.my'     => 'FreeDNS',
        'dnshe.org'      => 'DNSHE',
        'cloudflare.com' => 'Cloudflare',
        'spaceship.net'  => 'Spaceship',
        'zerexa.net'     => 'Zerexa Domains',
    ];
    foreach (ns_zone_default_servers($zoneName) as $host) {
        foreach ($known as $suffix => $label) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return $label;
            }
        }
    }

    if (!function_exists('publish_provider')) {
        return '';
    }

    return (string)publish_provider_label(publish_provider($zoneName));
}

/**
 * Wording for "delegation removed".  Zerexa keeps the console's record set and republishes it when
 * the name returns to Zerexa DNS, so the generic "fill them in again" notice would be untrue there.
 */
function ns_cleared_message(string $zoneName): string
{
    if (function_exists('zerexa_is_zone') && zerexa_is_zone($zoneName)) {
        return (function_exists('is_zh') && is_zh())
            ? '已恢复由 Zerexa DNS 托管，控制台现有解析记录已重新发布。'
            : 'The delegation was removed: the name answers through Zerexa DNS again and the existing records were republished.';
    }

    return t('ns.cleared');
}

/** The warning shown before switching a delegated name back to the registry's DNS. */
function ns_switch_warning_text(string $zoneName): string
{
    if (function_exists('zerexa_is_zone') && zerexa_is_zone($zoneName)) {
        return (function_exists('is_zh') && is_zh())
            ? '切换回 Zerexa DNS 后，控制台里现有的解析记录会自动重新发布，无需手工重填。'
            : 'Switching back to Zerexa DNS automatically republishes the records currently stored in the console; nothing has to be typed in again.';
    }

    return t('ns.switch_warning');
}
