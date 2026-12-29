<?php
// The page of a server (?p=server): the live map, its figures and records, the last visitors and fights; ?p=live leads to it.
declare(strict_types=1);

// The old address of the live map (?p=live, &id= a player to follow): the page "Server", which shows it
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
        data-chat-hide="'.h(t('live_chat_hide')).'" data-chat-show="'.h(t('live_chat_show')).'" data-chat-zone="'.h(date_default_timezone_get()).'">
        <header><div class="live-head"><h2>'.site_icon('live').h(t('live_map')).'</h2><div class="live-map-line"><strong><a data-map-name></a></strong>'
        .'<span class="live-map-tools" data-live-tools></span><span class="live-state" role="status"></span></div>
        <ul class="live-profiles" aria-label="'.h(t('nav_players')).'" hidden></ul></div>
        <label class="live-follow">'.h(t('player')).' <select><option value="0">'.h(t('rp_all')).'</option></select></label>
        </header><div class="motion-layout">'.replay_box('',[],'',true,true)
        // the handle between the map and the chat (its width) and the button that folds the chat (assets/live-map.js)
        .'<div class="live-chat-resizer" role="separator" aria-orientation="vertical" tabindex="0" aria-label="'.h(t('live_chat_width')).'" title="'.h(t('live_chat_width')).'"></div>'
        .'<aside class="live-chat-panel" data-live-chat hidden><div class="live-chat-head"><h2>'.site_icon('teams').h(t('live_chat')).'</h2>'
        // only the chat, the map hidden (assets/live-map.js)
        .'<button type="button" class="live-chat-only" aria-pressed="false" aria-label="'.h(t('live_chat_only')).'" title="'.h(t('live_chat_only')).'">'
        .site_icon('chat_only').'</button>'
        .'<button type="button" class="live-chat-fold" aria-expanded="true" aria-label="'.h(t('live_chat_hide')).'" title="'.h(t('live_chat_hide')).'">'
        .site_icon('chat_hide').'<span class="live-chat-unread" hidden></span></button></div>'
        .live_chat_form($sid,'<ol class="live-chat-lines" aria-live="polite" aria-relevant="additions"></ol>').webchat_form($sid).'</aside></div></section>';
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

// the server in figures: accounts, the most players online, matches, the kills, caps and time of all; $all: the servers
// shown together, each person once. $routes: the pages the tiles lead to
function server_tiles(array $sum, bool $all, array $routes): string
{
    $srv = !$all && has_table('zs_server') ? row('SELECT accounts, peak_online, total_matches FROM zs_server WHERE server_id = ?', [server_id()]) : null;
    $tiles = [t('accounts') => fmt_num($srv !== null && (int) $srv['accounts'] > 0 ? $srv['accounts'] : $sum['n'])];
    if ($srv !== null) {
        $tiles[t('peak_online')] = fmt_num($srv['peak_online']);
        $tiles[t('matches')] = fmt_num($srv['total_matches']);
    }
    $tiles[t('st_kills')] = fmt_num($sum['kills']);
    $tiles[t('st_caps')] = fmt_num($sum['caps']);
    $tiles[t('st_playtime_sec')] = fmt_hours($sum['secs']);
    return stat_tiles($tiles, '', $routes);
}

function server_sum(bool $all): array
{
    $count = $all ? 'COUNT(DISTINCT ' . stats_account_key() . ')' : 'COUNT(*)';
    return row("SELECT $count n, COALESCE(SUM(kills), 0) kills, COALESCE(SUM(caps), 0) caps, COALESCE(SUM(playtime_sec), 0) secs "
        . 'FROM zs_players p WHERE ' . stats_scope($all), $all ? [] : [server_id()]);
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

// the card "Last visitors" of the server page (lib/antifake_public.php): nothing while AntiFake's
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

// the card "Last fights" of the server page (pages/fights.php): nothing without a fight log; an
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
    echo server_tiles(server_sum(false), false, server_stat_routes());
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
