<?php
// The frame of every page: the header with the menu, the messages, the footer.
declare(strict_types=1);

function site_icon(string $key): string
{
    static $icons = [
        'home'=>'house', 'maps'=>'map', 'maplist'=>'list', 'allmaps'=>'folder-open', 'climbers'=>'mountain', 'recent'=>'person-running',
        'players'=>'user-group', 'weapons'=>'bullseye', 'seasons'=>'trophy', 'server'=>'server',
        'demo'=>'film', 'live'=>'tower-broadcast', 'admin'=>'shield-halved', 'system'=>'heart-pulse', 'search'=>'magnifying-glass',
        'menu'=>'bars', 'prev'=>'chevron-left', 'next'=>'chevron-right', 'pending'=>'hourglass-half',
        'history'=>'clock-rotate-left', 'icons'=>'icons', 'account'=>'user', 'finish'=>'flag-checkered',
        'clock'=>'clock', 'timer'=>'stopwatch', 'percent'=>'percent', 'medal'=>'medal', 'target'=>'bullseye',
        'reset'=>'rotate-right', 'check'=>'check', 'checkpoint'=>'map-pin', 'star'=>'star',
        'calendar'=>'calendar-days', 'filters'=>'sliders', 'download'=>'download', 'edit'=>'pen-to-square',
        'add'=>'plus', 'ban'=>'ban', 'unlock'=>'unlock', 'save'=>'floppy-disk', 'review'=>'eye',
        'delete'=>'trash-can', 'reject'=>'xmark', 'chart'=>'chart-line', 'teams'=>'users', 'kit'=>'bandage',
        'upload'=>'upload', 'submissions'=>'inbox', 'file'=>'file', 'flag'=>'flag', 'music'=>'music', 'volume'=>'volume-high',
        'signin'=>'right-to-bracket', 'settings'=>'gear', 'heart'=>'heart', 'community'=>'heart', 'moderate'=>'user-shield',
        'notifications'=>'bell', 'question'=>'circle-question', 'zip'=>'file-zipper', 'box'=>'box-archive',
        'send'=>'paper-plane', 'clean'=>'broom', 'wipe'=>'eraser', 'warning'=>'triangle-exclamation', 'flagged'=>'user-tag', 'hidden'=>'eye-slash', 'signout'=>'right-from-bracket',
        'pin'=>'thumbtack', 'lists'=>'rectangle-list', 'plus'=>'plus', 'copy'=>'copy',
        'database'=>'database', 'gamesettings'=>'screwdriver-wrench', 'undo'=>'rotate-left',
        // 7.5.0: the community's second part (lib/lang_social.php)
        'servers'=>'network-wired', 'follow'=>'user-plus', 'following'=>'user-check', 'unfollow'=>'user-minus', 'difficulty'=>'gauge-high',
        'trophy'=>'trophy', 'award'=>'award', 'crown'=>'crown',
        // 7.5.1: the chat of the live map folded and shown, a game profile linked to an account and unlinked
        'chat_hide'=>'angles-right', 'chat_show'=>'comments', 'chat_only'=>'eye-slash', 'chat'=>'comments', 'link'=>'link', 'unlink'=>'link-slash',
        // 7.6.0: comments, messages, friends, reports and the editor (lib/lang_760.php)
        'messages'=>'envelope', 'comment'=>'comment', 'comments'=>'comments', 'reply'=>'reply', 'friends'=>'user-group',
        'friend_add'=>'user-plus', 'friend_remove'=>'user-minus', 'block'=>'user-slash', 'report'=>'flag', 'share'=>'share-nodes',
        'vote_up'=>'arrow-up', 'vote_down'=>'arrow-down', 'archive'=>'box-archive', 'inbox'=>'inbox', 'trash'=>'trash-can',
        'emoji'=>'face-smile', 'bold'=>'bold', 'italic'=>'italic', 'underline'=>'underline', 'strike'=>'strikethrough',
        'color'=>'palette', 'size'=>'text-height', 'highlight'=>'highlighter', 'sub'=>'subscript', 'sup'=>'superscript',
        'list_ul'=>'list-ul', 'list_ol'=>'list-ol', 'quote'=>'quote-left', 'code'=>'code', 'table'=>'table', 'spoiler'=>'eye-slash',
        'hr'=>'minus', 'paragraph'=>'paragraph', 'heading'=>'heading', 'center'=>'align-center', 'left'=>'align-left', 'right'=>'align-right',
        'sound_off'=>'volume-xmark', 'back'=>'arrow-left', 'standing'=>'scale-balanced', 'mute'=>'comment-slash', 'read'=>'check-double',
        'more'=>'ellipsis', 'restore'=>'rotate-left', 'collapse'=>'minus', 'expand'=>'plus', 'preview'=>'eye', 'write'=>'pen',
        'help'=>'circle-question', 'search_people'=>'magnifying-glass', 'warn'=>'triangle-exclamation', 'note'=>'note-sticky', 'lock'=>'lock',
        // 7.6.1: the library of the sounds plays a sound with a click
        'play'=>'play', 'stop'=>'stop',
        // 7.10.0: AntiFake in the panel (pages/antifake.php) and the pages of the players (visitors, privacy)
        'af_overview'=>'fingerprint', 'af_players'=>'id-card', 'af_multi'=>'user-secret', 'af_activity'=>'route', 'af_system'=>'plug',
        'map_pin'=>'location-dot', 'globe'=>'globe',
        // 7.13.0: the teleports and launch pads (lib/tele.php)
        'tele'=>'route',
    ];
    return isset($icons[$key]) ? '<i class="fa-solid fa-'.$icons[$key].'" aria-hidden="true"></i>' : '';
}

