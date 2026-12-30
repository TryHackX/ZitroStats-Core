<?php
// The statistics of the players besides the climb: the columns of zs_players and, with [MySQL] FullJson = 1,
// the player's whole record in its data column (the JSON of players.json: kills by weapon, game modes,
// achievements...). Grouped for the list of the players and a player's page; every figure of the list sorts
// it. With more than one server in the database the list can also add the servers up (a player is one by
// his SteamID, else one per server).
declare(strict_types=1);

// a figure: [where it is: 'c' a column, 'j' a key of the JSON, 'x' made of other figures; how servers add it
// up (sum, max, min: the smallest above 0, avg, last); its format; 1 = more is better, -1 = less]
const STAT_DEFS = [
    'points' => ['c', 'sum', 'n', 1], 'rank_pos' => ['c', 'min', 'n', -1], 'rating' => ['c', 'max', 'd1', 1],
    'kills' => ['c', 'sum', 'n', 1], 'deaths' => ['c', 'sum', 'n', -1], 'assists' => ['c', 'sum', 'n', 1],
    'headshots' => ['c', 'sum', 'n', 1], 'shots' => ['c', 'sum', 'n', 1], 'hits' => ['c', 'sum', 'n', 1],
    'wins' => ['c', 'sum', 'n', 1], 'loses' => ['c', 'sum', 'n', -1], 'caps' => ['c', 'sum', 'n', 1],
    'playtime_sec' => ['c', 'sum', 'dur', 1], 'last_seen' => ['c', 'last', 'date', 1],
    // made of the others: K/D, accuracy, headshots of the hits, wins of the games
    'kd' => ['x', 'x', 'd2', 1], 'acc' => ['x', 'x', 'pct', 1], 'hs' => ['x', 'x', 'pct', 1], 'win_pct' => ['x', 'x', 'pct', 1],
    'kills_hour'=>['x','x','d1',1], 'assists_hour'=>['x','x','d1',1],
    // the JSON (FullJson)
    'tier' => ['j', 'last', 'text', 1], 'league' => ['j', 'last', 'text', 1],
    'skill_ffa' => ['j', 'max', 'd1', 1], 'skill_team' => ['j', 'max', 'd1', 1], 'skill_ctf' => ['j', 'max', 'd1', 1],
    'mmr_ffa' => ['j', 'max', 'n', 1], 'mmr_team' => ['j', 'max', 'n', 1], 'mmr_ctf' => ['j', 'max', 'n', 1],
    'season_points' => ['j', 'sum', 'n', 1],
    'selfkills' => ['j', 'sum', 'n', -1], 'teamkills' => ['j', 'sum', 'n', -1],
    'hits_head' => ['j', 'sum', 'n', 1], 'hits_body' => ['j', 'sum', 'n', 1], 'hits_legs' => ['j', 'sum', 'n', 1],
    'damage_dealt' => ['j', 'sum', 'n', 1], 'damage_received' => ['j', 'sum', 'n', -1],
    'alive_sec' => ['j', 'sum', 'dur', 1], 'spectator_sec' => ['j', 'sum', 'dur', 1],
    'draws' => ['j', 'sum', 'n', 1], 'rounds_won' => ['j', 'sum', 'n', 1], 'rounds_lost' => ['j', 'sum', 'n', -1],
    'returns' => ['j', 'sum', 'n', 1], 'grabs' => ['j', 'sum', 'n', 1], 'flag_hold_sec' => ['j', 'sum', 'dur', 1],
    'fastest_cap_sec' => ['j', 'min', 'sec', -1],
    'best_streak' => ['j', 'max', 'n', 1], 'multi_kills' => ['j', 'sum', 'n', 1], 'first_bloods' => ['j', 'sum', 'n', 1],
    'round_first_bloods' => ['j', 'sum', 'n', 1], 'knife_kills' => ['j', 'sum', 'n', 1], 'grenade_kills' => ['j', 'sum', 'n', 1],
    'longest_kill_m' => ['j', 'max', 'm', 1], 'longest_headshot_m' => ['j', 'max', 'm', 1], 'longest_hit_m' => ['j', 'max', 'm', 1],
    'avg_kill_dist_m' => ['j', 'avg', 'm', 1], 'avg_hit_dist_m' => ['j', 'avg', 'm', 1], 'avg_ttk_sec' => ['j', 'avg', 'sec', -1],
    'longest_life_sec' => ['j', 'max', 'dur', 1], 'best_life_distance_m' => ['j', 'max', 'm', 1],
    'traveled_km' => ['j', 'sum', 'km', 1], 'days_played' => ['j', 'sum', 'n', 1], 'first_seen' => ['j', 'first', 'date', -1],
    'through_cover_kills' => ['j', 'sum', 'n', 1], 'collateral_kills' => ['j', 'sum', 'n', 1], 'back_kills' => ['j', 'sum', 'n', 1],
    'back_deaths' => ['j', 'sum', 'n', -1], 'base_defense_kills' => ['j', 'sum', 'n', 1], 'base_attack_kills' => ['j', 'sum', 'n', 1],
    'healed_hp' => ['j', 'sum', 'n', 1], 'heal_kits' => ['j', 'sum', 'n', 1], 'kits' => ['j', 'sum', 'n', 1],
    'forced_suicides' => ['j', 'sum', 'n', 1], 'suicides_under_fire' => ['j', 'sum', 'n', -1],
    // the whole record of the library 5.8 (FullJson): the rest of the fighting
    'deaths_by_friendly' => ['j', 'sum', 'n', -1], 'posthumous_kills' => ['j', 'sum', 'n', 1], 'revenge_kills' => ['j', 'sum', 'n', 1],
    'avenger_kills' => ['j', 'sum', 'n', 1], 'savior_kills' => ['j', 'sum', 'n', 1], 'prone_kills' => ['j', 'sum', 'n', 1],
    'camp_kills' => ['j', 'sum', 'n', 1], 'bink_recovery_kills' => ['j', 'sum', 'n', 1], 'spawn_kills' => ['j', 'sum', 'n', 1],
    'spawn_deaths' => ['j', 'sum', 'n', -1], 'air_kills' => ['j', 'sum', 'n', 1], 'height_kills' => ['j', 'sum', 'n', 1],
    'vest_kills' => ['j', 'sum', 'n', 1], 'explosion_multi_kills' => ['j', 'sum', 'n', 1], 'knife_kills_life_best' => ['j', 'max', 'n', 1],
    'barrett_long_kills' => ['j', 'sum', 'n', 1], 'long_kills_100' => ['j', 'sum', 'n', 1], 'shutdown_kills' => ['j', 'sum', 'n', 1],
    'finisher_kills' => ['j', 'sum', 'n', 1], 'first_damage' => ['j', 'sum', 'n', 1], 'damage_friendly' => ['j', 'sum', 'n', -1],
    'damage_friendly_received' => ['j', 'sum', 'n', -1], 'longest_barrett_m' => ['j', 'max', 'm', 1], 'best_ttk_sec' => ['j', 'min', 'sec', -1],
    'jet_sec' => ['j', 'sum', 'dur', 1], 'dead_sec' => ['j', 'sum', 'dur', -1], 'comeback_wins' => ['j', 'sum', 'n', 1],
    'leave_losses' => ['j', 'sum', 'n', -1], 'hits_unknown' => ['j', 'sum', 'n', 1],
    'through_cover_shot_kills' => ['j', 'sum', 'n', 1], 'balance_moves' => ['j', 'sum', 'n', 1],
    'balance_volunteers' => ['j', 'sum', 'n', 1], 'regen_hp' => ['j', 'sum', 'n', 1],
    'longest_bullet_flight_sec' => ['j', 'max', 'sec', 1],
    // the sprees and the feats
    'spree_kills' => ['j', 'sum', 'n', 1], 'rampage_kills' => ['j', 'sum', 'n', 1], 'dominating_kills' => ['j', 'sum', 'n', 1],
    'unstoppable_kills' => ['j', 'sum', 'n', 1], 'godlike_kills' => ['j', 'sum', 'n', 1], 'last_stands' => ['j', 'sum', 'n', 1],
    'clutches_won' => ['j', 'sum', 'n', 1], 'dominations' => ['j', 'sum', 'n', 1], 'revenge_feats' => ['j', 'sum', 'n', 1],
    'advance_rounds_won' => ['j', 'sum', 'n', 1], 'advance_rounds_played' => ['j', 'sum', 'n', 1],
    'pointmatch_extra_points' => ['j', 'sum', 'n', 1],
    // the flags
    'flags_dropped' => ['j', 'sum', 'n', -1], 'flags_thrown' => ['j', 'sum', 'n', 1], 'flagger_kills' => ['j', 'sum', 'n', 1],
    'flagger_kill_assists' => ['j', 'sum', 'n', 1], 'savior_flagger_kills' => ['j', 'sum', 'n', 1], 'flagger_teamkills' => ['j', 'sum', 'n', -1],
    'kills_with_flag' => ['j', 'sum', 'n', 1], 'teamkills_with_flag' => ['j', 'sum', 'n', -1], 'carrier_escort_kills' => ['j', 'sum', 'n', 1],
    'flag_juggles' => ['j', 'sum', 'n', 1], 'contested_holds' => ['j', 'sum', 'n', 1], 'caps_under_10s' => ['j', 'sum', 'n', 1],
    'alpha_caps' => ['j', 'sum', 'n', 1], 'bravo_caps' => ['j', 'sum', 'n', 1], 'alpha_team_caps' => ['j', 'sum', 'n', 1],
    'bravo_team_caps' => ['j', 'sum', 'n', 1],
    // the season so far, the climb
    'season_kills' => ['j', 'sum', 'n', 1], 'season_deaths' => ['j', 'sum', 'n', -1], 'season_caps' => ['j', 'sum', 'n', 1],
    'season_wins' => ['j', 'sum', 'n', 1], 'season_time_sec' => ['j', 'sum', 'dur', 1],
    'climb_runs' => ['j', 'sum', 'n', 1], 'climb_finishes' => ['j', 'sum', 'n', 1], 'climb_resets' => ['j', 'sum', 'n', 1],
    'climb_sec' => ['j', 'sum', 'dur', 1],
];

