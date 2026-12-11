<?php
// php tests/website/map_reset_answer.php: 7.7.0 (audit WWW-35). An operation of Admin -> Server data gets two answers
// from the library (7.5.0 and later): "ok: ..." when it takes it, then "done: ..." or "failed: ...". A reset of maps
// whose "ok" was older than 15 minutes counted as done (a library of 7.4.0 only says "ok"), and the map's page told the
// admins that the statistics were reset, without knowing it. Now only "done" is done; "ok" without an end is unknown
// (lib/server_ops.php admin_op_answer, lib/map_reset.php map_reset_answer), "failed" stays failed.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/server_ops.php';
require __DIR__ . '/../../website/lib/map_reset.php';

function t(string $k, ...$a): string { return $k . ($a ? ':' . implode('|', $a) : ''); }
function fmt_date($d, bool $time = true): string { return 'D'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
// a row as map_reset_last reads it: the ages by the clock of the database
$row = static fn(string $action, string $result, int $doneAgo): array => ['action'=>$action, 'created_at'=>'2026-12-10 12:00:00', 'applied_at'=>'2026-12-10 12:00:30',
    'result'=>$result, 'age_sent'=>$doneAgo + 30, 'age_done'=>$doneAgo, 'map_name'=>'climb_A'];

// taken, no end after 901 seconds
$a = admin_op_answer($row('mapreset', 'ok: a backup first, then the statistics of map climb_A are reset', 901));
check($a['state'] === 'unknown' && $a['class'] === 'warn' && !$a['open'], 'a reset taken without an end after 15 minutes: unknown, not done');
check(map_reset_answer($row('mapreset', 'ok: a backup first, then the statistics of map climb_A are reset', 901)) === ['warn', 'op_accepted_old:D'],
    'the map\'s page: taken, the end not reported (not "reset")');
check(map_reset_answer($row('mapsreset', 'ok: a backup first, then the statistics of all maps are reset', 5000))[0] === 'warn', 'all maps: the same');
// within 15 minutes: still waiting
$a = admin_op_answer($row('mapreset', 'ok: a backup first, then the statistics of map climb_A are reset', 300));
check($a['state'] === 'waiting' && $a['open'], 'taken a while ago: it still waits');
// the end reported
check(map_reset_answer($row('mapreset', 'done: the statistics of map climb_A are reset', 901)) === ['ok', 'map_reset_finished:D'], 'done: the statistics were reset');
check(map_reset_answer($row('mapsreset', 'done: the statistics of all maps are reset', 901)) === ['ok', 'maps_reset_finished:D'], 'done for all maps: reset');
check(map_reset_answer($row('mapreset', 'failed: the backup failed', 901))[0] === 'bad', 'failed: a failure');
// another operation taken without an end: unknown, as before
$a = admin_op_answer($row('playersreset', 'ok: a backup first, then every player is reset', 901));
check($a['state'] === 'unknown' && str_starts_with($a['text'], 'op_stuck'), 'another operation without an end: unknown, as before');
echo "Map reset answer OK\n";
