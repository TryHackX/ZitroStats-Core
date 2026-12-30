<?php
// The search of the site (?p=search): maps, players and runs.
declare(strict_types=1);

// the accounts with $find in a name (their name now, or a name they ran with), at most $max, the closest names
// first (the search page shows only the first ones)
function account_ids_by_name(string $find, int $max = 500): array
{
    $ids = [];
    if (has_table('zs_players')) {
        foreach (rows('SELECT profile_id FROM zs_players WHERE server_id = ? AND name LIKE ? '
            . 'ORDER BY (name = ?) DESC, (name LIKE ?) DESC, name, profile_id LIMIT ' . $max,
            [server_id(), like($find), $find, addcslashes($find, '%_\\') . '%']) as $r) {
            $ids[(int) $r['profile_id']] = true;
        }
    }
    foreach (array_keys(accounts_by_old_name([server_id()], $find)[server_id()] ?? []) as $id) $ids[(int) $id] = true;
    if (has_table('zs_climb_runs')) {
        foreach (rows('SELECT account_id FROM zs_climb_runs WHERE server_id = ? AND player_name LIKE ? '
            . 'GROUP BY account_id ORDER BY MAX(player_name = ?) DESC, MIN(player_name), account_id LIMIT ' . $max,
            [server_id(), like($find), $find]) as $r) {
            $ids[(int) $r['account_id']] = true;
        }
    }
    return array_keys($ids);
}

