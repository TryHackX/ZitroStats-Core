<?php
// The start page of a server (?p=home): what happens there now, the figures, the map of the day, the best players, the last
// records and the most played maps.
declare(strict_types=1);

require_once __DIR__ . '/players.php';
require_once __DIR__ . '/server.php';

// a board of the best needs as many people with a result
const HOME_BOARD_MIN = 5;
// the maps for new players on the card that stands there until then
const HOME_START_MAPS = 12;
// the last records: the rows shown at first, and the most of them the page holds (assets/app.js, data-fill-rows: as many
// as the cards beside them are tall)
const HOME_RECORDS = 10;
const HOME_RECORDS_MAX = 30;

// the best climbers of the server; while there are few, the way in for the next one instead
function home_climbers(int $sid): string
{
    // RankedMaps = marked: the maps that give points only, as on the list of climbers
    // the sum rounded to 6 places, as in the game and on the account page (a DOUBLE sum depends on the order
    // of the rows: equal points must tie and go by records, then account)
    $top = rows("SELECT account_id, ROUND(SUM(points), 6) pts, SUM(rank_pos = 1) recs, COUNT(*) maps FROM zs_climb_times "
        . "WHERE server_id = ? AND climb_mode = 'pure' AND best_ticks > 0" . climb_counted_sql() . " GROUP BY account_id ORDER BY pts DESC, recs DESC, account_id LIMIT 10", [$sid]);
    if (count($top) < HOME_BOARD_MIN) {
        if (start_server() === null) return '';
        // the first maps of the list for new players (Admin -> Community), as the page Start here shows them
        $maps = '';
        $list = start_list();
        foreach ($list === null ? [] : array_slice(list_items((int) $list['id']), 0, HOME_START_MAPS) as $m) {
            $maps .= '<li>' . (map_thumb_preview((string) $m['name'], 'md', (int) $list['server_id']) ?: '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>')
                . map_link((string) $m['name'], (int) $list['server_id']) . '</li>';
        }
        return '<section class="card"><h2>' . site_icon('flag') . h(t('start_first')) . '</h2><p>' . h(t('start_lead')) . '</p><p>' . h(t('start_climb_text')) . '</p>'
            . ($maps === '' ? '' : '<ul class="start-thumbs">' . $maps . '</ul>')
            . '<p class="more"><a href="' . h(url(['s' => start_server(), 'p' => 'start'])) . '">' . h(t('start_title')) . ' &rarr;</a></p></section>';
    }
    $names = names_for(array_column($top, 'account_id'));
    $out = '<section class="card"><h2>' . site_icon('seasons') . h(t('best_climbers')) . ' <span class="mode">PURE</span></h2>'
        . '<table class="list"><thead><tr><th>#</th><th>' . h(t('player')) . '</th><th class="r">' . h(t('points')) . '</th><th class="r">'
        . h(t('records')) . '</th><th class="r">' . h(t('maps')) . '</th></tr></thead><tbody>';
    foreach ($top as $i => $r) {
        $id = (int) $r['account_id'];
        $out .= '<tr><td class="pos p' . ($i + 1) . '">' . ($i + 1) . '</td><td>' . player_link($id, $names[$id] ?? null)
            . '</td><td class="r mono">' . h(fmt_num($r['pts'], 1)) . '</td><td class="r">' . (int) $r['recs'] . '</td><td class="r">'
            . (int) $r['maps'] . '</td></tr>';
    }
    return $out . '</tbody></table><p class="more"><a href="' . h(url(['p' => 'climbers'])) . '">' . h(t('all_climbers')) . ' &rarr;</a></p></section>';
}

// the best by the ranking's points and by kills, side by side, of those who fought: an account that only came by has the
// points it was given
function home_fighters(int $sid): string
{
    $boards = '';
    foreach ([['points', ['points', 'kills', 'kd', 'playtime_sec']], ['kills', ['kills', 'deaths', 'kd', 'acc']]] as [$by, $cols]) {
        [$list] = stats_list($cols, $by, false, '', false, $sid, 1, [], true);
        $list = array_filter($list, static fn(array $r): bool => (float) $r[$by] > 0);
        if (count($list) < HOME_BOARD_MIN) continue;
        $boards .= '<section class="card flush top-players"><h2 class="pad">' . site_icon('medal') . h(t('top_players')) . ' <span class="mode">' . h(t('st_' . $by)) . '</span></h2>'
            . stats_table($cols, array_slice($list, 0, 10), 0, $by, false, ['p' => 'players'])
            . '<p class="more pad"><a href="' . h(url(['p' => 'players', 'sort' => $by === 'points' ? '' : $by])) . '">' . h(t('all_players'))
            . ' &rarr;</a></p></section>';
    }
    return $boards === '' ? '' : '<div class="grid2">' . $boards . '</div>';
}

