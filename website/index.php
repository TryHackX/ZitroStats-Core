<?php
// ZitroStats website: every page goes through here (?p=<page>).
declare(strict_types=1);

define('ZS_FONT_REQUEST', ($_GET['p'] ?? '') === 'iconfont');
require __DIR__ . '/lib/bootstrap.php';

// The robots that do not keep to robots.txt. A plain answer: a page of an error would ask the database itself.
$robot = robot_family((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
if ($robot !== null && !client_rate_ok('robot', $robot[1], 60, $robot[0])) {
    http_response_code(429);
    header('Retry-After: 120');
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    exit("Too many requests. See robots.txt.\n");
}

$routes = [
    'home' => 'home.php', 'maps' => 'maps.php', 'map' => 'map.php', 'run' => 'run.php',
    'climbers' => 'runs.php', 'recent' => 'runs.php', 'players' => 'players.php', 'player' => 'player.php',
    'demo' => 'demo.php', 'search' => 'search.php', 'weapons' => 'weapons.php', 'server' => 'server.php',
    'maplist'=>'maplist.php', 'allmaps'=>'allmaps.php', 'community'=>'community.php', 'moderate'=>'moderate.php', 'preview'=>'preview.php',
    'maptools'=>'maptools.php', 'mapchange'=>'mapchange.php', 'webchat'=>'webchat.php', 'webcmd'=>'webcmd.php', 'notifications'=>'notifications.php', 'api' => 'api.php', 'live' => 'server.php', 'seasons'=>'seasons.php',
    // a member's requests of maps, out of the page of notifications
    'requests' => 'my-requests.php',
    'login' => 'admin.php', 'logout' => 'admin.php', 'admin' => 'admin.php', 'account' => 'account.php',
    'lists' => 'lists.php', 'list' => 'lists.php', 'mapranks' => 'mapranks.php',
    // comments, friends, blocks and reports (POST, and the JSON of the scripts)
    'talk' => 'talk.php', 'messages' => 'messages.php',
    // a member's choice of e-mails and the one-click way out of them (pages/mail.php)
    'mail' => 'mail.php',
    // the last visitors of the game servers and what is kept about the players
    'visitors' => 'visitors.php', 'privacy' => 'privacy.php',
    // an account of the game somebody took over or cannot open (/stolen)
    'stolen' => 'stolen.php',
    // the fight log of a server and one fight
    'fights' => 'fights.php', 'fight' => 'fights.php',
    // the editor of the teleports and launch pads of a climb map (JSON; lib/tele.php)
    'tele' => 'tele.php',
    'start' => 'start.php',
];
$p = get_str('p', 20);
if (isset($_GET['choose_servers'])) {
    $ids = $_GET['ids'] ?? [];
    if (!is_array($ids) || !$ids || count($ids)>count(registered_servers())) {
        page_error(400,t('select_servers')); exit;
    }
    foreach ($ids as $id) {
        if (!is_string($id) || !ctype_digit($id) || !isset(registered_servers()[(int)$id])) {
            page_error(400,t('select_servers')); exit;
        }
    }
    $ids = array_unique(array_map('intval',$ids)); sort($ids,SORT_NUMERIC);
    redirect(url(['s'=>count($ids)===count(registered_servers()) && count($ids)>1 ? 'all' : implode(',',$ids)]));
}
if ($p === '') {
    $p = 'home';
}
if (!isset($routes[$p]) || (isset($_GET['s']) && !all_servers_view() &&
    (!is_string($_GET['s']) || !ctype_digit($_GET['s']) || !isset(registered_servers()[(int)$_GET['s']])))) {
    page_error(404, t('not_found'));
    exit;
}

try {
    // The public artwork and animation files use the filesystem. Private demo access still checks the admin session.
    if ($p !== 'api' || !in_array(get_str('f',10), ['asset','music'], true) || all_servers_view()) db();
} catch (Throwable $e) {
    error_log('ZitroStats website: ' . $e->getMessage());
    if ($p === 'api') {
        require_once __DIR__ . '/pages/api.php';
        api_out(503, ['error'=>'unavailable']);
    }
    page_db_down();
    exit;
}

$html = $p !== 'api';
// another server chosen in the header
$switched = $html && get_str('sw', 1) === '1';

// a search reads much more than a page: at most 40 a minute from one network
if ($html && !$switched && trim((string) ($_GET['q'] ?? '')) !== '' && !client_rate_ok('search', 40, 60)) client_rate_refuse(60);

require __DIR__ . '/pages/' . $routes[$p];
if ($html) ob_start();
try {
    // a clean address of the page the new server has instead
    if ($switched) redirect(server_switch_url());
    if ($p === 'api' && all_servers_view()) api_out(400, ['error'=>'select one server']);
    if (all_servers_view() && !in_array($p, ['start','login','logout','account','maplist','community','moderate','notifications','requests','lists','list','talk','messages','mail','visitors','privacy','stolen'], true)) {
        if ($p === 'admin') redirect(url(['s'=>server_id(),'p'=>'admin','a'=>panel_home()]));
        require_once __DIR__ . '/pages/network.php';
        network_page($p);
    } else {
        $fn = 'page_' . $p;
        $fn();
    }
} catch (Throwable $e) {
    error_log('ZitroStats website: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if ($html) {
        ob_end_clean();
        page_failed();
    } elseif (!headers_sent()) api_out(500,['error'=>'unavailable']);
}
