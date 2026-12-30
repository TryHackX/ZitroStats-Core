<?php
// The rankings of the maps (?p=mapranks): the maps played most, fought on hardest, chosen in the votes and rated best, of one
// server or of several. A server of climbing ranks its climbs; one with fights and climbing has both.
declare(strict_types=1);

require_once __DIR__ . '/../lib/map_ranks.php';

function page_mapranks(): void
{
    $sids = all_servers_view() ? array_map('intval', array_keys(selected_servers())) : [server_id()];
    $where = all_servers_view() ? implode(' + ', array_column(selected_servers(), 'name')) : server_name();
    page_head(t('mr_title'), 'mapranks', t('mr_desc', $where));
    echo page_title('<h1>' . site_icon('ranks') . ' ' . h(t('mr_title')) . ' <small>' . h($where) . '</small></h1>',
        '<a class="btn small" href="' . h(url(['p' => 'maps'])) . '">' . site_icon('maps') . ' ' . h(t('menu_map_stats')) . '</a>');
    $boards = map_rank_boards($sids);
    if (!$boards) {
        echo '<section class="card"><p class="dim">' . h(t('mr_none')) . '</p></section>';
        page_foot();
        return;
    }
    $both = count(array_unique(array_map(static fn(string $k): bool => isset(MAP_RANKS_CLIMB[$k]), array_keys($boards)))) > 1;
    foreach ([false, true] as $climb) {
        $of = array_filter($boards, static fn(string $k): bool => isset(MAP_RANKS_CLIMB[$k]) === $climb, ARRAY_FILTER_USE_KEY);
        if (!$of) continue;
        if ($both) echo '<h2 class="map-ranks-head">' . site_icon($climb ? 'climbers' : 'fights') . h(t($climb ? 'mr_climb' : 'mr_fights')) . '</h2>';
        echo '<div class="map-ranks">';
        foreach ($of as $key => $list) echo map_rank_card($key, $list, count($sids) > 1);
        echo '</div>';
    }
    page_foot();
}

// one ranking: the place, the map with its picture, the value; $servers: with the server of each map
function map_rank_card(string $key, array $list, bool $servers): string
{
    [$icon, $kind, $more] = MAP_RANKS_FIGHTS[$key] ?? MAP_RANKS_CLIMB[$key];
    $out = '<section class="card map-rank" id="' . h($key) . '"><h2>' . site_icon($icon) . h(t('mr_' . $key)) . '</h2><p class="dim small">' . h(t('mr_' . $key . '_help')) . '</p><ol>';
    foreach ($list as $i => $r) {
        $sid = (int) $r['server_id'];
        $out .= '<li><span class="place' . ($i < 3 ? ' p' . ($i + 1) : '') . '">' . ($i + 1) . '</span><span class="map-rank-map">' . map_cell((string) $r['name'], 'xs', $sid, null, false)
            . ($servers ? ' <span class="dim small">' . h((string) (cfg('servers')[$sid] ?? '')) . '</span>' : '') . '</span><span class="map-rank-value mono">'
            . map_rank_value($kind, $r) . '</span></li>';
    }
    return $out . '</ol>' . ($more !== '' ? '<p class="more"><a href="' . h(url(['p' => 'maps', 't' => isset(MAP_RANKS_CLIMB[$key]) ? 'activity' : 'all', 'order' => $more])) . '">'
        . h(t('mr_more')) . ' &rarr;</a></p>' : '') . '</section>';
}

function map_rank_value(string $kind, array $r): string
{
    $v = (float) $r['v'];
    return match ($kind) {
        'time' => h(fmt_hours($v)),
        'sec' => h(fmt_num($v, 2)) . ' s',
        'pct' => h(fmt_num($v, 1)) . '%',
        'rate' => h(fmt_num($v, 1)),
        'stars' => h(fmt_num($v / 2, 1)) . ' / 5 <small class="dim">(' . fmt_num((int) $r['n']) . ')</small>',
        'date' => h(fmt_date((string) $r['v'], false)),
        default => fmt_num($v),
    };
}
