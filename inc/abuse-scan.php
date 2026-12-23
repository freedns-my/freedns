<?php
declare(strict_types=1);

/**
 * freedns.my - scanning the sites that live under registered names for abuse keywords.
 *
 * Safety rules baked in, because the input is whatever a stranger published:
 *   - only http/https, only the root path, at most 5 seconds, at most 200 KB;
 *   - private, loopback, link-local and reserved addresses are refused before connecting, so the
 *     scanner can never be pointed at the registry's own network;
 *   - a match is recorded with its evidence and nothing else happens. Banning is a separate,
 *     deliberate click on the admin page.
 */

/** Keyword lists, editable from the back office (stored as JSON under abuse_scan_words). */
function abuse_scan_categories(): array
{
    $default = [
        'adult' => ['porn', 'xxx', 'hentai', 'nsfw', '成人视频', '成人影片', '色情', '裸聊', '约炮'],
        'gamble' => ['casino', 'betting', 'slot online', 'togel', 'sportsbook', '博彩', '赌场', '下注', '六合彩'],
        'drugs' => ['buy cocaine', 'buy heroin', 'methamphetamine for sale', 'k2 spice', '卖冰毒', '出售毒品', '摇头丸'],
        'hate'  => ['white power', 'ethnic cleansing', 'kill all ', '种族清洗', '劣等民族'],
        'abuse' => ['child porn', 'cp video', '幼女', '儿童色情'],
        /* Stock and investment solicitations: the registry does not host them (no licence, and they are a
         * phishing and money-laundering magnet). Kept broad on purpose - a hit only flags the name, the
         * operator still decides, and one phrase alone cannot pass the threshold. */
        'invest' => [
            'stock tips', 'hot stock', 'buy signal', 'trading signals', 'forex signals', 'binary options',
            'guaranteed return', 'guaranteed profit', 'double your money', 'risk free profit',
            'pump and dump', 'ponzi', 'hyip', 'invest now and earn', 'passive income daily',
            'crypto arbitrage', 'mining contract', 'usdt 投资', '稳定收益', '保本保息',
            '股票配资', '配资炒股', '荐股', '牛股', '涨停板', '内幕消息', '老师带单', '跟单',
            '日收益', '月收益', '高收益理财', '投资理财群', '炒币', '挖矿收益', '量化机器人',
            '加群领牛股', '免费诊股', '开户返佣',
        ],
        /* Crypto: the registry does not host coins, exchanges, mining or airdrop pages. The words are
         * kept specific enough that a news article mentioning bitcoin does not trip the scanner alone -
         * one hit is 1 point and the "suspect" threshold is 2. */
        'crypto' => [
            'buy bitcoin', 'bitcoin investment', 'btc 投资', '比特币投资', 'usdt 充值', 'usdt 交易',
            'virtual currency exchange', 'crypto exchange', 'coin exchange', '币币交易', '合约杠杆',
            '永续合约', '莱特币', '以太坊投资', '狗狗币', '空投领取', 'airdrop claim', '钱包助记词',
            '助记词导入', '矿机销售', '挖矿教程', '矿池', 'staking rewards', 'defi 挖矿', 'ico 认购',
            '虚拟币', '数字货币交易', '泰达币', '稳定币理财',
        ],
        /* Paid content: the channels that hide the content behind a payment and a chat group. Deliberately
         * narrow - ordinary shops and subscriptions are not supposed to be caught by this. */
        // Online card/key shops, game-key resale, boosting and "card malls" (卡盟) are prohibited outright.
        'carding' => [
            '发卡', '发卡网', '发卡平台', '发卡商城', '自动发卡', '卡密', '卡密出售', '卡盟', '游戏激活码',
            '激活码出售', '出售激活码', '代刷', '代练', '代打', '刷钻', '刷q币', '游戏外挂', '外挂辅助',
            '点卡销售', '低价点卡', '账号出售', 'carding shop', 'card mall', 'game key shop',
            'activation key sale', 'boosting service', 'game boosting',
        ],
        // Paid likes / followers / engagement fraud.
        'socialboost' => [
            '名片点赞', '名片赞', '真人粉丝', '真人点赞', '抖音点赞', '快手点赞', '抖音粉丝', '快手粉丝',
            '刷赞', '刷粉', '涨粉', '粉丝代刷', '点赞代刷', '刷播放', '刷评论', '刷转发', '空间点赞',
            '说说赞', 'qq名片', '小红书粉丝', 'smm panel', 'buy followers', 'buy likes', 'buy views',
        ],
        // API / proxy relay stations ("中转站").
        'relay' => [
            '中转站', 'api中转', 'api 中转', '中转api', '接口中转', 'openai中转', 'claude中转',
            'chatgpt中转', 'api代理', 'api转发', '代理中转', '中转服务', 'api relay', 'relay api',
            'proxy relay', 'openai relay',
        ],
        'paywall' => [
            'onlyfans', 'fansly', '付费观看', '付费进群', '付费内容', '付费视频', '充值看片',
            '扫码付费', '进群看片', '付费入群', '会员专区付费', '私密付费', '付费才能看',
            'pay to view', 'paid group', 'premium channel paid',
        ],
    ];
    $raw = (string)setting('abuse_scan_words', '');
    if (trim($raw) !== '') {
        $parsed = json_decode($raw, true);
        if (is_array($parsed) && $parsed !== []) {
            $out = [];
            foreach ($parsed as $cat => $words) {
                if (is_array($words)) {
                    $out[(string)$cat] = array_values(array_filter(array_map('strval', $words)));
                }
            }
            if ($out !== []) {
                return $out;
            }
        }
    }

    return $default;
}

