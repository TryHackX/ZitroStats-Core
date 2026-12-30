<?php
// The tab "All maps" (lib/allmaps.php): a card for every map file of the server, with its picture (the
// preview opens on a click), its heart and rating, its size and date, whether the rotation has it and a link to
// its page; the map with its textures and sceneries as a ZIP; the whole collection as one ZIP (streamed). An
// admin adds the map to the rotation or removes it, a moderator adds it, a player asks for it (lib/requests.php).
declare(strict_types=1);
require_once __DIR__ . '/map-packages.php';

// $group: in the view of several servers the ones that stand on the same map files, with the one whose folder has them first
// (allmaps_network); the list is theirs together then
function page_allmaps(array $group = []): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        page_error(405, t('not_found'));
        return;
    }
    $sid = $group[0] ?? server_id();
    $group = $group ?: [$sid];
    $together = count($group) > 1;
    if (!allmaps_visible($sid)) {
        page_error(404, t('not_found'));
        return;
    }
    $download = get_str('download', 4);
    if ($download === 'map') {
        allmaps_download_map($sid, get_str('map', 120));
        return;
    }
    if ($download === 'pack') {
        allmaps_download_pack($sid, get_str('variant', 4));
        return;
    }
    $settings = allmaps_settings();
    $index = allmaps_index($sid);
    $kinds = allmaps_kinds($index);
    $q = get_str('q', 64);
    $kind = get_str('kind', 9);
    if ($kind !== '-' && ($kind === '' || !array_key_exists($kind, $kinds))) $kind = '';
    $sort = get_str('sort', 8);
    if (!in_array($sort, ALLMAPS_SORTS, true)) $sort = 'az';
    // a random order to look around in; the button "Shuffle" asks for it whatever order the field says
    if (get_str('draw', 3) === 'new') $sort = 'random';
    $draw = $sort === 'random' ? draw_or_new(['sort' => 'random']) : 0;
    // of several servers: in the rotation of any of them, with statistics on any of them
    $rotations = array_filter(array_combine($group, array_map('allmaps_rotation', $group)), 'is_array');
    $rotation = $rotations ? array_replace(...array_values($rotations)) : null;
    $rot = get_str('rot', 3);
    if ($rotation === null || !in_array($rot, ['in', 'out'], true)) $rot = '';
    $played = array_combine($group, array_map('allmaps_profiles', $group));
    $profiles = array_replace(...array_values(array_reverse($played)));
    $rec = get_str('rec', 3);
    if (!in_array($rec, ['yes', 'no'], true)) $rec = '';
    // the orders by a map's measures and by its rating: a map without the value comes last
    $measures = in_array($sort, ALLMAPS_MEASURE_SORTS, true) ? allmaps_measures($sid, $index) : [];
    $keys = [];
    foreach ($measures as $i => [$w, $h, $polys]) $keys[$i] = str_starts_with($sort, 'area') ? $w * $h : $polys;
    if (in_array($sort, ALLMAPS_RATING_SORTS, true)) $keys = allmaps_rating_keys($sid, $index, $sort);
    $found = allmaps_find($index, $q, $kind, $rotation, $rot, $profiles, $rec, $sort, $keys, $draw);
    // only the maps with published teleports or launch pads (lib/tele.php)
    $teleOn = tele_server_on($sid);
    $tele = $teleOn && get_str('tele', 1) === '1' ? '1' : '';
    if ($tele !== '') {
        $marked = tele_published_for($sid, array_map(static fn(int $i): string => $index['names'][$i], $found));
        $found = array_values(array_filter($found, static fn(int $i): bool => isset($marked[mb_strtolower($index['names'][$i], 'UTF-8')])));
    }
    [$off, $pages, $page, $per] = paging(count($found), get_int('page', 1), $settings['per_page']);
    $params = ['p' => 'allmaps', 'q' => $q, 'kind' => $kind, 'rot' => $rot, 'rec' => $rec, 'sort' => $sort === 'az' ? '' : $sort, 'tele' => $tele,
        'draw' => $draw ?: ''];


    // the rotation's package form, as on the map rotation page: it posts there, its receipt comes back here
    // (the package of a server with shared map files goes to their lead, which holds its receipt)
    $receipt = get_str('receipt', 64);
    $receiptSid = $receipt !== '' ? rotation_receipt_server([$sid], $receipt) : null;
    $dir = $receiptSid !== null ? rotation_dir($receiptSid) : null;
    if ($receipt !== '' && !$dir) {
        page_error(404, t('not_found'));
        return;
    }
    // creating the one-use challenge requires the open session: page_head releases it
    ob_start();
    rotation_upload_form([$sid], 'allmaps');
    $uploadForm = ob_get_clean();

    // thousands of pages of filters and orders are no pages for a search engine
    header('X-Robots-Tag: noindex, nofollow');
    $title = t('nav_allmaps');
    page_head($title, 'allmaps');
    $servers = registered_servers();
    $servers_of = static fn(array $ids): string => implode(' + ', array_map(static fn(int $id): string => (string) ($servers[$id]['name'] ?? '#' . $id), $ids));
    echo '<h1>' . site_icon('allmaps') . ' ' . h($title) . ' <small>' . h($together ? $servers_of($group) : server_name()) . '</small></h1>';
    echo '<p class="dim allmaps-intro">' . h(t($together ? 'allmaps_intro_shared' : 'allmaps_intro')) . '</p>';
    if ($receipt !== '') rotation_receipt_card($dir, $receiptSid, $receipt);
    echo $uploadForm;
    if ($uploadForm !== '' || $receipt !== '') echo '<script defer src="' . h(asset('map-packages.js')) . '"></script>';
    allmaps_pack_bar($sid);

    $select = static function (string $name, string $label, array $options, string $value): string {
        $html = '<label><span>' . h($label) . '</span><select name="' . h($name) . '">';
        foreach ($options as $key => $text) {
            $html .= '<option value="' . h((string) $key) . '"' . ((string) $key === $value ? ' selected' : '') . '>' . h($text) . '</option>';
        }
        return $html . '</select></label>';
    };
    $kindOptions = ['' => t('allmaps_kind_any')];
    foreach ($kinds as $k => $count) {
        $k = (string) $k;
        $kindOptions[$k === '' ? '-' : $k] = ($k === '' ? t('allmaps_kind_none') : $k . '_') . ' (' . fmt_num($count) . ')';
    }
    echo '<form method="get" class="card allmaps-filters" role="search" aria-label="' . h(t('allmaps_filters')) . '">'
        . '<input type="hidden" name="p" value="allmaps"><input type="hidden" name="s" value="' . h($together ? server_scope_param() : (string) $sid) . '">'
        . '<label class="allmaps-search"><span>' . h(t('find_map')) . '</span><input type="search" name="q" value="' . h($q)
        . '" maxlength="64" placeholder="' . h(t('allmaps_search_ph')) . '"></label>'
        . $select('kind', t('allmaps_kind'), $kindOptions, $kind);
    if ($rotation !== null) {
        echo $select('rot', t('allmaps_rot'), ['' => t('allmaps_rot_any'), 'in' => t('allmaps_rot_in'), 'out' => t('allmaps_rot_out')], $rot);
    }
    if ($teleOn) echo $select('tele', t('tl_badge'), ['' => t('tl_filter_any'), '1' => t('tl_filter_only')], $tele);
    echo $select('rec', t('allmaps_rec'), ['' => t('allmaps_rec_any'), 'yes' => t('allmaps_rec_yes'), 'no' => t('allmaps_rec_no')], $rec)
        . $select('sort', t('allmaps_sort'), array_combine(ALLMAPS_SORTS, array_map(static fn(string $s): string => t('allmaps_sort_' . $s), ALLMAPS_SORTS)), $sort)
        . '<div class="allmaps-buttons"><button class="primary">' . site_icon('search') . ' ' . h(t('search')) . '</button>'
        . draw_button($draw > 0);
    if ($q !== '' || $kind !== '' || $rot !== '' || $rec !== '' || $sort !== 'az' || $tele !== '') {
        echo '<a class="btn" href="' . h(url(['p' => 'allmaps'])) . '">' . site_icon('reset') . ' ' . h(t('allmaps_clear')) . '</a>';
    }
    echo '</div></form>';

    $total = count($index['names']);
    $unmeasured = in_array($sort, ALLMAPS_MEASURE_SORTS, true) ? count(array_filter($found, static fn(int $i): bool => !isset($keys[$i]))) : 0;
    // a signed-in member ticks many maps (also on other pages and searches) and puts them into a list at once
    $many = $found && lists_on() && community_viewer() !== null && !all_servers_view();
    echo '<div class="allmaps-count-row"><p class="allmaps-count" role="status">' . h(t('allmaps_count', fmt_num(count($found)), fmt_num($total)))
        . ($pages > 1 ? ' · ' . h(t('page_num', $page)) . ' / ' . fmt_num($pages) : '')
        . ($unmeasured ? ' · <span class="dim">' . h(t('allmaps_unmeasured', fmt_num($unmeasured))) . '</span>' : '') . '</p>';
    if ($many) {
        echo '<button type="button" class="btn small ml-select-toggle" data-ml-select aria-pressed="false" data-on="' . h(t('ml_select_end'))
            . '" data-off="' . h(t('ml_select')) . '" hidden>' . site_icon('check') . '<span>' . h(t('ml_select')) . '</span></button>';
    }
    echo '</div>';
    if (!$found) {
        echo '<p class="card dim">' . h($total ? t('allmaps_nothing') : t('allmaps_empty')) . '</p>';
        page_foot();
        return;
    }
    $shown = array_slice($found, $off, $per);
    $names = array_map(static fn(int $i): string => $index['names'][$i], $shown);
    // the hearts, ratings and requests of the page: one query each
    $favs = community_heart_mode() === 'toggle' ? community_fav_marks($sid, $names) : [];
    $rated = has_table('zs_web_ratings');
    $scores = $rated ? map_list_scores(array_map(static fn(string $n): array => ['name' => $n], $names), 'name', $group) : [];
    $mine = $rated && !$together ? rating_map_votes($sid, $names) : [];
    $requests = map_change_on($sid) ? requests_open_for($sid, $names) : [];
    $kinds = climb_map_kinds($sid, $names);
    $zip = allmaps_settings()['downloads'];
    // who sent the maps of the page (lib/uploads.php)
    $credits = upload_credits($sid, $names);
    $teles = $teleOn ? tele_published_for($sid, $names) : [];
    // the grid shows 1, 2, 3, 4 or 6 columns (by the width it has): every page size (ALLMAPS_PER_PAGE) fills its rows
    echo '<div class="allmaps-shelf"><ul class="allmaps-grid">';
    foreach ($shown as $i) {
        $name = $index['names'][$i];
        $lower = mb_strtolower($name);
        $thumb = allmaps_thumb_url($sid, $name, $index['sizes'][$i], $index['times'][$i]);
        $picture = $thumb !== ''
            ? '<img class="thumb card-thumb" src="' . h($thumb) . '" width="' . ALLMAPS_THUMB . '" height="' . (int) round(ALLMAPS_THUMB * THUMB_RATIO)
                . '" alt="" loading="lazy" decoding="async" data-retry>'
            : '<span class="thumb card-thumb thumb-none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('allmaps') . '</span>';
        // every map links to its page, as on the map rotation (one without statistics opens its file's page): of several servers
        // to the first one that has its statistics
        $at = array_values(array_filter($group, static fn(int $id): bool => isset($played[$id][$lower])));
        $caption = '<a href="' . h(url(['s' => $at[0] ?? $sid, 'p' => 'map', 'map' => $profiles[$lower] ?? $name])) . '"'
            . (isset($profiles[$lower]) ? ' title="' . h($name . ' · ' . t('allmaps_stats')) . '"' : '') . '>' . h($name) . '</a>';
        $badges = '';
        $in = array_values(array_filter(array_keys($rotations), static fn(int $id): bool => isset($rotations[$id][$lower])));
        if ($in) $badges .= '<span class="badge ok">' . h($together ? t('allmaps_rot_on', $servers_of($in)) : t('allmaps_rot_in')) . '</span>';
        if ($at) $badges .= '<span class="badge info">' . h(t('allmaps_rec_yes')) . '</span>';
        $badges .= climb_kind_label($kinds[$lower] ?? null, false, 'badge warn') . ltrim(tele_badge($teles[mb_strtolower($name, 'UTF-8')] ?? null))
            . requests_badge($requests[$lower] ?? []);
        echo '<li class="allmap"><div class="allmap-media">' . map_preview_link($name, $sid, $picture)
            . ($badges !== '' ? '<span class="allmap-badges">' . $badges . '</span>' : '')
            . ($many ? '<label class="allmap-check" hidden><input type="checkbox" value="' . h($name) . '" data-ml-check><span class="sr-only">'
                . h(t('ml_select_map', $name)) . '</span></label>' : '') . '</div>'
            . '<div class="allmap-body"><div class="allmap-title"><strong class="allmap-name" title="' . h($name) . '">' . $caption . '</strong>'
            . map_acts(community_list_heart($sid, $name, $favs), list_add_button($sid, $name)) . '</div>'
            . '<span class="allmap-meta">' . h(allmaps_size_text((int) $index['sizes'][$i])) . ' · <time datetime="' . h(date('Y-m-d', $index['times'][$i])) . '">'
            . h(date('Y-m-d', $index['times'][$i])) . '</time>'
            // the measure the cards are ordered by
            . (isset($measures[$i]) ? ' · ' . h(str_starts_with($sort, 'area') ? fmt_num($measures[$i][0]) . ' × ' . fmt_num($measures[$i][1])
                : t('allmaps_polys', fmt_num($measures[$i][2]))) : '') . '</span>'
            . (isset($credits[$lower]) ? '<span class="allmap-meta allmap-credit" title="' . h(t('up_credit_hint')) . '">' . site_icon('upload') . ' '
                . h(t($credits[$lower]['kind'] === 'updated' ? 'up_credit_line_upd' : 'up_credit_line', $credits[$lower]['name'])) . '</span>' : '');
        if ($rated) echo '<span class="allmap-score">' . map_list_stars($scores, $name, $group, $mine) . '</span>';
        // the requests stand on the picture: no number on the button
        $actions = ($zip ? allmaps_zip_link($sid, $name, true) : '') . map_change_button($sid, $name, []);
        if ($actions !== '') echo '<div class="allmap-actions">' . $actions . '</div>';
        echo '</div></li>';
    }
    echo '</ul>';
    if ($many) {
        // the names of every map found, for "Select all found", when they fit into one list
        $most = (int) community_set('list_items_max');
        $every = $pages > 1 && count($found) <= $most ? array_map(static fn(int $i): string => (string) $index['names'][$i], $found) : [];
        echo '<div class="ml-bulk" data-ml-bulk="' . h(url(['s' => $sid, 'p' => 'lists', 'op' => 'many', 'back' => community_here()])) . '" data-ml-server="' . (int) $sid
            . '" data-ml-max="' . $most . '" data-count-text="' . h(t('ml_selected_n', '%s')) . '" data-title-text="' . h(t('ml_many_title', '%s'))
            . '" data-go-text="' . h(t('ml_many_go', '%s')) . '" data-max-text="' . h(t('ml_full_items', fmt_num($most)))
            . '" data-open-text="' . h(t('ml_many_open')) . '" data-close-text="' . h(t('ml_close')) . '" data-end-title="' . h(t('ml_select_leave'))
            . '" data-end-q="' . h(t('ml_select_leave_q', '%s')) . '" data-end-ok="' . h(t('ml_select_drop')) . '" data-end-keep="' . h(t('ml_select_go_on')) . '"'
            . ($every ? ' data-ml-all="' . h(json_encode($every, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) . '"' : '') . ' hidden>'
            . '<span class="ml-bulk-count" data-ml-count aria-live="polite"></span>'
            . '<span class="ml-bulk-tools"><button type="button" class="btn small" data-ml-page>' . site_icon('check') . h(t('ml_select_page')) . '</button>'
            . ($every ? '<button type="button" class="btn small" data-ml-every>' . site_icon('check') . h(t('ml_select_all', fmt_num(count($every)))) . '</button>' : '')
            . '<button type="button" class="btn small" data-ml-clear>' . site_icon('reset') . h(t('ml_select_clear')) . '</button></span>'
            . '<button type="button" class="primary ml-bulk-add" data-ml-add>' . site_icon('plus') . h(t('ml_add')) . '</button>'
            . '<button type="button" class="ml-bulk-end" data-ml-end title="' . h(t('ml_select_end')) . '" aria-label="' . h(t('ml_select_end')) . '">' . site_icon('reject') . '</button>'
            . '<p class="ml-bulk-help dim small">' . h(t('ml_select_help')) . '</p></div>';
    }
    echo '</div>' . pager($page, $pages, $params);
    // under the maps too: whoever has looked at them all wants others
    if ($draw) {
        echo '<p class="allmaps-again"><a class="btn" href="' . h(url(['draw' => 'new'] + $params)) . '" rel="nofollow" title="' . h(t('allmaps_shuffle_hint')) . '">'
            . site_icon('shuffle') . ' ' . h(t('allmaps_shuffle_again')) . '</a></p>';
    }
    page_foot();
}

