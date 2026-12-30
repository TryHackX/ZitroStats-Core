<?php
// The numbers of the rankings of the maps (pages/mapranks.php) and the places of one map in them (its page).
declare(strict_types=1);

const MAP_RANK_ROWS = 10;
// the maps of the rate of kills: with that much play time and that many kills at least
const MAP_RANK_PACE = [600, 20];
// the climbs of "hardest to finish": with that many attempts at least
const MAP_RANK_TRIES = 20;

// [the ranking => [its icon, how its value reads, the order of the list of maps that goes on from it ('' none)]]
const MAP_RANKS_FIGHTS = ['plays' => ['maps', 'n', '-plays'], 'time' => ['clock', 'time', '-time'], 'kills' => ['target', 'n', '-kills'], 'pace' => ['fights', 'rate', ''],
    'players' => ['players', 'n', ''], 'rating' => ['star', 'stars', '-rating'], 'votes' => ['check', 'n', ''], 'caps' => ['finish', 'n', '-caps'], 'fastcap' => ['timer', 'sec', ''],
    'stay' => ['teams', 'pct', ''], 'recent' => ['calendar', 'date', '-last']];
const MAP_RANKS_CLIMB = ['runs' => ['climbers', 'n', '-runs'], 'finishes' => ['finish', 'n', '-finishes'], 'climbed' => ['clock', 'time', '-time'],
    'climbrating' => ['star', 'stars', ''], 'hard' => ['chart', 'pct', '']];

// The rankings of the servers $sids that have something in them: [ranking => [['server_id', 'name', 'v', 'n'], ...]], kept ten
// minutes: a ranking reads every map
function map_rank_boards(array $sids): array
{
    sort($sids, SORT_NUMERIC);
    return cached_for('map-ranks.' . implode(',', $sids), 600, static function () use ($sids): array {
        $servers = registered_servers();
        $fights = array_values(array_filter($sids, static fn(int $s): bool => ($servers[$s]['mode'] ?? '') !== 'climb'));
        $climbs = array_values(array_filter($sids, static fn(int $s): bool => in_array($servers[$s]['mode'] ?? '', SERVER_MODE_GROUPS['climb'], true)));
        return array_filter(($fights ? map_rank_fights($fights) : []) + ($climbs && climb_ready() ? map_rank_climbs($climbs) : []));
    });
}

function map_rank_fights(array $sids): array
{
    if (!has_table('zs_maps')) return [];
    $n = MAP_RANK_ROWS;
    $from = 'FROM zs_maps WHERE server_id IN (' . implode(',', $sids) . ')';
    $top = static fn(string $value, string $where, string $dir = 'DESC'): array => rows("SELECT server_id, name, $value AS v $from AND $where ORDER BY v $dir, playtime_sec DESC, name LIMIT $n");
    $out = ['plays' => $top('plays', 'plays > 0'), 'time' => $top('playtime_sec', 'playtime_sec > 0'), 'kills' => $top('kills', 'kills > 0'),
        'pace' => $top('kills * 60.0 / playtime_sec', 'playtime_sec >= ' . MAP_RANK_PACE[0] . ' AND kills >= ' . MAP_RANK_PACE[1]),
        'caps' => $top('caps', 'caps > 0'), 'recent' => $top('last_played', 'plays > 0 AND last_played IS NOT NULL')];
    if (has_table('zs_player_map_stats')) {
        $out['players'] = rows('SELECT server_id, MIN(map_name) AS name, COUNT(*) AS v FROM zs_player_map_stats WHERE server_id IN (' . implode(',', $sids)
            . ") AND (matches > 0 OR kills > 0 OR deaths > 0) GROUP BY server_id, map_name ORDER BY v DESC, name LIMIT $n");
    }
    if (has_column('zs_maps', 'data')) {
        $json = static fn(string $key, string $type = 'UNSIGNED'): string => "CAST(JSON_EXTRACT(data, '$.$key') AS $type)";
        $out['votes'] = $top($json('voted_in'), 'JSON_VALID(data) AND ' . $json('voted_in') . ' > 0');
        $out['fastcap'] = $top($json('fastest_cap_sec', 'DECIMAL(10,2)'), 'JSON_VALID(data) AND ' . $json('fastest_cap_sec', 'DECIMAL(10,2)') . ' > 0', 'ASC');
        // of a map few people joined the share says nothing yet
        $out['stay'] = $top($json('stayed_pct', 'DECIMAL(6,1)'), 'JSON_VALID(data) AND ' . $json('joins') . ' >= 20 AND ' . $json('stayed_pct', 'DECIMAL(6,1)') . ' > 0');
    }
    $out['rating'] = map_rank_rated($sids);
    return array_replace(array_intersect_key(MAP_RANKS_FIGHTS, $out), $out);
}

