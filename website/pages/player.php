<?php
// The profile of a player (?p=player): its order and what the member hides, the name with its buttons, the names played
// under, the uploads, the lists. The statistics and the climb: pages/player_stats.php, pages/player_climb.php.
declare(strict_types=1);

require_once __DIR__ . '/player_stats.php';
require_once __DIR__ . '/player_climb.php';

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
    // what to hear of the player (the dialog of the button "Follow", or its page without JavaScript)
    if (get_str('op', 8) === 'follow') {
        follow_page($sid, $id, (string) $name);
        return;
    }
    // the stars of a player (lib/social.php); a player who does not take them answers so (a page opened before)
    if (rating_kind_open('player', $sid)) rating_post('player', (string) $id, ['s'=>$sid, 'p'=>'player', 'id'=>$id], (string) $name);
    // the whole list of favourites or ratings of the profile's account (lib/community_lists.php)
    $list = get_str('list', 10);
    // every name the player played under, by pages
    if ($list === 'names') {
        player_names_page($sid, $id, (string) $name, $p);
        return;
    }
    if ($list !== '' && community_ready() && community_profile_list($sid, $id, $name, $list)) return;
    page_head($name, 'players', t('stats') . ' · ' . $name . ' · ' . server_name(), ['p'=>'player', 'id'=>$id]);
    // the parts its member hides from the others (the member and the admins see them, with a note)
    [$hide, $hidden] = community_profile_hidden($sid, $id);
    if (server_mode() === 'climb') {
        echo player_head(player_name_row('<h1>'.h($name).' '.player_number($id).'</h1>', $sid, $id, (string) $name), isset($hide['activity']) ? '' : player_presence($sid,$id),
            player_rating_box($sid, $id, (string) $name)) . player_other_servers($sid, $id);
        player_hidden_note($hide, $hidden);
        // the admin's reset of the player (lib/server_ops.php)
        if ($p !== null) echo player_reset_action($sid, $id, (string) $name);
        $details = json_decode($p['data'] ?? 'null',true);
        // the time on the server and the first visit too, as the profiles of the other servers show them
        $lead = $p ? [t('time_climbed')=>isset($details['climb_sec']) ? fmt_hours($details['climb_sec']) : '–',
            t('play_time')=>isset($p['playtime_sec']) ? fmt_hours($p['playtime_sec']) : '–',
            t('st_first_seen')=>is_array($details) && isset($details['first_seen']) ? stat_fmt('first_seen', $details['first_seen']) : '–',
            t('last_seen')=>fmt_date($p['last_seen'] ?? null, false)] : [];
        // the time climbed is play time too (the activity)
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
    echo player_head(player_name_row('<h1>' . h($name) . ' ' . player_number($id) . $marks . '</h1>', $sid, $id, (string) $name),
        isset($hide['activity']) ? '' : player_presence($sid,$id),
        player_rating_box($sid, $id, (string) $name)) . player_other_servers($sid, $id);
    player_hidden_note($hide, $hidden);
    if ($p !== null) echo player_reset_action($sid, $id, (string) $name);
    $sections = [];
    if ($p !== null && !isset($hide['stats'])) $sections['combat'] = t('grp_general');
    if (!empty($j['weapons']) && !isset($hide['weapons'])) $sections['weapons'] = t('weapons');
    if (!empty($j['matchups']) && !isset($hide['weapons'])) $sections['duels'] = t('duels_title');
    if (!empty($j['rivals']) && !isset($hide['stats'])) $sections['rivals'] = t('rivals_title');
    if (!isset($hide['stats']) && !isset($hide['activity']) && array_filter((array) ($j['periods'] ?? []), fn($period) => is_array($period) && !empty($period['current']))) {
        $sections['periods'] = t('periods_title');
    }
    if (!isset($hide['achievements']) && array_filter((array) ($j['achievements'] ?? []), 'is_string')) $sections['achievements'] = t('achievements');
    if (!isset($hide['maps'])) $sections['player-maps'] = t('player_map_results');
    $showClimb = server_mode() === 'mixed' && climb_ready() && !isset($hide['climb']);
    // the card of the fight log, gone for the others when he hides his statistics or his activity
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
    if (!isset($hide['maps'])) player_map_results($id, isset($hide['activity']), isset($hide['weapons']) || !is_array($j['map_weapons'] ?? null) ? [] : $j['map_weapons']);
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

// the number of a profile: every server counts its own, so one player has another number on each
function player_number(int $id): string
{
    return '<span class="dim" title="' . h(t(count(registered_servers()) > 1 ? 'player_number_many' : 'player_number')) . '">#' . $id . '</span>';
}

// The same player on the other servers (the same Steam account): links to those profiles and to all of them together; ''
// when there is none
function player_other_servers(int $sid, int $id): string
{
    $servers = registered_servers();
    if (count($servers) < 2 || !has_table('zs_players')) return '';
    $others = cached_for('player-servers.' . $sid . '.' . $id, 600, static function () use ($sid, $id, $servers): array {
        $key = stats_account_key();
        $mine = (string) val("SELECT $key FROM zs_players p WHERE p.server_id = ? AND p.profile_id = ?", [$sid, $id]);
        if ($mine === '' || str_starts_with($mine, 'local:')) return [];
        return rows("SELECT p.server_id, p.profile_id, p.name FROM zs_players p WHERE p.server_id IN (" . implode(',', array_map('intval', array_keys($servers)))
            . ") AND $key = ? AND NOT (p.server_id = ? AND p.profile_id = ?) ORDER BY p.server_id, p.profile_id LIMIT 20", [$mine, $sid, $id]);
    });
    if (!$others) return '';
    $out = '<p class="player-servers filters"><span class="dim">' . h(t('player_elsewhere')) . '</span>';
    foreach ($others as $r) {
        $s = (int) $r['server_id'];
        $out .= ' <a class="chip" href="' . h(url(['s' => $s, 'p' => 'player', 'id' => (int) $r['profile_id']])) . '">' . site_icon('server') . h((string) ($servers[$s]['name'] ?? '#' . $s))
            . ' <span class="dim">' . h((string) $r['name']) . ' #' . (int) $r['profile_id'] . '</span></a>';
    }
    return $out . ' <a class="chip" href="' . h(url(['s' => 'all', 'p' => 'player', 'origin' => $sid, 'id' => $id])) . '">' . site_icon('chart') . h(t('player_together')) . '</a></p>';
}

// what the profile's member hides from the others, for the member and the admins who still see it
function player_hidden_note(array $hide, array $hidden): void
{
    if (!$hidden || $hide) return;
    $names = array_map(static fn(string $part): string => t('part_' . $part), array_keys($hidden));
    echo '<p class="note profile-hidden-note">' . site_icon('hidden') . ' ' . h(t('privacy_hidden_note', implode(', ', $names))) . '</p>';
}

// the maps the profile's member sent (lib/uploads.php), on every server, the newest first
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

// the public lists of maps of the profile's member on this server (lib/lists.php), the most pinned first,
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

// the name of the player and its presence, with the stars of the player beside them when there are some
function player_head(string $title, string $presence, string $rating): string
{
    if ($rating === '') return $title . $presence;
    return '<div class="player-head has-rating"><div class="player-head-main">' . $title . $presence . '</div>' . $rating . '</div>';
}

// the name of the player with the button "Follow" beside it (lib/follows.php)
function player_name_row(string $h1, int $sid, int $id, string $name): string
{
    // beside it the friendship, the message and the block (lib/people.php)
    $follow = follow_button($sid, $id, $name) . people_profile_buttons($sid, $id) . panel_antifake_button($sid, $id, true);
    // the group of buttons of the title row at its end (app.js puts the switch of the seconds there)
    return $follow === '' ? page_title($h1) : '<div class="player-name-row">' . $h1 . $follow . head_tools() . '</div>';
}

// the stars of a player (lib/social.php): on the servers of Admin -> Community, for a member who takes them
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

// the favourite lists of the profile's member on this server (the others' public lists it gave a heart), seen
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

// what a climb profile shows of the profiles of the other servers: the names played under and the
// achievements, the parts the member hides left out (as player_stats leaves them out)
function player_profile_extras(array $j, array $hide, int $sid, int $id): void
{
    if (!isset($hide['names']) && is_array($j['names'] ?? null) && $j['names']) player_names_card($j['names'], isset($hide['activity']), $sid, $id);
    if (!isset($hide['achievements'])) player_achievement_cards($j);
}
