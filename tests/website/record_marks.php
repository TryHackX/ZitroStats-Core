<?php
declare(strict_types=1);
// php tests/website/record_marks.php: the record mark of a run. A run that set the record when it was saved keeps "Record"
// while it is the record of its map and mode, and shows "Former record" once a faster run beat it; a run waiting for a
// decision keeps "Record". A list asks for all of its marks at once and shows the same ones (SQLite in memory; the first
// part has no database: val() answers the record of the map).
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';

function cfg(string $key, $fallback = null) { return $fallback; }
$asked = [];
function val(string $sql, array $args = [])
{
    global $asked, $db;
    $asked[] = $args;
    if (isset($db)) return rows($sql, $args, false)[0]['run_id'] ?? null;
    if (strpos($sql, "status = 'approved'") === false || strpos($sql, 'ORDER BY ticks, run_date, run_id LIMIT 1') === false) {
        throw new RuntimeException('not the query of the record');
    }
    return [1, 'adi_gloom2', 'pure'] === $args ? 11 : null;
}
function rows(string $sql, array $args = [], bool $count = true): array
{
    global $asked, $db;
    if ($count) $asked[] = $args;
    $st = $db->prepare($sql);
    foreach ($args as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
}

$run = static fn(int $id, int $bits, string $status = 'approved'): array =>
    ['run_id' => $id, 'flag_bits' => $bits, 'status' => $status, 'map_name' => 'adi_gloom2', 'climb_mode' => 'pure'];

// without the question (the admin lists, the moderation): as before
check(flag_badges(CRF_WR, 'approved') === '<span class="badge wr">Record</span>', 'the old mark');
// the record of now and a record beaten since
$now = flag_badges(CRF_WR, 'approved', run_record_now(1, $run(11, CRF_WR)));
check(strpos($now, '<span class="badge wr" title="The record of the map in this mode now.">Record</span>') !== false, 'the record of now: ' . $now);
$former = flag_badges(CRF_WR, 'approved', run_record_now(1, $run(7, CRF_WR)));
check(strpos($former, '<span class="badge dim" title="') === 0 && strpos($former, '>Former record</span>') !== false, 'a former record: ' . $former);
check(count($asked) === 1, 'the record of a map is asked once a page');
// a run without the mark, and one waiting for a decision, ask nothing
check(run_record_now(1, $run(12, 0)) === null, 'a run without the mark');
check(run_record_now(1, $run(13, CRF_WR, 'pending')) === null, 'a pending run');
check(flag_badges(CRF_WR, 'pending', null) === '<span class="badge wr">Record</span>', 'a pending record keeps its mark');
check(count($asked) === 1, 'nothing asked for runs without the question');
// other marks stay beside it
$both = flag_badges(CRF_WR | CRF_NO_REPLAY, 'approved', false);
check(strpos($both, 'Former record') !== false && strpos($both, 'badge warn') !== false, 'the other marks: ' . $both);
// a map with no record (none approved)
check(run_record_now(1, ['map_name' => 'other'] + $run(5, CRF_WR)) === false, 'no record: a former one');
$GLOBALS['ZS_LANG'] = 'pl';
check(strpos(flag_badges(CRF_WR, 'approved', false), '>Dawny rekord</span>') !== false, 'Polish');
check(strpos(flag_badges(CRF_WR, 'approved', true), 'title="Obecny rekord mapy w tym trybie."') !== false, 'Polish hint');

// ---- a list: 40 runs of 2 servers on 6 maps in 2 modes, with equal times, a faster run that waits, refused and broken ones
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE zs_climb_runs (server_id INT, run_id INT, run_date TEXT, map_name TEXT COLLATE NOCASE, climb_mode TEXT, ticks INT, status TEXT, flag_bits INT)');
mt_srand(11);
$list = [];
foreach (range(1, 40) as $id) {
    $list[] = $r = ['server_id' => mt_rand(1, 2), 'run_id' => $id, 'run_date' => '2026-12-' . mt_rand(10, 12), 'map_name' => ['climb_', 'Climb_'][mt_rand(0, 1)] . mt_rand(1, 6),
        'climb_mode' => ['pure', 'save'][mt_rand(0, 1)], 'ticks' => mt_rand(0, 4) * 100, 'status' => ['approved', 'approved', 'approved', 'pending', 'rejected'][mt_rand(0, 4)],
        'flag_bits' => mt_rand(0, 3) ? CRF_WR : 0];
    $db->prepare('INSERT INTO zs_climb_runs VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_values($r));
}
$marks = static fn(?int $sid): array => array_map(static fn(array $r): ?bool => run_record_now($sid ?? $r['server_id'], $r), $list);
$single = $marks(null);
check(count(array_keys($single, true, true)) > 3 && count(array_keys($single, false, true)) > 3 && in_array(null, $single, true), 'the list has records, former ones and runs without the question');
$asked = $GLOBALS['ZS_RECORD_RUNS'] = [];
record_runs_load($list, null);
check(count($asked) === 1, 'the runs of every server are asked for in one query');
check($marks(null) === $single && count($asked) === 1, 'the same marks, without another query');
$one = array_values(array_filter($list, static fn(array $r): bool => $r['server_id'] === 2));
$asked = $GLOBALS['ZS_RECORD_RUNS'] = [];
record_runs_load(array_map(static fn(array $r): array => array_diff_key($r, ['server_id' => 0]), $one), 2);
foreach ($one as $r) check(run_record_now(2, $r) === $single[array_search($r, $list, true)], 'the list of one server: run ' . $r['run_id']);
check(count($asked) === 1, 'in one query too');
record_runs_load($one, 2);
record_runs_load([], 1);
check(count($asked) === 1, 'nothing is asked for again, nothing for an empty list');
echo "Record marks OK\n";
