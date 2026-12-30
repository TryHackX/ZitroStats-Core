<?php
// php tests/website/menu_groups.php: the short menu and the full one of the website, of its panel, of the moderation and of an
// account (lib/menu.php, pages/account.php), for every kind of person and of server, in both languages. Whatever the full menu
// leads to, the short one leads to as well, every page stands in each menu once, and the open page is marked. The choice
// between them is a setting of the panel: short without one, and written to the journal.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

const SERVERS = [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs'], 3 => ['Both', 'mixed']];
const EVERYTHING = ['allmaps.json' => ['servers' => [1 => true, 2 => true, 3 => true], 'who' => 'all'], 'antifake.json' => ['pub_visitors' => true, 'own_view' => true],
    'community.json' => ['mod_runs' => true, 'mod_tier' => true]];

// the links of a piece of a page: [[its name, its address without the server's start, is it the open one]]
function links_of(string $html, string $with = ''): array
{
    $out = [];
    preg_match_all('~<a ([^>]*)>(.*?)</a>~s', $html, $m, PREG_SET_ORDER);
    foreach ($m as [, $attributes, $inner]) {
        if (!str_contains($attributes, $with)) continue;
        preg_match('~href="([^"]*)"~', $attributes, $href);
        // the name without its icon, its number and the words only a screen reader gets
        $name = preg_replace(['~<span class="(?:nav-count|tab-count)[^>]*>(?:<span[^>]*>[^<]*</span>)?[^<]*</span>~', '~<[^>]*>~'], '', $inner);
        $out[] = [trim(html_entity_decode($name)), substr(html_entity_decode($href[1] ?? ''), strlen('/index.php')), str_contains($attributes, 'aria-current=')];
    }
    return $out;
}

function part(string $pattern, string $html): string
{
    return preg_match($pattern, $html, $m) ? $m[1] : '';
}

function drawn(callable $what): string
{
    ob_start();
    $what();
    return (string) ob_get_clean();
}

// the header of a page that marks $active: [the groups [name, icon, links], the row under the menu, the links of the person]
function header_menu(string $active): array
{
    $html = drawn(static fn() => page_head('x', $active));
    $groups = array_slice(explode('<span class="nav-group', part('~id="main-menu"[^>]*>(.*?)</nav>~s', $html)), 1);
    $person = links_of((string) array_pop($groups));
    $out = [];
    foreach ($groups as $group) {
        $links = links_of($group);
        $top = str_contains($group, 'class="nav-top') ? array_shift($links) : null;
        $out[] = [$top[0] ?? '', $top[2] ?? false, $links];
    }
    same($person, links_of(part('~<nav class="user-nav"[^>]*>(.*?)</nav>~s', $html)), 'the person has the same links in the bar and in the menu of a phone');
    return [$out, links_of(part('~<nav class="wrap nav-row"[^>]*>(.*?)</nav>~s', $html)), $person];
}

function side_menu(string $html): array
{
    return links_of(part('~<div class="admin-side-list"[^>]*>(.*?)</nav>~s', $html), 'admin-side-link');
}

// The keys the pages of the website mark in the menu: the second argument of every page_head()
function marked_keys(): array
{
    $keys = [];
    foreach (array_merge(glob(ZS_ROOT . '/pages/*.php'), glob(ZS_ROOT . '/lib/*.php')) as $file) {
        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), static fn(PhpToken $t): bool => !$t->isIgnorable()));
        foreach ($tokens as $i => $t) {
            if ($t->text !== 'page_head' || $tokens[$i - 1]->text === 'function') continue;
            for ($depth = 0, $k = $i + 1; ; $k++) {
                if (in_array($tokens[$k]->text, ['(', '['], true)) $depth++;
                if (in_array($tokens[$k]->text, [')', ']'], true) && --$depth === 0) break;
                if ($depth !== 1 || $tokens[$k]->text !== ',') continue;
                // the first text of the argument (one page chooses between two)
                while (!$tokens[$k]->is(T_CONSTANT_ENCAPSED_STRING) && !in_array($tokens[$k]->text, ['$active', '$page'], true)) $k++;
                if ($tokens[$k]->is(T_CONSTANT_ENCAPSED_STRING)) $keys[trim($tokens[$k]->text, "'")] = basename($file);
                break;
            }
        }
    }
    unset($keys['']);
    return $keys;
}

