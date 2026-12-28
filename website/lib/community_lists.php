<?php
// The lists of a member's favourites and ratings, a page at a time, as the account and the public profile show them.
declare(strict_types=1);

// One page of a list: favourites (sort new|old|az|za|avg|avgl) or ratings (kind map|run|list|player; sort
// new|old|best|worst|az|za, and avg|avgl for maps and runs). $o: sid (0 = all servers), q, sort, page, per, kind,
// states (true: also held and hidden).
function community_list_page(string $list, string $owner, array $o): array
{
    $per = $o['per'] ?? 30;
    if ($list === 'fav') {
        $where = 'owner=UNHEX(?)';
        $args = [$owner];
        $orders = ['new'=>'created DESC', 'old'=>'created', 'az'=>'name', 'za'=>'name DESC'];
        $table = 'zs_web_favorites';
        $fields = 'server_id, target, name, created AS at';
        $avg = "(SELECT AVG(r.score) FROM zs_web_ratings r WHERE r.kind='map' AND r.server_id=zs_web_favorites.server_id AND r.target=zs_web_favorites.target)";
        $then = 'created DESC';
    } else {
        $where = 'owner=UNHEX(?) AND kind=?';
        $args = [$owner, $o['kind'] ?? 'map'];
        // lists by their title of now; one made private or hidden since is not shown to the others
        $lists = ($o['kind'] ?? 'map') === 'list' && has_table('zs_web_lists');
        if (empty($o['states'])) {
            $where .= " AND state='counted'";
            if ($lists) $where .= " AND EXISTS (SELECT 1 FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target AND l.visibility='public' AND l.state='ok')";
        }
        $orders = ['new'=>'updated DESC', 'old'=>'updated', 'best'=>'score DESC, updated DESC', 'worst'=>'score, updated DESC', 'az'=>'name', 'za'=>'name DESC'];
        $table = 'zs_web_member_ratings';
        $fields = 'server_id, kind, target, ' . ($lists ? 'COALESCE((SELECT l.title FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target), name) AS name' : 'name')
            . ', map, score, state, updated AS at';
        $avg = rating_shared($o['kind'] ?? 'map') ? '(SELECT AVG(r.score) FROM zs_web_ratings r WHERE r.kind=zs_web_member_ratings.kind'
            . ' AND r.server_id=zs_web_member_ratings.server_id AND r.target=zs_web_member_ratings.target)' : '';
        $then = 'updated DESC';
    }
    // by everyone's average, the unrated last; only of maps and runs (the average of a list or a player shows
    // from a few ratings on, and an order would tell the hidden ones)
    if ($avg !== '') $orders += ['avg'=>"$avg IS NULL, $avg DESC, $then", 'avgl'=>"$avg IS NULL, $avg, $then"];
    if (!empty($o['sid'])) {
        $where .= ' AND server_id=?';
        $args[] = (int) $o['sid'];
    }
    if (($o['q'] ?? '') !== '') {
        $where .= ' AND name LIKE ?';
        $args[] = like($o['q']);
    }
    $total = (int) val("SELECT COUNT(*) FROM $table WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, (int) ($o['page'] ?? 1), $per);
    $order = $orders[$o['sort'] ?? 'new'] ?? reset($orders);
    $items = $total ? rows("SELECT $fields FROM $table WHERE $where ORDER BY $order, target LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    return [$items, $total, $pages, $page];
}

// The averages of the maps or runs on one page: [sid][target] => [count, mean steps] (of lists and
// players from their members' ratings, lib/social.php).
function community_averages(string $kind, array $items): array
{
    if (!rating_shared($kind)) return rating_member_sums($kind, array_map(static fn(array $r): array => [(int) $r['server_id'], (string) $r['target']], $items));
    $pairs = $args = [];
    foreach ($items as $r) {
        $pairs[] = '(?,?)';
        array_push($args, (int) $r['server_id'], (string) $r['target']);
    }
    if (!$pairs) return [];
    $out = [];
    foreach (rows('SELECT server_id, target, COUNT(*) AS n, AVG(score) AS mean FROM zs_web_ratings WHERE kind=? AND (server_id, target) IN ('
        . implode(',', $pairs) . ') GROUP BY server_id, target', array_merge([$kind], $args)) as $r) {
        $out[(int) $r['server_id']][(string) $r['target']] = [(int) $r['n'], (float) $r['mean']];
    }
    return $out;
}

// The list with its search, sort, server filter (when $servers), kinds (ratings) and pages.
// $base: the page's own parameters; $own: the viewer owns the list (hearts and states).
function community_list_view(string $list, array $member, array $base, bool $own, bool $servers, int $fixedSid = 0): void
{
    // the ratings of lists too; the ratings of players only on the member's own page (never to the others)
    $kinds = ['map'=>t('rated_maps'), 'run'=>t('rated_runs')];
    if (social_ready('kinds') && lists_ready()) $kinds['list'] = t('rated_lists');
    if ($own && social_ready('kinds')) $kinds['player'] = t('rated_players');
    $kind = $list === 'rated' && isset($kinds[get_str('kind', 6)]) ? get_str('kind', 6) : 'map';
    $sorts = $list === 'fav'
        ? ['new'=>t('sort_newest'), 'old'=>t('sort_oldest'), 'az'=>t('allmaps_sort_az'), 'za'=>t('allmaps_sort_za')]
        : ['new'=>t('sort_newest'), 'old'=>t('sort_oldest'), 'best'=>t('sort_best'), 'worst'=>t('sort_worst'), 'az'=>t('allmaps_sort_az'), 'za'=>t('allmaps_sort_za')];
    // by everyone's average too (maps and runs, community_list_page)
    $byAvg = $list === 'fav' || rating_shared($kind);
    if ($byAvg) $sorts += ['avg'=>t('sort_avg_best'), 'avgl'=>t('sort_avg_worst')];
    $sort = isset($sorts[get_str('sort', 8)]) ? get_str('sort', 8) : 'new';
    $q = get_str('q', 64);
    $all = registered_servers();
    $sid = $fixedSid ?: ($servers && isset($all[get_int('fs')]) ? get_int('fs') : 0);
    $params = $base + ['q'=>$q, 'sort'=>$sort === 'new' ? '' : $sort, 'fs'=>$servers && $sid ? $sid : '', 'kind'=>$list === 'rated' && $kind !== 'map' ? $kind : ''];
    [$items, $total, $pages, $page] = community_list_page($list === 'fav' ? 'fav' : 'rated', (string) $member['owner_hex'],
        ['sid'=>$sid, 'q'=>$q, 'sort'=>$sort, 'page'=>get_int('lp', 1), 'kind'=>$kind, 'states'=>$own]);
    if ($list === 'rated') {
        echo '<nav class="filters" aria-label="' . h(t('rated_kinds')) . '">';
        foreach ($kinds as $k => $label) {
            echo '<a class="chip' . ($k === $kind ? ' on' : '') . '" href="' . h(url(array_merge($params, ['kind'=>$k === 'map' ? '' : $k]))) . '">' . h($label) . '</a>';
        }
        echo '</nav>';
    }
    echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">';
    foreach ($base as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    if (!isset($base['s']) && count(cfg('servers', [])) > 1) echo '<input type="hidden" name="s" value="' . h((string) server_scope_param()) . '">';
    if ($list === 'rated' && $kind !== 'map') echo '<input type="hidden" name="kind" value="' . h($kind) . '">';
    echo '<input type="search" name="q" value="' . h($q) . '" maxlength="64" placeholder="' . h(t('find_map')) . '" aria-label="' . h(t('find_map')) . '">';
    if ($servers && count($all) > 1) {
        echo '<select name="fs" aria-label="' . h(t('network_servers')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
        foreach ($all as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $sid ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
        echo '</select>';
    }
    echo '<select name="sort" aria-label="' . h(t('allmaps_sort')) . '">';
    foreach ($sorts as $k => $label) echo '<option value="' . h($k) . '"' . ($k === $sort ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button>'
        . '<span class="count">' . h(t('community_count', fmt_num($total))) . '</span></form>';
    if (!$items) {
        echo '<p class="dim">' . h(t($q !== '' ? 'search_none' : ($list === 'fav' ? 'fav_empty' : 'rated_empty'))) . '</p>';
        return;
    }
    $averages = community_averages($list === 'fav' ? 'map' : $kind, $items);
    // the heads sort the whole list (the parameter of the select above: both stay in step)
    echo '<div class="scroll"><table class="list community-list"><thead><tr>' . ($list === 'fav' || $kind === 'map' ? '<th class="thumbcell"></th>' : '')
        . community_sort_th(t($list === 'fav' ? 'map' : ['map'=>'map', 'run'=>'run', 'list'=>'rated_col_list', 'player'=>'rated_col_player'][$kind]), 'az', 'za', false, $sort, $params)
        . ($servers && count($all) > 1 ? '<th scope="col">' . h(t('list_server')) . '</th>' : '')
        . ($list === 'rated' ? community_sort_th(t('rated_score'), 'worst', 'best', true, $sort, $params) : '')
        . ($byAvg ? community_sort_th(t('stars_map_short'), 'avgl', 'avg', true, $sort, $params) : '<th scope="col">' . h(t('stars_map_short')) . '</th>')
        . community_sort_th(t($list === 'fav' ? 'fav_added_at' : 'rated_at'), 'old', 'new', true, $sort, $params, 'r') . ($own && $list === 'fav' ? '<th></th>' : '') . '</tr></thead><tbody>';
    foreach ($items as $r) {
        $rsid = (int) $r['server_id'];
        $link = rating_item_url($r + ['kind'=>$list === 'fav' ? 'map' : $r['kind']]);
        $mapName = $list === 'fav' ? (string) $r['name'] : ((string) $r['map'] !== '' ? (string) $r['map'] : (string) $r['name']);
        [$n, $mean] = $averages[$rsid][(string) $r['target']] ?? [0, null];
        echo '<tr>' . ($list === 'fav' || $kind === 'map' ? '<td class="thumbcell">' . map_thumb_preview($mapName, 'sm', $rsid) . '</td>' : '')
            . '<td class="mapname-cell"><a href="' . h($link) . '">' . h((string) $r['name']) . '</a>';
        if ($list === 'rated' && $own && $r['state'] !== 'counted') {
            echo ' <span class="badge ' . ($r['state'] === 'held' ? 'warn' : 'bad') . '">' . h(t('state_' . $r['state'])) . '</span>';
        }
        echo '</td>' . ($servers && count($all) > 1 ? '<td>' . h($all[$rsid]['name'] ?? ('#' . $rsid)) . '</td>' : '');
        if ($list === 'rated') echo '<td class="map-score"><span class="table-score">' . rating_stars((float) $r['score']) . '<small>' . h(rating_value((int) $r['score'] / 2)) . '</small></span></td>';
        // a list's or a player's average only from RATING_LEAST ratings (fewer would tell the others' scores)
        $few = $list === 'rated' && $n < (RATING_LEAST[$kind] ?? 1);
        echo '<td class="map-score">' . ($few ? '<span class="dim" title="' . h(t('stars_too_few', RATING_LEAST[$kind] ?? 1)) . '">–</span>'
            : rating_table_stars($n, $mean, $link . '#rating')) . '</td><td class="r dim">' . h(community_date((int) $r['at'], false)) . '</td>';
        if ($own && $list === 'fav') echo '<td class="fav-cell">' . community_heart($rsid, (string) $r['name'], true) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params, '', 'lp');
}

// the head of a column of a list that sorts by it (the parameter sort, as the select of the list): the first
// click sorts the way of $descFirst, the next one the other way. A link: it works without JavaScript and sorts every
// page, not only the one shown.
function community_sort_th(string $label, string $asc, string $desc, bool $descFirst, string $sort, array $params, string $class = ''): string
{
    $on = $sort === $asc ? 'asc' : ($sort === $desc ? 'desc' : '');
    $next = $on === 'asc' ? $desc : ($on === 'desc' ? $asc : ($descFirst ? $desc : $asc));
    $href = url(array_merge($params, ['sort'=>$next === 'new' ? '' : $next]));
    return '<th scope="col"' . ($class !== '' ? ' class="' . h($class) . '"' : '') . ($on !== '' ? ' aria-sort="' . ($on === 'asc' ? 'ascending' : 'descending') . '"' : '')
        . '><a class="order-link" rel="nofollow" href="' . h($href) . '" title="' . h(t('sort_toggle_help')) . '">' . h($label)
        . ($on !== '' ? '<span class="sort-mark" aria-hidden="true">' . ($on === 'asc' ? '↑' : '↓') . '</span>' : '') . '</a></th>';
}

// The account behind a game profile, when its lists may be shown: [member, owner] or null.
function community_profile_member(int $sid, int $pid): ?array
{
    if (!community_ready()) return null;
    $owner = community_profile_owner($sid, $pid);
    return $owner === null ? null : community_member_by_owner($owner);
}

// The two sections of a profile: the first 12 favourites and ratings of this server, by the visibility.
function community_profile_sections(int $sid, int $pid): void
{
    $member = community_profile_member($sid, $pid);
    if ($member === null) return;
    $own = ($v = community_viewer()) !== null && hash_equals(strtolower((string) $member['owner_hex']), $v['owner']);
    foreach (['fav'=>'favorites', 'rated'=>'ratings'] as $list => $param) {
        if ($list === 'fav' && !community_set('fav_enabled')) continue;
        if (!community_may_view($member, $list)) continue;
        [$items, $total] = community_list_page($list, (string) $member['owner_hex'], ['sid'=>$sid, 'sort'=>'new', 'page'=>1, 'per'=>12, 'kind'=>'map']);
        // the ratings of runs and lists, by their kind; a player's ratings are never shown to the others
        $kinds = [];
        if ($list === 'rated') {
            // a list made private or hidden since counts only on the member's own profile
            $listOk = $own || !has_table('zs_web_lists') ? ''
                : " AND (kind<>'list' OR EXISTS (SELECT 1 FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target AND l.visibility='public' AND l.state='ok'))";
            foreach (rows("SELECT kind, COUNT(*) AS n FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind IN ('run','list') AND state='counted'$listOk GROUP BY kind",
                [(string) $member['owner_hex'], $sid]) as $k) {
                $kinds[(string) $k['kind']] = (int) $k['n'];
            }
        }
        $runs = array_sum($kinds);
        if (!$total && !$runs && !$own) continue;
        echo '<section class="card community-section" id="' . h($param) . '"><h2>' . site_icon($list === 'fav' ? 'heart' : 'star')
            . h(t($list === 'fav' ? 'fav_title' : 'rated_title')) . ' <span class="dim">' . h(fmt_num($total + $runs)) . '</span></h2>';
        if ($own) echo '<p class="dim small">' . h(t('list_seen_by', community_visibility_label(community_visibility($member, $list)))) . '</p>';
        if ($kinds) {
            echo '<nav class="filters community-kinds" aria-label="' . h(t('rated_kinds')) . '">';
            foreach (['map'=>['rated_maps', $total], 'run'=>['rated_runs', $kinds['run'] ?? 0], 'list'=>['rated_lists', $kinds['list'] ?? 0]] as $k => [$label, $n]) {
                if ($n > 0) echo '<a class="chip" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param, 'kind'=>$k === 'map' ? '' : $k])) . '">'
                    . h(t($label)) . ' <span class="dim">' . fmt_num($n) . '</span></a>';
            }
            echo '</nav>';
        }
        if (!$items) {
            if (!$kinds) echo '<p class="dim">' . h(t($list === 'fav' ? 'fav_empty' : 'rated_empty')) . '</p>';
        } else {
            echo '<ul class="community-chips">';
            foreach ($items as $r) {
                $name = (string) $r['name'];
                echo '<li><a href="' . h(url(['s'=>$sid, 'p'=>'map', 'map'=>$name])) . '">' . map_thumb($name, 'xs', $sid) . '<span>' . h($name) . '</span>'
                    . ($list === 'rated' ? '<small>' . rating_stars((float) $r['score']) . '</small>' : '') . '</a></li>';
            }
            echo '</ul>';
        }
        if ($total + $runs > count($items)) {
            // without ratings of maps the whole list opens on the first kind that has some
            $first = $total === 0 && $kinds ? (string) array_key_first($kinds) : '';
            echo '<p><a class="btn" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param, 'kind'=>$first])) . '">' . h(t('list_all', fmt_num($total + $runs))) . '</a></p>';
        }
        echo '</section>';
    }
}

// p=player&list=favorites|ratings: the whole list of this server's items.
function community_profile_list(int $sid, int $pid, string $name, string $param): bool
{
    $list = $param === 'favorites' ? 'fav' : ($param === 'ratings' ? 'rated' : '');
    if ($list === '') return false;
    $member = community_profile_member($sid, $pid);
    header('X-Robots-Tag: noindex, nofollow');
    page_head(t($list === 'fav' ? 'fav_title' : 'rated_title') . ' · ' . $name, 'players');
    echo '<p class="crumbs"><a href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid])) . '">' . site_icon('prev') . h($name) . '</a></p>'
        . '<h1>' . site_icon($list === 'fav' ? 'heart' : 'star') . h(t($list === 'fav' ? 'fav_title' : 'rated_title')) . ' <span class="dim">' . h($name) . '</span></h1>';
    if ($member === null || ($list === 'fav' && !community_set('fav_enabled')) || !community_may_view($member, $list)) {
        echo '<section class="card"><p class="dim">' . h(t(community_viewer() === null ? 'list_signin' : 'list_hidden')) . '</p>'
            . (community_viewer() === null && !is_admin() ? '<p><a class="btn" href="' . h(player_signin_url()) . '">' . site_icon('signin') . h(t('log_in')) . '</a></p>' : '')
            . '</section>';
        page_foot();
        return true;
    }
    $own = ($v = community_viewer()) !== null && hash_equals(strtolower((string) $member['owner_hex']), $v['owner']);
    echo '<section class="card">';
    community_list_view($list, $member, ['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param], $own, false, $sid);
    echo '</section>';
    page_foot();
    return true;
}
