<?php
declare(strict_types=1);
// What the pages of AntiFake make of the numbers they read: the groups of the small countries, the quartiles of the visits
// (lib/antifake_query.php) and the week of "My AntiFake data" (pages/account_antifake.php afpub_own_week).
// Run: php tests/website/antifake_my_week.php
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/antifake_query.php';
require __DIR__ . '/../../website/pages/account_antifake.php';

function cfg(string $key, $fallback = null) { return $fallback; }
if (!function_exists('site_icon')) {
    function site_icon(string $name): string { return ''; }
}

// a country of fewer than 10 accounts goes to "other", and "other" never stands for one small group alone
$row = static fn(string $cc, int $acc, int $vis): array => ['country' => $cc, 'accounts' => $acc, 'visits' => $vis, 'seconds' => 60 * $vis, 'proxy' => 0, 'hosting' => 0, 'mobile' => 0];
$g = af_country_groups([$row('PL', 40, 400), $row('DE', 12, 90), $row('CZ', 3, 20), $row('', 5, 30)]);
check(array_column($g, 'country') === ['PL', '*', ''], 'countries: one small country takes the next smallest with it');
check($g[1]['accounts'] === 15 && $g[1]['groups'] === 2, 'countries: the group sums its countries');
$g = af_country_groups([$row('PL', 40, 400), $row('DE', 12, 90), $row('CZ', 6, 20), $row('SK', 5, 10)]);
check(array_column($g, 'country') === ['PL', 'DE', '*'] && $g[2]['accounts'] === 11, 'countries: two small countries make a group of their own');

// the nearest-rank quantiles
check(af_quantile([60, 120, 180, 240], .5) === 120 && af_quantile([60, 120, 180, 240], .75) === 180 && af_quantile([], .5) === 0, 'visits: the quartiles');

// My week - the starts of the visits by day, the last 7 days or this week from Monday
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
echo "My week OK\n";
