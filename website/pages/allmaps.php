<?php
// The tab "All maps" (lib/allmaps.php): a card for every map file of the server, with its picture (the
// preview opens on a click), its size and date, whether the rotation has it and a link to its statistics;
// an admin adds it to the rotation or removes it from there.
declare(strict_types=1);

function allmaps_bytes(int $bytes): string
{
    return $bytes < 1048576 ? number_format($bytes / 1024, 1, '.', '') . ' KiB' : number_format($bytes / 1048576, 1, '.', '') . ' MiB';
}

function page_allmaps(): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        page_error(405, t('not_found'));
        return;
    }
    $sid = server_id();
    if (!allmaps_visible($sid)) {
        page_error(404, t('not_found'));
        return;
    }
    $settings = allmaps_settings();
    $index = allmaps_index($sid);
    $kinds = allmaps_kinds($index);
    $q = get_str('q', 64);
    $kind = get_str('kind', 9);
    if ($kind !== '-' && ($kind === '' || !array_key_exists($kind, $kinds))) $kind = '';
    $sort = get_str('sort', 5);
    if (!in_array($sort, ALLMAPS_SORTS, true)) $sort = 'az';
    $rotation = allmaps_rotation($sid);
    $rot = get_str('rot', 3);
    if ($rotation === null || !in_array($rot, ['in', 'out'], true)) $rot = '';
    $profiles = allmaps_profiles($sid);
    $rec = get_str('rec', 3);
    if (!in_array($rec, ['yes', 'no'], true)) $rec = '';
    $found = allmaps_find($index, $q, $kind, $rotation, $rot, $profiles, $rec, $sort);
    [$off, $pages, $page, $per] = paging(count($found), get_int('page', 1), $settings['per_page']);
    $params = ['p' => 'allmaps', 'q' => $q, 'kind' => $kind, 'rot' => $rot, 'rec' => $rec, 'sort' => $sort === 'az' ? '' : $sort];

    // thousands of pages of filters and orders are no pages for a search engine
    header('X-Robots-Tag: noindex, nofollow');
    $title = t('nav_allmaps');
    page_head($title, 'allmaps');
    echo '<h1>' . site_icon('allmaps') . ' ' . h($title) . ' <small>' . h(server_name()) . '</small></h1>';
    echo '<p class="dim allmaps-intro">' . h(t('allmaps_intro')) . '</p>';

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
        . '<input type="hidden" name="p" value="allmaps"><input type="hidden" name="s" value="' . (int) $sid . '">'
        . '<label class="allmaps-search"><span>' . h(t('find_map')) . '</span><input type="search" name="q" value="' . h($q)
        . '" maxlength="64" placeholder="' . h(t('allmaps_search_ph')) . '"></label>'
        . $select('kind', t('allmaps_kind'), $kindOptions, $kind);
    if ($rotation !== null) {
        echo $select('rot', t('allmaps_rot'), ['' => t('allmaps_rot_any'), 'in' => t('allmaps_rot_in'), 'out' => t('allmaps_rot_out')], $rot);
    }
    echo $select('rec', t('allmaps_rec'), ['' => t('allmaps_rec_any'), 'yes' => t('allmaps_rec_yes'), 'no' => t('allmaps_rec_no')], $rec)
        . $select('sort', t('allmaps_sort'), array_combine(ALLMAPS_SORTS, array_map(static fn(string $s): string => t('allmaps_sort_' . $s), ALLMAPS_SORTS)), $sort)
        . '<div class="allmaps-buttons"><button class="primary">' . site_icon('search') . ' ' . h(t('search')) . '</button>';
    if ($q !== '' || $kind !== '' || $rot !== '' || $rec !== '' || $sort !== 'az') {
        echo '<a class="btn" href="' . h(url(['p' => 'allmaps'])) . '">' . site_icon('reset') . ' ' . h(t('allmaps_clear')) . '</a>';
    }
    echo '</div></form>';

    $total = count($index['names']);
    echo '<p class="allmaps-count" role="status">' . h(t('allmaps_count', fmt_num(count($found)), fmt_num($total)))
        . ($pages > 1 ? ' · ' . h(t('page_num', $page)) . ' / ' . fmt_num($pages) : '') . '</p>';
    if (!$found) {
        echo '<p class="card dim">' . h($total ? t('allmaps_nothing') : t('allmaps_empty')) . '</p>';
        page_foot();
        return;
    }
    $catalog = is_admin() ? rotation_catalog($sid) : [];
    $hearts = community_hearts();
    $favs = $hearts ? community_fav_marks($sid, array_map(static fn($i) => $index['names'][$i], array_slice($found, $off, $per))) : [];
    echo '<ul class="allmaps-grid">';
    foreach (array_slice($found, $off, $per) as $i) {
        $name = $index['names'][$i];
        $lower = mb_strtolower($name);
        $thumb = allmaps_thumb_url($sid, $name, $index['sizes'][$i], $index['times'][$i]);
        $picture = $thumb !== ''
            ? '<img class="thumb card-thumb" src="' . h($thumb) . '" width="' . ALLMAPS_THUMB . '" height="' . (int) round(ALLMAPS_THUMB * THUMB_RATIO)
                . '" alt="" loading="lazy" decoding="async" data-retry>'
            : '<span class="thumb card-thumb thumb-none" title="' . h(t('allmaps_no_picture')) . '">' . site_icon('allmaps') . '</span>';
        $caption = isset($profiles[$lower])
            ? '<a href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => $profiles[$lower]])) . '" title="' . h(t('allmaps_stats')) . '">' . h($name) . '</a>'
            : h($name);
        echo '<li class="allmap">' . map_preview_link($name, $sid, $picture)
            . '<div class="allmap-body"><strong class="allmap-name">' . $caption . '</strong>'
            . ($hearts ? community_heart($sid, $name, isset($favs[$lower]), 'allmap-fav') : '')
            . '<span class="allmap-meta">' . h(allmaps_bytes($index['sizes'][$i])) . ' · <time datetime="' . h(date('Y-m-d', $index['times'][$i])) . '">'
            . h(date('Y-m-d', $index['times'][$i])) . '</time></span>';
        $badges = '';
        if ($rotation !== null && isset($rotation[$lower])) $badges .= '<span class="badge ok">' . h(t('allmaps_rot_in')) . '</span>';
        if (isset($profiles[$lower])) $badges .= '<span class="badge info">' . h(t('allmaps_rec_yes')) . '</span>';
        if ($badges !== '') echo '<span class="allmap-badges">' . $badges . '</span>';
        if ($catalog) echo rotation_button($sid, $name, (string) $catalog['revision'], isset($rotation[$lower]));
        echo '</div></li>';
    }
    echo '</ul>' . pager($page, $pages, $params);
    page_foot();
}

// the tab over several servers: the servers that show it, each with the number of its maps
function allmaps_network(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    $title = t('nav_allmaps');
    page_head($title, 'allmaps');
    echo '<h1>' . site_icon('allmaps') . ' ' . h($title) . '</h1><div class="runner-grid">';
    $any = false;
    foreach (selected_servers() as $id => $server) {
        if (!allmaps_visible((int) $id)) continue;
        $any = true;
        $count = count(allmaps_index((int) $id)['names']);
        echo '<article class="card"><h2><a href="' . h(url(['p' => 'allmaps', 's' => $id])) . '">' . h($server['name']) . '</a></h2>'
            . '<p class="dim">' . h(t('allmaps_total', fmt_num($count))) . '</p></article>';
    }
    echo '</div>';
    if (!$any) echo '<p class="dim">' . h(t('none_yet')) . '</p>';
    page_foot();
}
