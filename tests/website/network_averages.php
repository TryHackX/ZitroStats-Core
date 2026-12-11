<?php
// php tests/website/network_averages.php: 7.7.0 (audit WWW-12). The averages of a player over several servers (the
// distance of the kills and of the hits, the time to kill: lib/stats.php stat_sql_all) count each server by what its
// average was made of (its kills, its hits), not one server one vote. SQLite in memory stands in for MariaDB (the same
// JSON_EXTRACT, CAST, SUM and AVG). 7.8.0: the library writes how many each average was measured on beside it; an
// older record without the count counts by its kills or hits.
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
    // 7.8.0: a fourth item, the counts the library of 7.8.0 writes beside the average (kill_dist_n, ttk_n, hit_dist_n)
    foreach ($servers as $sid => $s) {
        [$kills, $hits, $value] = $s;
        $ins->execute([$sid, 'S1', $kills, $hits, '2026-12-1' . $sid, json_encode([$key => $value] + ($s[3] ?? []))]);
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
// 7.8.0: the counts behind the averages, where the library wrote them: 100 kills but 10 measured at 10 m, and 10 kills
// all measured at 100 m make 55 m (by the kills it would be 18.2 m)
check(network($pdo, 'avg_kill_dist_m', [1 => [100, 0, 10, ['kill_dist_n' => 10]], 2 => [10, 0, 100, ['kill_dist_n' => 10]]]) === 55.0,
    'the distance of the kills by the kills measured');
check(network($pdo, 'avg_ttk_sec', [1 => [100, 0, 0.5, ['ttk_n' => 20]], 2 => [10, 0, 1.0, ['ttk_n' => 5]]]) === 0.6, 'the time to kill by the kills timed');
check(network($pdo, 'avg_hit_dist_m', [1 => [0, 500, 20, ['hit_dist_n' => 100]], 2 => [0, 50, 40, ['hit_dist_n' => 50]]]) === 26.67,
    'the distance of the hits by the hits measured');
// a record of an older library (no count) beside a new one: its kills stand in for the count
check(network($pdo, 'avg_kill_dist_m', [1 => [100, 0, 10, ['kill_dist_n' => 10]], 2 => [30, 0, 50]]) === 40.0, 'an older record counts by its kills');
echo "Network averages OK\n";
