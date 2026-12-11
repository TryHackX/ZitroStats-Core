<?php
// php tests/website/network_averages.php: 7.7.0 (audit WWW-12). The averages of a player over several servers (the
// distance of the kills and of the hits, the time to kill: lib/stats.php stat_sql_all) count each server by what its
// average was made of (its kills, its hits), not one server one vote. SQLite in memory stands in for MariaDB (the same
// JSON_EXTRACT, CAST, SUM and AVG); the library writes only the average of each server.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/stats.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE zs_players (server_id INT, profile_id INT, steam TEXT, kills INT, hits INT, last_seen TEXT, data TEXT)');
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function network(PDO $pdo, string $key, array $servers): ?float
{
    $pdo->exec('DELETE FROM zs_players');
    $ins = $pdo->prepare('INSERT INTO zs_players VALUES (?, 1, ?, ?, ?, ?, ?)');
    foreach ($servers as $sid => [$kills, $hits, $value]) {
        $ins->execute([$sid, 'S1', $kills, $hits, '2026-12-1' . $sid, json_encode([$key => $value])]);
    }
    $v = $pdo->query('SELECT ' . stat_sql_all($key) . ' AS v FROM zs_players p GROUP BY p.steam')->fetchColumn();
    return $v === null ? null : round((float) $v, 2);
}

// 99 kills at 10 m on one server, one kill at 100 m on another: 10.9 m (the plain average of the servers said 55)
check(network($pdo, 'avg_kill_dist_m', [1 => [99, 0, 10], 2 => [1, 0, 100]]) === 10.9, 'the distance of the kills: 99 + 1 kills');
check(network($pdo, 'avg_kill_dist_m', [1 => [1, 0, 10], 2 => [99, 0, 100]]) === 99.1, 'the other way round');
// the time to kill by the kills, the distance of the hits by the hits
check(network($pdo, 'avg_ttk_sec', [1 => [30, 0, 0.5], 2 => [10, 0, 1.5]]) === 0.75, 'the time to kill');
check(network($pdo, 'avg_hit_dist_m', [1 => [0, 300, 20], 2 => [5, 100, 40]]) === 25.0, 'the distance of the hits by the hits');
// a server without a measure (0) counts for nothing; no measure anywhere is none
check(network($pdo, 'avg_kill_dist_m', [1 => [50, 0, 0], 2 => [10, 0, 30]]) === 30.0, 'a server without a measure counts for nothing');
check(network($pdo, 'avg_kill_dist_m', [1 => [50, 0, 0], 2 => [10, 0, 0]]) === null, 'no measure at all: none');
// a measure without kills (an older record) still counts, as the plain average
check(network($pdo, 'avg_kill_dist_m', [1 => [0, 0, 12], 2 => [0, 0, 18]]) === 15.0, 'measures without their kills: the plain average');
// one server: its own average
check(network($pdo, 'avg_kill_dist_m', [1 => [7, 0, 23.4]]) === 23.4, 'one server: its own average');
echo "Network averages OK\n";
