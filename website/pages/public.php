<?php
// The public pages: the start, the climb maps, a map with its times, a run with its replay, the
// climbers, the last runs, the players, a player.
declare(strict_types=1);

require_once __DIR__ . '/../lib/climb_history.php';

function no_climb_note(): string
{
    return '<section class="card"><p>' . public_note('no_climb_tables', 'no_climb_tables_admin') . '</p></section>';
}

// is the replay of the run in zs_climb_replays
function has_replay(int $run): bool
{
    if ($run <= 0 || !has_table('zs_climb_replays')) {
        return false;
    }
    return val('SELECT 1 FROM zs_climb_replays WHERE server_id = ? AND run_id = ? AND bytes > 0', [server_id(), $run]) !== null;
}

// is the run's own demo (cut by the server's script out of its demo of the map) in zs_climb_demos
function has_demo(int $run): bool
{
    if ($run <= 0 || !has_table('zs_climb_demos')) {
        return false;
    }
    static $matches = [];
    $sid = server_id();
    if (isset($matches[$sid][$run])) return $matches[$sid][$run];
    // The check reads up to 128 KB of the demo. Its answer only changes with the demo (its size) or the
    // run's map, so APCu keeps it for an hour once the small row says the demo is still the same.
    $meta = row('SELECT d.bytes, d.updated_at, u.map_name FROM zs_climb_demos d JOIN zs_climb_runs u USING (server_id, run_id) '
        . 'WHERE d.server_id = ? AND d.run_id = ? AND d.bytes > 0', [$sid, $run]);
    if ($meta === null) return $matches[$sid][$run] = false;
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $db = cfg('db', []);
    $key = 'zitrostats.demo.' . hash('sha256', serialize([ZS_ROOT, $db['host'] ?? '', $db['port'] ?? 3306, $db['name'] ?? '', $sid, $run, $meta['updated_at'], (int) $meta['bytes'], $meta['map_name']]));
    if ($apcu) {
        $hit = apcu_fetch($key, $found);
        if ($found) return $matches[$sid][$run] = (bool) $hit;
    }
    $header = val('SELECT LEFT(data, 131076) FROM zs_climb_demos WHERE server_id = ? AND run_id = ?', [$sid, $run]);
    $ok = $header !== null && run_sdm_matches((string) $header, $meta['map_name']);
    if ($apcu) apcu_store($key, $ok, 3600);
    return $matches[$sid][$run] = $ok;
}

function play_track_meta(int $run): array
{
    static $dates=[];
    $dates[$run] ??= val('SELECT run_date FROM zs_climb_runs WHERE server_id=? AND run_id=?',[server_id(),$run]);
    return ['viewUrl'=>url(['p'=>'api','f'=>'runview']),'date'=>$dates[$run]];
}

function demo_track(int $run, string $label, string $color): array
{
    return ['url' => url(['p' => 'api', 'f' => 'demo', 'run' => $run, 'v' => 2]), 'label' => $label, 'color' => $color, 'run' => $run]+play_track_meta($run);
}

// the link that downloads a run's demo (it plays in the game)
function demo_link(int $run, bool $compact = false): string
{
    $button = '<a class="btn small" title="'.h(t('demo_download_hint')).'" href="' . h(url(['p' => 'api', 'f' => 'demo', 'run' => $run, 'dl' => 1, 'v' => 2])) . '">'
        . site_icon('download') . h(t('demo_download')) . '</a>';
    return $compact ? $button : '<p class="muted">'.$button.' '.h(t('demo_download_hint')).'</p>';
}

function replay_track(int $run, string $label, string $color, bool $pending = false): array
{
    $track = ['url' => url(['p' => 'api', 'f' => 'replay', 'run' => $run]), 'label' => $label, 'color' => $color, 'run' => $run]+play_track_meta($run);
    if (has_demo($run) || ($pending && has_table('zs_climb_demos'))) {
        $track['worldDemo'] = demo_track($run, $label, $color)['url'];
        $track['pending'] = $pending;
    }
    return $track;
}

// ---------------- the start ----------------

// a board of the best needs as many people with a result
const HOME_BOARD_MIN = 5;

