<?php
declare(strict_types=1);

/**
 * freedns.my - NEW UI prototype data and helpers.
 *
 * This is a visual test interface modelled on the Cloudflare dashboard pages the operator supplied.
 * The rows, domains and charts are demo data so the presentation can be reviewed without touching
 * any real domain; nothing here writes to the database.
 */

/** Choose a label in the current language (English / Chinese). */
function cf_ui_t(bool $zh, string $en, string $zhText): string
{
    return $zh ? $zhText : $en;
}

/** The small line icons used by the prototype (Lucide-style strokes). */
function cf_ui_icon(string $name, string $class = ''): string
{
    static $paths = null;
    if ($paths === null) {
        $paths = [
            'search'       => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
            'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
            'chevron-up'   => '<path d="m18 15-6-6-6 6"/>',
            'chevron-right'=> '<path d="m9 6 6 6-6 6"/>',
            'chevron-left' => '<path d="m15 6-6 6 6 6"/>',
            'arrow-left'   => '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
            'sparkles'     => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3Z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8L19 15Z"/>',
            'help'         => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 4.3 1.7c-.8.7-1.8 1.2-1.8 2.3"/><circle cx="12" cy="17" r=".8" fill="currentColor" stroke="none"/>',
            'bell'         => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/>',
            'user'         => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
            'external'     => '<path d="M14 4h6v6"/><path d="M20 4 10 14"/><path d="M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
            'close'        => '<path d="M6 6l12 12M18 6 6 18"/>',
            'plus'         => '<path d="M12 5v14M5 12h14"/>',
            'calendar'     => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
            'refresh'      => '<path d="M20 7v5h-5"/><path d="M4 17v-5h5"/><path d="M19.4 12a7.4 7.4 0 0 0-12.6-5.2L4 9"/><path d="M4.6 12a7.4 7.4 0 0 0 12.6 5.2L20 15"/>',
            'dots'         => '<circle cx="5" cy="12" r="1.5" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.5" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.5" fill="currentColor" stroke="none"/>',
            'globe'        => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3c3 3 4.5 6 4.5 9s-1.5 6-4.5 9c-3-3-4.5-6-4.5-9S9 6 12 3Z"/>',
            'home'         => '<path d="m3 11 9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9.5 20v-6h5v6"/>',
            'chart'        => '<path d="M4 19V5"/><path d="M4 19h16"/><path d="m7 15 4-5 3 3 4-6"/>',
            'bars'         => '<path d="M5 20V10M12 20V4M19 20v-7"/>',
            'clock'        => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'shield'       => '<path d="M12 3 4.5 6v5.5c0 4.6 3.2 7.9 7.5 9.5 4.3-1.6 7.5-4.9 7.5-9.5V6L12 3Z"/>',
            'zap'          => '<path d="m13 2-9 12h7l-1 8 9-12h-7l1-8Z"/>',
            'network'      => '<rect x="9" y="3" width="6" height="5" rx="1"/><rect x="3" y="16" width="6" height="5" rx="1"/><rect x="15" y="16" width="6" height="5" rx="1"/><path d="M12 8v4M6 16v-2h12v2"/>',
            'lock'         => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
            'database'     => '<ellipse cx="12" cy="5.5" rx="8" ry="3"/><path d="M4 5.5v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/><path d="M4 11.5v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
            'play'         => '<circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4V8Z"/>',
            'radio'        => '<circle cx="12" cy="12" r="2"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 16.2a6 6 0 0 0 0-8.4M5 5a9.9 9.9 0 0 0 0 14M19 19a9.9 9.9 0 0 0 0-14"/>',
            'image'        => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="m21 15-5-5L5 20"/>',
            'layers'       => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5"/><path d="m3 16 9 5 9-5"/>',
            'wrench'       => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2-2 2.5-2.5Z"/>',
            'folder'       => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"/>',
            'grid'         => '<rect x="3" y="3" width="7" height="7" rx="1.2"/><rect x="14" y="3" width="7" height="7" rx="1.2"/><rect x="3" y="14" width="7" height="7" rx="1.2"/><rect x="14" y="14" width="7" height="7" rx="1.2"/>',
            'code'         => '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14"/>',
            'rocket'       => '<path d="M14 4c3 0 6 1 6 6-2 4-5 7-9 9l-4-4c2-4 4-8 7-11Z"/><circle cx="15" cy="9" r="1.5"/><path d="M8 15c-2 0-3 1-4 4 3-1 4-2 4-4Z"/>',
            'mail'         => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
            'filter'       => '<path d="M3 5h18l-7 8v6l-4-2v-4L3 5Z"/>',
            'sliders'      => '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2" fill="currentColor"/><circle cx="15" cy="12" r="2" fill="currentColor"/><circle cx="8" cy="18" r="2" fill="currentColor"/>',
            'upload'       => '<path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
            'download'     => '<path d="M12 4v12"/><path d="m7 11 5 5 5-5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
            'info'         => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="8" r=".8" fill="currentColor" stroke="none"/>',
            'alert'        => '<path d="M12 4 2.8 20h18.4L12 4Z"/><path d="M12 9v5"/><circle cx="12" cy="17" r=".8" fill="currentColor" stroke="none"/>',
            'check'        => '<path d="m5 12 4.5 4.5L19 7"/>',
            'pencil'       => '<path d="M4 20h4l11-11a2.8 2.8 0 0 0-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>',
            'star'         => '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9L12 3Z"/>',
            'book'         => '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2V5Z"/><path d="M4 19a2 2 0 0 1 2-2h13"/>',
            'transfer'     => '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
            'panel'        => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
            'settings'     => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.6-1.1 1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.9.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
            'share'        => '<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="m8.2 10.8 7.6-4.6M8.2 13.2l7.6 4.6"/>',
            'cookie'       => '<path d="M20.5 12.5A8.5 8.5 0 1 1 11.5 3.5a4 4 0 0 0 5 5 4 4 0 0 0 4 4Z"/><circle cx="8.5" cy="10" r=".8" fill="currentColor" stroke="none"/><circle cx="12" cy="15" r=".8" fill="currentColor" stroke="none"/><circle cx="16" cy="12" r=".8" fill="currentColor" stroke="none"/>',
        ];
    }
    $inner = $paths[$name] ?? $paths['info'];

    return '<svg class="cfi' . ($class !== '' ? ' ' . h($class) : '') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
}

