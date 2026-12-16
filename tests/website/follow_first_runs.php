<?php
// php tests/website/follow_first_runs.php: 7.7.0 (audit WWW-36). A follow keeps where it began (from: the highest run of
// the server then). A follow begun before the server's first run has from 0, and the first look at the server
// (lib/follows.php follow_scan_runs without a mark) took a 0 for "unknown" and started from the newest run: the first
// runs of the followed player were never told. Now a start read from the runs of the server is kept as one (the
// state says so: runs), and a 0 not read from them (a follow of before 7.7.0) still starts from now on. SQLite in
// memory; the owner is kept as text (UNHEX stands in).
declare(strict_types=1);
// the flags of the runs as lib/util.php has them (its other functions are not needed); read with either line ending,
// defined without eval
$util = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../website/lib/util.php'));
preg_match_all('/^const (CRF_[A-Z_]+) = (\d+);$/m', $util, $flags, PREG_SET_ORDER);
foreach ($flags as $f) define($f[1], (int) $f[2]);
require __DIR__ . '/../../website/lib/follows.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['pdo']->sqliteCreateFunction('UNHEX', static fn($s) => $s, 1);
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['pdo']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll();
}
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []) { $r = row($sql, $args); return $r === null ? null : reset($r); }
function has_table(string $t): bool { return $t === 'zs_climb_runs'; }
function has_column(string $t, string $c): bool { return false; }
function registered_servers(): array { return [1=>['name'=>'Climb', 'mode'=>'climb']]; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_climb_runs (run_id INT, server_id INT, account_id INT, player_name TEXT, map_name TEXT, climb_mode TEXT, ticks INT, ms INT,
    status TEXT, flag_bits INT, replay INT, max_step_px REAL, run_date TEXT, prev_ticks INT)');
$pdo->exec('CREATE TABLE zs_web_follow_marks (owner TEXT, server_id INT, last_run INT, max_seen INT, waiting TEXT)');
$follow = static fn(array $st): array => [7=>['name'=>'Seven', 'events'=>['record', 'first', 'pb'], 'state'=>'', 'st'=>follow_state(follow_state_text($st)),
    'owner'=>null, 'allowed'=>['record', 'first', 'pb']]];

// the follow begins on a server without runs
$start = follow_state_start(1, 7);
check($start['from'] === 0 && follow_state(follow_state_text($start))['runs'] === true, 'a follow before the first run: from 0, read from the runs');
// the followed player's first two runs come before the first look: a record, then a personal best
$pdo->exec("INSERT INTO zs_climb_runs VALUES (1, 1, 7, 'Seven', 'climb_A', 'pure', 900, 14400, 'approved', " . (CRF_WR | CRF_PB) . ", 1, 0, '2026-12-10 10:00:00', 0),
    (2, 1, 7, 'Seven', 'climb_B', 'pure', 800, 12800, 'approved', " . CRF_PB . ", 1, 0, '2026-12-10 10:05:00', 0)");
$followed = $follow($start);
$notes = [];
$mark = follow_scan_runs('a1', 1, $followed, [], $notes);
check(count($notes) === 1 && $notes[0][0] === 'fw_climb', 'the first look tells of the player\'s runs');
$detail = json_decode($notes[0][3], true);
check(array_column($detail['r'], 0) === [2, 1] && $detail['c'] === [1, 1, 0], 'both runs: the record of climb_A and the first finish of climb_B');
check($mark === [2, 2, ''], 'the mark goes to the newest run');

// a follow of before 7.7.0 with from 0 (not read from the runs): from now on, as before
$pdo->exec('DELETE FROM zs_web_follow_marks');
$old = ['from'=>0, 'band'=>0, 'up'=>time(), 'wait'=>[], 'ach'=>null];
$followed = $follow($old);
$notes = [];
$mark = follow_scan_runs('a2', 1, $followed, [], $notes);
check($notes === [] && $mark === [2, 2, ''], 'a 0 not read from the runs: from now on, nothing of before is told');

// a follow begun after run 1: only run 2
$followed = $follow(['from'=>1, 'runs'=>true] + $old);
$notes = [];
follow_scan_runs('a3', 1, $followed, [], $notes);
check(count($notes) === 1 && array_column(json_decode($notes[0][3], true)['r'], 0) === [2], 'a follow begun after run 1: run 2 alone');
echo "Follow first runs OK\n";