// the figures made of others: [SQL with {figure}, the figures it needs to be meaningful (order: these first)]
const STAT_CALC = [
    'kills_hour'=>['3600 * {kills} / NULLIF({playtime_sec},0)','{playtime_sec} > 0'],
    'assists_hour'=>['3600 * {assists} / NULLIF({playtime_sec},0)','{playtime_sec} > 0'],
    'kd' => ['IF({kills} + {deaths} > 0, {kills} / GREATEST({deaths}, 1), NULL)', '({kills} + {deaths}) >= 20'],
    'acc' => ['100 * {hits} / NULLIF({shots}, 0)', '{shots} >= 100'],
    'hs' => ['100 * {headshots} / NULLIF({hits}, 0)', '{hits} >= 50'],
    'win_pct' => ['100 * {wins} / NULLIF({wins} + {loses}, 0)', '({wins} + {loses}) >= 5'],
];

// the groups of the list (tabs) and the columns of each; the first column sorts the group at first
const STAT_GROUPS = [
    'general' => ['points', 'rating', 'kills', 'deaths', 'kd', 'acc', 'wins', 'caps', 'playtime_sec', 'last_seen'],
    'combat' => ['kills', 'deaths', 'kd', 'assists', 'best_streak', 'multi_kills', 'first_bloods', 'knife_kills', 'grenade_kills',
        'teamkills', 'selfkills', 'damage_dealt'],
    'aim' => ['hits', 'shots', 'acc', 'headshots', 'hs', 'longest_kill_m', 'longest_headshot_m', 'avg_kill_dist_m', 'avg_ttk_sec'],
    'team' => ['wins', 'loses', 'draws', 'win_pct', 'rounds_won', 'caps', 'grabs', 'returns', 'flag_hold_sec', 'fastest_cap_sec'],
    'activity' => ['playtime_sec', 'kills_hour', 'assists_hour', 'alive_sec', 'spectator_sec', 'days_played', 'traveled_km', 'longest_life_sec', 'first_seen', 'last_seen'],
    'feats' => ['kills', 'revenge_kills', 'posthumous_kills', 'spree_kills', 'rampage_kills', 'godlike_kills', 'last_stands',
        'clutches_won', 'first_bloods', 'shutdown_kills', 'flagger_kills', 'kills_with_flag'],
    'rating' => ['points', 'rating', 'league', 'skill_ffa', 'skill_team', 'skill_ctf', 'mmr_ffa', 'mmr_team', 'mmr_ctf', 'season_points'],
];

