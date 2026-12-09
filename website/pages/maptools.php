<?php
declare(strict_types=1);

// p=maptools&map=: the tools of one map for the dialog of its preview (assets/app.js): the heart, the rating,
// the download, the rotation (add it, or ask for it), coop for a map of Climb and its page. JSON {html};
// the forms in it post where the map's page and the community's posts go.

function page_maptools(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $sid = server_id();
    $name = community_map_name($sid, get_str('map', 120));
    if ($name === null) {
        http_response_code(404);
        echo json_encode(['error' => t('fav_no_map')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    // the forms need the token of the session; a guest gets none (and no session)
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (community_viewer() !== null || is_admin()) csrf_token();
        session_write_close();
    }
    // the live map's header (assets/live-map.js): the heart and the small stars of the map being played
    if (get_str('only', 8) === 'live') {
        $html = '<span class="live-map-tools-in">' . community_list_heart($sid, $name, null, 'map-tools-fav', false, true, 'lv')
            . list_add_button($sid, $name, 'map-tools-list') . rating_widget('map', $name, ['p' => 'map', 'map' => $name], 'lv', $name) . '</span>';
        echo json_encode(['html' => $html, 'map' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    $climb = climb_map_kind($sid, $name);
    $parts = [
        community_list_heart($sid, $name, null, 'map-tools-fav', false, true, 'pv'),
        list_add_button($sid, $name, 'map-tools-list'),
        '<div class="map-tools-rating">' . rating_widget('map', $name, ['p' => 'map', 'map' => $name], 'pv') . '</div>',
        map_download_link($sid, $name),
        map_rotation_action($sid, $name),
        $climb !== null ? map_coop_action($sid, $name, $climb['kind']) : '',
        '<a class="btn small" href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => $name])) . '">' . site_icon('maps') . ' ' . h(t('map_page')) . '</a>',
    ];
    $html = '<div class="map-tools">' . implode('', array_filter($parts, static fn(string $p): bool => $p !== '')) . '</div>';
    echo json_encode(['html' => $html], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}