// ?p=search&q=: the players, the climb maps and the runs with the text in their names; a number is also
// a run (#123)
function page_search(): void
{
    $sid = server_id();
    $find = get_str('q', 64);
    page_head($find === '' ? t('search') : t('search_for', $find), '');
    echo '<h1>' . h($find === '' ? t('search') : t('search_for', $find)) . '</h1>';
    echo '<div class="toolbar">' . list_search('search', $find, t('search_ph')) . '</div>';
    $number = preg_match('/^#?(\d{1,9})$/', $find, $mm) ? (int) $mm[1] : 0;
    if (mb_strlen($find) < 2 && $number === 0) {
        echo '<p class="dim">' . h(t('search_short')) . '</p>';
        page_foot();
        return;
    }
    $found = 0;
    // a run by its number
    if ($number > 0 && climb_ready()) {
        $r = run_row($number);
        if ($r !== null) {
            $found++;
            echo '<section class="card flush"><h2 class="pad">' . h(t('run_n', $number)) . '</h2>';
            runs_table([$r]);
            echo '</section>';
        }
    }
    // the players
    $ids = account_ids_by_name($find, 500);
    if ($number > 0) {
        $ids[] = $number;
    }
    // the accounts that have a name (a number of nobody is left out)
    $names = $ids ? names_for($ids) : [];
    $ids = array_keys($names);
    if ($ids) {
        // the closest names first: the same name, then names beginning with it, then the rest by name
        usort($ids, function ($a, $b) use ($names, $find) {
            $ra = strcasecmp($names[$a], $find) === 0 ? 0 : (stripos($names[$a], $find) === 0 ? 1 : 2);
            $rb = strcasecmp($names[$b], $find) === 0 ? 0 : (stripos($names[$b], $find) === 0 ? 1 : 2);
            return $ra <=> $rb ?: strcasecmp($names[$a], $names[$b]);
        });
        $found += count($ids);
        $show = array_slice($ids, 0, 12);
        $stats = [];
        if (has_table('zs_players')) {
            foreach (rows('SELECT profile_id, points, kills, playtime_sec, last_seen FROM zs_players WHERE server_id = ? AND profile_id IN ('
                . implode(',', array_fill(0, count($show), '?')) . ')', array_merge([$sid], $show)) as $r) {
                $stats[(int) $r['profile_id']] = $r;
            }
        }
        $climb = [];
        if (climb_ready()) {
            foreach (rows('SELECT account_id, COUNT(DISTINCT map_name) maps, SUM(points) pts FROM zs_climb_times WHERE server_id = ? AND best_ticks > 0 '
                . 'AND account_id IN (' . implode(',', array_fill(0, count($show), '?')) . ') GROUP BY account_id', array_merge([$sid], $show)) as $r) {
                $climb[(int) $r['account_id']] = $r;
            }
        }
        echo '<section class="card flush"><h2 class="pad">' . h(t('players')) . ' <span class="dim">(' . count($ids) . ')</span></h2>'
            . '<div class="scroll"><table class="list"><thead><tr><th>' . h(t('player')) . '</th><th class="r">' . h(t('points')) . '</th><th class="r">'
            . h(t('kills')) . '</th><th class="r">' . h(t('play_time')) . '</th><th class="r">' . h(t('climb')) . '</th><th class="r">'
            . h(t('last_seen')) . '</th></tr></thead><tbody>';
        $before = accounts_by_old_name([$sid], $find);
        foreach ($show as $id) {
            $st = $stats[$id] ?? null;
            $cl = $climb[$id] ?? null;
            echo '<tr><td>' . player_link($id, $names[$id]) . ' <span class="dim">#' . $id . '</span>' . old_name_note($before, $sid, (int) $id) . '</td><td class="r mono">'
                . ($st ? fmt_num($st['points']) : '-') . '</td><td class="r">' . ($st ? fmt_num($st['kills']) : '-') . '</td><td class="r">'
                . ($st ? h(fmt_hours($st['playtime_sec'])) : '-') . '</td><td class="r">' . ($cl ? (int) $cl['maps'] . ' ' . h(mb_strtolower(t('maps'))) . ', '
                . h(fmt_num($cl['pts'], 1)) : '-') . '</td><td class="r dim">' . ($st ? h(fmt_date($st['last_seen'], false)) : '-')
                . '</td></tr>';
        }
        echo '</tbody></table></div>' . (count($ids) > count($show) ? '<p class="more pad"><a href="' . h(url(['p' => 'players', 'q' => $find]))
            . '">' . h(t('show_all_n', count($ids))) . ' &rarr;</a></p>' : '') . '</section>';
    }
    if (climb_ready()) {
        // the climb maps
        $n = (int) val('SELECT COUNT(*) FROM ' . climb_maps_sql() . ' cm WHERE server_id = ? AND map_name LIKE ?', [$sid, like($find)]);
        if ($n > 0) {
            $found += $n;
            $maps = rows('SELECT map_name, kind, tier_used, runs, finishes, pure_wr_ticks, pure_wr_id FROM ' . climb_maps_sql() . ' cm WHERE server_id = ? '
                . 'AND map_name LIKE ? ORDER BY (map_name = ?) DESC, (map_name LIKE ?) DESC, runs DESC, map_name LIMIT 8',
                [$sid, like($find), $find, addcslashes($find, '%_\\') . '%']);
            echo '<section class="card"><h2>' . h(t('maps')) . ' <span class="mode">' . h(t('maps_climb')) . '</span> <span class="dim">(' . $n
                . ')</span></h2>' . map_cards($maps) . ($n > count($maps) ? '<p class="more"><a href="' . h(url(['p' => 'maps', 't' => 'climb',
                'q' => $find])) . '">' . h(t('show_all_n', $n)) . ' &rarr;</a></p>' : '') . '</section>';
        }
        // the runs
        $n = (int) val('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ? AND (player_name LIKE ? OR map_name LIKE ?)',
            [$sid, like($find), like($find)]);
        if ($n > 0) {
            $found += $n;
            $runs = rows('SELECT p.*,'.run_views_sql().' FROM zs_climb_runs p WHERE server_id = ? AND (player_name LIKE ? OR map_name LIKE ?) '
                . 'ORDER BY run_date DESC, run_id DESC LIMIT 10', [$sid, like($find), like($find)]);
            echo '<section class="card flush"><h2 class="pad">' . h(t('nav_recent')) . ' <span class="dim">(' . $n . ')</span></h2>';
            runs_table($runs, ['p'=>'recent','q'=>$find]);
            echo '<p class="more pad"><a href="' . h(url(['p' => 'recent', 'q' => $find])) . '">' . h(t('show_all_n', $n))
                . ' &rarr;</a></p></section>';
        }
    }
    // every map the server ran (zs_maps)
    if (has_table('zs_maps')) {
        $n = (int) val('SELECT COUNT(*) FROM ' . all_maps_sql() . ' am WHERE server_id = ? AND name LIKE ?', [$sid, like($find)]);
        if ($n > 0) {
            $found += $n;
            $maps = rows('SELECT name, plays, kills, caps, playtime_sec, last_played FROM ' . all_maps_sql() . ' am WHERE server_id = ? AND name LIKE ? '
                . 'ORDER BY (name = ?) DESC, (name LIKE ?) DESC, plays DESC, name LIMIT 8', [$sid, like($find), $find,
                addcslashes($find, '%_\\') . '%']);
            echo '<section class="card"><h2>' . h(t('maps')) . ' <span class="dim">(' . $n . ')</span></h2>' . map_cards_all($maps)
                . ($n > count($maps) ? '<p class="more"><a href="' . h(url(['p' => 'maps', 't' => 'all', 'q' => $find])) . '">'
                . h(t('show_all_n', $n)) . ' &rarr;</a></p>' : '') . '</section>';
        }
    }
    if ($found === 0) {
        echo '<section class="card"><p class="dim">' . h(t('search_none')) . '</p></section>';
    }
    page_foot();
}
