<?php
declare(strict_types=1);
// The progress of a run against the best it beat (lib/climb_history.php run_progress) and the busiest squares of the heat of a
// map (lib/thumb.php heat_top_cells).
// Run: php tests/website/run_progress.php
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/climb_history.php';
require __DIR__ . '/../../website/lib/thumb.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function has_column(string $table, string $column): bool { return true; }

// a checkpoint run against the best it beat; the parts in seconds, minus = faster
$p = run_progress(['ticks' => 3000, 'prev_best' => 3300, 'prev_run' => 7, 'splits' => '1000,2000', 'prev_splits' => '1100,2150', 'auto_splits' => '']);
check($p !== null && $p['total'] === -300 && $p['prev_run'] === 7 && !$p['auto'], 'progress: the total and the run it beat');
check(array_column($p['parts'], 1) === [-100, -50, -150], 'progress: the gain of each checkpoint part and of the finish');
$p = run_progress(['ticks' => 3000, 'prev_best' => 3300, 'prev_run' => 7, 'splits' => '', 'prev_splits' => '700,1400,2100,2800', 'auto_splits' => '600,1200,1800,2400']);
check($p !== null && $p['auto'] && count($p['parts']) === 5 && array_sum(array_column($p['parts'], 1)) === -300, 'progress: five parts of the way without checkpoints');
check(run_progress(['ticks' => 3000, 'prev_best' => 2900, 'splits' => '', 'prev_splits' => '', 'auto_splits' => '']) === null, 'progress: none when the run is not faster');
$p = run_progress(['ticks' => 3000, 'prev_best' => 3300, 'prev_run' => 7, 'splits' => '1000,2000', 'prev_splits' => '1100', 'auto_splits' => '']);
check($p !== null && $p['parts'] === [], 'progress: no parts when the checkpoints differ');
// a checkpoint the run missed (0) keeps the places of the others: its part joins the next one
$p = run_progress(['ticks' => 4000, 'prev_best' => 4400, 'prev_run' => 7, 'splits' => '1000,0,3000', 'prev_splits' => '1100,2000,3200', 'auto_splits' => '']);
check($p !== null && !$p['auto'] && array_column($p['parts'], 1) === [-100, -100, -200] && array_column($p['parts'], 0)[1] === t('prog_cp', 3),
    'progress: a missed checkpoint joins its part to the next');

// the busiest squares, kills and deaths together; ties higher up, then further left
$top = heat_top_cells([[1, 1, 2, 1], [5, 0, 1, 2], [0, 3, 9, 0], [2, 2, 0, 0], 'x']);
check(array_map(static fn(array $c): string => $c[0] . ',' . $c[1], $top) === ['0,3', '5,0', '1,1'], 'heat: the busiest squares first, empty ones left out');
echo "Run progress OK\n";
