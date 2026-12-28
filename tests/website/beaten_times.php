<?php
// php tests/website/beaten_times.php: "your time was beaten" (lib/follows.php). Only a run made after the member's own
// time beat it; many at once come in one notification; the two switches (the tab "Followed", the notifications in
// Privacy) are one state, and switched on again it tells nothing of the time it was off.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/follows.php';
require ZS_ROOT . '/lib/notify_events.php';
moderation_site('member', ['follow' => true]);
$me = 30;   // the profile of the signed-in player on every server
$owner = community_owner('steam:3');
foreach (['prev_ticks INTEGER DEFAULT 0', 'replay INTEGER DEFAULT 1', 'max_step_px REAL DEFAULT 1'] as $column) db()->exec('ALTER TABLE zs_climb_runs ADD COLUMN ' . $column);
db()->exec('ALTER TABLE zs_climb_times ADD COLUMN best_run INTEGER');

$run = static function (int $id, int $who, string $map, int $ticks, string $status = 'approved'): void {
    q("INSERT INTO zs_climb_runs (server_id, run_id, run_date, map_name, climb_mode, account_id, player_name, ms, ticks, status) VALUES (1, ?, '2026-12-20 10:00:00', ?, 'pure', ?, ?, ?, ?, ?)",
        [$id, $map, $who, 'Name' . $who, $ticks * 16, $ticks, $status]);
};
$time = static function (string $map, int $best, int $bestRun, ?int $approved = null) use ($me): void {
    q("DELETE FROM zs_climb_times WHERE map_name=?", [$map]);
    q("INSERT INTO zs_climb_times (server_id, account_id, map_name, climb_mode, best_ticks, approved_ticks, best_run) VALUES (1, ?, ?, 'pure', ?, ?, ?)", [$me, $map, $best, $approved ?? $best, $bestRun]);
};
// a look from run $from on: [the notifications, the new mark]
$look = static function (int $from, string $waiting = '') use ($owner, $me): array {
    q('DELETE FROM zs_web_follow_marks');
    follow_mark_save($owner, 1, [$from, $from, $waiting]);
    $none = $notes = [];
    $mark = follow_scan_runs($owner, 1, $none, [$me], $notes);
    return [$notes, $mark];
};
$runs = static fn(array $notes): array => array_map(static fn(array $n): int => json_decode($n[3], true)['r'], $notes);

// ---- who beat whom
$run(11, 99, 'climb_A', 400);
$run(12, $me, 'climb_A', 420);
$time('climb_A', 420, 12);
same([[], [12, 12, '']], $look(10), 'a faster run made before the own first finish beat nobody');
$run(13, 99, 'climb_A', 390);
same([13], $runs($look(12)[0]), 'one made after it did');
$run(14, $me, 'climb_A', 395);
$time('climb_A', 395, 14);
same([], $look(12)[0], 'the own time is better since: the words would name a wrong time');
// the own best time waits for its decision: the run of the approved time is not known
$time('climb_A', 380, 15, 420);
same([13], $runs($look(12)[0]), 'with a waiting best time as before');
// a run that waits is looked at again, by the same rule
$run(16, 99, 'climb_B', 300, 'pending');
$time('climb_B', 350, 5);
[$notes, $mark] = $look(15);
check($notes === [] && preg_match('/^16:30:\d+$/', $mark[2]) === 1, 'a run that waits tells nothing yet');
q("UPDATE zs_climb_runs SET status='approved' WHERE run_id=16");
same([16], $runs($look(16, $mark[2])[0]), 'approved: told');
$time('climb_B', 340, 17);
same([], $look(16, $mark[2])[0], 'approved after the own time got better: not told');

