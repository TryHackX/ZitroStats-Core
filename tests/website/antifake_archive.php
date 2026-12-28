<?php
// TEST-19, the archive of visits and days (PLAN.md 3.9, WWW-45, WWW-46, WWW-49) on SQLite with a made-up source:
// writes, keys, trimmed or removed, identity and restores, days, gaps, sums, retention, the guard and its consent,
// and the feed from older copies. The patterns of time and days (afx_links) are E3 (antifake_links.php).
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/antifake_query.php';

function is_admin(): bool
{
    return true;
}

$v = static fn(string $at, int $s = 600, string $ip = '192.0.2.10', array $x = []): array => aft_visit($at, $s, $ip, 'A1B2C3D4E5F60718', $x);
// an account registered on 2026-11-01 unless a test says otherwise (aft_player would take the first visit given, and a
// registration that moves later is a number given anew)
$acc = static fn(array $visits, array $x = []): array => aft_player('Player', '', 'A1B2C3D4E5F60718', '192.0.2.10', $visits, $x + ['registered' => aft_td('2026-11-01 10:00:00')]);
$row = static fn(AftEnv $e, int $id, string $start, string $ip = '192.0.2.10'): ?array => afw_row($e->dst,
    'SELECT * FROM afa_visits WHERE account_id = ? AND started = ? AND address = ?', [$id, $start, $ip]);
$days = static function (AftEnv $e, int $id): array {
    $out = [];
    foreach ($e->rows('SELECT day, seconds, visits, servers, is_first, adjusted FROM afa_days WHERE account_id = ? ORDER BY day', [$id]) as $r) {
        $out[(string) $r['day']] = [(int) $r['seconds'], (int) $r['visits'], (int) $r['servers'], (int) $r['is_first'], (int) $r['adjusted']];
    }
    return $out;
};
// the removed accounts the panel says are waiting in the archive
$gone = static function (AftEnv $e): array {
    af_db($e->dst);
    return af_archive_status()['gone'];
};
// many visits, one an hour from $from, 60 seconds each
$many = static function (string $from, int $n, string $ip = '192.0.2.10') use ($v): array {
    $out = [];
    for ($i = 0; $i < $n; $i++) $out[] = $v(gmdate('Y-m-d H:i:s', (int) af_unix($from) + $i * 3600), 60, $ip);
    return $out;
};

// ---------------- writing ----------------
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 11:59:00', 60, '192.0.2.10', ['servers' => 1])]));
$e->pass();
$r = $row($e, 1, '2026-12-14 11:59:00');
same(['60', '1', '2026-12-14 12:00:00', '1'], [(string) $r['seconds'], (string) $r['live'], (string) $r['last_seen'], (string) $r['servers']], 'a new visit: a live row, running');
same(0, $e->archive(1), 'the same record again writes nothing');
$e->at('2026-12-14 12:01:00');
$e->record(1, $acc([$v('2026-12-14 11:59:00', 120, '192.0.2.10', ['servers' => 0])]));
$e->pass();
$r = $row($e, 1, '2026-12-14 11:59:00');
same(['120', '2026-12-14 12:01:00', '1'], [(string) $r['seconds'], (string) $r['last_seen'], (string) $r['servers']], 'extended: more seconds, last_seen, the mask kept');
$e->at('2026-12-14 12:02:00');
$e->record(1, $acc([$v('2026-12-14 11:59:00', 100, '192.0.2.10', ['servers' => 2])], ['time_played' => 120]));
$e->pass();
$r = $row($e, 1, '2026-12-14 11:59:00');
same(['120', '2026-12-14 12:01:00', '3'], [(string) $r['seconds'], (string) $r['last_seen'], (string) $r['servers']], 'fewer seconds change nothing; the masks add up (1, 0, 2 -> 3)');
same(['2026-12-14' => [120, 1, 3, 1, 0]], $days($e, 1), 'the day: 120 s, one visit, servers 3, the first day');
$e->at('2026-12-14 12:10:00');
$visits = $many('2026-12-01 00:00:00', 250);
$e->record(2, $acc($visits, ['registered' => aft_td('2026-12-01 00:00:00')]));
$e->pass();
same('250', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 2 AND live = 1'), 'a record of 250 visits: all of them archived');
same('200', (string) $e->val('SELECT COUNT(*) FROM afx_visits WHERE account_id = 2'), 'the mirror keeps the newest 200');
$bad = $acc([$v('2026-12-14 09:00:00', 60), ['started' => 0.0, 'seconds' => 60, 'ip' => '192.0.2.10'], $v('2026-12-14 13:00:00', 60)]);
$e->record(3, $bad);
$e->pass();
same([0, 1, 1, '2'], [(int) $e->val('SELECT state FROM afx_accounts WHERE id = 3'), (int) $e->val('SELECT bad_visits FROM afa_accounts WHERE account_id = 3'),
    (int) $e->val('SELECT future_visits FROM afa_accounts WHERE account_id = 3'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 3')],
    'an unreadable start is skipped and counted, the record stays good; a start in the future is archived and counted');

// ---------------- the key ----------------
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 10:00:00', 100, '192.0.2.10'), $v('2026-12-14 10:00:00', 50, '192.0.2.11'),
    $v('2026-12-14 11:00:00', 100, '192.0.2.10', ['flags' => 1, 'servers' => 1]), $v('2026-12-14 11:00:00', 200, '192.0.2.10', ['flags' => 2, 'servers' => 2])]));
