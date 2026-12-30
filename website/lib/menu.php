<?php
// The menus of the website, of its panel, of the moderation and of an account. Every page stands in its list here (the
// account's in pages/account.php) once, with its place in the full menu and in the short one; an admin chooses between the
// two for everybody (Admin -> Site features). A page added to a list is therefore in both.
declare(strict_types=1);

const MENU_KINDS = ['short', 'full'];

function menu_kind(): string
{
    return $GLOBALS['ZS_MENU'] ??= (read_json_file(site_state_path('menu.json'), [], 4)['menu'] ?? '') === 'full' ? 'full' : 'short';
}

function menu_short(): bool
{
    return menu_kind() === 'short';
}

function menu_kind_save(string $kind): void
{
    if (!in_array($kind, MENU_KINDS, true)) throw new InvalidArgumentException(t('adm_bad_action'));
    write_site_file('menu.json', json_encode(['menu' => $kind], JSON_THROW_ON_ERROR));
    $GLOBALS['ZS_MENU'] = $kind;
}

// ---------------- the menu of the website ----------------

// The groups of the short menu, in its order: a group of several pages opens a list of them, one of a single page is a link.
const SITE_GROUPS = ['home', 'maps', 'recent', 'ranks', 'server'];

// The pages of the chosen server (or servers): [page => [its name, its group in the full menu (0 to 2), its group in the short
// one, its name there when another]]. A page without an entry in the full menu names the one it marks there instead ('' none).
function site_pages(): array
{
    $pages = [
        'home' => [t('nav_home'), 0, 'home'],
        'maps' => [t('nav_maps'), 0, 'maps', t('menu_map_stats')],
        'maplist' => [rot_label('Map rotation', 'Maplista'), 0, 'maps'],
        'allmaps' => [t('nav_allmaps'), 0, 'maps'],
        'lists' => [t('ml_nav'), 0, 'maps', t('ml_title')],
        'climbers' => [t('nav_climbers'), 0, 'ranks'],
        'recent' => [t('nav_recent'), 0, 'recent'],
        'players' => [t('nav_players'), 1, 'ranks'],
        'mapranks' => [t('mr_title'), 'maps', 'ranks', t('nav_maps')],
        'weapons' => [t('nav_weapons'), 1, 'ranks'],
        'seasons' => [t('seasons_title'), 1, 'ranks'],
        'server' => [t('nav_server'), 2, 'server', t('menu_server_now')],
        'start' => [t('start_title'), '', 'server'],
        'fights' => [t('fl_list_title'), 'server', 'server'],
        'visitors' => [t('af_pub_title'), 'server', 'server'],
        'demo' => [t('nav_demos'), 2, 'server', t('menu_demos')],
    ];
    $all = all_servers_view();
    if ($all) {
        $modes = array_column(selected_servers(), 'mode');
        unset($pages['climbers'], $pages['fights'], $pages['demo']);
        if (!array_diff($modes, ['climb'])) unset($pages['weapons']);
        if (!array_intersect($modes, ['climb', 'mixed'])) unset($pages['recent']);
        // the servers of several stand on the start page, where this address leads
        if (menu_short()) unset($pages['server']);
    } elseif (server_mode() === 'climb') {
        unset($pages['weapons']);
    } elseif (server_mode() !== 'mixed') {
        unset($pages['climbers'], $pages['recent']);
    }
    // the map archive only where an admin turned it on (lib/allmaps.php) and for whom it is meant
    $shown = $all ? array_keys(selected_servers()) : [server_id()];
    if (!array_filter($shown, static fn($id): bool => allmaps_visible((int) $id))) unset($pages['allmaps']);
    if (!lists_on()) unset($pages['lists']);
    if (menu_short()) {
        [$fights, $visitors] = site_pages_kept();
        if (!$fights) unset($pages['fights']);
        if (!$visitors) unset($pages['visitors']);
        if ($all || start_server() !== server_id()) unset($pages['start']);
    }
    return $pages;
}

