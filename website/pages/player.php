<?php
declare(strict_types=1);

function page_player(): void
{
    $sid = server_id();
    $id = get_int('id');
    $p = null;
    if (has_table('zs_players')) {
        $fields = ['name'];
        foreach (STAT_DEFS as $key => [$source]) {
            if ($source === 'c' && has_column('zs_players', $key)) $fields[] = $key;
        }
        if (has_column('zs_players', 'data')) $fields[] = 'data';
        $p = row('SELECT ' . implode(', ', $fields) . ' FROM zs_players WHERE server_id = ? AND profile_id = ?', [$sid, $id]);
    }
    $name = $p['name'] ?? (names_for([$id])[$id] ?? null);
    if ($name === null) {
        page_error(404, t('no_player'));
        return;
    }
    // 7.5.0: what to hear of the player (the dialog of the button "Follow", or its page without JavaScript)
    if (get_str('op', 8) === 'follow') {
        follow_page($sid, $id, (string) $name);
        return;
    }
    // 7.5.0: the stars of a player (lib/social.php); a player who does not take them answers so (a page opened before)
    if (rating_kind_open('player', $sid)) rating_post('player', (string) $id, ['s'=>$sid, 'p'=>'player', 'id'=>$id], (string) $name);
    // the whole list of favourites or ratings of the profile's account (lib/community.php)
    $list = get_str('list', 10);
    // 7.9.0: every name the player played under, by pages
    if ($list === 'names') {
        player_names_page($sid, $id, (string) $name, $p);
        return;
    }
    if ($list !== '' && community_ready() && community_profile_list($sid, $id, $name, $list)) return;
    page_head($name, 'players', t('stats') . ' · ' . $name . ' · ' . server_name(), ['p'=>'player', 'id'=>$id]);
    // 7.5.0: the parts its member hides from the others (the member and the admins see them, with a note)
    [$hide, $hidden] = community_profile_hidden($sid, $id);
    if (server_mode() === 'climb') {
        echo player_head(player_name_row('<h1>'.h($name).' <span class="dim">#'.$id.'</span></h1>', $sid, $id, (string) $name), isset($hide['activity']) ? '' : player_presence($sid,$id),
            player_rating_box($sid, $id, (string) $name));
        player_hidden_note($hide, $hidden);
        // 7.5.0: the admin's reset of the player (lib/server_ops.php)
        if ($p !== null) echo player_reset_action($sid, $id, (string) $name);
        $details = json_decode($p['data'] ?? 'null',true);
        // 7.9.0: the time on the server and the first visit too, as the profiles of the other servers show them
        $lead = $p ? [t('time_climbed')=>isset($details['climb_sec']) ? fmt_hours($details['climb_sec']) : '–',
            t('play_time')=>isset($p['playtime_sec']) ? fmt_hours($p['playtime_sec']) : '–',
            t('st_first_seen')=>is_array($details) && isset($details['first_seen']) ? stat_fmt('first_seen', $details['first_seen']) : '–',
            t('last_seen')=>fmt_date($p['last_seen'] ?? null, false)] : [];
        // 7.7.0 (audit WWW-21): the time climbed is play time too (the activity)
        if (isset($hide['activity'])) $lead = [];
        if (isset($hide['climb'])) {
            unset($lead[t('time_climbed')]);
            if ($lead) echo stat_tiles($lead);
        } elseif (climb_ready()) {
            player_climb($id, $lead);
            player_climb_maps($id,$name);
        } elseif ($lead) echo stat_tiles($lead);
        if ($p !== null) player_profile_extras(is_array($details) ? $details : [], $hide, $sid, $id);
        if (!isset($hide['uploads'])) player_uploads($sid, $id);
        if (!isset($hide['lists'])) player_lists($sid, $id);
        community_profile_sections($sid, $id);
        player_fav_lists($sid, $id);
        page_foot();
        return;
    }
    [$v, $j] = $p !== null ? stats_of_player($p) : [[], []];
    $marks = '';
    foreach (['tier', 'league'] as $k) {
        if (isset($v[$k]) && is_string($v[$k]) && $v[$k] !== '') {
            $marks .= ' <span class="badge info">' . h(stat_fmt($k, $v[$k])) . '</span>';
        }
    }
    echo player_head(player_name_row('<h1>' . h($name) . ' <span class="dim">#' . $id . '</span>' . $marks . '</h1>', $sid, $id, (string) $name),
        isset($hide['activity']) ? '' : player_presence($sid,$id),
        player_rating_box($sid, $id, (string) $name));
    player_hidden_note($hide, $hidden);
    if ($p !== null) echo player_reset_action($sid, $id, (string) $name);
    $sections = [];
    if ($p !== null && !isset($hide['stats'])) $sections['combat'] = t('grp_general');
    if (!empty($j['weapons']) && !isset($hide['weapons'])) $sections['weapons'] = t('weapons');
    if (!isset($hide['stats']) && !isset($hide['activity']) && array_filter((array) ($j['periods'] ?? []), fn($period) => is_array($period) && !empty($period['current']))) {
        $sections['periods'] = t('periods_title');
    }
    if (!isset($hide['achievements']) && array_filter((array) ($j['achievements'] ?? []), 'is_string')) $sections['achievements'] = t('achievements');
    if (!isset($hide['maps'])) $sections['player-maps'] = t('player_map_results');
    $showClimb = server_mode() === 'mixed' && climb_ready() && !isset($hide['climb']);
    // 7.12.0: the card of the fight log, gone for the others when he hides his statistics or his activity (PLAN.md 9.10)
    $showFights = !isset($hide['stats']) && !isset($hide['activity']) && fl_on($sid);
    if ($showFights) $sections['fights'] = t('fl_card_title');
    if ($showClimb) $sections['climb'] = t('climb');
    echo '<nav class="filters" aria-label="' . h(t('profile_sections')) . '">';
    foreach ($sections as $anchor => $label) {
        echo '<a class="chip" href="#' . $anchor . '">' . h($label) . '</a>';
    }
    echo '</nav>';
    if ($p !== null && isset($hide['stats'])) {
        // the statistics hidden: the parts the member shows stay (the weapons, the names, the achievements)
        if (!isset($hide['activity'])) echo stat_tiles([t('last_seen') => fmt_date($p['last_seen'] ?? null, false)]);
        player_stats($v, $j, $hide, $id);
    } elseif ($p !== null) {
        $tiles = [
            t('rank') => (int) ($p['rank_pos'] ?? 0) > 0 ? '#' . (int) $p['rank_pos'] : '–', t('points') => isset($p['points']) ? fmt_num($p['points']) : '–',
            t('st_kd') => stat_fmt('kd', $v['kd']), t('st_acc') => stat_fmt('acc', $v['acc']),
            t('play_time') => isset($p['playtime_sec']) ? fmt_hours($p['playtime_sec']) : '–', t('last_seen') => fmt_date($p['last_seen'] ?? null, false),
        ];
        if (isset($hide['activity'])) unset($tiles[t('play_time')], $tiles[t('last_seen')]);
        echo stat_tiles($tiles);
        player_standing($sid, $id, isset($hide['activity']));
        echo '<div id="combat" tabindex="-1">';
        player_stats($v, $j, $hide, $id);
        echo '</div>';
    } elseif (has_table('zs_players')) {
        echo '<div class="note">' . h(t('player_none')) . '</div>';
    }
    if (!isset($hide['maps'])) player_map_results($id, isset($hide['activity']));
    if ($showFights) {
        require_once __DIR__ . '/fights.php';
        fl_profile_card($sid, $id);
    }
    if ($showClimb) {
        echo '<section id="climb"><h2>' . h(t('climb')) . '</h2>';
        player_climb($id);
        player_climb_maps($id, $name);
        echo '</section>';
    }
    if (!isset($hide['uploads'])) player_uploads($sid, $id);
    if (!isset($hide['lists'])) player_lists($sid, $id);
    community_profile_sections($sid, $id);
    player_fav_lists($sid, $id);
    page_foot();
}

