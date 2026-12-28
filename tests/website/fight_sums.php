<?php
// php tests/website/fight_sums.php: how far and where the fights of a map ended (lib/fightlog.php fl_map_sum). The fights
// are read once for all the maps when APCu can keep them, and the answer is the one of the map alone; a log that was reset
// or is empty shows nothing old.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/apcu.inc';
require __DIR__ . '/sqlite.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');

sqlite_site();
db()->exec('CREATE TABLE zs_fights (server_id INT, fight_id INT, map_name TEXT COLLATE NOCASE, dist_px INT, zone INT, flags INT)');
db()->exec('CREATE TABLE zs_fight_accounts (server_id INT)');
db()->exec('CREATE TABLE zs_fight_state (server_id INT, enabled INT, fights INT, bytes INT, oldest_id INT, oldest_at TEXT, newest_id INT, newest_at TEXT, lost INT, keep_days INT, limit_mb INT)');
// lib/fightlog.php remembers the state of the log for a page: the second run of this test is the page of another visitor
if (($argv[1] ?? '') !== '') {
    $GLOBALS['apcu'] = unserialize(base64_decode($argv[2]));
    [$fights, $oldest, $newest] = array_map('intval', explode(',', $argv[1]));
    q("INSERT INTO zs_fight_state VALUES (1, 1, ?, 0, ?, '', ?, '', 0, 0, 0)", [$fights, $oldest, $newest]);
    require ZS_ROOT . '/lib/fightlog.php';
    exit(json_encode(fl_map_sum(1, 'ctf_ash')) . "\n");
}
mt_srand(7);
foreach (range(1, 400) as $id) {
    $map = $id % 40 === 0 ? 'ctf_Few' : ['ctf_Ash', 'inf_Biodome', 'CTF_ASH'][mt_rand(0, 2)];
    q('INSERT INTO zs_fights VALUES (1, ?, ?, ?, ?, ?)', [$id, $map, mt_rand(0, 9) === 0 ? 65535 : mt_rand(0, 2000), [0, 1, 2, 255][mt_rand(0, 3)], mt_rand(0, 15)]);
}
q("INSERT INTO zs_fights VALUES (2, 1, 'ctf_Ash', 10, 0, 0)");
q("INSERT INTO zs_fight_state VALUES (1, 1, 400, 0, 1, '', 400, '', 0, 0, 0)");
// 25 fights of known distances (px) and zones; 14 px are a metre
foreach ([0, 69, 70, 139, 140, 1399, 1400, 60000, 65535, 65535, ...array_fill(0, 15, 300)] as $i => $px) {
    q("INSERT INTO zs_fights VALUES (1, ?, 'ctf_Known', ?, ?, ?)", [500 + $i, $px, $i < 10 ? 0 : -1, $i < 2 ? 4 | 8 : 1]);
}
require ZS_ROOT . '/lib/fightlog.php';

$GLOBALS['apcu_on'] = false;
same(['n' => 25, 'dist' => [[0, 2], [2, 0], [1, 0], [15, 0], [0, 0], [0, 0], [1, 0], [2, 0]], 'dist_unknown' => 2, 'zones' => ['m' => [8, 0, 0], 'e' => [2, 0, 0], 'unknown' => 15]],
    fl_map_sum(1, 'ctf_known'), 'each distance under its edge, the estimated ones apart');
$alone = array_map(static fn(string $map): ?array => fl_map_sum(1, $map), $maps = ['ctf_ash', 'inf_Biodome', 'ctf_Few', 'ctf_None']);
same((int) val("SELECT COUNT(*) FROM zs_fights WHERE server_id=1 AND map_name='ctf_Ash'"), $alone[0]['n'], 'every fight of the map, in any letter case');
same($alone[0]['n'], array_sum(array_map('array_sum', $alone[0]['dist'])) + $alone[0]['dist_unknown'], 'each with its distance or without one');
same([null, null], array_slice($alone, 2), 'too few fights for a card, and none');
$GLOBALS['apcu_on'] = true;
same($alone, array_map(static fn(string $map): ?array => fl_map_sum(1, $map), $maps), 'read once for all the maps: the same answers');
same([900], array_values($GLOBALS['apcu_ttl']), 'in one entry, for a quarter of an hour');

// what another visitor's page finds later, with the fights gone from the table
$later = static function (string $state): ?array {
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, $state, base64_encode(serialize($GLOBALS['apcu']))])) . ' 2>&1', $out, $code);
    same(0, $code, implode("\n", $out));
    return json_decode(end($out), true);
};
same($alone[0], $later('450,1,450'), 'fifty fights later: the kept sums');
same(null, $later('3,401,403'), 'after a reset of the log the kept sums are of fights that are gone');
same(null, $later('0,0,400'), 'an empty log');
echo "Fight sums OK\n";
