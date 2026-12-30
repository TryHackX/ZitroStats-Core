<?php
// the members' lists of maps (lib/lists.php): p=lists is the directory of the public lists (and the page of
// the choice of a list for a map, op=pick, the inside of the dialog of the "+"), p=list one list with its maps, its
// TXT and its ZIP. The changes go to p=community (the owner) and p=moderate (the moderation).
declare(strict_types=1);

function page_lists(): void
{
    if (get_str('op', 8) === 'pick') {
        lists_pick_page();
        return;
    }
    if (get_str('op', 8) === 'many') {
        lists_many_page();
        return;
    }
    if (!lists_on()) {
        page_error(404, t('not_found'));
        return;
    }
    $multi = all_servers_view();
    $servers = $multi ? array_keys(selected_servers()) : [server_id()];
    $viewer = community_viewer();
    // the favourite lists of a member (fav, from a profile), when the member's favourites may be seen
    $favBy = max(0, get_int('fav', 0));
    $favMember = $favBy > 0 ? community_member_by_id($favBy) : null;
    $favOk = $favMember !== null && community_may_view($favMember, 'fav');
    $show = $viewer !== null && $favBy === 0 ? get_str('show', 8) : '';
    if (!in_array($show, ['', 'mine', 'pinned'], true)) $show = '';
    // four orders as chips, the others in a list; the lowest average (3, 4 or 4.5 stars)
    $rated = social_ready('lists') && community_set('list_rate');
    $chips = $rated ? ['popular', 'best', 'new', 'az'] : ['popular', 'new', 'az'];
    $more = [...(social_ready('lists') ? ['downloads', 'views', 'big', 'changed'] : ['big', 'changed']), 'random'];
    $sort = get_str('sort', 10);
    if (!in_array($sort, array_merge($chips, $more), true)) $sort = 'popular';
    $draw = $sort === 'random' ? draw_or_new() : 0;
    $mins = ['3'=>6, '4'=>8, '4.5'=>9];
    $min = $rated && isset($mins[get_str('min', 3)]) ? get_str('min', 3) : '';
    $q = get_str('q', 60);
    $map = get_str('map', 120);
    $by = max(0, get_int('by', 0));
    $page = max(1, get_int('page', 1));
    $pinned = $favBy > 0 ? ($favOk ? (string) $favMember['owner_hex'] : '') : ($show === 'pinned' ? $viewer['owner'] : '');
    $o = ['servers'=>$servers, 'q'=>$q, 'map'=>$map, 'by'=>$by, 'sort'=>$sort, 'draw'=>$draw, 'page'=>$page, 'per'=>LISTS_PER_PAGE, 'min'=>$min !== '' ? $mins[$min] : 0,
        'mine'=>$show === 'mine' ? $viewer['owner'] : '', 'pinned'=>$pinned];
    [$list, $total] = $favBy > 0 && !$favOk ? [[], 0] : lists_find($o);
    // what the servers play now, on the first page and as far as the search finds it
    $now = $show === '' && $favBy === 0 && $by === 0 && $min === '' ? lists_rotation_cards($servers, $q, $map) : [];
    $pages = max(1, (int) ceil($total / LISTS_PER_PAGE));
    if ($page > $pages) {
        $o['page'] = $page = $pages;
        if ($total > 0) [$list] = lists_find($o);
    }
    $params = ['p'=>'lists', 'show'=>$show, 'sort'=>$sort === 'popular' ? '' : $sort, 'min'=>$min, 'q'=>$q, 'map'=>$map, 'by'=>$by ?: '', 'fav'=>$favBy ?: ''];
    // the name of the author only when the visitor sees a list of theirs (else any account's name could be asked for)
    $author = $by > 0 && $total > 0 ? community_member_by_id($by) : null;
    if ($q !== '' || $map !== '' || $by > 0 || $favBy > 0 || $show !== '' || $min !== '' || $page > 1) header('X-Robots-Tag: noindex, follow');
    page_head(t('ml_title'), 'lists', lists_in_game($servers) ? t('ml_dir_help', '!lists', '!list') : t('ml_dir_help_web'));
    echo page_title('<h1>' . site_icon('lists') . h(t('ml_title')) . ' <span class="dim">' . h($multi ? t('network_all') : server_name()) . '</span></h1>', list_new_form($viewer, $servers))
        . '<p class="dim">' . lists_game_hint('ml_dir_help', $servers) . '</p>';
    // the search, whose lists, the order
    echo '<div class="toolbar ml-toolbar"><form class="search" method="get" action="' . h(base_path() . 'index.php') . '" role="search">';
    if ($multi || count(cfg('servers', [])) > 1) echo '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">';
    echo '<input type="hidden" name="p" value="lists">';
    foreach (['show'=>$show, 'sort'=>$params['sort'], 'min'=>$min, 'map'=>$map, 'by'=>$by ?: '', 'fav'=>$favBy ?: ''] as $k => $v) {
        if ($v !== '') echo '<input type="hidden" name="' . $k . '" value="' . h((string) $v) . '">';
    }
    echo '<input type="search" name="q" value="' . h($q) . '" placeholder="' . h(t('ml_search_all')) . '" aria-label="' . h(t('ml_search_all')) . '">'
        . '<button type="submit">' . h(t('find')) . '</button>' . ($q !== '' ? '<a class="clear" href="' . h(url(['q'=>''] + $params)) . '">' . h(t('clear')) . '</a>' : '')
        . '</form>';
    if ($viewer !== null) {
        echo '<div class="filters" role="group" aria-label="' . h(t('ml_whose')) . '">';
        foreach (['' => 'ml_filter_all', 'mine' => 'ml_filter_mine', 'pinned' => 'ml_filter_pinned'] as $k => $label) {
            // a member's favourites (fav, from a profile) are none of these: the note below says whose they are
            $on = $favBy === 0 && $show === $k;
            echo '<a class="chip' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="true"' : '') . ' href="' . h(url(['show'=>$k, 'page'=>'', 'fav'=>''] + $params)) . '">' . h(t($label)) . '</a>';
        }
        echo '</div>';
    }
    echo '<div class="filters" role="group" aria-label="' . h(t('ml_order')) . '">';
    foreach ($chips as $k) {
        echo '<a class="chip' . ($sort === $k ? ' on' : '') . '"' . ($sort === $k ? ' aria-current="true"' : '') . ' href="'
            . h(url(['sort'=>$k === 'popular' ? '' : $k, 'page'=>''] + $params)) . '">' . h(t('ml_sort_' . $k)) . '</a>';
    }
    echo '</div>';
    // the other orders and the lowest average, two lists that send themselves (a button without JavaScript); the first
    // choice of the orders keeps the order of a chip
    $chipSort = in_array($sort, $chips, true);
    echo '<form class="ml-sort-more" method="get" action="' . h(base_path() . 'index.php') . '">';
    if ($multi || count(cfg('servers', [])) > 1) echo '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">';
    echo '<input type="hidden" name="p" value="lists">';
    foreach (['show'=>$show, 'q'=>$q, 'map'=>$map, 'by'=>$by ?: '', 'fav'=>$favBy ?: ''] as $k => $v) {
        if ($v !== '') echo '<input type="hidden" name="' . $k . '" value="' . h((string) $v) . '">';
    }
    echo '<select name="sort" data-autosubmit data-apply="' . h(t('ml_apply')) . '" aria-label="' . h(t('ml_sort_more')) . '"><option value="' . h($chipSort ? $params['sort'] : '') . '"'
        . ($chipSort ? ' selected' : '') . '>' . h(t('ml_sort_more')) . '…</option>';
    foreach ($more as $k) echo '<option value="' . $k . '"' . ($sort === $k ? ' selected' : '') . '>' . h(t('ml_sort_' . $k)) . '</option>';
    echo '</select>' . ($draw ? draw_button(true) : '');
    if ($rated) {
        echo '<select name="min" data-autosubmit data-apply="' . h(t('ml_apply')) . '" aria-label="' . h(t('ml_min_rating')) . '"><option value="">' . h(t('ml_min_any')) . '</option>';
        foreach (array_keys($mins) as $k) {
            echo '<option value="' . $k . '"' . ($min === (string) $k ? ' selected' : '') . '>' . h(t('ml_min_from', rating_value((float) $k, (string) $k === '4.5' ? 1 : 0))) . '</option>';
        }
        echo '</select>';
    }
    echo '<noscript><button type="submit">' . h(t('ml_apply')) . '</button></noscript></form></div>';
    $notes = [];
    if ($map !== '') $notes[] = t('ml_filter_map', $map);
    if ($by > 0) {
        $who = trim((string) ($author['display'] ?? ''));
        $notes[] = $who !== '' ? t('ml_filter_by', $who) : t('ml_filter_by_someone');
    }
    if ($favBy > 0) {
        $fan = $favOk ? trim((string) $favMember['display']) : '';
        $notes[] = !$favOk ? t('ml_fav_hidden') : ($fan !== '' ? t('ml_fav_of', $fan) : t('ml_fav_of_someone'));
    }
    if ($notes) {
        echo '<p class="ml-filter-note">' . site_icon('filters') . ' ' . h(implode(' · ', $notes)) . ' · <a href="' . h(url(['map'=>'', 'by'=>'', 'fav'=>'', 'page'=>''] + $params)) . '">'
            . h(t('ml_filter_clear')) . '</a></p>';
    }
    $filtered = $q !== '' || $map !== '' || $by > 0 || $favBy > 0 || $min !== '' || $show !== '';
    if ($list || $now) {
        echo '<p class="dim small ml-count-line">' . h(t('ml_found', fmt_num($total + count($now)))) . '</p>' . lists_cards($list, $multi, $show === 'mine', true, $page === 1 ? $now : []);
        echo pager($page, $pages, $params + ['draw'=>$draw ?: '']);
    }
    if (!$list && (!$now || !$filtered)) echo '<section class="card"><p class="dim">' . h(t($filtered ? 'ml_none_match' : 'ml_none')) . '</p></section>';
    page_foot();
}