function site_stylesheets(): void
{
    $icons = active_icons();
    $font = $icons ? base_path().'index.php?p=iconfont&v='.$icons['hash'] : base_path().'assets/fa-solid-900.woff2';
    echo '<link rel="icon" href="'.h(asset('icon.svg')).'" type="image/svg+xml">';
    echo '<link rel="preload" href="'.h($font).'" as="font" type="font/woff2" crossorigin>';
    echo '<link rel="stylesheet" href="'.h(asset('fontawesome.min.css')).'">';
    echo '<link rel="stylesheet" href="'.h(asset('style.css')).'">';
    // the editor, the texts of players, the comments, the messages and the friends
    if (talk_ready()) echo '<link rel="stylesheet" href="'.h(asset('social.css')).'">';
    // without JavaScript the confirmations of the panel stay in their forms
    echo '<noscript><link rel="stylesheet" href="'.h(asset('noscript.css')).'"></noscript>';
    if ($icons) echo '<link rel="stylesheet" href="'.h(base_path().'index.php?p=iconfont&css=2&v='.$icons['hash']).'">';
}

// What a browser may keep of the page: nothing with a session (it is personal), of a sign-in and of an error (a refusal
// would show again after its time), else a minute - the statistics change once a minute.
function page_cache(): string
{
    return session_status() === PHP_SESSION_ACTIVE || (int) http_response_code() >= 400 || in_array(get_str('p'), ['login', 'admin', 'account'], true)
        ? 'private, no-store' : 'private, max-age=60';
}