if (($argv[1] ?? '') !== '' && ($argv[2] ?? '') === 'menus') {
    whole_site($argv[1], SERVERS, ['antifake_file' => 'here', 'rotation_dirs' => [1 => 'maps', 2 => 'maps', 3 => 'maps']], EVERYTHING);
    foreach (['admin', 'account', 'moderate'] as $page) require_once ZS_ROOT . "/pages/$page.php";
    q('INSERT INTO zs_fight_state (server_id, enabled, fights) VALUES (2, 1, 5)');
    db()->exec('CREATE TABLE zs_afpub_state (name TEXT, value INTEGER)');
    db()->exec("INSERT INTO zs_afpub_state VALUES ('visitors', 1), ('own', 1)");
    foreach (['accounts', 'visits', 'profiles', 'own_asks', 'own'] as $t) db()->exec("CREATE TABLE zs_afpub_$t (x INTEGER)");
    // a block of now: the account has the page of its standing
    q('UPDATE zs_web_members SET rate_until = ?', [time() + 9999]);
    $out = [];
    foreach (['1', '2', '3', 'all'] as $s) foreach (MENU_KINDS as $menu) foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_MENU'] = $menu;
        $GLOBALS['ZS_LANG'] = $lang;
        $_GET = ['s' => $s];
        [$groups, , $person] = header_menu('');
        $at = ['groups' => $groups, 'person' => $person];
        // the other language changes the names only: one page of the panel and of the account shows them
        $pages = static fn(array $all, string $one): array => $lang === 'pl' ? array_map('strval', $all) : [$one];
        foreach ($lang === 'pl' ? array_keys(marked_keys()) : [] as $key) {
            [$g, $row, $p] = header_menu($key);
            $open = array_values(array_filter($g, static fn(array $x): bool => $x[1]));
            $at['marks'][$key] = [array_column(array_filter(array_merge(array_merge(...array_column($g, 2)), $p), static fn(array $l): bool => $l[2]), 0),
                array_column($open, 0), $row === ($open[0][2] ?? [])];
        }
        if (is_admin() && $s !== 'all') {
            // the moderation is a page of its own (page_moderate, below)
            foreach ($pages(array_diff(array_keys(panel_pages()), ['moderate']), 'system') as $a) {
                $html = drawn(static fn() => admin_tabs((string) $a));
                $at['panel'][$a] = [side_menu($html), substr_count($html, '<details') - substr_count($html, ' open>')];
            }
        }
        if (community_can_moderate() && $lang === 'pl') {
            $_GET = ['s' => $s, 't' => 'log'];
            $at['moderation'] = side_menu(drawn('page_moderate'));
        }
        if (community_viewer() !== null) {
            $_GET = ['s' => $s, 'p' => 'account'];
            $tabs = account_tab_list(community_viewer());
            foreach ($pages(array_keys($tabs), '') as $key) {
                $html = drawn(static fn() => account_shell_open(player_current(), (string) $key, '/', '', $tabs, []));
                $at['account'][$key] = [links_of(part('~<nav class="account-nav"[^>]*>(.*?)</nav>~s', $html)), links_of(part('~<nav class="tabs account-tabs"[^>]*>(.*?)</nav>~s', $html)),
                    trim(html_entity_decode(strip_tags(part('~<button type="button" class="account-menu-toggle"[^>]*>(.*?)</button>~s', $html))))];
            }
        }
        $out[$s][$menu][$lang] = $at;
    }
    echo base64_encode(serialize([$out, marked_keys()]));
    exit;
}

