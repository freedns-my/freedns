<?php
declare(strict_types=1);

/**
 * freedns.my - public list of active domains with their records.
 */

require __DIR__ . '/inc/bootstrap.php';

$zones = zone_list();
$q = registry_query_text('q', 80);
$zoneName = strtolower(registry_query_text('zone', 190));
$letter = strtoupper(registry_query_text('letter', 3));
if ($letter !== '0-9' && !preg_match('/^[A-Z]$/D', $letter)) {
    $letter = 'ALL';
}
$page = max(1, (int)registry_query_text('page', 10));
$perPage = max(20, min(1000, (int)setting('listing_page_size', '200')));

$where  = ["status = 'active'"];
$params = [];

if ($q !== '') {
    $where[]  = 'name LIKE ?';
    $params[] = '%' . addcslashes($q, '%_\\') . '%';
}

if ($zoneName !== '' && zone_by_name($zoneName) !== null) {
    $where[]  = 'zone = ?';
    $params[] = $zoneName;
} else {
    $zoneName = '';
}

if ($letter === '0-9') {
    $where[] = "label REGEXP '^[0-9]'";
} elseif ($letter !== '' && $letter !== 'ALL' && preg_match('/^[A-Z]$/', $letter)) {
    $where[]  = 'label LIKE ?';
    $params[] = strtolower($letter) . '%';
}

$sql   = 'FROM domains WHERE ' . implode(' AND ', $where);
$total = (int)db_value('SELECT COUNT(*) ' . $sql, $params, 0);
$pager = paginate($total, $perPage, $page);

$rows = db_all(
    'SELECT id, name, label, zone, organization, decided_at, created_at ' . $sql
    . ' ORDER BY zone ASC, label ASC LIMIT ' . (int)$pager['per_page'] . ' OFFSET ' . (int)$pager['offset'],
    $params
);