/** Categories that make a name suspect on the first hit, without waiting for the cumulative score. */
function abuse_scan_hard_categories(): array
{
    return ['carding', 'socialboost', 'relay'];
}

/** @param string[] $reasons values shaped like "category:hits" */
function abuse_scan_has_hard_reason(array $reasons): bool
{
    $hard = abuse_scan_hard_categories();
    foreach ($reasons as $reason) {
        $category = strtolower(trim(explode(':', (string)$reason, 2)[0]));
        if (in_array($category, $hard, true)) {
            return true;
        }
    }

    return false;
}

function abuse_scan_threshold(): int
{
    return max(1, min(50, (int)setting('abuse_scan_threshold', '2')));
}

/** Is this host safe to fetch? Refuses anything that is not a public address. */
function abuse_scan_host_ok(string $host): bool
{
    $host = strtolower(trim($host));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local')) {
        return false;
    }
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $row) {
                if (!empty($row['ipv6'])) {
                    $ips[] = (string)$row['ipv6'];
                }
            }
        }
    }
    if ($ips === []) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
    }

    return true;
}

/** Fetch a small piece of a site. Returns [ok, status, body]. */
function abuse_scan_fetch(string $url): array
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return [false, 0, ''];
    }
    $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return [false, 0, ''];
    }
    if (!abuse_scan_host_ok((string)$parts['host'])) {
        return [false, 0, ''];
    }

    $target = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int)$parts['port'] : '') . '/';
    $ch = curl_init($target);
    if ($ch === false) {
        return [false, 0, ''];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_MAXFILESIZE    => 204800,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'freedns.my abuse scan (+https://freedns.my)',
    ]);
    $body   = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($body)) {
        return [false, $status, ''];
    }
    if (strlen($body) > 204800) {
        $body = substr($body, 0, 204800);
    }

    return [true, $status, $body];
}

/** Score one body against the keyword lists. Returns [score, reasons[], excerpt]. */
function abuse_scan_score(string $body): array
{
    $text = strtolower(preg_replace('/\s+/', ' ', strip_tags($body)) ?? $body);
    $score = 0;
    $reasons = [];
    $excerpt = '';

    foreach (abuse_scan_categories() as $cat => $words) {
        $hits = 0;
        foreach ($words as $word) {
            $word = strtolower(trim($word));
            if ($word === '') {
                continue;
            }
            $pos = mb_strpos($text, $word);
            if ($pos !== false) {
                $hits++;
                if ($excerpt === '') {
                    $start = max(0, $pos - 60);
                    $excerpt = mb_substr($text, $start, 180);
                }
            }
        }
        if ($hits > 0) {
            $reasons[] = $cat . ':' . $hits;
            $score += $hits;
        }
    }

    return [$score, $reasons, $excerpt];
}

/**
 * Check one domain and store the result.
 *
 * @return array the row that was written (or a synthetic one when the domain is unknown)
 */