function page_home(): void
{
    $sid = server_id();
    page_head('', 'home', servers_description(array_column(registered_servers(), 'name')));
    echo '<h1>' . h(server_name()) . '</h1>';
    // what happens now comes first: the map, the players and the chat of the server
    echo server_now_html($sid);
    if (has_table('zs_players') && server_mode() !== 'climb') {
        echo server_tiles(server_sum(false), false, server_stat_routes());
    }
    // the climb, once a climb map has a capture the server's demo confirms: its figures, records, climbers and maps
    $climbMaps = climb_ready() ? rows('SELECT map_name, kind, tier_used, runs, finishes, pure_wr_ticks, pure_wr_id FROM ' . climb_maps_sql()
        . ' cm WHERE server_id = ? ORDER BY runs DESC, map_name LIMIT 12', [$sid]) : [];
    $climb = climb_ready() && ($climbMaps || server_mode() === 'climb');
    if ($climb) {
        $sum = climb_activity_totals($sid);
        if (server_mode() !== 'climb') echo '<h2 class="section">' . h(t('climb')) . '</h2>';
        echo stat_tiles([t('maps') => fmt_num($sum['maps']), t('climbers') => fmt_num($sum['climbers']), t('saved_runs')=>fmt_num($sum['saved']), t('finishes') => fmt_num($sum['fin']),
            t('runs') => fmt_num($sum['runs']), t('finish_share')=>climb_share_hint_tile($sum['fin'],$sum['runs']), t('time_climbed') => fmt_hours($sum['secs'])], '', server_stat_routes());
        if (is_admin()) {
            $pending = (int) val("SELECT COUNT(*) FROM zs_climb_runs WHERE server_id = ? AND status = 'pending'", [$sid]);
            if ($pending > 0) {
                echo '<div class="note warn"><a href="' . h(url(['p' => 'admin'])) . '">' . h(t('pending_n', $pending)) . '</a></div>';
            }
        }
        $side = climb_day_card($sid, server_json()) . home_climbers($sid);
        echo '<div class="grid2">' . ($side === '' ? '' : '<div class="card-stack">' . $side . '</div>');
        $recs = rows("SELECT run_id, account_id, map_name, climb_mode, player_name, ms, run_date, status, prev_ticks, ticks "
            . "FROM zs_climb_runs WHERE server_id = ? AND (flag_bits & ?) <> 0 AND status IN ('approved', 'pending') "
            . 'ORDER BY run_date DESC, run_id DESC LIMIT ' . HOME_RECORDS_MAX, [$sid, CRF_WR]);
        echo '<section class="card" data-fill-rows="' . HOME_RECORDS . '"><h2>' . site_icon('history') . h(t('last_records')) . '</h2>';
        if (!$recs) {
            echo '<p class="dim">' . h(t('none_yet')) . '</p>';
        } else {
            echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('map')) . '</th><th>' . h(t('player')) . '</th><th class="r">'
                . h(t('time')) . '</th><th class="r">' . h(t('date')) . '</th></tr></thead><tbody>';
            foreach ($recs as $i => $r) {
                echo '<tr' . ($i < HOME_RECORDS ? '' : ' hidden') . '><td class="cell-main">'
                    . map_cell($r['map_name'], 'xs', null, null, true, '<span class="mode">' . h(mode_name($r['climb_mode'])) . '</span>') . '</td><td>'
                    . player_link((int) $r['account_id'], $r['player_name']) . '</td><td class="r mono">'
                    . run_link((int) $r['run_id'], fmt_ms($r['ms'])) . ($r['status'] === 'pending' ? ' <span class="badge warn">?</span>' : '')
                    . '</td><td class="r dim nowrap">' . h(fmt_date($r['run_date'])) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '<p class="more"><a href="' . h(url(['p' => 'recent'])) . '">' . h(t('all_runs')) . ' &rarr;</a></p></section></div>';
        echo '<section class="card"><h2>' . site_icon('maps') . h(t('most_played')) . ' <span class="mode">' . h(t('maps_climb')) . '</span></h2>' . map_cards($climbMaps)
            // a coop map cannot be finished alone
            . '<p class="more"><a href="' . h(url(['p' => 'maps', 't' => 'climb', 'kind' => 'normal', 'sort' => 'easy'])) . '">' . h(t('easy_maps')) . ' &rarr;</a> <a href="'
            . h(url(['p' => 'maps', 't' => 'climb'])) . '">' . h(t('all_maps')) . ' &rarr;</a></p></section>';
    }
    // the players and the maps of the statistics
    if (server_mode() === 'climb') {
        page_foot();
        return;
    }
    if (has_table('zs_players')) {
        echo home_fighters($sid);
        $maps = has_table('zs_maps') ? rows('SELECT name, plays, kills, caps, playtime_sec, last_played FROM ' . all_maps_sql()
            . ' am WHERE server_id = ? ORDER BY plays DESC, playtime_sec DESC, name LIMIT 12', [$sid]) : [];
        if ($maps) {
            echo '<section class="card"><h2>' . site_icon('maps') . h(t('most_played')) . ' <span class="mode">' . h(t('maps_tab_all')) . '</span></h2>' . map_cards_all($maps) . '<p class="more"><a href="'
                . h(url(['p' => 'maps', 't' => 'all'])) . '">' . h(t('all_maps')) . ' &rarr;</a></p></section>';
        }
    } elseif (!$climb) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
    }
    page_foot();
}

