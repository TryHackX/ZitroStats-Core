<?php
// php tests/website/merge_followups.php: 7.7.0 (audits WWW-09 and WWW-10). A player who moves an account without Steam
// into the Steam account (lib/profile_links.php profile_move) changes nothing of the website before the game merged
// them: a refusal of the game leaves the old account's data and sign-in as they were. Once the game answers "done" the
// website's data moves and the old sign-in is linked, exactly once (profile_merge_followups), also for a merge older
// than a month or past the first 200 rows, and also after a stop or a state that could not be written. No database:
// the queries are recorded and the rows of zs_climb_decisions are kept here.
declare(strict_types=1);
require __DIR__ . '/common.inc';
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-merge-followups-test.log');
require __DIR__ . '/../../website/lib/profile_links.php';

$GLOBALS['decisions'] = [];
$GLOBALS['queries'] = [];
$GLOBALS['state'] = null;
$GLOBALS['fail_state'] = false;

function server_ops_ready(): bool { return true; }
function community_ready(): bool { return true; }
function talk_ready(): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb']]; }
function server_op_open(int $sid): ?array { return null; }
function has_table(string $t): bool { return in_array($t, ['zs_web_follows', 'zs_web_profile_links', 'zs_players'], true); }
function community_owner(string $identity): string { return hash('sha256', 'member|' . $identity); }
function community_profile_owner(int $sid, int $pid): ?string { return null; }
function profile_identity(int $sid, int $pid): ?string { return [10 => 'shared-account-key', 20 => 'steam:76561190000000001'][$pid] ?? null; }
function community_atomic(callable $work) { return $work(); }
function site_state_path(string $f): string { return $f; }
function client_network(): string { return '203.0.113.5'; }
function read_json_file(string $path, array $default, int $depth = 8): array { return $GLOBALS['state'] !== null ? json_decode($GLOBALS['state'], true) : $default; }
function write_site_file(string $name, string $data): void
{
    if ($GLOBALS['fail_state']) throw new RuntimeException('Website data directory is not writable');
    $GLOBALS['state'] = $data;
}
function player_password_check(int $sid, string $login, string $pass, ?array &$candidate = null): string
{
    $candidate = ['server_id' => 1, 'profile_id' => 10, 'account_id' => 7, 'name' => 'OldName'];
    return 'ok';
}
function q(string $sql, array $args = [])
{
    $GLOBALS['queries'][] = [$sql, $args];
    if (str_starts_with($sql, 'INSERT INTO zs_climb_decisions')) {
        $id = count($GLOBALS['decisions']) ? max(array_keys($GLOBALS['decisions'])) + 1 : 1;
        $GLOBALS['decisions'][$id] = ['id' => $id, 'server_id' => $args[0], 'action' => $args[1], 'reason' => $args[2], 'admin' => $args[3],
            'map_name' => $args[4], 'value' => $args[5], 'result' => null, 'applied_at' => null, 'age_sent' => 5];
    }
    return null;
}
function row(string $sql, array $args = [])
{
    $GLOBALS['queries'][] = [$sql, $args];
    return str_contains($sql, 'site_steam FROM zs_players') ? ['site_steam' => ''] : null;
}
function val(string $sql, array $args = []) { $GLOBALS['queries'][] = [$sql, $args]; return null; }
function rows(string $sql, array $args = []): array
{
    $GLOBALS['queries'][] = [$sql, $args];
    if (!str_contains($sql, 'FROM zs_climb_decisions')) return [];
    $out = [];
    foreach ($GLOBALS['decisions'] as $id => $d) if ($id > $args[0] && $d['action'] === 'merge') $out[] = $d;
    return array_slice($out, 0, 200);
}
// the queries that change what a member has on the website (not the rows of the game)
function website_writes(): array
{
    return array_values(array_filter($GLOBALS['queries'], static fn(array $q): bool => !str_contains($q[0], 'zs_climb_decisions')
        && (str_contains($q[0], 'zs_web_members WHERE owner') || str_contains($q[0], 'INSERT INTO zs_web_profile_links'))));
}
function answer(int $id, string $result, int $age = 5): void
{
    $GLOBALS['decisions'][$id]['result'] = $result;
    $GLOBALS['decisions'][$id]['applied_at'] = '2026-12-11 12:00:00';
    $GLOBALS['decisions'][$id]['age_sent'] = $age;
}

