<?php
// php tests/website/server_records.php: the records of the page of a server (pages/server.php server_records): the best of
// every figure, of equal ones the older profile's; nothing and a share of too few tries are no record. The accounts are
// read once and the answer is kept (lib/db.php cached_for), each server's apart; so are the rules of the climb points.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/apcu.inc';
require __DIR__ . '/sqlite.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
function cfg(string $key, $default = null) { return $key === 'servers' ? array_fill_keys(range(1, 5), 'Server') : $default; }
preg_match('/^function cached_for\(.*?^}/ms', aft_source(ZS_ROOT . '/lib/db.php'), $m) || throw new RuntimeException('cached_for is not in lib/db.php');
eval($m[0]);
require ZS_ROOT . '/lib/util.php';
require ZS_ROOT . '/lib/stats.php';
require ZS_ROOT . '/lib/climb_points.php';
require ZS_ROOT . '/pages/server.php';
sqlite_site();
db()->exec('CREATE TABLE zs_players (server_id INT, profile_id INT, name TEXT, kills INT, deaths INT, caps INT, shots INT, hits INT, headshots INT, playtime_sec INT, data TEXT)');
$player = static function (int $sid, int $id, string $name, array $figures, ?array $json): void {
    $f = $figures + array_fill_keys(['kills', 'deaths', 'caps', 'shots', 'hits', 'headshots', 'playtime_sec'], 0);
    q('INSERT INTO zs_players VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$sid, $id, $name, $f['kills'], $f['deaths'], $f['caps'], $f['shots'], $f['hits'], $f['headshots'],
        $f['playtime_sec'], $json === null ? null : json_encode($json)]);
};
$player(1, 9, 'Late', ['kills' => 120, 'deaths' => 60, 'caps' => 5, 'shots' => 1000, 'hits' => 500, 'headshots' => 100, 'playtime_sec' => 50],
    ['best_streak' => 9, 'fastest_cap_sec' => 12.5, 'longest_kill_m' => 30.25, 'days_played' => 0]);
$player(1, 4, 'Early', ['kills' => 120, 'deaths' => 60, 'caps' => 7, 'shots' => 999, 'hits' => 900, 'headshots' => 90, 'playtime_sec' => 40],
    ['best_streak' => 9, 'fastest_cap_sec' => 0, 'longest_kill_m' => 100.5, 'days_played' => 0]);
$player(1, 5, 'Few', ['kills' => 99, 'deaths' => 1, 'shots' => 100, 'hits' => 100, 'headshots' => 100], ['best_streak' => 10, 'fastest_cap_sec' => 13]);
$player(1, 6, 'Bare', [], null);
$player(2, 4, 'Other', ['kills' => 7], null);
$told = static fn(int $sid): array => array_map(static fn(array $r): string => $r[1]['name'] . ' ' . $r[1]['v'], array_column(server_records($sid), null, 0));

$first = $told(1);
same(['st_kills' => 'Early 120', 'st_best_streak' => 'Few 10', 'st_longest_kill_m' => 'Early 100.5', 'st_caps' => 'Early 7', 'st_fastest_cap_sec' => 'Late 12.5',
    'st_playtime_sec' => 'Late 50', 'rec_kd' => 'Early 2', 'rec_acc' => 'Late 50', 'rec_hs' => 'Late 20'], $first,
    'equal kills: the older profile; the fastest is the lowest but never 0; a share needs its 100 kills, 1000 shots, 500 hits; nobody has days');
db()->exec('DELETE FROM zs_players WHERE server_id=1');
same($first, $told(1), 'kept: the accounts are not read again');
same([600], array_values(array_unique($GLOBALS['apcu_ttl'])), 'for ten minutes');
same(['st_kills' => 'Other 7'], $told(2), 'another server has its own');
$GLOBALS['apcu_on'] = false;
same([], $told(1), 'without APCu they are read every time');
$GLOBALS['apcu_on'] = true;

// ---- the rules of the climb points: their part of what the server sends, whatever the rest is
db()->exec('CREATE TABLE zs_server (server_id INT, data TEXT)');
q('INSERT INTO zs_server VALUES (1, ?), (2, ?), (3, NULL), (4, ?)', [json_encode(['climb_points' => ['ranked_maps' => 'marked', 'tier_base' => [1, 2]], 'seasons' => []]),
    '{"climb_points": {"ranked', '{"climb_points": "x"}']);
same(['ranked_maps' => 'marked', 'tier_base' => [1, 2]], climb_points_info(), 'the rules');
check(climb_ranked_marked(), 'only the marked maps give points');
foreach ([2 => 'broken JSON', 3 => 'no data', 4 => 'no rules', 5 => 'no such server'] as $sid => $what) {
    $_GET['s'] = $sid;
    same([], climb_points_info(), $what . ': none');
}
same(60, end($GLOBALS['apcu_ttl']), 'a change of the rules shows within a minute');
echo "Server records OK\n";