// 7.5.0: what the profile's member hides from the others, for the member and the admins who still see it
function player_hidden_note(array $hide, array $hidden): void
{
    if (!$hidden || $hide) return;
    $names = array_map(static fn(string $part): string => t('part_' . $part), array_keys($hidden));
    echo '<p class="note profile-hidden-note">' . site_icon('hidden') . ' ' . h(t('privacy_hidden_note', implode(', ', $names))) . '</p>';
}

// 7.5.0: the maps the profile's member sent (lib/uploads.php), on every server, the newest first
function player_uploads(int $sid, int $id): void
{
    $owner = community_profile_owner($sid, $id);
    if ($owner === null) return;
    // the member's maps on every server: the member is the same on each, like on the account page; the refused ones
    // are on that page only
    [$packages, $counts, $more] = uploads_of($owner, 0, 30, true);
    if (!$packages) return;
    echo '<section class="card flush" id="uploads"><h2 class="pad">' . site_icon('upload') . h(t('up_title')) . ' <span class="dim">'
        . fmt_num(array_sum($counts)) . '</span></h2>' . ($more ? '<p class="dim small pad-x">' . h(t('up_newest_only', fmt_num(count($packages)))) . '</p>' : '')
        . uploads_summary($counts) . uploads_table($packages, count(registered_servers()) > 1) . '</section>';
}

// 7.5.0: the public lists of maps of the profile's member on this server (lib/lists.php), the most pinned first,
// and the way to all of them in the directory
function player_lists(int $sid, int $id): void
{
    if (!lists_on()) return;
    $owner = community_profile_owner($sid, $id);
    $member = $owner !== null ? community_member_by_owner($owner) : null;
    if ($member === null) return;
    [$list, $total] = lists_find(['servers'=>[$sid], 'by'=>(int) $member['id'], 'sort'=>'popular', 'page'=>1, 'per'=>12]);
    if (!$list) return;
    $name = trim((string) $member['display']);
    echo '<section class="card" id="lists"><h2>' . site_icon('lists') . h(t('ml_title')) . ' <span class="dim">' . fmt_num($total) . '</span></h2>'
        . lists_cards($list, false, false, false)
        . ($total > count($list) ? '<p class="small ml-more"><a href="' . h(url(['s'=>$sid, 'p'=>'lists', 'by'=>(int) $member['id']])) . '">'
            . h($name !== '' ? t('ml_profile_all', $name) : t('ml_profile_all_anon')) . '</a></p>' : '') . '</section>';
}

// 7.5.0: the name of the player and its presence, with the stars of the player beside them when there are some
function player_head(string $title, string $presence, string $rating): string
{
    if ($rating === '') return $title . $presence;
    return '<div class="player-head has-rating"><div class="player-head-main">' . $title . $presence . '</div>' . $rating . '</div>';
}