// Has the chosen server a fight log, is the list of the last visitors shown: two small rows, asked at most once a minute.
function site_pages_kept(): array
{
    try {
        return cached_for('menu-' . (all_servers_view() ? 'all' : server_id()), 60, static function (): array {
            require_once __DIR__ . '/antifake_public.php';
            return [!all_servers_view() && fl_on(server_id()), afpub_visible()];
        });
    } catch (Throwable $e) {
        // the page of an error of the database has this menu too
        return [false, false];
    }
}

// The short menu: [group => [its name, [page => its name]]], without the groups that have no page.
function site_groups(array $pages): array
{
    $names = ['maps' => t('nav_maps'), 'ranks' => t('menu_ranks'), 'server' => t('nav_server')];
    $out = [];
    foreach (SITE_GROUPS as $group) {
        $in = array_filter($pages, static fn(array $page): bool => $page[2] === $group);
        if ($in) $out[$group] = [$names[$group] ?? '', array_map(static fn(array $page): string => $page[3] ?? $page[0], $in)];
    }
    return $out;
}

// The entry a page marks: its own, or the one that stands for it.
function site_page_marked(string $active, array $pages): string
{
    // the live map is a part of the server's page, and in the short menu the moderation a page of an admin's panel
    if ($active === 'live') return 'server';
    if (menu_short()) return $active === 'moderate' && is_admin() ? 'admin' : $active;
    return is_string($pages[$active][1] ?? null) ? $pages[$active][1] : $active;
}

// The links of the person in the header, on a narrow screen in the menu: [key => [its name, its address, how much is new or
// waits, those words]].
function person_links(): array
{
    $viewer = community_viewer();
    $links = [];
    if ($viewer !== null && talk_ready() && people_messages_on()) {
        $n = messages_unread_count();
        $links['messages'] = [t('pm_nav'), url(['p' => 'messages']), $n, t('pm_unread', $n)];
    }
    if ($viewer !== null && notifications_ready()) {
        $n = notify_unread();
        $links['notifications'] = [t('nt_title'), url(['p' => 'notifications']), $n, t('nt_unread', $n)];
    } elseif ($viewer !== null && requests_offered()) {
        $links['notifications'] = [t('req_mine'), url(['p' => 'requests']), 0, ''];
    }
    // the short menu gives an admin one link for the panel and the moderation (panel_badge)
    if (community_can_moderate() && !(menu_short() && is_admin())) {
        $queues = moderation_queues();
        $links['moderate'] = [t('mod_title'), moderation_queue_url($queues), array_sum($queues), t('mod_open_count', array_sum($queues))];
    }
    if (is_admin()) {
        [$n, $words, $href] = panel_badge();
        $links['admin'] = [t('nav_admin'), $href, $n, $words];
    }
    $user = player_current();
    $name = $user === null || !menu_short() ? '' : (string) (($viewer['member']['display'] ?? '') ?: ($user['profiles'][0]['name'] ?? ''));
    $links['account'] = [$name !== '' ? mb_strimwidth($name, 0, 16, '…', 'UTF-8') : t($user === null && !is_admin() ? 'nav_signin' : 'nav_account'), url(['p' => 'account']), 0, ''];
    return $links;
}

// ---------------- another server chosen in the header ----------------

// The page of the form that chooses a server, for server_switch_url(): where it is, and its tab or its search.
function server_switch_fields(): string
{
    $page = get_str('p', 20);
    $keep = ['sw' => '1'];
    if ($page !== '' && $page !== 'home' && (int) http_response_code() < 400) {
        $keep['p'] = $page;
        foreach (['maps' => ['t', 'q'], 'maplist' => ['q'], 'players' => ['q'], 'search' => ['q'], 'moderate' => ['t'], 'account' => ['tab'],
            'admin' => ['a', 'tab']][$page] ?? [] as $k) $keep[$k] = get_str($k, 100);
    }
    $out = '';
    foreach (array_filter($keep, 'strlen') as $k => $v) $out .= '<input type="hidden" name="' . $k . '" value="' . h($v) . '">';
    return $out;
}

