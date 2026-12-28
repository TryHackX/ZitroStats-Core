<?php
declare(strict_types=1);
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/charts.php';
require __DIR__ . '/../../website/lib/climb_history.php';

function cfg(string $key, $fallback = null) { return $fallback; }
// no database here: the route numbers come from the finish times alone
function has_column(string $table, string $column): bool { return false; }
function render_histogram(string $mode, ?string $json): string
{
    ob_start();
    map_finish_histogram('Test', $mode, $json);
    return ob_get_clean();
}
function check_text(string $html, string $text): void
{
    if (strpos($html, $text) === false) throw new RuntimeException($text);
}

$base = ['mode' => 0, 'since' => '2026-01-02', 'last' => '2026-01-04', 'bins' => [0, 2, 0], 'known' => true];
$first = '0000000000000001-00000000';
$second = '0000000000000002-00000000';
$data = json_encode(['upper_ticks' => [900, 1800], 'series' => [
    ['route' => $first, 'known' => false] + $base,
    ['route' => $second, 'last' => '2026-01-03', 'bins' => [0, 0, 7]] + $base,
    ['route' => $first, 'mode' => 2, 'bins' => [1, 0, 0]] + $base,
]]);
$html = render_histogram('pure', $data);
check_text($html, 'the finish count is 2.');
check_text($html, 'single map session');
check_text($html, '0:15.000 – &lt; 0:30.000');
$_GET['route'] = $second;
check_text(render_histogram('pure', $data), 'the finish count is 7.');
check_text(render_histogram('coop', $data), 'the finish count is 1.');
check_text(render_histogram('save', $data), 'No finish times');
check_text(render_histogram('pure', null), 'has not published');
$GLOBALS['ZS_LANG'] = 'pl';
check_text(render_histogram('pure', $data), 'Od 2026-01-02 liczba ukończeń wynosi 7.');
echo "Finish histogram OK\n";