// a player's page: the cards and their figures
const STAT_CARDS = [
    'rating' => ['rating', 'league', 'season_points', 'tier', 'rank_pos', 'points', 'skill_ffa', 'skill_team', 'skill_ctf', 'mmr_ffa', 'mmr_team', 'mmr_ctf'],
    'combat' => ['kills', 'deaths', 'kd', 'assists', 'best_streak', 'multi_kills', 'first_bloods', 'round_first_bloods', 'first_damage',
        'knife_kills', 'grenade_kills', 'revenge_kills', 'avenger_kills', 'savior_kills', 'posthumous_kills', 'shutdown_kills',
        'finisher_kills', 'through_cover_kills', 'through_cover_shot_kills', 'collateral_kills', 'back_kills', 'back_deaths', 'base_defense_kills', 'base_attack_kills',
        'air_kills', 'height_kills', 'prone_kills', 'vest_kills', 'camp_kills', 'spawn_kills', 'spawn_deaths', 'explosion_multi_kills',
        'bink_recovery_kills', 'teamkills', 'selfkills', 'deaths_by_friendly', 'forced_suicides', 'suicides_under_fire', 'damage_dealt',
        'damage_received', 'damage_friendly', 'damage_friendly_received'],
    'aim' => ['shots', 'hits', 'acc', 'headshots', 'hs', 'hits_body', 'hits_legs', 'hits_unknown', 'longest_kill_m', 'longest_headshot_m',
        'longest_hit_m', 'longest_barrett_m', 'long_kills_100', 'barrett_long_kills', 'avg_kill_dist_m', 'avg_hit_dist_m', 'avg_ttk_sec',
        'best_ttk_sec', 'longest_bullet_flight_sec', 'knife_kills_life_best'],
    'feats' => ['spree_kills', 'rampage_kills', 'dominating_kills', 'unstoppable_kills', 'godlike_kills', 'last_stands', 'clutches_won',
        'dominations', 'revenge_feats', 'comeback_wins', 'advance_rounds_won', 'advance_rounds_played', 'pointmatch_extra_points'],
    'team' => ['wins', 'loses', 'draws', 'win_pct', 'balance_moves', 'balance_volunteers', 'leave_losses', 'rounds_won', 'rounds_lost', 'caps', 'caps_under_10s', 'fastest_cap_sec',
        'grabs', 'returns', 'flags_dropped', 'flags_thrown', 'flag_hold_sec', 'flagger_kills', 'flagger_kill_assists', 'savior_flagger_kills',
        'kills_with_flag', 'carrier_escort_kills', 'flag_juggles', 'contested_holds', 'flagger_teamkills', 'teamkills_with_flag',
        'alpha_caps', 'bravo_caps', 'alpha_team_caps', 'bravo_team_caps'],
    'activity' => ['days_played', 'kills_hour', 'assists_hour', 'traveled_km', 'longest_life_sec', 'kits', 'playtime_sec', 'alive_sec', 'dead_sec', 'spectator_sec', 'jet_sec',
        'best_life_distance_m', 'healed_hp', 'regen_hp', 'heal_kits', 'first_seen', 'last_seen'],
    'season' => ['season_points', 'season_kills', 'season_deaths', 'season_caps', 'season_wins', 'season_time_sec'],
    'climb' => ['climb_runs', 'climb_finishes', 'climb_resets', 'climb_sec'],
];

