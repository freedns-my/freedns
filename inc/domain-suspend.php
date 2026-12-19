<?php
declare(strict_types=1);

/**
 * freedns.my - when a name is suspended, take its DNS records with it.
 *
 * Suspension used to be just a status update in some paths: the public record disappeared only if the
 * provider was reachable, while `records` stayed in the console. This helper removes the published
 * records and the local rows together, and is used by every suspension path.
 */

function suspend_domain_clear_records(int $domainId, string $reason = '', string $actor = 'system'): array
{
    $result = ['ok' => false, 'remote' => false, 'records' => 0, 'error' => ''];
    if ($domainId <= 0) {
        return $result;
    }
    $domain = db_one('SELECT * FROM domains WHERE id = ? LIMIT 1', [$domainId]);
    if ($domain === null) {
        return $result;
    }
    $name = (string)$domain['name'];
    $zone = (string)$domain['zone'];

    /* Remote first: remove the provider records, if a provider is configured for this suffix. */
    try {
        $provider = function_exists('publish_provider') ? publish_provider($zone) : '';
        $providerRef = (int)($domain['provider_ref'] ?? 0);
        if ($provider === 'zerexa' && function_exists('zerexa_remove_domain')) {
            /* Zerexa: first put a delegated name back on Zerexa DNS, then delete its records.  The
             * generic route below would call publish_sync_domain() while the row is already
             * suspended - Zerexa sync refuses that - and would leave custom NS in place. */
            if (function_exists('ns_domain_delegated') && ns_domain_delegated($domainId)
                && function_exists('zerexa_ns_reset')) {
                $reset = zerexa_ns_reset($domain);
                if (empty($reset['ok'])) {
                    $result['error'] = 'provider: ' . (string)($reset['error'] ?? 'could not restore Zerexa DNS');
                }
            }
            $removed = zerexa_remove_domain($domainId, $zone, false);
            if (!empty($removed['ok'])) {
                $result['remote'] = true;
                if (function_exists('publish_forget_mapping')) {
                    publish_forget_mapping($domainId);
                }
            } else {
                $result['error'] = ($result['error'] !== '' ? $result['error'] . '; ' : '')
                    . 'provider: ' . (string)($removed['error'] ?? 'unknown');
            }
        } elseif (function_exists('publish_zone_ready') && publish_zone_ready($zone)
            && !($provider === 'dnshe' && $providerRef <= 0)) {
            $sync = publish_sync_domain($domainId, $name, $zone, [], false);
            if (!empty($sync['ok'])) {
                $result['remote'] = true;
                if (function_exists('publish_forget_mapping')) {
                    publish_forget_mapping($domainId);
                }
            } else {
                $result['error'] = 'provider: ' . (string)($sync['error'] ?? 'unknown');
            }
        } else {
            $result['remote'] = true; // nothing configured to remove
        }
    } catch (Throwable $e) {
        $result['error'] = 'provider: ' . $e->getMessage();
    }

    /* Local rows go regardless: a suspended name must not keep a record list in the console. */
    try {
        $result['records'] = (int)db_value('SELECT COUNT(*) FROM records WHERE domain_id = ?', [$domainId], 0);
    } catch (Throwable $e) {
        $result['records'] = 0;
    }
    foreach (['records', 'dns_records', 'change_requests'] as $table) {
        try {
            db_query('DELETE FROM ' . $table . ' WHERE domain_id = ?', [$domainId]);
        } catch (Throwable $e) {
            // an optional table can be missing on an old installation
        }
    }
    try {
        db_query('UPDATE domains SET delegated = 0, nameservers = NULL, glue = NULL, updated_at = NOW()
                   WHERE id = ?', [$domainId]);
    } catch (Throwable $e) {
        // older schema may not have every column
    }
    try {
        if (function_exists('ns_clear') && function_exists('ns_domain_delegated')) {
            $fresh = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
            // ns_domain_delegated may read the old row; only if it still reports a delegation.
            if ($fresh !== null && ns_domain_delegated($domainId)) {
                ns_clear($fresh);
            }
        }
    } catch (Throwable $e) {
        // best effort
    }

    $result['ok'] = $result['error'] === '';
    try {
        log_action('domain_suspend_records_cleared', 'domain', $domainId,
            $name . ': ' . $result['records'] . ' local record(s); remote='
            . ($result['remote'] ? 'cleared' : 'not cleared') . '; ' . $reason . ' by ' . $actor);
    } catch (Throwable $e) {
        // logging must not block the suspension
    }

    return $result;
}
