<?php
// php tests/website/antifake_stats.php: the numbers of the AntiFake panel from the days and the visits of the archive -
// the accounts of a day on average over a week or a month, the returns of new accounts, the weeks of visits and their
// comparison - on the game's days, whatever the zone of the website is. SQLite in memory, made-up accounts.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

function is_admin(): bool
{
    return true;
}
function admin_name(): string
{
    return 'tester';
}
function cfg(string $k, $d = null)
{
    return $d;
}
function read_json_file(string $p): array
{
    return [];
}
function site_state_path(string $f): string
{
    return $f;
}
function site_icon(string $key): string
{
    return '';
}
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/lang.php';
require_once AFT_ROOT . '/website/lib/antifake.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';
define('AF_ADMIN_PAGES', ['afactivity']);
require_once AFT_ROOT . '/website/pages/antifake.php';

// the panel's connection: the two expressions of MariaDB SQLite does not know, said its way
$mariadb = static fn(PDO $db): PDO => new class($db) extends PDO {
    public function __construct(private PDO $to)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->to->prepare(strtr($query, ['DATEDIFF(x.day, f.day)' => 'CAST(julianday(x.day) - julianday(f.day) AS INTEGER)',
            'f.day + INTERVAL 30 DAY' => "date(f.day, '+30 day')"]), $options);
    }

    public function query(string $query, ?int $mode = null, mixed ...$args): PDOStatement|false
    {
        return $this->to->query($query);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->to->getAttribute($attribute);
    }
};
$day = static fn(string $from, int $n): string => gmdate('Y-m-d', (int) af_unix($from . ' 00:00:00') + $n * 86400);
$played = static function (AftEnv $e, int $id, string $d, bool $first = false): void {
    $e->dst->prepare('INSERT INTO afa_days (account_id, day, seconds, visits, is_first) VALUES (?, ?, 600, 1, ?)')->execute([$id, $d, (int) $first]);
    af_totals_mark($e->w, $d);
};

// ---------------- the accounts of a day on average ----------------
// from 2026-10-20 ten accounts play every day; thirty more come once in November. Now it is 2026-12-14, a Monday
$e = new AftEnv();
for ($d = '2026-10-20'; $d <= '2026-12-14'; $d = $day($d, 1)) {
    for ($id = 1; $id <= 10; $id++) $played($e, $id, $d);
}
for ($id = 11; $id <= 40; $id++) $played($e, $id, $day('2026-11-01', $id % 30));
af_totals_refresh($e->w);
af_db($mariadb($e->dst));
af_game_now($e->t);
$avg = static function (int $kind): array {
    $out = [];
    foreach (af_days_periods($kind, [], 1)['rows'] as $r) $out[substr((string) $r['first_day'], 0, 10)] = [(int) $r['accounts'], isset($r['avg']) ? round($r['avg'], 2) : null];
    return $out;
};
$months = $avg(3);
same([40, 11.0], $months['2026-11-01'], 'November: 40 accounts, 11 on a day (330 days of an account in 30 days, not 40 / 30)');
same([10, 10.0], $months['2026-12-01'], 'the month that runs: over the days so far');
same([10, 10.0], $months['2026-10-01'], 'the first month: over the days since the archive has any');
$weeks = $avg(2);
same([10.0, 10.0], [$weeks['2026-12-14'][1], $weeks['2026-10-19'][1]], 'the week that began today, and the first one, begun on its Tuesday');
same(7, count(array_filter(array_keys($weeks), static fn(string $w): bool => $w < '2026-12-01' && gmdate('N', (int) af_unix($w . ' 00:00:00')) === '1')), 'weeks begin on Monday');
same(null, $avg(1)['2026-12-13'][1], 'a day has no average of its own');