// Where the choice of another server leads: the same page there. The page of one thing gives its list, since a number means
// something else on another server; a page the server does not have gives the nearest one it has.
function server_switch_url(): string
{
    $all = all_servers_view();
    $page = get_str('p', 20);
    $page = ['run' => 'recent', 'map' => 'maps', 'preview' => 'maps', 'player' => 'players', 'list' => 'lists', 'fight' => 'fights', 'live' => 'server'][$page] ?? $page;
    if ($page === 'admin') {
        $a = get_str('a', 12);
        $a = ['afaccount' => 'afplayers', 'afpair' => 'afmulti'][$a] ?? $a;
        $pages = panel_pages();
        if ($all || !isset($pages[$a]) || !panel_page_here($a)) $a = panel_home();
        return url(['s' => server_id(), 'p' => 'admin', 'a' => $a, 'tab' => $a === 'data' ? get_str('tab', 16) : '']);
    }
    $climb = array_intersect($all ? array_column(selected_servers(), 'mode') : [server_mode()], ['climb', 'mixed']);
    if (in_array($page, ['climbers', 'recent'], true) && !$climb) $page = 'players';
    if ($page === 'climbers' && $all) $page = 'players';
    if ($page === 'weapons' && !isset(site_pages()['weapons'])) $page = 'players';
    if ($page === 'allmaps' && !isset(site_pages()['allmaps'])) $page = 'maps';
    if ($page === 'fights' && !$all && !fl_on(server_id())) $page = 'server';
    if ($all && in_array($page, ['fights', 'server', 'demo'], true)) $page = 'home';
    $keep = ['maps' => ['t', 'q'], 'mapranks' => [], 'maplist' => ['q'], 'lists' => [], 'players' => ['q'], 'search' => ['q'], 'seasons' => [], 'climbers' => [], 'recent' => [], 'weapons' => [],
        'allmaps' => [], 'server' => [], 'fights' => [], 'demo' => [], 'visitors' => [], 'privacy' => [], 'stolen' => [], 'account' => ['tab'], 'notifications' => [], 'messages' => [],
        'requests' => [], 'moderate' => ['t']][$page] ?? null;
    if ($keep === null) return url();
    $to = ['p' => $page];
    foreach ($keep as $k) $to[$k] = get_str($k, 100);
    if (($to['t'] ?? '') === 'member') unset($to['t']);
    return url($to);
}

// ---------------- the moderation ----------------

// Its tabs: [tab => [its group in the full menu, its group in the short one]], in the order of each group.
const MODERATION_PAGES = ['requests' => ['decide', 'decide'], 'packages' => ['decide', 'decide'], 'creports' => ['decide', 'decide'], 'runs' => ['decide', 'decide'], 'recent' => ['ratings', 'content'],
    'held' => ['ratings', 'decide'], 'comments' => ['content', 'content'], 'lists' => ['content', 'content'], 'chat' => ['content', 'content'],
    'flagged' => ['accounts', 'accounts'], 'blocks' => ['accounts', 'accounts'], 'log' => ['accounts', 'accounts']];

// [group => its tabs among the given ones]
function moderation_groups(array $tabs): array
{
    $out = menu_short() ? ['decide' => [], 'content' => [], 'accounts' => []] : ['ratings' => [], 'decide' => [], 'content' => [], 'accounts' => []];
    foreach (MODERATION_PAGES as $tab => $groups) if (isset($tabs[$tab])) $out[$groups[menu_short() ? 1 : 0]][] = $tab;
    return array_filter($out);
}

// ---------------- the panel ----------------

