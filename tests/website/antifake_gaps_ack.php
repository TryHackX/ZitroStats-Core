<?php
// php tests/website/antifake_gaps_ack.php: 7.12.4. The known gaps of the archive (afa_gaps kind 1: an account whose
// history was cut before the archive began) accepted by an admin: the panel's job gaps_ack keeps the newest gap the
// admin saw (afa_state gaps_ack), the warning archive_gap goes away, a gap found later brings it back (counting only the
// new ones), a job without a date is refused and gaps_unack undoes the acceptance. The worker's job runner and the
// panel's af_state_read on SQLite.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/antifake.php';

$e = new AftEnv();
$db = $e->dst;
$now = $e->t;
$set = static function (PDO $db, string $table, array $rows): void {
    foreach ($rows as $k => $v) {
        $db->prepare("DELETE FROM $table WHERE name = ?")->execute([$k]);
        $db->prepare("INSERT INTO $table (name, value, note) VALUES (?, ?, ?)")->execute([$k, is_array($v) ? $v[0] : $v, is_array($v) ? $v[1] : null]);
    }
};
$set($db, 'afx_state', ['src_ok' => 1, 'beat' => $now - 5, 'full_at' => $now - 3600]);
$gap = static function (PDO $db, int $account, string $found): void {
    $db->prepare("INSERT INTO afa_gaps (account_id, kind, from_day, to_day, seconds, found_at) VALUES (?, 1, '2026-07-14', '2026-10-13', 0, ?)")
        ->execute([$account, $found]);
};
// the worker's own count after its pass (antifake_archive.php: cut_accounts, full_from)
$count = static function () use ($e): void {
    $g = afw_row($e->dst, 'SELECT COUNT(DISTINCT account_id) AS n, MAX(to_day) AS last FROM afa_gaps WHERE kind = 1');
    af_astate_set($e->w, 'cut_accounts', (int) $g['n']);
    af_astate_set($e->w, 'full_from', 20261014, '2026-10-14');
};
$state = static fn(): array => af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00');
$warning = static function (array $st): ?array {
    foreach ($st['warnings'] as $w) if ($w[0] === 'archive_gap') return $w;
    return null;
};
$job = static function (PDO $db, string $kind, ?string $payload): int {
    $db->prepare("INSERT INTO afx_jobs (kind, admin, created_at, payload) VALUES (?, 'tester', CURRENT_TIMESTAMP, ?)")->execute([$kind, $payload]);
    return (int) $db->lastInsertId();
};
$result = static fn(int $id): string => (string) $e->val('SELECT result FROM afx_jobs WHERE id = ?', [$id]);

// one account cut before the archive began (the owner's #4 of 2026-12-15)
$gap($db, 4, '2026-12-01 10:00:00');
$count();
$st = $state();
same(['archive_gap', 1, '2026-10-14'], $warning($st), 'the warning: one account, whole from the day after the gap');
same(['upto' => '2026-12-01 10:00:00', 'open' => 0], $st['gaps'] ?? null, 'the form gets the newest gap and no waiting job');

// the panel sends the acceptance; while it waits the form says so
$id = $job($db, 'gaps_ack', json_encode(['upto' => '2026-12-01 10:00:00']));
same(1, $state()['gaps']['open'] ?? null, 'an acceptance that waits for the worker');
af_jobs_run($e->w);
same('done: 1 accounts', $result($id), 'the worker accepted one account');
same(['2026-12-01 10:00:00', $now], [(string) $e->val("SELECT note FROM afa_state WHERE name = 'gaps_ack'"), $e->astate('gaps_ack')],
    'afa_state gaps_ack: the newest gap accepted and when');
$st = $state();
check($warning($st) === null && !isset($st['gaps']), 'accepted: no warning');
same(1, $e->astate('cut_accounts'), 'the count of the archive is unchanged (no data changes)');

// a gap found later: the warning comes back with the new account only
$gap($db, 9, '2026-12-14 11:00:00');
$count();
$st = $state();
same(['archive_gap', 1, '2026-10-14'], $warning($st), 'a new gap: the warning again, one new account');
same('2026-12-14 11:00:00', $st['gaps']['upto'] ?? null, 'the form offers the new gap');

// a job without a date (or with a wrong one) changes nothing
foreach ([null, '{}', '{"upto": "2026-12-14"}', '{"upto": "x; DROP TABLE afa_gaps"}', '[1]'] as $bad) {
    $id = $job($db, 'gaps_ack', $bad);
    af_jobs_run($e->w);
    same('refused: no date of the gaps', $result($id), 'refused: ' . var_export($bad, true));
}
same('2026-12-01 10:00:00', (string) $e->val("SELECT note FROM afa_state WHERE name = 'gaps_ack'"), 'the acceptance is the old one');

// both accepted, then withdrawn: the worker's count of all of them again
$id = $job($db, 'gaps_ack', json_encode(['upto' => '2026-12-14 11:00:00']));
af_jobs_run($e->w);
same('done: 2 accounts', $result($id), 'the second acceptance takes both accounts');
check($warning($state()) === null, 'both accepted: no warning');
$id = $job($db, 'gaps_unack', null);
af_jobs_run($e->w);
same('done: applied', $result($id), 'the acceptance withdrawn');
same(0, (int) $e->val("SELECT COUNT(*) FROM afa_state WHERE name = 'gaps_ack'"), 'afa_state has no gaps_ack');
same(['archive_gap', 2, '2026-10-14'], $warning($state()), 'withdrawn: the warning with every account');

// the gaps gone with the clean-up (the worker counts none): nothing to show, whatever was accepted
$db->exec('DELETE FROM afa_gaps');
$count();
$st = $state();
check($warning($st) === null && !isset($st['gaps']), 'no gaps: no warning');

// the panel's side: its job list, the kinds and the words
$query = (string) file_get_contents(AFT_ROOT . '/website/lib/antifake_query.php');
check(str_contains($query, "['rebuild', 'verify', 'gaps_ack', 'gaps_unack']"), 'af_job_add takes the two new kinds');
$page = (string) file_get_contents(AFT_ROOT . '/website/pages/antifake.php');
check(str_contains($page, "preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}\$/D', \$upto)"), 'the panel checks the date it sends');
check(str_contains($page, 'admin_reauth_guard()') && str_contains($page, "'af_gaps_ack_confirm'"), 'the form asks the password again and says what it does');
echo "Gaps acceptance OK\n";