$user = ['key' => 'steam:76561190000000001', 'profiles' => [['server_id' => 1, 'profile_id' => 20, 'name' => 'SteamName']]];
$new = community_owner('steam:76561190000000001');
$old = community_owner('shared-account-key');

// the move is sent: only the row of the game, with both owners and the shared account of the old sign-in
$info = null;
check(profile_move($user, 1, 'OldName', 'secret', $info) === 'ok' && $info['from'] === 10 && $info['into'] === 20, 'the move is sent');
check(website_writes() === [], 'nothing of the website changes before the game merged the accounts');
check($GLOBALS['decisions'][1]['reason'] === $new . ':' . $old . ':7' && $GLOBALS['decisions'][1]['value'] === '10>20', 'the row of the game keeps both owners and the shared account');
check($GLOBALS['decisions'][1]['map_name'] === null, 'a network the account was not played from: the game looks at the age of the password');
// the game refuses (the old account is playing): nothing moves, the row is settled
answer(1, 'refused: #10 is playing now');
profile_merge_followups_run();
check(website_writes() === [], 'a refused move changes nothing on the website');
check(json_decode($GLOBALS['state'], true) === ['below' => 1, 'ids' => []], 'the refused row is settled');

// a second move, done by the game: the website's data moves and the old sign-in leads to the Steam account
profile_move($user, 1, 'OldName', 'secret', $info);
answer(2, 'done: account #10 was merged into #20 (backup first)');
$GLOBALS['queries'] = [];
profile_merge_followups_run();
$writes = website_writes();
check(count($writes) === 2 && $writes[0][1] === [$old], 'after "done" what the old account kept moves (its member first)');
check($writes[1][1][0] === $old && $writes[1][1][1] === $new && array_slice($writes[1][1], 2, 3) === [1, 10, 7], 'the old sign-in is linked with its shared account');
// the same row again (a new request): nothing twice
$GLOBALS['queries'] = [];
profile_merge_followups_run();
check(website_writes() === [], 'a merge is followed up once');

// a state that cannot be written: following up again changes nothing more (it is the same again)
$GLOBALS['fail_state'] = true;
profile_move($user, 1, 'OldName', 'secret', $info);
answer(3, 'done: account #10 was merged into #20');
profile_merge_followups_run();
profile_merge_followups_run();
$GLOBALS['fail_state'] = false;
profile_merge_followups_run();
check(json_decode($GLOBALS['state'], true)['below'] === 3, 'once the state can be written it moves on');

// a waiting merge holds 'below', the finished ones after it are followed up once; a merge waiting longer than a day
// (the game never runs it then) no longer holds it
$GLOBALS['decisions'][4] = ['id' => 4, 'server_id' => 1, 'action' => 'merge', 'reason' => ':' . $old, 'admin' => 'Admin', 'value' => '11>20',
    'result' => null, 'applied_at' => null, 'age_sent' => 60];
for ($i = 5; $i <= 260; $i++) {
    $GLOBALS['decisions'][$i] = ['id' => $i, 'server_id' => 1, 'action' => 'merge', 'reason' => null, 'admin' => 'Admin', 'value' => ($i + 100) . '>20',
        'result' => 'done: account #' . ($i + 100) . ' was merged into #20', 'applied_at' => '2026-11-01 10:00:00', 'age_sent' => 40 * 86400];
}
profile_merge_followups_run();
$s = json_decode($GLOBALS['state'], true);
check($s['below'] === 3 && count($s['ids']) === 199 && min($s['ids']) === 5, 'a waiting merge holds the state; the 199 finished after it are followed up');
profile_merge_followups_run();
$s = json_decode($GLOBALS['state'], true);
check($s['below'] === 3 && count($s['ids']) === 199, 'while it waits, the same 200 rows are looked at (bounded)');
$GLOBALS['decisions'][4]['age_sent'] = 2 * 86400;
profile_merge_followups_run();
profile_merge_followups_run();
$s = json_decode($GLOBALS['state'], true);
check($s['below'] === 260 && $s['ids'] === [], 'a merge older than a day no longer holds it: every finished merge, also past the first 200 and a month, is followed up');
@unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-merge-followups-test.log');
echo "Merge follow-ups OK\n";
