<?php
// The statistics of a profile (pages/player.php): the place among the others, the cards of the figures, the weapons, the maps,
// the achievements.
declare(strict_types=1);

// where the player stands among the players of the server, by the figures of the players' list and with
// its thresholds (STAT_CALC; kills per hour from half an hour of play): the share of the other players with
// enough data and a lower figure. A figure shows once STANDING_MIN_PLAYERS others have enough data for it.
const STANDING_KEYS = ['kd', 'acc', 'hs', 'kills_hour', 'win_pct'];
const STANDING_MIN_PLAYERS = 10;
// the figures of the statistics that tell when and how long the member plays, left out while the member
// hides the activity from the others (the rates per hour with the totals give the play time back; the time of the
// climb and of the season are play time too)
const ACTIVITY_KEYS = ['days_played', 'playtime_sec', 'alive_sec', 'dead_sec', 'spectator_sec', 'first_seen', 'last_seen',
    'kills_hour', 'assists_hour', 'climb_sec', 'season_time_sec'];

require_once __DIR__ . '/../lib/duels.php';

function player_standing(int $sid, int $id, bool $noActivity = false): void
{
    if (all_servers_view() || !has_table('zs_players')) return;
    $refs = stat_refs(false);
    $own = $all = [];
    foreach (STANDING_KEYS as $k) {
        if ($noActivity && in_array($k, ACTIVITY_KEYS, true)) continue;
        $cond = $k === 'kills_hour' ? '{playtime_sec} >= 1800' : STAT_CALC[$k][1];
        $own[] = '(' . strtr($cond, $refs) . ') ' . $k . '_ok, ' . strtr(STAT_CALC[$k][0], $refs) . ' ' . $k . '_v';
        $all[$k] = [strtr($cond, $refs), strtr(STAT_CALC[$k][0], $refs)];
    }
    $me = row('SELECT ' . implode(', ', $own) . ' FROM zs_players p WHERE p.server_id = ? AND p.profile_id = ?', [$sid, $id]);
    if ($me === null) return;
    $parts = $args = [];
    foreach ($all as $k => [$cond, $expr]) {
        if (empty($me[$k . '_ok']) || $me[$k . '_v'] === null) continue;
        $parts[] = "SUM($cond) {$k}_n, SUM(($cond) AND ($expr) < ?) {$k}_lo";
        $args[] = (float) $me[$k . '_v'];
    }
    if (!$parts) return;
    $sum = row('SELECT ' . implode(', ', $parts) . ' FROM zs_players p WHERE p.server_id = ? AND p.profile_id <> ?', array_merge($args, [$sid, $id]));
    $rows = '';
    foreach (array_keys($all) as $k) {
        $n = (int) ($sum[$k . '_n'] ?? 0);
        if ($n < STANDING_MIN_PLAYERS) continue;
        $share = (int) floor(100 * (int) $sum[$k . '_lo'] / $n);
        $rows .= '<div class="bar-row"><span class="bl">' . h(t('st_' . $k)) . '</span>' . bar_svg($share, 100)
            . '<span class="bv"><b class="mono">' . h(stat_fmt($k, $me[$k . '_v'])) . '</b> <span class="dim">' . h(t('standing_better', $share)) . '</span></span></div>';
    }
    if ($rows === '') return;
    echo '<section class="card standing" id="standing"><h2>' . site_icon('chart') . h(t('standing_title')) . '</h2>'
        . '<p class="dim">' . h(t('standing_help')) . '</p><div class="bars standing-bars">' . $rows . '</div></section>';
}

