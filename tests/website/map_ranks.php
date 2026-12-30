<?php
// php tests/website/map_ranks.php: the rankings of the maps (lib/map_ranks.php) hold the maps of the right servers in the right
// order and within their limits, and a map knows its places.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
$GLOBALS['cfg'] = ['climb_maps_require_demo' => false];
const SERVER_MODE_GROUPS = ['climb' => ['climb', 'mixed']];
foreach (['map_parts', 'map_ranks'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
moderation_site('guest');
$db = db();
$db->exec('CREATE TABLE zs_maps (server_id INTEGER, name TEXT COLLATE NOCASE, plays INTEGER, kills INTEGER, caps INTEGER, playtime_sec INTEGER, last_played TEXT, data TEXT)');
$db->exec('CREATE TABLE zs_player_map_stats (server_id INTEGER, account_id INTEGER, map_name TEXT COLLATE NOCASE, matches INTEGER, kills INTEGER, deaths INTEGER)');
foreach ([[2, 'ctf_Ash', 10, 600, 30, 36000, '2026-12-01 10:00:00', ['voted_in' => 4, 'fastest_cap_sec' => 7.5, 'stayed_pct' => 80.5, 'joins' => 25]],
    [2, 'ctf_Run', 12, 180, 40, 5400, '2026-12-03 10:00:00', ['voted_in' => 0, 'fastest_cap_sec' => 3.25, 'stayed_pct' => 99, 'joins' => 19]],
    [2, 'ctf_Quick', 1, 19, 0, 60, '2026-12-02 10:00:00', []], [2, 'ctf_Never', 0, 0, 0, 0, null, []],
    [1, 'climb_a', 50, 5000, 0, 99999, '2026-12-04 10:00:00', []]] as $m) q('INSERT INTO zs_maps VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [...array_slice($m, 0, 7), json_encode($m[7])]);
foreach ([[2, 1, 'ctf_Ash', 1, 5, 5], [2, 2, 'ctf_ash', 0, 0, 1], [2, 3, 'ctf_Ash', 0, 0, 0], [2, 1, 'ctf_Run', 1, 0, 0]] as $of) q('INSERT INTO zs_player_map_stats VALUES (?, ?, ?, ?, ?, ?)', $of);
// the website keeps a vote under the name in small letters
foreach ([['ctf_ash', 8], ['ctf_ash', 10], ['ctf_run', 6]] as $i => [$name, $score]) q("INSERT INTO zs_web_ratings VALUES (2, 'map', ?, ?, ?)", [$name, 'v' . $i, $score]);
foreach (['runs', 'finishes', 'resets', 'seconds', 'pure_wr_ticks', 'pure_wr_id', 'save_wr_ticks', 'save_wr_id', 'pure_finishers', 'save_finishers', 'first_date'] as $column) $db->exec("ALTER TABLE zs_climb_maps ADD COLUMN $column INTEGER DEFAULT 0");
foreach ([[1, 'climb_a', 100, 5, 1000], [1, 'climb_b', 40, 30, 5000], [1, 'climb_c', 10, 1, 10], [3, 'climb_q', 70, 0, 0], [1, 'climb_none', 0, 0, 0]] as $m)
    q('INSERT INTO zs_climb_maps (server_id, map_name, runs, finishes, seconds) VALUES (?, ?, ?, ?, ?)', $m);

$told = static fn(array $list): string => implode(', ', array_map(static fn(array $r): string => $r['name'] . ' ' . round((float) $r['v'], 2), $list));
$b = map_rank_boards([2]);
same(['plays', 'time', 'kills', 'pace', 'players', 'rating', 'votes', 'caps', 'fastcap', 'stay', 'recent'], array_keys($b), 'the rankings of a server with fights, in the order of the page');
$told2 = array_map($told, array_diff_key($b, ['recent' => 1]));
same(['plays' => 'ctf_Run 12, ctf_Ash 10, ctf_Quick 1', 'time' => 'ctf_Ash 36000, ctf_Run 5400, ctf_Quick 60', 'kills' => 'ctf_Ash 600, ctf_Run 180, ctf_Quick 19',
    'pace' => 'ctf_Run 2, ctf_Ash 1', 'players' => 'ctf_Ash 2, ctf_Run 1', 'rating' => 'ctf_Ash 9, ctf_Run 6', 'votes' => 'ctf_Ash 4', 'caps' => 'ctf_Run 40, ctf_Ash 30',
    'fastcap' => 'ctf_Run 3.25, ctf_Ash 7.5', 'stay' => 'ctf_Ash 80.5'], $told2, 'each ranking; no pace of a map played for a minute, no share of a map few people joined');
same('ctf_Run, ctf_Quick, ctf_Ash', implode(', ', array_column($b['recent'], 'name')), 'the last matches first');
same(2, (int) $b['rating'][0]['n'], 'the number of its votes');

$b = map_rank_boards([1, 3]);
same(['runs' => 'climb_a 100, climb_q 70, climb_b 40, climb_c 10', 'finishes' => 'climb_b 30, climb_a 5, climb_c 1', 'climbed' => 'climb_b 5000, climb_a 1000, climb_c 10', 'hard' => 'climb_a 5, climb_b 75'],
    array_map($told, $b), 'climb servers: of two of them, without the fights; the hardest from ' . MAP_RANK_TRIES . ' attempts and one finish on');
$b = map_rank_boards([1, 2]);
check(isset($b['plays'], $b['runs']) && !in_array('climb_a', array_column($b['plays'], 'name'), true), 'both kinds of servers: both kinds of rankings');
for ($i = 0; $i < 15; $i++) q('INSERT INTO zs_maps VALUES (2, ?, 5, 1, 0, 60, NULL, ?)', ['ctf_' . $i, '{}']);
same(MAP_RANK_ROWS, count(map_rank_boards([2])['plays']), 'only the first ones');

same(['plays' => [2, 18], 'time' => [1, 18], 'kills' => [1, 18], 'caps' => [2, 2]], map_rank_places(2, ['plays' => 10, 'playtime_sec' => 36000, 'kills' => 600, 'caps' => 30]), 'the places of a map');
same([], map_rank_places(2, ['plays' => 0, 'playtime_sec' => 0, 'kills' => 0, 'caps' => 0]), 'none of a map nobody played');
check(str_contains(map_rank_line(2, ['plays' => 10]), 'p=mapranks#plays') && map_rank_line(2, []) === '', 'its page leads to the rankings');
echo "Rankings of the maps OK\n";
