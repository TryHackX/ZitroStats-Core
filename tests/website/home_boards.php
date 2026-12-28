<?php
// php tests/website/home_boards.php: the boards of the start page appear from five people with a result on, without the
// accounts that never fought and with the places of the game's ranking; while few have climbed, the way in for the next one
// takes their place. The pages offer SAVE and COOP from the first time in them on (lib/util.php modes_used). SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/sqlite.inc';
function cached_for(string $what, int $seconds, callable $calculate): array { return $GLOBALS['kept'][$what] ??= $calculate(); }
function t(string $key, ...$args): string { return $key . ($args ? ':' . implode(',', $args) : ''); }
function cfg(string $key, $default = null) { return $default; }
function site_icon(string $key): string { return ''; }
function all_servers_view(): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb'], 2 => ['name' => 'Fights', 'mode' => 'rscs']]; }
function server_scope_param(): string { return '1'; }
function start_server(): ?int { return 1; }
function start_list(): ?array { return $GLOBALS['list'] ?? null; }
function list_items(int $id): array { return array_map(static fn(int $i): array => ['name' => 'climb_' . $i], range(1, 13)); }
function map_thumb_preview(string $map, string $size = 'xs', ?int $origin = null): string { return $map === 'climb_2' ? '' : "<picture $size $origin $map>"; }
function climb_counted_sql(): string { return ''; }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/stats.php';
require __DIR__ . '/../../website/lib/run_parts.php';
require __DIR__ . '/../../website/pages/home.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$db = sqlite_site();
$db->exec("CREATE TABLE zs_players (server_id INT, profile_id INT, name TEXT, points INT, rank_pos INT, kills INT, deaths INT, playtime_sec INT DEFAULT 60, shots INT DEFAULT 10,
    hits INT DEFAULT 5, last_seen TEXT DEFAULT '2026-12-01', data TEXT)");
$db->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_ticks INT, points REAL, rank_pos INT)');
$player = static fn(int $id, string $name, int $points, int $place, int $kills, int $deaths) =>
    rows('INSERT INTO zs_players (server_id, profile_id, name, points, rank_pos, kills, deaths) VALUES (2, ?, ?, ?, ?, ?, ?)', [$id, $name, $points, $place, $kills, $deaths]);
// 'name=place' of every line of each board, by the heading of the board
$boards = static function (string $html): array {
    $out = [];
    foreach (array_slice(explode('<section', $html), 1) as $card) {
        preg_match('~<span class="mode">(.*?)</span>~', $card, $by);
        preg_match_all('~<tr><td class="pos[^"]*"[^>]*>([^<]*)</td><td><a [^>]*>([^<]*)</a>~', $card, $m, PREG_SET_ORDER);
        $out[$by[1]] = implode(' ', array_map(static fn(array $x): string => $x[2] . '=' . $x[1], $m));
    }
    return $out;
};

// ---- a server of fights: many came by, few fought
$player(1, 'Winner', 1040, 1, 30, 2);
foreach (range(2, 11) as $id) $player($id, 'Idle' . $id, 1000, $id, 0, 0);
$player(12, 'Loser', 990, 12, 5, 9);
$player(13, 'Target', 980, 13, 0, 4);
$player(14, 'Third', 970, 14, 3, 20);
same('', home_fighters(2), 'four fought: no board');
$player(15, 'Fifth', 960, 15, 1, 30);
same(['st_points' => 'Winner=1 Loser=12 Target=13 Third=14 Fifth=15'], $boards(home_fighters(2)), 'five fought: their places in the ranking; four of them with a kill are no board yet');
$player(16, 'Sixth', 950, 16, 2, 30);
same('Winner=1 Loser=2 Third=3 Sixth=4 Fifth=5', $boards(home_fighters(2))['st_kills'], 'five with a kill');

// ---- a server of climbing
$time = static fn(int $who, string $mode, float $points, int $server = 1) => rows("INSERT INTO zs_climb_times VALUES (?, ?, 'climb_a', ?, 100, ?, 1)", [$server, $who, $mode, $points]);

foreach ([1, 2, 3, 4] as $who) $time($who, 'pure', 10.0 - $who);
$few = home_climbers(1);
check(str_contains($few, 'start_first') && str_contains($few, 'p=start') && !str_contains($few, '<table') && !str_contains($few, 'start-thumbs'), 'four climbers: the way in for the next one');
$GLOBALS['list'] = ['id' => 7, 'server_id' => 1];
$maps = home_climbers(1);
check(substr_count($maps, '<li>') === 12 && str_contains($maps, '<li><picture md 1 climb_1><a href=') && str_contains($maps, 'climb_12') && !str_contains($maps, 'climb_13'), 'with the first maps of the list for new players');
check(preg_match('~<li><span class="thumb md none"[^>]*></span><a href="[^"]*map=climb_2">climb_2</a></li>~', $maps) === 1, 'a map without a picture keeps its place');
$time(5, 'pure', 1.0);
$board = home_climbers(1);
same(5, substr_count($board, '<tr><td class="pos'), 'five: the board');
check(!str_contains($board, 'start_first'), 'and nothing else');

// ---- the modes the pages offer
same([['pure'], ['pure']], [modes_used(1), modes_used(null)], 'nobody has a time in SAVE or COOP');
same('', mode_tabs(modes_used(1), 'pure', ['p' => 'climbers']), 'one mode needs no tabs');
same(['pure', 'coop'], modes_used(1, 'pure', 'coop'), 'the page of a coop map keeps its own');
same(['save'], modes_used(2, 'save'), 'an address with a mode nobody used shows it');
$time(1, 'save', 1.0);
$GLOBALS['kept'] = [];
same([['pure', 'save'], ['pure', 'save'], []], [modes_used(1), modes_used(null), modes_used(2)], 'the first time brings SAVE back, on its server');
preg_match_all('~<a class="(tab[^"]*)" href="[^"]*mode=(\w+)[^"]*" title="([^"]+)">(\w+)</a>~', mode_tabs(modes_used(1), 'save', ['p' => 'climbers', 'q' => 'x']), $m, PREG_SET_ORDER);
same([['tab', 'pure', t('mode_hint_pure'), 'PURE'], ['tab on', 'save', t('mode_hint_save'), 'SAVE']], array_map(static fn(array $x): array => array_slice($x, 1), $m), 'the tabs, each with what the mode is');
echo "Boards and modes OK\n";