const WEAPON_NAMES = [
    'socom' => 'USSOCOM', 'deagle' => 'Desert Eagles', 'mp5' => 'HK MP5', 'ak' => 'AK-74', 'aug' => 'Steyr AUG', 'spas' => 'Spas-12',
    'ruger' => 'Ruger 77', 'm79' => 'M79', 'barrett' => 'Barrett M82A1', 'minimi' => 'FN Minimi', 'minigun' => 'XM214 Minigun',
    'knife' => 'Combat Knife', 'saw' => 'Chainsaw', 'law' => 'M72 LAW', 'flamer' => 'Flamer', 'bow' => 'Rambo Bow',
    'flamebow' => 'Flamed Arrows', 'statgun' => 'Stationary Gun', 'nade' => 'Grenade', 'cluster' => 'Cluster Grenade', 'fists' => 'Fists',
];

require_once __DIR__ . '/player_names.php';

function stats_scope(bool $all): string
{
    if (!$all) return 'p.server_id = ?';
    $ids = array_map('intval', array_keys(selected_servers()));
    return $ids ? 'p.server_id IN (' . implode(',', $ids) . ')' : '0 = 1';
}

function stats_account_key(): string
{
    $local = "CONCAT('local:', p.server_id, ':', p.profile_id)";
    $sources = [];
    foreach (['site_steam','steam_id'] as $column) {
        if (has_column('zs_players', $column)) {
            $sources[] = "CASE WHEN p.$column NOT IN ('','0','S0') AND p.$column NOT LIKE 'H:%' THEN CONCAT('steam:',p.$column) END";
        }
    }
    return $sources ? 'COALESCE(' . implode(',', $sources) . ", $local)" : $local;
}