if (($argv[1] ?? '') !== '' && ($argv[2] ?? '') === 'page') {
    // the pages menu_short.py opens in a browser, as [the language and the page => its HTML]
    whole_site($argv[1], SERVERS, ['antifake_file' => 'here', 'rotation_dirs' => [1 => 'maps', 2 => 'maps', 3 => 'maps']], EVERYTHING + ['menu.json' => ['menu' => $argv[3]]]);
    foreach (['admin', 'account', 'moderate'] as $page) require_once ZS_ROOT . "/pages/$page.php";
    q('INSERT INTO zs_fight_state (server_id, enabled, fights) VALUES (2, 1, 5)');
    $out = [];
    foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_LANG'] = $lang;
        foreach (['site' => ['s' => '3', 'p' => 'players'], 'panel' => ['s' => '1', 'p' => 'admin', 'a' => 'system'], 'moderation' => ['s' => '1', 'p' => 'moderate', 't' => 'log'],
            'account' => ['s' => '1', 'p' => 'account', 'tab' => 'notify'], 'profile' => ['s' => '1', 'p' => 'account']] as $page => $_GET) {
            unset($GLOBALS['ZS_ADMIN_SHELL']);
            $out["$lang/$page"] = drawn(static function () use ($page): void {
                if ($page === 'moderation') { page_moderate(); return; }
                page_head('x', ['site' => 'players', 'panel' => 'admin'][$page] ?? 'account');
                if ($page === 'panel') admin_tabs('system');
                if ($page === 'account' || $page === 'profile') account_shell_open(player_current(), $_GET['tab'] ?? '', '/', '', account_tab_list(community_viewer()), []);
                echo '<p>The page.</p>';
                if ($page === 'account' || $page === 'profile') echo '</div></div>';
                page_foot();
            });
        }
    }
    echo base64_encode(json_encode($out, JSON_THROW_ON_ERROR));
    exit;
}

if (($argv[1] ?? '') !== '' && ($argv[2] ?? '') === 'save') {
    // the form of the panel; a redirect ends the page, so the answer is looked at when it ends
    $dir = '';
    register_shutdown_function(static function () use (&$dir): void {
        $GLOBALS['ZS_MENU'] = null;
        echo json_encode([(string) @file_get_contents("$dir/data/menu.json"), menu_kind(), $_SESSION['flash'] ?? [], rows('SELECT actor_type, actor_name, action, detail FROM zs_web_moderation_log')]);
    });
    $dir = whole_site($argv[1], SERVERS, [], ['menu.json' => ['menu' => $argv[4]]]);
    require ZS_ROOT . '/pages/settings.php';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = ['s' => '1', 'p' => 'admin', 'a' => 'settings'];
    $_POST = ['action' => 'menu', 'menu' => $argv[3], 'csrf' => $argv[5] === 'token' ? csrf_token() : 'x'];
    admin_settings();
    exit;
}

// ---------------- what the menus show ----------------
$menus = $keys = [];
foreach (whole_site_each(__FILE__, ['guest', 'player', 'moderator', 'admin', 'owner'], 'menus') as $who => $line) [$menus[$who], $keys] = unserialize(base64_decode($line));

// the short menu as a line: a group by its name with its pages in brackets
$line = static fn(array $groups): string => implode(' | ', array_map(static fn(array $g): string => $g[0] === '' ? $g[2][0][0]
    : $g[0] . ' [' . implode(', ', array_column($g[2], 0)) . ']', $groups));
