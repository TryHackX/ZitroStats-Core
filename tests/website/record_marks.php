<?php
declare(strict_types=1);
// 7.5.4: the record mark of a run. A run that set the record when it was saved keeps "Record" while it is the record of
// its map and mode, and shows "Former record" once a faster run beat it; a run waiting for a decision keeps "Record".
// No database: val() answers the record of the map.
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';

function cfg(string $key, $fallback = null) { return $fallback; }
$asked = [];
function val(string $sql, array $args = [])
{
    global $asked;
    $asked[] = $args;
    if (strpos($sql, "status = 'approved'") === false || strpos($sql, 'ORDER BY ticks, run_date, run_id LIMIT 1') === false) {
        throw new RuntimeException('not the query of the record');
    }
    return [1, 'adi_gloom2', 'pure'] === $args ? 11 : null;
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
echo "Record marks OK\n";
