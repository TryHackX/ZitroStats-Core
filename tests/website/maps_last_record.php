<?php
// php tests/website/maps_last_record.php: 7.12.1 (the owner's review of 7.12.0, point 2). The list of climb maps has the
// date and time of each map's last record - the newer of the dates of the best times of the holders of its PURE and SAVE
// records - and is ordered by it by default, the newest first, maps without a record last; every other order (the sort=
// words of older links and each sortable heading, both ways) still runs. The queries of pages/public.php
// (maps_climb_orders, climb_record_at_sql, lib/util.php table_order_sql) on SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/pages/public.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function cfg(string $k, $d = null) { return $d; }
function t(string $k, ...$a): string { return $k; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
function names(string $by): array
{
    $sql = 'SELECT cm.*, ' . climb_record_at_sql('cm') . ' AS record_at FROM zs_climb_maps cm WHERE server_id = ? ORDER BY ' . $by;
    $st = $GLOBALS['pdo']->prepare($sql);
    $st->execute([1]);
    return array_map(static fn(array $r): string => $r['map_name'] . '@' . ($r['record_at'] ?? '-'), $st->fetchAll(PDO::FETCH_ASSOC));
}

$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT, kind TEXT, tier INT, tier_used INT, pure_wr_ticks INT, pure_wr_id INT, save_wr_ticks INT, save_wr_id INT,
    pure_finishers INT, save_finishers INT, runs INT, finishes INT, resets INT, seconds INT, first_date TEXT)');
$db->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_ticks INT, best_date TEXT, PRIMARY KEY (server_id, account_id, map_name, climb_mode))');
// [map, PURE record (ticks, holder), SAVE record (ticks, holder), runs]
$maps = [['ctf_Old', 900, 1, 0, 0, 5], ['ctf_New', 800, 2, 0, 0, 9], ['ctf_SaveOnly', 0, 0, 700, 3, 2], ['ctf_None', 0, 0, 0, 0, 7], ['ctf_Both', 600, 1, 650, 4, 3]];
foreach ($maps as [$name, $pt, $pid, $st, $sidAcc, $runs]) {
    $db->prepare("INSERT INTO zs_climb_maps VALUES (1, ?, 'normal', 0, 1, ?, ?, ?, ?, 1, 0, ?, 1, 0, 60, '2026-01-01 10:00:00')")->execute([$name, $pt, $pid, $st, $sidAcc, $runs]);
}
// the best times: the holders' own dates are the records' dates; a faster time of another account that is not the record
// (pending, not approved) and the holder's time in the other mode do not count
foreach ([[1, 'ctf_Old', 'pure', 900, '2026-03-01 12:00:00'], [2, 'ctf_New', 'pure', 800, '2026-12-14 18:45:00'], [9, 'ctf_New', 'pure', 500, '2026-12-15 09:00:00'],
    [3, 'ctf_SaveOnly', 'save', 700, '2026-06-10 08:30:00'], [3, 'ctf_SaveOnly', 'pure', 0, '2026-12-01 00:00:00'],
    [1, 'ctf_Both', 'pure', 600, '2026-05-05 05:05:00'], [4, 'ctf_Both', 'save', 650, '2026-11-11 11:11:00'], [5, 'ctf_None', 'pure', 0, null]] as [$acc, $name, $mode, $ticks, $date]) {
    $db->prepare('INSERT INTO zs_climb_times VALUES (1, ?, ?, ?, ?, ?)')->execute([$acc, $name, $mode, $ticks, $date]);
}
// another server's map of the same name with a newer date: not this one's record
$db->exec("INSERT INTO zs_climb_times VALUES (2, 2, 'ctf_Old', 'pure', 100, '2026-12-15 10:00:00')");

[$sorts, $columns] = maps_climb_orders();
check(array_key_first($sorts) === 'record' && isset($columns['record']), 'the last record is an order and a sortable column');
$default = names(table_order_sql([], $columns, $sorts['record'] . ', map_name'));
check($default === ['ctf_New@2026-12-14 18:45:00', 'ctf_Both@2026-11-11 11:11:00', 'ctf_SaveOnly@2026-06-10 08:30:00', 'ctf_Old@2026-03-01 12:00:00', 'ctf_None@-'],
    'by default the newest record first, the newer of PURE and SAVE, a map without a record last: ' . implode(', ', $default));
$asc = names(table_order_sql(['record' => 'asc'], $columns, $sorts['record'] . ', map_name'));
check($asc[0] === 'ctf_Old@2026-03-01 12:00:00' && end($asc) === 'ctf_None@-', 'its heading once: the oldest first, still without a record last');
$desc = names(table_order_sql(['record' => 'desc'], $columns, $sorts['name'] . ', map_name'));
check($desc[0] === 'ctf_New@2026-12-14 18:45:00' && end($desc) === 'ctf_None@-', 'twice: the newest first');
foreach (array_keys($sorts) as $sort) {
    check(count(names(table_order_sql([], $columns, $sorts[$sort] . ', map_name'))) === 5, "sort=$sort still runs");
}
foreach (array_keys($columns) as $col) {
    foreach (['asc', 'desc'] as $dir) check(count(names(table_order_sql([$col => $dir], $columns, $sorts['record'] . ', map_name'))) === 5, "the heading $col ($dir) still runs");
}
check(names(table_order_sql(['name' => 'asc'], $columns, $sorts['record'] . ', map_name'))[0] === 'ctf_Both@2026-11-11 11:11:00', 'by name: the names first, the date only breaks ties');
$th = maps_record_head('<th scope="col" class="r"><a class="order-link" rel="nofollow" data-column="record" href="?x" title="order_help">Last record</a></th>');
check(str_contains($th, 'title="maps_last_record_tip · order_help"'), 'its heading says what the date is, before how to sort');
echo "Maps last record OK\n";