$maps = ['pl' => 'Mapy [Statystyki map, Maplista, Archiwum map, Listy map]', 'en' => 'Maps [Map statistics, Map rotation, Map archive, Lists of maps]'];
$tree = [
    '1' => ['pl' => "Start | $maps[pl] | Runy | Rankingi [Climberzy, Gracze, Mapy, Sezony] | Serwer [Teraz, Zacznij tutaj, Ostatnio odwiedzający, Odtwarzacz dem]",
        'en' => "Home | $maps[en] | Runs | Rankings [Climbers, Players, Maps, Seasons] | Server [Now, Start here, Last visitors, Demo player]"],
    '2' => ['pl' => "Start | $maps[pl] | Rankingi [Gracze, Mapy, Bronie, Sezony] | Serwer [Teraz, Ostatnie walki, Ostatnio odwiedzający, Odtwarzacz dem]",
        'en' => "Home | $maps[en] | Rankings [Players, Maps, Weapons, Seasons] | Server [Now, Last fights, Last visitors, Demo player]"],
    '3' => ['pl' => "Start | $maps[pl] | Runy | Rankingi [Climberzy, Gracze, Mapy, Bronie, Sezony] | Serwer [Teraz, Ostatnio odwiedzający, Odtwarzacz dem]",
        'en' => "Home | $maps[en] | Runs | Rankings [Climbers, Players, Maps, Weapons, Seasons] | Server [Now, Last visitors, Demo player]"],
    'all' => ['pl' => "Start | $maps[pl] | Runy | Rankingi [Gracze, Mapy, Bronie, Sezony] | Ostatnio odwiedzający", 'en' => "Home | $maps[en] | Runs | Rankings [Players, Maps, Weapons, Seasons] | Last visitors"],
];
$full = ['1' => 'Start Mapy Maplista Archiwum map Listy Climberzy Runy | Gracze Sezony | Serwer Dema', '2' => 'Start Mapy Maplista Archiwum map Listy | Gracze Bronie Sezony | Serwer Dema',
    '3' => 'Start Mapy Maplista Archiwum map Listy Climberzy Runy | Gracze Bronie Sezony | Serwer Dema', 'all' => 'Start Mapy Maplista Archiwum map Listy Runy | Gracze Bronie Sezony | Serwer'];
$persons = [
    'guest' => ['short' => 'Zaloguj się', 'full' => 'Zaloguj się'],
    'player' => ['short' => 'Wiadomości Powiadomienia A name longer t…', 'full' => 'Wiadomości Powiadomienia Konto gracza'],
    'moderator' => ['short' => 'Wiadomości Powiadomienia Moderacja A name longer t…', 'full' => 'Wiadomości Powiadomienia Moderacja Konto gracza'],
    'admin' => ['short' => 'Panel Konto gracza', 'full' => 'Moderacja Panel Konto gracza'],
    'owner' => ['short' => 'Wiadomości Powiadomienia Panel A name longer t…', 'full' => 'Wiadomości Powiadomienia Moderacja Panel Konto gracza'],
];
foreach ($menus as $who => $of) foreach ($tree as $s => $want) {
    foreach ($want as $lang => $text) same($text, $line($of[$s]['short'][$lang]['groups']), "the short menu of $who, server $s, $lang");
    same($full[$s], implode(' | ', array_map(static fn(array $g): string => implode(' ', array_column($g[2], 0)), $of[$s]['full']['pl']['groups'])), "the full menu of $who, server $s");
    foreach ($persons[$who] as $menu => $text) same($text, implode(' ', array_column($of[$s][$menu]['pl']['person'], 0)), "the links of $who, $menu menu");
}

// ---------------- the panel, the moderation and the account ----------------
$names = static fn(array $links): array => array_column($links, 0);
$panel = [
    '1' => ['Czekające runy', 'Zgłoszenia', 'Nadesłane mapy', 'Moderacja', 'Stan systemu', 'Utracone konta', 'Mapy climb', 'Maplista', 'Zatwierdzanie runów', 'Historia decyzji', 'Ustawienia gry', 'Dane serwera'],
    '2' => ['Zgłoszenia', 'Nadesłane mapy', 'Moderacja', 'Stan systemu', 'Utracone konta', 'Maplista', 'Ustawienia gry', 'Dane serwera'],
];
$folded = ['Przegląd', 'Gracze', 'Multikonta', 'Aktywność', 'Ustawienia AntiFake', 'System AntiFake',
    'Funkcje strony', 'Społeczność', 'Wygląd', 'Muzyka', 'Dźwięki', 'Poczta', 'Serwery', 'Ochrona logowania'];