// $guns: his weapons on each map ([map => [[weapon, kills, deaths], ...]], the most kills first; the game sends them since 7.29.0)
function player_map_results(int $id, bool $noActivity = false, array $guns = []): void
{
    $sid = server_id();
    echo '<section id="player-maps" class="card"><h2>' . site_icon('maps') . h(t('player_map_results')) . '</h2>';
    if (!has_table('zs_player_map_stats')) {
        echo '<p class="dim">' . h(t('matrix_unavailable')) . '</p></section>';
        return;
    }
    $count = (int) val('SELECT COUNT(*) FROM zs_player_map_stats WHERE server_id = ? AND account_id = ?', [$sid, $id]);
    if ($count === 0) {
        echo '<p class="dim">' . h(t('matrix_empty')) . '</p></section>';
        return;
    }
    [$off, $pages, $page, $per] = paging($count, get_int('page', 1));
    $columns = ['matches' => 'matches', 'wins' => 'st_wins', 'losses' => 'st_loses', 'draws' => 'st_draws',
        'points' => 'points', 'kills' => 'st_kills', 'deaths' => 'st_deaths', 'assists' => 'st_assists',
        'caps' => 'st_caps', 'playtime_sec' => 'play_time', 'rounds_won' => 'st_rounds_won', 'rounds_lost' => 'st_rounds_lost',
        'shots' => 'st_shots', 'hits' => 'st_hits', 'headshots' => 'st_headshots', 'damage_dealt' => 'st_damage_dealt',
        'damage_received' => 'st_damage_received', 'selfkills' => 'st_selfkills', 'teamkills' => 'st_teamkills',
        'first_played' => 'first_played', 'last_played' => 'last_played'];
    if ($noActivity) unset($columns['playtime_sec'], $columns['first_played'], $columns['last_played']);
    $columns = array_filter($columns, fn($key) => has_column('zs_player_map_stats', $key), ARRAY_FILTER_USE_KEY);
    $sortColumns=['map'=>'map_name']+array_combine(array_keys($columns),array_keys($columns));
    $order = table_order($sortColumns,'maporder');
    $by = table_order_sql($order,$sortColumns,isset($columns['last_played']) ? 'last_played DESC, map_name' : ($noActivity && isset($columns['matches']) ? 'matches DESC, map_name' : 'map_name'));
    $params=['p'=>'player','id'=>$id,'maporder'=>order_param($order)];
    $select = implode(', ', array_merge(['map_name'], array_keys($columns)));
    $list = rows('SELECT ' . $select . ' FROM zs_player_map_stats '
        . "WHERE server_id = ? AND account_id = ? ORDER BY $by LIMIT ?, ?", [$sid, $id, $off, $per]);
    $guns = array_change_key_case(array_filter($guns, 'is_array'), CASE_LOWER);
    echo '<div class="scroll"><table class="list"><thead><tr>'.order_header('map',t('map'),$order,$params,'','player-maps','maporder')
        . ($guns ? '<th>' . h(t('map_best_weapon')) . '</th>' : '');
    foreach ($columns as $key=>$label) echo order_header($key,t($label),$order,$params,'r','player-maps','maporder');
    echo '</tr></thead><tbody>';
    foreach ($list as $r) {
        echo '<tr><td>' . map_link($r['map_name']) . '</td>' . ($guns ? '<td class="nowrap">' . player_map_guns($guns[strtolower((string) $r['map_name'])] ?? []) . '</td>' : '');
        foreach ($columns as $key => $label) {
            $value = '–';
            if ($r[$key] !== null) {
                if ($key === 'first_played' || $key === 'last_played') $value = fmt_date($r[$key], false);
                elseif ($key === 'playtime_sec') $value = fmt_hours($r[$key]);
                else $value = fmt_num($r[$key]);
            }
            echo '<td class="r">' . h($value) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params, 'player-maps') . '</section>';
}

// the weapon a player killed most with on a map, the next ones in the hint
function player_map_guns(array $guns): string
{
    $words = [];
    foreach ($guns as $g) {
        if (is_array($g) && is_string($g[0] ?? null)) $words[] = weapon_label($g[0]) . ' ' . fmt_num($g[1] ?? 0) . ':' . fmt_num($g[2] ?? 0);
    }
    if (!$words) return '<span class="dim">–</span>';
    return '<span title="' . h(t('map_weapons_hint') . ' ' . implode(', ', $words)) . '">' . h(weapon_label((string) $guns[0][0])) . ' <span class="dim">' . fmt_num($guns[0][1] ?? 0) . '</span></span>';
}

// The duels of a player with the others, both ways ('rivals' of his record, at most 100, the most fought first)
function player_rivals(array $rivals, int $id, bool $noActivity): void
{
    $rivals = array_values(array_filter($rivals, static fn($x): bool => is_array($x) && (int) ($x['id'] ?? 0) > 0));
    if (!$rivals) return;
    $names = names_for(array_column($rivals, 'id'));
    $list = [];
    foreach ($rivals as $x) {
        $k = (int) ($x['kills'] ?? 0);
        $d = (int) ($x['deaths'] ?? 0);
        $list[] = ['id' => (int) $x['id'], 'player' => mb_strtolower($names[(int) $x['id']] ?? '#' . (int) $x['id'], 'UTF-8'), 'kills' => $k, 'deaths' => $d,
            'share' => $k + $d > 0 ? $k / ($k + $d) : 0.0, 'damage' => (int) ($x['damage'] ?? 0), 'taken' => (int) ($x['damage_taken'] ?? 0),
            'points' => (int) ($x['won'] ?? 0) - (int) ($x['lost'] ?? 0), 'last' => (string) ($x['last'] ?? '')];
    }
    $columns = ['player' => 'player', 'kills' => 'st_kills', 'deaths' => 'st_deaths', 'share' => 'rival_share', 'damage' => 'st_damage_dealt',
        'taken' => 'st_damage_received', 'points' => 'rival_points'] + ($noActivity ? [] : ['last' => 'rival_last']);
    $order = table_order($columns, 'rivalorder');
    $params = ['p' => 'player', 'id' => $id, 'rivalorder' => order_param($order)];
    $total = count($list);
    $list = array_values(ordered_records($list, $order, array_combine(array_keys($columns), array_keys($columns))));
    [$off, $pages, $page, $per] = paging($total, get_int('rivalpage', 1), 15);
    echo '<section class="card flush" id="rivals"><h2 class="pad">' . site_icon('teams') . h(t('rivals_title')) . '</h2><p class="dim small pad duel-help">' . h(t('rivals_hint')) . '</p>'
        . '<div class="scroll"><table class="list"><thead><tr>';
    foreach ($columns as $key => $label) echo order_header($key, t($label), $order, $params, $key === 'player' ? '' : 'r', 'rivals', 'rivalorder');
    echo '</tr></thead><tbody>';
    foreach (array_slice($list, $off, $per) as $r) {
        echo '<tr><td>' . player_link($r['id'], $names[$r['id']] ?? null) . '</td><td class="r">' . fmt_num($r['kills']) . '</td><td class="r">' . fmt_num($r['deaths'])
            . '</td><td class="r"><span class="duel-share ' . duel_class($r['kills'], $r['deaths']) . '">' . fmt_num(100 * $r['share']) . '%</span></td><td class="r">' . fmt_num($r['damage'])
            . '</td><td class="r">' . fmt_num($r['taken']) . '</td><td class="r mono">' . ($r['points'] > 0 ? '+' : '') . fmt_num($r['points']) . '</td>'
            . ($noActivity ? '' : '<td class="r dim">' . h($r['last'] !== '' ? fmt_date($r['last'], false) : '–') . '</td>') . '</tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params, 'rivals', 'rivalpage') . '</section>';
}

// A metric and its value stay together while the available width changes the number of columns.
function profile_stat_card(string $key, string $title, array $metrics): void
{
    if (!$metrics) return;
    $id = 'stats-' . $key;
    $icons = ['rating'=>'medal','combat'=>'weapons','aim'=>'target','feats'=>'star','team'=>'teams','activity'=>'clock',
        'season'=>'seasons','climb'=>'climbers','multi'=>'star','kits'=>'kit','htf'=>'finish','rambo'=>'weapons'];
    echo '<section class="card profile-stat-card" id="' . h($id) . '" tabindex="-1"><header><h2>'
        . site_icon($icons[$key] ?? 'chart') . h($title) . '</h2>';
    if (count($metrics) > 4) {
        echo '<a class="stat-drill" href="#' . h($id) . '" aria-label="' . h(t('profile_open_stats', $title, count($metrics)))
            . '">' . h(t('profile_more', count($metrics) - 4)) . '<span aria-hidden="true"> ↗</span></a>';
    }
    echo '<a class="stat-back" href="#combat">' . h(t('profile_back')) . '</a></header><dl class="profile-metrics">';
    foreach ($metrics as [$label, $value]) {
        echo '<div><dt>' . h($label) . '</dt><dd>' . h($value) . '</dd></div>';
    }
    echo '</dl></section>';
}

// A player's published counters, including measured zeros, followed by the detail tables - the kills in a row, the kits, Rambo and Hold
// the Flag, the streaks, the weapons, the special weapons, the teams, the game modes, friendly fire, the
// stances, the rating systems, this day, week and month, the names, the victims and the nemeses, the
// achievements and the badges of the seasons
// $hide: the parts the profile's member hides from this visitor (community_profile_hidden); with the
// statistics hidden only the weapons, the names and the achievements the member shows remain
function player_stats(array $v, array $j, array $hide = [], int $id = 0): void
{
    if (isset($hide['weapons'])) {
        foreach (['weapons', 'knives', 'chainsaw', 'flamer', 'fists', 'grenades', 'clusters', 'm79', 'law', 'bow', 'm2'] as $k) unset($j[$k]);
    }
    if (isset($hide['names'])) unset($j['names']);
    if (isset($hide['achievements'])) unset($j['achievements'], $j['badges']);
    if (isset($hide['stats'])) unset($j['modes']);
    $noActivity = isset($hide['activity']);
    if ($noActivity) unset($j['periods']);
    // the cards of figures and the tables of the statistics (hidden with the statistics)
    if (!isset($hide['stats'])) {
        $shown = function (string $k) use ($v, $j): bool {
            $src = STAT_DEFS[$k][0];
            if ($src !== 'j') {
                return true;
            }
            $x = $v[$k] ?? null;
            return $j && $x !== null && $x !== '';
        };
        $nonzero = function ($a): array {
            return array_filter(is_array($a) ? $a : [], function ($x) {
                return is_numeric($x) && (float) $x != 0.0;
            });
        };
        echo '<div id="stats-all" class="profile-stat-board" tabindex="-1"><div class="profile-stat-tools">'
            . '<h2>' . h(t('profile_stats')) . '</h2><a class="stat-show-all" href="#stats-all">' . h(t('profile_all')) . '</a>'
            . '<a class="stat-show-overview" href="#combat">' . h(t('profile_back')) . '</a></div><div class="profile-stat-grid">';
        foreach (STAT_CARDS as $group => $keys) {
            // a member who hides the climb hides its card as well (as the section of the climb)
            if ($group === 'climb' && isset($hide['climb'])) continue;
            $metrics = [];
            foreach ($keys as $key) {
                if ($noActivity && in_array($key, ACTIVITY_KEYS, true)) continue;
                if ($shown($key)) $metrics[] = [t('st_' . $key), stat_fmt($key, $v[$key] ?? null)];
            }
            profile_stat_card($group, t('grp_' . $group), $metrics);
        }
        $metrics = [];
        foreach ($nonzero($j['multi'] ?? null) as $k => $n) $metrics[] = [t('multi_' . $k), fmt_num($n)];
        profile_stat_card('multi', t('multi_title'), $metrics);
        $metrics = [];
        foreach ($nonzero($j['kit_pickups'] ?? null) as $k => $n) $metrics[] = [t('kit_' . $k), fmt_num($n)];
        profile_stat_card('kits', t('kits_by_kind'), $metrics);
        foreach (['rambo', 'htf'] as $mode) {
            $metrics = [];
            foreach ($nonzero($j[$mode] ?? null) as $k => $n) {
                $metrics[] = [t($mode . '_' . $k), strpos($k, 'time') === 0 ? fmt_hours($n) : fmt_num($n)];
            }
            profile_stat_card($mode, t($mode . '_title'), $metrics);
        }
        echo '</div></div>';
        if (!$j) {
            echo '<div class="note info">' . h(t('stats_nojson')) . '</div>';
            return;
        }
        echo '<div class="grid2 profile-tables">';
        // the streaks by their length: how many reached at least N kills
        $streaks = is_array($j['streaks'] ?? null) ? array_map('intval', $j['streaks']) : [];
        $last = 0;
        foreach ($streaks as $i => $n) {
            if ($i >= 1 && $n > 0) {
                $last = $i;
            }
        }
        if ($last > 0) {
            $max = max(1, (int) ($streaks[1] ?? 1));
            echo '<section class="card profile-streaks"><h2>' . site_icon('chart') . h(t('streaks_title')) . '</h2><p class="dim small">'
                . h(t('streaks_hint')) . '</p><div class="bars streak-bars">';
            for ($i = 1; $i <= $last; $i++) {
                if ($i === 7) {
                    echo '</div><details><summary>' . h(t('profile_longer_streaks')) . '</summary><div class="bars streak-bars">';
                }
                $n = (int) ($streaks[$i] ?? 0);
                echo '<div class="bar-row"><span class="bl mono">' . ($i + 1) . ($i === 49 ? '+' : '') . '</span>' . bar_svg($n, $max)
                    . '<span class="bv mono">' . fmt_num($n) . '</span></div>';
            }
            echo '</div>' . ($last >= 7 ? '</details>' : '') . '</section>';
        }
        // the rating systems by the families of modes
        $fam = is_array($j['ratings'] ?? null) ? $j['ratings'] : [];
        $rows = '';
        foreach ($fam as $f => $x) {
            if (!is_array($x) || (int) ($x['glicko_games'] ?? 0) + (int) ($x['openskill_games'] ?? 0) + (int) ($x['mmr_games'] ?? 0) === 0) {
                continue;
            }
            $rows .= '<tr><td>' . h(t('rf_' . $f)) . '</td><td class="r mono" data-v="' . (float) ($x['glicko'] ?? 0) . '">' . fmt_num($x['glicko'] ?? 0) . ' <span class="dim">&plusmn;'
                . fmt_num($x['glicko_rd'] ?? 0) . '</span></td><td class="r dim">' . fmt_num($x['glicko_games'] ?? 0) . '</td><td class="r mono" data-v="' . (float) ($x['openskill'] ?? 0) . '">'
                . h(number_format((float) ($x['openskill'] ?? 0), 1)) . ' <span class="dim">&plusmn;' . h(number_format((float) ($x['openskill_sigma'] ?? 0), 1))
                . '</span></td><td class="r dim">' . fmt_num($x['openskill_games'] ?? 0) . '</td><td class="r mono">' . fmt_num($x['mmr'] ?? 0)
                . '</td><td class="r dim">' . fmt_num($x['mmr_games'] ?? 0) . '</td></tr>';
        }
        if ($rows !== '') {
            echo '<section class="card"><h2>' . site_icon('medal') . h(t('ratings_table')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th>'
                . h(t('rf_family')) . '</th><th class="r">Glicko</th><th class="r">' . h(t('games')) . '</th><th class="r">OpenSkill</th><th class="r">'
                . h(t('games')) . '</th><th class="r">MMR</th><th class="r">' . h(t('games')) . '</th></tr></thead><tbody>' . $rows
                . '</tbody></table></div></section>';
        }
        // this day, week and month
        $per = is_array($j['periods'] ?? null) ? $j['periods'] : [];
        $rows = '';
        foreach ($per as $k => $x) {
            if (!is_array($x) || empty($x['current'])) {
                continue;
            }
            $rows .= '<tr><td>' . h(t('period_' . $k)) . '</td><td class="r">' . fmt_num($x['kills'] ?? 0) . '</td><td class="r">'
                . fmt_num($x['deaths'] ?? 0) . '</td><td class="r">' . fmt_num($x['points'] ?? 0) . '</td><td class="r">' . fmt_num($x['caps'] ?? 0)
                . '</td><td class="r">' . fmt_num($x['wins'] ?? 0) . '</td><td class="r">' . (isset($x['headshots']) ? fmt_num($x['headshots']) : '–')
                . '</td><td class="r" data-v="' . (int) ($x['time_sec'] ?? 0) . '">' . h(fmt_hours($x['time_sec'] ?? 0)) . '</td></tr>';
        }
        if ($rows !== '') {
            echo '<section id="periods" class="card"><h2>' . site_icon('calendar') . h(t('periods_title')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th></th><th class="r">'
                . h(t('st_kills')) . '</th><th class="r">' . h(t('st_deaths')) . '</th><th class="r">' . h(t('st_points')) . '</th><th class="r">'
                . h(t('st_caps')) . '</th><th class="r">' . h(t('st_wins')) . '</th><th class="r">' . h(t('st_headshots')) . '</th><th class="r">' . h(t('st_playtime_sec')) . '</th></tr></thead><tbody>'
                . $rows . '</tbody></table></div></section>';
        }
        // the shots by stance
        $shots = $j['stance_shots'] ?? null;
        $hits = $j['stance_hits'] ?? null;
        if (is_array($shots) && is_array($hits) && array_sum(array_map('intval', $shots)) > 0) {
            echo '<section class="card"><h2>' . site_icon('target') . h(t('stance')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th></th><th class="r">' . h(t('st_shots'))
                . '</th><th class="r">' . h(t('st_hits')) . '</th><th class="r">' . h(t('st_acc')) . '</th></tr></thead><tbody>';
            for ($k = 0; $k < 4; $k++) {
                $s = (int) ($shots[$k] ?? 0);
                $hh = (int) ($hits[$k] ?? 0);
                echo '<tr><td>' . h(t('stance_' . $k)) . '</td><td class="r">' . fmt_num($s) . '</td><td class="r">' . fmt_num($hh) . '</td><td class="r">'
                    . ($s > 0 ? h(number_format(100 * $hh / $s, 1)) . '%' : '-') . '</td></tr>';
            }
            echo '</tbody></table></div></section>';
        }
        // the teams: matches and rounds
        $rows = '';
        foreach (is_array($j['teams'] ?? null) ? $j['teams'] : [] as $team => $x) {
            if (!is_array($x) || !$nonzero($x)) {
                continue;
            }
            $rows .= '<tr><td><span class="teamdot ' . h($team) . '"></span>' . h(t('team_' . $team)) . '</td><td class="r">' . fmt_num($x['wins'] ?? 0)
                . '</td><td class="r">' . fmt_num($x['loses'] ?? 0) . '</td><td class="r">' . fmt_num($x['rounds_won'] ?? 0) . '</td><td class="r">'
                . fmt_num($x['rounds_lost'] ?? 0) . '</td></tr>';
        }
        if ($rows !== '') {
            echo '<section class="card"><h2>' . site_icon('teams') . h(t('teams_table')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th></th><th class="r">' . h(t('st_wins'))
                . '</th><th class="r">' . h(t('st_loses')) . '</th><th class="r">' . h(t('st_rounds_won')) . '</th><th class="r">' . h(t('st_rounds_lost'))
                . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
        }
        // friendly fire: the hits on teammates, from them, on himself, by the part of the body
        $rows = '';
        foreach (['hits_friendly' => 'ff_on', 'hits_by_friendly' => 'ff_by', 'hits_self' => 'ff_self'] as $k => $label) {
            $x = is_array($j[$k] ?? null) ? $j[$k] : [];
            if (!$nonzero($x)) {
                continue;
            }
            $rows .= '<tr><td>' . h(t($label)) . '</td><td class="r">' . fmt_num($x['hits'] ?? 0) . '</td><td class="r">' . fmt_num($x['head'] ?? 0)
                . '</td><td class="r">' . fmt_num($x['body'] ?? 0) . '</td><td class="r">' . fmt_num($x['legs'] ?? 0) . '</td></tr>';
        }
        if ($rows !== '') {
            echo '<section class="card"><h2>' . site_icon('teams') . h(t('friendly_fire')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th></th><th class="r">' . h(t('zone_all'))
                . '</th><th class="r">' . h(t('zone_head')) . '</th><th class="r">' . h(t('zone_body')) . '</th><th class="r">' . h(t('zone_legs'))
                . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
        }
        // the players he killed most, and the ones who killed him most
        $lists = ['victims_title' => $j['top_victims'] ?? [], 'nemeses_title' => $j['top_nemeses'] ?? []];
        $ids = [];
        foreach ($lists as $list) {
            foreach (is_array($list) ? $list : [] as $x) {
                $ids[] = (int) ($x['id'] ?? 0);
            }
        }
        if (array_filter($ids)) {
            $names = names_for($ids);
            foreach ($lists as $title => $list) {
                if (!is_array($list) || !$list) {
                    continue;
                }
                echo '<section class="card"><h2>' . h(t($title)) . '</h2><div class="scroll"><table class="list"><tbody>';
                foreach ($list as $x) {
                    $other = (int) ($x['id'] ?? 0);
                    echo '<tr><td>' . player_link($other, $names[$other] ?? null) . '</td><td class="r mono">' . fmt_num($x['kills'] ?? 0) . '</td></tr>';
                }
                echo '</tbody></table></div></section>';
            }
        }
        echo '</div>';
    }
    // the weapons, most kills first (a click on a column's head sorts the table)
    $weapons = is_array($j['weapons'] ?? null) ? $j['weapons'] : [];
    if ($weapons) {
        uasort($weapons, function ($a, $b) {
            return ((int) ($b['kills'] ?? 0) <=> (int) ($a['kills'] ?? 0)) ?: ((int) ($b['shots'] ?? 0) <=> (int) ($a['shots'] ?? 0));
        });
        echo '<section id="weapons" class="card flush"><h2 class="pad">' . site_icon('weapons') . h(t('weapons')) . '</h2><div class="scroll"><table class="list sortable wide"><thead><tr><th>'
            . h(t('weapon')) . '</th>';
        // the time of each weapon adds up to the play time: it goes with the activity
        foreach (['st_kills', 'st_deaths', 'st_shots', 'st_hits', 'st_acc', 'st_headshots', 'w_hs_kills', 'damage', 'w_time', 'w_longest_kill',
            'st_longest_hit_m'] as $k) {
            if ($k !== 'w_time' || !$noActivity) echo '<th class="r">' . h(t($k)) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($weapons as $key => $x) {
            if (!is_array($x)) {
                continue;
            }
            $s = (int) ($x['shots'] ?? 0);
            $hh = (int) ($x['hits'] ?? 0);
            // Match the DLL's CountsForAccuracy rule, including older exports.
            $rated = $x['accuracy_applicable'] ?? in_array($key, ['socom','deagle','mp5','ak','aug','spas','ruger','barrett','minimi','minigun','bow'], true);
            $acc = $rated && $s > 0 ? 100 * $hh / $s : null;
            $cells = [[(int) ($x['kills'] ?? 0), fmt_num($x['kills'] ?? 0)], [(int) ($x['deaths'] ?? 0), fmt_num($x['deaths'] ?? 0)],
                [$s, fmt_num($s)], [$hh, fmt_num($hh)], [$acc === null ? '' : round($acc, 2), $acc === null ? ($rated ? '–' : t('not_applicable')) : number_format($acc, 1) . '%'],
                [(int) ($x['headshots'] ?? 0), fmt_num($x['headshots'] ?? 0)], [(int) ($x['headshot_kills'] ?? 0), fmt_num($x['headshot_kills'] ?? 0)],
                [(float) ($x['damage'] ?? 0), fmt_num($x['damage'] ?? 0)],
                [(int) ($x['time_sec'] ?? 0), (int) ($x['time_sec'] ?? 0) > 0 ? fmt_hours($x['time_sec']) : '-'],
                [(float) ($x['longest_kill_m'] ?? 0), stat_fmt('longest_kill_m', $x['longest_kill_m'] ?? null)],
                [(float) ($x['longest_hit_m'] ?? 0), stat_fmt('longest_hit_m', $x['longest_hit_m'] ?? null)]];
            if ($noActivity) array_splice($cells, 8, 1);
            echo '<tr><td class="nowrap">' . h(WEAPON_NAMES[$key] ?? ucfirst((string) $key)) . '</td>';
            foreach ($cells as [$sortv, $text]) {
                echo '<td class="r" data-v="' . h((string) $sortv) . '">' . h($text) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
    if ($weapons) player_weapon_details($weapons);
    // his weapons against the weapons of the others, and his duels with the players (the game sends both since 7.29.0)
    if (!isset($hide['weapons'])) {
        $grid = duel_grid(is_array($j['matchups'] ?? null) ? $j['matchups'] : [], 21, true);
        if ($grid !== '') echo '<section id="duels" class="card flush"><h2 class="pad">' . site_icon('weapons') . h(t('duels_title')) . '</h2>' . $grid . '</section>';
    }
    if (!isset($hide['stats']) && is_array($j['rivals'] ?? null)) player_rivals($j['rivals'], $id, $noActivity);
    // the special weapons: used (thrown, shot, time), on enemies, on teammates, on himself, from teammates
    $sw = [
        'sw_knives' => [$j['knives'] ?? [], 'throws', 'throw_hits', 'throw_hits_friends', 'throw_hits_self', 'throw_hits_by_friends'],
        'sw_stabs' => [$j['knives'] ?? [], '', 'stabs', 'stabs_friendly', '', 'stabs_by_friendly'],
        // (the time of the chainsaw goes with the activity, as the time of the weapons)
        'sw_chainsaw' => [$j['chainsaw'] ?? [], $noActivity ? '' : 'time_sec', 'hurts', 'hurts_friendly', '', 'hurts_by_friendly'],
        'sw_flamer' => [$j['flamer'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_fists' => [$j['fists'] ?? [], '', 'hurts', 'hurts_friendly', '', 'hurts_by_friendly'],
        'sw_grenades' => [$j['grenades'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_clusters' => [$j['clusters'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_m79' => [$j['m79'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_law' => [$j['law'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_bow' => [$j['bow'] ?? [], 'shots', 'hurts', 'hurts_friendly', 'hurts_self', 'hurts_by_friendly'],
        'sw_m2' => [$j['m2'] ?? [], '', 'hits', 'hits_friendly', '', 'hits_by_friendly'],
    ];
    $rows = '';
    foreach ($sw as $label => $def) {
        $x = is_array($def[0]) ? $def[0] : [];
        $vals = [];
        $any = false;
        for ($c = 1; $c <= 5; $c++) {
            $key = $def[$c];
            $n = $key !== '' ? (int) ($x[$key] ?? 0) : null;
            $any = $any || ($n !== null && $n !== 0);
            $vals[] = $n === null ? '<td class="r dim">-</td>' : '<td class="r" data-v="' . $n . '">' . h($key === 'time_sec' ? ($n > 0 ? fmt_hours($n) : '0')
                : fmt_num($n)) . '</td>';
        }
        if ($any) {
            $rows .= '<tr><td class="nowrap">' . h(t($label)) . '</td>' . implode('', $vals) . '</tr>';
        }
    }
    if ($rows !== '') {
        echo '<section class="card flush"><h2 class="pad">' . site_icon('weapons') . h(t('special_weapons')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th>'
            . h(t('weapon')) . '</th><th class="r">' . h(t('sw_used')) . '</th><th class="r">' . h(t('sw_enemy')) . '</th><th class="r">'
            . h(t('sw_friendly')) . '</th><th class="r">' . h(t('sw_self')) . '</th><th class="r">' . h(t('sw_by_friendly'))
            . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }
    // the game modes
    $modes = is_array($j['modes'] ?? null) ? $j['modes'] : [];
    if ($modes) {
        echo '<section class="card flush"><h2 class="pad">' . site_icon('server') . h(t('modes')) . '</h2><div class="scroll"><table class="list sortable"><thead><tr><th>'
            . h(t('mode')) . '</th>';
        foreach (['st_kills', 'st_deaths', 'st_kd', 'st_wins', 'st_loses', 'st_draws', 'st_caps', 'st_playtime_sec'] as $k) {
            if ($k !== 'st_playtime_sec' || !$noActivity) echo '<th class="r">' . h(t($k)) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($modes as $key => $x) {
            if (!is_array($x)) {
                continue;
            }
            $k1 = (int) ($x['kills'] ?? 0);
            $d1 = (int) ($x['deaths'] ?? 0);
            $kd = $k1 + $d1 > 0 ? $k1 / max($d1, 1) : 0;
            echo '<tr><td><span class="mode">' . h(strtoupper((string) $key)) . '</span></td><td class="r" data-v="' . $k1 . '">' . fmt_num($k1)
                . '</td><td class="r" data-v="' . $d1 . '">' . fmt_num($d1) . '</td><td class="r" data-v="' . round($kd, 3) . '">'
                . number_format($kd, 2) . '</td><td class="r">' . fmt_num($x['wins'] ?? 0) . '</td><td class="r">' . fmt_num($x['loses'] ?? 0)
                . '</td><td class="r">' . fmt_num($x['draws'] ?? 0) . '</td><td class="r">' . fmt_num($x['caps'] ?? 0) . '</td>'
                . ($noActivity ? '' : '<td class="r" data-v="' . (int) ($x['time_sec'] ?? 0) . '">' . h(fmt_hours($x['time_sec'] ?? 0)) . '</td>') . '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
    // the names played under (the most played here, every name on a page of its own)
    if (is_array($j['names'] ?? null) && $j['names']) player_names_card($j['names'], $noActivity, server_id(), $id);
    player_achievement_cards($j);
}

// the achievements and the badges of the seasons
function player_achievement_cards(array $j): void
{
    $ach = array_filter(is_array($j['achievements'] ?? null) ? $j['achievements'] : [], 'is_string');
    $badges = is_array($j['badges'] ?? null) ? $j['badges'] : [];
    if ($ach || $badges) {
        echo '<div class="grid2">';
        if ($ach) {
            echo '<section id="achievements" class="card"><h2>' . site_icon('seasons') . h(t('achievements')) . ' <span class="dim">(' . count($ach) . ')</span></h2><div class="chips">';
            foreach ($ach as $a) {
                echo '<span class="chip">' . h($a) . '</span>';
            }
            echo '</div></section>';
        }
        if ($badges) {
            echo '<section class="card"><h2>' . site_icon('medal') . h(t('badges')) . '</h2><div class="chips">';
            foreach ($badges as $b) {
                $pl = (int) ($b['place'] ?? 0);
                echo '<span class="chip medal p' . $pl . '">' . h(t('badge_txt', (int) ($b['season'] ?? 0), $pl)) . '</span>';
            }
            echo '</div></section>';
        }
        echo '</div>';
    }
}

function player_weapon_details(array $weapons): void
{
    $fields = ['reloads' => ['w_reloads', 0, ''], 'reloads_finished' => ['w_reloads_done', 0, ''],
        'killed_reloading' => ['w_reload_deaths', 0, ''], 'avg_reload_sec' => ['w_reload_time', 2, ' s'],
        'hits_body' => ['st_hits_body', 0, ''], 'hits_legs' => ['st_hits_legs', 0, ''],
        'damage_received' => ['st_damage_received', 0, ''], 'avg_hit_dist_m' => ['st_avg_hit_dist_m', 1, ' m'],
        'avg_hit_flight_sec' => ['avg_hit_flight', 2, ' s'], 'avg_kill_flight_sec' => ['avg_kill_flight', 2, ' s']];
    $weapons = array_filter($weapons, 'is_array');
    $available = [];
    foreach ($weapons as $w) $available += array_intersect_key($w, $fields);
    $fields = array_intersect_key($fields, $available);
    if (!$fields) return;
    echo '<details class="card"><summary>' . h(t('weapon_details')) . '</summary><div class="scroll"><table class="list sortable"><thead><tr><th>' . h(t('weapon')) . '</th>';
    foreach ($fields as [$label]) echo '<th class="r">' . h(t($label)) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($weapons as $key => $w) {
        echo '<tr><td>' . h(WEAPON_NAMES[$key] ?? $key) . '</td>';
        foreach ($fields as $field => [, $precision, $unit]) {
            $v = $w[$field] ?? null;
            echo '<td class="r" data-v="' . h($v ?? '') . '">' . ($v === null ? '–' : h(fmt_num($v, $precision) . $unit)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></details>';
}