// 7.5.0: the name of the player with the button "Follow" beside it (lib/follows.php)
function player_name_row(string $h1, int $sid, int $id, string $name): string
{
    // 7.6.0: beside it the friendship, the message and the block (lib/people.php)
    $follow = follow_button($sid, $id, $name) . people_profile_buttons($sid, $id) . panel_antifake_button($sid, $id);
    // 7.12.4: the group of buttons of the title row at its end (app.js puts the switch of the seconds there)
    return $follow === '' ? page_title($h1) : '<div class="player-name-row">' . $h1 . $follow . head_tools() . '</div>';
}

// 7.5.0: the stars of a player (lib/social.php): on the servers of Admin -> Community, for a member who takes them
// (rate_me). On the own profile the member sees them without the buttons and with the switch; while they are off,
// the switch alone (the others see nothing, and the ratings given before stay hidden, not deleted).
function player_rating_box(int $sid, int $id, string $name): string
{
    if (!rating_kind_open('player', $sid)) return '';
    $owner = community_profile_owner($sid, $id);
    if ($owner === null) return '';
    $viewer = community_viewer();
    $own = $viewer !== null && rating_kind_own($viewer, 'player', $sid, (string) $id);
    $on = member_switch($owner, 'rate_me', false);
    if (!$on && !$own) return '';
    $switch = '';
    if ($own) {
        $switch = '<form method="post" class="player-rate-switch" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="rate_me"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">'
            . '<input type="hidden" name="back" value="' . h(community_here()) . '">'
            . '<button type="submit" class="' . ($on ? 'link small' : 'btn small') . '">' . h(t($on ? 'rate_me_turn_off' : 'rate_me_turn_on')) . '</button></form>';
    }
    if (!$on) {
        return '<div class="tile map-rating-tile player-rate-off"><div class="tl">' . h(t('stars_player_tile')) . '</div>'
            . '<p class="dim small">' . h(t('rate_me_off_note')) . '</p>' . $switch . '</div>';
    }
    $widget = rating_widget('player', (string) $id, ['s'=>$sid, 'p'=>'player', 'id'=>$id], '', $name);
    if ($widget === '') return '';
    return '<div class="tile map-rating-tile"><div class="tl">' . h(t('stars_player_tile')) . '</div>' . $widget . $switch . '</div>';
}

// 7.5.0: the favourite lists of the profile's member on this server (the others' public lists it gave a heart), seen
// as its favourite maps are (fav_visibility); the way to all of them in the directory
function player_fav_lists(int $sid, int $id): void
{
    if (!lists_on()) return;
    $owner = community_profile_owner($sid, $id);
    $member = $owner !== null ? community_member_by_owner($owner) : null;
    if ($member === null || !community_may_view($member, 'fav')) return;
    [$list, $total] = lists_find(['servers'=>[$sid], 'pinned'=>(string) $member['owner_hex'], 'sort'=>'popular', 'page'=>1, 'per'=>12]);
    if (!$list) return;
    $own = ($v = community_viewer()) !== null && hash_equals(strtolower((string) $member['owner_hex']), $v['owner']);
    echo '<section class="card" id="favourite-lists"><h2>' . site_icon('heart') . h(t('ml_fav_lists')) . ' <span class="dim">' . fmt_num($total) . '</span></h2>'
        . ($own ? '<p class="dim small">' . h(t('list_seen_by', community_visibility_label(community_visibility($member, 'fav')))) . '</p>' : '')
        . lists_cards($list, false)
        . ($total > count($list) ? '<p class="small ml-more"><a href="' . h(url(['s'=>$sid, 'p'=>'lists', 'fav'=>(int) $member['id']])) . '">'
            . h(t('ml_profile_favs_all', fmt_num($total))) . '</a></p>' : '') . '</section>';
}

// 7.4.0: where the player stands among the players of the server, by the figures of the players' list and with
// its thresholds (STAT_CALC; kills per hour from half an hour of play): the share of the other players with
// enough data and a lower figure. A figure shows once STANDING_MIN_PLAYERS others have enough data for it.
const STANDING_KEYS = ['kd', 'acc', 'hs', 'kills_hour', 'win_pct'];
const STANDING_MIN_PLAYERS = 10;
// 7.5.0: the figures of the statistics that tell when and how long the member plays, left out while the member
// hides the activity from the others (the rates per hour with the totals give the play time back; the time of the
// climb and of the season are play time too)
const ACTIVITY_KEYS = ['days_played', 'playtime_sec', 'alive_sec', 'dead_sec', 'spectator_sec', 'first_seen', 'last_seen',
    'kills_hour', 'assists_hour', 'climb_sec', 'season_time_sec'];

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