// Fetch the page in two queries, not one per name. Only keep the four displayed records
// per domain in PHP's preview array (PDO can still buffer rows on the database connection).
$recordsByDomain = [];
$recordCounts = [];
if ($rows !== []) {
    $ids = array_column($rows, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $records = db_query(
        'SELECT domain_id, sub, type, value FROM records WHERE domain_id IN (' . $placeholders . ')
         ORDER BY domain_id ASC, sub ASC, type ASC, position ASC, id ASC',
        $ids
    );
    while ($record = $records->fetch()) {
        $id = (int)$record['domain_id'];
        $recordCounts[$id] = ($recordCounts[$id] ?? 0) + 1;
        if ($recordCounts[$id] <= 4) {
            $recordsByDomain[$id][] = $record;
        }
    }
    $records->closeCursor();
}

/** Compact "www A 203.0.113.7" style summary of a record; addresses are partially hidden. */
$summarise = static function (array $record): string {
    $type  = strtoupper((string)($record['type'] ?? ''));
    $value = (string)($record['value'] ?? '');
    if ($type === 'A' || $type === 'AAAA') {
        $value = mask_address($value);
    }

    return record_sub_display((string)($record['sub'] ?? '')) . ' '
        . $type . ' ' . $value;
};

$whereText = $zoneName === '' ? t('list.where_all') : t('list.where_zone', h($zoneName));
$active = $q !== '' || $zoneName !== '' || $letter !== 'ALL';
$filterText = $q !== '' || $letter !== 'ALL' ? t('list.filtered') : '';
$base = array_filter(['q' => $q, 'zone' => $zoneName, 'letter' => $letter === 'ALL' ? '' : $letter],
    static fn(string $value): bool => $value !== '');
$urlFor = static function (array $changes) use ($base): string {
    $query = array_filter(array_replace($base, $changes), static fn($value): bool => $value !== '');
    return url('domains.php') . ($query ? '?' . http_build_query($query) : '');
};
$pagination = static function () use ($pager, $urlFor): string {
    if ($pager['pages'] < 2) {
        return '';
    }
    $page = $pager['page'];
    return '<nav class="registry-pager" aria-label="' . h(t('public.page', $page, $pager['pages'])) . '">'
        . ($page > 1 ? '<a rel="prev" href="' . h($urlFor(['page' => $page - 1]))
            . '">' . h(t('public.previous')) . '</a>' : '')
        . '<span>' . h(t('public.page', $page, $pager['pages'])) . '</span>'
        . ($page < $pager['pages'] ? '<a rel="next" href="' . h($urlFor(['page' => $page + 1]))
            . '">' . h(t('public.next')) . '</a>' : '')
        . '</nav>';
};

page_header(t('list.heading'));
?>
<div class="registry-list">
    <nav class="registry-tools" aria-label="<?= h(t('public.domains')) ?>">
        <a href="<?= h(url('names.php')) ?>"><?= h(t('public.submit_names')) ?></a>
        <a href="<?= h(url('domains.php')) ?>" aria-current="page"><?= h(t('index.active_names')) ?></a>
        <a href="<?= h(url('account/index.php')) ?>"><?= h(t('public.my_names')) ?></a>
        <a href="<?= h(url('whois.php')) ?>"><?= h(t('nav.whois')) ?></a>
        <a href="<?= h(url('abuse.php')) ?>"><?= h(t('public.report')) ?></a>
    </nav>

    <section class="registry-panel" aria-labelledby="registry-filter-title">
        <h2 id="registry-filter-title"><?= h(t('list.search')) ?></h2>
        <form class="registry-search-grid" method="get" action="<?= h(url('domains.php')) ?>">
            <div><label for="q"><?= h(t('list.col_name')) ?></label>
                <input type="search" id="q" name="q" value="<?= h($q) ?>" maxlength="80"
                       autocapitalize="none" spellcheck="false"></div>
            <?php if (count($zones) > 1): ?>
                <div><label for="zone"><?= h(t('list.zone')) ?></label>
                    <select id="zone" name="zone">
                        <option value=""><?= h(t('list.all_zones')) ?></option>
                        <?php foreach ($zones as $zone): ?>
                            <option value="<?= h($zone['name']) ?>"<?= $zoneName === strtolower($zone['name']) ? ' selected' : '' ?>>
                                <?= h($zone['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select></div>
            <?php elseif ($zoneName !== ''): ?>
                <input type="hidden" name="zone" value="<?= h($zoneName) ?>">
            <?php endif; ?>
            <?php if ($letter !== 'ALL'): ?><input type="hidden" name="letter" value="<?= h($letter) ?>"><?php endif; ?>
            <button class="btn btn-primary" type="submit"><?= h(t('list.search_btn')) ?></button>
        </form>
        <details class="registry-alphabet"<?= $letter !== 'ALL' ? ' open' : '' ?>>
            <summary><?= h(t('public.alpha')) ?><?= $letter !== 'ALL' ? ': ' . h($letter) : '' ?></summary>
            <div>
                <?php foreach (array_merge(['ALL', '0-9'], range('A', 'Z')) as $choice): ?>
                    <a href="<?= h($urlFor(['letter' => $choice === 'ALL' ? '' : $choice])) ?>"
                       <?= $letter === $choice ? ' aria-current="true"' : '' ?>>
                        <?= h($choice === 'ALL' ? t('public.all') : $choice) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
    </section>

    <div class="registry-result-heading"><div><p>
        <?= $total === 1 ? t('list.count_one', $whereText, $filterText)
            : t('list.count_many', number_format($total), $whereText, $filterText) ?>
    </p><p class="registry-hint"><?= h(t('list.also')) ?></p></div>
        <?php if ($active): ?><a href="<?= h(url('domains.php')) ?>"><?= h(t('list.reset')) ?></a><?php endif; ?>
    </div>
    <?= $pagination() ?>
    <?php if ($rows === []): ?>
        <p class="registry-empty"><?= h(t('list.none')) ?></p>
    <?php elseif (theme_active() === 'classic'): ?>
        <table>
            <thead><tr>
                <?php foreach (['name', 'zone', 'records', 'org', 'registered'] as $column): ?>
                    <th scope="col"><?= h(t('list.col_' . $column)) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $id = (int)$row['id']; $preview = $recordsByDomain[$id] ?? []; ?>
                    <tr>
                        <td><?= h($row['name']) ?></td><td><?= h($row['zone']) ?></td>
                        <td class="small">
                            <?= $preview ? implode(' &middot; ', array_map('h', array_map($summarise, $preview)))
                                : h(t('common.none')) ?>
                            <?php if (($recordCounts[$id] ?? 0) > 4): ?><?= h(t('list.more', $recordCounts[$id] - 4)) ?><?php endif; ?>
                        </td>
                        <td><?= h($row['organization'] ?? '') ?></td>
                        <td><?= h(format_date((string)($row['decided_at'] ?? $row['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <ul class="registry-results">
            <?php foreach ($rows as $row): ?>
                <?php $id = (int)$row['id']; $count = $recordCounts[$id] ?? 0; ?>
                <li class="registry-row">
                    <div class="registry-identity">
                        <a href="<?= h(url('whois.php?domain=' . rawurlencode($row['name']))) ?>" rel="nofollow">
                            <strong><?= h($row['name']) ?></strong>
                        </a>
                        <span class="registry-zone"><?= h(t('list.col_zone')) ?>: .<?= h($row['zone']) ?></span>
                    </div>
                    <dl class="registry-facts">
                        <div><dt><?= h(t('list.col_org')) ?></dt><dd><?= h($row['organization'] ?: t('common.none')) ?></dd></div>
                        <div><dt><?= h(t('list.col_registered')) ?></dt>
                            <dd><?= h(format_date((string)($row['decided_at'] ?? $row['created_at']))) ?></dd></div>
                    </dl>
                    <?php if ($count > 0): ?>
                        <details class="registry-records">
                            <summary><?= h(t('list.col_records')) ?> (<?= $count ?>)</summary>
                            <ul>
                                <?php foreach ($recordsByDomain[$id] as $record): ?>
                                    <li><code><?= h($summarise($record)) ?></code></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($count > 4): ?><p><?= h(t('list.more', $count - 4)) ?></p><?php endif; ?>
                        </details>
                    <?php else: ?>
                        <span class="registry-no-records"><?= h(t('list.col_records')) ?> (0)</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?= $pagination() ?>
</div>
<?php page_footer();