// The whole collection as one ZIP: its two archives with their sizes, or how far their preparing is.
function allmaps_pack_bar(int $sid): void
{
    $variants = allmaps_pack_variants();
    if (!$variants) return;
    $state = allmaps_pack_state($sid);
    // archives nobody prepared yet: an admin sees where to do it, a visitor nothing
    if (!$state['fresh'] && !allmaps_pack_begun($sid)) {
        if (!is_admin()) return;
        echo '<section class="card allmaps-pack" aria-labelledby="allmaps-pack-title"><h2 class="allmaps-pack-title" id="allmaps-pack-title">' . site_icon('box') . ' '
            . h(t('allmaps_pack')) . '</h2><span class="dim">' . h(t('allmaps_pack_state_none')) . '</span><a class="action" href="'
            . h(url(['p' => 'admin', 'a' => 'settings']) . '#allmaps') . '">' . site_icon('box') . ' ' . h(t('allmaps_pack_build')) . '</a></section>';
        return;
    }
    echo '<section class="card allmaps-pack" aria-labelledby="allmaps-pack-title"><h2 class="allmaps-pack-title" id="allmaps-pack-title">' . site_icon('box') . ' '
        . h(t('allmaps_pack')) . '</h2>';
    if ($state['fresh']) {
        foreach ($variants as $variant) {
            $v = $state['variants'][$variant];
            echo '<a class="action" rel="nofollow" href="' . h(url(['p' => 'allmaps', 's' => $sid, 'download' => 'pack', 'variant' => $variant])) . '">'
                . site_icon('download') . ' ' . h(t('allmaps_pack_' . $variant)) . ' · ZIP · ' . h(allmaps_size_text((int) $v['bytes']))
                . ' <span class="dim">(' . h(t('allmaps_pack_files', fmt_num((int) $v['files']))) . ')</span></a>';
        }
        echo '<small class="dim">' . h(t('allmaps_pack_help')) . '</small>';
    } else {
        $total = (int) ($state['total'] ?? 0);
        $share = ($state['status'] ?? '') === 'building' && $total > 0 ? (int) floor(100 * (int) ($state['done'] ?? 0) / $total) : null;
        echo '<span class="dim">' . site_icon('pending') . ' ' . h($share === null ? t('allmaps_pack_wait') : t('allmaps_pack_building', $share)) . '</span>';
        allmaps_pack_refresh_later($sid);
    }
    echo '</section>';
}

