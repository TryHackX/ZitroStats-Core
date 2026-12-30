<?php
// php tests/website/profile_truth.php: what a profile says of its player: the link to the names leads to this player's names,
// "Still to finish" knows the maps nobody has finished, and a broken map is no missing record. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['rotation'] = [];
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['db']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll();
}
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []): mixed { $r = row($sql, $args); return $r === null ? null : reset($r); }
function t(string $key, ...$args): string { return $key . ($args ? ':' . implode(',', $args) : ''); }
function cfg(string $key, $default = null) { return $key === 'climb_maps_require_demo' ? false : $default; }
function site_icon(string $key): string { return ''; }
function all_servers_view(): bool { return false; }
function map_thumb_preview(string $map, string $size = 'xs', ?int $origin = null): string { return ''; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return false; }
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
function rotation_index(int $sid): array { return ['revision' => 'r', 'maps' => $GLOBALS['rotation']]; }
function climb_scores_known(): bool { return false; }
function climb_attempt_hint(): string { return ''; }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/stats.php';
require __DIR__ . '/../../website/lib/charts.php';
require __DIR__ . '/../../website/lib/map_parts.php';
require __DIR__ . '/../../website/pages/player.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$html = static function (callable $show): string {
    ob_start();
    $show();
    return (string) ob_get_clean();
};

// the names beside the players killed most and the ones who killed this player most
$GLOBALS['db']->exec("CREATE TABLE zs_players (server_id INT, profile_id INT, name TEXT)");
$GLOBALS['db']->exec("INSERT INTO zs_players VALUES (1, 77, 'Me'), (1, 5, 'Victim'), (1, 6, 'Nemesis')");
$names = array_map(static fn(int $i): array => ['name' => "Nick$i", 'time_sec' => $i * 60, 'joins' => 1, 'first' => '2026-11-01', 'last' => '2026-12-01'], range(1, 12));
$page = $html(static fn() => player_stats(array_fill_keys(array_keys(STAT_DEFS), 1), ['top_victims' => [['id' => 5, 'kills' => 9]], 'top_nemeses' => [['id' => 6, 'kills' => 8]], 'names' => $names], [], 77));
check(str_contains($page, 'Victim') && str_contains($page, 'Nemesis'), 'both lists of opponents show');
check(preg_match('/href="[^"]*id=(\d+)[^"]*list=names/', $page, $m) === 1 && $m[1] === '77', 'the link to every name leads to the names of this player');

// the library sends 30 names at most: thirty may be some of more
$card = static fn(int $n): string => $html(static fn() => player_names_card(array_map(static fn(int $i): array => ['name' => "N$i", 'time_sec' => $i], range(1, $n)), false, 1, 77));
check(str_contains($card(29), 'names_all:29') && str_contains($card(30), 'names_most:30') && !str_contains($card(30), 'names_all'), 'thirty names are not called every name');

// still to finish
$GLOBALS['db']->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT, kind TEXT, tier INT, tier_used INT, pure_wr_ticks INT, pure_wr_id INT, save_wr_ticks INT, save_wr_id INT,
    pure_finishers INT, save_finishers INT, runs INT, finishes INT, resets INT, seconds INT, first_date TEXT)');
$GLOBALS['db']->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_ticks INT, approved_ticks INT)');
$map = static fn(string $name, string $kind, int $tier, int $runs, int $finishes) => $GLOBALS['db']->exec("INSERT INTO zs_climb_maps VALUES (1, '$name', '$kind', $tier, $tier, 0, 0, 0, 0, $finishes, 0, $runs, $finishes, 0, 9, '')");
$map('climb_Done', '', 1, 90, 40);
$map('climb_Hard', '', 4, 50, 0);
$map('climb_Easy', '', 1, 20, 9);
$map('climb_Team', 'coop', 2, 80, 5);
$map('climb_Broken', 'broken', 2, 70, 1);
$map('climb_Old', '', 2, 60, 3);
$GLOBALS['db']->exec("INSERT INTO zs_climb_times VALUES (1, 77, 'CLIMB_done', 'pure', 900, 900), (1, 5, 'climb_Easy', 'pure', 900, 900), (1, 77, 'climb_Easy', 'pure', 0, 0)");
$left = static fn(int $id): array => array_column(player_climb_left(1, $id), 'map_name');
same(['climb_Old', 'climb_Hard', 'climb_Easy'], $left(77), 'without a known rotation: the maps somebody climbed on, also one nobody finished; no coop, no broken map');
foreach (['climb_Done', 'climb_Hard', 'climb_Easy', 'climb_Team', 'climb_Broken', 'climb_New'] as $name) $GLOBALS['rotation'][strtolower($name)] = [$name, true];
same(['climb_Hard', 'climb_Easy', 'climb_New'], $left(77), 'the rotation: a map without a run too, none that left the rotation');
same(['climb_Done', 'climb_Hard', 'climb_Easy', 'climb_New'], $left(9), 'a new account gets the most played first');
$page = $html(static fn() => player_climb_todo(1, 77));
check(str_contains($page, 'climb_todo_n:3') && preg_match('~climb_Hard</a>.*?finish_share 0\.0%.*climb_New</a> <span class="tier t0">not_rated</span></span><small class="dim">climb_todo_new</small>~s', $page) === 1,
    'the share of finishes only where somebody tried');
// more of them than a page shows: every one of them has a page (before, only the first 12 were there)
for ($i = 1; $i <= 12; $i++) $GLOBALS['rotation']["climb_x$i"] = ["climb_X$i", true];
$names = static fn(int $page): int => substr_count($html(static function () use ($page): void { $_GET = ['todopage' => (string) $page]; player_climb_todo(1, 77); }), '<li>');
same([12, 3], [$names(1), $names(2)], 'fifteen maps: a page of 12 and one of 3');
$_GET = [];
$GLOBALS['rotation'] = ['climb_done' => ['climb_Done', true]];
check(str_contains($html(static fn() => player_climb_todo(1, 77)), 'climb_todo_done<'), 'the whole rotation finished');
$GLOBALS['rotation'] = [];
$GLOBALS['db']->exec("INSERT INTO zs_climb_times VALUES (1, 77, 'climb_Hard', 'save', 900, 900), (1, 77, 'climb_Easy', 'save', 900, 900), (1, 77, 'climb_Old', 'save', 900, 900)");
check(str_contains($html(static fn() => player_climb_todo(1, 77)), 'climb_todo_done_all'), 'without a rotation the words claim no more than is known');

// the maps without a record of this player
$_GET = ['view' => 'maps', 'mode' => 'pure'];
$page = $html(static fn() => player_climb_maps(9, 'New'));
check(str_contains($page, 'missing_map_count:PURE,4') && str_contains($page, '>climb_Hard</a>') && !str_contains($page, 'climb_Broken') && !str_contains($page, 'climb_Team'),
    'a broken map is no missing record');
echo "Profile truth OK\n";
