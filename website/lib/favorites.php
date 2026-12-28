<?php
// The favourite maps of a member: the heart of the lists and of a map's page, the counter beside it, putting one on and
// taking it off (zs_web_favorites).
declare(strict_types=1);

function community_fav_count(int $sid, string $map): int
{
    return (int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE server_id=? AND target=?', [$sid, mb_strtolower($map, 'UTF-8')]);
}

function community_counter_visible(): bool
{
    $c = community_set('fav_counter');
    return $c === 'all' || ($c === 'members' && (community_viewer() !== null || is_admin()));
}

// Which of the names the signed-in player keeps among the favourites: [lower-case name => true].
function community_fav_marks(int $sid, array $names): array
{
    $viewer = community_viewer();
    if ($viewer === null || !$names || !community_set('fav_enabled')) return [];
    $targets = array_values(array_unique(array_map(static fn($n) => mb_strtolower((string) $n, 'UTF-8'), $names)));
    $marks = [];
    foreach (array_chunk($targets, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows("SELECT target FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target IN ($in)",
            array_merge([$viewer['owner'], $sid], $chunk)) as $r) $marks[(string) $r['target']] = true;
    }
    return $marks;
}

// What a heart is for this visitor: 'toggle' (a signed-in player), 'signin' (a guest or an admin of the panel,
// who is no player: a link to the sign-in, when the admin lets guests see it) or '' (no heart). $list: a list
// of maps (the setting fav_lists), else the map's own page; $guests: guests see the link here.
function community_heart_mode(bool $list = true, bool $guests = true): string
{
    if (!community_ready() || all_servers_view() || !community_set('fav_enabled') || ($list && !community_set('fav_lists'))) return '';
    if (community_viewer() !== null) return 'toggle';
    return $guests && community_set('fav_guest_login') ? 'signin' : '';
}

// Every favourite of the signed-in player on $sid: [lower-case name => true], read once a request (at most
// fav_limit rows), so a long table asks the database once and not for every row.
function community_fav_set(int $sid): array
{
    static $memo = [];
    $viewer = community_viewer();
    if ($viewer === null || !community_set('fav_enabled')) return [];
    $key = $viewer['owner'] . '|' . $sid;
    if (!isset($memo[$key])) {
        $memo[$key] = [];
        foreach (rows('SELECT target FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=?', [$viewer['owner'], $sid]) as $r) {
            $memo[$key][(string) $r['target']] = true;
        }
    }
    return $memo[$key];
}

// The heart of the favourites' buttons, drawn rather than set in the icon font: a letter of the font stands on
// its rounded ascent and descent, and at the sizes of these round buttons (13.6, 21.6 px) that left it up to
// 1.5 px above and right of the ring's centre. The drawing covers the whole button, so it lands on the same
// pixels as the ring, and the heart is half of it; the path is the solid heart of Font Awesome Free
// (CC BY 4.0), the same shape as the font's
function community_heart_icon(): string
{
    return '<svg class="fav-heart" viewBox="-256 -256 1024 1024" aria-hidden="true" focusable="false"><path d="M241 87.1l15 20.7 15-20.7C296 52.5 '
        . '336.2 32 378.9 32 452.4 32 512 91.6 512 165.1l0 2.6c0 112.2-139.9 242.5-212.9 298.2-12.4 9.4-27.6 14.1-43.1 14.1s-30.8-4.6-43.1-14.1'
        . 'C139.9 410.2 0 279.9 0 167.7l0-2.6C0 91.6 59.6 32 133.1 32 175.8 32 216 52.5 241 87.1z"/></svg>';
}

// the heart of a guest: the same look, a link to the sign-in
function community_signin_heart(string $map, string $class = ''): string
{
    $label = t('fav_signin');
    return '<span class="fav-form fav-guest' . ($class !== '' ? ' ' . $class : '') . '"><a class="fav-btn" href="' . h(player_signin_url())
        . '" title="' . h($label) . '" aria-label="' . h($label . ': ' . $map) . '">' . community_heart_icon() . '</a></span>';
}

// The heart beside a map's name, as this visitor may use it ('' without one). $marks: the favourites of the
// page ([lower-case name => true], null: read them with community_fav_set()).
function community_list_heart(int $sid, string $map, ?array $marks = null, string $class = '', bool $list = true, bool $guests = true, string $idSuffix = ''): string
{
    $mode = community_heart_mode($list, $guests);
    if ($mode === 'signin') return community_signin_heart($map, $class);
    if ($mode !== 'toggle') return '';
    $marks ??= community_fav_set($sid);
    return community_heart($sid, $map, isset($marks[mb_strtolower($map, 'UTF-8')]), $class, $idSuffix);
}

// The tile "Favourites" of a map's page: a large heart and how many players keep the map (when the admin
// shows the number). '' when favourites are off.
function community_fav_tile(int $sid, string $map): string
{
    $mode = community_heart_mode(false);
    if (!community_ready() || all_servers_view() || !community_set('fav_enabled')) return '';
    $count = community_counter_visible() ? community_fav_count($sid, $map) : null;
    // no number and no heart (guests are not asked to sign in): the tile would have nothing to say
    if ($count === null && $mode === '') return '';
    $heart = $mode === 'signin' ? community_signin_heart($map, 'fav-tile-heart')
        : ($mode === 'toggle' ? community_list_heart($sid, $map, null, 'fav-tile-heart', false, true, 'tile') : site_icon('heart'));
    // laid out like the other tiles: the number at the top left, the heart where their icon is (top right, still
    // the button that adds the map and takes it back), the words under them. Without the number its place has the
    // short line (add it, or sign in to add it)
    if ($count === null) {
        // a signed-in player: whether the map is his favourite, Yes or No, as his heart says (styles: it follows the
        // button the moment it is clicked); a guest: how to add it
        $value = $mode === 'toggle'
            ? '<div class="tv fav-state" aria-hidden="true" data-on="' . h(t('fav_tile_yes')) . '" data-off="' . h(t('fav_tile_no')) . '"></div>'
            : '<div class="tv tv-note">' . h(t('fav_signin')) . '</div>';
        return '<div class="tile tile-icon map-fav-tile">' . $value . $heart . '<div class="tl">' . h(t('fav_tile')) . '</div></div>';
    }
    $number = '<strong class="fav-count" data-fav-count data-fav-map="' . h(mb_strtolower($map, 'UTF-8')) . '" title="'
        . h(community_count_text($count)) . '">' . h(fmt_num($count)) . '</strong>';
    return '<div class="tile tile-icon map-fav-tile"><div class="tv">' . $number . '</div>' . $heart . '<div class="tl">' . h(t('fav_tile')) . '</div>'
        . '<small class="fav-tile-note">' . h(t('fav_tile_players')) . '</small></div>';
}

function community_heart(int $sid, string $map, bool $on, string $class = '', string $idSuffix = ''): string
{
    // the way back without JavaScript returns to this heart, not to the top of a long list
    static $ids = [];
    $id = 'fav-' . substr(md5($sid . '|' . mb_strtolower($map, 'UTF-8')), 0, 12) . ($idSuffix !== '' ? '-' . $idSuffix : '');
    $ids[$id] = ($ids[$id] ?? 0) + 1;
    if ($ids[$id] > 1) $id .= '-' . $ids[$id];
    $label = t($on ? 'fav_remove' : 'fav_add');
    return '<form id="' . $id . '" class="fav-form' . ($class !== '' ? ' ' . $class : '') . '" method="post" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '" data-fav'
        . ' data-on="' . h(t('fav_remove')) . '" data-off="' . h(t('fav_add')) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="' . ($on ? 'unfav' : 'fav') . '"><input type="hidden" name="map" value="' . h($map) . '">'
        . '<input type="hidden" name="back" value="' . h(community_here()) . '"><input type="hidden" name="anchor" value="' . $id . '">'
        . '<button type="submit" class="fav-btn" aria-pressed="' . ($on ? 'true' : 'false') . '" title="' . h($label) . '" aria-label="'
        . h($label . ': ' . $map) . '">' . community_heart_icon() . '</button></form>';
}

function community_count_text(int $n): string
{
    return $n === 1 ? t('fav_count_one') : t('fav_count', fmt_num($n));
}

// Adds or removes a favourite of the signed-in player: ['on', 'count', 'notice']; 'count' is
// null when the admin hides the counter from this visitor (community_counter_visible), as the pages do.
function community_fav(int $sid, string $map, bool $add): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('fav_signin'));
    $s = community_settings();
    if (!$s['fav_enabled']) throw new CommunityRefusal(403, t('fav_disabled'));
    $name = $map;
    if ($add) {
        $name = community_map_name($sid, $map);
        if ($name === null) throw new CommunityRefusal(404, t('fav_no_map'));
    }
    $target = mb_strtolower($name, 'UTF-8');
    $network = community_network();
    $notice = community_atomic(static function () use ($viewer, $s, $sid, $target, $name, $add, $network) {
        $m = community_lock_member($viewer);
        if ($add) {
            if (!val('SELECT 1 FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', [$viewer['owner'], $sid, $target])) {
                community_blocked($m, 'fav');
                community_limits($viewer['owner'], $network, 'fav');
                if ((int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$viewer['owner']]) >= $s['fav_limit']) {
                    throw new CommunityRefusal(422, t('fav_full', fmt_num($s['fav_limit'])));
                }
                q('INSERT INTO zs_web_favorites (owner, server_id, target, name, created) VALUES (UNHEX(?), ?, ?, ?, ?)',
                    [$viewer['owner'], $sid, $target, mb_substr($name, 0, 120), time()]);
                community_event($viewer['owner'], $network, 'fav');
                // the map's sender hears of it, not who (lib/notify_events.php)
                fav_map_tell($viewer['owner'], $sid, $target, $name);
            }
        } else {
            $key = [$viewer['owner'], $sid, $target];
            $made = val('SELECT created FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', $key);
            if ($made !== null) {
                q('DELETE FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', $key);
                fav_map_untell($viewer['owner'], $sid, $target, (int) $made);
            }
        }
        return $add ? community_take_notice($m) : null;
    });
    return ['on'=>$add, 'count'=>community_counter_visible() ? community_fav_count($sid, $target) : null, 'notice'=>$notice];
}