foreach ($panel as $s => $on_top) same(array_merge($on_top, $folded), $names($menus['admin'][$s]['short']['pl']['panel']['system'][0]), "the short menu of the panel, server $s");
same(['Prośby', 'Zgłoszenia treści', 'Runy', 'Podejrzane', 'Ostatnie oceny', 'Komentarze', 'Listy', 'Czat', 'Oznaczone konta', 'Blokady', 'Dziennik'],
    $names($menus['moderator']['1']['short']['pl']['moderation']), 'the short menu of the moderation');
same('Panel', $names($menus['admin']['1']['short']['pl']['moderation'])[0], 'an admin has the way back to the panel');
same(['Profil', 'Wiadomości', 'Powiadomienia', 'Moje mapy', 'Znajomi i obserwowani', 'Ustawienia', 'Moderacja'], $names($menus['moderator']['1']['short']['pl']['account'][''][0]), 'the parts of an account');

$rows = static fn(string $key): array => $names($menus['player']['1']['short']['pl']['account'][$key][1]);
same(['Profil', 'Stan konta'], $rows(''), 'the part Profile, while the account has a block');
same(['Ulubione mapy', 'Moje listy', 'Oceny', 'Nadesłane mapy', 'Moje prośby'], $rows('ratings'), 'the part My maps');
same(['Znajomi', 'Zaproszenia', 'Wysłane', 'Zablokowani', 'Obserwowani'], $rows('follows'), 'the part Friends and followed');
same(['Prywatność', 'Powiadomienia i e-mail', 'Dźwięki', 'Moje dane AntiFake'], $rows('sounds'), 'the part Settings');
same([], $rows('messages'), 'a part of one page has no row');
same('Menu konta: Moje mapy', $menus['player']['1']['short']['pl']['account']['uploads'][2], 'the folded menu of a phone names the open part');
same('Menu konta: Nadesłane mapy', $menus['player']['1']['full']['pl']['account']['uploads'][2], 'or in the full menu the page');
same('', $menus['player']['1']['short']['pl']['account'][''][2], 'on the profile it is open');