$e->pass();
same('3', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 1'), 'one second, two addresses: two rows; one key twice: one row');
$r = $row($e, 1, '2026-12-14 11:00:00');
same(['300', '3', '3'], [(string) $r['seconds'], (string) $r['flags'], (string) $r['servers']], 'the entries of one key: seconds added, flags and servers OR-ed');

// ---------------- trimmed or removed ----------------
$e = new AftEnv();
$five = [$v('2026-12-10 10:00:00'), $v('2026-12-11 10:00:00'), $v('2026-12-12 10:00:00'), $v('2026-12-13 10:00:00'), $v('2026-12-14 10:00:00')];
$e->record(1, $acc($five));
$e->pass();
$daysBefore = $days($e, 1);
$e->t += 60;
$e->record(1, $acc(array_slice($five, 2), ['time_played' => 3000]));
$e->pass();
same(['0', '0', '1', '1', '1'], array_map('strval', array_column($e->rows('SELECT live FROM afa_visits WHERE account_id = 1 ORDER BY started'), 'live')), 'trimmed (count or age): rows stay with live = 0');
same($daysBefore, $days($e, 1), 'trimming changes no day');
same(0, $e->astate('holes'), 'trimming is no hole');
$e->t += 60;
$e->record(1, $acc([], ['time_played' => 3000, 'names' => [['text' => 'Player']], 'ips' => [['text' => '192.0.2.10']]]));
$e->pass();
same('5', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 1 AND live = 0'), 'an empty list of a non-empty account: every row stays, live = 0');
// VisitKeepCount 200 -> 50: the 150 oldest go from the list and stay here
$e = new AftEnv();
$visits = $many('2026-12-01 00:00:00', 200);
$e->record(1, $acc($visits, ['registered' => aft_td('2026-12-01 00:00:00')]));
$e->pass();
$e->t += 60;
$e->record(1, $acc(array_slice($visits, 150), ['registered' => aft_td('2026-12-01 00:00:00'), 'time_played' => 12000]));
$e->pass();
same(['150', '50'], [(string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE live = 0'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE live = 1')],
    'VisitKeepCount 200 -> 50: 150 rows with live = 0, 50 live');
// a visit gone from the middle: kept with live = 0, a hole, no day changed; three accounts in a day stop the archive
$e = new AftEnv();
for ($id = 1; $id <= 3; $id++) $e->record($id, $acc($five));
$e->pass();
$daysBefore = $days($e, 1);
$holed = [$five[0], $five[1], $five[3], $five[4]];
$e->t += 60;
$e->record(1, $acc($holed, ['time_played' => 3000]));
$e->pass();
same('0', (string) $row($e, 1, '2026-12-12 10:00:00')['live'], 'a visit gone from the middle stays with live = 0');
same([1, 0], [$e->astate('holes'), $e->astate('pause_holes')], 'one hole, no pause yet');
same($daysBefore, $days($e, 1), 'a hole changes no day');
$e->t += 3600;
$e->record(2, $acc($holed, ['time_played' => 3000]));
$e->record(3, $acc($holed, ['time_played' => 3000]));
$e->pass();
same(1, $e->astate('pause_holes'), 'three accounts with holes within 24 hours: pause_holes');
check(str_contains((string) $e->val("SELECT detail FROM afx_audit WHERE action = 'archive_pause'"), 'pause_holes'), 'the pause is in the journal');
// an empty account: its visits, days, gaps and state go, the sums follow, the journal says it; without rows no entry
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 10:00:00')]));
$e->record(2, $acc([$v('2026-12-14 10:30:00', 300, '192.0.2.20')]));
$e->record(3, aft_player('Never', '', 'EEEE000000000003', '192.0.2.30', []));
$e->pass();
same('2', (string) $e->val('SELECT accounts FROM afa_totals WHERE kind = 1 AND first_day = ?', ['2026-12-14']), 'the day had two accounts');
$e->t += 120;
$e->put(1, aft_record([]));
$e->put(3, aft_record([]));
$e->pass();
foreach (['afa_visits', 'afa_days', 'afa_gaps', 'afa_accounts'] as $t) same('0', (string) $e->val("SELECT COUNT(*) FROM $t WHERE account_id = 1"), "an empty account leaves nothing in $t");
same('1', (string) $e->val('SELECT accounts FROM afa_totals WHERE kind = 1 AND first_day = ?', ['2026-12-14']), 'the sums are counted again without it');
same(['1'], array_column($e->rows("SELECT account_id FROM afx_audit WHERE action = 'archive_remove'"), 'account_id'),
    'archive_remove for the account with rows only (an empty account without visits leaves no entry)');
same(1, $e->astate('removed'), 'the counter of removed accounts');
// a demo recorder: nothing archived, rows from before the recognition go
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 06:00:00', 60, '0.0.0.0')], ['hwid' => '', 'hwids' => [], 'ip' => '0.0.0.0', 'ips' => [['text' => '0.0.0.0']], 'time_played' => 5]));
$e->pass();
same('1', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 1'), 'with time played it is an account like any');
$e->t += 120;
$rec = aft_player('DEMO', '', '', '0.0.0.0', [aft_visit('2026-12-14 06:00:00', 60, '0.0.0.0', ''), aft_visit('2026-12-14 12:01:00', 60, '0.0.0.0', '')], ['time_played' => 0]);
$e->record(1, $rec);
$e->pass();
same([4, '0', '0'], [(int) $e->val('SELECT state FROM afx_accounts WHERE id = 1'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 1'),
    (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id = 1')], 'a demo recorder: its rows from before go, nothing new');
// an unreadable record and an unknown format change nothing
$e = new AftEnv();
$e->record(1, $acc($five));
$e->pass();
$before = aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_accounts', 'afa_gaps', 'afa_totals']);
$e->t += 60;
$e->put(1, substr(aft_record($acc($five)), 0, 400));
$e->pass();
same($before, aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_accounts', 'afa_gaps', 'afa_totals']), 'an unreadable record leaves the archive as it is');
$e->meta(['format' => 7]);
$e->t += 60;
$e->record(1, $acc([]));
same('format_unknown', $e->pass()['status'], 'an unknown format stops the reading');
same($before, aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_accounts', 'afa_gaps', 'afa_totals']), 'and the archive is as it was');
// an account the source no longer has: removed by the daily reconcile, through the guard
$e = new AftEnv();
$e->record(1, $acc($five));
$e->record(2, $acc([$v('2026-12-14 10:30:00', 300, '192.0.2.20')]));
$e->pass();
$e->src->exec('DELETE FROM af_db_profiles WHERE id = 2');
af_index_daily($e->w);
same(['0', '0'], [(string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 2'), (string) $e->val('SELECT COUNT(*) FROM afx_accounts WHERE id = 2')],
    'an account missing in the source leaves the archive and the index');
check(str_contains((string) $e->val("SELECT detail FROM afx_audit WHERE action = 'archive_remove' AND account_id = 2"), 'not in the source'), 'with its reason');

// ---------------- identity and restores ----------------
$dstTables = static fn(AftEnv $e): array => array_column($e->rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%'"), 'name');
// (1) the whole database restored, archive with it: nothing waits, the archive is back with the source
$e = new AftEnv();
$e->record(1, $acc([$five[0], $five[1]]));
$e->pass();
$copySrc = aft_dump($e->src, AFT_SOURCE);
$copyDst = aft_dump($e->dst, $dstTables($e));
$e->t += 600;
$e->record(1, $acc([$five[0], $five[1], $five[2]]));
$e->record(2, $acc([$five[3]]));
$e->pass();
aft_restore($e->src, $copySrc);
aft_restore($e->dst, $copyDst);
$e->t += 600;
$e->pass();
foreach (AF_ARCHIVE_PAUSES as $k) same(0, $e->astate($k), "a full restore: $k stays 0");
same('2', (string) $e->val('SELECT COUNT(*) FROM afa_visits'), 'the archive is the one of the copy');
// (2) only af_db_* restored, the archive kept: pause_source, the index built anew
$e = new AftEnv();
$e->record(1, $acc([$five[0], $five[1]]));
$e->pass();
$copySrc = aft_dump($e->src, AFT_SOURCE);
$e->t += 600;
$e->record(1, $acc([$five[0], $five[1], $five[2]]));
$e->record(2, $acc([$five[3]]));
$e->pass();
aft_restore($e->src, $copySrc);
$e->t += 600;
$e->pass();
same(1, $e->astate('pause_source'), 'af_db_* restored under a kept archive: pause_source');
check($e->xstate('source_rewound') > 0, 'and the index starts anew');
same('4', (string) $e->val('SELECT COUNT(*) FROM afa_visits'), 'nothing is removed while the archive waits');
// the order after the consent: the account the copy lacks goes, the visit newer than the copy loses live, the marks
// are remembered, the archive writes again
$plan = af_archive_accept_preview($e->w);
same(['pause_source'], array_keys($plan['reasons']), 'the preview names the reason');
same([2 => 'not in the source'], $plan['pending'], 'and the account the copy lacks');
check(af_archive_consent_store($e->w, 'accept', $plan['token']), 'the consent is stored');
$e->t += 10;
$e->pass();
same([0, '0', '0'], [$e->astate('pause_source'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 2'),
    (string) $row($e, 1, '2026-12-12 10:00:00')['live']], 'after the consent: no pause, the missing account gone, the newer visit kept with live = 0');
same($e->metaValue('seq'), $e->astate('src_seq'), 'the marks of the source are the new ones');
same(0, $e->astate('holes'), 'the consent counts no hole');
$e->t += 60;
$e->record(1, $acc([$five[0], $five[1], $v('2026-12-14 12:00:00', 60)]));
$e->pass();
check($row($e, 1, '2026-12-14 12:00:00') !== null, 'the archive writes again');
check(str_contains((string) $e->val("SELECT detail FROM afx_audit WHERE action = 'archive_accept'"), 'pause_source'), 'archive_accept in the journal');
// (3) a number given anew: held, nothing written, removed or shown; the old rows go only with the consent
$e = new AftEnv();
$e->record(5, $acc([$v('2026-12-01 10:00:00')], ['registered' => aft_td('2026-12-01 09:00:00')]));
$e->pass();
$e->t += 60;
$e->record(5, aft_player('Newcomer', '', 'ABAB000000000005', '198.51.100.5', [aft_visit('2026-12-10 10:00:00', 300, '198.51.100.5', 'ABAB000000000005')]));
$e->pass();
same([1, '1'], [(int) $e->val('SELECT hold FROM afa_accounts WHERE account_id = 5'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 5')],
    'a number given anew: held, its old row kept, the newcomer\'s visit not written');
$e->t += 60;
$e->put(5, aft_record([]));
$e->pass();
same('1', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 5'), 'a held number is not removed even when its account empties');
$e->w->astate = [];
af_archive_stats($e->w);
afw_exec($e->w, 'INSERT INTO afa_accounts (account_id, checked_at) VALUES (6, ?)', ['2026-12-14 12:00:00']);
same([5], $gone($e), 'the panel names it, without any pause, and no account that the worker takes out by itself');
$e->dst->exec('DELETE FROM afa_accounts WHERE account_id = 6');
$e->t += 60;
$e->record(5, aft_player('Newcomer', '', 'ABAB000000000005', '198.51.100.5', [aft_visit('2026-12-10 10:00:00', 300, '198.51.100.5', 'ABAB000000000005')]));
$e->pass();
$e->w->astate = [];
af_archive_stats($e->w);
same([1, []], [$e->astate('held'), $gone($e)], 'the counter of held accounts; one that plays was not removed');
$plan = af_archive_accept_preview($e->w);
same('2026-12-01 10:00:00', (string) $plan['held'][5]['first_visit'], 'the preview shows the held account with its oldest archived visit');
af_archive_consent_store($e->w, 'accept', $plan['token']);
$e->t += 10;
$e->pass();
same([null, '0'], [$e->val('SELECT hold FROM afa_accounts WHERE account_id = 5'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 5 AND started < ?', ['2026-12-05 00:00:00'])],
    'after the consent the old rows of the number are gone');
$e->t += 60;
$e->record(5, aft_player('Newcomer', '', 'ABAB000000000005', '198.51.100.5', [aft_visit('2026-12-10 10:00:00', 360, '198.51.100.5', 'ABAB000000000005')]));
$e->pass();
same('1', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 5'), 'and the new owner is archived');
// (4) a database founded anew with a larger seq: the join mark changed
$e = new AftEnv();
$e->record(1, $acc([$five[0]]));
$e->pass();
$e->meta(['seq' => 500, 'joined_1' => 2000]);
$e->record(1, $acc([$five[0]]));
$e->pass();
same(1, $e->astate('pause_source'), 'joined_* changed (a database founded anew): pause_source');
check(str_contains((string) $e->val("SELECT note FROM afa_state WHERE name = 'pause_source'"), 'joined the database anew'), 'with the reason');

// ---------------- days ----------------
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-13 23:50:00', 1200)]));
$e->pass();
same(['2026-12-13' => [600, 1, 0, 1, 0], '2026-12-14' => [600, 0, 0, 0, 0]], $days($e, 1), 'a visit over midnight: 10 and 10 minutes, the visit on its first day');
// a visit over three days, seen as it grows
$e = new AftEnv([], '2026-12-10 23:30:00');
$e->record(1, $acc([$v('2026-12-10 23:00:00', 1800)]));
$e->pass();
$e->at('2026-12-11 12:00:00');
$e->record(1, $acc([$v('2026-12-10 23:00:00', 46800)]));
$e->pass();
$e->at('2026-12-12 01:00:00');
$e->record(1, $acc([$v('2026-12-10 23:00:00', 93600)]));
$e->pass();
same(['2026-12-10' => [3600, 1, 0, 1, 0], '2026-12-11' => [86400, 0, 0, 0, 0], '2026-12-12' => [3600, 0, 0, 0, 0]], $days($e, 1), 'a visit over three days, seen as it ran');
// VisitCooldownMinutes = 1440: AntiFake extends one visit for days; the growth goes to the day it was seen
$e = new AftEnv([], '2026-12-10 20:01:00');
$e->record(1, $acc([$v('2026-12-10 20:00:00', 60)]));
$e->pass();
$e->at('2026-12-11 20:30:00');
$e->record(1, $acc([$v('2026-12-10 20:00:00', 1860)]));
$e->pass();
$e->at('2026-12-12 21:00:00');
$e->record(1, $acc([$v('2026-12-10 20:00:00', 2460)]));
$e->pass();
same(['2026-12-10' => [60, 1, 0, 1, 0], '2026-12-11' => [1800, 0, 0, 0, 1], '2026-12-12' => [600, 0, 0, 0, 1]], $days($e, 1),
    'a stretched visit: the growth on the days it was seen, adjusted');
same(2, $e->astate('stretched'), 'the counter of stretched visits');
// a visit known only finished, longer than 31 days: 31 days of it
$e = new AftEnv([], '2026-12-14 12:00:00');
$e->record(1, $acc([$v('2026-09-01 00:00:00', 40 * 86400)], ['registered' => aft_td('2026-09-01 00:00:00')]));
$e->pass();
same(31 * 86400, (int) $e->val('SELECT SUM(seconds) FROM afa_days WHERE account_id = 1'), 'a visit known finished fills at most 31 days');
// the days of a change of time and PHP's own zone do not matter: the game clock is a wall clock
$run = static function (string $zone) use ($acc, $v, $days): array {
    date_default_timezone_set($zone);
    $e = new AftEnv([], '2027-11-02 12:00:00');
    $e->record(1, $acc([$v('2027-03-28 01:30:00', 7200), $v('2027-03-28 23:30:00', 3600), $v('2027-10-31 01:30:00', 7200), $v('2027-10-30 23:30:00', 3600)]));
    $e->pass();
    return $days($e, 1);
};
$utc = $run('UTC');
same($utc, $run('Europe/Warsaw'), 'the days are the same whatever the zone of PHP');
same([7200 + 1800, 1800, 1800 + 7200], [$utc['2027-03-28'][0], $utc['2027-03-29'][0], $utc['2027-10-31'][0]], 'every day has 24 hours, the days of a change of time too');
date_default_timezone_set('UTC');
// "today": the database's clock and the offset measured from a fresh row of the game
$e = new AftEnv([], '2026-12-15 01:00:00');
$e->dbT = $e->t - 3 * 3600;
$e->record(1, $acc([$v('2026-12-15 00:50:00', 600)]));
$e->pass();
$e->t += 5;
$e->dbT += 5;
$e->record(1, $acc([$v('2026-12-15 00:50:00', 605)]));
$e->pass();
same(3 * 3600, $e->astate('clock_offset'), 'clock_offset: the game clock minus the database\'s');
$e->w->gameNow = null;
same('2026-12-15', af_archive_today($e->w), '"today" is the game\'s day, not the database\'s');
// is_first: the first day of an account with its whole history; never with a gap of kind 1; an earlier day moves it
$e = new AftEnv([], '2026-12-08 12:00:00');
$e->record(1, aft_player('Late', '', 'CCCC000000000001', '192.0.2.70', [], ['registered' => aft_td('2026-12-01 10:00:00'), 'time_played' => 0]));
$e->pass();
$e->record(1, aft_player('Late', '', 'CCCC000000000001', '192.0.2.70', [aft_visit('2026-12-08 11:00:00', 3600, '192.0.2.70', 'CCCC000000000001')],
    ['registered' => aft_td('2026-12-01 10:00:00')]));
$e->pass();
same(1, $days($e, 1)['2026-12-08'][3], 'an account without a visit at its registration is new on the day of its first visit');
same(0, $e->astate('cut_accounts'), 'and has no gap');

// ---------------- gaps ----------------
$cfg = ['backfill_old_limit' => 50, 'backfill_limit_at' => '2026-12-14 18:22'];
$e = new AftEnv($cfg, '2026-12-20 12:00:00');
$e->record(1, $acc($many('2026-12-11 00:00:00', 50), ['registered' => aft_td('2026-06-01 10:00:00')]));
$e->record(2, $acc($many('2026-12-01 00:00:00', 200), ['registered' => aft_td('2025-01-01 10:00:00')]));
$e->record(3, $acc($many('2026-12-15 00:00:00', 30), ['registered' => aft_td('2026-11-01 10:00:00'), 'time_played' => 30 * 60 + 3600]));
$e->record(4, aft_player('Quiet', '', 'DDDD000000000004', '192.0.2.80', [], ['registered' => aft_td('2026-12-01 10:00:00'), 'time_played' => 0]));
$e->record(5, $acc([$v('2026-12-19 10:00:00', 600)], ['registered' => aft_td('2024-01-01 10:00:00'), 'time_played' => 500000]));
$e->pass(['daily' => true]);
$gaps = [];
foreach ($e->rows('SELECT account_id, kind, from_day, to_day, seconds FROM afa_gaps ORDER BY account_id') as $g) $gaps[(int) $g['account_id']] = [(int) $g['kind'], (string) $g['from_day'], (string) $g['to_day'], (int) $g['seconds']];
same([1, '2026-06-01', '2026-12-10'], array_slice($gaps[1], 0, 3), 'kind 1: 50 visits before the change of the limit');
same([1, '2025-01-01', '2026-11-30'], array_slice($gaps[2], 0, 3), 'kind 1: a full list of 200');
same([1, '2026-11-01', '2026-12-14', 3600], $gaps[3], 'kind 1: a young account with more time than visits');
check(!isset($gaps[4]) && !isset($gaps[5]), 'no gap: an account without a visit at its registration, an account back after a long break');
same([3, 20261215], [$e->astate('cut_accounts'), $e->astate('full_from')], 'cut_accounts, and full_from the day after the latest end of such a gap');
check(($days($e, 1)['2026-12-11'][3] ?? 1) === 0 && array_sum(array_column($days($e, 2), 3)) === 0, 'an account with a gap of kind 1 never has a first day');
same(0, $days($e, 5)['2026-12-19'][3], 'an account of 2024 back after a break is not new: its counters hold more than its visits');
// kind 2: the counters grew more than the archive
$e->at('2026-12-20 13:00:00');
$e->record(5, $acc([$v('2026-12-19 10:00:00', 600), $v('2026-12-20 12:50:00', 600)], ['registered' => aft_td('2024-01-01 10:00:00'), 'time_played' => 500000 + 7200]));
$e->pass();
same([2, '2026-12-20', '2026-12-20', 6600], [(int) $e->val('SELECT kind FROM afa_gaps WHERE account_id = 5'), (string) $e->val('SELECT from_day FROM afa_gaps WHERE account_id = 5'),
    (string) $e->val('SELECT to_day FROM afa_gaps WHERE account_id = 5'), (int) $e->val('SELECT seconds FROM afa_gaps WHERE account_id = 5')], 'kind 2: 6600 s made and cut while the worker did not see them');

// an archive of the version before, brought to this one by the next pass: the first days anew, the limit of the clean-up
// remembered
$e = new AftEnv([], '2026-12-20 12:00:00');
$e->record(1, $acc([$v('2026-12-19 10:00:00', 600)], ['registered' => aft_td('2024-01-01 10:00:00'), 'time_played' => 500000]));
$e->record(2, $acc([$v('2026-12-19 11:00:00', 600, '192.0.2.21')], ['registered' => aft_td('2024-01-01 10:00:00'), 'time_played' => 600]));
$e->record(3, $acc([$v('2026-12-19 12:00:00', 600, '192.0.2.22')], ['registered' => aft_td('2026-12-19 12:00:00'), 'time_played' => 600]));
$e->pass(['totals' => true]);
$e->dst->exec("UPDATE afa_days SET is_first = 1");
$e->dst->exec("UPDATE afa_totals SET new_accounts = 3");
$e->dst->exec("UPDATE afa_state SET value = 1 WHERE name = 'schema'");
$e->dst->exec("DELETE FROM afa_state WHERE name IN ('clean_upto', 'visits_gone_upto')");
$e->dst->exec("INSERT INTO afa_state (name, value) VALUES ('clean_upto', " . af_unix('2025-12-20 00:00:00') . ')');
$e->t += 60;
$e->pass(['totals' => true]);
same([0, 1, 1], [$days($e, 1)['2026-12-19'][3], $days($e, 2)['2026-12-19'][3], $days($e, 3)['2026-12-19'][3]],
    'the first days again: not of the account with 138 hours before the archive, still of the one that never played before and of the new one');
same('2', (string) $e->val("SELECT new_accounts FROM afa_totals WHERE kind = 1 AND first_day = '2026-12-19'"), 'and the sums follow');
same([AFA_SCHEMA, af_unix('2025-12-20 00:00:00')], [$e->astate('schema'), $e->astate('visits_gone_upto')], 'once, with the limit of the clean-up so far');

// ---------------- sums of periods ----------------
$e = new AftEnv([], '2026-12-15 12:00:00');
$e->record(1, $acc([$v('2026-12-07 10:00:00', 600), $v('2026-12-09 10:00:00', 600), $v('2026-12-13 10:00:00', 600)], ['registered' => aft_td('2026-12-07 10:00:00')]));
$e->record(2, $acc([$v('2026-12-14 10:00:00', 600, '192.0.2.21')], ['registered' => aft_td('2026-12-14 10:00:00')]));
$e->pass(['totals' => true]);
$tot = [];
foreach ($e->rows('SELECT kind, first_day, accounts, new_accounts, visits, seconds, stale FROM afa_totals ORDER BY kind, first_day') as $t) $tot[$t['kind'] . ':' . $t['first_day']] = [(int) $t['accounts'], (int) $t['new_accounts'], (int) $t['visits'], (int) $t['seconds'], (int) $t['stale']];
same([1, 1, 3, 1800, 0], $tot['2:2026-12-07'], 'the week from Monday 2026-12-07: one account, new, three visits');
same([1, 1, 1, 600, 0], $tot['2:2026-12-14'], 'the next week');
same([2, 2, 4, 2400, 0], $tot['3:2026-12-01'], 'the month: two accounts, both new');
same([1, 0, 1, 600, 0], $tot['1:2026-12-09'], 'a day of a returning account');
$e->dst->exec("UPDATE afa_totals SET accounts = 99 WHERE kind = 3");
af_totals_refresh($e->w);
same('99', (string) $e->val('SELECT accounts FROM afa_totals WHERE kind = 3'), 'only the marked periods are counted again');
$e->dst->exec("UPDATE afa_totals SET stale = 1 WHERE kind = 3");
af_totals_refresh($e->w);
same('2', (string) $e->val('SELECT accounts FROM afa_totals WHERE kind = 3'), 'a marked one is');
$e->dst->exec("INSERT INTO afa_totals (kind, first_day, accounts, new_accounts, visits, seconds, stale, updated_at) VALUES (1, '2025-01-01', 7, 1, 9, 900, 1, '2025-01-02 00:00:00')");
af_totals_refresh($e->w);
same(['7', '0'], array_values(array_map('strval', $e->rows("SELECT accounts, stale FROM afa_totals WHERE first_day = '2025-01-01'")[0])), 'a period older than the days kept is not counted again');

// ---------------- retention ----------------
$cfg = ['archive_visit_days' => 30, 'archive_day_days' => 90];
$e = new AftEnv($cfg, '2026-10-01 12:00:00');
$old = [];
for ($i = 0; $i < 9; $i++) $old[] = $v(gmdate('Y-m-d H:i:s', (int) af_unix('2026-09-28 10:00:00') + $i * 60), 30);
$e->record(1, $acc(array_merge($old, [$v('2026-09-30 23:59:59', 1)])));
$e->record(2, $acc([$v('2026-10-01 00:00:00', 60, '192.0.2.21')]));
$e->pass(['totals' => true]);
$e->at('2026-10-31 12:00:00');
$res = af_archive_cleanup($e->w);
check($res['done'], 'a clean-up runs (' . ($res['why'] ?? '') . ')');
same(['0', '1'], [(string) $e->val("SELECT COUNT(*) FROM afa_visits WHERE started < '2026-10-01 00:00:00'"), (string) $e->val('SELECT COUNT(*) FROM afa_visits')],
    'the limit at midnight: 23:59:59 goes, 00:00:00 stays');
check((int) $e->val('SELECT COUNT(*) FROM afa_days') >= 2, 'days stay longer than visits');
$e->at('2027-01-01 12:00:00');
$e->w->started = $e->t - 3600;
$e->w->astate = [];
af_archive_cleanup($e->w);
same('0', (string) $e->val("SELECT COUNT(*) FROM afa_days WHERE day < '2026-10-03'"), 'days go after archive_day_days');
check((int) $e->val('SELECT COUNT(*) FROM afa_totals') > 0, 'the sums stay');
// the first 10 minutes, the clock a year ahead, more than 5 % at once
$e = new AftEnv([], '2026-12-14 12:00:00');
$e->record(1, $acc($many('2026-12-01 00:00:00', 40)));
$e->pass();
$e->w->started = $e->t - 60;
same('the service has just started', af_archive_cleanup($e->w)['why'], 'no clean-up in the first 10 minutes');
$e->w->started = $e->t - 3600;
check(af_archive_cleanup($e->w)['done'], 'a clean-up that removes nothing');
$e->t += 365 * 86400;
$e->dbT = $e->t;
$e->w->started = $e->t - 3600;
$e->w->astate = [];
$e->w->gameNow = null;
$res = af_archive_cleanup($e->w);
same([false, 1, '40'], [$res['done'], $e->astate('pause_rows'), (string) $e->val('SELECT COUNT(*) FROM afa_visits')], 'every clock a year ahead: nothing removed, the owner is asked');
check(str_ends_with($res['why'], 'the limit moved 365 days since the last clean-up'), 'and told how far the limit moved');
$e = new AftEnv([], '2026-12-14 12:00:00');
$e->gameT = $e->t;
$e->record(1, $acc([$v('2026-12-14 11:00:00')]));
$e->pass();
$e->t += 365 * 86400 + 5;
$e->dbT = $e->t;
$e->record(1, $acc([$v('2026-12-14 11:00:00', 700)]));
$e->pass();
$e->t += 5;
$e->dbT = $e->t;
$e->gameT += 10;
$e->record(1, $acc([$v('2026-12-14 11:00:00', 800)]));
$e->pass();
check(abs($e->astate('clock_offset')) > 86400, 'the game clock a year behind the database is measured');
$e->w->astate = [];
af_archive_cleanup($e->w);
same(1, $e->astate('pause_clock'), 'and stops the clean-up');
$e = new AftEnv(['archive_visit_days' => 30, 'archive_day_days' => 90], '2026-12-01 12:00:00');
$e->record(1, $acc(array_merge($many('2026-11-05 00:00:00', 72), $many('2026-11-20 00:00:00', 100, '192.0.2.11'))));
$e->pass();
$e->at('2026-12-08 12:00:00');
$e->w->started = $e->t - 3600;
$res = af_archive_cleanup($e->w);
same([false, 1, 0, '172'], [$res['done'], $e->astate('pause_rows'), $e->astate('pause_clock'), (string) $e->val('SELECT COUNT(*) FROM afa_visits')],
    'too many rows of a table at once: it waits for the owner, and does not blame the clocks');
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 10;
$e->pass();
$e->w->astate = [];
same([true, 0, '100'], [af_archive_cleanup($e->w)['done'], $e->astate('pause_rows'), (string) $e->val('SELECT COUNT(*) FROM afa_visits')], 'the consent lets this clean-up through');
// a short period: one busy Saturday is more than 5 % of it. Up to four times the share of the days its limit moved by
// goes without a question
foreach ([[24, true], [40, false]] as [$busy, $done]) {
    $e = new AftEnv(['archive_visit_days' => 30, 'archive_day_days' => 90], '2026-11-30 12:00:00');
    $e->record(1, $acc(array_merge($many('2026-10-31 00:00:00', 24), $many('2026-10-31 00:00:00', $busy - 24, '192.0.2.12'),
        $many('2026-11-10 00:00:00', 240 - $busy, '192.0.2.11')), ['registered' => aft_td('2026-10-30 10:00:00')]));
    $e->pass();
    $e->w->started = $e->t - 3600;
    check(af_archive_cleanup($e->w)['done'], 'a clean-up with nothing to remove');
    $e->t += 86400;
    $e->w->started = $e->t - 3600;
    $e->w->astate = [];
    $e->w->gameNow = null;
    same([$done, $done ? 0 : 1], [af_archive_cleanup($e->w)['done'], $e->astate('pause_rows')], "the next day $busy of 240 visits are too old (30 days kept)");
}
// A visit the clean-up took away is still on the list of AntiFake (or in a copy) and comes back when the period grows, or
// while the clock is doubtful: its day was counted and stays as it was
$copyOf = static function (array $record): PDO {
    $old = aft_pdo();
    aft_source_schema($old);
    $old->exec("INSERT INTO af_db_meta (name, value) VALUES ('seq', 9), ('format', 6)");
    $old->prepare("INSERT INTO af_db_profiles (id, data, seq, updated_by, updated_at) VALUES (1, ?, 1, 1, '2026-12-14 12:00:00')")->execute([aft_record($record)]);
    return $old;
};
foreach (['a longer period', 'pause_clock', 'a copy'] as $back) {
    $e = new AftEnv(['archive_visit_days' => 90, 'archive_day_days' => 400], '2026-12-14 12:00:00');
    $reg = ['registered' => aft_td('2026-09-20 10:00:00')];
    $two = [$v('2026-09-20 10:00:00'), $v('2026-12-13 10:00:00')];
    $e->record(1, $acc($two, $reg));
    $e->pass();
    $before = $days($e, 1)['2026-09-20'];
    same([600, 1, 1], [$before[0], $before[1], $before[3]], 'the day of a visit 85 days ago');
    $e->at('2027-01-05 12:00:00');
    $e->w->started = $e->t - 3600;
    check(af_archive_cleanup($e->w)['done'] && $row($e, 1, '2026-09-20 10:00:00') === null, 'past the period the visit goes, its day stays');
    if ($back === 'pause_clock') af_archive_pause($e->w, 'pause_clock', 'test');
    else $e->w->cfg['archive_visit_days'] = 365;
    if ($back === 'a longer period') {
        $e->record(1, $acc([$two[1]], $reg));
        $e->pass(['daily' => true]);
        same([], array_filter(af_archive_verify($e->w)), 'a day whose visit is gone for good is no difference, however long the period is now');
    }
    if ($back === 'a copy') {
        $e->w->periods = null;
        af_archive_import($e->w, $copyOf($acc($two, $reg)));
        same($before, $days($e, 1)['2026-09-20'], 'the copy adds nothing to a day that was counted');
    } else {
        $e->record(1, $acc(array_merge($two, [$v('2027-01-05 11:00:00')]), $reg));
    }
    $e->pass(['daily' => true]);
    check($row($e, 1, '2026-09-20 10:00:00') !== null, "$back: the visit comes back");
    same($before, $days($e, 1)['2026-09-20'], "$back: its day has the time and the visits it had");
    $e->w->astate = [];
    same([], array_filter(af_archive_verify($e->w)), "$back: --verify agrees");
}
// the archive off: nothing new, what there is stays and is still said on the page "Privacy"
$e = new AftEnv(['archive_visit_days' => 0], '2026-12-14 12:00:00');
$e->w->cfg['archive_visit_days'] = 365;
$e->record(1, $acc([$v('2026-12-14 10:00:00')]));
$e->pass();
$e->w->cfg['archive_visit_days'] = 0;
$e->t += 60;
$e->record(1, $acc([$v('2026-12-14 10:00:00'), $v('2026-12-14 11:30:00', 300)]));
$e->pass();
same(['1', 1], [(string) $e->val('SELECT COUNT(*) FROM afa_visits'), (int) ($e->astate('disabled_at') > 0)], 'the archive off: nothing new, the collected rows stay');
same([365, 400], af_archive_public_days($e->w), 'its periods are still said while it holds visits');

// ---------------- the guard ----------------
// pause_accounts: more accounts at once than max(10, 2 %); a single account (one forgotten account) passes even then
$e = new AftEnv();
for ($id = 1; $id <= 14; $id++) $e->record($id, $acc([$v('2026-12-14 10:00:00', 60, '192.0.2.' . (100 + $id))]));
$e->pass();
$e->t += 120;
for ($id = 1; $id <= 12; $id++) $e->put($id, aft_record([]));
$e->pass();
same([1, '12'], [$e->astate('pause_accounts'), (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id <= 12')], '12 accounts at once: pause_accounts, nothing removed');
$e->t += 60;
$plan = af_archive_accept_preview($e->w);
same(12, count($plan['pending']), 'the preview lists them');
af_archive_consent_store($e->w, 'accept', $plan['token']);
$e->t += 10;
$e->pass();
same([0, '0'], [$e->astate('pause_accounts'), (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id <= 12')], 'the consent removes them');
// a slow series counts too, within 24 hours; a single forgotten account still passes
$e = new AftEnv();
for ($id = 1; $id <= 15; $id++) $e->record($id, $acc([$v('2026-12-14 10:00:00', 60, '192.0.2.' . (100 + $id))]));
$e->pass();
for ($id = 1; $id <= 11; $id++) {
    $e->t += 3600;
    $e->put($id, aft_record([]));
    $e->pass();
}
same([1, '0'], [$e->astate('pause_accounts'), (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id <= 11')],
    'one account an hour: the 11th within 24 hours sets pause_accounts, and a single one still passes');
$e->t += 60;
$e->put(12, aft_record([]));
$e->put(13, aft_record([]));
$e->pass();
same('2', (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id IN (12, 13)'), 'two at once wait while pause_accounts holds');
// a forgotten account waits while the source is doubtful
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 10:00:00')]));
$e->record(2, $acc([$v('2026-12-14 10:30:00', 300, '192.0.2.21')]));
$e->pass();
$e->w->astate = [];
af_archive_pause($e->w, 'pause_source', 'test');
$e->t += 60;
$e->put(1, aft_record([]));
$e->pass();
same('1', (string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id = 1'), 'one forgotten account waits at pause_source');

// the panel names the removed account, and its page asks for it alone
same([1], $gone($e), 'paused: the removed account is named, the other one is not');
$state = af_archive_status()['state'];
same([[1], []], [af_archive_gone($state, 1), af_archive_gone($state, 2)], 'the same for one account');
$e->dst->exec("UPDATE afx_state SET value = 0 WHERE name = 'full_at'");
same([], $gone($e), 'an index that is built anew says nothing about who was removed');
$e->dst->exec("UPDATE afx_state SET value = 1 WHERE name = 'full_at'");
$e->t += 60;
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 10;
$e->pass();
same(['0', []], [(string) $e->val('SELECT COUNT(*) FROM afa_accounts WHERE account_id = 1'), $gone($e)], 'the consent takes it out, and nobody is named any more');
// without the table a question would fail
$e->dst->exec('ALTER TABLE afa_accounts RENAME TO afa_accounts_away');
same([], $gone($e), 'without a pause nothing is asked: the worker takes a removed account out by itself');
// pause_retention, and two reasons at once; a consent whose token is old is refused
$e = new AftEnv();
$e->record(1, $acc([$v('2026-12-14 10:00:00')]));
$e->pass();
$e->w->cfg['archive_visit_days'] = 200;
$e->t += 60;
$e->pass();
same([1, 365], [$e->astate('pause_retention'), $e->astate('keep_visits')], 'a shorter period: pause_retention, the old one stays');
$old = af_archive_accept_preview($e->w)['token'];
$e->w->astate = [];
af_archive_pause($e->w, 'pause_clock', 'test');
$plan = af_archive_accept_preview($e->w);
same(['pause_retention', 'pause_clock'], array_keys($plan['reasons']), 'two reasons at once, each kept');
check(!af_archive_consent_store($e->w, 'accept', $old), 'a consent with an old token is refused');
check(af_archive_consent_store($e->w, 'accept', $plan['token']), 'the current token is taken');
$e->w->astate = [];
af_archive_pause($e->w, 'pause_holes', 'changed after the consent');
$e->t += 10;
$e->pass();
same([1, 1], [$e->astate('pause_retention'), $e->astate('pause_holes')], 'a consent the state no longer matches is dropped by the service');
same(0, $e->astate('accept_token'), 'and is gone');
$plan = af_archive_accept_preview($e->w);
af_archive_consent_store($e->w, 'accept', $plan['token']);
$e->t += 10;
$e->pass();
same([0, 0, 0, 200], [$e->astate('pause_retention'), $e->astate('pause_clock'), $e->astate('pause_holes'), $e->astate('keep_visits')], 'carried out by the service: the shorter period applies');
// --archive-reset: everything but the sums, since and the marks anew
$e = new AftEnv([], '2026-12-14 12:00:00');
$e->record(1, $acc($many('2026-12-01 00:00:00', 200), ['registered' => aft_td('2026-01-01 00:00:00')]));
$e->pass(['totals' => true]);
$since = $e->astate('since');
$sums = static fn(AftEnv $e): array => $e->rows('SELECT kind, first_day, accounts, new_accounts, visits, seconds FROM afa_totals ORDER BY kind, first_day');
$totals = $sums($e);
$plan = af_archive_reset_preview($e->w);
af_archive_consent_store($e->w, 'reset', $plan['token']);
$e->meta(['joined_1' => 3000]);
$e->t += 3600;
$e->pass();
same([0, 0], [$e->astate('pause_source'), $e->astate('removed')], 'after a reset the marks are taken anew (no pause for a changed join)');
check($e->astate('since') > $since, 'since starts again');
same('200', (string) $e->val('SELECT COUNT(*) FROM afa_visits'), 'and the archive fills again from the records');
check(str_contains((string) $e->val("SELECT detail FROM afx_audit WHERE action = 'archive_accept'"), 'reset'), 'the reset is in the journal');
same($totals, $sums($e), 'the sums stay (counted again from the same days)');

/// ---------------- the feed from older copies (WWW-49) ----------------
// account 1 has V5..V9 left of V1..V9 and more time than visits (a gap of kind 1); copy A (from the day V6 was played)
// holds V1..V6 with V4 still running at 100 s and its whole history (its counters equal its visits); copy B (a day
// later) holds V3..V7 with V4 finished and its history cut; account 2 is empty now, account 3 registered anew
$make = static function () use ($v, $acc): array {
    $e = new AftEnv([], '2026-12-20 12:00:00');
    $reg = ['registered' => aft_td('2026-11-01 10:00:00')];
    $all = [];
    for ($i = 1; $i <= 9; $i++) $all[$i] = $v(sprintf('2026-12-%02d 10:00:00', $i + 5), 600);
    $e->record(1, $acc(array_slice($all, 4, 5), $reg + ['time_played' => 9 * 600]));
    $e->record(2, $acc([$all[5]], $reg));
    $e->put(2, aft_record([]));
    $e->record(3, $acc([$all[9]], ['registered' => aft_td('2026-12-10 10:00:00')]));
    $e->pass(['daily' => true]);
    $copy = static function (array $visits, int $played, string $at) use ($acc, $reg): PDO {
        $old = aft_pdo();
        aft_source_schema($old);
        $old->exec("INSERT INTO af_db_meta (name, value) VALUES ('seq', 9), ('format', 6)");
        $ins = $old->prepare('INSERT INTO af_db_profiles (id, data, seq, updated_by, updated_at) VALUES (?, ?, 1, 1, ?)');
        $ins->execute([1, aft_record($acc($visits, $reg + ['time_played' => $played])), $at]);
        $ins->execute([2, aft_record($acc($visits, $reg + ['time_played' => $played])), $at]);
        $ins->execute([3, aft_record($acc($visits, $reg + ['time_played' => $played])), $at]);
        return $old;
    };
    $a = $all;
    $a[4]['seconds'] = 100;
    $a[4]['servers'] = 1;
    $b = $all;
    $b[4]['servers'] = 2;
    $b[7]['seconds'] = 300;
    $b[7]['country'] = 'DE';
    return [$e, $copy(array_slice($a, 0, 6), 5 * 600 + 100, '2026-12-11 10:01:40'), $copy(array_slice($b, 2, 5), 6 * 600 + 300, '2026-12-12 10:05:00')];
};
[$e, $copyA, $copyB] = $make();
same([1, '2026-11-01', '2026-12-09', 2400], [(int) $e->val('SELECT COUNT(*) FROM afa_gaps WHERE account_id = 1'), (string) $e->val('SELECT from_day FROM afa_gaps WHERE account_id = 1'),
    (string) $e->val('SELECT to_day FROM afa_gaps WHERE account_id = 1'), (int) $e->val('SELECT seconds FROM afa_gaps WHERE account_id = 1')],
    'before the feed: a gap of kind 1 up to the day before V5, 2400 s');
$live = $e->rows('SELECT started, seconds, country, live FROM afa_visits WHERE account_id = 1 ORDER BY started');
$r1 = af_archive_import($e->w, $copyB);
same([1, 2, 0], [$r1['accounts'], $r1['visits'], $r1['raised']], 'copy B adds V3 and V4 to account 1 alone');
same(['2026-12-07', '1200'], array_values($e->rows('SELECT to_day, seconds FROM afa_gaps WHERE account_id = 1')[0]),
    'and the gap shrinks to the day before V3, with the time copy B says is missing');
same($live, $e->rows("SELECT started, seconds, country, live FROM afa_visits WHERE account_id = 1 AND started >= '2026-12-10 00:00:00' ORDER BY started"),
    'a live row is not changed by a copy (copy B says 300 s and DE for V7)');
$again = aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_gaps']);
$r2 = af_archive_import($e->w, $copyB);
same([1, 0, 0, 0], [$r2['compared'], $r2['accounts'], $r2['visits'], $r2['gaps_changed']], 'the same copy again: compared, nothing added, no account counted');
same($again, aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_gaps']), 'and nothing changed');
af_archive_import($e->w, $copyA);
$oneWay = aft_dump($e->dst, ['afa_visits', 'afa_days', 'afa_gaps', 'afa_accounts']);
[$e2, $copyA2, $copyB2] = $make();
af_archive_import($e2->w, $copyA2);
af_archive_import($e2->w, $copyB2);
same($oneWay, aft_dump($e2->dst, ['afa_visits', 'afa_days', 'afa_gaps', 'afa_accounts']), 'two copies in either order give the same archive');
same(['600', '3', '0', null], array_values($e->rows("SELECT seconds, servers, live, last_seen FROM afa_visits WHERE account_id = 1 AND started = '2026-12-09 10:00:00'")[0]),
    'a visit known from copies: the most seconds any copy had, the servers of both, live = 0, no last_seen');
same('0', (string) $e->val('SELECT COUNT(*) FROM afa_gaps WHERE account_id = 1'), 'copy A holds the whole history: the gap goes');
same(0, $e->astate('cut_accounts'), 'cut_accounts follows the feed');
same(['0', '1'], [(string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 2'), (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 3')],
    'an empty account is not brought back; an account registered on another day is skipped');
same(9 * 600 - 600 + 600, (int) $e->val('SELECT SUM(seconds) FROM afa_days WHERE account_id = 1'), 'the days hold every visit once');
same(1, $days($e, 1)['2026-12-06'][3], 'the earlier first day from the copy carries is_first now');
same(1, array_sum(array_column($days($e, 1), 3)), 'on one row only');
same(['1', '2'], [(string) $e->val("SELECT new_accounts FROM afa_totals WHERE kind = 1 AND first_day = '2026-12-06'"),
    (string) $e->val("SELECT new_accounts FROM afa_totals WHERE kind = 3 AND first_day = '2026-12-01'")], 'the sums of the day and the month that got the flag (the month: accounts 1 and 3)');

echo "antifake archive: writes, keys, trimming and removals, identity and restores, days, gaps, sums, retention, the guard and the feed from copies behave\n";