// Runs are decided on the pages of a server with the climb module.
function panel_climb(int $sid): bool
{
    return in_array(registered_servers()[$sid]['mode'] ?? '', ['climb', 'mixed'], true) && climb_ready() && has_table('zs_climb_decisions');
}

// The page the panel opens with.
function panel_home(): string
{
    return !all_servers_view() && panel_climb(server_id()) ? '' : (menu_short() ? 'system' : 'servers');
}

// An admin's way from a player's profile to the account of AntiFake it is tied to (pages/antifake.php). $number: with the number of
// that account, which is another one than the number of the profile - the one /checkp and the others take.
function panel_antifake_button(int $sid, int $pid, bool $number = false): string
{
    if (!is_admin() || (string) cfg('antifake_file', '') === '') return '';
    $no = '';
    if ($number) {
        require_once __DIR__ . '/antifake_query.php';
        try {
            $accounts = af_profile_accounts($sid, $pid);
            if (count($accounts) === 1) $no = ' #' . af_no((int) $accounts[0]['id']);
        } catch (Throwable $e) {
            // the pages of AntiFake say what is wrong with its database
        }
    }
    return '<a class="btn small" href="' . h(url(['s' => $sid, 'p' => 'admin', 'a' => 'afaccount', 'ps' => $sid, 'pp' => $pid])) . '">' . site_icon('af_overview') . h(t('af_open_account') . $no) . '</a>';
}

// The packages of the players' maps that wait for a decision: [server => how many], only what is above 0
function packages_waiting(): array
{
    $packages = $seen = [];
    foreach (array_keys(registered_servers()) as $sid) {
        // servers that share a folder share its packages
        $dir = rotation_dir((int) $sid);
        if ($dir === null || isset($seen[$dir])) continue;
        $seen[$dir] = true;
        $n = rotation_submissions_waiting($dir);
        if ($n > 0) $packages[(int) $sid] = $n;
    }
    return $packages;
}

// What waits for a decision in the panel, on every server: [queue => [server => how many]], only what is above 0.
function panel_queues(): array
{
    static $memo = [];
    $key = implode(',', array_keys(registered_servers()));
    if (isset($memo[$key])) return $memo[$key];
    $counted = static function (string $sql): array {
        $out = [];
        foreach (rows($sql . ' GROUP BY server_id ORDER BY server_id') as $r) if (isset(registered_servers()[(int) $r['server_id']])) $out[(int) $r['server_id']] = (int) $r['n'];
        return $out;
    };
    $climb = array_filter(array_keys(registered_servers()), 'panel_climb');
    return $memo[$key] = [
        'runs' => $climb ? $counted("SELECT server_id, COUNT(*) AS n FROM zs_climb_runs WHERE status='pending' AND server_id IN (" . implode(',', $climb) . ')') : [],
        'run_reports' => has_table('zs_web_run_reports') ? $counted("SELECT server_id, COUNT(*) AS n FROM zs_web_run_reports WHERE status='open'") : [],
        'map_reports' => map_reports_ready() ? $counted("SELECT server_id, COUNT(*) AS n FROM zs_web_map_reports WHERE status='open'") : [],
        'packages' => packages_waiting(),
        // the accounts of the game somebody lost, with the details of the player (pages/account_reports.php)
        'lost' => has_table('zs_web_account_reports') ? $counted("SELECT server_id, COUNT(*) AS n FROM zs_web_account_reports WHERE state='open' AND details IS NOT NULL") : [],
    ];
}

// a queue of the panel: the chosen server while something waits there, else the first one where it does
function panel_queue_server(array $waiting): int
{
    return isset($waiting[server_id()]) || !$waiting ? server_id() : (int) array_key_first($waiting);
}

