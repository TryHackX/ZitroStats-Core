<?php
declare(strict_types=1);
// 7.15.0: the parts of the new views that need no database - the progress of a run against the best it beat (IDEA-04),
// the busiest squares of the heat (IDEA-21), the groups of the small countries (IDEA-16), the quartiles of the visits
// (IDEA-14) and My week (IDEA-25).
// Run: php tests/website/stats_7150.php
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/climb_history.php';
require __DIR__ . '/../../website/lib/thumb.php';
require __DIR__ . '/../../website/lib/antifake_query.php';
require __DIR__ . '/../../website/pages/account_antifake.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function has_column(string $table, string $column): bool { return true; }
if (!function_exists('site_icon')) {
    function site_icon(string $name): string { return ''; }
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

// IDEA-04: a checkpoint run against the best it beat; the parts in seconds, minus = faster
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

// IDEA-21: the busiest squares, kills and deaths together; ties higher up, then further left
$top = heat_top_cells([[1, 1, 2, 1], [5, 0, 1, 2], [0, 3, 9, 0], [2, 2, 0, 0], 'x']);
check(array_map(static fn(array $c): string => $c[0] . ',' . $c[1], $top) === ['0,3', '5,0', '1,1'], 'heat: the busiest squares first, empty ones left out');

// IDEA-16: a country of fewer than 10 accounts goes to "other", and "other" never stands for one small group alone
$row = static fn(string $cc, int $acc, int $vis): array => ['country' => $cc, 'accounts' => $acc, 'visits' => $vis, 'seconds' => 60 * $vis, 'proxy' => 0, 'hosting' => 0, 'mobile' => 0];
$g = af_country_groups([$row('PL', 40, 400), $row('DE', 12, 90), $row('CZ', 3, 20), $row('', 5, 30)]);
check(array_column($g, 'country') === ['PL', '*', ''], 'countries: one small country takes the next smallest with it');
check($g[1]['accounts'] === 15 && $g[1]['groups'] === 2, 'countries: the group sums its countries');
$g = af_country_groups([$row('PL', 40, 400), $row('DE', 12, 90), $row('CZ', 6, 20), $row('SK', 5, 10)]);
check(array_column($g, 'country') === ['PL', 'DE', '*'] && $g[2]['accounts'] === 11, 'countries: two small countries make a group of their own');

// IDEA-14: the nearest-rank quantiles
check(af_quantile([60, 120, 180, 240], .5) === 120 && af_quantile([60, 120, 180, 240], .75) === 180 && af_quantile([], .5) === 0, 'visits: the quartiles');

// IDEA-25: My week - the starts of the visits by day, the last 7 days or this week from Monday
$day = static fn(int $ago): string => date('Y-m-d', strtotime(date('Y-m-d') . ' 00:00:00') - 86400 * $ago);
$data = ['accounts' => [['visits' => [[$day(0) . ' 10:00:00', 600], [$day(0) . ' 12:00:00', 1200], [$day(2) . ' 20:00:00', 300], [$day(30) . ' 20:00:00', 60]],
    'from_archive' => true], ['visits' => [[$day(2) . ' 09:00:00', 900]]]]];
$html = afpub_own_week($data, 1);
check(substr_count($html, '<li') === 7, 'my week: seven days');
check(strpos($html, '<strong>2</strong>') !== false && strpos($html, 'From the website archive') !== false, 'my week: two starts on a day, the source said');
check(strpos($html, 'the week may be incomplete') === false, 'my week: a list older than the week is whole');
$html = afpub_own_week(['accounts' => [['visits' => [[$day(1) . ' 10:00:00', 600]]]]], 1);
check(strpos($html, 'the week may be incomplete') !== false, 'my week: a list newer than the week may miss days');
check(afpub_own_week(['accounts' => [['name' => 'x']]], 1) === '', 'my week: nothing without the visits');
$html = afpub_own_week($data, 2);
check(substr_count($html, '<li') === 7 && strpos($html, 'this week') !== false, 'my week: this week from Monday');
// around the change of the clocks (a day of 23 or 25 hours) the week still has its seven days
date_default_timezone_set('Europe/Warsaw');
foreach ([['2027-03-28', '22 23 24 25 26 27 28', '22 23 24 25 26 27 28'], ['2027-03-29', '23 24 25 26 27 28 29', '29 30 31 1 2 3 4'],
    ['2027-04-02', '27 28 29 30 31 1 2', '29 30 31 1 2 3 4'], ['2027-11-06', '31 1 2 3 4 5 6', '1 2 3 4 5 6 7']] as [$today, $last7, $monday]) {
    foreach ([1 => $last7, 2 => $monday] as $mode => $want) {
        preg_match_all('/<span class="wd">\S+ (\d+)</', afpub_own_week($data, $mode, (int) strtotime($today)), $m);
        check(implode(' ', $m[1]) === $want, "my week on $today, " . ($mode === 1 ? 'the last seven days' : 'from Monday') . ': ' . implode(' ', $m[1]));
    }
}
echo "7.15.0 views OK\n";