// does any player in the selected scope have the whole record (FullJson)
function stats_have_json(int $sid, bool $all = false): bool
{
    static $memo = [];
    $key = $all ? 'all' : $sid;
    if (!isset($memo[$key])) {
        $memo[$key] = has_column('zs_players', 'data') && val("SELECT 1 FROM zs_players p WHERE " . stats_scope($all)
            . " AND p.data IS NOT NULL AND p.data <> '' LIMIT 1", $all ? [] : [$sid]) !== null;
    }
    return $memo[$key];
}

// are there players of more than one server in the database
function stats_many_servers(): bool
{
    static $many = null;
    if ($many === null) {
        $ids = array_map('intval', array_keys(selected_servers()));
        $many = count($ids) > 1 && (int) val('SELECT COUNT(DISTINCT server_id) FROM zs_players WHERE server_id IN ('
            . implode(',', $ids) . ')') > 1;
    }
    return $many;
}

// the SQL of a figure of one row of zs_players (alias p)
function stat_sql(string $key): string
{
    [$src] = STAT_DEFS[$key];
    if ($src === 'c') {
        return 'p.' . $key;
    }
    if ($src === 'x') {
        return strtr(STAT_CALC[$key][0], stat_refs(false));
    }
    if (in_array(STAT_DEFS[$key][2], ['text', 'date'], true)) {
        // a JSON null (a date never set) comes as the word null
        return "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(p.data, '$." . $key . "')), 'null')";
    }
    return "CAST(JSON_EXTRACT(p.data, '$." . $key . "') AS DECIMAL(20,3))";
}

// an average over the servers counts each server by what its average was measured on: the plain
// average of the servers' averages would give one kill of one server the weight of a thousand of another (99 kills at 10 m
// and one at 100 m: 55 m instead of 10.9 m). A library since 7.8.0 writes how many each average was measured on
// (the first name); a record of an older library is counted by its kills or hits (the second)
const STAT_AVG_WEIGHT = ['avg_kill_dist_m' => ['kill_dist_n', 'kills'], 'avg_ttk_sec' => ['ttk_n', 'kills'], 'avg_hit_dist_m' => ['hit_dist_n', 'hits']];

// the SQL of a figure of the players of every server added up (grouped by the player)
function stat_sql_all(string $key): string
{
    [$src, $agg] = STAT_DEFS[$key];
    if ($src === 'x') {
        return strtr(STAT_CALC[$key][0], stat_refs(true));
    }
    $one = stat_sql($key);
    switch ($agg) {
        case 'sum':
            return "SUM($one)";
        case 'max':
            return "MAX($one)";
        case 'min':
            return "MIN(NULLIF($one, 0))";
        case 'avg':
            // weighted by STAT_AVG_WEIGHT (a server without a measure, 0, counts for nothing); without any weight the
            // plain average of the servers (1.0: never a division of whole numbers, in any database)
            [$count, $column] = STAT_AVG_WEIGHT[$key] ?? ['', 'kills'];
            $w = $count !== '' ? "COALESCE(CAST(JSON_EXTRACT(p.data, '$.$count') AS DECIMAL(20,0)), p.$column)" : "p.$column";
            return "COALESCE(SUM(CASE WHEN $one > 0 THEN 1.0 * $one * $w END) / NULLIF(SUM(CASE WHEN $one > 0 THEN $w END), 0), AVG(NULLIF($one, 0)))";
        case 'first':
            return "MIN($one)";
        default:
            if (STAT_DEFS[$key][2] === 'date') {
                return "MAX($one)";
            }
            // the value of the server the player played on last
            return "SUBSTRING_INDEX(GROUP_CONCAT($one ORDER BY p.last_seen DESC SEPARATOR '\\n'), '\\n', 1)";
    }
}

// {figure} => its SQL, for the figures made of others
function stat_refs(bool $all): array
{
    $out = [];
    foreach (['kills', 'deaths', 'hits', 'shots', 'headshots', 'wins', 'loses', 'assists', 'playtime_sec'] as $k) {
        $out['{' . $k . '}'] = $all ? 'SUM(p.' . $k . ')' : 'p.' . $k;
    }
    return $out;
}