function panel_queue_url(string $queue, array $waiting): string
{
    $page = ['runs' => [], 'run_reports' => ['a' => 'reports'], 'map_reports' => ['a' => 'reports', 'kind' => 'maps'], 'packages' => ['a' => 'submissions'], 'lost' => ['a' => 'lost']][$queue];
    return url(['s' => panel_queue_server($waiting), 'p' => 'admin'] + $page);
}

// The icon of the panel in the header: [how many things wait, what they are, the address of the first]. In the full menu the
// moderation has an icon of its own, which counts its queues and the runs while the moderators decide them; in the short one
// this icon stands for both. No run is counted twice.
function panel_badge(): array
{
    $queues = panel_queues();
    $moderation = menu_short() && community_can_moderate() ? moderation_waiting() : [];
    if (!menu_short() && run_mod_on()) $queues['runs'] = [];
    $first = array_key_first(array_filter($queues));
    $link = $first !== null ? panel_queue_url($first, $queues[$first])
        : (array_sum($moderation) > 0 ? moderation_queue_url($moderation) : url(all_servers_view() ? ['s' => server_id(), 'p' => 'admin', 'a' => panel_home()] : ['p' => 'admin']));
    $n = array_map('array_sum', $queues);
    $parts = array_filter(['runs' => $n['runs'], 'reports' => $n['run_reports'] + $n['map_reports'], 'packages' => $n['packages'], 'lost' => $n['lost'], 'moderation' => array_sum($moderation)]);
    $words = array_map(static fn(string $k, int $many): string => t('panel_waits_' . $k, fmt_num($many)), array_keys($parts), $parts);
    return [array_sum($parts), $words ? t('panel_waits', implode(', ', $words)) : '', $link];
}

// the queues of the moderation without its runs, which are the panel's Waiting runs too
function moderation_waiting(): array
{
    static $memo = null;
    return $memo ??= array_diff_key(moderation_queues(), ['runs' => 0]);
}

// the first queue of the moderation that holds something, or its first page
function moderation_queue_url(array $queues): string
{
    $first = array_key_first(array_filter($queues));
    return url(['s' => $first === 'packages' ? panel_queue_server(packages_waiting()) : server_id(), 'p' => 'moderate']
        + ($first === null ? [] : ['t' => $first] + ($first === 'comments' ? ['cf' => 'links'] : [])));
}