// ---------------- the weeks of visits ----------------
$e = new AftEnv();
$n = 0;
$visits = static function (string $d, int $count, int $seconds) use ($e, &$n): void {
    for ($i = 0; $i < $count; $i++) {
        $e->dst->prepare("INSERT INTO afa_visits (account_id, started, address, seconds, first_seen) VALUES (?, ?, '192.0.2.1', ?, ?)")
            ->execute([++$n, $d . ' 23:30:00', $seconds, $d . ' 23:30:00']);
    }
};
$visits('2026-11-22', 4, 600);      // the Sunday of the week from 2026-11-16
$visits('2026-11-23', 6, 900);      // the Monday after it; the week from 2026-11-30 has none
$visits('2026-12-08', 5, 900);
$visits('2026-12-14', 1, 300);      // the week that runs: Monday
af_db($mariadb($e->dst));
$rows = array_column(af_visit_weeks(), null, 'week');
same(['2026-12-14', '2026-12-07', '2026-11-23', '2026-11-16'], array_keys($rows), 'the weeks with visits, the newest first');
same([4, 6, 5, 1], [$rows['2026-11-16']['visits'], $rows['2026-11-23']['visits'], $rows['2026-12-07']['visits'], $rows['2026-12-14']['visits']], 'a visit counts on the day it began');
same([1200.0, 1800.0], [(float) $rows['2026-11-23']['by_count'], (float) $rows['2026-11-23']['by_length']], 'two visits more, each five minutes longer: together the 3000 s between the weeks');
same([null, null], [$rows['2026-12-07']['by_count'], $rows['2026-12-07']['by_length']], 'no comparison across a week without visits');
same([true, null, null], [$rows['2026-12-14']['running'], $rows['2026-12-14']['by_count'], $rows['2026-12-14']['by_length']], 'nor for the week that runs: on its Monday it would only look like a fall');
foreach (['en', 'pl'] as $l) {
    $GLOBALS['ZS_LANG'] = $l;
    $html = af_visit_length_card([]);
    check((bool) preg_match('~>2026-12-14 <span class="dim" title="' . preg_quote(h(t('af_running')), '~') . '">\*</span>~', $html) && substr_count($html, '>*</span>') === 1
        && str_contains($html, '<p class="dim small">* ' . h(t('af_running'))), "$l: the week that runs has its mark, and the mark its meaning");
    check(!in_array(t('af_card_weeks'), ['Accounts a week', 'Konta tygodniowo'], true), "$l: the card of the Overview says that it counts new accounts");
}

// ---------------- the returns of new accounts, and the zone of the website ----------------
$e = new AftEnv();
for ($id = 1; $id <= 5; $id++) {
    $played($e, $id, '2026-12-06', true);                    // a Sunday
    if ($id <= 2) $played($e, $id, '2026-12-07');            // two of them came back the next day
}
af_db($mariadb($e->dst));
af_game_now((int) af_unix('2026-12-08 00:30:00'));           // the game's day is over; in New York it is still the 7th
$zone = date_default_timezone_get();
foreach (['UTC', 'America/New_York', 'Pacific/Auckland'] as $z) {
    date_default_timezone_set($z);
    $c = af_cohorts('');
    same([['2026-11-30', 5, 0.4, null]], array_map(static fn(array $r): array => [$r['week'], $r['n'], $r['share'][1], $r['share'][7]], $c), "$z: the week of the first day, the share of the next day once that day is over");
}
af_game_now((int) af_unix('2026-12-07 23:30:00'));
same(null, af_cohorts('')[0]['share'][1], 'an hour earlier the next day is not over yet');
date_default_timezone_set($zone);

// ---------------- the removed accounts that wait in the archive ----------------
$nos = implode(', ', array_map(static fn(int $no): string => '#' . $no, range(0, 19)));
same([t('af_archive_gone', '#4, #6'), t('af_archive_gone', $nos), t('af_archive_gone', t('af_archive_gone_more', $nos))],
    [af_gone_text([5, 7]), af_gone_text(range(1, 20)), af_gone_text(range(1, 21))], 'twenty numbers of the game at most, then "and more"');

echo "antifake stats: the accounts of a day on average, the weeks of visits and the returns of new accounts are counted on the game's days\n";