// a figure for the page
function stat_fmt(string $key, $v): string
{
    if ($v === null || $v === '') {
        return '-';
    }
    if ($key === 'rank_pos' && (int) $v <= 0) return '–';
    // the library writes the matches before the first league in English (LeagueLabel in zs_engine.pas)
    if ($key === 'league' && preg_match('~^Placement (\d+)/(\d+)$~', (string) $v, $m)) return t('league_placement', $m[1], $m[2]);
    switch (STAT_DEFS[$key][2] ?? 'n') {
        case 'n':
            return fmt_num(round((float) $v));
        case 'd1':
            return fmt_num($v, 1);
        case 'd2':
            return number_format((float) $v, 2, '.', ' ');
        case 'pct':
            return number_format((float) $v, 1, '.', ' ') . '%';
        case 'dur':
            return (float) $v > 0 ? fmt_hours($v) : '-';
        case 'sec':
            return (float) $v > 0 ? number_format((float) $v, 2, '.', ' ') . ' s' : '-';
        case 'm':
            return (float) $v > 0 ? number_format((float) $v, 1, '.', ' ') . ' m' : '-';
        case 'km':
            return number_format((float) $v, 1, '.', ' ') . ' km';
        case 'date':
            return fmt_date(str_replace('T', ' ', (string) $v), false);
        default:
            return (string) $v;
    }
}

// the figures a list may be ordered by: a league or a title is a text, in the order of its letters it says nothing
function stat_sorts(array $cols): array
{
    return array_values(array_filter($cols, static fn(string $k): bool => STAT_DEFS[$k][2] !== 'text'));
}

// one page of the list: [rows, total, offset, pages, page]; a row has id, sid (its server), name and the
// figures $cols, and on one server its place in the game's ranking (0: hidden there after a long absence). $all: every
// server's players added up (by the SteamID, else each account apart). $fought: on one server, only those with a kill or
// a death
function stats_list(array $cols, string $sort, bool $asc, string $find, bool $all, int $sid, int $page, array $stack = [], bool $fought = false): array
{
    $sel = [];
    foreach ($cols as $k) {
        $sel[] = ($all ? stat_sql_all($k) : stat_sql($k)) . ' AS `' . $k . '`';
    }
    $where = stats_scope($all) . ($fought ? ' AND (p.kills > 0 OR p.deaths > 0)' : '');
    $args = $all ? [] : [$sid];
    $having = '';
    if ($find !== '') {
        // by the names the accounts had before too (lib/player_names.php)
        $old = [];
        foreach (accounts_by_old_name($all ? array_keys(selected_servers()) : [$sid], $find) as $s => $list) {
            foreach (array_keys($list) as $id) $old[] = "'" . (int) $s . ':' . (int) $id . "'";
        }
        $named = 'p.name LIKE ?' . ($old ? " OR CONCAT(p.server_id, ':', p.profile_id) IN (" . implode(',', $old) . ')' : '');
        if ($all) $having = " HAVING MAX($named) = 1";
        else $where .= " AND ($named)";
        $args[] = like($find);
    }
    // the figure sorted by; a figure made of others puts the players with too little of it behind, a
    // figure where 0 means none (a distance, the fastest cap) too
    $order = [];
    foreach ($stack ?: [$sort => $asc ? 'asc' : 'desc'] as $key=>$dir) {
        if ($key === 'player') {
            $order[] = 'name '.($dir === 'asc' ? 'ASC' : 'DESC');
            continue;
        }
        $by = $all ? stat_sql_all($key) : stat_sql($key);
        if (STAT_DEFS[$key][0] === 'x') {
            $order[] = '(' . strtr(STAT_CALC[$key][1], stat_refs($all)) . ') DESC';
        }
        if (in_array(STAT_DEFS[$key][1], ['min', 'avg'], true) || in_array(STAT_DEFS[$key][2], ['m', 'sec'], true)) {
            $by = "NULLIF($by, 0)";
        }
        $order[] = "($by IS NULL)";
        $order[] = $by . ($dir === 'asc' ? ' ASC' : ' DESC');
    }
    $ranked = !$all && has_column('zs_players', 'rank_pos');
    // by points alone: the order of the game's own ranking
    if ($ranked && ($stack ?: [$sort => $asc ? 'asc' : 'desc']) === ['points' => 'desc']) $order = ['(p.rank_pos = 0)', 'p.rank_pos'];
    $key = $all ? stats_account_key() : '';
    $count = $all ? "COUNT(DISTINCT $key)" : 'COUNT(*)';
    $countQuery = $having === '' ? "SELECT $count FROM zs_players p WHERE $where"
        : "SELECT COUNT(*) FROM (SELECT 1 FROM zs_players p WHERE $where GROUP BY $key$having) accounts";
    $total = (int) val($countQuery, $args);
    [$off, $pages, $page, $per] = paging($total, $page);
    if ($all) {
        $rows = rows("SELECT $key AS account_key, SUBSTRING_INDEX(GROUP_CONCAT(CONCAT(p.server_id, ':', p.profile_id) ORDER BY p.last_seen DESC, p.server_id, p.profile_id), ',', 1) who, "
            . "SUBSTRING_INDEX(GROUP_CONCAT(p.name ORDER BY p.last_seen DESC, p.server_id, p.profile_id SEPARATOR '\\n'), '\\n', 1) name, COUNT(*) servers, "
            . implode(', ', $sel) . " FROM zs_players p WHERE $where GROUP BY $key$having ORDER BY " . implode(', ', $order)
            . ', SUM(p.points) DESC, who LIMIT ?, ?', array_merge($args, [$off, $per]));
        foreach ($rows as &$r) {
            $who = explode(':', (string) $r['who']);
            $r['sid'] = (int) $who[0];
            $r['id'] = (int) ($who[1] ?? 0);
        }
        unset($r);
    } else {
        $rows = rows('SELECT p.profile_id id, p.server_id sid, p.name, ' . ($ranked ? 'p.rank_pos place, ' : '') . implode(', ', $sel) . " FROM zs_players p WHERE $where ORDER BY "
            . implode(', ', $order) . ', p.points DESC, p.profile_id LIMIT ?, ?', array_merge($args, [$off, $per]));
    }
    return [$rows, $total, $off, $pages, $page];
}