// The pages of the panel: [a= => [its name, its icon, its group in the full menu ('' none), its group in the short one and its
// place there]]. The pages of climb and of the map packages stand in the menu of a server without them too while something
// waits in them on another server.
function panel_pages(): array
{
    $climb = panel_climb(server_id());
    $queues = panel_queues();
    $antifake = (string) cfg('antifake_file', '') !== '';
    $pages = [
        '' => [t('adm_pending'), 'pending', 'runs', 'todo', 1],
        'rules' => [t('review_rules'), 'filters', 'runs', 'game', 3],
        'maps' => [t('adm_maps'), 'maps', 'maps', 'game', 1],
        'maplist' => [rot_label('Map rotation', 'Maplista'), 'maplist', 'maps', 'game', 2],
        'submissions' => [rot_label('Map submissions', 'Nadesłane mapy'), 'submissions', 'maps', 'todo', 3],
        'reports' => [t('report_queue'), 'flag', $climb ? 'runs' : 'maps', 'todo', 2],
        'history' => [t('adm_history'), 'history', 'runs', 'game', 4],
        'moderate' => [t('mod_title'), 'moderate', '', 'todo', 4],
        'lost' => [t('lost_admin_title'), 'unlock', 'server', 'todo', 6],
        'servers' => [t('network_servers'), 'server', 'server', 'site', 7],
        'system' => [t('sys_title'), 'system', 'server', 'todo', 5],
        'data' => [t('data_title'), 'database', 'server', 'game', 6],
        'gamesettings' => [t('gs_title'), 'gamesettings', 'server', 'game', 5],
        'security' => [t('auth_title'), 'admin', 'server', 'site', 8],
        'af' => [t($antifake ? 'af_menu_af' : 'af_menu_antifake'), 'af_overview', 'antifake', 'antifake', 1],
        'afplayers' => [t('af_menu_afplayers'), 'af_players', 'antifake', 'antifake', 2],
        'afmulti' => [t('af_menu_afmulti'), 'af_multi', 'antifake', 'antifake', 3],
        'afactivity' => [t('af_menu_afactivity'), 'af_activity', 'antifake', 'antifake', 4],
        'afsettings' => [t('af_menu_afsettings'), 'filters', 'antifake', 'antifake', 5],
        'afsystem' => [t('af_menu_afsystem'), 'af_system', 'antifake', 'antifake', 6],
        'icons' => [t('icons_title'), 'icons', 'site', 'site', 3],
        'music' => [t('music_title'), 'music', 'site', 'site', 4],
        'sounds' => [t('snd_admin_title'), 'volume', 'site', 'site', 5],
        'community' => [t('community_title'), 'community', 'site', 'site', 2],
        'mail' => [t('mail_admin_title'), 'messages', 'site', 'site', 6],
        'settings' => [t('settings_title'), 'settings', 'site', 'site', 1],
    ];
    if (!$climb) {
        unset($pages['rules'], $pages['maps'], $pages['history']);
        if (!$queues['runs']) unset($pages['']);
    }
    if (rotation_dir(server_id()) === null && !$queues['packages']) unset($pages['submissions']);
    if (!community_ready()) unset($pages['moderate']);
    if (!has_table('zs_web_account_reports')) unset($pages['lost']);
    // without the file of the connection only the card that tells how to make one
    if (!$antifake) unset($pages['afplayers'], $pages['afmulti'], $pages['afactivity'], $pages['afsettings'], $pages['afsystem']);
    return $pages;
}

// has the chosen server itself this page of the panel (the moderation is a page of its own, p=moderate)
function panel_page_here(string $a): bool
{
    return match ($a) {
        '' => panel_climb(server_id()),
        'submissions' => rotation_dir(server_id()) !== null,
        default => $a !== 'moderate',
    };
}

// The groups of the panel's menu: [group => [its name, does it fold, its pages in order]].
function panel_groups(array $pages): array
{
    $short = menu_short();
    $groups = $short ? ['todo' => t('panel_group_todo'), 'game' => t('panel_group_game'), 'antifake' => t('adm_group_antifake'), 'site' => t('adm_group_site')]
        : ['runs' => t('adm_group_runs'), 'maps' => t('adm_group_maps'), 'server' => t('adm_group_server'), 'antifake' => t('adm_group_antifake'), 'site' => t('adm_group_site')];
    $out = [];
    foreach ($groups as $group => $name) {
        $in = array_filter($pages, static fn(array $page): bool => $page[$short ? 3 : 2] === $group);
        if ($short) uasort($in, static fn(array $a, array $b): int => $a[4] <=> $b[4]);
        if ($in) $out[$group] = [$name, $short && in_array($group, ['antifake', 'site'], true) && count($in) > 1, array_keys($in)];
    }
    return $out;
}

function admin_climb_enabled(): bool
{
    return panel_climb(server_id());
}