/** The little orange/grey cloud used for the proxy status. */
function cf_ui_cloud(bool $proxied, string $class = ''): string
{
    return '<svg class="cf-cloud-icon' . ($proxied ? ' is-proxied' : ' is-dns') . ($class !== '' ? ' ' . h($class) : '')
        . '" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M7.6 18h9.7a3.7 3.7 0 0 0 .4-7.4A5.5 5.5 0 0 0 7.1 9.7 4.2 4.2 0 0 0 7.6 18Z"/></svg>';
}

/**
 * The demo domain rows. 200 entries are not needed: the screenshot has exactly these 20.
 *
 * `status` is active | setup | invalid; `visitors` is a number (used for the sparkline/spread),
 * `insights` is the security-insight count or null.
 */
function cf_ui_demo_domains(): array
{
    return [
        ['name' => '201491.xyz',         'status' => 'active',  'insights' => 4, 'visitors' => 992,    'label' => '992'],
        ['name' => '359256.xyz',         'status' => 'active',  'insights' => 4, 'visitors' => 1120,   'label' => '1.12k'],
        ['name' => '387455.xyz',         'status' => 'active',  'insights' => 4, 'visitors' => 1590,   'label' => '1.59k'],
        ['name' => 'blogpass.org',       'status' => 'active',  'insights' => 4, 'visitors' => 1500,   'label' => '1.5k'],
        ['name' => 'ddns.ge',            'status' => 'setup',   'insights' => null, 'visitors' => null, 'label' => 'pending'],
        ['name' => 'freedns.cn.eu.org',  'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freedns.eu.org',     'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freedns.jp.eu.org',  'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freedns.my',         'status' => 'active',  'insights' => 5, 'visitors' => 102520, 'label' => '102.52k'],
        ['name' => 'freedns.net.eu.org', 'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freednstestdomain.us.ci', 'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freedns.us.eu.org',  'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'freedomain.eu.org',  'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'is--dev.bbroot.com', 'status' => 'active',  'insights' => 4, 'visitors' => 0,      'label' => '0'],
        ['name' => 'kuaichuancloud.com', 'status' => 'active',  'insights' => 5, 'visitors' => 1440,   'label' => '1.44k'],
        ['name' => 'myfreedomain.cn.eu.org', 'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'peng.chat',          'status' => 'active',  'insights' => 4, 'visitors' => 2130,   'label' => '2.13k'],
        ['name' => 'testforfreedns.us.ci', 'status' => 'invalid', 'insights' => null, 'visitors' => null, 'label' => ''],
        ['name' => 'www.xyz.ci',         'status' => 'active',  'insights' => 4, 'visitors' => 1530,   'label' => '1.53k'],
        ['name' => 'xmok.cn',            'status' => 'active',  'insights' => 4, 'visitors' => 3020,   'label' => '3.02k'],
    ];
}

/** Find one demo domain row. */
function cf_ui_demo_domain(string $name): ?array
{
    foreach (cf_ui_demo_domains() as $row) {
        if (strcasecmp($row['name'], $name) === 0) {
            return $row;
        }
    }

    return null;
}

/** The four demo DNS rows shown for 201491.xyz. */
function cf_ui_demo_records(string $domain): array
{
    return [
        ['sub' => '',         'type' => 'A',   'content' => '154.9.255.83', 'proxied' => true,  'ttl_key' => 'auto', 'ttl_label' => 'auto', 'ttl_en' => 'Auto', 'ttl_zh' => '自动'],
        ['sub' => 'bt',       'type' => 'A',   'content' => '23.224.49.58', 'proxied' => false, 'ttl_key' => 'auto', 'ttl_label' => 'auto', 'ttl_en' => 'Auto', 'ttl_zh' => '自动'],
        ['sub' => 'www',      'type' => 'A',   'content' => '154.9.255.83', 'proxied' => true,  'ttl_key' => 'auto', 'ttl_label' => 'auto', 'ttl_en' => 'Auto', 'ttl_zh' => '自动'],
        ['sub' => '_dnsauth', 'type' => 'TXT', 'content' => '"2026070308446o5idvgykm7i8i6auwpgcy..."', 'proxied' => false, 'ttl_key' => '1m', 'ttl_label' => '1m', 'ttl_en' => '1 min', 'ttl_zh' => '1 分钟'],
    ];
}

/** Full record name for display ("201491.xyz", "www.201491.xyz"). */
function cf_ui_fqdn(string $domain, string $sub): string
{
    $sub = trim($sub, " \t\n\r\0\x0B.");
    if ($sub === '' || $sub === '@') {
        return $domain;
    }

    return $sub . '.' . $domain;
}

/** Deterministic little visitor sparkline (0..1 values), modelled on the account rows. */
function cf_ui_spark_values(string $name, float $visitors): array
{
    if ($visitors <= 0) {
        return [];
    }
    $seed = crc32($name);
    $out  = [];
    $n    = 34;
    for ($i = 0; $i < $n; $i++) {
        $phase = $seed % 17;
        $v = 0.34
            + 0.20 * sin(($i + $phase) * 0.62)
            + 0.11 * sin(($i * 1.73 + $phase) * 0.37)
            + 0.08 * cos(($i * 0.91) + $phase);
        if (($seed >> ($i % 11)) & 1) {
            $v += 0.10;
        }
        if ($i === intdiv($n, 2) - 3 || $i === intdiv($n, 2) + 11) {
            $v += 0.34;
        }
        $out[] = max(0.05, min(1.0, $v));
    }

    return $out;
}

/**
 * A smooth cubic path through points (Catmull-Rom style control points), used for the charts.
 *
 * @param array<int, array{0: float, 1: float}> $points
 */
function cf_ui_smooth_path(array $points, bool $closeBottom = false, float $bottom = 0.0): string
{
    $n = count($points);
    if ($n === 0) {
        return '';
    }
    $d = 'M' . $points[0][0] . ',' . $points[0][1];
    for ($i = 0; $i < $n - 1; $i++) {
        $p0 = $points[max(0, $i - 1)];
        $p1 = $points[$i];
        $p2 = $points[$i + 1];
        $p3 = $points[min($n - 1, $i + 2)];
        $c1x = $p1[0] + ($p2[0] - $p0[0]) / 6;
        $c1y = $p1[1] + ($p2[1] - $p0[1]) / 6;
        $c2x = $p2[0] - ($p3[0] - $p1[0]) / 6;
        $c2y = $p2[1] - ($p3[1] - $p1[1]) / 6;
        $d .= ' C' . round($c1x, 2) . ',' . round($c1y, 2)
            . ' ' . round($c2x, 2) . ',' . round($c2y, 2)
            . ' ' . $p2[0] . ',' . $p2[1];
    }
    if ($closeBottom) {
        $d .= ' L' . $points[$n - 1][0] . ',' . $bottom . ' L' . $points[0][0] . ',' . $bottom . ' Z';
    }

    return $d;
}

/** A small sparkline for the domains table. */
function cf_ui_spark_svg(array $values, int $width = 132, int $height = 34): string
{
    if ($values === []) {
        return '<span class="cf-spark-empty"></span>';
    }
    $n = count($values);
    $max = max($values) ?: 1.0;
    $pts = [];
    $padY = 3;
    foreach ($values as $i => $v) {
        $x = $n <= 1 ? 0 : ($i / ($n - 1)) * ($width - 2) + 1;
        $y = $height - $padY - ($v / $max) * ($height - $padY * 2);
        $pts[] = [round($x, 2), round($y, 2)];
    }
    $line = cf_ui_smooth_path($pts);
    $areaPath = cf_ui_smooth_path($pts, true, (float)$height);

    return '<svg class="cf-spark" viewBox="0 0 ' . $width . ' ' . $height . '" width="' . $width . '" height="' . $height . '" preserveAspectRatio="none" aria-hidden="true">'
        . '<path d="' . $areaPath . '" fill="rgba(47,123,224,.14)"/>'
        . '<path d="' . $line . '" fill="none" stroke="#2f7be0" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round"/>'
        . '</svg>';
}

/** Empty "no data" card wave. */
function cf_ui_empty_chart(bool $zh = false): string
{
    return '<div class="cf-empty-chart">'
        . '<svg viewBox="0 0 420 120" preserveAspectRatio="none" aria-hidden="true">'
        . '<path d="M0,82 C30,80 42,72 60,76 S88,92 106,84 S132,66 150,74 S182,94 202,82 S230,70 250,80 S280,96 300,82 S328,66 350,76 S386,88 420,80" fill="none" stroke="#e5e7eb" stroke-width="1.5"/>'
        . '</svg>'
        . '<span class="cf-nodata">' . h(cf_ui_t($zh, 'No data', '无数据')) . '</span>'
        . '</div>';
}

/**
 * A line-chart SVG for the zone overview cards.
 *
 * @param array<int, float|int> $data
 * @param array{ticks?: array<int, string>, xlabels?: array<int, string>, id?: string, height?: int, max?: float} $opts
 */
function cf_ui_chart_svg(array $data, array $opts = []): string
{
    static $seq = 0;
    $seq++;
    $w = 900;
    $h = (int)($opts['height'] ?? 230);
    $ticks = $opts['ticks'] ?? ['0', '1', '2', '3', '4', '5'];
    $xlabels = $opts['xlabels'] ?? ['12 AM', '4 AM', '8 AM', '12 PM', '4 PM', '8 PM'];
    $id = (string)($opts['id'] ?? ('cfgrad' . $seq));
    $left = 42;
    $right = 8;
    $top = 8;
    $bottom = 28;
    $plotW = $w - $left - $right;
    $plotH = $h - $top - $bottom;
    $count = count($ticks);
    $maxTick = $count > 0 ? $count - 1 : 1;
    $n = count($data);
    $max = isset($opts['max']) ? (float)$opts['max'] : 0.0;
    if ($max <= 0) {
        foreach ($data as $v) {
            $max = max($max, (float)$v);
        }
    }
    if ($max <= 0) {
        $max = 1.0;
    }
    $points = [];
    for ($i = 0; $i < $n; $i++) {
        $x = $left + ($n <= 1 ? 0 : ($i / ($n - 1)) * $plotW);
        $y = $top + $plotH - (((float)$data[$i] / $max) * $plotH);
        $points[] = [round($x, 2), round($y, 2)];
    }
    $line = cf_ui_smooth_path($points);
    $areaPath = cf_ui_smooth_path($points, true, (float)($top + $plotH));

    $out = '<svg class="cf-chart-svg" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="xMidYMid meet" role="img" aria-hidden="true">';
    $out .= '<defs><linearGradient id="' . h($id) . '" x1="0" y1="0" x2="0" y2="1">'
        . '<stop offset="0" stop-color="#2f7be0" stop-opacity=".20"/><stop offset="1" stop-color="#2f7be0" stop-opacity="0"/>'
        . '</linearGradient></defs>';
    for ($i = 0; $i < $count; $i++) {
        $y = $top + ($i / $maxTick) * $plotH;
        $label = (string)$ticks[$i];
        $out .= '<line x1="' . $left . '" y1="' . round($y, 2) . '" x2="' . ($w - $right) . '" y2="' . round($y, 2)
            . '" stroke="#e5e7eb" stroke-width="1" stroke-dasharray="3 3"/>';
        $out .= '<text x="' . ($left - 10) . '" y="' . round($y + 4, 2)
            . '" text-anchor="end" fill="#6b7280" font-size="12">' . h($label) . '</text>';
    }
    $out .= '<path d="' . $areaPath . '" fill="url(#' . h($id) . ')"/>';
    $out .= '<path d="' . $line . '" fill="none" stroke="#2f7be0" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
    $xl = count($xlabels);
    for ($i = 0; $i < $xl; $i++) {
        $x = $left + (($i + 0.5) / $xl) * $plotW;
        $out .= '<text x="' . round($x, 2) . '" y="' . ($h - 7)
            . '" text-anchor="middle" fill="#6b7280" font-size="12">' . h($xlabels[$i]) . '</text>';
    }
    $out .= '</svg>';

    return $out;
}

/** Chart data and values for the zone overview, derived from the demo domain row. */
function cf_ui_zone_data(array $domain): array
{
    $name = (string)$domain['name'];
    $base = [
        'unique'  => [0, 1, 1, 0, 2, 1, 0, 1, 2, 3, 1, 2, 1, 0, 1, 2, 2, 1, 0, 1, 2, 1, 0, 2, 1, 2, 1, 0, 1, 2, 4, 1, 1, 14, 2, 1, 2, 1, 1, 3, 1, 2, 1, 0, 1, 2, 3, 1],
        'requests'=> [0, 1, 0, 3, 2, 1, 0, 2, 5, 8, 45, 12, 5, 2, 1, 3, 4, 2, 1, 0, 3, 6, 2, 1, 0, 2, 8, 5, 1, 2, 0, 3, 2, 0, 2, 3, 1, 0, 2, 1, 0, 2, 5, 2, 0, 1, 1, 0],
        'served'  => [0, 0, 0, 2, 1, 0, 1, 3, 2, 1, 130, 20, 5, 3, 1, 0, 5, 4, 2, 1, 0, 3, 8, 2, 0, 1, 2, 0, 3, 5, 2, 1, 0, 2, 1, 0, 120, 25, 4, 2, 1, 0, 3, 4, 2, 0, 1, 2],
    ];
    $factor = 1.0;
    if ($name !== '201491.xyz') {
        $seed = crc32($name);
        $factor = 0.72 + (($seed % 50) / 100);
    }
    if ($factor !== 1.0) {
        foreach (['unique', 'requests', 'served'] as $k) {
            foreach ($base[$k] as $i => $v) {
                $base[$k][$i] = round($v * $factor, 2);
            }
        }
    }
    $base['cache_pct'] = array_fill(0, 48, 0);
    $base['cached']    = array_fill(0, 48, 0);

    $visitors = $domain['visitors'] === null ? 0 : (int)$domain['visitors'];
    if ($name === '201491.xyz') {
        $unique = 70;
        $requests = 148;
        $servedKb = 436;
    } else {
        $unique = $visitors > 0 ? max(1, (int)round($visitors * 0.07)) : 0;
        $requests = $unique > 0 ? (int)round($unique * 2.1) : 0;
        $servedKb = $unique > 0 ? (int)round($unique * 6.2) : 0;
    }

    return [
        'series'    => $base,
        'unique'    => $unique,
        'requests'  => $requests,
        'cache_pct' => '0%',
        'served_kb' => $servedKb,
        'cached_kb' => 0,
    ];
}

/** Format a kB amount the way the zone cards do (kB below 1024, MB above). */
function cf_ui_bytes(int $kb): string
{
    if ($kb >= 1024) {
        $mb = $kb / 1024;
        return (floor($mb) === $mb ? (string)(int)$mb : number_format($mb, 1)) . ' MB';
    }

    return $kb . ' kB';
}