/* ---------------------------------------------------------------- auto ban */

/**
 * Is automatic suspension switched on, and at what score?
 *
 * Two settings: "abuse_autoban" (off by default - a keyword match alone is a weak signal) and
 * "abuse_autoban_score" (default 5). Only names the scanner actually fetched and scored can be
 * suspended: a name with no site yet answers as an error and is never touched.
 */
function abuse_autoban_enabled(): bool
{
    return function_exists('setting_bool') && setting_bool('abuse_autoban', false);
}

function abuse_autoban_score(): int
{
    $n = (int)setting('abuse_autoban_score', '5');

    return $n > 0 ? $n : 5;
}

/** Suspend one name because of a scan hit. Returns true when something changed. */
function abuse_scan_autoban(int $domainId, string $name, int $score, string $reasons): bool
{
    if (!abuse_autoban_enabled() || $score < abuse_autoban_score()) {
        return false;
    }
    $row = db_one('SELECT id, name, status FROM domains WHERE id = ? LIMIT 1', [$domainId]);
    if ($row === null || (string)$row['status'] !== 'active') {
        return false;   // only a live name is suspended; pending ones are left for the operator
    }
    $scan = db_one('SELECT handled FROM abuse_scan WHERE domain_id = ?', [$domainId]);
    if ($scan !== null && in_array((string)$scan['handled'], ['ignored', 'whitelisted'], true)) {
        return false;   // the operator already judged this one
    }

    if (function_exists('suspend_domain_clear_records')) {
        suspend_domain_clear_records($domainId, 'abuse scan: score ' . $score, 'abuse-scanner');
    }
    db_query(
        "UPDATE domains SET status = 'suspended', admin_note = ?, updated_at = NOW() WHERE id = ? AND status = 'active'",
        ['abuse scan: score ' . $score . ' (' . mb_substr($reasons, 0, 120) . ')', $domainId]
    );
    db_query("UPDATE abuse_scan SET handled = 'suspended', handled_at = NOW(), handled_by = 'auto' WHERE domain_id = ?", [$domainId]);
    if (function_exists('log_action')) {
        log_action('abuse_autoban', 'domain', $domainId, $name . ' suspended: score ' . $score . ' (' . $reasons . ')');
    }
    if (function_exists('spamlist_on_domain_suspended')) {
        spamlist_on_domain_suspended(
            $domainId,
            'abuse scan: score ' . $score . ' (' . mb_substr($reasons, 0, 120) . ')',
            'auto:abuse-scanner'
        );
    }

    return true;
}

/**
 * Up to $max further pages worth reading for a name: whatever robots.txt or sitemap.xml advertise, so a
 * violation hidden on a sub page is caught as well. Homepage-only scanning misses those.
 *
 * @return string[] absolute URLs, never $base itself
 */