// ---- many at once
foreach (range(1, 12) as $i) {
    $run(100 + $i, 99, 'climb_many_' . $i, 200);
    $time('climb_many_' . $i, 250, 20 + $i);
}
q("UPDATE zs_climb_runs SET status='rejected' WHERE run_id>103");
same([101, 102, 103], $runs($look(100)[0]), 'three come one by one');
q("UPDATE zs_climb_runs SET status='approved'");
$notes = $look(100)[0];
same([1, 'my_beaten', 1, ''], [count($notes), $notes[0][0], $notes[0][1], $notes[0][2]], 'twelve in one notification');
check(mb_strlen($notes[0][3]) <= 400, 'as long as the column takes');
$view = follow_notify_view(['kind' => 'my_beaten', 'server_id' => 1, 'target' => '', 'detail' => $notes[0][3]], 'Climb');
same(['timer', 'Other players beat 12 of your times · Climb'], array_slice($view, 0, 2), 'in words');
check(str_contains($view[2], 'id=30') && count($view[3]) <= FOLLOW_ITEMS_MAX && count($view[3]) + $view[4] === 12, 'the link to the own profile, the newest runs, the number of the rest');
check($view[3][0][0] === 'climb_many_12' && $view[3][0][1] === 'Name99 · ' . fmt_ms(3200) && str_contains($view[3][0][2], 'run=112'), 'each with its map, player, time and run');
$GLOBALS['ZS_LANG'] = 'pl';
foreach ([4 => '4 Twoje czasy', 5 => '5 Twoich czasów', 22 => '22 Twoje czasy'] as $n => $words) {
    same('Inni gracze pobili ' . $words . ' · Climb', follow_notify_view(['kind' => 'my_beaten', 'server_id' => 1, 'target' => '', 'detail' => json_encode(['p' => 30, 'n' => $n, 'b' => []])], 'Climb')[1], 'the number in Polish');
}
$GLOBALS['ZS_LANG'] = 'en';
$old = follow_notify_view(['kind' => 'my_beaten', 'server_id' => 1, 'target' => 'climb_A', 'detail' => '{"r":13,"ms":6240,"by":"Name99","my":6720}'], 'Climb');
check(str_contains($old[1], 'climb_A') && str_contains($old[1], 'Name99') && str_contains($old[2], 'run=13') && count($old) === 3, 'one alone reads as before');

// ---- one state of two switches
$member = static fn(): array => (array) row('SELECT * FROM zs_web_members WHERE id=3');
$tab = static fn(bool $on) => community_atomic(static fn() => follow_beaten_set(community_lock_member(community_viewer()), $on));
$privacy = static function (bool $on): void {
    $_POST = ['nt_shown' => 'my_beaten,rate_map', 'nt_rate_map' => '1'] + ($on ? ['nt_my_beaten' => '1'] : []);
    notify_prefs_save(community_viewer());
};
$state = static fn(): array => [(int) $member()['beaten_on'], $member()['notify_prefs'], follow_beaten_on($member())];
foreach ([$tab, $privacy] as $form) {
    $form(false);
    same([0, '{"my_beaten":0}', false], $state(), 'off in both');
    same([], notify_filter([$owner], 'my_beaten'), 'and nothing comes');
    $form(true);
    same([1, null, true], $state(), 'on in both');
}
foreach (["beaten_on=0, notify_prefs=NULL", "beaten_on=1, notify_prefs='{\"my_beaten\":0}'"] as $half) {
    q("UPDATE zs_web_members SET $half WHERE id=3");
    check(!follow_beaten_on($member()), 'half on is off: nobody starts to get what was switched off');
}
$tab(true);
same([1, null, true], $state(), 'one click makes it whole');

// ---- switched on again
$mark = static fn(int $sid): ?array => row('SELECT last_run, max_seen, waiting FROM zs_web_follow_marks WHERE server_id=?', [$sid]);
$tab(false);
q('DELETE FROM zs_web_follow_marks');
follow_mark_save($owner, 1, [50, 50, '16:30:1700000000']);
$tab(true);
same(['last_run' => 112, 'max_seen' => 112, 'waiting' => ''], $mark(1), 'the look goes on from now');
follow_mark_save($owner, 1, [50, 50, '']);
$privacy(true);
same(50, $mark(1)['last_run'], 'it was on already: nothing is skipped');
$privacy(false);
q("INSERT INTO zs_web_follows (owner, server_id, profile_id, name, what, created) VALUES (UNHEX(?), 1, 99, 'Name99', 'record', 1)", [$owner]);
$privacy(true);
same(50, $mark(1)['last_run'], 'where somebody is followed the mark stays: their events wait behind it');

// ---- what is followed, but switched off among the notifications
same('', follow_off_note($member(), ['record', 'upload']), 'nothing is off');
q("UPDATE zs_web_members SET notify_prefs='{\"fw_climb\":0}' WHERE id=3");
$note = follow_off_note($member(), ['record', 'pb', 'upload']);
check(str_contains($note, 'You switched off these notifications: Map records, Personal bests.') && str_contains($note, '#notify-prefs'), 'the page names what does not come and where to change it');
same('', follow_off_note($member(), ['upload']), 'only what is followed');
echo "Beaten times OK\n";