// the card of the map of the day and the map of the week, a half each: the library picks them and sends them with the
// server's data (FullJson; a library before 7.24.0 has no week)
function climb_day_card(int $sid, ?array $data): string
{
    $halves = '';
    foreach (['day', 'week'] as $what) {
        $map = $data[$what . '_map'] ?? null;
        $date = $data[$what . '_map_date'] ?? null;
        if (is_string($map) && $map !== '' && is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            $halves .= climb_day_half($sid, $map, $date, $what === 'week');
        }
    }
    return $halves === '' ? '' : '<section class="card day-map"><div class="day-map-halves">' . $halves . '</div><p class="small dim">'
        . h(t('day_map_hint')) . '</p></section>';
}

// one of the two: the best PURE time of every player on that day or in that week (approved or waiting), the board
// !mapday or !mapweek shows in the game
function climb_day_half(int $sid, string $map, string $date, bool $week): string
{
    // the best run of each account first (on a tie its oldest, as the game's !today takes it), then
    // the five fastest of them: the 200 fastest runs alone could all be one player's and hide the others
    $best = [];
    foreach (rows("SELECT run_id, account_id, player_name, ms, status FROM (SELECT run_id, account_id, player_name, ms, ticks, run_date, status, "
        . 'ROW_NUMBER() OVER (PARTITION BY account_id ORDER BY ticks, run_date, run_id) AS k '
        . "FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = 'pure' "
        . "AND status IN ('approved', 'pending') AND ticks > 0 AND run_date >= ? AND run_date < ? + INTERVAL " . ($week ? 7 : 1) . ' DAY) r '
        . 'WHERE k = 1 ORDER BY ticks, run_date, run_id LIMIT 5', [$sid, $map, $date, $date]) as $r) {
        $best[(int) $r['account_id']] = $r;
    }
    // a date is never broken into two lines, the two of a week may be
    $dates = '<span class="nowrap">' . h(fmt_date($date, false)) . (!$week ? '' : ' –</span> <span class="nowrap">'
        . h(fmt_date(date('Y-m-d', strtotime($date . ' +6 days')), false))) . '</span>';
    $html = '<div class="day-map-half"><h2>' . site_icon('calendar') . h(t($week ? 'week_map' : 'day_map')) . ' <span class="mode">PURE</span></h2>'
        . '<div class="day-map-body">' . map_thumb_preview($map, 'sm', $sid) . '<div><p class="day-map-name">' . map_link($map)
        . ' <small class="dim">' . $dates . '</small></p>';
    if ($best) {
        $html .= '<ol class="day-board">';
        foreach ($best as $r) {
            // a run that waits for a check counts, as in the game, but is marked: it may still be rejected
            $html .= '<li>' . player_link((int) $r['account_id'], $r['player_name']) . ' ' . run_link((int) $r['run_id'], fmt_ms($r['ms']))
                . ($r['status'] === 'pending' ? ' ' . status_badge('pending') : '') . '</li>';
        }
        $html .= '</ol>';
    } else {
        $html .= '<p class="dim">' . h(t($week ? 'week_map_none' : 'day_map_none')) . '</p>';
    }
    return $html . '</div></div></div>';
}