// One map with its texture, the texture's edges and its sceneries as a ZIP (built in memory; missing files are
// listed in missing-assets.txt as in the rotation's archives).
function allmaps_download_map(int $sid, string $name): void
{
    if (!allmaps_settings()['downloads']) {
        page_error(404, t('not_found'));
        return;
    }
    $file = asset_name_ok($name . '.pms') ? asset_find('pms', $name . '.pms', $sid) : null;
    $d = $file !== null ? pms_file_details($file) : null;
    if ($d === null) {
        page_error(404, t('not_found'));
        return;
    }
    [$files, $missing] = pms_dependency_files($sid, $d);
    map_zip_send($sid, pathinfo($file, PATHINFO_FILENAME), ['maps/' . basename($file) => $file] + $files, $missing);
}

// The whole collection as one stored ZIP, streamed with its length known (a range continues a broken download).
function allmaps_download_pack(int $sid, string $variant): void
{
    if (!in_array($variant, allmaps_pack_variants(), true)) {
        page_error(404, t('not_found'));
        return;
    }
    $layout = allmaps_pack_layout($sid, $variant);
    if ($layout === null) {
        // not ready: it gets ready in the background once the admin prepared it (or began to)
        if (!allmaps_pack_begun($sid)) {
            page_error(404, t('not_found'));
            return;
        }
        allmaps_pack_refresh_later($sid);
        header('Retry-After: 120');
        page_error(503, t('allmaps_pack_wait'));
        return;
    }
    // the archive server sends it (tools/pack_server.py): PHP checks the day's limit and signs the way there
    if (allmaps_pack_server() !== '') {
        if (!allmaps_pack_budget_ok($sid)) return;
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if (!allmaps_pack_server_up()) {
            header('Retry-After: 60');
            page_error(503, t('allmaps_pack_down'));
            return;
        }
        header('Location: ' . allmaps_pack_link($sid, $variant), true, 303);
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
    // the day's limit (it counts the data sent: allmaps_pack_charge below), then a slot
    if (!$head && (!allmaps_pack_budget_ok($sid) || !($slot = allmaps_pack_slot($sid)))) return;
    zip_download_headers('attachment; filename="soldat-' . ($variant === 'full' ? 'maps-full' : 'maps') . '-' . $sid . '.zip"', $etag, $size, $part);
    if ($head) return;
    // what the download sent counts when its request ends: whole, broken off or let go for being too slow
    $sent = 0;
    register_shutdown_function(static function () use ($sid, $size, &$sent): void {
        allmaps_pack_charge($sid, $sent, $size);
    });
    if (zip_stored_send($layout, $part[0], $part[1], ALLMAPS_PACK_SECONDS, ALLMAPS_PACK_MIN_RATE, $sent) === 'changed') pack_forget('allmaps', $sid);
}

// The tab over several servers. Those with shared map files have one collection: when nothing else is chosen its list stands
// here at once; servers with files of their own get a card for each collection.
function allmaps_network(): void
{
    $servers = selected_servers();
    $shown = array_values(array_filter(array_map('intval', array_keys($servers)), 'allmaps_visible'));
    $groups = map_files_groups($shown);
    if (count($groups) === 1) {
        $lead = (int) array_key_first($groups);
        $group = $groups[$lead];
        // the lead's folder has every file; when it is not among the chosen servers the first of them stands for it (its files
        // are links to the same ones)
        if (in_array($lead, $group, true)) $group = [$lead, ...array_values(array_diff($group, [$lead]))];
        page_allmaps($group);
        return;
    }
    header('X-Robots-Tag: noindex, nofollow');
    $title = t('nav_allmaps');
    page_head($title, 'allmaps');
    echo '<h1>' . site_icon('allmaps') . ' ' . h($title) . '</h1><div class="runner-grid">';
    foreach ($groups as $group) {
        $count = count(allmaps_index($group[0])['names']);
        echo '<article class="card"><h2><a href="' . h(url(['p' => 'allmaps', 's' => implode(',', $group)])) . '">'
            . h(implode(' + ', array_map(static fn(int $id): string => (string) $servers[$id]['name'], $group))) . '</a></h2>'
            . '<p class="dim">' . h(t('allmaps_total', fmt_num($count))) . (count($group) > 1 ? ' · ' . h(t('allmaps_shared')) : '') . '</p></article>';
    }
    echo '</div>';
    if (!$groups) echo '<p class="dim">' . h(t('none_yet')) . '</p>';
    page_foot();
}