function page_head(string $title, string $active = '', string $description = '', array $canonical = [], string $previewMap = ''): void
{
    $site = (string) cfg('title', 'ZitroStats');
    $nav = [
        'home' => [t('nav_home'), url()],
        'maps' => [t('nav_maps'), url(['p' => 'maps'])],
        'maplist' => [rot_label('Map rotation','Maplista'), url(['p'=>'maplist'])],
        'allmaps' => [t('nav_allmaps'), url(['p'=>'allmaps'])],
        'climbers' => [t('nav_climbers'), url(['p' => 'climbers'])],
        'recent' => [t('nav_recent'), url(['p' => 'recent'])],
        'players' => [t('nav_players'), url(['p' => 'players'])],
        'weapons' => [t('nav_weapons'), url(['p' => 'weapons'])],
        'seasons'=>[t('seasons_title'),url(['p'=>'seasons'])],
        'server' => [t('nav_server'), url(['p' => 'server'])],
        'demo' => [t('nav_demos'), url(['p' => 'demo'])],
    ];
    if (all_servers_view()) {
        $modes=array_column(selected_servers(),'mode');
        $nav=array_intersect_key($nav,array_flip(['home','maps','maplist','allmaps','recent','players','weapons','seasons','server']));
        if (!array_diff($modes,['climb'])) unset($nav['weapons']);
        if (!array_intersect($modes,['climb','mixed'])) unset($nav['recent']);
    } elseif (server_mode()==='climb') {
        // the live map and the chat are a part of the page of the server (p=live is its map alone)
        unset($nav['weapons']);
    } elseif (server_mode()!=='mixed') {
        unset($nav['climbers'],$nav['recent']);
    }
    // "All maps" only where an admin turned it on (lib/allmaps.php) and for whom it is meant
    $shown = all_servers_view() ? array_keys(selected_servers()) : [server_id()];
    if (!array_filter($shown, static fn($id): bool => allmaps_visible((int) $id))) unset($nav['allmaps']);
    // the players' lists of maps (lib/lists.php); the groups of the menu put it after "All maps"
    if (lists_on()) $nav['lists'] = [t('ml_nav'), url(['p'=>'lists'])];
    $nav['account'] = [t('nav_account'), url(['p'=>'account'])];
    // a signed-in player: his notifications (lib/requests.php), with the unread ones counted; without them his requests
    // while the players may ask for maps (their own page, pages/my-requests.php)
    $counts = [];
    if (community_viewer() !== null && notifications_ready()) {
        $nav['notifications'] = [t('nt_title'), url(['p'=>'notifications'])];
        $counts['notifications'] = [notify_unread(), 'nt_unread'];
    } elseif (community_viewer() !== null && requests_offered()) {
        $nav['notifications'] = [t('req_mine'), url(['p'=>'requests'])];
    }
    // moderators and admins: every queue that waits for a decision (the link opens it), in the order of the moderation's
    // menu: the ratings the detection held, the requests, the reports, the runs while the moderators decide them, the
    // comments with links to other sites (not the comments of the pre-moderation: their count stays in the menu)
    if (community_can_moderate()) {
        $queues = ['held'=>(int) val("SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held'"), 'requests'=>requests_open_count(),
            'creports'=>reports_open_count(), 'runs'=>run_mod_on() ? run_mod_count() : 0, 'comments'=>comments_links_waiting()];
        $first = array_key_first(array_filter($queues));
        $nav['moderate'] = [t('mod_title'), url(['s'=>server_id(), 'p'=>'moderate'] + ($first === null ? [] : ['t'=>$first] + ($first === 'comments' ? ['cf'=>'links'] : [])))];
        $counts['moderate'] = [array_sum($queues), 'mod_open_count'];
    }
    if (is_admin()) {
        $nav['admin'] = [t('nav_admin'), url(all_servers_view() ? ['s'=>server_id(),'p'=>'admin','a'=>'servers'] : ['p'=>'admin'])];
    }
    // the messages of a signed-in player (lib/messages.php), the unread ones counted
    if (community_viewer() !== null && talk_ready() && people_messages_on() && function_exists('messages_unread_count')) {
        $nav['messages'] = [t('pm_nav'), url(['p'=>'messages'])];
        $counts['messages'] = [messages_unread_count(), 'pm_unread'];
    }
    header('Content-Type: text/html; charset=utf-8');
    $hasVoteForm = !all_servers_view() && in_array(get_str('p'),['map','run'],true);
    header('Cache-Control: ' . page_cache());
    // another language or a sign-in asks again
    header('Vary: Cookie, Accept-Language', false);
    echo '<!doctype html><html lang="' . h(lang()) . '" data-theme="'.h(site_theme()).'"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title === '' ? $site : $title . ' - ' . $site) . '</title>';
    if ($description !== '') {
        echo '<meta property="og:title" content="' . h($title === '' ? $site : $title) . '"><meta property="og:description" content="' . h($description) . '">'
            . '<meta property="og:type" content="website"><meta property="og:site_name" content="' . h($site) . '">';
        $base = rtrim((string) cfg('public_base_url', ''), '/');
        if ($canonical && preg_match('~^https?://~i', $base)) {
            $address = $base . '/index.php?' . http_build_query(['s' => server_id()] + $canonical);
            echo '<meta property="og:url" content="' . h($address) . '"><link rel="canonical" href="' . h($address) . '">';
            if ($previewMap !== '' && ($source = thumb_source($previewMap)) !== null) {
                $image = $base.'/index.php?'.http_build_query(['s'=>server_id(),'p'=>'api','f'=>'thumb','map'=>$previewMap,'w'=>640,'v'=>$source[1]]);
                echo '<meta property="og:image" content="'.h($image).'"><meta property="og:image:alt" content="'.h($previewMap).'">'
                    .'<meta property="og:image:width" content="640"><meta property="og:image:height" content="480">';
            }
        }
    }
    site_stylesheets();
    echo '<script src="' . h(asset('app.js')) . '" defer></script>';
    // the editor, the comments, the messages, the friends and the pulse of the badges (after app.js: it uses its
    // dialogs and notes)
    if (talk_ready()) echo '<script src="' . h(asset('social.js')) . '" defer></script>';
    echo '</head><body data-pw-show="'.h(t('show_password')).'" data-pw-hide="'.h(t('hide_password')).'" data-ask-title="'.h(t('confirm_title')).'" data-ask-ok="'.h(t('confirm_ok')).'" data-ask-cancel="'.h(t('confirm_cancel')).'" data-guard-captcha="'.h(t('guard_captcha')).'"'.(sec_tips_on() ? ' data-sec-tip="1" data-sec-label="'.h(t('sec_view_toggle')).'"' : '').'><a class="skip-link" href="#content">'.h(t('skip_content')).'</a>'.rating_star_defs();
    // the words and addresses of assets/social.js (data, not a script: the CSP lets it through)
    if (talk_ready()) echo '<script type="application/json" id="soc-data">' . json_encode(social_script_data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>';
    // the live map is a part of the server's page: its menu entry is the server's
    if ($active === 'live') $active = 'server';
    $link = static function (string $key, string $class = '') use ($nav, $counts, $active): string {
        [$label, $href] = $nav[$key];
        [$n, $words] = $counts[$key] ?? [0, ''];
        $classes = trim($class . ($key === $active ? ' on' : ''));
        return '<a href="' . h($href) . '" data-nav="' . $key . '"' . ($classes !== '' ? ' class="' . $classes . '"' : '') . ($key === $active ? ' aria-current="page"' : '')
            . ($class !== '' ? ' title="' . h($label) . '"' : '') . '>' . site_icon($key) . '<span class="nav-label">' . h($label) . '</span>'
            . ($n > 0 ? '<span class="nav-count" title="' . h(t($words, $n)) . '"><span class="sr-only">: </span>' . ($n > 99 ? '99+' : $n) . '</span>' : '') . '</a>';
    };
    $userKeys = array_values(array_intersect(['messages', 'notifications', 'moderate', 'admin', 'account'], array_keys($nav)));
    // the first row: the name of the site, the search of the whole site, the server and the account's links
    echo '<header class="top"><div class="top-bar"><div class="wrap top-in">';
    echo '<a class="brand" aria-label="' . h($site) . '" href="' . h(url()) . '"><span class="logo" aria-hidden="true">Z</span><span class="brand-name">' . h($site) . '</span></a>';
    echo '<form class="hsearch" method="get" action="' . h(base_path() . 'index.php') . '" role="search">'
        . '<input type="hidden" name="s" value="' . (server_scope_param()) . '"><input type="hidden" name="p" value="search">'
        . site_icon('search') . '<input type="search" name="q" value="' . h(get_str('p') === 'search' ? get_str('q', 64) : '')
        . '" placeholder="' . h(t('search_ph')) . '" title="' . h(t('search_hint')) . '" aria-label="' . h(t('search')) . '" autocomplete="off" enterkeyhint="search">'
        . '<kbd class="hsearch-key" aria-hidden="true">/</kbd></form>';
    echo '<div class="top-tools">';
    $servers = cfg('servers', []);
    if ($servers) {
        echo '<form class="srv" method="get" action="' . h(base_path() . 'index.php') . '">';
        $page=get_str('p');
        if (in_array($page,['maps','maplist','players','search','seasons','server'],true)) echo '<input type="hidden" name="p" value="'.h($page).'">';
        if (in_array($page,['maps','maplist','players','search'],true) && get_str('q',100)!=='')
            echo '<input type="hidden" name="q" value="'.h(get_str('q',100)).'">';
        echo site_icon('server') . '<select name="s" aria-label="'.h(t('network_servers')).'" title="'.h(t('network_servers')).'" data-autosubmit><option value="all"'.(server_scope_param()==='all'?' selected':'').'>'.h(t('network_all')).'</option>';
        if (all_servers_view() && server_scope_param() !== 'all') echo '<option selected value="'.h(server_scope_param()).'">'.h(implode(' + ',array_column(selected_servers(),'name'))).'</option>';
        foreach ($servers as $id => $name) {
            echo '<option value="' . (int) $id . '"' . (!all_servers_view() && (int) $id === server_id() ? ' selected' : '') . '>' . h($name) . '</option>';
        }
        echo '</select><noscript><button>'.h(t('apply_servers')).'</button></noscript></form>';
    }
    if ($userKeys) {
        echo '<nav class="user-nav" aria-label="' . h(t('nav_user_menu')) . '">';
        foreach ($userKeys as $key) echo $link($key, 'user-link user-' . $key);
        echo '</nav>';
    }
    echo '<a class="compact-search" href="'.h(url(['p'=>'search'])).'" aria-label="'.h(t('search')).'">'.site_icon('search').'</a>'
        .'<button type="button" class="menu-toggle'.(array_sum(array_column($counts,0)) ? ' has-news' : '').'" aria-controls="main-menu" aria-expanded="false" aria-label="'.h(t('site_menu')).'">'.site_icon('menu').'</button>';
    echo '</div></div></div>';
    // the second row: the pages of the site in groups (on a narrow screen: the menu's button opens it, with the account's links)
    echo '<div class="top-nav"><div class="wrap"><nav class="menu" id="main-menu" aria-label="'.h(t('site_menu')).'">';
    foreach ([['home','maps','maplist','allmaps','lists','climbers','recent'], ['players','weapons','seasons'], ['server','demo'], $userKeys] as $group) {
        $links = array_values(array_intersect($group, array_keys($nav)));
        if (!$links) continue;
        echo '<span class="nav-group' . ($group === $userKeys ? ' nav-user' : '') . '">';
        foreach ($links as $key) echo $link($key);
        echo '</span>';
    }
    echo '</nav></div></div></header><main class="wrap" id="content" tabindex="-1">';
    foreach (take_flash() as [$kind, $text]) {
        echo '<div class="note ' . h($kind) . '">' . h($text) . '</div>';
    }
    // Long public rankings and replay pages can now load alongside another tab in the same session.
    if (session_status() === PHP_SESSION_ACTIVE && !in_array(get_str('p'),['login','logout','admin','account'],true)) {
        // Save the token before releasing the guest session lock (a signed-in player has forms on many pages)
        if ($hasVoteForm || is_admin() || (talk_ready() && community_viewer() !== null)) csrf_token();
        session_write_close();
    }
}

function page_foot(): void
{
    // what the followed players did is looked for after this page went out (lib/follows.php)
    follows_scan_later();
    // the maps that came into and went out of the rotations, at most once a minute (lib/notify_events.php)
    if (function_exists('rotation_watch_later')) rotation_watch_later();
    $other = lang() === 'pl' ? 'en' : 'pl';
    $q = get_str('p') === 'account' ? ['p'=>'account', 's'=>server_scope_param()] : $_GET;
    $q['lang'] = $other;
    // the frame of the panel's pages (admin_tabs: its menu at the left)
    if (!empty($GLOBALS['ZS_ADMIN_SHELL'])) echo '</div></div>';
    echo '</main><footer class="foot"><div class="wrap foot-in">';
    $repo = 'https://github.com/TryHackX/ZitroStats-Core';
    echo '<span class="foot-credits"><strong>ZitroStats v'.h(ZS_WEB_VERSION).'</strong> · © 2026 <a href="'.$repo.'">TryHackX</a>'
        .' · <a href="'.$repo.'">GitHub</a> · <a href="'.$repo.'/blob/HEAD/LICENSE">'.h(t('mit_license')).'</a></span>';
    echo '<span class="foot-links">' . (start_server() === null ? '' : '<a href="' . h(url(['p' => 'start'])) . '">' . h(t('start_title')) . '</a> &middot; ');
    // what the game servers and the website keep about the players (pages/privacy.php)
    echo '<a href="' . h(url(['p' => 'privacy'])) . '">' . h(t('af_privacy_title')) . '</a> &middot; <a href="'
        . h(base_path() . 'index.php?' . http_build_query($q)) . '">' . ($other === 'pl' ? 'Polski' : 'English') . '</a>';
    if (is_admin()) {
        echo ' &middot; ' . h(admin_name()) . ' <form method="post" action="' . h(url(['p' => 'logout'])) . '" class="inline">'
            . csrf_field() . '<button class="link" type="submit">' . h(t('logout')) . '</button></form>';
    }
    echo '</span></div></footer></body></html>';
}

function page_error(int $code, string $text): void
{
    http_response_code($code);
    page_head(t('error'));
    echo '<section class="card"><h1>' . h(t('error')) . '</h1><p>' . h($text) . '</p></section>';
    page_foot();
}

// 7.12.4: the group of buttons at the right end of a page's title row (secondary links of the page; app.js adds the
// switch "Times in seconds" last). Written without blanks: an empty group is hidden by :empty.
function head_tools(string $inner = ''): string
{
    return '<span class="head-tools" data-head-tools>' . $inner . '</span>';
}

// 7.12.4: a title row: the page's <h1> (whole markup) and its group of buttons
function page_title(string $h1, string $tools = ''): string
{
    return '<div class="page-title">' . $h1 . head_tools($tools) . '</div>';
}

// A tile can carry a second line, for example the date belonging to a name.
function stat_tiles(array $tiles, string $extraTile = '', array $routes = []): string
{
    static $icons = null;
    if ($icons === null) {
        $icons = [];
        foreach (['maps'=>['maps','nav_maps'], 'climbers'=>['climbers'], 'players'=>['players','nav_players','accounts','peak_online'],
            'history'=>['saved_runs'], 'recent'=>['runs'], 'finish'=>['finishes','first_finish','st_caps'], 'percent'=>['finish_share','finished_by','maps_done_tried','srv_players_done','srv_maps_done'],
            'clock'=>['time_climbed','play_time','map_time','st_playtime_sec','avg_match'], 'timer'=>['time','prev_best'],
            'reset'=>['resets','saves_loads'], 'check'=>['approved_runs'], 'checkpoint'=>['checkpoints','max_step'], 'medal'=>['rank','place','profile_first_places'],
            'star'=>['points','st_points','pts_tile'], 'target'=>['st_acc','st_kills','st_kd'], 'calendar'=>['last_seen','last_played','first_played','rs_srv_days'],
            'seasons'=>['records','record','route_wr','season'], 'server'=>['matches','plays','map_played'],
            'edit'=>['score_fixes'],'ban'=>['voided_captures'],'upload'=>['up_added_by','up_updated_by']] as $icon=>$keys) {
            foreach ($keys as $key) $icons[t($key)] = $icon;
        }
        foreach (MODES as $mode) $icons[t('points').' '.mode_name($mode)] = 'star';
        $icons[t('peak_online_date')]='calendar';
    }
    $out = '<div class="tiles">';
    foreach ($tiles as $label => $value) {
        $icon = $icons[$label] ?? '';
        $hasDetail = is_array($value) && array_key_exists('detail', $value);
        // 7.5.0: a hint of the tile (title)
        $title = is_array($value) && (string) ($value['title'] ?? '') !== '' ? ' title="' . h((string) $value['title']) . '"' : '';
        $linked = isset($routes[$label]);
        $tag = $linked ? 'a' : 'div';
        $href = $linked ? ' href="'.h(url($routes[$label])).'"' : '';
        $text = (string)(is_array($value) ? $value['value'] : $value);
        // a date never breaks at its hyphens ("2026-" over "11-28"): its tile keeps the date's width (7.4.0)
        $html = preg_match('/^(\d{4}-\d{2}-\d{2})(.*)$/s', $text, $m) ? '<span class="nowrap">' . h($m[1]) . '</span>' . h($m[2]) : h($text);
        $out .= '<'.$tag.$href.$title.' class="tile'.($icon ? ' tile-icon' : '').($hasDetail ? ' tile-detail' : '').'"><div class="tv">'
            . $html . '</div>'
            . ($hasDetail ? '<div class="tile-secondary">'.h((string)$value['detail']).'</div>' : '')
            . site_icon($icon) . '<div class="tl">' . h($label) . '</div></'.$tag.'>';
    }
    return $out . $extraTile . '</div>';
}

// the words of the viewer
function replay_labels(): array
{
    return [
        'play' => t('rp_play'), 'pause' => t('rp_pause'), 'follow' => t('rp_follow'), 'fit' => t('rp_fit'),
        'speed' => t('rp_speed'), 'loading' => t('rp_loading'), 'nomap' => t('rp_nomap'), 'failed' => t('rp_failed'),
        'raw' => t('rp_raw'), 'rawHelp'=>t('rp_raw_help'), 'zoom' => t('rp_zoom'), 'types' => t('rp_types'), 'edges' => t('rp_edges'),
        'full' => t('rp_full'), 'scenery' => t('rp_scenery'), 'pick' => t('rp_pick'), 'player' => t('rp_player'),
        'all' => t('rp_all'), 'download' => t('rp_download'), 'follow_this' => t('rp_follow_this'),
        'timeline' => t('rp_timeline'), 'moment' => t('rp_moment'), 'zoomIn' => t('rp_zoomin'), 'zoomOut' => t('rp_zoomout'), 'zoomReset'=>t('zoom_reset'),
        'copied' => t('rp_copied'), 'manualCopy' => t('rp_manual_copy'),
        'paths' => t('rp_paths'), 'paths_hint' => t('rp_paths_hint'), 'lines' => t('rp_lines'), 'lines_hint' => t('rp_lines_hint'), 'canvas' => t('rp_canvas'), 'canvas_live' => t('rp_canvas_live'),
        'hideControls' => t('rp_hide_controls'), 'showControls' => t('rp_show_controls'),
        'worldPending' => t('rp_world_pending'), 'worldUnavailable' => t('rp_world_unavailable'),
        'objects' => t('rp_objects'), 'obj_spawns' => t('obj_spawns'), 'obj_flags' => t('obj_flags'), 'obj_medkits' => t('obj_medkits'),
        'obj_grenades' => t('obj_grenades'), 'obj_clusters' => t('obj_clusters'), 'obj_bonuses' => t('obj_bonuses'), 'obj_bow' => t('obj_bow'),
        'obj_statguns' => t('obj_statguns'), 'obj_colliders' => t('obj_colliders'), 'keys' => t('rp_keys'),
        // the map's weather (lang_754w.php), by the number of the map file (1 rain, 2 sandstorm, 3 snow)
        'weather' => t('rp_weather'), 'weather_1' => t('rp_weather_rain'), 'weather_2' => t('rp_weather_sandstorm'),
        'weather_3' => t('rp_weather_snow'),
        // the teleports and launch pads (lang_7130.php): the group of "Objects" and the hint over an object
        'obj_teles' => t('obj_teles'), 'tele_tunnel' => t('tle_tip_tunnel'), 'tele_pad' => t('tle_tip_pad'), 'tele_key' => t('tle_tip_key'),
        'tele_auto' => t('tle_tip_auto'), 'tele_arm' => t('tle_tip_arm'), 'tele_k' => t('tle_tip_k'), 'tele_set' => t('tle_tip_set'),
        'tele_mul' => t('tle_tip_mul'), 'tele_boost' => t('tle_tip_boost'),
        'tele_flag_any' => t('tle_flag_any'), 'tele_flag_noflag' => t('tle_flag_noflag'),
        'tele_flag_flag' => t('tle_flag_flag'), 'tele_event_t' => t('tle_event_t'), 'tele_event_p' => t('tle_event_p'),
    ];
}

// All entry points use the same canvas, map sources and versioned playback scripts.
function replay_markup(string $map, array $attributes, array $reviewTracks = [], ?array $previewSources = null): string
{
    $pick = isset($attributes['data-demo-pick']);
    $pms = $previewSources['pms'] ?? ($map !== '' && asset_find('pms', $map . '.pms') !== null
        ? url(['p'=>'api', 'f'=>'asset', 'kind'=>'pms', 'name'=>$map . '.pms']) : '');
    $attributes += [
        'class'=>'replay large', 'data-js'=>asset('replay.js'), 'data-controls-js'=>asset('replay-controls.js'),
        'data-sdm-js'=>asset('sdm.js'), 'data-physics-js'=>asset('physics.js'),
        'data-geo'=>$map !== '' && $previewSources === null && has_table('zs_climb_mapgeo') ? url(['p'=>'api','f'=>'geo','map'=>$map]) : '',
        'data-pms'=>$pms, 'data-assets'=>$previewSources['assets'] ?? (asset_dirs() ? url(['p'=>'api','f'=>'asset']) : ''),
        'data-tracks'=>'[]', 'data-cps'=>'', 'data-labels'=>json_encode(replay_labels()),
        'data-codepage'=>(string) (int) cfg('demo_codepage', 1250),
    ];
    // 7.13.0: the teleports and launch pads of a map that has a published set (lib/tele.php)
    if ($map !== '' && $previewSources === null && !isset($attributes['data-teles']) && !all_servers_view() && tele_published(server_id(), $map) !== null) {
        $attributes['data-teles'] = url(['p'=>'api', 'f'=>'teles', 'map'=>$map]);
    }
    $html = '<div';
    foreach ($attributes as $name=>$value) $html .= ' ' . $name . '="' . h($value) . '"';
    return $html . '><canvas class="rp-gl"></canvas><canvas class="rp-ov"></canvas><div class="rp-msg">'
        . h(t($pick ? 'rp_pick' : 'rp_loading')) . '</div>' . replay_approval($reviewTracks) . '</div>';
}

function demo_box(string $url, string $map = '', int $player = 0): string
{
    $source = $url === '' ? ['hidden'=>'', 'data-demo-pick'=>''] : ['data-demo'=>$url];
    return replay_markup($map, ['id'=>'demo-view', 'data-player'=>$player] + $source);
}

function demo_runs_box(string $map, array $tracks, string $checkpoints = ''): string
{
    return replay_markup($map, ['data-demos'=>json_encode(array_values($tracks)), 'data-cps'=>$checkpoints], $tracks);
}

function replay_box(string $map, array $tracks, string $checkpoints = '', bool $large = true, bool $live = false, ?array $previewSources = null): string
{
    $attributes = ['class'=>$large ? 'replay large' : 'replay', 'data-tracks'=>json_encode($tracks), 'data-cps'=>$checkpoints];
    if ($live) $attributes['data-live-js'] = asset('live-map.js');
    return replay_markup($map, $attributes, $tracks, $previewSources);
}