function map_rank_climbs(array $sids): array
{
    $n = MAP_RANK_ROWS;
    $from = 'FROM ' . climb_maps_sql() . ' m WHERE server_id IN (' . implode(',', $sids) . ')';
    $top = static fn(string $value, string $where, string $dir = 'DESC'): array => rows("SELECT server_id, map_name AS name, $value AS v $from AND $where ORDER BY v $dir, runs DESC, map_name LIMIT $n");
    $out = ['runs' => $top('runs', 'runs > 0'), 'finishes' => $top('finishes', 'finishes > 0'), 'climbed' => $top('seconds', 'seconds > 0'), 'climbrating' => map_rank_rated($sids),
        'hard' => $top('100.0 * finishes / runs', 'runs >= ' . MAP_RANK_TRIES . ' AND finishes > 0', 'ASC')];
    return array_replace(array_intersect_key(MAP_RANKS_CLIMB, $out), $out);
}

// the maps the website's players rate best; the votes keep the names in small letters, the statistics know how they are written
function map_rank_rated(array $sids): array
{
    if (!has_table('zs_web_ratings')) return [];
    $list = rows('SELECT rating_sid AS server_id, rating_target AS name, score_sum * 1.0 / vote_count AS v, vote_count AS n FROM (' . map_rating_totals_sql($sids)
        . ') votes ORDER BY v DESC, n DESC, name LIMIT ' . MAP_RANK_ROWS);
    if (!$list) return [];
    $names = array_values(array_unique(array_column($list, 'name')));
    $in = implode(',', array_fill(0, count($names), '?'));
    $known = [];
    foreach (['zs_climb_maps' => 'map_name', 'zs_maps' => 'name'] as $table => $column) {
        if (!has_table($table)) continue;
        foreach (rows("SELECT server_id, $column AS name FROM $table WHERE server_id IN (" . implode(',', $sids) . ") AND LOWER($column) IN ($in)", $names) as $r)
            $known[(int) $r['server_id']][mb_strtolower((string) $r['name'], 'UTF-8')] = (string) $r['name'];
    }
    foreach ($list as $i => $r) $list[$i]['name'] = $known[(int) $r['server_id']][$r['name']] ?? rotation_map_name((int) $r['server_id'], (string) $r['name']) ?? $r['name'];
    return $list;
}

// The places of a map among those of its server: [ranking => [its place, of how many]], of the counts it has any of
function map_rank_places(int $sid, array $map): array
{
    if (!has_table('zs_maps')) return [];
    $columns = ['plays' => 'plays', 'time' => 'playtime_sec', 'kills' => 'kills', 'caps' => 'caps'];
    $select = $args = [];
    foreach ($columns as $key => $column) {
        $select[] = "SUM($column > 0) AS {$key}_all, SUM($column > ?) AS {$key}_above";
        $args[] = (int) ($map[$column] ?? 0);
    }
    $r = row('SELECT ' . implode(', ', $select) . ' FROM zs_maps WHERE server_id = ?', [...$args, $sid]);
    $out = [];
    foreach ($columns as $key => $column) {
        if ((int) ($map[$column] ?? 0) > 0) $out[$key] = [(int) ($r[$key . '_above'] ?? 0) + 1, (int) ($r[$key . '_all'] ?? 0)];
    }
    return $out;
}

// the same as a line of links for the page of the map; '' without a place
function map_rank_line(int $sid, array $map): string
{
    $out = '';
    foreach (map_rank_places($sid, $map) as $key => [$place, $of])
        $out .= '<a class="chip" href="' . h(url(['s' => $sid, 'p' => 'mapranks']) . '#' . $key) . '">' . h(t('mr_' . $key)) . ' <b>#' . fmt_num($place) . '</b> <span class="dim">/ ' . fmt_num($of) . '</span></a> ';
    return $out === '' ? '' : '<p class="map-places filters"><span class="dim">' . h(t('mr_places')) . '</span> ' . $out . '</p>';
}