// rank_pos comes from the game. Members of a COOP squad share its place.
function player_podium(array $accounts, array $link): void
{
    $parts = $args = [];
    foreach ($accounts as $sid=>$ids) {
        foreach ($ids as $id) {
            $parts[] = '(server_id=? AND account_id=?)';
            array_push($args, $sid, $id);
        }
    }
    if (!$parts) return;
    $where = ' FROM zs_climb_times WHERE rank_pos BETWEEN 1 AND 3 AND best_ticks>0 AND ('.implode(' OR ',$parts).')';
    $total = (int)val('SELECT COUNT(*)'.$where,$args);
    echo '<section class="card" id="podium"><h2>'.site_icon('medal') . h(t('podium_maps')).'</h2>';
    if (!$total) {
        echo '<p class="dim">'.h(t('podium_empty')).'</p></section>';
        return;
    }
    [$off,$pages,$page,$per] = paging($total,get_int('podium',1),12);
    // 7.6.1: the heads sort the whole list (podorder), as the other tables of the profile
    $cols = ['pos'=>'rank_pos', 'map'=>'map_name', 'mode'=>'climb_mode', 'time'=>'best_ticks'] + (all_servers_view() ? ['server'=>'server_id'] : []);
    $order = table_order($cols, 'podorder');
    $times = rows('SELECT server_id,map_name,climb_mode,rank_pos,best_ticks,status'.$where
        .' ORDER BY '.table_order_sql($order, $cols, 'rank_pos,map_name,climb_mode,server_id,account_id').' LIMIT ?,?',array_merge($args,[$off,$per]));
    echo '<div class="scroll"><table class="list stack-sm"><thead><tr>';
    foreach (['pos'=>'#', 'map'=>t('map'), 'mode'=>t('mode'), 'time'=>t('time'), 'server'=>t('nav_server')] as $key=>$label) {
        if (isset($cols[$key])) echo order_header($key, $label, $order, $link, '', 'podium', 'podorder');
    }
    echo '</tr></thead><tbody>';
    foreach ($times as $r) {
        $sid=(int)$r['server_id'];
        echo '<tr><td class="pos cell-rank p'.(int)$r['rank_pos'].'">'.(int)$r['rank_pos'].'</td><td class="cell-main">'.map_cell($r['map_name'],'xs',$sid,$r['climb_mode']).'</td><td>'.h(mode_name($r['climb_mode'])).'</td><td>'.h(fmt_ticks($r['best_ticks']))
            .($r['status']==='approved' ? '' : ' '.status_badge($r['status'])).'</td>';
        if (all_servers_view()) echo '<td>'.h(cfg('servers')[$sid]).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>'.pager($page,$pages,$link + ['podorder'=>order_param($order)],'podium','podium').'</section>';
}

function player_map_results(int $id, bool $noActivity = false): void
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
    echo '<div class="scroll"><table class="list"><thead><tr>'.order_header('map',t('map'),$order,$params,'','player-maps','maporder');
    foreach ($columns as $key=>$label) echo order_header($key,t($label),$order,$params,'r','player-maps','maporder');
    echo '</tr></thead><tbody>';
    foreach ($list as $r) {
        echo '<tr><td>' . map_link($r['map_name']) . '</td>';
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
// $hide (7.5.0): the parts the profile's member hides from this visitor (community_profile_hidden); with the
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
        // 7.7.0 (audit WWW-21): the time of each weapon adds up to the play time: it goes with the activity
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
    // the special weapons: used (thrown, shot, time), on enemies, on teammates, on himself, from teammates
    $sw = [
        'sw_knives' => [$j['knives'] ?? [], 'throws', 'throw_hits', 'throw_hits_friends', 'throw_hits_self', 'throw_hits_by_friends'],
        'sw_stabs' => [$j['knives'] ?? [], '', 'stabs', 'stabs_friendly', '', 'stabs_by_friendly'],
        // (the time of the chainsaw goes with the activity, as the time of the weapons: 7.7.0, audit WWW-21)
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
    // the names played under (7.9.0: the most played here, every name on a page of its own)
    if (is_array($j['names'] ?? null) && $j['names']) player_names_card($j['names'], $noActivity, server_id(), $id);
    player_achievement_cards($j);
}

// the names of a profile's record (data.names) on the card of the profile and on the page of every name
const PROFILE_NAMES_CARD = 10;
const PROFILE_NAMES_MAX = 30;       // the library sends no more, the ones used longest (NAMES_MAX in zs_export.pas)
const PROFILE_NAMES_PAGE = 25;
const PLAYER_NAME_COLUMNS = ['name' => 'name', 'time' => 'time', 'joins' => 'joins', 'first' => 'first', 'last' => 'last'];

// the names of the record, each with its time, joins and first and last use ('' when the record has none)
function player_names_rows(array $names): array
{
    $out = [];
    foreach ($names as $x) {
        if (!is_array($x) || !is_string($x['name'] ?? null) || $x['name'] === '') continue;
        $first = $x['first'] ?? '';
        $last = $x['last'] ?? '';
        $out[] = ['name' => $x['name'], 'time' => max(0, (int) ($x['time_sec'] ?? 0)), 'joins' => max(0, (int) ($x['joins'] ?? 0)),
            'first' => is_string($first) ? $first : '', 'last' => is_string($last) ? $last : ''];
    }
    return $out;
}

// the order of the names when nobody chose one: the most played first, then the newest; without the activity
// (hidden by the member) the most joined first, as the time would tell the activity
function player_names_default_order(bool $noActivity): array
{
    return $noActivity ? ['joins' => 'desc', 'name' => 'asc'] : ['time' => 'desc', 'last' => 'desc'];
}

// $sort: [order, params] for the page of every name (its heads sort on the server); null = the card, sorted in the browser
function player_names_table(array $rows, bool $noActivity, ?array $sort = null): string
{
    $head = static function (string $key, string $label, string $class = '') use ($sort): string {
        return $sort === null ? '<th' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . h($label) . '</th>'
            : order_header($key, $label, $sort[0], $sort[1], $class, 'names');
    };
    $html = '<div class="scroll"><table class="list' . ($sort === null ? ' sortable' : '') . '"><thead><tr>' . $head('name', t('name'))
        . ($noActivity ? $head('joins', t('joins'), 'r') : $head('time', t('st_playtime_sec'), 'r') . $head('joins', t('joins'), 'r')
            . $head('first', t('first_used'), 'r') . $head('last', t('last_used'), 'r'))
        . '</tr></thead><tbody>';
    foreach ($rows as $x) {
        if ($noActivity) {
            $html .= '<tr><td>' . h($x['name']) . '</td><td class="r">' . fmt_num($x['joins']) . '</td></tr>';
            continue;
        }
        $html .= '<tr><td>' . h($x['name']) . '</td><td class="r" data-v="' . $x['time'] . '">' . h(fmt_hours($x['time'])) . '</td><td class="r">'
            . fmt_num($x['joins']) . '</td><td class="r dim nowrap" data-v="' . h($x['first']) . '">'
            . h(stat_fmt('first_seen', $x['first'] === '' ? null : $x['first'])) . '</td><td class="r dim nowrap" data-v="' . h($x['last']) . '">'
            . h(stat_fmt('first_seen', $x['last'] === '' ? null : $x['last'])) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

// what the names are called: "every" only where none can be missing
function player_names_words(int $total): string
{
    return $total >= PROFILE_NAMES_MAX ? t('names_most', fmt_num($total)) : t('names_all', fmt_num($total));
}

// the card of the profile: the PROFILE_NAMES_CARD names played most, and a link to the others when there are more
function player_names_card(array $names, bool $noActivity, int $sid, int $id): void
{
    $rows = player_names_rows($names);
    if (!$rows) return;
    $total = count($rows);
    $rows = array_slice(array_values(ordered_records($rows, player_names_default_order($noActivity), PLAYER_NAME_COLUMNS)), 0, PROFILE_NAMES_CARD);
    echo '<section class="card flush" id="names"><h2 class="pad">' . site_icon('players') . h(t('names_title')) . ' <span class="dim">('
        . fmt_num($total) . ')</span></h2>' . player_names_table($rows, $noActivity)
        . ($total > count($rows) && $id > 0 ? '<p class="small ml-more pad"><a href="' . h(url(['s' => $sid, 'p' => 'player', 'id' => $id, 'list' => 'names']))
            . '">' . h(player_names_words($total)) . '</a></p>' : '')
        . '</section>';
}

// ?p=player&id=N&list=names: every name, sorted by a head of the table and PROFILE_NAMES_PAGE to a page
function player_names_page(int $sid, int $id, string $name, ?array $p): void
{
    header('X-Robots-Tag: noindex, nofollow');
    page_head(t('names_title') . ' · ' . $name, 'players');
    echo '<p class="crumbs"><a href="' . h(url(['s' => $sid, 'p' => 'player', 'id' => $id])) . '">' . site_icon('prev') . h($name) . '</a></p>'
        . '<h1>' . site_icon('players') . h(t('names_title')) . ' <span class="dim">' . h($name) . '</span></h1>';
    [$hide] = community_profile_hidden($sid, $id);
    $j = json_decode((string) ($p['data'] ?? ''), true);
    $rows = isset($hide['names']) || !is_array($j) || !is_array($j['names'] ?? null) ? [] : player_names_rows($j['names']);
    if (!$rows) {
        echo '<section class="card"><p class="dim">' . h(t(isset($hide['names']) ? 'list_hidden' : 'names_none')) . '</p></section>';
        page_foot();
        return;
    }
    $noActivity = isset($hide['activity']);
    $columns = $noActivity ? ['name' => 'name', 'joins' => 'joins'] : PLAYER_NAME_COLUMNS;
    $order = table_order($columns);
    $params = ['s' => $sid, 'p' => 'player', 'id' => $id, 'list' => 'names'];
    $rows = array_values(ordered_records($rows, $order ?: player_names_default_order($noActivity), $columns));
    [$offset, $pages, $page] = paging(count($rows), get_int('page'), PROFILE_NAMES_PAGE);
    echo '<section class="card flush" id="names"><h2 class="pad">' . h(player_names_words(count($rows))) . '</h2>'
        . player_names_table(array_slice($rows, $offset, PROFILE_NAMES_PAGE), $noActivity, [$order, $params])
        . pager($page, $pages, $params + ($order ? ['order' => order_param($order)] : []), 'names') . '</section>';
    page_foot();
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

// 7.9.0: what a climb profile shows of the profiles of the other servers: the names played under and the
// achievements, the parts the member hides left out (as player_stats leaves them out)
function player_profile_extras(array $j, array $hide, int $sid, int $id): void
{
    if (!isset($hide['names']) && is_array($j['names'] ?? null) && $j['names']) player_names_card($j['names'], isset($hide['activity']), $sid, $id);
    if (!isset($hide['achievements'])) player_achievement_cards($j);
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

function player_climb_maps(int $id, string $name): void
{
    $view = get_str('view', 8);
    $mode = mode_of(get_str('mode', 8));
    $other = get_int('other');
    $base = ['p' => 'player', 'id' => $id, 's' => server_id()];
    echo '<details class="card" id="climb-maps"' . ($view === 'maps' ? ' open' : '') . '><summary>' . h(t('climb_map_tools')) . '</summary>';
    echo '<form class="filters" method="get" action="' . h(base_path() . 'index.php#climb-maps') . '">';
    foreach ($base + ['view' => 'maps'] as $key => $value) {
        echo '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
    }
    $modes = modes_used(server_id(), $mode);
    if (count($modes) > 1) {
        echo '<label>' . h(t('mode')) . ' <select name="mode">';
        foreach ($modes as $m) echo '<option value="' . h($m) . '"' . ($mode === $m ? ' selected' : '') . '>' . h(mode_name($m)) . '</option>';
        echo '</select></label> ';
    }
    echo '<label>' . h(t('compare_player_id')) . ' <input name="other" type="number" min="1" value="'
        . ($other > 0 ? $other : '') . '"></label> <button>' . h(t('show_maps')) . '</button></form>';
    if ($view !== 'maps') {
        echo '</details>';
        return;
    }
    if ($other > 0) {
        $otherName = names_for([$other])[$other] ?? null;
        if ($other === $id || $otherName === null) {
            echo '<p>' . h(t('other_player_needed')) . '</p></details>';
            return;
        }
        $from = ' FROM zs_climb_times a JOIN zs_climb_times b ON b.server_id = a.server_id AND b.map_name = a.map_name AND b.climb_mode = a.climb_mode'
            . ' WHERE a.server_id = ? AND a.account_id = ? AND b.account_id = ? AND a.climb_mode = ? AND a.approved_ticks > 0 AND b.approved_ticks > 0';
        $args = [server_id(), $id, $other, $mode];
        $select = 'a.map_name, a.approved_ticks own_ticks, b.approved_ticks other_ticks';
        $heading = t('common_pb');
    } else {
        $from = ' FROM ' . climb_maps_sql() . " m WHERE m.server_id = ? AND m.kind <> 'broken' AND (m.kind = 'coop') = ?"
            . ' AND NOT EXISTS (SELECT 1 FROM zs_climb_times a WHERE a.server_id = m.server_id AND a.map_name = m.map_name'
            . ' AND a.account_id = ? AND a.climb_mode = ? AND a.approved_ticks > 0)';
        $args = [server_id(), (int) ($mode === 'coop'), $id, $mode];
        $select = 'm.map_name';
        $heading = t('missing_pb');
    }
    $count = (int) val('SELECT COUNT(*)' . $from, $args);
    [$off, $pages, $page, $per] = paging($count, get_int('cp', 1));
    // 7.6.1: the heads sort the whole list (cmorder): the map, both times and the gap between them
    $cols = $other > 0 ? ['map'=>'a.map_name', 'own'=>'a.approved_ticks', 'other'=>'b.approved_ticks',
        'gap'=>'(CAST(a.approved_ticks AS SIGNED) - CAST(b.approved_ticks AS SIGNED))'] : ['map'=>'m.map_name'];
    $order = table_order($cols, 'cmorder');
    $params = $base + ['view'=>'maps', 'mode'=>$mode, 'other'=>$other];
    $items = rows("SELECT $select" . $from . ' ORDER BY ' . table_order_sql($order, $cols, $other > 0 ? 'a.map_name' : 'm.map_name') . ' LIMIT ?, ?',
        array_merge($args, [$off, $per]));
    echo '<h3>' . h($heading) . '</h3><p>' . h($other > 0 ? t('common_map_count', $count) : t('missing_map_count', mode_name($mode), $count)) . '</p>';
    if ($items) {
        echo '<div class="scroll"><table class="list"><thead><tr>';
        foreach (['map'=>t('map'), 'own'=>$name, 'other'=>(string) ($otherName ?? ''), 'gap'=>t('gap')] as $key => $label) {
            if (isset($cols[$key])) echo order_header($key, $label, $order, $params, '', 'climb-maps', 'cmorder');
        }
        echo '</tr></thead><tbody>';
        foreach ($items as $r) {
            echo '<tr><td><a href="' . h(url(['p'=>'map', 'map'=>$r['map_name'], 'mode'=>$mode])) . '">' . h($r['map_name']) . '</a></td>';
            if ($other > 0) {
                $gap = (int) $r['own_ticks'] - (int) $r['other_ticks'];
                $delta = $gap === 0 ? '0:00.000' : ($gap < 0 ? '−' : '+') . fmt_ticks(abs($gap));
                echo '<td>' . h(fmt_ticks($r['own_ticks'])) . '</td><td>' . h(fmt_ticks($r['other_ticks'])) . '</td><td>' . h($delta) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo pager($page, $pages, $params + ['cmorder'=>order_param($order)], 'climb-maps', 'cp') . '</details>';
}

// 7.4.0: the share of the server's maps the player finished, by difficulty. A finish in any mode counts; the
// broken maps stay out, as in the server's list of maps.
function player_climb_progress(int $sid, int $id): void
{
    $rows = rows('SELECT m.tier_used tier, COUNT(*) total, COUNT(d.map_name) done FROM ' . climb_maps_sql() . ' m LEFT JOIN '
        . '(SELECT DISTINCT map_name FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0) d ON d.map_name = m.map_name'
        . " WHERE m.server_id = ? AND m.kind <> 'broken' GROUP BY m.tier_used ORDER BY m.tier_used", [$sid, $id, $sid]);
    $total = (int) array_sum(array_column($rows, 'total'));
    $done = (int) array_sum(array_column($rows, 'done'));
    if ($done === 0) return;
    echo '<section class="card climb-progress" id="climb-progress"><h2>' . site_icon('finish') . h(t('climb_progress')) . '</h2>'
        . '<p class="dim">' . h(t('climb_progress_sum', fmt_num($done), fmt_num($total), climb_finish_share($done, $total))) . '</p><div class="bars tier-bars">';
    foreach ($rows as $r) {
        $tier = (int) $r['tier'];
        echo '<div class="bar-row t' . $tier . '"><span><span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span></span>'
            . bar_svg((int) $r['done'], (int) $r['total']) . '<span class="bv mono">' . fmt_num($r['done']) . '/' . fmt_num($r['total'])
            . ' <small class="dim">' . climb_finish_share((int) $r['done'], (int) $r['total']) . '</small></span></div>';
    }
    echo '</div></section>';
}

// The maps this player has not finished in any mode, the most played first: those of the rotation, which !randomuncaped
// in the game picks from, or without a known rotation those somebody climbed on. Broken maps stay out, and so do maps for
// a team (coop).
function player_climb_left(int $sid, int $id): array
{
    $key = static fn(array $r): string => mb_strtolower((string) $r['map_name'], 'UTF-8');
    $done = array_map($key, rows('SELECT DISTINCT map_name FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0', [$sid, $id]));
    $maps = [];
    foreach (rows('SELECT map_name, kind, tier_used, runs, finishes, pure_finishers FROM zs_climb_maps WHERE server_id = ?', [$sid]) as $m) $maps[$key($m)] = $m;
    if ($rotation = rotation_index($sid)['maps']) {
        $maps = array_intersect_key($maps, $rotation);
        // the game writes a map down at its first run
        foreach (array_diff_key($rotation, $maps) as $k => [$name]) {
            $maps[$k] = ['map_name' => $name, 'kind' => '', 'tier_used' => 0, 'runs' => 0, 'finishes' => 0, 'pure_finishers' => 0];
        }
    }
    $maps = array_filter(array_diff_key($maps, array_flip($done)), static fn(array $m): bool => !in_array($m['kind'], ['coop', 'broken'], true));
    usort($maps, static fn(array $a, array $b): int => [$b['runs'], $b['pure_finishers'], $a['map_name']] <=> [$a['runs'], $a['pure_finishers'], $b['map_name']]);
    return $maps;
}

function player_climb_todo(int $sid, int $id): void
{
    $maps = player_climb_left($sid, $id);
    echo '<section id="climb-todo" class="card"><h2>' . site_icon('maps') . h(t('climb_todo')) . '</h2>';
    if (!$maps) {
        echo '<p class="dim">' . h(t(rotation_index($sid)['maps'] ? 'climb_todo_done' : 'climb_todo_done_all')) . '</p></section>';
        return;
    }
    echo '<p class="dim">' . h(t('climb_todo_n', count($maps))) . '</p><ul class="todo-maps">';
    foreach (array_slice($maps, 0, 12) as $m) {
        $tier = (int) $m['tier_used'];
        echo '<li>' . map_link($m['map_name']) . ' <span class="tier t' . $tier . '">' . h(tier_name($tier)) . '</span>' . ((int) $m['runs'] > 0
            ? ' <small class="dim" title="' . h(climb_attempt_hint()) . '">' . h(t('finish_share')) . ' ' . climb_finish_share($m['finishes'], $m['runs']) . '</small>' : '') . '</li>';
    }
    echo '</ul><p class="small dim">' . h(t('climb_todo_hint')) . '</p></section>';
}

// a player's climb: the points by mode and the records, every time (a click on a column's head sorts the
// table) and the last runs
function player_climb(int $id, array $lead = []): void
{
    $sid = server_id();
    $historyArgs = [$sid];
    $historyWhere = 'server_id = ? AND ' . run_member_filter($id, $historyArgs, $sid);
    $history = row("SELECT COUNT(*) saved, SUM(status='approved') approved FROM zs_climb_runs WHERE $historyWhere", $historyArgs);
    $total = (int)$history['saved'];
    $tiles = $lead + [t('saved_runs')=>fmt_num($total),t('approved_runs')=>fmt_num($history['approved'] ?? 0)];
    $where = ' FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND best_ticks > 0';
    $args = [$sid, $id];
    // RankedMaps = marked (7.5.0): the first places and the maps of the maps that give points, as in the game and on
    // the list of climbers; the table below keeps every time
    $counted = climb_counted_cond();
    $on = $counted === '' ? '1' : $counted;
    $sums = row("SELECT COUNT(*) entries, COUNT(DISTINCT CASE WHEN $on THEN map_name END) maps, SUM(rank_pos = 1 AND $on) firsts,
        SUM(CASE WHEN climb_mode = 'pure' THEN points END) pure,
        SUM(CASE WHEN climb_mode = 'save' THEN points END) save,
        SUM(CASE WHEN climb_mode = 'coop' THEN points END) coop" . $where, $args);
    $entries = (int) $sums['entries'];
    if ($entries > 0) {
        foreach (MODES as $md) {
            if ($sums[$md] !== null) $tiles[t('points') . ' ' . mode_name($md)] = fmt_num($sums[$md], 1);
        }
        $tiles[t('profile_first_places')] = fmt_num($sums['firsts']);
    }
    // 7.5.0: the maps finished (in any mode) of the maps tried, each map once: more attempts change nothing
    $tried = (int) val('SELECT COUNT(DISTINCT map_name) FROM zs_climb_times WHERE server_id = ? AND account_id = ? AND (runs > 0 OR best_ticks > 0)'
        . ($counted === '' ? '' : ' AND ' . $counted), $args);
    if ($tried > 0) $tiles[t('maps_done_tried')] = climb_share_tile((int) ($sums['maps'] ?? 0), max($tried, (int) ($sums['maps'] ?? 0)),
        t($counted === '' ? 'maps_done_tried_detail' : 'maps_done_tried_detail_marked'));
    elseif ($entries > 0) $tiles[t('maps')] = fmt_num($sums['maps']);
    echo stat_tiles($tiles);
    player_climb_progress($sid, $id);
    player_podium([$sid=>[$id]], ['p'=>'player','id'=>$id]);
    if ($entries > 0) {
        $cols = ['map' => 'map_name', 'mode' => 'climb_mode', 'time' => 'best_ticks', 'place' => 'rank_pos',
            'points' => 'points', 'finishes' => 'finishes', 'date' => 'best_date'];
        $sort = get_str('pbsort', 10);
        if (!isset($cols[$sort])) $sort = 'date';
        $dir = get_str('pbdir', 4);
        $descending = $dir === 'desc' || ($dir !== 'asc' && $sort === 'date');
        $order = ($sort === 'place' ? '(rank_pos = 0), ' : '') . $cols[$sort] . ($descending ? ' DESC' : ' ASC');
        [$off, $pages, $page, $per] = paging($entries, get_int('pbpage', 1));
        // 7.5.0: does the map give points (a badge where it differs from the rule of the server)
        $scores = climb_scores_known() ? ', (SELECT m.scores FROM zs_climb_maps m WHERE m.server_id = zs_climb_times.server_id AND m.map_name = zs_climb_times.map_name) scores' : '';
        $times = rows('SELECT map_name, climb_mode, best_run, best_ticks, best_ms, rank_pos, points, finishes, runs, status, best_date' . $scores
            . $where . " ORDER BY $order, best_run DESC, map_name, climb_mode LIMIT ?, ?", array_merge($args, [$off, $per]));
        $base = ['p'=>'player', 'id'=>$id, 'runpage'=>get_int('runpage',1), 'order'=>order_param(table_order(RUN_COLUMNS))];
        echo '<section id="climb-pbs" class="card flush"><h2 class="pad">' . site_icon('timer') . h(t('climb_times')) . '</h2><div class="scroll"><table class="list stack-sm'
            . ($pages > 1 ? '' : ' sortable') . '"><thead><tr>';
        foreach ($cols as $key => $column) {
            $label = h(t($key));
            $active = $key === $sort;
            $aria = $active ? ' aria-sort="' . ($descending ? 'descending' : 'ascending') . '"' : '';
            if ($pages > 1) {
                $desc = $active ? !$descending : in_array($key, ['points', 'finishes', 'date'], true);
                $address = url($base + ['pbsort'=>$key, 'pbdir'=>$desc ? 'desc' : 'asc']) . '#climb-pbs';
                $label = '<a href="' . h($address) . '"' . ($active ? ' class="on ' . ($descending ? 'desc' : 'asc') . '"' : '') . '>' . $label . '</a>';
            }
            echo '<th scope="col"' . $aria . (!in_array($key, ['map','mode'], true) ? ' class="r"' : '') . '>' . $label . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($times as $r) {
            $time = (int) $r['best_run'] > 0 ? run_link((int) $r['best_run'], fmt_ms($r['best_ms'])) : h(fmt_ms($r['best_ms']));
            $place = (int) $r['rank_pos'];
            echo '<tr><td class="cell-main" data-v="' . h(strtolower($r['map_name'])) . '">' . map_cell($r['map_name']) . climb_points_badge($r['scores'] ?? null, true) . '</td><td><span class="mode">'
                . h(mode_name($r['climb_mode'])) . '</span></td><td class="r mono" data-v="' . (int) $r['best_ms'] . '">' . $time
                . ($r['status'] !== 'approved' ? ' ' . status_badge($r['status']) : '') . '</td><td class="r pos p' . $place . '" data-v="'
                . ($place > 0 ? $place : 99999) . '">' . ($place > 0 ? $place : '-') . '</td><td class="r mono" data-v="' . (float) $r['points'] . '">'
                . h(fmt_num($r['points'], 1)) . '</td><td class="r" data-v="' . (int) $r['finishes'] . '">' . (int) $r['finishes']
                . '<span class="dim">/' . (int) $r['runs'] . '</span></td><td class="r dim" data-v="' . h((string) $r['best_date']) . '">'
                . h(fmt_date($r['best_date'])) . '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($page, $pages, $base + ['pbsort'=>$sort, 'pbdir'=>$descending ? 'desc' : 'asc'], 'climb-pbs', 'pbpage') . '</section>';
    } else {
        echo '<section id="climb-pbs" class="card"><h2>'.site_icon('timer').h(t('climb_times')).'</h2><p class="dim">'.h(t('none_yet')).'</p></section>';
    }
    player_climb_todo($sid, $id);
    if ($total > 0) {
        [$off,$pages,$page,$per] = paging($total,get_int('runpage',1),15);
        $order = table_order(RUN_COLUMNS);
        $by = table_order_sql($order,RUN_COLUMNS,'run_date DESC, run_id DESC');
        $params = ['p'=>'player','id'=>$id,'pbpage'=>get_int('pbpage',1),'pbsort'=>get_str('pbsort',10),'pbdir'=>get_str('pbdir',4)];
        $views=run_views_sql();
        $runs = rows("SELECT $views, run_id, account_id, map_name, climb_mode, player_name, ms, run_date, status, decided_at, prev_ticks, flag_bits
            FROM zs_climb_runs p WHERE $historyWhere ORDER BY $by LIMIT ?,?",array_merge($historyArgs,[$off,$per]));
        echo '<section class="card flush" id="run-history"><h2 class="pad">' . site_icon('history') . h(t('last_runs')) . '</h2>';
        runs_table($runs, false, $params, $order, 'run-history');
        echo pager($page,$pages,$params+['order'=>order_param($order)],'run-history','runpage');
        echo '<p class="more pad"><a href="' . h(url(['p' => 'recent', 'player' => $id,'order'=>order_param($order)])) . '">' . h(t('all_runs_player')) . ' (' . $total
            . ') &rarr;</a></p></section>';
    }
}