// The panel's menu: a column of groups at the left of every page of the panel (a list over the page on a
// narrow screen), the page beside it at one width for all. page_foot() closes the frame it opens.
function admin_tabs(string $on): void
{
    $pages = panel_pages();
    // an account's page of AntiFake lights Players
    $on = ['afaccount' => 'afplayers', 'afpair' => 'afmulti'][$on] ?? $on;
    // the pairs worth a look beside Multi-accounts: counted by the AntiFake pages (once a minute, APCu); elsewhere only
    // what APCu holds - no connection to AntiFake for a counter
    $watch = $GLOBALS['ZS_AF_WATCH'] ?? (function_exists('apcu_enabled') && apcu_enabled() ? apcu_fetch('zitrostats.af.watch.' . hash('sha256', ZS_ROOT)) : false);
    $GLOBALS['ZS_ADMIN_SHELL'] = true;
    // on a narrow screen the list folds under a button that names the open page (panel.js)
    echo '<div class="admin-shell"><nav class="admin-side" aria-label="' . h(t('nav_admin')) . '">'
        . '<button type="button" class="admin-side-toggle" aria-expanded="false" aria-controls="admin-menu">' . site_icon($pages[$on][1] ?? 'admin')
        . '<span class="admin-side-text">' . h($pages[$on][0] ?? t('nav_admin')) . '</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>'
        . '<div class="admin-side-list" id="admin-menu">';
    // what waits, on every server: a queue leads to the chosen server while it holds something, else to one that does
    $queues = panel_queues();
    $waits = ['' => [$queues['runs']], 'reports' => [$queues['run_reports'], $queues['map_reports']], 'submissions' => [$queues['packages']], 'lost' => [$queues['lost']]];
    $servers = registered_servers();
    foreach (panel_groups($pages) as $group => [$label, $folds, $keys]) {
        $sum = $group === 'antifake' && is_int($watch) && $watch > 0 ? '<span class="tab-count warn" title="' . h(t('af_tab_watch')) . '">' . $watch . '</span>' : '';
        echo $folds ? '<details class="admin-side-group" data-panel-group="' . $group . '"' . (in_array($on, $keys, true) ? ' open' : '') . '><summary class="admin-side-label">' . h($label) . $sum
            . '<i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>' : '<div class="admin-side-group"><span class="admin-side-label">' . h($label) . '</span>';
        foreach ($keys as $k) {
            [$name, $icon] = $pages[$k];
            $href = url($k === 'moderate' ? ['s' => server_id(), 'p' => 'moderate'] : ['p' => 'admin', 'a' => $k]);
            $count = $k === 'afmulti' ? $sum : '';
            if ($k === 'moderate') {
                // the runs the moderators decide are those of the first entry
                $n = array_sum(moderation_waiting());
                if ($n > 0) $count = '<span class="tab-count warn" title="' . h(t('mod_open_count', $n)) . '">' . fmt_num($n) . '</span>';
            } elseif (isset($waits[$k]) && array_filter($waits[$k])) {
                $by = [];
                foreach ($waits[$k] as $of) foreach ($of as $sid => $n) $by[$sid] = ($by[$sid] ?? 0) + $n;
                ksort($by);
                $words = implode(' · ', array_map(static fn(int $sid, int $n): string => $servers[$sid]['name'] . ': ' . fmt_num($n), array_keys($by), $by));
                $count = '<span class="tab-count warn" title="' . h($words) . '">' . fmt_num(array_sum($by)) . '</span>';
                $sid = panel_queue_server($by);
                // the reports of maps are a tab of their own; the page opens with those of runs
                $href = url(['s' => $sid, 'p' => 'admin', 'a' => $k, 'kind' => $k === 'reports' && !isset($waits[$k][0][$sid]) ? 'maps' : '']);
            }
            echo '<a class="admin-side-link' . ($on === $k ? ' on' : '') . '"' . ($on === $k ? ' aria-current="page"' : '') . ' href="' . h($href) . '">'
                . site_icon($icon) . '<span class="admin-side-text">' . h($name) . '</span>' . $count . '</a>';
        }
        echo $folds ? '</details>' : '</div>';
    }
    // the way out of the panel, always in sight under its menu (the player signed in on this browser stays)
    echo '<form method="post" class="admin-logout" action="' . h(url(['p' => 'logout'])) . '">' . csrf_field()
        . '<input type="hidden" name="scope" value="admin"><button type="submit" class="admin-side-link">' . site_icon('signout')
        . '<span class="admin-side-text">' . h(t('adm_logout')) . '</span></button></form>';
    echo '</div></nav><div class="admin-body">';
}
