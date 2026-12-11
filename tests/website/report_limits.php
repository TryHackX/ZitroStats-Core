<?php
// php tests/website/report_limits.php: 7.7.0 (audit WWW-15). The limit of the reports of runs and of maps (three in
// five minutes from one account or network) counts both kinds the same way in both forms (lib/map_reports.php
// report_senders_recent, used by submit_map_report and lib/run_community.php submit_run_report): the order of the
// kinds changes nothing. No database: val() counts the reports kept here.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/map_reports.php';

$GLOBALS['reports'] = ['zs_web_map_reports' => [], 'zs_web_run_reports' => []];
$GLOBALS['tables'] = ['zs_web_map_reports', 'zs_web_run_reports'];
function has_table(string $t): bool { return in_array($t, $GLOBALS['tables'], true); }
function val(string $sql, array $args = [])
{
    if (!preg_match('/FROM (zs_web_(?:map|run)_reports) WHERE created>=UTC_TIMESTAMP\(\)-INTERVAL 5 MINUTE AND \(actor=UNHEX\(\?\) OR network=UNHEX\(\?\)\)/', $sql, $m)) {
        throw new RuntimeException('unexpected query: ' . $sql);
    }
    $n = 0;
    foreach ($GLOBALS['reports'][$m[1]] as [$actor, $network, $age]) {
        if ($age <= 300 && ($actor === $args[0] || $network === $args[1])) $n++;
    }
    return $n;
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function sent(string $kind, string $actor, string $network, int $age = 10): void
{
    $GLOBALS['reports'][$kind === 'map' ? 'zs_web_map_reports' : 'zs_web_run_reports'][] = [$actor, $network, $age];
}

// two maps then a run, or a run then two maps: the same count for both forms
sent('map', 'acc', 'net');
sent('map', 'acc', 'net');
sent('run', 'acc', 'net');
$mapsFirst = report_senders_recent('acc', 'net');
$GLOBALS['reports'] = ['zs_web_map_reports' => [], 'zs_web_run_reports' => []];
sent('run', 'acc', 'net');
sent('map', 'acc', 'net');
sent('map', 'acc', 'net');
check($mapsFirst === 3 && report_senders_recent('acc', 'net') === 3, 'runs and maps count together, in any order');
// the network counts for another account on it; an old report and another sender do not count
sent('run', 'other', 'net');
sent('map', 'acc', 'net', 400);
sent('map', 'far', 'away');
check(report_senders_recent('new', 'net') === 4, 'the network of a sender counts its reports of both kinds');
check(report_senders_recent('far', 'away') === 1, 'another sender has its own count');
// an installation without the table of the runs counts the maps
$GLOBALS['tables'] = ['zs_web_map_reports'];
check(report_senders_recent('acc', 'net') === 2, 'without the table of the runs: the maps');
echo "Report limits OK\n";