// the figures of one player's row: the columns, the record of the JSON and the ones made of them
function stats_of_player(array $p): array
{
    $j = json_decode((string) ($p['data'] ?? ''), true);
    $j = is_array($j) ? $j : [];
    $v = [];
    foreach (STAT_DEFS as $k => [$src]) {
        if ($src === 'c') {
            $v[$k] = $p[$k] ?? null;
        } elseif ($src === 'j') {
            $v[$k] = isset($j[$k]) && !is_array($j[$k]) ? $j[$k] : null;
        }
    }
    $kills = (float) $v['kills'];
    $deaths = (float) $v['deaths'];
    $v['kd'] = $kills + $deaths > 0 ? $kills / max($deaths, 1) : null;
    $v['acc'] = (float) $v['shots'] > 0 ? 100 * (float) $v['hits'] / (float) $v['shots'] : null;
    $v['hs'] = (float) $v['hits'] > 0 ? 100 * (float) $v['headshots'] / (float) $v['hits'] : null;
    foreach (['kills','assists'] as $counter) {
        $v[$counter.'_hour'] = $v['playtime_sec'] > 0 && $v[$counter] !== null ? 3600*$v[$counter]/$v['playtime_sec'] : null;
    }
    $games = (float) $v['wins'] + (float) $v['loses'];
    $v['win_pct'] = $games > 0 ? 100 * (float) $v['wins'] / $games : null;
    return [$v, $j];
}

// the whole record of a map and of the server (zs_maps.data, zs_server.data: FullJson of the library 5.8); [] without it
function map_json(string $map): array
{
    if (!has_table('zs_maps') || !has_column('zs_maps', 'data')) {
        return [];
    }
    $d = val('SELECT data FROM zs_maps WHERE server_id = ? AND name = ? ' . map_row_order(), [server_id(), $map]);
    $j = is_string($d) ? json_decode($d, true) : null;
    return is_array($j) ? $j : [];
}

function server_json(): array
{
    static $memo = null;
    if ($memo === null) {
        $memo = [];
        if (has_table('zs_server') && has_column('zs_server', 'data')) {
            $d = val('SELECT data FROM zs_server WHERE server_id = ?', [server_id()]);
            $j = is_string($d) ? json_decode($d, true) : null;
            $memo = is_array($j) ? $j : [];
        }
    }
    return $memo;
}