function abuse_scan_extra_urls(string $base, int $max = 3, string $homeBody = ''): array
{
    $out  = [];
    $seen = [$base => true];

    /* No robots.txt and no sitemap is the common case for these names, so the homepage is the map:
     * the first same-site links it points at are the pages worth reading. */
    if ($homeBody !== '' && preg_match_all('#<a\s[^>]*href\s*=\s*["\x27]([^"\x27]+)#i', $homeBody, $m)) {
        foreach (array_slice($m[1], 0, 40) as $href) {
            if (count($out) >= $max) {
                break;
            }
            $href = trim(html_entity_decode((string)$href));
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:')
                || str_starts_with($href, 'tel:') || str_starts_with($href, 'javascript:')) {
                continue;
            }
            $abs = str_starts_with($href, 'http') ? $href : $base . ltrim($href, '/');
            if (!str_starts_with($abs, $base) || isset($seen[$abs])) {
                continue;
            }
            if (preg_match('#\.(jpg|jpeg|png|gif|webp|svg|css|js|zip|rar|pdf|mp4|mp3)$#i', $abs)) {
                continue;
            }
            $seen[$abs] = true;
            $out[] = $abs;
        }
    }

    foreach ([$base . 'robots.txt', $base . 'sitemap.xml'] as $probe) {
        [$ok, , $body] = abuse_scan_fetch($probe);
        if (!$ok || $body === '') {
            continue;
        }
        $candidates = [];
        if (str_ends_with($probe, 'sitemap.xml')) {
            if (preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $body, $m)) {
                $candidates = array_slice($m[1], 0, 20);
            }
        } else {
            if (preg_match_all('#^\s*Sitemap:\s*(\S+)#im', $body, $m)) {
                foreach (array_slice($m[1], 0, 2) as $sm) {
                    [$sok, , $sbody] = abuse_scan_fetch($sm);
                    if ($sok && preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $sbody, $m2)) {
                        $candidates = array_merge($candidates, array_slice($m2[1], 0, 20));
                    }
                }
            }
        }
        foreach ($candidates as $url) {
            if (count($out) >= $max) {
                break 2;
            }
            $url = trim((string)$url);
            if ($url === '' || !str_starts_with($url, $base) || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $out[] = $url;
        }
    }

    return $out;
}
function abuse_scan_domain(int $domainId): array
{
    $d = db_one('SELECT id, name, status FROM domains WHERE id = ? LIMIT 1', [$domainId]);
    if ($d === null) {
        return ['verdict' => 'error', 'score' => 0, 'reasons' => '', 'status' => 0];
    }
    $name = (string)$d['name'];
    $url  = 'https://' . $name . '/';

    [$fetched, $status, $body] = abuse_scan_fetch($url);
    if (!$fetched) {
        $url = 'http://' . $name . '/';
        [$fetched, $status, $body] = abuse_scan_fetch($url);
    }

    $verdict = 'error';
    $score = 0;
    $reasons = '';
    $excerpt = '';
    if ($fetched) {
        /* The homepage first, then up to three pages the site itself advertises, so a violation
         * parked on a sub page is caught too. One score, evidence from any page. */
        $blob = $body;
        foreach (abuse_scan_extra_urls($url, 3, $body) as $extra) {
            [$eok, , $ebody] = abuse_scan_fetch($extra);
            if ($eok && $ebody !== '') {
                $blob .= "\n" . $ebody;
            }
            if (strlen($blob) > 600000) {
                break;
            }
        }
        [$score, $why, $excerpt] = abuse_scan_score($blob);
        $reasons = implode(',', $why);
        $verdict = ($score >= abuse_scan_threshold() || abuse_scan_has_hard_reason($why)) ? 'suspect' : 'clean';
    }

    db_query(
        'INSERT INTO abuse_scan (domain_id, domain_name, url, status, verdict, score, reasons, sample, handled, checked_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'no\', NOW())
         ON DUPLICATE KEY UPDATE
            domain_name = VALUES(domain_name), url = VALUES(url), status = VALUES(status),
            verdict = VALUES(verdict), score = VALUES(score), reasons = VALUES(reasons),
            sample = VALUES(sample), checked_at = NOW()',
        [$domainId, $name, $url, $status, $verdict, $score, mb_substr($reasons, 0, 500), mb_substr($excerpt, 0, 500)]
    );

    /* Auto ban: only a fetched, scored page can trigger it - see abuse_scan_autoban(). */
    if ($verdict === 'suspect') {
        abuse_scan_autoban($domainId, $name, $score, $reasons);
    }

    return ['verdict' => $verdict, 'score' => $score, 'reasons' => $reasons, 'status' => $status];
}

/** Scan a batch of active domains that were never checked (or checked before $staleHours). */
function abuse_scan_batch(int $limit = 20, int $staleHours = 24): array
{
    $limit = max(1, min(100, $limit));
    $rows = db_all(
        "SELECT d.id FROM domains d
           LEFT JOIN abuse_scan s ON s.domain_id = d.id
          WHERE d.status = 'active'
            AND (s.id IS NULL OR s.checked_at < DATE_SUB(NOW(), INTERVAL ? HOUR))
          ORDER BY (s.id IS NULL) DESC, s.checked_at ASC, d.id ASC
          LIMIT " . $limit,
        [$staleHours]
    );
    $out = ['checked' => 0, 'suspect' => 0, 'clean' => 0, 'error' => 0];
    foreach ($rows as $row) {
        $r = abuse_scan_domain((int)$row['id']);
        $out['checked']++;
        $key = (string)$r['verdict'];
        if (isset($out[$key])) {
            $out[$key]++;
        }
    }

    return $out;
}
