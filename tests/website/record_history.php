<?php
// php tests/website/record_history.php: 7.7.0 (audit WWW-03). The record history of a route (lib/climb_history.php
// climb_record_ids) is picked by the database: only the records come back, in the order they were set, the same as
// the scan of every approved run in PHP gave before. SQLite in memory stands in for MariaDB (same window function).
declare(strict_types=1);
require __DIR__ . '/../../website/lib/climb_history.php';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$fetched = 0;
function q(string $sql, array $args = []): PDOStatement
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(); }
function row(string $sql, array $args = []): ?array { return q($sql, $args)->fetch() ?: null; }
function val(string $sql, array $args = []) { $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function has_column(string $t, string $c): bool { return true; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function all_servers_view(): bool { return false; }
function cfg(string $k, $d = null) { return $d; }
function site_icon(string $k): string { return ''; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

$pdo->exec('CREATE TABLE zs_climb_runs (server_id INT, run_id INT, map_name TEXT, climb_mode TEXT, status TEXT, ticks INT, run_date TEXT, route_id TEXT)');
mt_srand(770);
$ins = $pdo->prepare('INSERT INTO zs_climb_runs VALUES (?,?,?,?,?,?,?,?)');
$start = strtotime('2026-01-01 00:00:00');
for ($id = 1; $id <= 5000; $id++) {
    // equal dates (several runs in one second), equal times, other maps, servers, routes and statuses between them
    $date = date('Y-m-d H:i:s', $start + intdiv($id, 3) * 60 + mt_rand(0, 1));
    $ins->execute([mt_rand(0, 9) ? 1 : 2, $id, mt_rand(0, 4) ? 'climb_a' : 'climb_b', mt_rand(0, 5) ? 'pure' : 'save',
        mt_rand(0, 7) ? 'approved' : 'pending', mt_rand(900, 60000), $date, mt_rand(0, 3) ? 'r1' : 'r2']);
}

// the scan of 7.6.1: every approved run of the route in its order, the records picked in PHP
function old_records(string $where, array $args): array
{
    $best = null;
    $out = [];
    $st = q('SELECT run_id,ticks' . $where . ' ORDER BY run_date,run_id', $args);
    while ($r = $st->fetch()) {
        $ticks = (int) $r['ticks'];
        if ($best === null || $ticks < $best) { $best = $ticks; $out[] = (int) $r['run_id']; }
    }
    return $out;
}

$where = " FROM zs_climb_runs WHERE server_id=? AND map_name=? AND climb_mode=? AND status='approved' AND ticks>0";
foreach ([[1, 'climb_a', 'pure'], [1, 'climb_b', 'save'], [2, 'climb_a', 'pure']] as $args) {
    foreach (['', ' AND route_id=?'] as $route) {
        $a = $route === '' ? $args : array_merge($args, ['r1']);
        $new = climb_record_ids($where . $route, $a);
        $old = old_records($where . $route, $a);
        check($new === $old && count($old) > 1, implode('/', $a) . ': the same ' . count($old) . ' records in the same order');
    }
}
// a tie does not set a record; the first run of a route is its first record
$pdo->exec("DELETE FROM zs_climb_runs");
$pdo->exec("INSERT INTO zs_climb_runs VALUES (1,1,'m','pure','approved',500,'2026-01-01 00:00:00','r'),(1,2,'m','pure','approved',500,'2026-01-01 00:00:00','r'),
    (1,3,'m','pure','approved',400,'2026-01-01 00:00:00','r'),(1,4,'m','pure','approved',450,'2026-01-02 00:00:00','r'),(1,5,'m','pure','approved',399,'2026-01-03 00:00:00','r')");
check(climb_record_ids($where, [1, 'm', 'pure']) === [1, 3, 5], 'a tie is no record, a later slower run is none, the first run is');
check(climb_record_ids($where, [1, 'other', 'pure']) === [], 'a route without runs has no records');

// two versions of the route: the record of the map stands on the older one, the page opens with the newer one
$pdo->exec('DELETE FROM zs_climb_runs');
$pdo->exec('ALTER TABLE zs_climb_runs ADD COLUMN account_id INT DEFAULT 0');
$pdo->exec('ALTER TABLE zs_climb_runs ADD COLUMN player_name TEXT');
$pdo->exec('CREATE TABLE zs_climb_times (server_id INT, map_name TEXT, climb_mode TEXT, approved_ticks INT)');
$pdo->exec("INSERT INTO zs_climb_runs (server_id, run_id, map_name, climb_mode, status, ticks, run_date, route_id, player_name) VALUES
    (1, 1, 'm', 'pure', 'approved', 3000, '2026-01-01 00:00:00', 'old', 'Quick'), (1, 2, 'm', 'pure', 'approved', 3600, '2026-02-01 00:00:00', 'new', 'Later'),
    (1, 3, 'm', 'pure', 'approved', 3300, '2026-03-01 00:00:00', 'new', 'Latest')");
$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['ZS_LANG'] = 'en';
$page = static function (string $route): string {
    $_GET = ['wrroute' => $route];
    ob_start();
    map_climb_history('m', 'pure');
    return (string) ob_get_clean();
};
$new = $page('');
check(preg_match('~Latest .{0,80}standing on this route ~u', strip_tags($new)) === 1 && !preg_match('~still standing(?! on this route)~', $new), 'a time that is no record of the map stands on its route only');
check(preg_match('~<p class="wr-now">The record of the map now: <a href="[^"]*run=1">0:50\.000</a> · Quick</p>~', $new) === 1, 'the record of the map is named beside it');
$old = $page('old');
check(!str_contains($old, 'wr-now') && str_contains($old, 'standing on this route'), 'the route of the record needs no such line');
$pdo->exec("DELETE FROM zs_climb_runs WHERE route_id = 'old'");
$only = $page('');
check(!str_contains($only, 'on this route') && str_contains($only, 'still standing') && !str_contains($only, 'wr-now'), 'a map with one route: the words as before');
echo "Record history OK\n";