// "New list" with the names of its maps at once: a button that opens the form in a dialog (assets/app.js), without JavaScript
// under it; a guest goes to the sign-in. $servers: the servers in view, one of them gets the list
function list_new_form(?array $viewer, array $servers): string
{
    if ($viewer === null) {
        return !community_set('fav_guest_login') || is_admin() ? '' : '<div class="ml-actions"><a class="btn primary" href="' . h(player_signin_url()) . '">' . site_icon('plus') . h(t('ml_new')) . '</a></div>';
    }
    $names = array_map(static fn(array $s): string => (string) $s['name'], registered_servers());
    $sid = (int) reset($servers);
    $title = count($servers) === 1 && count($names) > 1 ? t('ml_new_here', $names[$sid]) : t('ml_new');
    $choice = '';
    if (count($servers) > 1) {
        foreach ($servers as $id) $choice .= '<option value="' . (int) $id . '">' . h($names[$id]) . '</option>';
        $choice = '<label><span>' . h(t('list_server')) . '</span><select name="server">' . $choice . '</select></label>';
    }
    return '<div class="ml-actions"><details class="ml-edit"' . list_dialog_attributes($title) . '><summary class="btn primary">' . site_icon('plus') . h(t('ml_new')) . '</summary>'
        . '<form method="post" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '" class="ml-edit-form"' . list_names_attributes() . '>' . csrf_field()
        . '<input type="hidden" name="op" value="listnames"><input type="hidden" name="list" value="new"><input type="hidden" name="back" value="' . h(community_here()) . '">'
        . '<label><span>' . h(t('ml_title_label')) . '</span><input name="title" maxlength="' . LIST_TITLE_MAX . '" required placeholder="' . h(t('ml_new_ph')) . '"></label>' . $choice
        . list_visibility_field(false) . list_names_field()
        . '<div class="ml-edit-buttons"><a class="btn" href="' . h(url(['p'=>'lists'])) . '" data-ml-edit-cancel>' . h(t('ml_cancel')) . '</a>'
        . '<button type="submit" class="primary">' . site_icon('plus') . h(t('ml_create')) . '</button></div></form></details></div>';
}