// ---------------- nothing is lost, and the open page is marked ----------------
foreach ($menus as $who => $of) foreach ($of as $s => $byMenu) {
    $reach = static function (string $menu) use ($of, $s): array {
        $at = $of[$s][$menu]['pl'];
        $all = array_merge($at['person'], ...array_column($at['groups'], 2));
        // the panel of all the servers is that of the first one
        foreach ($at['panel'] ?? $of['1'][$menu]['pl']['panel'] ?? [] as [$links]) $all = array_merge($all, $links);
        foreach ($at['account'] ?? [] as [$links, $row]) $all = array_merge($all, $links, $row);
        return array_unique(array_column(array_merge($all, $at['moderation'] ?? []), 1));
    };
    // the servers of all are on the start page, where that address leads
    $lost = array_diff($reach('full'), $reach('short'), $s === 'all' ? ['?s=all&p=server'] : []);
    same([], array_values($lost), "every page of the full menu is in the short one: $who, server $s");
    foreach ($byMenu as $menu => $at) foreach (['pl', 'en'] as $lang) {
        $where = "$who, server $s, $menu menu, $lang";
        foreach ([$at[$lang]['panel'] ?? [], $at[$lang]['account'] ?? []] as $i => $menuOf) foreach ($menuOf as $key => $drawn) {
            $links = $drawn[0];
            same(count($links), count(array_unique($names($links))), "every name once: $where");
            same(count($links), count(array_unique(array_column($links, 1))), "every page once: $where");
            same(1, count(array_filter($links, static fn(array $l): bool => $l[2])), "the open page is marked, $key: $where");
            if ($i === 0) check($menu === 'full' ? $drawn[1] === 0 : $drawn[1] === (in_array($key, ['', 'reports', 'submissions', 'system', 'lost', 'maps', 'maplist', 'rules', 'history', 'gamesettings', 'data'], true) ? 2 : 1),
                "the group of the open page is open, $key: $where");
            elseif ($drawn[1] && $key !== 'follows') same(1, count(array_filter($drawn[1], static fn(array $l): bool => $l[2])), "the tab of the open page, $key: $where");
        }
        if (isset($at[$lang]['moderation'])) same(1, count(array_filter($at[$lang]['moderation'], static fn(array $l): bool => $l[2])), "the open page of the moderation: $where");
    }
}
// every key a page gives to the header marks one entry, on a server that has the page; in the short menu also its group, whose
// pages stand under the menu
$none = ['privacy' => 'in the footer', 'stolen' => 'at the sign-in and on Start here'];
$inFull = $none + ['start' => 'in the footer'];
$needs = ['climbers' => '1', 'recent' => '1', 'start' => '1', 'fights' => '2', 'weapons' => '2'];
check(count($keys) > 15, 'the keys of the pages are found');
foreach ($keys as $key => $file) foreach (['short' => $none, 'full' => $inFull] as $menu => $without) {
    $s = $needs[$key] ?? '3';
    [$entries, $groups, $row] = $menus['owner'][$s][$menu]['pl']['marks'][$key];
    same(isset($without[$key]) ? 0 : 1, count($entries), "$file marks its entry ($key) in the $menu menu");
    check($row && count($groups) <= 1, "the row under the menu is that of the open group ($key)");
}
same([['Gracze'], ['Rankingi']], array_slice($menus['guest']['2']['short']['pl']['marks']['players'], 0, 2), 'a page of a group marks both');
same([['Serwer'], []], array_slice($menus['guest']['2']['full']['pl']['marks']['fights'], 0, 2), 'the fights belong to the server');
same([['Panel'], []], array_slice($menus['admin']['1']['short']['pl']['marks']['moderate'], 0, 2), 'the moderation to an admin\'s panel');

// ---------------- the setting ----------------
$saved = static fn(string $kind, string $before, string $token = 'token'): array => json_decode(whole_site_as(__FILE__, 'admin', 'save', $kind, $before, $token), true);
same(['{"menu":"full"}', 'full', [['ok', 'The menu is changed: Full.']], [['actor_type' => 'admin', 'actor_name' => 'root', 'action' => 'setting', 'detail' => 'Menu of the website: Full']]],
    $saved('full', 'short'), 'the full menu chosen');
same(['{"menu":"short"}', 'short', [['ok', 'The menu is changed: Short.']]], array_slice($saved('short', 'full'), 0, 3), 'and the short one again');
same([], $saved('full', 'full')[3], 'nothing changed: nothing in the journal');
same(['{"menu":"short"}', 'short', 'bad', []], array_replace($r = $saved('both', 'short'), [2 => $r[2][0][0]]), 'another word is refused');
same(['{"menu":"short"}', 'short', 'bad', []], array_replace($r = $saved('full', 'short', 'none'), [2 => $r[2][0][0]]), 'and a form without its code');
$dir = whole_site('admin', SERVERS);
foreach (['' => 'short', '{"menu":"full"}' => 'full', '{"menu":"x"}' => 'short', '{"menu"' => 'short', '[]' => 'short'] as $file => $kind) {
    @unlink("$dir/data/menu.json");
    if ($file !== '') file_put_contents("$dir/data/menu.json", $file);
    $GLOBALS['ZS_MENU'] = null;
    same($kind, @menu_kind(), "the file $file");
}
foreach (array_keys(site_pages()) as $page) check(site_icon((string) $page) !== '', "the page $page has its icon in the menu");
echo "The menus OK\n";
