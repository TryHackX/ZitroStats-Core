<?php
// One map (?p=map): a climb map with its times, a map of the statistics with its whole record, a map that is only a file.
declare(strict_types=1);

require_once __DIR__ . '/../lib/duels.php';
require_once __DIR__ . '/../lib/map_ranks.php';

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
            if ($known === null && $map !== '') {
                $liveMap = server_live_map($sid);
                if (mb_strtolower($liveMap) === mb_strtolower($map)) $known = $liveMap;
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
        $note = tele_tile_note($sid, $map);
        $tiles[t('tl_tile')] = ['value' => t('tl_tile_v', (int) $teleSet['tunnels'], (int) $teleSet['pads']),
            'title' => t('tl_tile_hint', (int) $teleSet['id'], community_date((int) $teleSet['published'], false))] + ($note !== '' ? ['detail' => $note] : []);
    }
    $heading = h($map) . ' <span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span> ' . climb_kind_label((string) $m['kind'], true) . map_rotation_badge($sid, $map)
        . (array_key_exists('scores', $m) ? ' ' . climb_points_badge($m['scores']) : '');
    $runsLink = '<a class="btn small" href="' . h(url(['p' => 'recent', 'map' => $map,'q'=>$find])) . '">' . site_icon('history') . h(t('all_runs_map')) . '</a>';
    // the record's history among the map's buttons
    if (!$history) $runsLink .= '<a class="btn small" href="' . h(url(['p'=>'map', 'map'=>$map, 'mode'=>$mode, 'history'=>1]) . '#history') . '">'
        . site_icon('chart') . h(t('climb_history')) . '</a>';
    $viewer = '';
    $viewerTitle = t('the_map');
    $demoLink = '';
    // the record of the map in the chosen mode: its replay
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
        if ($recordDemo) $demoLink = demo_link($record);
    } elseif ((has_table('zs_climb_mapgeo') && val('SELECT 1 FROM zs_climb_mapgeo WHERE server_id = ? AND map_name = ?', [$sid, $map]))
        || asset_find('pms', $map . '.pms') !== null) {
        $viewer = replay_box($map, [], $cps);
    }
    if ($gm !== null) echo map_reset_note($sid, $map);
    echo map_ranked_note($sid, $map);
    map_overview($map, $heading, $tiles, $viewer, $viewerTitle, $runsLink . map_download_link($sid,$map) . $demoLink . map_change_button($sid,$map)
        . map_ranked_action($sid, $m) . ($gm !== null ? map_reset_action($sid,$map) : '')
        . ($viewer !== '' ? tele_map_button($sid, $map) : ''), [], $recordTape || $recordDemo,
        // the difficulty in force, what the runs suggest and the players' votes (lib/tiers.php)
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
        $free = $find === '' ? map_free_note($sid, $map) : '';
        echo ($free !== '' ? $free : '<p class="dim">' . h(t($find !== '' ? 'search_none' : 'nobody_finished')) . '</p>') . '</section>';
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
    $heart = map_acts(community_list_heart(server_id(), $map, null, 'map-title-fav', false), list_add_button(server_id(), $map, 'map-title-list', true));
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
    // the comments of the map, under every kind of its page (lib/comments.php)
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
    map_overview($map, map_plain_heading($sid, $map), $tiles, $viewer, t('the_map'), map_download_link($sid,$map) . map_change_button($sid,$map) . map_reset_action($sid,$map)
        . ($viewer !== '' ? tele_map_button($sid, $map) : ''),
        is_array($curve) ? $curve : []);
    if (server_mode() !== 'climb') echo map_rank_line($sid, $g);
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
        [$match, $matchArgs] = account_match_sql('pm.account_id', $find);
        $where .= " AND $match";
        array_push($args, ...$matchArgs);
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

// the heading of a map without runs: its name, its kind when an admin gave it one, and whether the rotation has it
function map_plain_heading(int $sid, string $map): string
{
    return h($map) . ' ' . climb_kind_label(climb_map_kinds($sid, [$map])[mb_strtolower($map, 'UTF-8')] ?? null) . map_rotation_badge($sid, $map);
}

function map_rotation_badge(int $sid, string $map): string
{
    return rotation_has($sid, $map) ? ' <span class="badge ok">' . h(t('allmaps_rot_in')) . '</span>' : '';
}

// The page of a map without numbers: its rating, its heart, the facts of its file, its picture, the download,
// the window of what can be changed about it, the technical details.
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
    $links = map_download_link($sid, $map) . map_change_button($sid, $map);
    $viewer = '';
    if ($file !== null) {
        $viewer = replay_box($map, []);
    } else {
        // only the rotation has the file: its picture in the preview, which reads the rotation's archive
        $links = map_preview_link($map, $sid, site_icon('review') . ' ' . h(rot_label('Enlarge map', 'Powiększ mapę')), null, true, false) . $links;
    }
    map_overview($map, map_plain_heading($sid, $map), $tiles, $viewer, t('the_map'), $links . ($viewer !== '' ? tele_map_button($sid, $map) : ''));
    echo '<p class="dim map-file-note">' . site_icon('chart') . ' ' . h(t('map_no_stats')) . '</p>' . ($src['listed'] ? map_free_note($sid, $map) : '');
    if ($d !== null) {
        echo map_tech_details($d, $has, ['name' => $file !== null ? basename($file) : $map . '.pms', 'date' => $file !== null ? (int) @filemtime($file) : 0]);
    }
    map_page_foot($map);
}

// ---------------- the whole record of a map (zs_maps.data: FullJson) ----------------

// seconds as m:ss (h:mm:ss from an hour)
function fmt_clock(int $s): string
{
    if ($s <= 0) {
        return '-';
    }
    return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

// a dl of [label, value]; a value nobody knows is left out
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
        [h(t('loads')), fmt_num($n('loads'))], [h(t('last_loaded')), !empty($j['last_loaded']) ? fmt_date((string) $j['last_loaded']) : null],
        [h(t('votes_map')), fmt_num($n('votes_started')) . ' / ' . fmt_num($n('votes_won')) . ' / ' . fmt_num($n('voted_in'))]];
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
        echo '<div class="grid2 even">';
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
    $grid = duel_grid($duels);
    if ($grid !== '') echo '<section class="card flush" id="duels"><h2 class="pad">' . site_icon('weapons') . h(t('duels_title')) . '</h2>' . $grid . '</section>';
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
    // how far and where the fights of this map ended (the fight log)
    try {
        $sum = fl_on(server_id()) ? fl_map_sum(server_id(), $map) : null;
        if ($sum !== null) echo fl_map_sum_card($sum);
    } catch (Throwable $e) {
        error_log('ZitroStats website: fight sum: ' . $e->getMessage());
    }
}

// under the heat pictures: the scale (one for both) and the busiest cells with their shares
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