// the best climbers of the server; while there are few, the way in for the next one instead
function home_climbers(int $sid): string
{
    // RankedMaps = marked: the maps that give points only, as on the list of climbers
    // the sum rounded to 6 places, as in the game and on the account page (a DOUBLE sum depends on the order
    // of the rows: equal points must tie and go by records, then account)
    $top = rows("SELECT account_id, ROUND(SUM(points), 6) pts, SUM(rank_pos = 1) recs, COUNT(*) maps FROM zs_climb_times "
        . "WHERE server_id = ? AND climb_mode = 'pure' AND best_ticks > 0" . climb_counted_sql() . " GROUP BY account_id ORDER BY pts DESC, recs DESC, account_id LIMIT 10", [$sid]);
    if (count($top) < HOME_BOARD_MIN) {
        return start_server() === null ? '' : '<section class="card"><h2>' . site_icon('flag') . h(t('start_first')) . '</h2><p>' . h(t('start_lead')) . '</p><p>' . h(t('start_climb_text'))
            . '</p><p class="more"><a href="' . h(url(['s' => start_server(), 'p' => 'start'])) . '">' . h(t('start_title')) . ' &rarr;</a></p></section>';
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
        echo server_tiles();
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
        // the map of the day: the library picks it and sends it with the server's data (FullJson)
        $data = server_json();
        $dayMap = is_string($data['day_map'] ?? null) ? $data['day_map'] : '';
        $dayDate = (string) ($data['day_map_date'] ?? '');
        if ($dayMap !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dayDate)) echo climb_day_card($sid, $dayMap, $dayDate);
        echo '<div class="grid2">';
        $recs = rows("SELECT run_id, account_id, map_name, climb_mode, player_name, ms, run_date, status, prev_ticks, ticks "
            . "FROM zs_climb_runs WHERE server_id = ? AND (flag_bits & ?) <> 0 AND status IN ('approved', 'pending') "
            . "ORDER BY run_date DESC, run_id DESC LIMIT 10", [$sid, CRF_WR]);
        echo '<section class="card"><h2>' . site_icon('history') . h(t('last_records')) . '</h2>';
        if (!$recs) {
            echo '<p class="dim">' . h(t('none_yet')) . '</p>';
        } else {
            echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('map')) . '</th><th>' . h(t('player')) . '</th><th class="r">'
                . h(t('time')) . '</th><th class="r">' . h(t('date')) . '</th></tr></thead><tbody>';
            foreach ($recs as $r) {
                echo '<tr><td class="cell-main">' . map_cell($r['map_name'], 'xs', null, null, true, '<span class="mode">' . h(mode_name($r['climb_mode'])) . '</span>') . '</td><td>'
                    . player_link((int) $r['account_id'], $r['player_name']) . '</td><td class="r mono">'
                    . run_link((int) $r['run_id'], fmt_ms($r['ms'])) . ($r['status'] === 'pending' ? ' <span class="badge warn">?</span>' : '')
                    . '</td><td class="r dim nowrap">' . h(fmt_date($r['run_date'])) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '<p class="more"><a href="' . h(url(['p' => 'recent'])) . '">' . h(t('all_runs')) . ' &rarr;</a></p></section>' . home_climbers($sid) . '</div>';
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

// ---------------- the climb maps ----------------

function page_maps(): void
{
    $sid = server_id();
    page_head(t('nav_maps'), 'maps');
    [$nClimb,$nAll] = public_totals('map-counts',[$sid],static function() use ($sid) {
        return [climb_ready() ? (int)val('SELECT COUNT(*) FROM '.climb_maps_sql().' cm WHERE server_id=?',[$sid]) : 0,
            has_table('zs_maps') ? (int)val('SELECT COUNT(*) FROM '.all_maps_sql().' am WHERE server_id=?',[$sid]) : 0];
    });
    $tab = get_str('t', 8);
    // the maps of Climb (with a finish), every map anything happened on (not the archive of All maps) and the climb's activity
    $climbServer = in_array(server_mode(), ['climb', 'mixed'], true);
    $tabs = ($climbServer || $nClimb ? ['climb'=>[t('maps_tab_climb'),$nClimb]] : []) + ['all'=>[t('maps_tab_all'),$nAll]];
    if (climb_ready() && (server_mode() === 'climb' || $nClimb || $tab === 'activity')) {
        $tabs['activity'] = [t('maps_tab_activity'),null];
    }
    if (!isset($tabs[$tab])) {
        $tab = server_mode()==='climb' || (server_mode()==='mixed' && $nClimb>0) ? 'climb' : 'all';
    }
    echo '<h1>' . h(t('nav_maps')) . ' <span class="dim">' . h(server_name()) . '</span></h1>';
    map_list_tabs($tabs, $tab, t('maps_tab_' . $tab . '_help'));
    if ($tab === 'activity') {
        maps_activity_list();
    } elseif ($tab === 'climb') {
        maps_climb_list($nClimb);
    } else {
        maps_all_list($nAll);
    }
    page_foot();
}

function map_list_tabs(array $tabs, string $active, string $help = ''): void
{
    echo '<div class="tabs page-tabs'.($help !== '' ? ' has-help' : '').'">';
    foreach ($tabs as $tab => [$label, $count]) {
        $current = $tab === $active;
        echo '<a class="tab'.($current ? ' on' : '').'"'.($current ? ' aria-current="page"' : '').' href="'
            .h(url(['p'=>'maps','t'=>$tab])).'">'.h($label)
            .($count !== null ? ' <span class="tab-count">'.fmt_num($count).'</span>' : '').'</a>';
    }
    echo '</div>'.($help !== '' ? '<p class="tab-help">'.h($help).'</p>' : '');
}

// These counters include activity on maps for which no timed run was saved.
function maps_activity_list(): void
{
    $multi = all_servers_view();
    $servers = selected_servers();
    $columns = ['name'=>'p.map_name', 'runs'=>'p.runs', 'finishes'=>'p.finishes', 'time'=>'p.seconds'];
    $order = table_order($columns);
    $find = get_str('q', 64);
    $params = ['p'=>'maps','t'=>'activity','q'=>$find,'order'=>order_param($order)];
    $where = stats_scope($multi).' AND (p.runs>0 OR p.finishes>0 OR p.seconds>0)';
    $args = $multi ? [] : [server_id()];
    if ($find !== '') {
        $where .= ' AND p.map_name LIKE ?';
        $args[] = like($find);
    }
    $from = ' FROM zs_climb_maps p WHERE '.$where;
    $total = (int)val('SELECT COUNT(*)'.$from,$args);
    [$off,$pages,$page,$per] = paging($total,get_int('page',1));
    echo '<div class="toolbar">'.list_search('maps',$find,t('find_map'),['t'=>'activity','order'=>$params['order']]).'</div>';
    if (!$total) {
        echo '<section class="card"><p class="dim">'.h(t($find !== '' ? 'search_none' : 'none_yet')).'</p></section>';
        return;
    }
    $by = table_order_sql($order,$columns,'p.map_name, p.server_id');
    $maps = rows('SELECT p.server_id,p.map_name,p.runs,p.finishes,p.seconds'.$from." ORDER BY $by LIMIT ?,?",array_merge($args,[$off,$per]));
    echo '<section class="card flush"><div class="scroll"><table class="list"><thead><tr>'
        .order_header('name',t('map'),$order,$params)
        .($multi ? '<th>'.h(t('nav_server')).'</th>' : '')
        .order_header('runs',t('runs'),$order,$params,'r').order_header('finishes',t('finishes'),$order,$params,'r')
        .order_header('time',t('time_climbed'),$order,$params,'r').'</tr></thead><tbody>';
    foreach ($maps as $map) {
        $sid = (int)$map['server_id'];
        echo '<tr><td>'.map_cell($map['map_name'],'xs',$sid).'</td>'
            .($multi ? '<td>'.h($servers[$sid]['name']).'</td>' : '')
            .'<td class="r">'.fmt_num($map['runs']).'</td><td class="r">'.fmt_num($map['finishes']).'</td>'
            .'<td class="r">'.h(fmt_hours($map['seconds'])).'</td></tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,$params).'</section>';
}

// Resolve only records on this page. Historical ties use the earliest matching run.
function map_record_runs(array $maps): array
{
    $where=[]; $args=[server_id()]; $out=[];
    foreach ($maps as $m) foreach (['pure','save'] as $mode) {
        $ticks=(int)($m[$mode.'_wr_ticks'] ?? 0);
        $id=(int)($m[$mode.'_wr_id'] ?? 0);
        if ($ticks<=0 || $id<=0) continue;
        $where[]='(?,?,?,?)';
        array_push($args,$m['map_name'],$mode,$id,$ticks);
    }
    if (!$where) return [];
    $rows=rows("SELECT map_name,climb_mode,run_id FROM zs_climb_runs WHERE server_id=?
        AND status IN ('approved','pending') AND (map_name,climb_mode,account_id,ticks) IN ("
        .implode(',',$where).") ORDER BY (status='approved') DESC,run_date,run_id",$args);
    foreach ($rows as $r) $out[mb_strtolower($r['map_name'])][$r['climb_mode']] ??= (int)$r['run_id'];
    return $out;
}

function wr_cell(int $ticks, int $id, array $names, int $run): string
{
    if ($ticks <= 0) {
        return '<span class="dim">-</span>';
    }
    $time=fmt_ticks($ticks);
    // the time above, the player under it
    return '<span class="wr-cell"><span class="mono wr-time">'.($run ? run_link($run,$time) : h($time)).'</span>'
        .'<span class="wr-who">'.player_link($id,$names[$id] ?? null).'</span></span>';
}

// ---------------- one map ----------------

require_once __DIR__.'/../lib/ratings.php';
require_once __DIR__.'/../lib/map_ratings.php';

function page_map(): void
{
    $sid = server_id();
    $map = get_str('map', 64);
    $history = get_str('history', 1) === '1';
    $fields = $history ? '*' : 'map_name, kind, tier, tier_used, tier_suggested, first_id, first_date, checkpoints, runs, finishes, resets, seconds'
        . (climb_scores_known() ? ', scores, ranked' : '');
    $m = climb_ready() ? row("SELECT $fields FROM zs_climb_maps m WHERE m.server_id = ? AND m.map_name = ? AND "
        . climb_map_visible_sql(), [$sid, $map]) : null;
    if ($m === null) {
        $g = general_map_row($sid, $map);
        if ($g === null) {
            $known = registered_map_names($sid,[$map])[mb_strtolower($map)] ?? null;
            if ($known === null && $map !== '' && has_table('zs_server_live')) {
                // only the name of the map, not the whole sample
                $liveMap = val("SELECT IF(JSON_VALID(data),JSON_UNQUOTE(JSON_EXTRACT(data,'$.map')),NULL) FROM zs_server_live "
                    . 'WHERE server_id=? AND TIMESTAMPDIFF(SECOND,sampled_at,UTC_TIMESTAMP()) BETWEEN 0 AND ttl_seconds',[$sid]);
                if (is_string($liveMap) && mb_strtolower($liveMap) === mb_strtolower($map)) $known = $liveMap;
            }
            // a map without numbers: known by name, a file of the server's folders (All maps) or a map of the rotation
            $source = map_file_source($sid, $known ?? get_str('map', 120), $known !== null);
            if ($source !== null) {
                submit_map_report($source['name']);
                rating_post('map',$source['name'],['p'=>'map','map'=>$source['name']]);
                map_file_page($sid, $source);
                return;
            }
            page_error(404, t('no_map_any'));
            return;
        }
        submit_map_report((string) $g['name']);
        rating_post('map',$g['name'],['p'=>'map','map'=>$g['name']]);
        map_general_page($g);
        return;
    }
    $map = $m['map_name'];
    submit_map_report($map);
    rating_post('map',$map,['p'=>'map','map'=>$map]);
    $usual = $m['kind'] === 'coop' ? 'coop' : 'pure';
    $mode = mode_of(get_str('mode', 8) ?: $usual);
    $find = get_str('q', 40);
    // every run of one player here, in the dialog of the board (lib/climb_history.php map_player_runs); the
    // dialog's fetch (&fmt=json) is answered before anything of the page is built
    $runsFor = max(0, get_int('runs'));
    if ($runsFor > 0 && get_str('fmt', 4) === 'json') {
        $pr = map_player_runs($sid, $map, $mode, $runsFor);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, max-age=30');
        header('Vary: Cookie, Accept-Language', false);
        header('X-Robots-Tag: noindex');
        if (!$pr['found']) http_response_code(404);
        echo json_encode($pr['found'] ? ['title' => $pr['title'], 'html' => $pr['html']] : ['error' => t('pr_none')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    // the page's own address names no mode: robots.txt keeps robots off the other modes
    page_head($map, 'maps', t('climb').' · '.mode_name($mode).' · '.server_name(), ['p'=>'map','map'=>$map] + ($mode === $usual ? [] : ['mode'=>$mode]), $map);
    $tier = (int) $m['tier_used'];
    $first = (int) $m['first_id'] > 0 ? names_for([(int) $m['first_id']]) : [];
    $cps = trim((string) $m['checkpoints']);
    $tiles = [
        t('saved_runs') => fmt_num(val('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id=? AND map_name=?',[$sid,$map])),
        t('runs') => fmt_num($m['runs']), t('finishes') => fmt_num($m['finishes']), t('finish_share')=>climb_share_hint_tile($m['finishes'],$m['runs']), t('resets') => fmt_num($m['resets']),
        t('time_climbed') => fmt_hours($m['seconds']), t('checkpoints') => $cps === '' ? '0' : (string) count(explode(';', $cps)),
        t('first_finish') => (int) $m['first_id'] > 0 ? ['value'=>$first[(int) $m['first_id']] ?? '#' . $m['first_id'],
            'detail'=>fmt_date($m['first_date'], false)] : '-',
    ];
    // the players who finished the map in this mode of those with an attempt (PURE and SAVE: each player once,
    // so R pressed again and again changes nothing; COOP has its finishes only)
    if ($mode !== 'coop') {
        [$done, $tried] = climb_map_players($sid, $map, $mode);
        $tiles[t('finished_by')] = climb_share_tile($done, $tried, t('finished_by_detail', mode_name($mode)));
    }
    // does the map give points, its difficulty and the base of it
    $ptsTile = climb_points_tile($m);
    if ($ptsTile !== null) $tiles[t('pts_tile')] = $ptsTile;
    // who sent the map (a package of the website)
    $tiles += upload_credit_tile($sid, $map);
    // how often the server ran the map (zs_maps: every map the server ran)
    $gm = has_table('zs_maps') ? row('SELECT plays, playtime_sec FROM zs_maps WHERE server_id = ? AND name = ? ' . map_row_order(), [$sid, $map]) : null;
    if ($gm !== null && (int) $gm['plays'] > 0) {
        $tiles[t('map_played')] = t('map_played_v', fmt_num($gm['plays']), fmt_hours($gm['playtime_sec']));
    }
    // the teleports and launch pads in force (lib/tele.php)
    $teleSet = tele_server_on($sid) ? tele_published($sid, $map) : null;
    if ($teleSet !== null) {
        $tiles[t('tl_tile')] = ['value' => t('tl_tile_v', (int) $teleSet['tunnels'], (int) $teleSet['pads']),
            'title' => t('tl_tile_hint', (int) $teleSet['id'], community_date((int) $teleSet['published'], false))];
    }
    $heading = h($map) . ' <span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span> <span class="mode">' . h($m['kind']) . '</span>'
        . (array_key_exists('scores', $m) ? ' ' . climb_points_badge($m['scores']) : '');
    $runsLink = '<a class="btn small" href="' . h(url(['p' => 'recent', 'map' => $map,'q'=>$find])) . '">' . site_icon('history') . h(t('all_runs_map')) . '</a>';
    // the record's history among the map's buttons
    if (!$history) $runsLink .= '<a class="btn small" href="' . h(url(['p'=>'map', 'map'=>$map, 'mode'=>$mode, 'history'=>1]) . '#history') . '">'
        . site_icon('chart') . h(t('climb_history')) . '</a>';
    $viewer = '';
    $viewerTitle = t('the_map');
    $demoLink = '';
    // the record of the map in PURE: its replay
    $wr = record_run($map, $mode);
    $recordZones = (string) ($wr['route_zones'] ?? '');
    $record = (int) $wr['best_run'];
    $recordTape = has_replay($record);
    $recordDemo = has_demo($record);
    if ($recordTape || $recordDemo) {
        $n = names_for([(int) $wr['account_id']]);
        $label = ($n[(int) $wr['account_id']] ?? '') . ' ' . fmt_ticks($wr['best_ticks']);
        $viewerTitle = t('record_replay');
        $useDemo = !$recordTape;
        $viewer = $useDemo ? demo_runs_box($map, [demo_track($record, $label, '#ffb703')], $recordZones)
            : replay_box($map, [replay_track($record, $label, '#ffb703')], $recordZones);
        if ($recordDemo) $demoLink = demo_link($record, true);
    } elseif ((has_table('zs_climb_mapgeo') && val('SELECT 1 FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ?', [$sid, $map]))
        || asset_find('pms', $map . '.pms') !== null) {
        $viewer = replay_box($map, [], $cps);
    }
    if ($gm !== null) echo map_reset_note($sid, $map);
    echo map_ranked_note($sid, $map);
    map_overview($map, $heading, $tiles, $viewer, $viewerTitle, $runsLink . map_download_link($sid,$map) . $demoLink . rotation_shortcut($sid,$map)
        . map_coop_action($sid,$map,(string) $m['kind']) . map_ranked_action($sid, $m) . ($gm !== null ? map_reset_action($sid,$map) : '')
        . ($viewer !== '' ? tele_map_button($sid, $map) : ''), [], $recordTape || $recordDemo,
        // the difficulty in force, what the runs suggest and the players' votes (lib/social.php)
        tier_tile($sid, $m));

    if ($history) {
        echo '<div class="map-history-grid">';
        map_climb_history($map, $mode);
        map_finish_histogram($map, $mode, $m['finish_histogram'] ?? null);
        echo '</div>';
    }
    // the signed-in player's saved runs here, as !topme shows them in the game
    echo my_map_times($map, $mode);
    // the times
    // the words of the dialog of a player's runs for app.js; a shared link (&runs=) has the dialog written here
    echo '<section class="card" id="map-pbs" data-pr-close="'.h(t('pr_close')).'" data-pr-failed="'.h(t('pr_failed')).'"><h2>'.site_icon('medal')
        .h(t($mode==='coop' ? 'coop_board' : 'pb_board')).'</h2>';
    $boardLink = ['p' => 'map', 'map' => $map, 'mode' => $mode, 'q' => $find, 'history' => $history ? 1 : null,
        'order' => get_str('order', 320), 'page' => get_int('page', 1) > 1 ? get_int('page', 1) : null];
    if ($runsFor > 0) echo map_player_runs_dialog($sid, $map, $mode, $runsFor, $boardLink);
    echo mode_tabs(modes_used($sid, $mode, $usual), $mode, ['p' => 'map', 'map' => $map, 'q' => $find, 'history' => $history ? 1 : null])
        . '<p class="tab-help">' . h(t('mode_hint_' . $mode)) . '</p>';
    $own = my_profile_ids($sid);
    $filters = ['map' => $map, 'mode' => $mode];
    if ($history) $filters['history'] = 1;
    $boardCols = ['place'=>'(rank_pos=0), rank_pos','player'=>'account_id','time'=>'best_ticks',
        'gap'=>'best_ticks','finishes'=>'finishes','points'=>'points','date'=>'best_date'];
    $boardOrder = $mode === 'coop' ? [] : table_order($boardCols);
    if (isset($boardOrder['player']) && has_table('zs_players')) {
        $boardCols['player'] = "COALESCE((SELECT p.name FROM zs_players p WHERE p.server_id=b.server_id AND p.profile_id=b.account_id),CONCAT('#',b.account_id))";
    }
    $filters['order'] = order_param($boardOrder);
    echo list_search('map', $find, t('find_player'), $filters);
    $where = 'server_id = ? AND map_name = ? AND climb_mode = ? AND best_ticks > 0';
    $args = [$sid, $map, $mode];
    if ($mode === 'coop') {
        [$times, $off, $pages, $page] = coop_board_page($sid, $map, $find, get_int('page', 1));
    } else {
        if ($find !== '') {
            [$match, $matchArgs] = account_match_sql('account_id', $find);
            $where .= ' AND ' . $match;
            $args = array_merge($args, $matchArgs);
        }
        $total = (int) val("SELECT COUNT(*) FROM zs_climb_times WHERE $where", $args);
        [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
        $by = table_order_sql($boardOrder,$boardCols,'rank_pos = 0, rank_pos, best_ticks, best_date, account_id');
        $times = rows("SELECT * FROM zs_climb_times b WHERE $where ORDER BY $by LIMIT ?, ?",
            array_merge($args, [$off, $per]));
    }
    if (!$times) {
        echo '<p class="dim">' . h(t($find !== '' ? 'search_none' : 'nobody_finished')) . '</p></section>';
        map_page_foot($map);
        return;
    }
    $lead = (int) $wr['best_ticks'];
    $names = names_for(array_column($times, 'account_id'));
    $teleMarks = [];
    $boardRuns = array_values(array_filter(array_map('intval', array_column($times, 'best_run'))));
    if ($teleSet !== null && $boardRuns && has_column('zs_climb_runs', 'tele_set')) {
        $teleMarks = tele_other_marks($sid, $map, array_column(rows('SELECT run_id, tele_set FROM zs_climb_runs WHERE server_id = ? AND run_id IN ('
            . implode(',', $boardRuns) . ')', [$sid]), 'tele_set', 'run_id'));
    }
    if ($mode === 'coop') {
        coop_board($times, $names, $lead, $off, $own);
    } else {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (array_keys($boardCols) as $key) echo order_header($key,$key==='place' ? '#' : t($key),$boardOrder,
            ['p'=>'map','q'=>$find]+$filters,in_array($key,['place','player'],true) ? '' : 'r','map-pbs');
        // the button that opens every run of the row's player here (app.js setupPlayerRuns; a link without it).
        // The column is named by aria-label: a hidden span (.sr-only, absolute) would reach out of the table's scroll box
        // and widen a phone's page
        echo '<th scope="col" class="pr-col" aria-label="' . h(t('pr_col')) . '"></th></tr></thead><tbody>';
        foreach ($times as $i => $r) {
            $pos = (int) $r['rank_pos'] ?: ($boardOrder || $find!=='' ? 0 : $off + $i + 1);
            $id = (int) $r['account_id'];
            $time = (int) $r['best_run'] > 0 ? run_link((int) $r['best_run'], fmt_ms($r['best_ms'])) : h(fmt_ms($r['best_ms']));
            $who = (string) ($names[$id] ?? '#' . $id);
            $me = in_array($id, $own, true);
            echo '<tr' . ($me ? ' class="mine"' : '') . '><td class="pos p' . $pos . '">' . ($pos ?: '–') . '</td><td>' . player_link($id, $names[$id] ?? null)
                . ($me ? mine_badge() : '') . '</td><td class="r mono">' . $time . ($r['status'] !== 'approved' ? ' ' . status_badge($r['status']) : '') . ($teleMarks[(int) $r['best_run']] ?? '') . '</td><td class="r mono dim">'
                . h($lead > 0 ? fmt_gap(ticks_ms($r['best_ticks']) - ticks_ms($lead)) : '') . '</td><td class="r">' . (int) $r['finishes']
                . '<span class="dim">/' . (int) $r['runs'] . '</span></td><td class="r mono">' . h(fmt_num($r['points'], 1)) . '</td>'
                . '<td class="r dim">' . h(fmt_date($r['best_date'], false)) . '</td><td class="pr-cell"><a class="btn small icon-only pr-open" href="'
                . h(url($boardLink + ['runs' => $id]) . '#map-pbs') . '" data-player-runs="' . $id . '" aria-label="' . h(t('pr_button', $who)) . '" title="'
                . h(t('pr_button', $who)) . '">' . site_icon('list_ol') . '</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo pager($page, $pages, ['p' => 'map', 'q' => $find] + $filters) . '</section>';
    map_page_foot($map);
}

// The history is requested separately from the board. An equal time keeps the earlier record.
// Page whole runs, including older results where the shared run number was unavailable.
function coop_board_page(int $sid, string $map, string $find, int $requested): array
{
    $key = 'CASE WHEN t.best_run > 0 THEN t.best_run ELSE -t.account_id END';
    $base = ' FROM zs_climb_times t LEFT JOIN zs_climb_runs r ON r.server_id = t.server_id AND r.run_id = t.best_run';
    $where = " WHERE t.server_id = ? AND t.map_name = ? AND t.climb_mode = 'coop' AND t.best_ticks > 0";
    $args = [$sid, $map];
    $match = '';
    if ($find !== '') {
        [$accounts, $accountArgs] = account_match_sql('t.account_id', $find);
        $match = " AND ($accounts OR r.player_name LIKE ? OR "
            . "JSON_SEARCH(IF(JSON_VALID(r.squad), r.squad, '[]'), 'one', ?, NULL, '$[*].name') IS NOT NULL)";
        $args = array_merge($args, $accountArgs);
        $args[] = like($find);
        $args[] = like($find);
    }
    $total = (int) val("SELECT COUNT(DISTINCT $key)" . $base . $where . $match, $args);
    [$off, $pages, $page, $per] = paging($total, $requested);
    $groups = rows("SELECT $key AS team" . $base . $where . $match
        . ' GROUP BY team ORDER BY MIN(t.best_ticks), MIN(t.best_date), team LIMIT ?, ?', array_merge($args, [$off, $per]));
    if (!$groups) return [[], $off, $pages, $page];
    $keys = implode(',', array_map('intval', array_column($groups, 'team')));
    $times = rows('SELECT t.*, r.squad' . $base . $where . " AND $key IN ($keys) ORDER BY FIELD($key,$keys), t.account_id", [$sid, $map]);
    return [$times, $off, $pages, $page];
}

// a coop board: the members of one run are one place; $own: the profiles of whoever looks at it (my_profile_ids)
function coop_board(array $times, array $names, int $lead, int $off, array $own = []): void
{
    $squads = [];
    foreach ($times as $r) {
        $key = (int) $r['best_run'] > 0 ? 'r' . $r['best_run'] : 'a' . $r['account_id'];
        $squads[$key][] = $r;
    }
    echo '<div class="scroll"><table class="list"><thead><tr><th>#</th><th>' . h(t('squad')) . '</th><th class="r">' . h(t('time'))
        . '</th><th class="r">' . h(t('gap')) . '</th><th class="r">' . h(t('date')) . '</th></tr></thead><tbody>';
    $i = 0;
    foreach ($squads as $members) {
        $i++;
        $r = $members[0];
        $who = [];
        $squad = json_decode((string) ($r['squad'] ?? ''), true);
        if (is_array($squad)) {
            foreach ($squad as $member) {
                if (!is_array($member)) continue;
                $id = (int) ($member['id'] ?? 0);
                $name = (string) ($member['name'] ?? '');
                if ($id > 0) $who[] = player_link($id, $name);
                elseif ($name !== '') $who[] = h($name);
            }
        }
        if (!$who) {
            foreach ($members as $mm) {
                $who[] = player_link((int) $mm['account_id'], $names[(int) $mm['account_id']] ?? null);
            }
        }
        $pos = (int) $r['rank_pos'] ?: $off + $i;
        $time = (int) $r['best_run'] > 0 ? run_link((int) $r['best_run'], fmt_ms($r['best_ms'])) : h(fmt_ms($r['best_ms']));
        $me = (bool) array_intersect(array_map('intval', array_column($members, 'account_id')), $own);
        echo '<tr' . ($me ? ' class="mine"' : '') . '><td class="pos p' . $pos . '">' . $pos . '</td><td>' . implode(', ', $who) . ($me ? mine_badge() : '') . '</td><td class="r mono">' . $time
            . ($r['status'] !== 'approved' ? ' ' . status_badge($r['status']) : '') . '</td><td class="r mono dim">'
            . h($lead > 0 ? fmt_gap(ticks_ms($r['best_ticks']) - ticks_ms($lead)) : '') . '</td><td class="r dim">'
            . h(fmt_date($r['best_date'], false)) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------- one run ----------------

function run_row(int $run): ?array
{
    return row('SELECT p.*,'.run_views_sql().' FROM zs_climb_runs p WHERE server_id = ? AND run_id = ?', [server_id(), $run]);
}

// the run of the record of a map in a mode (0 = none)
function record_run(string $map, string $mode, string $route = ''): array
{
    $hasRoute = has_column('zs_climb_runs','route_id');
    $routeFields = ($hasRoute ? ', route_id' : '') . (has_column('zs_climb_runs','route_zones') ? ', route_zones' : '');
    $args = [server_id(), $map, $mode];
    $filter = '';
    if ($hasRoute && $route !== '' && $route !== 'mixed') {
        $filter = ' AND route_id=?';
        $args[] = $route;
    }
    $r = row("SELECT run_id AS best_run, ticks AS best_ticks, account_id, splits $routeFields FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = ? "
        . "AND ticks > 0 AND status = 'approved' $filter ORDER BY ticks, run_date, run_id LIMIT 1", $args);
    return $r ?? ['best_run' => 0, 'best_ticks' => 0, 'account_id' => 0, 'splits' => ''];
}

function page_run(): void
{
    if (!climb_ready()) {
        page_head(t('run'), 'recent');
        echo no_climb_note();
        page_foot();
        return;
    }
    $r = run_row(get_int('run'));
    if ($r === null) {
        page_error(404, t('no_run'));
        return;
    }
    submit_run_report($r);
    $challenge=reports_allowed() && !captcha_for('report') && function_exists('imagepng') ? report_local_challenge($r) : '';
    rating_post('run',run_rating_key($r),['p'=>'run','run'=>(int)$r['run_id']],$r['map_name'].' · '.$r['player_name'].' · '.fmt_ms($r['ms']),$r['map_name']);
    [$title, $description] = run_head($r);
    page_head($title, 'recent', $description, ['p'=>'run', 'run'=>(int) $r['run_id']], $r['map_name']);
    run_view($r, false);
    // a moderator of runs decides a waiting run here
    echo run_mod_card($r);
    // the comments of the run, over its report (lib/comments.php)
    if (talk_ready()) echo comments_section(comments_place_run(server_id(), $r));
    report_form($r,$challenge);
    page_foot();
}

// the run with its marks, splits, squad and replay (the admin's view adds the decision)
function run_view(array $r, bool $admin): void
{
    $run = (int) $r['run_id'];
    $map = $r['map_name'];
    $mode = $r['climb_mode'];
    $route = (string) ($r['route_id'] ?? '');
    $wr = record_run($map, $mode, $route);
    $sameRecordRoute = $route !== '' && $route !== 'mixed' && $route === ($wr['route_id'] ?? '');
    // the map's heart beside its name; its rating is the map page's (the tile below rates the run)
    $mapTools = $admin ? '' : community_list_heart(server_id(), $map, null, 'map-title-fav', false) . list_add_button(server_id(), $map, 'map-title-list');
    // an admin reaches the run's decision and route marks from here, whatever its status
    $manage = !$admin && is_admin() ? '<a class="btn small run-manage" href="' . h(url(['p'=>'admin','a'=>'run','run'=>$run]) . '#run-decision') . '">'
        . site_icon('review') . h(t('adm_manage_run')) . '</a>' : '';
    echo '<div class="map-name run-title"><h1>' . h(fmt_ms($r['ms'])) . ' <span class="dim">' . h(t('on')) . '</span> ' . map_link($map) . ' <span class="mode">'
        . h(mode_name($mode)) . '</span> ' . run_status_badge($r, false) . '</h1>'
        . ($mapTools !== '' ? '<span class="run-map-tools">' . $mapTools . '</span>' : '') . head_tools($manage) . '</div>';
    if ($r['status'] === 'superseded') echo '<p class="dim">' . h(t('superseded_help')) . '</p>';
    echo '<p class="sub">' . player_link((int) $r['account_id'], $r['player_name']) . ' &middot; ' . h(fmt_date($r['run_date'])) . ' &middot; '
        . h(t('run')) . ' #' . $run . ' ' . flag_badges((int) $r['flag_bits'], $r['status'], run_record_now(server_id(), $r))
        . (array_key_exists('tele_set', $r) && tele_server_on(server_id()) ? (tele_other_marks(server_id(), $map, [$run => (int) $r['tele_set']])[$run] ?? '') : '')
        . '</p>' . run_decided_line($r);
    if (!$admin) echo play_map_html(server_id(), $map);
    $rating=rating_widget('run',run_rating_key($r),['p'=>'run','run'=>$run]);
    $tiles = [t('time') => fmt_ms($r['ms']),t('run_views')=>fmt_num($r['views'])];
    if ((int) $r['prev_ticks'] > 0) {
        $delta = ((int)$r['ms'] - ticks_ms($r['prev_ticks'])) / 1000;
        $tiles[t('prev_best')] = fmt_ticks($r['prev_ticks']).' ('.sprintf('%+.3f',$delta).' s)';
    }
    if ((int) $wr['best_ticks'] > 0) {
        $gap = (int) $r['ms'] - ticks_ms($wr['best_ticks']);
        $tiles[t($sameRecordRoute ? 'route_wr' : 'record')] = fmt_ticks($wr['best_ticks']) . ($sameRecordRoute && $gap > 0 ? ' (' . fmt_gap($gap) . ')' : '');
    }
    if ($mode === 'save') {
        $tiles[t('saves_loads')] = (int) $r['saves'] . ' / ' . (int) $r['loads'];
    }
    $tiles[t('max_step')] = number_format((float) $r['max_step_px'], 1) . ' px';
    // the official teleports and launch pads of the run (lib/tele.php)
    if ((int) ($r['teles'] ?? 0) + (int) ($r['pads'] ?? 0) > 0) {
        $tiles[t('tl_tile')] = ['value' => t('tl_tile_v', (int) $r['teles'], (int) $r['pads']), 'title' => t('tl_run_hint', (int) ($r['tele_set'] ?? 0))];
    }
    echo stat_tiles($tiles, rating_tile($rating,'stars_run'));

    $other = $sameRecordRoute ? (int) $wr['best_run'] : 0;
    $otherLabel = 'WR ' . fmt_ticks($wr['best_ticks']);
    $compare = $admin ? 0 : get_int('compare');
    if (!$admin) {
        echo '<form class="filters" method="get" action="' . h(base_path() . 'index.php') . '"><input type="hidden" name="p" value="run">'
            . '<input type="hidden" name="s" value="' . server_id() . '"><input type="hidden" name="run" value="' . $run . '">'
            . '<label>' . h(t('compare_run')) . ' <input type="number" name="compare" min="1" max="999999999" value="'
            . ($compare > 0 ? $compare : '') . '"></label><button type="submit">' . h(t('compare')) . '</button></form>';
    }
    if ($compare > 0) {
        $other = 0;
        $candidate = run_row($compare);
        $candidateRoute = (string) ($candidate['route_id'] ?? '');
        if (!$candidate || $compare === $run || $candidate['map_name'] !== $map || $candidate['climb_mode'] !== $mode) {
            echo '<p class="note">' . h(t('compare_incompatible')) . '</p>';
        } elseif ($route === 'mixed' || $candidateRoute === 'mixed' || ($route !== '' && $candidateRoute !== '' && $route !== $candidateRoute)) {
            echo '<p class="note">' . h(t('compare_route_changed')) . '</p>';
        } elseif (!(has_demo($run) && has_demo($compare)) && !(has_replay($run) && has_replay($compare))) {
            echo '<p class="note">' . h(t('compare_missing')) . '</p>';
        } else {
            if ($route === '' || $candidateRoute === '') echo '<p class="note">' . h(t('compare_route_unknown')) . '</p>';
            $other = $compare;
            $otherLabel = '#' . $compare . ' ' . $candidate['player_name'] . ' ' . fmt_ms($candidate['ms']);
        }
    }
    $cps = (string) ($r['route_zones'] ?? '');
    $demo = has_demo($run);
    $tape = has_replay($run);
    if ($tape || $demo) {
        $pair = $other > 0 && $other !== $run;
        $pairTape = $pair && $tape && has_replay($other);
        $pairDemo = $pair && $demo && has_demo($other);
        $canSwitch = $tape && $demo && (!$pair || ($pairTape && $pairDemo));
        $useTape = $tape && !($pair && $pairDemo && !$pairTape) && !($canSwitch && get_str('view', 4) === 'sdm');
        $label = $r['player_name'] . ' ' . fmt_ms($r['ms']);
        $tracks = [$useTape ? replay_track($run, $label, '#4cc9f0', $r['status'] === 'pending') : demo_track($run, $label, '#4cc9f0')];
        if ($useTape && $pairTape) $tracks[] = replay_track($other, $otherLabel, '#ffb703');
        if (!$useTape && $pairDemo) $tracks[] = demo_track($other, $otherLabel, '#ffb703');
        $switch = '';
        if ($canSwitch) {
            $params = $admin ? ['p'=>'admin','a'=>'run','run'=>$run] : ['p'=>'run','run'=>$run];
            if ($compare > 0) $params['compare'] = $compare;
            if ($useTape) $params['view'] = 'sdm';
            $switch = '<a class="btn small" href="' . h(url($params)) . '">' . h(t($useTape ? 'watch_sdm' : 'watch_timed')) . '</a>';
        }
        echo '<section class="card" id="run-replay"><h2>' . site_icon('demo') . h(t('replay')) . ': ' . map_link($map) . ' &middot; '
            . run_link($run, fmt_ms($r['ms'])) . ' &middot; ' . player_link((int) $r['account_id'], $r['player_name']) . '</h2>'
            . ($useTape ? replay_box($map, $tracks, $cps) : demo_runs_box($map, $tracks, $cps))
            . ($demo || $switch ? '<div class="replay-actions">'.$switch.($demo ? demo_link($run,true) : '').'</div>' : '')
            . music_picker() . '</section>';
    } else {
        echo '<div class="note">' . public_note('no_replay', 'no_replay_admin') . '</div>';
    }

    echo '<div class="grid2">';
    run_split_chart($r, $wr, $sameRecordRoute);
    // what this best gained on the one before, part by part
    run_progress_card($r);
    // the squad of a coop run
    $squad = json_decode((string) ($r['squad'] ?? ''), true);
    if (is_array($squad) && $squad) {
        echo '<section class="card"><h2>' . site_icon('teams') . h(t('squad')) . '</h2><table class="list"><thead><tr><th>' . h(t('player')) . '</th><th class="r">'
            . h(t('share')) . '</th><th class="r">' . h(t('carried')) . '</th><th class="r">' . h(t('passes')) . '</th></tr></thead><tbody>';
        foreach ($squad as $q) {
            echo '<tr><td>' . player_link((int) ($q['id'] ?? 0), (string) ($q['name'] ?? '')) . (!empty($q['capped']) ? ' <span class="badge ok">'
                . h(t('capped')) . '</span>' : '') . '</td><td class="r">' . number_format(((int) ($q['share_permille'] ?? 0)) / 10, 1)
                . '%</td><td class="r">' . (int) ($q['carried_px'] ?? 0) . ' px</td><td class="r">' . (int) ($q['passes'] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    // the decision and the demo
    $info = [];
    if ($admin && is_admin() && !empty($r['decided_by'])) {
        $info[] = '<b>' . h(t('decided_by')) . ':</b> ' . h(run_decided_text($r, true))
            . (!empty($r['reason']) ? ' &ndash; ' . h($r['reason']) : '');
    }
    if ($admin && is_admin() && !empty($r['demo'])) {
        $demoUrl = (string) cfg('demo_url', '');
        $label = h($r['demo']) . ((int) $r['demo_at'] > 0 ? ' @ ' . h(gmdate('H:i:s', (int) $r['demo_at'])) : '');
        $info[] = '<b>' . h(t('demo')) . ':</b> ' . ($demoUrl !== '' ? '<a href="' . h($demoUrl . rawurlencode($r['demo'])) . '">' . $label . '</a>'
            : $label);
    }
    if ($info) {
        echo '<section class="card"><h2>' . site_icon('file') . h(t('details')) . '</h2><p>' . implode('<br>', $info) . '</p></section>';
    }
    echo '</div>';
}

// ---------------- the climbers ----------------

// the tabs of the modes over a list of times; nothing where there is only one
function mode_tabs(array $modes, string $on, array $params): string
{
    if (count($modes) < 2) return '';
    $out = '<div class="tabs">';
    foreach ($modes as $md) {
        $out .= '<a class="tab' . ($md === $on ? ' on' : '') . '" href="' . h(url($params + ['mode' => $md])) . '" title="' . h(t('mode_hint_' . $md)) . '">' . h(mode_name($md)) . '</a>';
    }
    return $out . '</div>';
}

function page_climbers(): void
{
    $sid = server_id();
    page_head(t('nav_climbers'), 'climbers');
    if (!climb_ready()) {
        echo no_climb_note();
        page_foot();
        return;
    }
    $mode = mode_of(get_str('mode', 8));
    $find = get_str('q', 40);
    echo '<h1>' . h(t('nav_climbers')) . '</h1>' . climb_points_switch() . climb_points_rules_card() . '<section class="card">'
        . mode_tabs(modes_used($sid, $mode), $mode, ['p' => 'climbers', 'q' => $find]) . list_search('climbers', $find, t('find_player'), ['mode' => $mode]);
    $base = 'FROM zs_climb_times WHERE server_id = ? AND climb_mode = ? AND best_ticks > 0';
    // RankedMaps = marked: a map without points counts for no maps, records or places of the list either (as in the game)
    $base .= climb_counted_sql();
    $args = [$sid, $mode];
    // 7.9.0: the sum rounded to 6 places in every order of this list, as in the game and on the account page
    $agg = 'SELECT account_id, ROUND(SUM(points), 6) pts, SUM(rank_pos = 1) recs, SUM(rank_pos BETWEEN 1 AND 3) podium, COUNT(*) maps, '
        . 'MAX(best_date) last ';
    $place = [];
    if ($find !== '') {
        // the places stay those of the whole list: numbered in SQL before the names are matched
        [$match, $matchArgs] = account_match_sql('ranked.account_id', $find);
        $ranked = '(' . $agg . ', ROW_NUMBER() OVER (ORDER BY ROUND(SUM(points), 6) DESC, SUM(rank_pos = 1) DESC, account_id) place '
            . "$base GROUP BY account_id) ranked WHERE $match";
        try {
            $total = (int) val("SELECT COUNT(*) FROM $ranked", array_merge($args, $matchArgs));
            [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
            $list = rows("SELECT * FROM $ranked ORDER BY place LIMIT ?, ?", array_merge($args, $matchArgs, [$off, $per]));
            foreach ($list as $r) {
                $place[(int) $r['account_id']] = (int) $r['place'];
            }
        } catch (PDOException $e) {
            // MySQL 5.7 has no window functions: the places from the whole list, the names matched in SQL
            if ((int) ($e->errorInfo[1] ?? 0) !== 1064) throw $e;
            foreach (rows("SELECT account_id $base GROUP BY account_id ORDER BY ROUND(SUM(points), 6) DESC, SUM(rank_pos = 1) DESC, account_id", $args) as $i => $r) {
                $place[(int) $r['account_id']] = $i + 1;
            }
            [$plain, $plainArgs] = account_match_sql('account_id', $find);
            $ids = array_map('intval', array_column(rows("SELECT DISTINCT account_id $base AND $plain", array_merge($args, $plainArgs)), 'account_id'));
            usort($ids, static fn($a, $b) => ($place[$a] ?? PHP_INT_MAX) <=> ($place[$b] ?? PHP_INT_MAX));
            $total = count($ids);
            [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
            $ids = array_slice($ids, $off, $per);
            $list = $ids ? rows($agg . "$base AND account_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY account_id',
                array_merge($args, $ids)) : [];
            usort($list, static fn($a, $b) => $place[(int) $a['account_id']] <=> $place[(int) $b['account_id']]);
        }
    } else {
        $total = (int) val("SELECT COUNT(DISTINCT account_id) $base", $args);
        [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
        $list = rows($agg . "$base GROUP BY account_id ORDER BY pts DESC, recs DESC, account_id LIMIT ?, ?", array_merge($args, [$off, $per]));
    }
    if (!$list) {
        echo '<p class="dim">' . h(t($find !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        page_foot();
        return;
    }
    $names = names_for(array_column($list, 'account_id'));
    $own = my_profile_ids($sid);
    $counts = player_run_counts($sid,array_column($list,'account_id'),$mode);
    $caps = recent_player_caps($sid,array_keys($counts),$mode);
    echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>#</th><th>' . h(t('player')) . '</th><th class="r">' . h(t('points'))
        . '</th><th class="r">' . h(t('maps')) . '</th><th class="r">' . h(t('records')) . '</th><th class="r">' . h(t('top3'))
        . '</th><th class="r">' . h(t('saved_runs')) . '</th><th class="r">' . h(t('last_best')) . '</th><th>' . h(t('recent_caps')) . '</th></tr></thead><tbody>';
    foreach ($list as $i => $r) {
        $id = (int) $r['account_id'];
        $pos = $place[$id] ?? $off + $i + 1;
        $me = in_array($id, $own, true);
        echo '<tr' . ($me ? ' class="mine"' : '') . '><td class="pos cell-rank p' . $pos . '">' . $pos . '</td><td class="cell-main">' . player_link($id, $names[$id] ?? null)
            . ($me ? mine_badge() : '') . '</td><td class="r mono">'
            . h(fmt_num($r['pts'], 1)) . '</td><td class="r">' . (int) $r['maps'] . '</td><td class="r">' . (int) $r['recs'] . '</td><td class="r">'
            . (int) $r['podium'] . '</td><td class="r">' . fmt_num($counts[$id]['saved'] ?? 0) . '</td><td class="r dim">' . h(fmt_date($r['last']))
            . '</td><td class="cell-wide">' . recent_caps_list($caps[$id] ?? []) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, ['p' => 'climbers', 'mode' => $mode, 'q' => $find]) . '</section>';
    page_foot();
}

// ---------------- the last runs ----------------

function run_members_current(int $sid): bool
{
    static $current = [];
    return $current[$sid] ??= has_table('zs_climb_run_members') && has_column('zs_server', 'run_members_at')
        && (int) val('SELECT run_members_at = updated_at FROM zs_server WHERE server_id = ?', [$sid]) === 1;
}

// A COOP run belongs to every participant. Legacy mirrors store the squad in the run itself.
function run_member_filter(int $id, array &$args, ?int $sid = null): string
{
    $sid ??= server_id();
    if (run_members_current($sid)) {
        $args[] = $sid;
        $args[] = $id;
        return 'run_id IN (SELECT run_id FROM zs_climb_run_members WHERE server_id = ? AND account_id = ?)';
    }
    $args[] = $id;
    if (!has_column('zs_climb_runs', 'squad')) {
        return 'account_id = ?';
    }
    $args[] = json_encode(['id' => $id]);
    return "(account_id = ? OR (climb_mode = 'coop' AND JSON_CONTAINS(IF(JSON_VALID(squad), squad, '[]'), ?)))";
}

// Counts use surviving run IDs. The game's finish counters also include attempts without a saved run.
function player_run_counts(int $sid, array $ids, ?string $mode = null): array
{
    if (!$ids) return [];
    $params = [$sid];
    $filter = '';
    if ($mode !== null) { $filter = ' AND r.climb_mode=?'; $params[] = $mode; }
    $slots = implode(',',array_fill(0,count($ids),'?'));
    if (run_members_current($sid)) {
        $from = ' FROM zs_climb_run_members p JOIN zs_climb_runs r ON r.server_id=p.server_id AND r.run_id=p.run_id';
        $account = 'p.account_id';
    } else {
        $on = 'p.profile_id=r.account_id';
        if (has_column('zs_climb_runs','squad')) {
            $on .= " OR (r.climb_mode='coop' AND JSON_CONTAINS(IF(JSON_VALID(r.squad),r.squad,'[]'),JSON_OBJECT('id',p.profile_id)))";
        }
        $from = " FROM zs_players p JOIN zs_climb_runs r ON r.server_id=p.server_id AND ($on)";
        $account = 'p.profile_id';
    }
    return array_column(rows("SELECT $account id, COUNT(*) saved, SUM(r.status='approved') approved".$from
        ." WHERE p.server_id=?".$filter." AND $account IN ($slots) GROUP BY $account",array_merge($params,$ids)),null,'id');
}

// Fetch at most three rows per visible account, including its COOP finishes.
function recent_player_caps(int $sid, array $ids, ?string $mode = null): array
{
    $queries = $args = $caps = [];
    foreach (array_unique($ids) as $id) {
        $args[] = (int)$id;
        $args[] = $sid;
        $where = run_member_filter((int)$id, $args, $sid);
        if ($mode !== null) { $where .= ' AND climb_mode=?'; $args[] = $mode; }
        $queries[] = '(SELECT ? AS member_id,server_id,map_name,run_date,run_id,ms,status FROM zs_climb_runs
            WHERE server_id=? AND '.$where." AND ticks>0 AND status<>'rejected' ORDER BY run_date DESC, run_id DESC LIMIT 3)";
    }
    if (!$queries) return [];
    $sql = 'SELECT * FROM ('.implode(' UNION ALL ', $queries).') caps ORDER BY member_id,run_date DESC,run_id DESC';
    foreach (rows($sql,$args) as $run) $caps[(int)$run['member_id']][] = $run;
    return $caps;
}

function recent_caps_list(array $runs): string
{
    if (!$runs) return '<span class="dim">–</span>';
    $html = '<ol class="recent-caps">';
    foreach ($runs as $r) {
        $sid = (int)$r['server_id'];
        $map = url(['s'=>$sid,'p'=>'map','map'=>$r['map_name']]);
        $run = url(['s'=>$sid,'p'=>'run','run'=>(int)$r['run_id']]);
        $html .= '<li><a href="'.h($map).'">'.h($r['map_name']).'</a><a class="mono" href="'.h($run).'">'.h(fmt_ms($r['ms']))
            .'</a><small>'.h(fmt_date($r['run_date'])).($r['status']==='pending' ? ' '.status_badge('pending') : '').'</small></li>';
    }
    return $html.'</ol>';
}

// Keep the same account grouping and server selection as the combined rankings.
function combined_player_caps(array $players): ?array
{
    // 7.7.0 (audit WWW-33): every server with the climb (climb and mixed: SERVER_MODE_GROUPS), as the profile over the
    // servers counts them
    $servers = array_keys(array_filter(selected_servers(),static fn($s)=>in_array($s['mode'],SERVER_MODE_GROUPS['climb'],true)));
    if (!$servers || !has_table('zs_climb_runs')) return null;
    if (!$players) return [];
    $keys = array_column($players,'account_key');
    $slots = implode(',',array_fill(0,count($keys),'?'));
    $key = stats_account_key();
    $profiles = rows("SELECT $key AS account_key,p.server_id,p.profile_id FROM zs_players p
        WHERE p.server_id IN (".implode(',',array_map('intval',$servers)).") AND $key IN ($slots)",$keys);
    $byServer = $result = [];
    foreach ($profiles as $p) $byServer[$p['server_id']][$p['profile_id']] = $p['account_key'];
    foreach ($byServer as $sid=>$accounts) {
        foreach (recent_player_caps((int)$sid,array_keys($accounts)) as $id=>$runs) {
            foreach ($runs as $r) $result[$accounts[$id]][$sid.':'.$r['run_id']] = $r;
        }
    }
    foreach ($result as $key=>$runs) {
        usort($runs, static fn($a,$b)=>[$b['run_date'],(int)$b['server_id'],(int)$b['run_id']] <=> [$a['run_date'],(int)$a['server_id'],(int)$a['run_id']]);
        $result[$key] = array_slice($runs,0,3);
    }
    return $result;
}

const RUN_COLUMNS = ['date'=>'run_date', 'map'=>'map_name', 'player'=>'player_name', 'time'=>'ms',
    'gain'=>'CASE WHEN prev_ticks>0 THEN GREATEST(0, ((CAST(prev_ticks AS SIGNED)*1000+30) DIV 60) - CAST(ms AS SIGNED)) ELSE 0 END',
    'status'=>'status','views'=>'views'];

function run_time_ms(string $value): ?int
{
    if (!preg_match('/^(?:(?:(\d{1,3}):)?(\d{1,4}):)?(\d{1,6})(?:[.,](\d{1,3}))?$/D', $value, $m)) return null;
    if (($m[2] !== '' && (int)$m[3] >= 60) || ($m[1] !== '' && (int)$m[2] >= 60)) return null;
    return (((int)$m[1]*60+(int)$m[2])*60+(int)$m[3])*1000 + (int)str_pad($m[4] ?? '',3,'0');
}

function page_recent(): void
{
    $sid = server_id();
    page_head(t('nav_recent'), 'recent');
    if (!climb_ready()) {
        echo no_climb_note();
        page_foot();
        return;
    }
    $status = get_str('status', 12);
    if (!in_array($status, ['approved', 'pending', 'rejected', 'superseded'], true)) {
        $status = '';
    }
    $flags = ['record'=>CRF_WR,'flag_toofast'=>CRF_TOO_FAST,'flag_teleport'=>CRF_TELEPORT,'flag_noreplay'=>CRF_NO_REPLAY,
        'flag_paused'=>CRF_PAUSED,'flag_review'=>CRF_REVIEW,'flag_exploited'=>CRF_EXPLOITED,
        'flag_legit'=>CRF_CLASSIFIED,'flag_extended'=>CRF_EXTENDED];
    $flag = get_str('flag', 20);
    if (!isset($flags[$flag])) $flag = get_str('wr',1)==='1' ? 'record' : '';
    $mode = strtolower(get_str('mode', 8));
    if (!in_array($mode, MODES, true)) {
        $mode = '';
    }
    $find = get_str('q', 64);
    $network = all_servers_view();
    $player = $network ? 0 : max(0, get_int('player'));
    $map = get_str('map', 64);
    $where = stats_scope($network);
    $args = $network ? [] : [$sid];
    $order = table_order(RUN_COLUMNS);
    $from = get_str('from',24);
    $to = get_str('to',24);
    $min = run_time_ms($from);
    $max = run_time_ms($to);
    $invalid = ($from !== '' && $min === null) || ($to !== '' && $max === null) || ($min !== null && $max !== null && $min > $max);
    if ($min !== null) { $where .= ' AND ms >= ?'; $args[] = $min; }
    if ($max !== null) { $where .= ' AND ms <= ?'; $args[] = $max; }
    if ($status !== '') {
        $where .= ' AND status = ?';
        $args[] = $status;
    }
    if ($flag !== '') {
        $where .= ' AND (flag_bits & ?) <> 0';
        $args[] = $flags[$flag];
        if ($flag === 'flag_legit') $where .= ' AND (flag_bits & '.CRF_EXPLOITED.') = 0';
        if ($flags[$flag] & CRF_PENDING_WARNINGS) $where .= " AND status='pending'";
    }
    if ($mode !== '') {
        $where .= ' AND climb_mode = ?';
        $args[] = $mode;
    }
    if ($player > 0) {
        $where .= ' AND ' . run_member_filter($player, $args, $sid);
    }
    if ($map !== '') {
        $where .= ' AND map_name = ?';
        $args[] = $map;
    }
    if ($find !== '') {
        $search = [];
        if (!$player) {
            $search[] = 'player_name LIKE ?';
            $args[] = like($find);
            if (has_column('zs_climb_runs','squad')) {
                $search[] = "(climb_mode='coop' AND JSON_SEARCH(IF(JSON_VALID(squad),squad,'[]'),'one',?,NULL,'$[*].name') IS NOT NULL)";
                $args[] = like($find);
            }
        }
        if ($map === '') { $search[] = 'map_name LIKE ?'; $args[] = like($find); }
        if (preg_match('/^#(\d{1,9})$/D', $find, $mm) || (!$player && $map==='' && preg_match('/^(\d{1,9})$/D', $find, $mm))) {
            $search[] = 'run_id = ?'; $args[] = (int)$mm[1];
        }
        $where .= ' AND (' . ($search ? implode(' OR ', $search) : '0=1') . ')';
    }
    // the list of a player or of a map
    $title = t('nav_recent');
    if ($player > 0) {
        $title = t('runs_of', names_for([$player])[$player] ?? '#' . $player);
    } elseif ($map !== '') {
        $title = t('runs_on', $map);
    }
    echo '<h1>' . h($title) . '</h1>';
    $keep = ['player'=>$player ?: '', 'map'=>$map, 'mode'=>$mode, 'status'=>$status, 'flag'=>$flag,
        'from'=>$from,'to'=>$to,'order'=>order_param($order)];
    $params = ['p'=>'recent','q'=>$find] + $keep;
    if ($player > 0 || $map !== '') {
        echo '<p class="sub">' . ($player > 0 ? player_link($player, names_for([$player])[$player] ?? null) : ($network ? h($map) : map_cell($map))) . ' &middot; <a href="'
            . h(url(['player'=>'','map'=>''] + $params)) . '">' . h(t('clear')) . '</a></p>';
    }
    $hint = $player ? 'find_map' : ($map === '' ? 'find_run' : 'find_player');
    echo '<div class="toolbar">' . list_search('recent', $find, $player && $map!=='' ? t('run').' #' : t($hint), $keep, '', 'run-search', ['from','to','flag']) . '<div class="filters">';
    foreach (['','approved','pending','rejected','superseded'] as $k) {
        echo '<a class="chip' . ($status === $k ? ' on' : '') . '" href="' . h(url(['status'=>$k] + $params)) . '">' . h(first_upper(t($k === '' ? 'all' : 'st_'.$k))) . '</a>';
    }
    $modes = modes_used($network ? null : $sid, $mode);
    if (count($modes) > 1) {
        echo '</div><div class="filters">';
        foreach (array_merge([''], $modes) as $md) {
            echo '<a class="chip' . ($mode === $md ? ' on' : '') . '" href="' . h(url(['p' => 'recent', 'mode' => $md] + $keep + ['q' => $find]))
                . '"' . ($md === '' ? '' : ' title="' . h(t('mode_hint_' . $md)) . '"') . '>' . h($md === '' ? t('all') : mode_name($md)) . '</a>';
        }
    }
    // the same list as !topruns in the game: every saved run, the fastest first
    $fastest = $order === ['time' => 'asc'];
    echo '</div><div class="filters">';
    foreach ([['order_newest', ''], ['order_fastest', 'time']] as [$label, $by]) {
        $on = $by === 'time' ? $fastest : !$order;
        echo '<a class="chip' . ($on ? ' on' : '') . '" href="' . h(url(['order' => $by] + $params)) . '">'
            . site_icon($by === 'time' ? 'timer' : 'calendar') . h(t($label)) . '</a>';
    }
    echo '</div></div>';
    echo '<details class="run-filters"'.($from!=='' || $to!=='' || $flag!=='' ? ' open' : '').'><summary>'.site_icon('filters').h(t('run_filters')).'</summary>'
        .'<div class="run-filter-fields">';
    foreach (['from'=>$from,'to'=>$to] as $key=>$value) {
        echo '<label>'.h(t('run_'.$key)).'<input form="run-search" name="'.$key.'" value="'.h($value).'" maxlength="24" placeholder="0:19.100"></label>';
    }
    echo '<label>'.h(t('marks')).'<select form="run-search" name="flag"><option value="">'.h(t('all')).'</option>';
    foreach ($flags as $key=>$bit) echo '<option value="'.$key.'"'.($key===$flag ? ' selected' : '').'>'.h(t($key)).'</option>';
    echo '</select></label><button form="run-search">'.h(t('find')).'</button>';
    if ($flag!=='' || $from!=='' || $to!=='') echo '<a href="'.h(url(['flag'=>'','from'=>'','to'=>'']+$params)).'">'.h(t('clear')).'</a>';
    echo '</div></details>';
    if ($invalid) { echo '<p class="note warn">'.h(t('run_time_invalid')).'</p>'; page_foot(); return; }
    $total = (int) val("SELECT COUNT(*) FROM zs_climb_runs p WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $by = table_order_sql($order, RUN_COLUMNS, 'run_date DESC, server_id, run_id DESC');
    $views=run_views_sql();
    $list = rows("SELECT $views,server_id,run_id,account_id,map_name,climb_mode,player_name,ms,run_date,status,decided_at,decided_by,prev_ticks,flag_bits
        FROM zs_climb_runs p WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    echo '<section class="card flush">';
    runs_table($list, false, $params, $order);
    echo pager($page, $pages, ['p' => 'recent'] + $keep + ['q' => $find]) . '</section>';
    page_foot();
}

function runs_table(array $list, bool $admin, array $params = [], array $order = [], string $anchor = ''): void
{
    if (!$list) {
        echo '<p class="dim pad">' . h(t('none_yet')) . '</p>';
        return;
    }
    $network = all_servers_view();
    $servers = $network ? cfg('servers') : [];
    $ratings=run_list_scores($list);
    record_runs_load($list, $network ? null : server_id());
    echo '<div class="scroll"><table class="list stack-sm runs-list"><thead><tr>';
    if ($network) echo '<th>'.h(t('nav_server')).'</th>';
    foreach (['date'=>'date','map'=>'map','player'=>'player','time'=>'time','gain'=>'better_by','views'=>'run_views','rating'=>'stars_run','flags'=>'marks','status'=>'status'] as $key=>$label) {
        $class = in_array($key,['gain','time','views'],true) ? 'r' : '';
        echo $params && isset(RUN_COLUMNS[$key]) ? order_header($key,t($label),$order,$params,$class,$anchor)
            : '<th scope="col" class="'.$class.'">'.h(t($label)).'</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($list as $r) {
        $better = (int) $r['prev_ticks'] > 0 ? ticks_ms($r['prev_ticks']) - (int) $r['ms'] : 0;
        $link = $admin ? '<a href="' . h(url(['p' => 'admin', 'a' => 'run', 'run' => $r['run_id']])) . '">' . h(fmt_ms($r['ms'])) . '</a>'
            : run_link((int) $r['run_id'], fmt_ms($r['ms']));
        if ($network) {
            $origin = (int)$r['server_id'];
            $originLink = static fn(array $to,string $label) => '<a href="'.h(url(['s'=>$origin]+$to)).'">'.h($label).'</a>';
            $map = map_cell($r['map_name'],'xs',$origin,null,true,'<span class="mode">'.h(mode_name($r['climb_mode'])).'</span>');
            $player = $originLink(['p'=>'player','id'=>$r['account_id']],$r['player_name']);
            $link = $originLink(['p'=>'run','run'=>$r['run_id']],fmt_ms($r['ms']));
        } else {
            $map = map_cell($r['map_name'],'xs',null,null,true,'<span class="mode">'.h(mode_name($r['climb_mode'])).'</span>');
            $player = player_link((int)$r['account_id'],$r['player_name']);
        }
        echo '<tr>'.($network ? '<td>'.h($servers[$origin]).'</td>' : '').'<td class="dim nowrap">' . h(fmt_date($r['run_date'])) . '</td><td class="cell-main">' . $map
            . '</td><td>' . $player . '</td><td class="r mono">'
            . $link . '</td><td class="r mono dim">' . ($better > 0 ? '-' . h(number_format($better / 1000, 3)) : '') . '</td><td class="r">'.fmt_num($r['views']).'</td><td>'.run_list_stars($r,$ratings).'</td><td>'
            . flag_badges((int) $r['flag_bits'], $r['status'], run_record_now($network ? (int) $r['server_id'] : server_id(), $r)) . '</td><td>' . run_status_badge($r) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------- the players ----------------

function page_players(): void
{
    $sid = server_id();
    page_head(t('nav_players'), 'players');
    if (!has_table('zs_players')) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
        page_foot();
        return;
    }
    if (!all_servers_view() && server_mode() === 'climb' && get_str('scope',6) !== 'all' && climb_ready()) {
        climb_player_directory($sid);
        page_foot();
        return;
    }
    $group = get_str('g', 10);
    if (!isset(STAT_GROUPS[$group])) {
        $group = 'general';
    }
    $all = all_servers_view() || get_str('scope', 6) === 'all';
    $cols = stats_cols($group, $all);
    $sorts = stat_sorts($cols);
    $sort = get_str('sort', 24);
    if (!in_array($sort, $sorts, true)) {
        $sort = $sorts[0];
    }
    $dir = get_str('dir', 4);
    if (!in_array($dir, ['asc', 'desc'], true)) {
        $dir = '';
    }
    $asc = $dir === 'asc' || ($dir === '' && STAT_DEFS[$sort][3] < 0);
    $stack = table_order(array_fill_keys(array_merge(['player'],$sorts),true));
    $sorting = ['sort'=>$sort,'dir'=>$dir,'order'=>order_param($stack)];
    $find = get_str('q', 40);

    echo '<h1>' . h(t('nav_players')) . '</h1>';
    // the server: its accounts, the most players online, its matches, the kills, caps and the time of all
    $srv = !$all && has_table('zs_server') ? row('SELECT accounts, peak_online, total_matches FROM zs_server WHERE server_id = ?', [$sid]) : null;
    $count = $all ? 'COUNT(DISTINCT ' . stats_account_key() . ')' : 'COUNT(*)';
    $sum = row("SELECT $count n, COALESCE(SUM(kills), 0) kills, COALESCE(SUM(caps), 0) caps, COALESCE(SUM(playtime_sec), 0) secs "
        . 'FROM zs_players p WHERE ' . stats_scope($all), $all ? [] : [$sid]);
    $tiles = [t('accounts') => fmt_num($srv !== null && (int) $srv['accounts'] > 0 ? $srv['accounts'] : $sum['n'])];
    if ($srv !== null) {
        $tiles[t('peak_online')] = fmt_num($srv['peak_online']);
        $tiles[t('matches')] = fmt_num($srv['total_matches']);
    }
    $tiles[t('st_kills')] = fmt_num($sum['kills']);
    $tiles[t('st_caps')] = fmt_num($sum['caps']);
    $tiles[t('st_playtime_sec')] = fmt_hours($sum['secs']);
    echo stat_tiles($tiles);

    $scope = $all ? 'all' : '';
    echo '<section class="card flush"><div class="tabs">';
    foreach (array_keys(STAT_GROUPS) as $g) {
        echo '<a class="tab' . ($g === $group ? ' on' : '') . '" href="' . h(url(['p' => 'players', 'g' => $g, 'q' => $find, 'scope' => $scope])) . '">'
            . h(t('grp_' . $g)) . '</a>';
    }
    echo '</div><div class="toolbar">' . list_search('players', $find, t('find_player'), ['g'=>$group,'scope'=>$scope]+$sorting);
    if (!$all && stats_many_servers()) {
        echo '<div class="filters">';
        foreach (['' => t('scope_server'), 'all' => t('scope_all')] as $k => $label) {
            echo '<a class="chip' . ($k === $scope ? ' on' : '') . '" href="' . h(url(['p' => 'players', 'g' => $group, 'sort' => $sort, 'dir' => $dir,
                'q' => $find, 's' => $k === 'all' ? 'all' : $sid]+$sorting)) . '">' . h($label) . '</a>';
        }
        echo '</div>';
    }
    [$list, $total, $off, $pages, $page] = stats_list($cols, $sort, $asc, $find, $all, $sid, get_int('page', 1),$stack);
    echo ($find !== '' ? '<span class="count">' . h(t('shown_of', $total, (int) $sum['n'])) . '</span>' : '') . '</div>';
    $params = ['p' => 'players', 'g' => $group, 'q' => $find, 'scope' => $scope]+$sorting;
    $caps = $all ? combined_player_caps($list) : null;
    echo stats_table($cols, $list, $off, array_key_first($stack) ?? $sort, $asc, $params,$stack,$caps) . pager($page, $pages, $params) . '</section>';
    if ($total > 0 && !stats_have_json($sid, $all)) {
        echo '<div class="note info">' . h(t('stats_nojson')) . '</div>';
    }
    page_foot();
}

// the columns of a group the database has: the JSON's only with FullJson
function stats_cols(string $group, bool $all = false): array
{
    $cols = STAT_GROUPS[$group] ?? STAT_GROUPS['general'];
    if (!stats_have_json(server_id(), $all)) {
        $cols = array_values(array_filter($cols, function ($k) {
            return STAT_DEFS[$k][0] !== 'j';
        }));
    }
    return $cols;
}

// the table of the players' figures: # (the place in the game's ranking when sorted by points on one server, else the place by
// the column sorted by), the player, the figures; the head of a column sorts by it (the better way first; on the
// column sorted by: the other way)
function stats_table(array $cols, array $rows, int $off, string $sort, bool $asc, array $params, ?array $stack=null, ?array $caps=null): string
{
    $out = '<div class="scroll"><table class="list stats"><thead><tr><th>#</th>'
        . ($stack === null ? '<th>'.h(t('player')).'</th>' : order_header('player',t('player'),$stack,$params));
    foreach ($cols as $k) {
        if (STAT_DEFS[$k][2] === 'text') {
            $out .= '<th class="r">' . h(t('st_' . $k)) . '</th>';
            continue;
        }
        if ($stack !== null) {
            $out .= order_header($k,t('st_'.$k),$stack,$params,'r');
            continue;
        }
        $better = STAT_DEFS[$k][3] < 0 ? 'asc' : 'desc';
        $on = $k === $sort;
        $dir = $on ? ($asc ? 'desc' : 'asc') : $better;
        $out .= '<th class="r"><a href="' . h(url($params + ['sort' => $k, 'dir' => $dir === $better ? '' : $dir])) . '"'
            . ($on ? ' class="on ' . ($asc ? 'asc' : 'desc') . '"' : '') . '>' . h(t('st_' . $k)) . '</a></th>';
    }
    if ($caps !== null) $out .= '<th>'.h(t('recent_caps')).'</th>';
    $out .= '</tr></thead><tbody>';
    $cards = [];
    if ($stack !== null) foreach (STAT_CARDS as $group=>$keys) $cards += array_fill_keys($keys,$group);
    $combined = all_servers_view() || ($params['scope'] ?? '') === 'all';
    $dir = $stack ? $stack[$sort] : ($asc ? 'asc' : 'desc');
    $plain = array_keys(array_filter(STAT_DEFS, static fn(array $d): bool => in_array($d[2], ['text', 'date'], true)));
    $less = array_keys(array_filter(STAT_DEFS, static fn(array $d): bool => $d[3] < 0));
    $places = list_has_places((string) ($params['q'] ?? ''), $sort, $dir, ['player', ...$plain], $less);
    foreach ($rows as $i => $r) {
        $ranked = !$combined && in_array($sort, ['points', 'rank_pos'], true) && isset($r['place']);
        $s = (int) $r['sid'];
        $profile = ['s' => $combined ? (all_servers_view() ? server_scope_param() : 'all') : $s, 'origin'=>$combined ? $s : null, 'p'=>'player','id'=>(int)$r['id']];
        $href = url($profile);
        $out .= '<tr>' . ($ranked ? place_cell((int) $r['place'], t('place_hidden_hint')) : place_cell($places ? $off + $i + 1 : 0))
            . '<td><a href="' . h($href) . '">' . h((string) $r['name'] !== '' ? $r['name']
            : '#' . $r['id']) . '</a>' . ((int) ($r['servers'] ?? 1) > 1 ? ' <span class="badge">' . h(t('servers_n', (int) $r['servers']))
            . '</span>' : '') . '</td>';
        foreach ($cols as $k) {
            $value = stat_fmt($k,$r[$k] ?? null);
            $content = h($value);
            if (isset($cards[$k]) && !in_array($value,['-','–'],true)) {
                $detail = $combined ? url($profile+['stat'=>$k]).'#network-stat' : $href.'#stats-'.$cards[$k];
                $content = '<a href="'.h($detail).'" aria-label="'.h($r['name'].' · '.t('st_'.$k).' · '.$value).'">'.$content.'</a>';
            }
            $out .= '<td class="r' . ($k === $sort ? ' sorted' : '') . '">' . $content . '</td>';
        }
        if ($caps !== null) $out .= '<td>'.recent_caps_list($caps[$r['account_key']] ?? []).'</td>';
        $out .= '</tr>';
    }
    if (!$rows) {
        $out .= '<tr><td colspan="' . (count($cols) + 2 + (int)($caps !== null)) . '" class="dim">' . h(t('none_yet')) . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

require_once __DIR__ . '/player.php';

function climb_player_directory(int $sid): void
{
    $find=get_str('q',40);
    $where='p.server_id=?'; $args=[$sid];
    if ($find!=='') { $where.=' AND p.name LIKE ?'; $args[]=like($find); }
    $count=(int)val('SELECT COUNT(*) FROM zs_players p WHERE '.$where,$args);
    // 24 a page: the grid of 1 to 4 columns fills its rows
    [$off,$pages,$page,$per]=paging($count,get_int('page',1),24);
    $list=rows("SELECT p.profile_id,p.name,COALESCE(s.n,0) maps,COALESCE(s.podium,0) podium,s.latest,
        (SELECT MAX(r.run_id) FROM zs_climb_times pb JOIN zs_climb_runs r
            ON r.server_id=pb.server_id AND r.run_id=pb.best_run AND r.map_name=pb.map_name
            AND r.climb_mode=pb.climb_mode AND r.ticks=pb.best_ticks
            WHERE pb.server_id=p.server_id AND pb.account_id=p.profile_id AND pb.best_date=s.latest
            AND pb.best_ticks>0) latest_run
        FROM zs_players p LEFT JOIN (SELECT account_id,COUNT(DISTINCT CASE WHEN best_ticks>0 THEN map_name END) n,
        COUNT(DISTINCT CASE WHEN best_ticks>0 AND rank_pos BETWEEN 1 AND 3 THEN map_name END) podium,MAX(CASE WHEN best_ticks>0 THEN best_date END) latest
        FROM zs_climb_times WHERE server_id=? GROUP BY account_id) s ON s.account_id=p.profile_id
        WHERE $where ORDER BY s.latest DESC,p.last_seen DESC,p.profile_id LIMIT ?,?",array_merge([$sid],$args,[$off,$per]));
    echo '<div class="climb-directory"><header><h1>'.h(t('nav_players')).' <small>'.fmt_num($count).'</small></h1>'.head_tools().list_search('players',$find,t('find_player')).'</header>';
    if (!$list) echo '<p class="card">'.h(t('none_yet')).'</p>';
    $counts=player_run_counts($sid,array_column($list,'profile_id'));
    $caps=recent_player_caps($sid,array_keys($counts));
    $follows=follow_known($sid,array_column($list,'profile_id'));
    echo '<div class="runner-grid">';
    foreach ($list as $p) {
        echo '<article class="card runner"><div class="runner-summary"><header><h2>'.player_link((int)$p['profile_id'],$p['name']).'</h2><small class="dim">#'.(int)$p['profile_id'].'</small>'
            .follow_button($sid,(int)$p['profile_id'],(string)$p['name'],true,$follows).'</header>';
        if ($p['latest']) {
            $label=t('dir_latest_pb').' · '.fmt_date($p['latest']);
            echo '<small class="dim">'.($p['latest_run'] ? run_link((int)$p['latest_run'],$label) : h($label)).'</small>';
        }
        echo '<dl>';
        $p += $counts[$p['profile_id']] ?? [];
        $history = ['s'=>$sid,'p'=>'recent','player'=>(int)$p['profile_id']];
        $profile = ['s'=>$sid,'p'=>'player','id'=>(int)$p['profile_id']];
        $metrics = ['saved'=>['saved_runs',url($history)],'approved'=>['approved_runs',url($history+['status'=>'approved'])],
            'maps'=>['maps',url($profile+['pbsort'=>'map','pbdir'=>'asc']).'#climb-pbs'],'podium'=>['dir_podium',url($profile).'#podium']];
        foreach ($metrics as $key=>[$label,$href]) {
            $count = fmt_num($p[$key] ?? 0);
            echo '<div><dt><a href="'.h($href).'">'.h(t($label)).'<span class="sr-only"> · '.$count.'</span></a></dt><dd>'.$count.'</dd></div>';
        }
        echo '</dl></div><section class="runner-caps"><h3>'.h(t('recent_caps')).'</h3>';
        $recent = $caps[$p['profile_id']] ?? [];
        echo $recent ? recent_caps_list($recent) : '<small class="dim">'.h(t('none_yet')).'</small>';
        echo '</section></article>';
    }
    echo '</div>'.pager($page,$pages,['p'=>'players','q'=>$find]);
    if ($find==='' && $page===1) {
        $runs=rows("SELECT map_name,player_name,ms,run_id,run_date,climb_mode,account_id,status,decided_at,decided_by FROM zs_climb_runs
            WHERE server_id=? AND ticks>0 ORDER BY run_date DESC,run_id DESC LIMIT 8",[$sid]);
        if ($runs) {
            echo '<section class="directory-history"><h2>'.site_icon('history').' '.h(t('last_runs')).'</h2><div class="recent-runners">';
            foreach ($runs as $r) {
                $preview = map_thumb_preview($r['map_name'],'md',$sid);
                if ($preview === '') {
                    $preview = '<a href="'.h(url(['p'=>'run','run'=>(int)$r['run_id']])).'" aria-label="'.h(t('run').' #'.$r['run_id'].' · '.$r['map_name']).'">'.site_icon('maps').'</a>';
                }
                echo '<article class="card recent-run"><span class="run-preview">'.$preview.'</span>'
                    .'<div class="run-caption"><strong>'.map_link($r['map_name']).'</strong><p>'.player_link((int)$r['account_id'],$r['player_name']).' <span class="mode">'.h(mode_name($r['climb_mode'])).'</span></p>'
                    .'<div class="run-clock">'.site_icon('timer').run_link((int)$r['run_id'],fmt_ms($r['ms'])).($r['status']==='approved' ? '' : run_status_badge($r, false)).'</div><small>'.h(fmt_date($r['run_date'])).'</small></div></article>';
            }
            echo '</div></section>';
        }
    }
    echo '</div>';
}

// The old address of the live map (?p=live, &id= a player to follow): the page "Server", which shows it (7.3.0)
function page_live(): void
{
    page_server();
}

// The live map of a Climb server on its page "Server": the players, the map being played with its heart and
// its stars (p=maptools&only=live, assets/live-map.js), the map with the players, and the chat beside it. The
// chat panel stays hidden until the game server publishes a chat ([MySQL] WebLiveChat); the website's own
// chat (lib/webchat.php) writes into it when the admin allows that.
function live_map_section(int $sid, int $player): string
{
    return '<section class="card motion-view" data-source="'.h(url(['s'=>$sid,'p'=>'api','f'=>'motion'])).'"
        data-geo="'.h(url(['s'=>$sid,'p'=>'api','f'=>'geo'])).'" data-player="'.$player.'"'
        .(tele_server_on($sid) ? ' data-teles="'.h(url(['s'=>$sid,'p'=>'api','f'=>'teles'])).'"' : '').'
        data-map-url="'.h(url(['s'=>$sid,'p'=>'map'])).'" data-profile-url="'.h(url(['s'=>$sid,'p'=>'player'])).'"
        data-tools-url="'.h(url(['s'=>$sid,'p'=>'maptools','only'=>'live'])).'"
        data-wait="'.h(t('motion_wait')).'" data-empty="'.h(t('motion_empty')).'" data-no-positions="'.h(t('motion_no_positions')).'" data-no-map="'.h(t('motion_terrain')).'"
        data-chat-empty="'.h(t('live_chat_empty')).'" data-chat-spec="'.h(t('live_chat_spec')).'" data-chat-web="'.h(t('webchat_badge')).'" data-chat-site="'.h(t('webchat_site_mark')).'"
        data-chat-hide="'.h(t('live_chat_hide')).'" data-chat-show="'.h(t('live_chat_show')).'">
        <header><div class="live-head"><h2>'.site_icon('live').h(t('live_map')).'</h2><div class="live-map-line"><strong><a data-map-name></a></strong>'
        .'<span class="live-map-tools" data-live-tools></span><span class="live-state" role="status"></span></div>
        <ul class="live-profiles" aria-label="'.h(t('nav_players')).'" hidden></ul></div>
        <label class="live-follow">'.h(t('player')).' <select><option value="0">'.h(t('rp_all')).'</option></select></label>
        </header><div class="motion-layout">'.replay_box('',[],'',true,true)
        // 7.5.1: the handle between the map and the chat (its width) and the button that folds the chat (assets/live-map.js)
        .'<div class="live-chat-resizer" role="separator" aria-orientation="vertical" tabindex="0" aria-label="'.h(t('live_chat_width')).'" title="'.h(t('live_chat_width')).'"></div>'
        .'<aside class="live-chat-panel" data-live-chat hidden><div class="live-chat-head"><h2>'.site_icon('teams').h(t('live_chat')).'</h2>'
        // 7.7.0: only the chat, the map hidden (assets/live-map.js)
        .'<button type="button" class="live-chat-only" aria-pressed="false" aria-label="'.h(t('live_chat_only')).'" title="'.h(t('live_chat_only')).'">'
        .site_icon('chat_only').'</button>'
        .'<button type="button" class="live-chat-fold" aria-expanded="true" aria-label="'.h(t('live_chat_hide')).'" title="'.h(t('live_chat_hide')).'">'
        .site_icon('chat_hide').'<span class="live-chat-unread" hidden></span></button></div>'
        .live_chat_form($sid,'<ol class="live-chat-lines" aria-live="polite" aria-relevant="additions"></ol>').webchat_form($sid).'</aside></div></section>';
}

function page_demo(): void
{
    $file = get_str('file', 140);
    $player = get_int('player');
    $url = '';
    $map = '';
    if ($file !== '' && is_admin() && asset_find('demo', $file) !== null) {
        $url = url(['p' => 'api', 'f' => 'asset', 'kind' => 'demo', 'name' => $file]);
        $map = demo_map($file);
    }
    page_head(t('demos'), 'demo');
    echo '<section class="card"><h1>' . site_icon('demo') . h(t('demos')) . ($url !== '' ? ' <small>' . h($file) . '</small>' : '') . '</h1>';
    echo '<p class="muted">' . h(t('demo_intro')) . '</p>';
    echo '<label class="demo-drop" data-demo-drop>'.site_icon('demo').'<strong>'.h(rot_label('Drop a demo here or choose a file','Upuść demo tutaj lub wybierz plik')).'</strong>'
        .'<small>'.h(rot_label('Soldat .sdm · Played locally in your browser','Soldat .sdm · Odtwarzanie lokalnie w przeglądarce')).'</small>'
        .'<input type="file" accept=".sdm" aria-describedby="demo-file-status" data-demo-file="#demo-view" data-too-large="'
        .h(rot_label('This file exceeds the 256 MiB playback limit.','Plik przekracza limit odtwarzacza 256 MiB.'))
        .'"></label><p class="demo-file-status" id="demo-file-status" role="status"></p>';
    echo demo_box($url, $map, $player) . music_picker() . '</section>';
    if (is_admin()) {
        $list = demo_files();
        $all = count($list);
        $columns=['date'=>'time','map'=>'map','size'=>'size','file'=>'file'];
        $order=table_order($columns);
        $params=['p'=>'demo','file'=>$file,'player'=>$player ?: null,'order'=>order_param($order)];
        $find = get_str('q', 64);
        if ($find !== '') {
            $list = array_filter($list, function ($name) use ($find) {
                return stripos((string) $name, $find) !== false;
            }, ARRAY_FILTER_USE_KEY);
        }
        [$off, $pages, $page, $per] = paging(count($list), get_int('page', 1));
        foreach ($list as $name=>[$size,$time]) $list[$name]=['size'=>$size,'time'=>$time,'map'=>demo_map((string)$name),'file'=>(string)$name];
        $list=ordered_records($list,$order,$columns);
        echo '<section class="card" id="demo-files"><h2>' . site_icon('demo') . h(t('demo_files')) . ' <span class="dim">(' . $all . ')</span></h2>'
            . list_search('demo', $find, t('find_map'), array_diff_key($params,['p'=>true]));
        if (!$list) {
            echo '<p class="muted">' . ($find !== '' ? h(t('search_none')) : public_note('demo_none', 'demo_none_admin')) . '</p>';
        } else {
            echo '<div class="scroll"><table class="list"><thead><tr>';
            foreach (['date'=>'demo_when','map'=>'demo_map','size'=>'demo_size','file'=>'demo_filename'] as $key=>$label)
                echo order_header($key,t($label),$order,$params+['q'=>$find],$key==='size'?'r':'','demo-files');
            echo '</tr></thead><tbody>';
            $visible = array_slice($list, $off, $per, true);
            $registered = registered_map_names(server_id(),array_column($visible,'map'));
            foreach ($visible as $name => ['size'=>$size,'time'=>$time,'map'=>$dm]) {
                $map = $registered[mb_strtolower($dm)] ?? null;
                $caption = $map === null ? h($dm) : map_link($map);
                echo '<tr><td class="nowrap">' . h(date('Y-m-d H:i', $time)) . '</td><td>' . ($dm !== '' ? '<span class="mapname">' . map_thumb_preview($dm) . $caption . '</span>' : '') . '</td><td class="r">'
                    . h(number_format($size / 1024, 0, ',', ' ')) . ' KB</td><td><a href="' . h(url(['file'=>$name,'page'=>$page,'q'=>$find]+$params))
                    . '">' . h((string) $name) . '</a></td></tr>';
            }
            echo '</tbody></table></div>' . pager($page, $pages, $params+['q'=>$find],'demo-files');
        }
        echo '</section>';
    }
    page_foot();
}

// ---------------- finding ----------------

// LIKE %text% with its wildcards taken as they are
function like(string $s): string
{
    return '%' . addcslashes($s, '%_\\') . '%';
}

// a condition on the column $col: the accounts with $find in a name (their name now, or a name they ran with);
// [sql, args] - every match, in SQL, so a list of them is never cut short
function account_match_sql(string $col, string $find): array
{
    $parts = [];
    $args = [];
    if (has_table('zs_players')) {
        $parts[] = "$col IN (SELECT profile_id FROM zs_players WHERE server_id = ? AND name LIKE ?)";
        array_push($args, server_id(), like($find));
    }
    if (has_table('zs_climb_runs')) {
        $parts[] = "$col IN (SELECT account_id FROM zs_climb_runs WHERE server_id = ? AND player_name LIKE ?)";
        array_push($args, server_id(), like($find));
    }
    return [$parts ? '(' . implode(' OR ', $parts) . ')' : '0', $args];
}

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
    if (has_table('zs_climb_runs')) {
        foreach (rows('SELECT account_id FROM zs_climb_runs WHERE server_id = ? AND player_name LIKE ? '
            . 'GROUP BY account_id ORDER BY MAX(player_name = ?) DESC, MIN(player_name), account_id LIMIT ' . $max,
            [server_id(), like($find), $find]) as $r) {
            $ids[(int) $r['account_id']] = true;
        }
    }
    return array_keys($ids);
}

// the search box of a list: the other settings of the list go along, the list starts again at its first page
function list_search(string $page, string $find, string $placeholder, array $keep = [], string $anchor = '', string $id = '', array $externalFields = []): string
{
    $fragment = $anchor === '' ? '' : '#' . rawurlencode($anchor);
    $out = '<form class="search"'.($id !== '' ? ' id="'.h($id).'"' : '').' method="get" action="' . h(base_path() . 'index.php' . $fragment) . '">';
    if (all_servers_view() || count(cfg('servers', [])) > 1) {
        $out .= '<input type="hidden" name="s" value="' . (server_scope_param()) . '">';
    }
    $out .= '<input type="hidden" name="p" value="' . h($page) . '">';
    foreach ($keep as $k => $val) {
        if ($val !== '' && $val !== null && !in_array($k,$externalFields,true)) {
            $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $val) . '">';
        }
    }
    return $out . '<input type="search" name="q" value="' . h($find) . '" placeholder="' . h($placeholder) . '" aria-label="' . h($placeholder)
        . '"><button type="submit">' . h(t('find')) . '</button>' . ($find !== '' ? '<a class="clear" href="' . h(url(['p' => $page] + $keep) . $fragment)
        . '">' . h(t('clear')) . '</a>' : '') . '</form>';
}

// the cards of maps (the start, the search): the picture, the name, the difficulty, the record, the runs
function map_cards(array $maps): string
{
    $names = names_for(array_column($maps, 'pure_wr_id'));
    $records = map_record_runs($maps);
    $out = '<div class="mapcards">';
    foreach ($maps as $m) {
        $thumb = map_thumb_preview($m['map_name'], 'md');
        $tier = (int) $m['tier_used'];
        $out .= '<article class="mapcard">'
            . ($thumb ?: '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>') . '<span class="mc-body"><span class="mc-name">'.map_link($m['map_name'])
            . '</span><span class="mc-tier t' . $tier . '">' . h(tier_name($tier)) . '</span><span class="mc-wr">'
            . ((int)$m['pure_wr_ticks'] ? wr_cell((int)$m['pure_wr_ticks'],(int)$m['pure_wr_id'],$names,$records[mb_strtolower($m['map_name'])]['pure'] ?? 0) : h(t('unbeaten')))
            . '</span><span class="mc-n dim">'.h(t('runs_n',(int)$m['runs'])).'</span></span></article>';
    }
    return $out . '</div>';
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
            runs_table([$r], false);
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
        foreach ($show as $id) {
            $st = $stats[$id] ?? null;
            $cl = $climb[$id] ?? null;
            echo '<tr><td>' . player_link($id, $names[$id]) . ' <span class="dim">#' . $id . '</span></td><td class="r mono">'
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
            runs_table($runs, false, ['p'=>'recent','q'=>$find]);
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

function server_stat_routes(): array
{
    $activity = ['p'=>'maps','t'=>'activity'];
    $players = ['p'=>'players'];
    $playTime = $players + ['g'=>'activity','order'=>'-playtime_sec'];
    return [
        t('maps')=>['p'=>'maps','t'=>'climb'],
        t('climbers')=>['p'=>'climbers'], t('saved_runs')=>['p'=>'recent'],
        t('runs')=>$activity + ['order'=>'-runs'], t('finishes')=>$activity + ['order'=>'-finishes'],
        t('time_climbed')=>$activity + ['order'=>'-time'],
        t('accounts')=>$players, t('nav_players')=>$players,
        t('st_kills')=>$players + ['g'=>'combat','order'=>'-kills'],
        t('st_caps')=>$players + ['g'=>'team','order'=>'-caps'],
        t('play_time')=>$playTime, t('st_playtime_sec')=>$playTime,
        t('matches')=>['p'=>'maps','t'=>'all','order'=>'-plays'],
    ];
}

// the server in figures: accounts, the most players online, matches, the kills, caps and time of all
function server_tiles(): string
{
    $sid = server_id();
    $srv = has_table('zs_server') ? row('SELECT accounts, peak_online, total_matches FROM zs_server WHERE server_id = ?', [$sid]) : null;
    $sum = row('SELECT COUNT(*) n, COALESCE(SUM(kills), 0) kills, COALESCE(SUM(caps), 0) caps, COALESCE(SUM(playtime_sec), 0) secs '
        . 'FROM zs_players WHERE server_id = ?', [$sid]);
    $tiles = [t('accounts') => fmt_num($srv !== null && (int) $srv['accounts'] > 0 ? $srv['accounts'] : $sum['n'])];
    if ($srv !== null) {
        $tiles[t('peak_online')] = fmt_num($srv['peak_online']);
        $tiles[t('matches')] = fmt_num($srv['total_matches']);
    }
    $tiles[t('st_kills')] = fmt_num($sum['kills']);
    $tiles[t('st_caps')] = fmt_num($sum['caps']);
    $tiles[t('st_playtime_sec')] = fmt_hours($sum['secs']);
    return stat_tiles($tiles, '', server_stat_routes());
}

// a bar of a little chart, as wide as $n of $max (an SVG: the page allows no inline style)
function bar_svg(int $n, int $max): string
{
    $w = $max > 0 ? max(0.0, min(100.0, 100 * $n / $max)) : 0.0;
    return '<svg class="bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="10" rx="2" '
        . 'class="bar-bg"/><rect width="' . number_format($w, 2, '.', '') . '" height="10" rx="2" class="bar-fg"/></svg>';
}

// the climb maps (zs_climb_maps): the records, finishers, runs, the first finish; sorting, filters by kind and
// difficulty, a search, pages
function maps_climb_list(int $all): void
{
    $sid = server_id();
    if (!climb_ready()) {
        echo no_climb_note();
        return;
    }
    // 7.12.1: the date of the map's last record (record_at) is a column and the first order: the newest records first
    [$sorts, $columns] = maps_climb_orders();
    $sort = get_str('sort', 12);
    if (!isset($sorts[$sort])) {
        $sort = 'record';
    }
    $rated = has_table('zs_web_ratings');
    if ($rated) $columns['rating']='(rating_steps IS NULL), rating_steps';
    $order = table_order($columns);
    $by = table_order_sql($order,$columns,$sorts[$sort].', map_name');
    $sorting = ['sort'=>$sort,'order'=>order_param($order)];
    $kind = get_str('kind', 8);
    if (!in_array($kind, ['normal', 'nade', 'coop'], true)) {
        $kind = '';
    }
    $tier = get_int('tier');
    if ($tier < 1 || $tier > 6) $tier = 0;
    $find = get_str('q', 64);
    // RankedMaps = marked (7.5.0): only the maps that give points
    $ptsFilter = climb_ranked_marked() && climb_scores_known();
    $pts = $ptsFilter && get_str('pts', 1) === '1' ? '1' : '';
    // 7.13.0: only the maps with published teleports or launch pads (lib/tele.php)
    $teleOn = tele_server_on($sid);
    $tele = $teleOn && get_str('tele', 1) === '1' ? '1' : '';
    $where = 'server_id = ?';
    $args = [$sid];
    if ($kind !== '') {
        $where .= ' AND kind = ?';
        $args[] = $kind;
    }
    if ($tier > 0) {
        $where .= ' AND tier_used = ?';
        $args[] = $tier;
    }
    if ($pts !== '') {
        $where .= ' AND scores = 1';
    }
    if ($tele !== '') {
        $where .= ' AND ' . tele_exists_sql('cm.map_name', 'cm.server_id');
    }
    if ($find !== '') {
        $where .= ' AND map_name LIKE ?';
        $args[] = like($find);
    }
    $cm = climb_maps_sql();
    $total = $where === 'server_id = ?' ? $all : (int) val("SELECT COUNT(*) FROM $cm cm WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $join = isset($order['rating']) ? map_rating_sort_join('cm','map_name',[$sid]) : '';
    $ratingField = $join ? ', score_sum / vote_count AS rating_steps' : '';
    // the record of the column (PURE, else SAVE; the newer one; SAVE, else PURE) is the admins' choice
    $recordMode = last_record_mode();
    $save = in_array('save', modes_used($sid), true);
    $maps = rows("SELECT cm.*$ratingField, " . climb_record_at_sql('cm', $recordMode) . ' AS record_at, ' . climb_record_at_sql('cm', $recordMode, 'kind')
        . ' AS record_kind, ' . climb_last_finish_sql('cm') . " AS last_finish FROM $cm cm $join WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    $names = names_for(array_merge(array_column($maps, 'pure_wr_id'), array_column($maps, 'save_wr_id')));
    $records = map_record_runs($maps);
    $keep = ['t' => 'climb', 'kind' => $kind, 'tier' => $tier ?: '', 'pts' => $pts, 'tele' => $tele] + $sorting;
    $params = ['p' => 'maps', 'q' => $find] + $keep;
    echo '<div class="toolbar ml-toolbar">' . list_search('maps', $find, t('find_map'), $keep) . '<div class="filters">';
    foreach (['' => t('all'), 'normal' => 'normal', 'nade' => 'nade', 'coop' => 'coop'] as $k => $label) {
        echo '<a class="chip' . ($kind === $k ? ' on' : '') . '" href="' . h(url(['kind' => $k] + $params)) . '">' . h($label) . '</a>';
    }
    if ($ptsFilter) {
        echo '<a class="chip' . ($pts !== '' ? ' on' : '') . '" href="' . h(url(['pts' => $pts !== '' ? '' : '1'] + $params)) . '" aria-pressed="' . ($pts !== '' ? 'true' : 'false')
            . '" title="' . h(t('pts_filter_hint')) . '">' . site_icon('star') . ' ' . h(t('pts_filter')) . '</a>';
    }
    if ($teleOn) echo tele_filter_chip(['tele' => $tele !== '' ? '' : '1'] + $params, $tele !== '');
    echo '</div>' . maps_tier_form($tier, $params) . '<div class="filters" role="group" aria-label="' . h(t('ml_order')) . '">';
    // on a phone the headings that order the table are not there; a chosen heading would win over these words
    foreach (['record' => 'maps_last_record', 'easy' => 'order_easy', 'runs' => 'order_played'] as $k => $label) {
        echo '<a class="chip' . (!$order && $sort === $k ? ' on' : '') . '" href="' . h(url(['sort' => $k, 'order' => ''] + $params)) . '">' . h(t($label)) . '</a>';
    }
    echo '</div>' . ($total !== $all ? '<span class="count">' . h(t('shown_of', $total, $all)) . '</span>' : '') . '</div>';
    if (!$maps) {
        echo '<section class="card"><p class="dim">' . h(t($find !== '' || $kind !== '' || $tier > 0 || $pts !== '' || $tele !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        return;
    }
    $teles = $teleOn ? tele_published_for($sid, array_column($maps, 'map_name')) : [];
    echo '<p class="dim small">* '.h(t('auto_tier')).'</p>';
    $scores=$rated ? map_list_scores($maps,'map_name',[$sid]) : [];
    $mine=$rated ? rating_map_votes($sid,array_column($maps,'map_name')) : [];
    $favs=community_heart_mode()==='toggle' ? community_fav_marks($sid,array_column($maps,'map_name')) : [];
    $head = static fn($key,$label,$cls='') => order_header($key,$label,$order,$params,$cls);
    echo '<section class="card flush"><div class="scroll"><table class="list maps stack-sm"><thead><tr><th class="thumbcell"></th>' . $head('name', t('map'))
        . ($rated ? $head('rating',t('stars_map')) : '')
        . $head('kind',t('kind')) . $head('tier', t('difficulty')) . $head('wr', t('record') . ' PURE', 'r')
        . ($save ? $head('save', t('record') . ' SAVE','r') : '') . maps_record_head($head('record', t('maps_last_record'), 'r wrap'), $recordMode)
        . maps_last_finish_head($head('last', t('maps_last_finish'), 'r wrap')) . $head('finishers', t('finishers'), 'r') . $head('runs', t('runs'), 'r') . $head('first',
        t('first_finish'), 'r wrap') . '</tr></thead><tbody>';
    foreach ($maps as $m) {
        $tier = (int) $m['tier_used'];
        echo '<tr><td class="thumbcell">' . map_thumb_preview($m['map_name'], 'sm', $sid)
            . '</td><td class="mapname-cell cell-main">' . map_link($m['map_name']) . climb_points_badge($m['scores'] ?? null, true)
            . tele_badge($teles[mb_strtolower($m['map_name'], 'UTF-8')] ?? null)
            . '<span class="cell-acts">' . community_list_heart($sid,$m['map_name'],$favs) . list_add_button($sid,$m['map_name']) . '</span></td>'
            . ($rated ? '<td class="map-score">'.map_list_stars($scores,$m['map_name'],[$sid],$mine).'</td>' : '')
            . '<td>' . h($m['kind']) . '</td><td><span class="tier t' . $tier . '">'
            . h(tier_name($tier)) . '</span>' . ((int) $m['tier'] === 0 && $tier > 0 ? ' <span class="dim" title="' . h(t('auto_tier'))
            . '">*</span>' : '') . '</td><td class="r">' . wr_cell((int) $m['pure_wr_ticks'], (int) $m['pure_wr_id'], $names,$records[mb_strtolower($m['map_name'])]['pure'] ?? 0)
            . '</td>' . ($save ? '<td class="r">' . wr_cell((int) $m['save_wr_ticks'], (int) $m['save_wr_id'], $names,$records[mb_strtolower($m['map_name'])]['save'] ?? 0) . '</td>' : '')
            . '<td class="r map-record-at">' . maps_record_cell($m['record_at'], $m['record_kind']) . '</td>'
            . '<td class="r map-last-finish">' . ($m['last_finish'] === null ? '<span class="dim">-</span>' : maps_date_text($m['last_finish'])) . '</td><td class="r">'
            . (int) $m['pure_finishers'] . ((int) $m['save_finishers'] > 0 ? ' <span class="dim">+' . (int) $m['save_finishers']
            . '</span>' : '') . '</td><td class="r">' . fmt_num($m['runs']) . '</td><td class="r dim">' . h(fmt_date($m['first_date'],
            false)) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params) . '</section>';
}

// the difficulty of the list of climb maps: a list that sends itself (a button without JavaScript)
function maps_tier_form(int $tier, array $params): string
{
    $out = '<form class="ml-sort-more" method="get" action="' . h(base_path() . 'index.php') . '">';
    if (all_servers_view() || count(cfg('servers', [])) > 1) $out .= '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">';
    foreach ($params as $k => $v) {
        if ($k !== 'tier' && (string) $v !== '') $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $v) . '">';
    }
    $out .= '<select name="tier" data-autosubmit data-apply="' . h(t('ml_apply')) . '" aria-label="' . h(t('difficulty')) . '"><option value="">' . h(t('any_tier')) . '</option>';
    for ($i = 1; $i <= 6; $i++) $out .= '<option value="' . $i . '"' . ($i === $tier ? ' selected' : '') . '>' . h(tier_name($i)) . '</option>';
    return $out . '</select><noscript><button type="submit" class="btn small">' . h(t('ml_apply')) . '</button></noscript></form>';
}

// every map with something on it (all_maps_sql): matches, kills, caps, the time, the last match; sorting, a search, pages
function maps_all_list(int $all): void
{
    $sid = server_id();
    if (!has_table('zs_maps')) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
        return;
    }
    $sorts = ['name' => ['name ASC', 'name'], 'plays' => ['plays DESC', 'plays'], 'kills' => ['kills DESC', 'kills'],
        'caps' => ['caps DESC', 'caps'], 'time' => ['playtime_sec DESC', 'map_time'], 'last' => ['last_played DESC', 'last_played']];
    $columns = ['name'=>'name','plays'=>'plays','kills'=>'kills','caps'=>'caps','time'=>'playtime_sec','last'=>'last_played'];
    // a climb server counts neither matches nor kills
    $fights = server_mode() !== 'climb';
    if (!$fights) unset($sorts['plays'], $sorts['kills'], $columns['plays'], $columns['kills']);
    $sort = get_str('sort', 8);
    if (!isset($sorts[$sort])) {
        $sort = $fights ? 'plays' : 'time';
    }
    $rated = has_table('zs_web_ratings');
    if ($rated) $columns['rating']='(rating_steps IS NULL), rating_steps';
    $order = table_order($columns);
    $by = table_order_sql($order,$columns,$sorts[$sort][0].', name');
    $sorting = ['sort'=>$sort,'order'=>order_param($order)];
    $find = get_str('q', 64);
    $where = 'server_id = ?';
    $args = [$sid];
    if ($find !== '') {
        $where .= ' AND name LIKE ?';
        $args[] = like($find);
    }
    $am = all_maps_sql();
    $total = $where === 'server_id = ?' ? $all : (int) val("SELECT COUNT(*) FROM $am am WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $join = isset($order['rating']) ? map_rating_sort_join('am','name',[$sid]) : '';
    $ratingField = $join ? ', score_sum / vote_count AS rating_steps' : '';
    $maps = rows("SELECT name, plays, kills, caps, playtime_sec, last_played$ratingField FROM $am am $join WHERE $where ORDER BY $by LIMIT ?, ?", array_merge($args, [$off, $per]));
    echo '<div class="toolbar">' . list_search('maps', $find, t('find_map'), ['t' => 'all'] + $sorting)
        . ($total !== $all ? '<span class="count">' . h(t('shown_of', $total, $all)) . '</span>' : '') . '</div>';
    if (!$maps) {
        echo '<section class="card"><p class="dim">' . h(t($find !== '' ? 'search_none' : 'none_yet')) . '</p></section>';
        return;
    }
    $params = ['p' => 'maps', 't' => 'all', 'q' => $find] + $sorting;
    $scores=$rated ? map_list_scores($maps,'name',[$sid]) : [];
    $mine=$rated ? rating_map_votes($sid,array_column($maps,'name')) : [];
    $favs=community_heart_mode()==='toggle' ? community_fav_marks($sid,array_column($maps,'name')) : [];
    echo '<section class="card flush"><div class="scroll"><table class="list maps"><thead><tr><th class="thumbcell"></th>';
    foreach ($sorts as $key => [, $label]) {
        $title = $key === 'name' ? 'map' : (in_array($key,['kills','caps'],true) ? 'st_'.$key : $label);
        echo order_header($key,t($title),$order,$params,$key === 'name' ? '' : 'r');
        if ($key==='name' && $rated) echo order_header('rating',t('stars_map'),$order,$params);
    }
    echo '</tr></thead><tbody>';
    foreach ($maps as $m) {
        echo '<tr><td class="thumbcell">' . map_thumb_preview($m['name'], 'sm', $sid) . '</td><td class="mapname-cell">'.map_link($m['name'])
            . '<span class="cell-acts">'.community_list_heart($sid,$m['name'],$favs).list_add_button($sid,$m['name']).'</span></td>'
            . ($rated ? '<td class="map-score">'.map_list_stars($scores,$m['name'],[$sid],$mine).'</td>' : '')
            . ($fights ? '<td class="r">' . fmt_num($m['plays']) . '</td><td class="r">' . fmt_num($m['kills']) . '</td>' : '')
            . '<td class="r">' . fmt_num($m['caps']) . '</td><td class="r">' . h(fmt_hours($m['playtime_sec'])) . '</td><td class="r dim">'
            . h(fmt_date($m['last_played'], false)) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params + ['sort' => $sort]) . '</section>';
}

// the cards of maps the server ran (zs_maps)
function map_cards_all(array $maps): string
{
    $out = '<div class="mapcards">';
    foreach ($maps as $m) {
        $thumb = map_thumb_preview($m['name'], 'md');
        $out .= '<article class="mapcard">' . ($thumb ?: '<span class="thumb md none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('maps') . '</span>') . '<span class="mc-body"><span class="mc-name">' . map_link($m['name']) . '</span><span class="mc-wr">'
            . h(t('plays')) . ': ' . fmt_num($m['plays']) . ' &middot; ' . h(t('st_kills')) . ': ' . fmt_num($m['kills']) . '</span><span class="mc-n dim">'
            . h(fmt_hours($m['playtime_sec'])) . ' &middot; ' . h(fmt_date($m['last_played'], false)) . '</span></span></article>';
    }
    return $out . '</div>';
}

// Use the selected map directly; the catalogue's UNION also enumerates other maps.
function general_map_row(int $sid, string $map): ?array
{
    $general = null;
    if (has_table('zs_maps')) {
        $data = has_column('zs_maps', 'data') ? ', data' : '';
        $general = row("SELECT name, plays, kills, caps, playtime_sec, last_played $data FROM zs_maps WHERE server_id = ? AND name = ? "
            . map_row_order(), [$sid, $map]);
        if ($general && max((int) $general['plays'], (int) $general['kills'], (int) $general['caps'], (int) $general['playtime_sec']) > 0) {
            return $general;
        }
    }
    if (!climb_ready()) return null;
    $fallback = row('SELECT c.map_name AS name, 0 AS plays, 0 AS kills, c.finishes AS caps, c.seconds AS playtime_sec, '
        . '(SELECT MAX(r.run_date) FROM zs_climb_runs r WHERE r.server_id = c.server_id AND r.map_name = c.map_name) AS last_played '
        . 'FROM zs_climb_maps c WHERE c.server_id = ? AND c.map_name = ? AND (c.runs > 0 OR c.finishes > 0 OR c.seconds > 0)', [$sid, $map]);
    if ($fallback) $fallback['data'] = $general['data'] ?? null;
    return $fallback;
}

// $runViewer: the viewer plays the record's run; "Enlarge" makes that viewer full screen (the map's own
// preview would show the bare map)
function map_overview(string $map, string $heading, array $tiles, string $viewer, string $viewerTitle, string $links = '', array $curve = [],
    bool $runViewer = false, string $wideTile = ''): void
{
    // the heart and the "+" of the lists right of the name; the downloads, the rotation and the requests on the right
    $heart = community_list_heart(server_id(), $map, null, 'map-title-fav', false) . list_add_button(server_id(), $map, 'map-title-list', true);
    // the public lists that keep the map, a link to them in the directory
    $onLists = lists_with_map(server_id(), $map);
    if ($onLists > 0) $links .= '<a class="chip" href="' . h(url(['p'=>'lists', 'map'=>$map])) . '">' . site_icon('lists') . ' ' . h(t('ml_on_lists', fmt_num($onLists))) . '</a>';
    echo '<header class="map-title"><div class="map-name"><h1>' . $heading . '</h1>' . $heart . '</div>'
        . '<div class="chips" data-head-tools>' . $links . '</div></header>' . play_map_html(server_id(), $map)
        . '<div class="map-overview' . ($viewer === '' ? ' facts-only' : '') . '">';
    if ($viewer !== '') {
        $thumbnail = map_thumb_preview($map, 'lg');
        $enlarge = $runViewer
            ? '<button type="button" class="map-preview-link enlarge-replay" data-enlarge-replay aria-label="'.h(t('rp_enlarge_run').' · '.$map).'">'
                .site_icon('review').' '.h(t('rp_enlarge_run')).'</button>'
            : map_preview_link($map,server_id(),site_icon('review').' '.h(rot_label('Enlarge map','Powiększ mapę')),null,false,false);
        // the record's replay has the music of the runs' pages too (app.js finds it in this card)
        echo '<section class="card map-media"><div class="map-media-heading"><h2>' . h($viewerTitle) . '</h2>'.$enlarge.'</div><div class="map-stage">' . $viewer
            . '<noscript><div class="map-fallback">' . ($thumbnail !== '' ? $thumbnail : h(t('map_requires_js'))) . '</div></noscript></div>'
            . ($runViewer ? music_picker() : '') . '</section>';
    }
    $rating=rating_widget('map',$map,['p'=>'map','map'=>$map]);
    $tile=rating_tile($rating,'stars_map').community_fav_tile(server_id(),$map);
    echo '<div class="map-facts">' . stat_tiles($tiles, $tile . $wideTile);
    if (count($curve) === 10 && array_filter($curve, 'is_numeric')) {
        $labels = [];
        for ($i = 0; $i < 10; $i++) $labels[] = ($i * 10) . '%';
        echo '<figure class="card map-activity"><figcaption>' . h(t('players_by_time')) . '</figcaption>'
            . activity_chart($curve, $labels, t('players_by_time'), 2) . '</figure>';
    }
    echo '</div></div>';
}

// the end of a map's page: the map's folded report (lib/map_reports.php), then the page's foot
function map_page_foot(string $map): void
{
    // 7.6.0: the comments of the map, under every kind of its page (lib/comments.php)
    if (talk_ready()) echo comments_section(comments_place_map(server_id(), $map));
    map_report_form($map);
    page_foot();
}

function map_general_page(array $g): void
{
    $sid = server_id();
    $map = (string) $g['name'];
    $j = json_decode((string) ($g['data'] ?? ''), true);
    if (!is_array($j)) $j = [];
    page_head($map, 'maps');
    $tiles = [t('plays') => fmt_num($g['plays']), t('st_kills') => fmt_num($g['kills']), t('st_caps') => fmt_num($g['caps']),
        t('map_time') => fmt_hours($g['playtime_sec']), t('last_played') => fmt_date($g['last_played'], false)];
    if ($j) {
        $tiles[t('avg_match')] = fmt_clock((int) ($j['avg_match_sec'] ?? 0));
        $tiles[t('avg_players')] = number_format((float) ($j['avg_players'] ?? 0), 1);
        if (!empty($j['first_played'])) {
            $tiles[t('first_played')] = stat_fmt('first_seen', $j['first_played']);
        }
    }
    $tiles += upload_credit_tile($sid, $map);
    $viewer = asset_find('pms', $map . '.pms') !== null ? replay_box($map, []) : '';
    $curve = $j['players_by_time'] ?? [];
    echo map_reset_note($sid, $map);
    // the teleport editor on every map of a climb server, also one nobody climbed yet (lib/tele.php tele_map_name)
    map_overview($map, h($map), $tiles, $viewer, t('the_map'), map_download_link($sid,$map) . rotation_shortcut($sid,$map) . map_reset_action($sid,$map)
        . ($viewer !== '' ? tele_map_button($sid, $map) : ''),
        is_array($curve) ? $curve : []);
    if ($j) {
        map_details($map, $j);
    } else {
        echo '<div class="note info">' . h(t('stats_nojson_map')) . '</div>';
    }
    echo '<section class="card" id="map-players"><h2>' . site_icon('players') . h(t('map_players')) . '</h2>';
    if (!has_table('zs_player_map_stats')) {
        echo '<p class="dim">' . public_note('map_no_players', 'map_players_admin') . '</p></section>';
        map_page_foot($map);
        return;
    }
    $sorts = ['points' => ['points DESC', 'st_points'], 'matches' => ['matches DESC', 'plays'], 'wins' => ['wins DESC', 'st_wins'],
        'kills' => ['kills DESC', 'st_kills'], 'deaths' => ['deaths DESC', 'st_deaths'],
        'kd' => ['(kills + deaths) >= 20 DESC, kills / GREATEST(deaths, 1) DESC', 'st_kd'], 'caps' => ['caps DESC', 'st_caps'],
        'time' => ['playtime_sec DESC', 'st_playtime_sec'], 'last' => ['last_played DESC', 'last_seen']];
    $sort = get_str('sort', 8);
    if (!isset($sorts[$sort])) {
        $sort = 'points';
    }
    $find = get_str('q', 40);
    $where = 'pm.server_id = ? AND pm.map_name = ?';
    $args = [$sid, $map];
    if ($find !== '') {
        // Match only participants on this server. A common name may belong to more than 2,000 accounts.
        $matches = [];
        if (has_table('zs_players')) {
            $matches[] = 'pm.account_id IN (SELECT profile_id FROM zs_players WHERE server_id = ? AND name LIKE ?)';
            array_push($args, $sid, like($find));
        }
        if (has_table('zs_climb_runs')) {
            $matches[] = 'pm.account_id IN (SELECT account_id FROM zs_climb_runs WHERE server_id = ? AND player_name LIKE ?)';
            array_push($args, $sid, like($find));
        }
        $where .= $matches ? ' AND (' . implode(' OR ', $matches) . ')' : ' AND 0=1';
    }
    $total = (int) val("SELECT COUNT(*) FROM zs_player_map_stats pm WHERE $where", $args);
    if ($total === 0 && $find === '') {
        echo '<p class="dim">' . public_note('map_no_players', 'map_players_admin') . '</p></section>';
        map_page_foot($map);
        return;
    }
    $columns=['points'=>'points','matches'=>'matches','wins'=>'wins','kills'=>'kills','deaths'=>'deaths',
        'kd'=>'((kills + deaths) >= 20) DESC, kills / GREATEST(deaths,1)','caps'=>'caps','time'=>'playtime_sec','last'=>'last_played'];
    if (has_table('zs_players')) $columns['player']="COALESCE((SELECT p.name FROM zs_players p WHERE p.server_id=pm.server_id AND p.profile_id=pm.account_id),CONCAT('#',pm.account_id))";
    $order=table_order($columns);
    $keep=['map'=>$map,'sort'=>$sort,'order'=>order_param($order),
        'duelorder'=>get_str('duelorder',64),'duelpage'=>get_int('duelpage',1)];
    $by=table_order_sql($order,$columns,$sorts[$sort][0].', account_id');
    echo '<p class="dim small">' . public_note('map_players_hint', 'map_players_admin') . '</p>' . list_search('map', $find, t('find_player'), $keep, 'map-players');
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1));
    $list = $total === 0 ? [] : rows("SELECT account_id, points, matches, wins, kills, deaths, caps, playtime_sec, last_played FROM zs_player_map_stats pm WHERE $where ORDER BY $by LIMIT ?, ?",
        array_merge($args, [$off, $per]));
    if (!$list) {
        echo '<p class="dim">' . h(t('search_none')) . '</p></section>';
        map_page_foot($map);
        return;
    }
    $names = names_for(array_column($list, 'account_id'));
    $params = ['p'=>'map','q'=>$find]+$keep;
    $first = array_key_first($order) ?? $sort;
    $places = list_has_places($find, $first, $order[$first] ?? 'desc', ['player', 'last']);
    echo '<div class="scroll"><table class="list"><thead><tr><th>#</th>'
        .(isset($columns['player']) ? order_header('player',t('player'),$order,$params,'','map-players') : '<th>'.h(t('player')).'</th>');
    foreach ($sorts as $key => [, $label]) {
        echo order_header($key,t($label),$order,$params,'r','map-players');
    }
    echo '</tr></thead><tbody>';
    foreach ($list as $i => $r) {
        $id = (int) $r['account_id'];
        $k1 = (int) $r['kills'];
        $d1 = (int) $r['deaths'];
        echo '<tr>' . place_cell($places ? $off + $i + 1 : 0) . '<td>' . player_link($id, $names[$id] ?? null) . '</td><td class="r mono'
            . ($first === 'points' ? ' sorted' : '') . '">' . fmt_num($r['points']) . '</td><td class="r">' . fmt_num($r['matches']) . '</td><td class="r">'
            . fmt_num($r['wins']) . '</td><td class="r">' . fmt_num($k1) . '</td><td class="r">' . fmt_num($d1) . '</td><td class="r">'
            . ($k1 + $d1 > 0 ? number_format($k1 / max($d1, 1), 2) : '-') . '</td><td class="r">' . fmt_num($r['caps']) . '</td><td class="r">'
            . h(fmt_hours($r['playtime_sec'])) . '</td><td class="r dim">' . h(fmt_date($r['last_played'], false)) . '</td></tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params + ['sort' => $sort], 'map-players') . '</section>';
    map_page_foot($map);
}

// ---------------- a map without numbers ----------------

// A map the statistics have no numbers of: its name, its file in the server's folders (null when only the
// rotation has it), whether the rotation has it and, for a map without a file here, the rotation's row. Null when the
// server does not know it, or when only the folder has it and the visitor may not see the tab "All maps".
function map_file_source(int $sid, string $map, bool $known): ?array
{
    if ($map === '' || mb_strlen($map) > 120) return null;
    $file = asset_name_ok($map . '.pms') ? asset_find('pms', $map . '.pms', $sid) : null;
    $listed = rotation_map_name($sid, $map);
    if (!$known && $listed === null && ($file === null || !allmaps_visible($sid))) return null;
    $row = null;
    if ($listed !== null && $file === null) {
        foreach (rotation_catalog($sid)['rows'] as $r) {
            if (is_array($r) && ($r['name'] ?? null) === $listed) {
                $row = $r;
                break;
            }
        }
    }
    $name = $known ? $map : ($listed ?? pathinfo((string) $file, PATHINFO_FILENAME));
    return ['name' => $name, 'file' => $file, 'listed' => $listed !== null, 'row' => $row];
}

// The page of a map without numbers: its rating, its heart, the facts of its file, its picture, the download,
// the rotation's button or the request, the technical details.
function map_file_page(int $sid, array $src): void
{
    $map = (string) $src['name'];
    $file = $src['file'];
    $row = $src['row'];
    // the files of a large collection are no pages for a search engine
    if (!$src['listed']) header('X-Robots-Tag: noindex, follow');
    page_head($map, 'maps');
    $d = null;
    $has = null;
    if ($file !== null) {
        $d = pms_file_details($file);
        $has = pms_has_installed($sid);
    } elseif ($row !== null) {
        $bytes = pms_rotation_bytes($sid, $row);
        try {
            $d = $bytes !== null ? pms_details($bytes) : null;
        } catch (RuntimeException $e) {
            $d = null;
        }
        $has = pms_has_members((array) ($row['members'] ?? []));
    }
    $tiles = [];
    $size = $file !== null ? (int) @filesize($file) : (int) ($row['bytes'] ?? 0);
    if ($size > 0) $tiles[t('tech_size')] = allmaps_size_text($size);
    if ($file !== null) $tiles[t('tech_saved')] = date('Y-m-d', (int) @filemtime($file));
    if ($d !== null) {
        $tiles[t('tech_dimensions')] = fmt_num($d['width']) . ' × ' . fmt_num($d['height']);
        $tiles[t('tech_polygons')] = fmt_num($d['polygons']);
        $tiles[t('tech_scenery_used')] = fmt_num(count(array_filter($d['sceneries'], static fn(array $s): bool => $s['uses'] > 0)));
        $tiles[t('tech_spawns')] = fmt_num(array_sum($d['spawns']));
    }
    $tiles += upload_credit_tile($sid, $map);
    $links = map_download_link($sid, $map) . map_rotation_action($sid, $map);
    $viewer = '';
    if ($file !== null) {
        $viewer = replay_box($map, []);
    } else {
        // only the rotation has the file: its picture in the preview, which reads the rotation's archive
        $links = map_preview_link($map, $sid, site_icon('review') . ' ' . h(rot_label('Enlarge map', 'Powiększ mapę')), null, true, false) . $links;
    }
    map_overview($map, h($map), $tiles, $viewer, t('the_map'), $links . ($viewer !== '' ? tele_map_button($sid, $map) : ''));
    echo '<p class="dim map-file-note">' . site_icon('chart') . ' ' . h(t('map_no_stats')) . '</p>';
    if ($d !== null) {
        echo map_tech_details($d, $has, ['name' => $file !== null ? basename($file) : $map . '.pms', 'date' => $file !== null ? (int) @filemtime($file) : 0]);
    }
    map_page_foot($map);
}

// ---------------- the whole record of a map and of the server (zs_maps.data, zs_server.data: FullJson 5.8) ----------------

// seconds as m:ss (h:mm:ss from an hour)
function fmt_clock(int $s): string
{
    if ($s <= 0) {
        return '-';
    }
    return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

// Each observation keeps its own value, including a measured zero. NULL means no sample.
function activity_chart(array $values, array $labels, string $title, int $decimals): string
{
    $values = array_values($values);
    if (!$values) return '';
    $peak = max(1, max(array_map('floatval', $values)));
    $step = (int) ceil(count($values) / 6);
    $out = '<ol class="activity-bars" aria-label="' . h($title) . '">';
    foreach ($values as $i => $value) {
        $label = (string) ($labels[$i] ?? $i);
        $measured = is_numeric($value);
        $shown = $measured ? rtrim(rtrim(fmt_num($value, $decimals), '0'), '.') : '—';
        $interval = substr($label, -1) === '%' ? (int) $label . '–' . ((int) $label + 10) . '%' : $label;
        $detail = $interval . ' · ' . ($measured ? $shown : t('no_sample'));
        $height = $measured ? round(100 * max(0, (float) $value) / $peak, 2) : 0;
        $out .= '<li title="' . h($detail) . '"><span class="sr-only">' . h($detail) . '</span>'
            . (count($values) <= 10 ? '<span class="activity-value" aria-hidden="true">' . h($shown) . '</span>' : '')
            . '<span class="activity-plot"><svg viewBox="0 0 10 100" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="' . (100 - $height)
            . '" width="10" height="' . $height . '"></rect></svg></span><span class="activity-axis" aria-hidden="true">'
            . ($i % $step === 0 ? h($label) : '') . '</span></li>';
    }
    return $out . '</ol>';
}

// a dl of figures that are not zero (always: $keep)
function kv_list(array $rows): string
{
    $out = '';
    foreach ($rows as [$label, $value]) {
        if ($value === null || $value === '' || $value === '-') {
            continue;
        }
        $out .= '<dt>' . $label . '</dt><dd>' . h((string) $value) . '</dd>';
    }
    return $out;
}

// the whole record of a map: the matches and the teams, the flags, the players coming and going, the hits,
// the weapons on the map and their duels, the heat of its kills and deaths
function map_details(string $map, array $j): void
{
    $n = function (string $k) use ($j): int {
        return (int) ($j[$k] ?? 0);
    };
    $nz = function ($v) {
        return (float) $v != 0.0 ? $v : null;
    };
    echo '<div class="map-stat-grid">';
    // the matches and the teams
    $rows = [];
    foreach (['alpha', 'bravo', 'charlie', 'delta'] as $team) {
        $w = $n($team . '_wins');
        if ($w > 0 || $team === 'alpha' || $team === 'bravo') {
            $rows[] = ['<span class="teamdot ' . $team . '"></span>' . h(t('wins_of', t('team_' . $team))), fmt_num($w)];
        }
    }
    $rows[] = [h(t('st_draws')), fmt_num($n('draws'))];
    $rows[] = [h(t('close_matches')), $nz($n('close_matches')) !== null ? fmt_num($n('close_matches')) : null];
    $rows[] = [h(t('comebacks')), $nz($n('comebacks')) !== null ? fmt_num($n('comebacks')) : null];
    $rows[] = [h(t('aborted')), $nz($n('aborted')) !== null ? fmt_num($n('aborted')) : null];
    $rows[] = [h(t('avg_score')), (float) ($j['avg_score'] ?? 0) > 0 ? number_format((float) $j['avg_score'], 1) : null];
    foreach (is_array($j['round_wins'] ?? null) ? $j['round_wins'] : [] as $team => $w) {
        if ((int) $w > 0) {
            $rows[] = ['<span class="teamdot ' . h($team) . '"></span>' . h(t('round_wins_of', t('team_' . $team))), fmt_num($w)];
        }
    }
    $re = is_array($j['rounds_end'] ?? null) ? $j['rounds_end'] : [];
    foreach (['alpha', 'bravo', 'charlie', 'delta'] as $i => $team) {
        $w = $re['elimination'][$i] ?? 0;
        if ((int) $w > 0) {
            $rows[] = [h(t('re_elimination', t('team_' . $team))), fmt_num($w)];
        }
    }
    foreach (['last_standing', 'capture', 'no_survivor', 'map_change'] as $k) {
        if ((int) ($re[$k] ?? 0) > 0) {
            $rows[] = [h(t('re_' . $k)), fmt_num($re[$k])];
        }
    }
    $kbt = is_array($j['kills_by_team'] ?? null) ? $j['kills_by_team'] : [];
    foreach (['alpha', 'bravo', 'charlie', 'delta'] as $i => $team) {
        if ((int) ($kbt[$i] ?? 0) > 0) {
            $rows[] = ['<span class="teamdot ' . $team . '"></span>' . h(t('kills_of', t('team_' . $team))), fmt_num($kbt[$i])];
        }
    }
    echo '<section class="card"><h2>' . site_icon('teams') . h(t('map_matches')) . '</h2><dl class="kv">' . kv_list($rows) . '</dl></section>';
    // the flags
    $f = is_array($j['flags'] ?? null) ? $j['flags'] : [];
    $rows = [[h(t('st_caps')), fmt_num($f['caps'] ?? 0)], [h(t('st_grabs')), fmt_num($f['grabs'] ?? 0)],
        [h(t('st_returns')), fmt_num($f['returns'] ?? 0)], [h(t('st_flags_dropped')), fmt_num($f['drops'] ?? 0)],
        [h(t('st_flags_thrown')), fmt_num($f['thrown'] ?? 0)],
        [h(t('st_fastest_cap_sec')), (float) ($j['fastest_cap_sec'] ?? 0) > 0 ? number_format((float) $j['fastest_cap_sec'], 2) . ' s'
            . (($j['fastest_cap_by'] ?? '') !== '' ? ' (' . $j['fastest_cap_by'] . ')' : '') : null],
        [h(t('avg_cap')), (float) ($j['avg_cap_sec'] ?? 0) > 0 ? number_format((float) $j['avg_cap_sec'], 1) . ' s' : null]];
    echo '<section class="card"><h2>' . site_icon('finish') . h(t('map_flags')) . '</h2><dl class="kv">' . kv_list($rows) . '</dl>'
        . ((float) ($j['fastest_cap_sec'] ?? 0) > 0 ? '<p class="small dim">' . h(t('fastest_cap_note')) . '</p>' : '') . '</section>';
    // the players coming and going, and how many were on the map along a match
    $rows = [[h(t('avg_players')), number_format((float) ($j['avg_players'] ?? 0), 1)], [h(t('joins')), fmt_num($n('joins'))],
        [h(t('leaves')), fmt_num($n('leaves'))], [h(t('kicks')), fmt_num($n('kicks'))], [h(t('joins_spectator')), fmt_num($n('joins_spectator'))],
        [h(t('stayed')), isset($j['stayed_pct']) && $j['stayed_pct'] !== null ? number_format((float) $j['stayed_pct'], 1) . '%' : null],
        [h(t('loads')), fmt_num($n('loads'))], [h(t('votes_map')), fmt_num($n('votes_started')) . ' / ' . fmt_num($n('votes_won')) . ' / '
            . fmt_num($n('voted_in'))]];
    echo '<section class="card"><h2>' . site_icon('players') . h(t('map_traffic')) . '</h2><dl class="kv">' . kv_list($rows) . '</dl></section>';
    // the hits
    $rows = [[h(t('st_selfkills')), fmt_num($n('selfkills'))],
        [h(t('st_longest_hit_m')), (float) ($j['longest_hit_m'] ?? 0) > 0 ? number_format((float) $j['longest_hit_m'], 1) . ' m' : null],
        [h(t('st_avg_hit_dist_m')), (float) ($j['avg_hit_dist_m'] ?? 0) > 0 ? number_format((float) $j['avg_hit_dist_m'], 1) . ' m' : null],
        [h(t('avg_hit_flight')), (float) ($j['avg_hit_flight_sec'] ?? 0) > 0 ? number_format((float) $j['avg_hit_flight_sec'], 2) . ' s' : null],
        [h(t('avg_kill_flight')), (float) ($j['avg_kill_flight_sec'] ?? 0) > 0 ? number_format((float) $j['avg_kill_flight_sec'], 2) . ' s' : null],
        [h(t('heal_regen')), $n('heal_regen_hp') > 0 ? fmt_num($n('heal_regen_hp')) . ' HP' : null]];
    echo '<section class="card"><h2>' . site_icon('target') . h(t('map_hits')) . '</h2><dl class="kv">' . kv_list($rows) . '</dl></section>';
    echo '</div>';

    // the weapons on the map, most kills first; the duels of the weapons
    $weapons = is_array($j['weapons'] ?? null) ? array_filter($j['weapons'], 'is_array') : [];
    $duels = is_array($j['matchups'] ?? null) ? array_filter($j['matchups'], 'is_array') : [];
    if ($weapons || $duels) {
        echo '<div class="grid2">';
        if ($weapons) {
            usort($weapons, function ($a, $b) {
                return ((int) ($b['kills'] ?? 0) <=> (int) ($a['kills'] ?? 0)) ?: ((int) ($b['picks'] ?? 0) <=> (int) ($a['picks'] ?? 0));
            });
            $max = max(1, (int) ($weapons[0]['kills'] ?? 0));
            // the picks by team only when the record counts them (older ones do not)
            $teams = array_sum(array_map(function ($w) {
                return (int) ($w['picks_alpha'] ?? 0) + (int) ($w['picks_bravo'] ?? 0);
            }, $weapons)) > 0;
            echo '<section class="card flush"><h2 class="pad">' . site_icon('weapons') . h(t('map_weapons')) . '</h2><div class="scroll"><table class="list sortable wide"><thead><tr><th>'
                . h(t('weapon')) . '</th><th class="r">' . h(t('st_kills')) . '</th><th></th><th class="r">' . h(t('picks')) . '</th>'
                . ($teams ? '<th class="r">' . h(t('picks_alpha')) . '</th><th class="r">' . h(t('picks_bravo')) . '</th>' : '') . '</tr></thead><tbody>';
            foreach ($weapons as $w) {
                $k = (int) ($w['kills'] ?? 0);
                echo '<tr><td class="nowrap">' . h(WEAPON_NAMES[$w['key'] ?? ''] ?? (string) ($w['name'] ?? '')) . '</td><td class="r" data-v="' . $k . '">'
                    . fmt_num($k) . '</td><td class="barcell">' . bar_svg($k, $max) . '</td><td class="r">' . fmt_num($w['picks'] ?? 0) . '</td>'
                    . ($teams ? '<td class="r">' . fmt_num($w['picks_alpha'] ?? 0) . '</td><td class="r">' . fmt_num($w['picks_bravo'] ?? 0) . '</td>' : '')
                    . '</tr>';
            }
            echo '</tbody></table></div></section>';
        }
        if ($duels) {
            $columns=['killer'=>'killer','victim'=>'victim','kills'=>'kills'];
            $order=table_order($columns,'duelorder');
            $params=['p'=>'map','map'=>$map,'q'=>get_str('q',40),'order'=>get_str('order',320),'sort'=>get_str('sort',8),
                'page'=>get_int('page',1),'duelorder'=>order_param($order)];
            $matchups=[];
            foreach ($duels as $duel) {
                $killer=(string)($duel[0] ?? '');
                $victim=(string)($duel[1] ?? '');
                $matchups[]=['killer'=>WEAPON_NAMES[$killer] ?? $killer,'victim'=>WEAPON_NAMES[$victim] ?? $victim,'kills'=>(int)($duel[2] ?? 0)];
            }
            $matchups=ordered_records($matchups,$order+['kills'=>'desc','killer'=>'asc','victim'=>'asc'],$columns);
            [$off,$pages,$page,$per]=paging(count($matchups),get_int('duelpage',1),15);
            echo '<section class="card flush" id="map-duels"><h2 class="pad">' . site_icon('teams') . h(t('map_duels')) . '</h2><div class="scroll"><table class="list"><thead><tr>';
            foreach (['killer'=>'duel_killer','victim'=>'duel_victim','kills'=>'st_kills'] as $key=>$label)
                echo order_header($key,t($label),$order,$params,$key==='kills'?'r':'','map-duels','duelorder');
            echo '</tr></thead><tbody>';
            foreach (array_slice($matchups,$off,$per) as $duel) {
                echo '<tr><td>'.h($duel['killer']).'</td><td>'.h($duel['victim']).'</td><td class="r">'.fmt_num($duel['kills']).'</td></tr>';
            }
            echo '</tbody></table></div>'.pager($page,$pages,$params,'map-duels','duelpage').'</section>';
        }
        echo '</div>';
    }
    // where the kills and the deaths were
    $cells = is_array($j['heat']['cells'] ?? null) ? $j['heat']['cells'] : [];
    if ($cells) {
        $uk = heat_url($map, $cells, 'kills');
        $ud = heat_url($map, $cells, 'deaths');
        if ($uk !== '') {
            echo '<section class="card"><h2>' . site_icon('maps') . h(t('heat_title')) . '</h2><p class="dim small">' . h(t('heat_hint')) . '</p><div class="heatpair">';
            foreach (['heat_kills'=>$uk,'heat_deaths'=>$ud] as $key=>$href) {
                $label = t($key);
                $image = '<img class="thumb lg" src="'.h($href).'" width="640" height="480" alt="" loading="lazy">';
                echo '<figure>'.map_preview_anchor($map.' · '.$label,$href,$image,true).'<figcaption>'.h($label).'</figcaption></figure>';
            }
            echo '</div>' . heat_table($cells) . '</section>';
        }
    }
    // 7.15.0 (IDEA-09, IDEA-10): how far and where the fights of this map ended (the fight log)
    try {
        $sum = fl_on(server_id()) ? fl_map_sum(server_id(), $map) : null;
        if ($sum !== null) echo fl_map_sum_card($sum);
    } catch (Throwable $e) {
        error_log('ZitroStats website: fight sum: ' . $e->getMessage());
    }
}

// 7.15.0 (IDEA-21): under the heat pictures: the scale (one for both) and the busiest cells with their shares
function heat_table(array $cells): string
{
    $top = heat_top_cells($cells);
    if (!$top) return '';
    $kills = $deaths = 0;
    $max = 1;
    foreach ($cells as $c) {
        if (!is_array($c) || count($c) < 4) continue;
        $kills += (int) $c[2];
        $deaths += (int) $c[3];
        $max = max($max, (int) $c[2], (int) $c[3]);
    }
    $out = '<div class="heat-legend"><span>1</span><i aria-hidden="true"></i><span>' . fmt_num($max) . '</span><span class="dim small">' . h(t('heat_one_scale')) . '</span></div>'
        . '<div class="scroll"><table class="list compact heat-cells"><thead><tr><th>#</th><th>' . h(t('heat_cell')) . '</th><th class="r">' . h(t('heat_kills_col'))
        . '</th><th class="r">' . h(t('heat_deaths_col')) . '</th><th class="r">' . h(t('heat_share')) . '</th></tr></thead><tbody>';
    foreach ($top as $i => $c) {
        $out .= '<tr><td class="pos">' . ($i + 1) . '</td><td class="mono">' . h(((int) $c[0] * 64) . ', ' . ((int) $c[1] * 64)) . '</td><td class="r">' . fmt_num((int) $c[2])
            . ' <span class="dim">(' . fmt_num(100 * (int) $c[2] / max(1, $kills), 1) . '%)</span></td><td class="r">' . fmt_num((int) $c[3]) . ' <span class="dim">('
            . fmt_num(100 * (int) $c[3] / max(1, $deaths), 1) . '%)</span></td><td class="r">' . fmt_num(100 * ((int) $c[2] + (int) $c[3]) / max(1, $kills + $deaths), 1) . '%</td></tr>';
    }
    return $out . '</tbody></table></div><p class="dim small">' . h(t('heat_totals', fmt_num($kills), fmt_num($deaths))) . '</p>';
}

// the cells of a table of heat: the class of a value (h0 none ... h9 the most)
function heat_class(float $v, float $max): string
{
    if ($v <= 0 || $max <= 0) {
        return 'h0';
    }
    return 'h' . max(1, min(9, (int) ceil(9 * sqrt($v / $max))));
}

// ?p=weapons: the weapons of the server (as !topweapons), the best players with each, the duels of the weapons
function page_weapons(): void
{
    $sid = server_id();
    page_head(t('nav_weapons'), 'weapons');
    echo '<h1>' . site_icon('weapons') . h(t('nav_weapons')) . '</h1>';
    $snapshot = has_column('zs_server', 'data') ? row(
        "SELECT updated_at, JSON_EXTRACT(data, '$.weapons') weapons, JSON_EXTRACT(data, '$.matchups') matchups
         FROM zs_server WHERE server_id = ? AND JSON_VALID(data)", [$sid]) : null;
    $published = json_decode($snapshot['weapons'] ?? 'null', true);
    $weapons = is_array($published) ? array_values(array_filter($published, 'is_array')) : [];
    if (!$weapons) {
        echo '<section class="card"><h2>' . h(t(is_array($published) ? 'weapons_unused' : 'weapons_unpublished')) . '</h2>';
        if (is_array($published) && !empty($snapshot['updated_at'])) {
            echo '<p class="dim">' . h(t('live_updated')) . ' · ' . h(fmt_date($snapshot['updated_at'])) . '</p>';
        } elseif (!is_array($published) && is_admin()) {
            echo '<p class="dim">' . h(t('weapons_sync_help')) . '</p>';
        }
        echo '</section>';
        page_foot();
        return;
    }
    usort($weapons, function ($a, $b) {
        return ((int) ($b['kills'] ?? 0) <=> (int) ($a['kills'] ?? 0)) ?: ((int) ($b['shots'] ?? 0) <=> (int) ($a['shots'] ?? 0));
    });
    $cols = [['kills', 'st_kills', 'n'], ['deaths', 'st_deaths', 'n'], ['shots', 'st_shots', 'n'], ['hits', 'st_hits', 'n'],
        ['accuracy_pct', 'st_acc', 'pct'], ['headshots', 'st_headshots', 'n'], ['headshot_pct', 'st_hs', 'pct'], ['damage', 'damage', 'n'],
        ['damage_per_min', 'w_dmg_min', 'd1'], ['hits_per_kill', 'w_hits_kill', 'd2'], ['longest_kill_m', 'w_longest_kill', 'm'],
        ['avg_kill_dist_m', 'w_avg_kill', 'm'], ['avg_ttk_sec', 'st_avg_ttk_sec', 's'], ['time_sec', 'w_time', 'dur'], ['picks', 'picks', 'n'],
        ['picks_alpha', 'picks_alpha', 'n'], ['picks_bravo', 'picks_bravo', 'n'], ['vest_kills', 'w_vest', 'n']];
    $fmt = function ($v, string $f): string {
        $v = (float) $v;
        switch ($f) {
            case 'pct':
                return number_format($v, 1) . '%';
            case 'd1':
                return $v > 0 ? number_format($v, 1) : '-';
            case 'd2':
                return $v > 0 ? number_format($v, 2) : '-';
            case 'm':
                return $v > 0 ? number_format($v, 1) . ' m' : '-';
            case 's':
                return $v > 0 ? number_format($v, 2) . ' s' : '-';
            case 'dur':
                return $v > 0 ? fmt_hours($v) : '-';
            default:
                return fmt_num($v);
        }
    };
    echo '<section class="card flush"><div class="scroll"><table class="list sortable weapons wide"><thead><tr><th>' . h(t('weapon')) . '</th>';
    foreach ($cols as [, $label]) {
        echo '<th class="r">' . h(t($label)) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($weapons as $w) {
        $key = (string) ($w['key'] ?? '');
        echo '<tr><td class="nowrap">' . (isset(WEAPON_NAMES[$key]) ? '<a href="' . h(url(['p' => 'weapons', 'w' => $key])) . '#best">'
            . h(WEAPON_NAMES[$key]) . '</a>' : h((string) ($w['name'] ?? ''))) . '</td>';
        foreach ($cols as [$k, , $f]) {
            $v = $w[$k] ?? null;
            if (($k === 'accuracy_pct' && empty($w['shots'])) || ($k === 'headshot_pct' && empty($w['hits']))) $v = null;
            echo '<td class="r" data-v="' . h($v === null ? '' : (string)(float)$v) . '">' . ($v === null ? '–' : h($fmt($v, $f))) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';

    // Only rank players from the selected server.
    $keys = array_values(array_filter(array_map(function ($w) {
        return (string) ($w['key'] ?? '');
    }, $weapons), function ($k) {
        return isset(WEAPON_NAMES[$k]);
    }));
    $sel = get_str('w', 12);
    if (!in_array($sel, $keys, true)) {
        $sel = $keys[0] ?? '';
    }
    if ($sel !== '' && preg_match('/^[a-z0-9]+$/', $sel) && has_column('zs_players', 'data')) {
        $columns=['player'=>'name','kills'=>'k','deaths'=>'d','shots'=>'s','hits'=>'hi','accuracy'=>'(s IS NULL OR s=0), hi/NULLIF(s,0)',
            'headshots'=>'hs','time'=>'ts','distance'=>'lh'];
        $order=table_order($columns);
        $find=get_str('q',64);
        $params=['p'=>'weapons','w'=>$sel,'q'=>$find,'order'=>order_param($order)];
        echo '<section class="card flush" id="best"><h2 class="pad">' . site_icon('medal') . h(t('w_best', WEAPON_NAMES[$sel])) . '</h2><div class="filters pad-x">';
        foreach ($keys as $k) {
            echo '<a class="chip' . ($k === $sel ? ' on' : '') . '" href="' . h(url(['w'=>$k]+$params)) . '#best">' . h(WEAPON_NAMES[$k]) . '</a>';
        }
        echo '</div><div class="pad-x">'.list_search('weapons',$find,t('find_player'),['w'=>$sel,'order'=>order_param($order)],'best').'</div>';
        $path = '$.weapons.' . $sel;
        $where=" FROM zs_players WHERE server_id=? AND JSON_EXTRACT(data,'$path') IS NOT NULL";
        $args=[$sid];
        if ($find!=='') { $where.=' AND name LIKE ?'; $args[]=like($find); }
        $source="SELECT profile_id, name, CAST(JSON_EXTRACT(data, '$path.kills') AS SIGNED) k, CAST(JSON_EXTRACT(data, '$path.deaths') AS SIGNED) d, "
            . "CAST(JSON_EXTRACT(data, '$path.shots') AS SIGNED) s, CAST(JSON_EXTRACT(data, '$path.hits') AS SIGNED) hi, "
            . "CAST(JSON_EXTRACT(data, '$path.headshots') AS SIGNED) hs, CAST(JSON_EXTRACT(data, '$path.time_sec') AS SIGNED) ts, "
            . "CAST(JSON_EXTRACT(data, '$path.longest_hit_m') AS DECIMAL(10,1)) lh".$where;
        $by=table_order_sql($order,$columns,'k DESC, hi DESC, profile_id');
        $requested=get_int('page',1);
        // the JSON of every player is read once per update of the game's data (the key holds the time of the
        // mirror), not on every view and sort of the board
        [$off,$pages,$page,$per,$list]=public_totals('weapon-board.'.hash('sha256',serialize([$path,$find,$by,$requested])),[$sid],
            static function () use ($where,$args,$source,$by,$requested): array {
                [$off,$pages,$page,$per]=paging((int)val('SELECT COUNT(*)'.$where,$args),$requested,25);
                $list=rows("SELECT * FROM ($source) usage_stats ORDER BY $by LIMIT ?,?",array_merge($args,[$off,$per]));
                return [$off,$pages,$page,$per,$list];
            });
        echo '<div class="scroll"><table class="list"><thead><tr><th>#</th>';
        foreach (['player'=>'player','kills'=>'st_kills','deaths'=>'st_deaths','shots'=>'st_shots','hits'=>'st_hits','accuracy'=>'st_acc',
            'headshots'=>'st_headshots','time'=>'w_time','distance'=>'st_longest_hit_m'] as $key=>$label)
            echo order_header($key,t($label),$order,$params,$key==='player'?'':'r','best');
        echo '</tr></thead><tbody>';
        $first = array_key_first($order) ?? 'kills';
        $places = list_has_places($find, $first, $order[$first] ?? 'desc');
        foreach ($list as $i => $r) {
            echo '<tr>' . place_cell($places ? $off + $i + 1 : 0) . '<td>' . player_link((int) $r['profile_id'], $r['name']) . '</td><td class="r">'
                . fmt_num($r['k']) . '</td><td class="r">' . fmt_num($r['d']) . '</td><td class="r">' . fmt_num($r['s']) . '</td><td class="r">'
                . fmt_num($r['hi']) . '</td><td class="r">' . ((int) $r['s'] > 0 ? number_format(100 * (int) $r['hi'] / (int) $r['s'], 1) . '%' : '-')
                . '</td><td class="r">' . fmt_num($r['hs']) . '</td><td class="r">' . ((int) $r['ts'] > 0 ? h(fmt_hours($r['ts'])) : '-')
                . '</td><td class="r">' . ((float) $r['lh'] > 0 ? h(number_format((float) $r['lh'], 1)) . ' m' : '-') . '</td></tr>';
        }
        if (!$list) {
            echo '<tr><td colspan="10" class="dim">' . h(t('none_yet')) . '</td></tr>';
        }
        echo '</tbody></table></div>'.pager($page,$pages,$params,'best').'</section>';
    }

    // the duels: the weapon of the killer (rows) against the weapon of the victim (columns)
    $matchups = json_decode($snapshot['matchups'] ?? 'null', true);
    $duels = is_array($matchups) ? array_filter($matchups, 'is_array') : [];
    if ($duels) {
        $sum = [];
        $cell = [];
        $max = 0;
        foreach ($duels as $d) {
            $a = (string) ($d[0] ?? '');
            $b = (string) ($d[1] ?? '');
            $v = (int) ($d[2] ?? 0);
            $cell[$a][$b] = $v;
            $sum[$a] = ($sum[$a] ?? 0) + $v;
            $sum[$b] = ($sum[$b] ?? 0) + $v;
            $max = max($max, $v);
        }
        arsort($sum);
        $top = array_slice(array_keys($sum), 0, 12);
        echo '<section class="card flush"><h2 class="pad">' . site_icon('teams') . h(t('w_duels')) . '</h2><div class="scroll"><table class="heatgrid duels"><thead><tr><th></th>';
        foreach ($top as $b) {
            echo '<th class="vert"><span>' . h(WEAPON_NAMES[$b] ?? $b) . '</span></th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($top as $a) {
            echo '<tr><th class="nowrap">' . h(WEAPON_NAMES[$a] ?? $a) . '</th>';
            foreach ($top as $b) {
                $v = (int) ($cell[$a][$b] ?? 0);
                echo '<td class="' . heat_class($v, $max) . '" title="' . h((WEAPON_NAMES[$a] ?? $a) . ' > ' . (WEAPON_NAMES[$b] ?? $b) . ': ' . $v) . '">'
                    . ($v > 0 ? fmt_num($v) : '') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
    page_foot();
}

// The records of the server: who holds the best of a figure. Every account is read once and the best are chosen here
// (of equal figures the older profile's), because the database has to open the JSON of each of them.
function server_records(int $sid): array
{
    $json = function (string $k, string $cast = 'DECIMAL(20,2)'): string {
        return "CAST(JSON_EXTRACT(data, '$." . $k . "') AS $cast)";
    };
    $defs = [
        ['st_kills', 'kills', 'DESC', 'n', []], ['st_best_streak', $json('best_streak', 'SIGNED'), 'DESC', 'n', []],
        ['st_longest_kill_m', $json('longest_kill_m'), 'DESC', 'm', []], ['st_longest_headshot_m', $json('longest_headshot_m'), 'DESC', 'm', []],
        ['st_first_bloods', $json('first_bloods', 'SIGNED'), 'DESC', 'n', []], ['st_caps', 'caps', 'DESC', 'n', []],
        ['st_fastest_cap_sec', $json('fastest_cap_sec'), 'ASC', 'sec', []],
        ['st_revenge_kills', $json('revenge_kills', 'SIGNED'), 'DESC', 'n', []], ['st_multi_kills', $json('multi_kills', 'SIGNED'), 'DESC', 'n', []],
        ['st_longest_life_sec', $json('longest_life_sec', 'SIGNED'), 'DESC', 'dur', []], ['st_playtime_sec', 'playtime_sec', 'DESC', 'dur', []],
        ['st_days_played', $json('days_played', 'SIGNED'), 'DESC', 'n', []], ['st_traveled_km', $json('traveled_km'), 'DESC', 'km', []],
        // a share counts from this many kills, shots or hits
        ['rec_kd', 'kills / GREATEST(deaths, 1)', 'DESC', 'd2', ['kills', 100]],
        ['rec_acc', '100 * hits / NULLIF(shots, 0)', 'DESC', 'pct', ['shots', 1000]],
        ['rec_hs', '100 * headshots / NULLIF(hits, 0)', 'DESC', 'pct', ['hits', 500]],
    ];
    return cached_for('server-records.' . $sid, 600, static function () use ($sid, $defs): array {
        $figures = '';
        foreach ($defs as $i => $d) $figures .= ', ' . $d[1] . ' AS v' . $i;
        $best = [];
        // row by row: a large server has many thousands of accounts
        $accounts = q("SELECT profile_id, name, kills, shots, hits$figures FROM zs_players WHERE server_id = ? ORDER BY profile_id", [$sid]);
        while ($r = $accounts->fetch()) {
            foreach ($defs as $i => [$label, , $dir, $fmt, $from]) {
                $v = (float) $r['v' . $i];
                if ($v <= 0 || ($from && (int) $r[$from[0]] < $from[1])) continue;
                $held = $best[$i][1]['v'] ?? null;
                if ($held !== null && ($dir === 'ASC' ? $v >= $held : $v <= $held)) continue;
                $best[$i] = [$label, ['profile_id' => $r['profile_id'], 'name' => $r['name'], 'v' => $v], $fmt];
            }
        }
        ksort($best);
        return array_values($best);
    });
}

// 7.10.0: the card "Last visitors" of the server page (lib/antifake_public.php, PLAN.md 8.1): nothing while AntiFake's
// public set is not there or the list is off; an error of it never takes the page down
function server_visitors_card(): string
{
    try {
        if (!has_table('zs_afpub_state')) return '';
        require_once __DIR__ . '/../lib/antifake_public.php';
        if (!client_rate_ok('afpub', AFPUB_RATE, 60)) return '';
        return afpub_card();
    } catch (Throwable $e) {
        error_log('ZitroStats website: last visitors: ' . get_class($e));
        return '';
    }
}

// 7.12.0: the card "Last fights" of the server page (pages/fights.php, PLAN.md 9.10): nothing without a fight log; an
// error of it never takes the page down
function server_fights_card(): string
{
    try {
        if (!fl_on(server_id())) return '';
        require_once __DIR__ . '/fights.php';
        if (!client_rate_ok('fights', FL_RATE, 60)) return '';
        return fl_server_card(server_id());
    } catch (Throwable $e) {
        error_log('ZitroStats website: last fights: ' . get_class($e));
        return '';
    }
}

// ?p=server: the server in figures - when it is played (the hours, the week, the days), its records, the
// seasons, how well the team balance foretells the winner
function page_server(): void
{
    $sid = server_id();
    $address = server_address($sid);
    page_head(t('nav_server') . ' ' . server_name(), 'server', servers_description([server_name()]) . ($address === '' ? '' : ' ' . t('join_game') . ' ' . $address), ['p'=>'server']);
    echo '<header class="rotation-heading"><h1>' . site_icon('server') . h(t('nav_server')) . ' <span class="dim">' . h(server_name()) . '</span></h1>'.head_tools(rotation_link()).'</header>';
    if (server_mode() === 'climb') {
        // the live map with its chat where the server sends the players' positions, else the card of who plays
        echo server_live_motion($sid) ? server_live_card($sid, 'head') . live_map_section($sid, get_int('id')) : server_now_html($sid, 'server');
        // the last visitors of the game servers (AntiFake), when the panel switched the list on
        echo server_visitors_card();
        if (climb_ready()) {
            $counts=climb_activity_totals($sid);
            echo stat_tiles([t('maps')=>fmt_num($counts['maps']),t('saved_runs')=>fmt_num($counts['saved']),
                t('finishes')=>fmt_num($counts['fin']),t('time_climbed')=>fmt_hours($counts['secs']),
                // the shares of players and maps, which no player lowers by pressing R; then the attempts with a finish
                t('srv_players_done')=>climb_share_tile((int) $counts['players_done'], (int) $counts['players_tried'], t('srv_players_done_detail')),
                t('srv_maps_done')=>climb_share_tile((int) $counts['maps_done'], (int) $counts['maps_tried'], t('srv_maps_done_detail')),
                t('finish_share')=>climb_share_hint_tile($counts['fin'],$counts['runs'])], '', server_stat_routes());
        }
        page_foot();
        return;
    }
    if (!has_table('zs_players')) {
        echo '<section class="card"><p>' . public_note('no_tables', 'no_tables_admin') . '</p></section>';
        page_foot();
        return;
    }
    // who plays now first, then the figures, as on the start page and the page of a Climb server
    echo server_now_html($sid, 'server');
    echo server_visitors_card();
    echo server_fights_card();
    echo server_tiles();
    $s = server_json();
    if (!$s) {
        echo '<div class="note info">' . h(t('stats_nojson_server')) . '</div>';
        page_foot();
        return;
    }
    $season = is_array($s['season'] ?? null) ? $s['season'] : [];
    echo stat_tiles(array_filter([
        t('peak_online_date') => !empty($s['peak_online_date']) ? stat_fmt('first_seen', $s['peak_online_date']) : null,
        t('season') => (int) ($season['id'] ?? 0) > 0 ? '#' . (int) $season['id'] . (!empty($season['end']) ? ' · ' . t('season_until',
            stat_fmt('first_seen', $season['end'])) : '') : null,
        t('score_fixes') => fmt_num($s['score_fixes'] ?? 0), t('voided_captures') => fmt_num($s['voided_captures'] ?? 0),
    ], function ($v) {
        return $v !== null;
    }), '', [t('season')=>['p'=>'seasons','season'=>(int)($season['id'] ?? 0)]]);

    echo '<div class="grid2">';
    // the hours of the day
    $hourly = is_array($s['hourly'] ?? null) ? array_map('floatval', $s['hourly']) : [];
    if (array_sum($hourly) > 0) {
        $labels = [];
        for ($i = 0; $i < 24; $i++) {
            $labels[] = (string) $i;
        }
        echo '<section class="card"><h2>' . site_icon('chart') . h(t('srv_activity')) . '</h2><p class="dim small">' . h(t('srv_activity_hint')) . '</p>'
            . activity_chart(array_map(function ($v) {
                return round($v / 3600, 1);
            }, $hourly), $labels, t('srv_activity'), 1) . '</section>';
    }
    // the week: the day (Monday first) and the hour
    $wh = is_array($s['weekday_hour'] ?? null) ? $s['weekday_hour'] : [];
    if ($wh) {
        $max = 0.0;
        foreach ($wh as $row) {
            foreach ((array) $row as $v) {
                $max = max($max, (float) $v);
            }
        }
        echo '<section class="card"><h2>' . site_icon('calendar') . h(t('srv_week')) . '</h2><div class="scroll"><table class="heatgrid week"><thead><tr><th></th>';
        for ($hh = 0; $hh < 24; $hh++) {
            echo '<th>' . ($hh % 3 === 0 ? $hh : '') . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {
            echo '<tr><th>' . h(t('wd_' . $d)) . '</th>';
            for ($hh = 0; $hh < 24; $hh++) {
                $v = (float) ($wh[$d][$hh] ?? 0);
                echo '<td class="' . heat_class($v, $max) . '" title="' . h(t('wd_' . $d) . ' ' . $hh . ':00 - ' . number_format($v / 3600, 1) . ' h') . '"></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
    echo '</div>';

    // the last days, the newest first
    $days = is_array($s['daily'] ?? null) ? array_reverse(array_filter($s['daily'], 'is_array')) : [];
    if ($days) {
        $days = array_slice($days, 0, 60);
        $max = max(1, max(array_map(function ($d) {
            return (int) ($d['uniques'] ?? 0);
        }, $days)));
        echo '<section class="card flush"><h2 class="pad">' . site_icon('calendar') . h(t('srv_days')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th>'
            . h(t('date')) . '</th><th class="r">' . h(t('d_uniques')) . '</th><th></th><th class="r">' . h(t('d_new')) . '</th><th class="r">'
            . h(t('d_sessions')) . '</th><th class="r">' . h(t('st_playtime_sec')) . '</th><th class="r">' . h(t('peak_online')) . '</th><th class="r">'
            . h(t('st_kills')) . '</th></tr></thead><tbody>';
        foreach ($days as $d) {
            $u = (int) ($d['uniques'] ?? 0);
            echo '<tr><td class="nowrap" data-v="' . h((string) ($d['day'] ?? '')) . '">' . h(stat_fmt('first_seen', $d['day'] ?? null)) . '</td><td class="r" data-v="'
                . $u . '">' . fmt_num($u) . '</td><td class="barcell">' . bar_svg($u, $max) . '</td><td class="r">' . fmt_num($d['new_players'] ?? 0)
                . '</td><td class="r">' . fmt_num($d['sessions'] ?? 0) . '</td><td class="r" data-v="' . (int) ($d['play_sec'] ?? 0) . '">'
                . h(fmt_hours($d['play_sec'] ?? 0)) . '</td><td class="r">' . fmt_num($d['peak_online'] ?? 0) . '</td><td class="r">'
                . fmt_num($d['kills'] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    echo '<div class="grid2">';
    // the records
    $recs = server_records($sid);
    if ($recs) {
        echo '<section class="card"><h2>' . site_icon('seasons') . h(t('records_title')) . '</h2><table class="list"><tbody>';
        foreach ($recs as [$label, $r, $fmt]) {
            $v = (float) $r['v'];
            $text = $fmt === 'n' ? fmt_num($v) : ($fmt === 'm' ? number_format($v, 1) . ' m' : ($fmt === 'sec' ? number_format($v, 2) . ' s'
                : ($fmt === 'dur' ? fmt_hours($v) : ($fmt === 'km' ? number_format($v, 1) . ' km' : ($fmt === 'pct' ? number_format($v, 1) . '%'
                : number_format($v, 2))))));
            echo '<tr><td>' . h(t($label)) . '</td><td>' . player_link((int) $r['profile_id'], $r['name']) . '</td><td class="r mono nowrap">' . h($text)
                . '</td></tr>';
        }
        echo '</tbody></table>';
        if (in_array('st_fastest_cap_sec', array_column($recs, 0), true)) echo '<p class="small dim pad">' . h(t('fastest_cap_note')) . '</p>';
        echo '</section>';
    }
    // the seasons that ended
    $seasons = is_array($s['seasons'] ?? null) ? array_filter($s['seasons'], 'is_array') : [];
    if ($seasons) {
        echo '<section class="card"><h2>' . site_icon('seasons') . h(t('seasons_title')) . '</h2>';
        foreach (array_slice($seasons, 0, 6) as $se) {
            echo '<h3 class="sub3">' . h(t('season_n', (int) ($se['id'] ?? 0))) . ' <span class="dim">' . h(stat_fmt('first_seen', $se['start'] ?? null)
                . ' - ' . stat_fmt('first_seen', $se['end'] ?? null)) . '</span></h3><table class="list"><tbody>';
            foreach (array_slice(is_array($se['top'] ?? null) ? $se['top'] : [], 0, 10) as $e) {
                $pl = (int) ($e['place'] ?? 0);
                echo '<tr><td class="pos p' . $pl . '">' . $pl . '</td><td>' . player_link((int) ($e['id'] ?? 0), (string) ($e['name'] ?? ''))
                    . '</td><td class="r mono">' . fmt_num($e['season_points'] ?? 0) . '</td><td class="r dim">' . fmt_num($e['kills'] ?? 0) . ' / '
                    . fmt_num($e['deaths'] ?? 0) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
    }
    echo '</div>';

    // how well the team balance foretold the winner
    $bp = is_array($s['balance_prediction'] ?? null) ? $s['balance_prediction'] : [];
    if ((int) ($bp['matches'] ?? 0) > 0) {
        echo '<section class="card"><h2>' . site_icon('chart') . h(t('balance_pred')) . '</h2><p class="dim small">' . h(t('bp_hint', fmt_num($bp['matches']),
            number_format((float) ($bp['brier'] ?? 0), 3))) . '</p><table class="list"><thead><tr><th>' . h(t('bp_chance')) . '</th><th class="r">'
            . h(t('plays')) . '</th><th class="r">' . h(t('bp_won')) . '</th></tr></thead><tbody>';
        foreach (is_array($bp['bins'] ?? null) ? $bp['bins'] : [] as $i => $bin) {
            $c = (int) ($bin[0] ?? 0);
            if ($c <= 0) {
                continue;
            }
            echo '<tr><td>' . ($i * 10) . '-' . ($i * 10 + 10) . '%</td><td class="r">' . fmt_num($c) . '</td><td class="r">'
                . number_format(100 * (int) ($bin[1] ?? 0) / $c, 0) . '%</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    page_foot();
}

// the climb maps the lists show: a map shows itself once it has a capture the server's demo confirms (a run
// approved or waiting for a check that names the demo of the server it is in, [Climb] LinkServerDemos); until
// then it is only in the list of all the maps, if anybody climbed on it
function climb_map_visible_sql(): string
{
    return cfg('climb_maps_require_demo', true)
        ? "EXISTS (SELECT 1 FROM zs_climb_runs r WHERE r.server_id = m.server_id AND r.map_name = m.map_name "
            . "AND r.status IN ('approved', 'pending') AND COALESCE(r.demo, '') <> '')"
        : '(m.runs > 0 OR m.finishes > 0 OR m.seconds > 0)';
}

// the card of the map of the day: the best PURE time of every player on that day (approved or waiting), the
// board !mapday shows in the game
function climb_day_card(int $sid, string $map, string $date): string
{
    // 7.7.0 (audit WWW-32): the best run of each account first (on a tie its oldest, as the game's !today takes it), then
    // the five fastest of them: the 200 fastest runs alone could all be one player's and hide the others
    $best = [];
    foreach (rows("SELECT run_id, account_id, player_name, ms, status FROM (SELECT run_id, account_id, player_name, ms, ticks, run_date, status, "
        . 'ROW_NUMBER() OVER (PARTITION BY account_id ORDER BY ticks, run_date, run_id) AS k '
        . "FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = 'pure' "
        . "AND status IN ('approved', 'pending') AND ticks > 0 AND run_date >= ? AND run_date < ? + INTERVAL 1 DAY) r "
        . 'WHERE k = 1 ORDER BY ticks, run_date, run_id LIMIT 5', [$sid, $map, $date, $date]) as $r) {
        $best[(int) $r['account_id']] = $r;
    }
    $html = '<section class="card day-map"><h2>' . site_icon('calendar') . h(t('day_map')) . ' <span class="mode">PURE</span></h2>'
        . '<div class="day-map-body">' . map_thumb_preview($map, 'sm', $sid) . '<div><p class="day-map-name">' . map_link($map)
        . ' <small class="dim">' . h(fmt_date($date, false)) . '</small></p>';
    if ($best) {
        $html .= '<ol class="day-board">';
        foreach ($best as $r) {
            // a run that waits for a check counts, as in the game, but is marked: it may still be rejected
            $html .= '<li>' . player_link((int) $r['account_id'], $r['player_name']) . ' ' . run_link((int) $r['run_id'], fmt_ms($r['ms']))
                . ($r['status'] === 'pending' ? ' ' . status_badge('pending') : '') . '</li>';
        }
        $html .= '</ol>';
    } else {
        $html .= '<p class="dim">' . h(t('day_map_none')) . '</p>';
    }
    return $html . '<p class="small dim">' . h(t('day_map_hint')) . '</p></div></div></section>';
}

// The orders of the list of climb maps: [the sort= words of the older links => ORDER BY, the sortable headings =>
// their expression]. 7.12.1: 'record', the date of the map's last record (record_at, climb_record_at_sql), first: the
// newest records first, maps without a record last (in both directions of its heading). 'easy' for somebody new: the
// difficulty is often the automatic one, so among equally easy maps the ones most players finished, then the shortest.
function maps_climb_orders(): array
{
    $sorts = ['record' => '(record_at IS NULL), record_at DESC', 'name' => 'map_name ASC', 'tier' => 'tier_used DESC, map_name ASC', 'runs' => 'runs DESC',
        'easy' => 'tier_used = 0, tier_used, pure_finishers DESC, pure_wr_ticks = 0, pure_wr_ticks',
        'finishers' => 'pure_finishers DESC, map_name ASC', 'wr' => 'pure_wr_ticks = 0, pure_wr_ticks ASC', 'first' => 'first_date DESC',
        'last' => '(last_finish IS NULL), last_finish DESC'];
    $columns = ['name'=>'map_name','kind'=>'kind','tier'=>'tier_used','runs'=>'runs','finishers'=>'pure_finishers',
        'wr'=>'(pure_wr_ticks=0), pure_wr_ticks','save'=>'(save_wr_ticks=0), save_wr_ticks','record'=>'(record_at IS NULL), record_at','first'=>'first_date',
        'last'=>'(last_finish IS NULL), last_finish'];
    return [$sorts, $columns];
}

// 7.17.2: when anyone last finished the map. Every finish of a logged-in player is a run (a slower one too); a run that
// waited for review counts, so does one a faster run of the same player replaced while it waited (superseded); a
// rejected one does not. PURE, SAVE and coop.
function climb_last_finish_sql(string $m): string
{
    return "(SELECT MAX(r.run_date) FROM zs_climb_runs r WHERE r.server_id = $m.server_id AND r.map_name = $m.map_name AND r.status <> 'rejected')";
}

// 7.17.2: the heading of the column of the last finish with what it means in its tooltip (before how to sort)
function maps_last_finish_head(string $th): string
{
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $x): string => ' title="' . h(t('maps_last_finish_tip')) . ' · ' . $x[1] . '"', $th, 1);
}

// 7.12.1: when the map's last record was set: the date of the best time of the holder of its PURE or SAVE record
// (zs_climb_times.best_date of pure_wr_id / save_wr_id, only while the record exists). 7.12.2: which of the two, by the
// admins' choice ($mode, lib/site_settings.php last_record_mode): 'pure' - PURE, SAVE when the map has no PURE record;
// 'pure_only' / 'save_only' - that record only; 'save' - SAVE, PURE when the map has no SAVE record; 'newer' - the newer
// one, PURE on the same second (7.12.1); 'better' - the one with the lower time of the map's records (pure_wr_ticks,
// save_wr_ticks: server ticks from the first move to the capture in both modes), PURE on equal times. Only 'better'
// compares the times. $what 'date': the date; 'kind': the climb_mode of that record ('pure', 'save'); both NULL without
// a record. $m: the alias of zs_climb_maps or climb_maps_sql; one or two lookups of the key of zs_climb_times a map.
function climb_record_at_sql(string $m, string $mode, string $what = 'date'): string
{
    $pure = "(t.climb_mode = 'pure' AND t.account_id = $m.pure_wr_id AND $m.pure_wr_ticks > 0)";
    $save = "(t.climb_mode = 'save' AND t.account_id = $m.save_wr_id AND $m.save_wr_ticks > 0)";
    [$which, $first] = ['pure' => ["$pure OR $save", "(t.climb_mode = 'pure') DESC"], 'save' => ["$pure OR $save", "(t.climb_mode = 'save') DESC"],
        'pure_only' => [$pure, ''], 'save_only' => [$save, ''],
        // the record times compared in WHERE (an ORDER BY of a subquery may not see the outer row everywhere): one record
        'better' => ["($pure AND ($m.save_wr_ticks <= 0 OR $m.pure_wr_ticks <= $m.save_wr_ticks)) OR ($save AND ($m.pure_wr_ticks <= 0 OR $m.save_wr_ticks < $m.pure_wr_ticks))", '']][$mode]
        ?? ["$pure OR $save", "t.best_date DESC, (t.climb_mode = 'pure') DESC"];
    return '(SELECT ' . ($what === 'kind' ? 't.climb_mode' : 't.best_date') . " FROM zs_climb_times t WHERE t.server_id = $m.server_id AND t.map_name = $m.map_name"
        . " AND t.best_date IS NOT NULL AND ($which)" . ($first !== '' ? " ORDER BY $first" : '') . ' LIMIT 1)';
}

// 7.12.1: the heading of the column of the last record with what it means in its tooltip (before how to sort); 7.12.2:
// the meaning of the admins' choice
function maps_record_head(string $th, string $mode): string
{
    $tip = t(in_array($mode, ['pure', 'pure_only', 'save_only', 'save', 'better'], true) ? 'maps_last_record_tip_' . $mode : 'maps_last_record_tip');
    return (string) preg_replace_callback('/ title="([^"]*)"/', static fn(array $x): string => ' title="' . h($tip) . ' · ' . $x[1] . '"', $th, 1);
}

// 7.12.2: the date of the last record with the record it comes from (PURE or SAVE) in a small mark beside it
function maps_record_cell(?string $at, ?string $kind): string
{
    if ($at === null) return '<span class="dim">-</span>';
    $mode = strtoupper((string) $kind);
    return maps_date_text($at, in_array($mode, ['PURE', 'SAVE'], true) ? ' <span class="mode" title="' . h(t('maps_record_of', $mode)) . '">' . $mode . '</span>' : '');
}

// 7.17.2: a date and time of the Climb maps list that may break between the day and the time (with what follows the
// time: the mark of a record), so the list keeps all its columns in a narrower window without scrolling
function maps_date_text(string $at, string $after = ''): string
{
    $text = fmt_date($at);
    $cut = strrpos($text, ' ');
    if ($cut === false) return '<span class="nowrap">' . h($text) . $after . '</span>';
    return '<span class="nowrap">' . h(substr($text, 0, $cut)) . '</span> <span class="nowrap">' . h(substr($text, $cut + 1)) . $after . '</span>';
}

function climb_maps_sql(): string
{
    // 7.5.0: does the map give points (scores), did an admin mark it (ranked)
    $more = climb_scores_known() ? ', m.scores, m.ranked' : '';
    return '(SELECT m.server_id, m.map_name, m.kind, m.tier, m.tier_used, m.pure_wr_ticks, m.pure_wr_id, m.save_wr_ticks, m.save_wr_id, '
        . 'm.pure_finishers, m.save_finishers, m.runs, m.finishes, m.resets, m.seconds, m.first_date' . $more . ' FROM zs_climb_maps m WHERE ' . climb_map_visible_sql() . ')';
}

function climb_activity_totals(int $sid): array
{
    return public_totals('climb-activity-750',[$sid],static function() use ($sid) {
        // Only the map catalogue depends on the demo filter. Attempts and play time also exist on maps without a record.
        $totals = row('SELECT COUNT(CASE WHEN '.climb_map_visible_sql().' THEN 1 END) maps,
            SUM(m.runs) runs, SUM(m.finishes) fin, SUM(m.seconds) secs FROM zs_climb_maps m WHERE m.server_id=?',[$sid]);
        $totals['climbers'] = val('SELECT COUNT(DISTINCT account_id) FROM zs_climb_times WHERE server_id=? AND best_ticks>0',[$sid]);
        // 7.5.0: the players with a finish of those with an attempt (PURE and SAVE), the maps somebody finished of those tried
        $players = row("SELECT COUNT(DISTINCT CASE WHEN best_ticks>0 THEN account_id END) done, COUNT(DISTINCT CASE WHEN runs>0 OR best_ticks>0 THEN account_id END) tried
            FROM zs_climb_times WHERE server_id=? AND climb_mode IN ('pure','save')",[$sid]);
        // a finished map as the list of climb maps counts it (a capture the demo confirms, when the site asks for one)
        // tried: a time of PURE or SAVE as well (a reset of the map's counters keeps the times), so done <= tried
        $maps = row('SELECT SUM((m.finishes>0 OR m.pure_finishers>0 OR m.save_finishers>0) AND '.climb_map_visible_sql().') done,
            SUM(m.runs>0 OR m.finishes>0 OR m.seconds>0 OR m.pure_finishers>0 OR m.save_finishers>0) tried FROM zs_climb_maps m WHERE m.server_id=?',[$sid]);
        $totals['players_done'] = (int) ($players['done'] ?? 0);
        $totals['players_tried'] = (int) ($players['tried'] ?? 0);
        $totals['maps_done'] = (int) ($maps['done'] ?? 0);
        $totals['maps_tried'] = (int) ($maps['tried'] ?? 0);
        $totals['saved'] = val('SELECT COUNT(*) FROM zs_climb_runs WHERE server_id=?',[$sid]);
        return $totals;
    });
}

// every map with something on it, each once, as one table (server_id, name, plays, kills, caps, playtime_sec,
// last_played): the maps the server ran with a match, a kill, a capture or play time (zs_maps), and the climb
// maps somebody climbed on (zs_climb_maps: a run, a finish or time climbed - a climb server counts no
// matches; the captures are its finishes, the time the time climbed, the last match its last run)
function all_maps_sql(): string
{
    $act = '(g.plays > 0 OR g.kills > 0 OR g.caps > 0 OR g.playtime_sec > 0)';
    $base = "SELECT g.server_id, g.name, g.plays, g.kills, g.caps, g.playtime_sec, g.last_played FROM zs_maps g WHERE $act";
    if (!climb_ready()) {
        return "($base)";
    }
    return "($base UNION ALL SELECT c.server_id, c.map_name, 0, 0, c.finishes, c.seconds, (SELECT MAX(r.run_date) FROM zs_climb_runs r "
        . 'WHERE r.server_id = c.server_id AND r.map_name = c.map_name) FROM zs_climb_maps c WHERE (c.runs > 0 OR c.finishes > 0 OR c.seconds > 0) '
        . "AND NOT EXISTS (SELECT 1 FROM zs_maps g WHERE g.server_id = c.server_id AND g.name = c.map_name AND $act))";
}
