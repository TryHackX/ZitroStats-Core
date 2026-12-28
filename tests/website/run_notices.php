<?php
// php tests/website/run_notices.php: the runners hear of the decisions the game applied to their runs
// (lib/run_review.php run_notices_sync), of a coop run each of the squad; its cursor is a file written after the notices.
// A failure in the middle of a batch, or a cursor that cannot be written, must not tell a decision twice; one the game
// applies days later (its server was off) is still told. No database: the decisions, the notices and the cursor file
// are kept here.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/run_review.php';

$GLOBALS['decisions'] = [];   // id => row of the query
$GLOBALS['notices'] = [];     // [owner, kind, sid, target, detail]
$GLOBALS['files'] = [];
$GLOBALS['fail_write'] = false;
$GLOBALS['fail_notice_at'] = 0;   // the n-th notice fails (0: none)
$GLOBALS['notice_calls'] = 0;

function notifications_ready(): bool { return true; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return true; }
function cfg(string $k, $d = null) { return $k === 'db' ? ['name' => 'test'] : $d; }
function site_state_path(string $f): string { return $f; }
function read_json_file(string $path, array $default, int $depth = 8): array
{
    return isset($GLOBALS['files'][$path]) ? json_decode($GLOBALS['files'][$path], true) : $default;
}
function write_site_file(string $name, string $data): void
{
    if ($GLOBALS['fail_write']) throw new RuntimeException('Website data directory is not writable');
    $GLOBALS['files'][$name] = $data;
}
function community_profile_owner(int $sid, int $pid): ?string { return $pid > 0 ? str_repeat(dechex($pid % 16), 64) : null; }
function val(string $sql, array $args = [])
{
    if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return 1;
    if (str_contains($sql, 'MAX(id)')) return $GLOBALS['decisions'] ? max(array_keys($GLOBALS['decisions'])) : 0;
    if (str_contains($sql, 'zs_web_notifications')) {
        foreach ($GLOBALS['notices'] as $n) {
            if ([$n[0], $n[1], $n[2], $n[4]] === [$args[0], $args[1], $args[2], $args[3]]) return 1;
        }
        return null;
    }
    throw new RuntimeException('unexpected query: ' . $sql);
}
function rows(string $sql, array $args = []): array
{
    if (!str_contains($sql, 'FROM zs_climb_decisions d')) throw new RuntimeException('unexpected query: ' . $sql);
    $out = [];
    if (substr_count($sql, '?') !== count($args)) throw new RuntimeException('arguments of the query');
    foreach ($GLOBALS['decisions'] as $id => $d) if ($id > $args[1] || in_array($id, array_slice($args, 2), true)) $out[] = $d;
    return array_slice($out, 0, 400);
}
function notify(array $owners, string $kind, int $sid, string $target, string $detail = ''): void
{
    $GLOBALS['notice_calls']++;
    if ($GLOBALS['notice_calls'] === $GLOBALS['fail_notice_at']) throw new RuntimeException('the INSERT failed');
    foreach ($owners as $o) $GLOBALS['notices'][] = [$o, $kind, $sid, $target, $detail];
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function decision(int $id, int $account, string $action = 'approve'): array
{
    return ['id' => $id, 'run_id' => 100 + $id, 'action' => $action, 'reason' => '', 'admin' => 'Alice', 'result' => 'ok',
        'applied_at' => '2026-12-11 10:00:00', 'stale' => 0, 'given_up' => 0, 'map_name' => 'ctf_Test', 'ms' => 12345, 'account_id' => $account, 'squad' => null];
}
function per_decision(): array
{
    $n = [];
    foreach ($GLOBALS['notices'] as $x) { $k = $x[0] . '|' . explode('|', $x[4])[0]; $n[$k] = ($n[$k] ?? 0) + 1; }
    return $n;
}
function sync_logged(): void
{
    try { run_notices_sync(1); } catch (Throwable $e) { /* requests_sync logs it and goes on */ }
}

// the first look only sets the cursor
$GLOBALS['decisions'] = [1 => decision(1, 1)];
run_notices_sync(1);
check($GLOBALS['notices'] === [] && json_decode($GLOBALS['files']['run-notices-1.json'], true) === ['last' => 1], 'the first look sets the cursor and tells nobody');

// a batch of three; the second notice fails: the first is kept, the cursor stays before the second
$GLOBALS['decisions'] += [2 => decision(2, 2), 3 => decision(3, 3, 'reject'), 4 => decision(4, 4)];
$GLOBALS['fail_notice_at'] = 2;
sync_logged();
check(count($GLOBALS['notices']) === 1 && json_decode($GLOBALS['files']['run-notices-1.json'], true) === ['last' => 2],
    'a failed notice: the cursor is saved after the last decision told');
$GLOBALS['fail_notice_at'] = 0;
run_notices_sync(1);
check(count($GLOBALS['notices']) === 3 && max(per_decision()) === 1, 'the next sync tells the rest once');

// the cursor cannot be written: the notices are written, a second sync tells nobody again
$GLOBALS['decisions'] += [5 => decision(5, 5), 6 => decision(6, 6, 'reject')];
$GLOBALS['fail_write'] = true;
sync_logged();
sync_logged();
check(count($GLOBALS['notices']) === 5 && max(per_decision()) === 1, 'a cursor that cannot be saved tells no decision twice');
$GLOBALS['fail_write'] = false;
run_notices_sync(1);
check(count($GLOBALS['notices']) === 5 && json_decode($GLOBALS['files']['run-notices-1.json'], true) === ['last' => 6], 'once it can, the cursor moves on');

// a decision the game refused, and one still waiting (not stale), tell nobody; the waiting one holds the later back
$GLOBALS['decisions'] += [7 => ['result' => 'error: no such run'] + decision(7, 7), 8 => ['applied_at' => null] + decision(8, 8), 9 => decision(9, 9)];
run_notices_sync(1);
check(count($GLOBALS['notices']) === 5 && json_decode($GLOBALS['files']['run-notices-1.json'], true) === ['last' => 7], 'a refused decision tells nobody, a waiting one holds the later ones back');

// the game server is off for more than a day: the decision is set aside and the later ones go on
$cursor = static fn(): array => json_decode($GLOBALS['files']['run-notices-1.json'], true);
$GLOBALS['decisions'][8]['stale'] = 1;
run_notices_sync(1);
check($cursor() === ['last' => 9, 'late' => [8]] && count($GLOBALS['notices']) === 6, 'a decision older than a day holds nobody back');
// it comes back and applies it: told once, also when the first notice of it fails
$GLOBALS['decisions'][8]['applied_at'] = '2026-12-14 10:00:00';
$GLOBALS['fail_notice_at'] = $GLOBALS['notice_calls'] + 1;
sync_logged();
check($cursor() === ['last' => 9, 'late' => [8]], 'a failed notice: it stays aside');
$GLOBALS['fail_notice_at'] = 0;
run_notices_sync(1);
run_notices_sync(1);
check($cursor() === ['last' => 9] && count($GLOBALS['notices']) === 7 && max(per_decision()) === 1, 'applied two days later: told once');
// one the game never takes: given up after a month; one deleted meanwhile is waited for no more
$GLOBALS['decisions'] += [10 => ['applied_at' => null, 'stale' => 1] + decision(10, 10), 11 => ['applied_at' => null, 'stale' => 1] + decision(11, 11)];
run_notices_sync(1);
check($cursor() === ['last' => 11, 'late' => [10, 11]], 'both are aside');
$GLOBALS['decisions'][10]['given_up'] = 1;
unset($GLOBALS['decisions'][11]);
run_notices_sync(1);
check($cursor() === ['last' => 11] && count($GLOBALS['notices']) === 7, 'neither is waited for any longer');

// a coop run: each of the squad once; two profiles of one account are one person
$GLOBALS['decisions'][12] = ['squad' => json_encode([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b'], ['id' => 3, 'name' => 'c'], ['id' => 17, 'name' => 'd']])] + decision(12, 1, 'reject');
$GLOBALS['fail_notice_at'] = $GLOBALS['notice_calls'] + 2;
sync_logged();
check($cursor() === ['last' => 11] && count($GLOBALS['notices']) === 8, 'the second notice of the squad fails: the decision is not done');
$GLOBALS['fail_notice_at'] = 0;
run_notices_sync(1);
$told = array_column(array_slice($GLOBALS['notices'], 7), 0);
check($told === [str_repeat('1', 64), str_repeat('2', 64), str_repeat('3', 64)] && $cursor() === ['last' => 12], 'the three of the squad hear of it, each once');
echo "Run notices OK\n";