// An edit of a list opens in a dialog (assets/app.js): Escape, Cancel or a click beside it close it, after a question when
// something was changed; without JavaScript it unfolds under its button and Cancel loads the page again
function list_dialog_attributes(string $title): string
{
    return ' data-ml-edit data-dialog-title="' . h($title) . '" data-discard-title="' . h(t('ml_discard')) . '" data-discard-q="' . h(t('ml_discard_q'))
        . '" data-discard-ok="' . h(t('ml_discard')) . '" data-keep="' . h(t('ml_keep_editing')) . '"';
}

function list_visibility_field(bool $public, string $more = ''): string
{
    return '<fieldset class="ml-vis"><legend>' . h(t('ml_visibility')) . '</legend>'
        . '<label><input type="radio" name="public" value="0"' . ($public ? '' : ' checked') . '> ' . h(t('ml_vis_private')) . '</label>'
        . '<label><input type="radio" name="public" value="1"' . ($public ? ' checked' : '') . '> ' . h(t('ml_vis_public')) . '</label>' . $more . '</fieldset>';
}

// op=pick: the inside of the dialog of the "+" (JSON {title, html}) or, without JavaScript, a page with the same forms.
function lists_pick_page(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $map = get_str('map', 120);
    $viewer = community_viewer();
    $sid = server_id();
    $code = 0;
    $error = '';
    $name = null;
    if (!lists_on() || all_servers_view()) [$code, $error] = [404, t('ml_off')];
    elseif ($viewer === null) [$code, $error] = [401, t('ml_signin')];
    elseif (($name = community_map_name($sid, $map)) === null) [$code, $error] = [404, t('fav_no_map')];
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        if ($error !== '') {
            http_response_code($code);
            echo json_encode(['error'=>$error, 'signin'=>$code === 401 ? player_signin_url() : ''], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return;
        }
        echo json_encode(['title'=>t('ml_add_title', $name), 'html'=>lists_pick_html($viewer, $sid, $name, '', '')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    if ($code === 401) redirect(player_signin_url());
    $back = get_str('back', 600);
    $anchor = get_str('anchor', 32);
    if (!preg_match('/^ml-[0-9a-f]{12}(?:-[0-9]{1,4})?$/D', $anchor)) $anchor = '';
    page_head(t('ml_add'), 'lists');
    echo '<p class="crumbs"><a href="' . h(community_back($back) . ($anchor !== '' ? '#' . $anchor : '')) . '">' . site_icon('prev') . h(t('ml_back')) . '</a></p>';
    if ($error !== '') {
        http_response_code($code);
        echo '<section class="card"><p class="dim">' . h($error) . '</p></section>';
        page_foot();
        return;
    }
    // the forms come back here (this page keeps the way back of the page before)
    echo '<h1>' . site_icon('lists') . h(t('ml_add_title', $name)) . '</h1><section class="card ml-pick-page">'
        . lists_pick_html($viewer, $sid, $name, community_here(), '') . '</section>';
    page_foot();
}

// op=many: the inside of the dialog for the maps ticked on "All maps" (JSON {html}); only for app.js, which
// ticks them (a page without JavaScript has no boxes)
function lists_many_page(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: application/json; charset=utf-8');
    $viewer = community_viewer();
    $error = !lists_on() || all_servers_view() ? [404, t('ml_off')] : ($viewer === null ? [401, t('ml_signin')] : null);
    if ($error !== null) {
        http_response_code($error[0]);
        echo json_encode(['error'=>$error[1], 'signin'=>$error[0] === 401 ? player_signin_url() : ''], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    // the query of the page with the boxes, as community_here gives it (the form's way back without JavaScript)
    $back = get_str('back', 600);
    if (strlen($back) > 600 || !preg_match('/^[A-Za-z0-9_.~%+=&;-]*$/D', $back)) $back = '';
    echo json_encode(['html'=>lists_many_html($viewer, server_id(), $back)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function page_list(): void
{
    if (!lists_on()) {
        page_error(404, t('not_found'));
        return;
    }
    $id = get_int('id', 0);
    $l = list_row($id);
    if ($l === null || !list_visible($l)) {
        page_error(404, t('not_found'));
        return;
    }
    $sid = (int) $l['server_id'];
    $download = get_str('download', 4);
    // a list lives on its server: its page opens there (also from the view of all servers)
    if (all_servers_view() || $sid !== server_id()) redirect(list_url($l, in_array($download, ['txt', 'zip'], true) ? ['download'=>$download] : []));
    if ($download === 'txt') {
        list_download_txt($l);
        return;
    }
    if ($download === 'zip') {
        list_download_zip($l);
        return;
    }
    // a random order to look around in: its draw stands in the address (lib/util.php draw_or_new)
    $draw = get_str('order', 320) === 'random' ? draw_or_new() : 0;
    if (!list_public($l) || $draw) header('X-Robots-Tag: noindex, nofollow');
    $own = list_own($l);
    $edit = list_editable($l);
    // the stars of a public list (lib/social.php: not the owner's own) and the views of its page
    $rated = list_public($l) && rating_kind_open('list', $sid);
    if ($rated) rating_post('list', (string) $id, ['s'=>$sid, 'p'=>'list', 'id'=>$id], (string) $l['title']);
    list_hit($l, 'view');
    $author = row('SELECT id AS mid, display, home_sid, home_pid FROM zs_web_members WHERE owner=UNHEX(?)', [(string) $l['owner_hex']]) ?? [];
    [$name, $link] = list_author($l + $author);
    $items = list_items($id);
    page_head((string) $l['title'], 'lists', list_public($l) ? mb_substr((string) $l['note'], 0, 150) : '');
    echo '<p class="crumbs"><a href="' . h(url(['p'=>'lists'])) . '">' . site_icon('prev') . h(t('ml_title')) . '</a></p>';
    $rating = $rated ? rating_tile(rating_widget('list', (string) $id, ['s'=>$sid, 'p'=>'list', 'id'=>$id], '', (string) $l['title']), 'stars_list') : '';
    echo '<header class="ml-head' . ($rating !== '' ? ' has-rating' : '') . '" id="list-' . $id . '"><div class="ml-head-main"><h1>' . site_icon('lists') . h((string) $l['title'])
        . '</h1><p class="ml-head-meta">' . (list_official($l) ? list_official_badge() . ' ' : '');
    if ($own || community_can_moderate()) {
        echo $l['state'] === 'hidden' ? '<span class="badge bad">' . h(t('ml_hidden')) . '</span> '
            : '<span class="badge' . ($l['visibility'] === 'public' ? ' info' : '') . '">' . h(t($l['visibility'] === 'public' ? 'ml_public' : 'ml_private')) . '</span> ';
    }
    $who = $link !== '' ? '<a href="' . h($link) . '">' . h($name) . '</a>' : h($name);
    echo str_replace('%NAME%', $who, h(t('ml_by', '%NAME%'))) . ' · ' . list_meta($l) . '</p>';
    if (($stats = list_stats($l, true)) !== '') echo '<p class="ml-head-stats">' . $stats . '</p>';
    if ((string) $l['note'] !== '') echo '<p class="ml-note">' . nl2br(h((string) $l['note']), false) . '</p>';
    echo '</div>' . $rating . '</header>';
    if ($l['state'] === 'hidden') {
        $why = trim((string) $l['hidden_reason']);
        echo '<p class="note warn">' . site_icon('hidden') . ' ' . h($why !== '' ? t('ml_hidden_note', $why) : t('ml_hidden_note_plain')) . '</p>';
    } elseif ($own && $l['visibility'] !== 'public') {
        echo '<p class="note info">' . site_icon('hidden') . ' ' . h(t('ml_private_note')) . '</p>';
    }
    if (list_public($l) && lists_in_game([(int) $l['server_id']])) {
        echo '<p class="dim small ml-game-hint">' . site_icon('server') . ' ' . str_replace('%CMD%', '<code>!list ' . $id . '</code>', h(t('ml_in_game', '%CMD%'))) . '</p>';
    }
    if ($edit) echo list_names_offers($l, $items);
    list_actions($l, $own, $edit, $items);
    list_maps_table($l, $edit, $items, $draw);
    page_foot();
}

// The buttons of a list: the pin, the TXT, the ZIP, the link; the edit ($edit: list_editable), the owner's delete; the
// moderation's hide and the admin's mark of a list of the server.
function list_actions(array $l, bool $own, bool $edit, array $items): void
{
    $sid = (int) $l['server_id'];
    $id = (int) $l['id'];
    $viewer = community_viewer();
    $action = h(url(['s'=>$sid, 'p'=>'community']));
    $here = h(community_here());
    $common = csrf_field() . '<input type="hidden" name="list" value="' . $id . '"><input type="hidden" name="back" value="' . $here . '">'
        . '<input type="hidden" name="anchor" value="list-' . $id . '">';
    echo '<div class="ml-actions">';
    // another member's list goes to the favourites (a heart: the same row as a pin, the hearts are its pins),
    // one's own list is pinned (first in the dialog of the "+")
    [$onWord, $offWord, $icon, $class] = $own ? [t('ml_unpin'), t('ml_pin'), 'pin', 'ml-pin-btn'] : [t('ml_fav_remove'), t('ml_fav_add'), 'heart', 'ml-heart-btn'];
    if ($viewer !== null && ($own || list_public($l))) {
        $pinned = (bool) val('SELECT 1 FROM zs_web_list_pins WHERE owner=UNHEX(?) AND list_id=?', [$viewer['owner'], $id]);
        echo '<form method="post" action="' . $action . '" class="inline" data-ml data-on="' . h($onWord) . '" data-off="' . h($offWord) . '">' . $common
            . '<input type="hidden" name="op" value="' . ($pinned ? 'listunpin' : 'listpin') . '">'
            . '<button type="submit" class="btn small ' . $class . ($pinned ? ' on' : '') . '" aria-pressed="' . ($pinned ? 'true' : 'false') . '">'
            . site_icon($icon) . '<span>' . h($pinned ? $onWord : $offWord) . '</span></button></form>';
    } elseif ($viewer === null && list_public($l) && community_set('fav_guest_login') && !is_admin()) {
        // a guest's heart leads to the sign-in, as the heart of a map does
        echo '<a class="btn small ml-heart-btn" href="' . h(player_signin_url()) . '">' . site_icon('heart') . '<span>' . h(t('ml_fav_add')) . '</span></a>';
    }
    if ($items) {
        echo list_downloads(['items' => count($items)] + $l)
            . '<button type="button" class="btn small" data-copy-text="' . h(implode("\n", array_column($items, 'name'))) . '" data-copied="' . h(t('ml_names_copied')) . '">' . site_icon('copy') . h(t('ml_names_copy')) . '</button>';
    }
    if (list_public($l)) {
        echo '<button type="button" class="btn small" data-copy-link="' . h(list_url($l)) . '" data-copied="' . h(t('ml_link_copied')) . '">'
            . site_icon('copy') . h(t('ml_copy_link')) . '</button>';
    }
    $cancel = '<a class="btn" href="' . h(list_url($l)) . '" data-ml-edit-cancel>' . h(t('ml_cancel')) . '</a>';
    if ($edit) {
        echo '<details class="ml-edit"' . list_dialog_attributes(t('ml_names_add') . ' · ' . $l['title']) . '><summary class="btn small">' . site_icon('plus') . h(t('ml_names_add')) . '</summary>'
            . '<form method="post" action="' . $action . '" class="ml-edit-form"' . list_names_attributes() . '>' . $common . '<input type="hidden" name="op" value="listnames">' . list_names_field()
            . '<div class="ml-edit-buttons">' . $cancel . '<button type="submit" class="primary">' . site_icon('plus') . h(t('ml_names_add')) . '</button></div></form></details>';
        echo '<details class="ml-edit"' . list_dialog_attributes(t('ml_edit') . ' · ' . $l['title']) . '><summary class="btn small">' . site_icon('edit') . h(t('ml_edit')) . '</summary>'
            . '<form method="post" action="' . $action . '" class="ml-edit-form">' . $common . '<input type="hidden" name="op" value="listedit">'
            . '<label><span>' . h(t('ml_title_label')) . '</span><input name="title" maxlength="' . LIST_TITLE_MAX . '" required value="' . h((string) $l['title']) . '"></label>'
            . '<label><span>' . h(t('ml_note_label')) . '</span><textarea name="note" maxlength="' . LIST_NOTE_MAX . '" rows="3">' . h((string) $l['note']) . '</textarea></label>'
            . ($own ? list_visibility_field($l['visibility'] === 'public', $l['state'] === 'hidden' ? '<p class="dim small">' . h(t('ml_hidden_vis_hint')) . '</p>' : '') : '')
            . '<div class="ml-edit-buttons">' . $cancel . '<button type="submit" class="primary">' . site_icon('save') . h(t('ml_save')) . '</button></div></form></details>';
    }
    if ($own) {
        echo '<form method="post" action="' . $action . '" class="inline" data-title="' . h(t('ml_delete')) . '" data-confirm="' . h(t('ml_delete_q', (string) $l['title'])) . '">'
            . csrf_field() . '<input type="hidden" name="op" value="listdelete"><input type="hidden" name="list" value="' . $id . '">'
            . '<input type="hidden" name="back" value="' . h('s=' . $sid . '&p=account&tab=lists') . '">'
            . '<button type="submit" class="btn small bad">' . site_icon('delete') . h(t('ml_delete')) . '</button></form>';
    }
    $mod = h(url(['s'=>$sid, 'p'=>'moderate', 't'=>'lists']));
    $keep = csrf_field() . '<input type="hidden" name="back" value="' . $here . '"><input type="hidden" name="list" value="' . $id . '">';
    // (the list of the page "Start here" is the server's by that choice)
    if (is_admin() && $l['visibility'] === 'public' && isset($l['official']) && ($l['official'] || !list_official($l))) {
        echo '<form method="post" action="' . $mod . '" class="inline">' . $keep . '<input type="hidden" name="op" value="' . ($l['official'] ? 'listplayer' : 'listofficial') . '">'
            . '<button type="submit" class="btn small" title="' . h(t('ml_official_help')) . '">' . site_icon('server') . h(t($l['official'] ? 'ml_official_off' : 'ml_official_on')) . '</button></form>';
    }
    // the moderation: a public list (not the moderator's own one; what an admin hid, an admin restores)
    if (!$own && $l['visibility'] === 'public' && list_moderatable($l)) {
        if ($l['state'] === 'ok') {
            echo '<details class="ml-edit ml-mod"' . list_dialog_attributes(t('ml_hide') . ' · ' . $l['title']) . '><summary class="btn small">' . site_icon('hidden') . h(t('ml_hide')) . '</summary>'
                . '<form method="post" action="' . $mod . '" class="ml-edit-form">' . $keep . '<input type="hidden" name="op" value="listhide">'
                . '<label><span>' . h(t('ml_reason')) . '</span><input name="reason" maxlength="200"></label>'
                . '<div class="ml-edit-buttons">' . $cancel . '<button type="submit" class="bad">' . site_icon('hidden') . h(t('ml_hide')) . '</button></div></form></details>';
        } elseif ($l['hidden_by'] !== 'admin' || is_admin()) {
            echo '<form method="post" action="' . $mod . '" class="inline">' . $keep . '<input type="hidden" name="op" value="listshow">'
                . '<button type="submit" class="btn small">' . site_icon('review') . h(t('ml_show')) . '</button></form>';
        } else {
            echo '<span class="dim small">' . h(t('ml_admin_hidden')) . '</span>';
        }
    }
    echo '</div>';
}

// The maps of a list: the picture and the name, in the rotation or not, the rating, the size, when it came; who may
// change it ($edit) takes a map off. The columns sort as on the other lists of maps.
function list_maps_table(array $l, bool $edit, array $items, int $draw = 0): void
{
    $sid = (int) $l['server_id'];
    $id = (int) $l['id'];
    echo '<section class="card flush ml-maps" id="list-maps">';
    if (!$items) {
        echo '<p class="dim pad">' . h(t('ml_empty')) . '</p></section>';
        return;
    }
    $rotation = [];
    foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
        if (is_array($row) && is_string($row['name'] ?? null)) $rotation[mb_strtolower($row['name'], 'UTF-8')] = $row;
    }
    // the measures of "All maps" (tools/thumbs.php), else the rotation's own
    $facts = allmaps_facts_read($sid);
    $scores = map_list_scores($items, 'name', [$sid]);
    $records = [];
    foreach ($items as $i => $it) {
        $low = (string) $it['target'];
        $rot = $rotation[$low] ?? null;
        $f = $facts[$low] ?? null;
        $w = $h = null;
        if (is_array($f) && count($f) === 5 && (int) $f[4] >= 0 && (int) $f[2] > 0) [$w, $h] = [(int) $f[2], (int) $f[3]];
        elseif (isset($rot['width'], $rot['height']) && (int) $rot['width'] > 0) [$w, $h] = [(int) $rot['width'], (int) $rot['height']];
        [$sum, $votes] = $scores[$low][$sid] ?? [0, 0];
        $records[] = ['pos'=>$i + 1, 'name'=>(string) $it['name'], 'target'=>$low, 'rotation'=>$rot !== null ? 1 : 0,
            'rating'=>$votes ? $sum / $votes : null, 'size'=>$w !== null ? $w * $h : null, 'w'=>$w, 'h'=>$h, 'added'=>(int) $it['created']];
    }
    $columns = ['pos'=>'pos', 'name'=>'name', 'rotation'=>'rotation', 'rating'=>'rating', 'size'=>'size', 'added'=>'added'];
    $order = table_order($columns);
    $records = $draw ? draw_order($records, $draw, static fn(array $r): string => $r['target']) : array_values(ordered_records($records, $order, $columns));
    [$off, $pages, $page, $per] = paging(count($records), get_int('page', 1), LIST_MAPS_PER_PAGE);
    $slice = array_slice($records, $off, $per);
    $params = ['p'=>'list', 'id'=>$id, 'order'=>$draw ? 'random' : order_param($order)];
    if (count($records) > 1) {
        echo '<div class="toolbar">' . order_field($params, ['' => t('order_list'), 'name' => t('allmaps_sort_az'), '-name' => t('allmaps_sort_za'), '-rating' => t('allmaps_sort_rated'),
            '-size' => t('allmaps_sort_area'), 'size' => t('allmaps_sort_areaup'), '-added' => t('order_added'), 'random' => t('allmaps_sort_random')], 'list-maps') . '</div>';
    }
    $head = static fn(string $key, string $label, string $class = '') => order_header($key, $label, $order, $params, $class, 'list-maps');
    $mine = rating_map_votes($sid, array_column($slice, 'name'));
    // a name links to the map's page only when the map has statistics (as on the map rotation and "All maps")
    $stats = registered_map_names($sid, array_column($slice, 'name'));
    // a map the server has no more (no file in its map folders, not in the rotation): marked, when the folders are known
    $folders = asset_dirs('pms', $sid) !== [];
    echo '<div class="scroll"><table class="list stack-sm ml-table"><thead><tr>' . $head('pos', '#', 'r cell-rank') . $head('name', t('map'))
        . $head('rotation', t('ml_in_rotation')) . $head('rating', t('stars_map')) . $head('size', rot_label('Dimensions', 'Wymiary'), 'r')
        . $head('added', t('ml_added_at'), 'r') . ($edit ? '<th scope="col" class="row-actions"><span class="sr-only">' . h(t('ml_remove')) . '</span></th>' : '') . '</tr></thead><tbody>';
    $action = h(url(['s'=>$sid, 'p'=>'community']));
    foreach ($slice as $r) {
        $gone = $folders && !$r['rotation'] && asset_find('pms', $r['name'] . '.pms', $sid) === null;
        $mark = $gone ? '<span class="badge warn" title="' . h(t('ml_missing')) . '">' . site_icon('warning') . '<span class="sr-only">' . h(t('ml_missing')) . '</span></span>' : '';
        echo '<tr><td class="r dim cell-rank">' . $r['pos'] . '</td><td class="cell-main">' . map_cell($r['name'], 'xs', $sid, null, true, '', isset($stats[mb_strtolower($r['name'])]), list_add_button($sid, $r['name']) . $mark) . '</td>'
            . '<td>' . ($r['rotation'] ? '<span class="badge ok">' . h(t('ml_in_rotation')) . '</span>' : '<span class="dim">–</span>') . '</td>'
            . '<td class="map-score">' . map_list_stars($scores, $r['name'], [$sid], $mine) . '</td>'
            . '<td class="r nowrap">' . ($r['w'] !== null ? h($r['w'] . ' × ' . $r['h']) : '<span class="dim">–</span>') . '</td>'
            . '<td class="r dim nowrap">' . h(fmt_date(date('Y-m-d H:i:s', $r['added']), false)) . '</td>';
        if ($edit) {
            echo '<td class="row-actions"><form method="post" action="' . $action . '" class="inline" data-ml data-ml-remove>' . csrf_field() . '<input type="hidden" name="op" value="listdel">'
                . '<input type="hidden" name="list" value="' . $id . '"><input type="hidden" name="map" value="' . h($r['name']) . '">'
                . '<input type="hidden" name="back" value="' . h(community_here()) . '"><input type="hidden" name="anchor" value="list-maps">'
                . '<button type="submit" class="btn small icon-only" title="' . h(t('ml_remove')) . '" aria-label="' . h(t('ml_remove_map', $r['name'])) . '">' . site_icon('reject') . '</button></form></td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params + ['draw'=>$draw ?: ''], 'list-maps') . '</section>';
}

// a file name of the list's title (the ASCII name list-<id> stays for the browsers that read only it)
function list_file_name(array $l, string $ext): string
{
    $title = trim((string) preg_replace('/[\/\\\\:*?"<>|\x00-\x1F\x7F]+/u', '_', (string) $l['title']), " .\t");
    return ($title !== '' ? $title : 'list-' . (int) $l['id']) . '.' . $ext;
}

// The names of the maps, one a line (CRLF, as the TXT of the rotation): a mapslist.txt of the list.
function list_download_txt(array $l): void
{
    $names = array_column(list_items((int) $l['id']), 'name');
    $body = $names ? implode("\r\n", $names) . "\r\n" : '';
    // a download of the list (list_hit: a GET, once a day for a visitor)
    if ($names) list_hit($l, 'download');
    session_write_close();
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="list-' . (int) $l['id'] . '.txt"; filename*=UTF-8\'\'' . rawurlencode(list_file_name($l, 'txt')));
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo $body;
}

// The maps of a list with their textures and sceneries in one stored ZIP of a known length (a broken download goes
// on with a range): the files the server has, each once; what is missing is named in missing-assets.txt.
function list_zip_layout(array $l): array
{
    $sid = (int) $l['server_id'];
    $files = $entries = $seen = $missing = [];
    $total = 0;
    // first which files and how much: a list too large is refused before anything is read for its CRC-32
    foreach (list_items((int) $l['id']) as $it) {
        $name = (string) $it['name'];
        $file = asset_name_ok($name . '.pms') ? asset_find('pms', $name . '.pms', $sid) : null;
        $d = $file !== null ? pms_file_details($file) : null;
        if ($d === null) {
            $missing[] = 'maps/' . $name . '.pms';
            continue;
        }
        [$needs, $miss] = pms_dependency_files($sid, $d);
        array_push($missing, ...$miss);
        foreach (['maps/' . basename($file) => $file] + $needs as $zipName => $path) {
            $key = strtolower((string) $zipName);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            clearstatcache(true, $path);
            $st = @stat($path);
            if ($st === false || ($st['mode'] & 0170000) !== 0100000 || (int) $st['size'] > ZIP_FILE_MAX) {
                $missing[] = (string) $zipName;
                continue;
            }
            $total += (int) $st['size'];
            if ($total > LIST_ZIP_MAX) throw new LengthException('list too large');
            $files[] = [(string) $zipName, $path, (int) $st['size'], (int) $st['mtime']];
        }
    }
    $cache = zip_crc_cache($sid);
    foreach ($files as [$zipName, $path, $size, $mtime]) {
        $c = $cache[$path] ?? null;
        $crc = $c !== null && $c[1] === $size && $c[2] === $mtime ? $c[0] : file_crc32($path, $size, $mtime);
        if ($crc === null) $missing[] = $zipName;
        else $entries[] = ['name'=>$zipName, 'file'=>$path, 'size'=>$size, 'mtime'=>$mtime, 'crc'=>$crc, 'dos'=>zip_dos($mtime)];
    }
    if ($missing) {
        // its time is the list's: the same bytes in every request, so a download goes on with a range
        $text = implode("\r\n", array_values(array_unique($missing))) . "\r\n";
        $entries[] = ['name'=>'missing-assets.txt', 'data'=>$text, 'size'=>strlen($text), 'mtime'=>(int) $l['updated'], 'crc'=>crc32($text), 'dos'=>zip_dos((int) $l['updated'])];
    }
    $sig = hash('sha256', json_encode(array_map(static fn($e) => [$e['name'], $e['size'], $e['mtime'], $e['crc']], $entries), JSON_THROW_ON_ERROR));
    return zip_stored_layout($entries) + ['etag'=>substr($sig, 0, 32)];
}

function list_download_zip(array $l): void
{
    $sid = (int) $l['server_id'];
    if (!community_set('list_zip') || !allmaps_downloads_allowed($sid)) {
        page_error(404, t('ml_zip_off'));
        return;
    }
    if (!list_items((int) $l['id'])) {
        page_error(404, t('ml_empty'));
        return;
    }
    // the layout reads every file without a kept CRC: a network asks for it 20 times in 10 minutes at most, HEAD
    // as well (the slot below guards the transfer, which comes after it)
    if (!client_rate_ok('list-zip-' . $sid, 20, 600)) client_rate_refuse(60);
    try {
        $layout = list_zip_layout($l);
    } catch (LengthException $e) {
        page_error(413, t('ml_zip_big', allmaps_size_text(LIST_ZIP_MAX)));
        return;
    }
    $size = $layout['size'];
    $etag = '"' . $layout['etag'] . '"';
    $part = download_range($size, $etag);
    if ($part === null) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        return;
    }
    $head = $_SERVER['REQUEST_METHOD'] === 'HEAD';
    // slots of their own: two at once, a hundred a day on a server (a network a quarter of it) and one at a time
    // from a network; the archives of All maps keep theirs
    if (!$head && !($slot = download_slot($sid, 'list-transfer-' . $sid, 2, 100, 'list-' . $sid, true, 'list', 1800))) return;
    // a download from its first byte (not a resumed one) counts once a day for a visitor
    if (!$head && $part[0] === 0) list_hit($l, 'download');
    zip_download_headers('attachment; filename="list-' . (int) $l['id'] . '.zip"; filename*=UTF-8\'\'' . rawurlencode(list_file_name($l, 'zip')), $etag, $size, $part);
    if ($head) return;
    $sent = 0;
    zip_stored_send($layout, $part[0], $part[1], 1200, 32768, $sent);
}
