<?php
// WWW-08 and TEST-19 (the patterns): the links of the website against AntiFake's own answers. fixtures/antifake-links
// holds what AntiFake wrote into a fresh shared database for 43 made-up accounts (every limit of CollectLinks reached by
// a handful of them: MultiAccountMaxShared 3, MultiAccountMaxSharedComputer 3, MultiAccountMaxLinks 6) and its answer of
// Get_Multi_Links for each account: aflinks of AntiFake's tests writes that file. The index is built from those rows;
// af_links_of() (live, the account page) and af_links_rebuild() (afx_links) must give the same accounts, bits, score,
// signals and verdicts. Then the patterns of time and days (PLAN.md 3.7): pure functions and the worker writing them.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

// the site around the panel's queries
function is_admin(): bool
{
    return $GLOBALS['aft_admin'] ?? true;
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
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/antifake_index.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';

// ---------------- parity with Get_Multi_Links ----------------
$fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/antifake-links/links.json'), true, 32, JSON_THROW_ON_ERROR);
$e = new AftEnv(['servers' => [1 => 21]], $fx['profiles'][0]['updated_at']);
$e->meta(['joined_1' => null] + $fx['meta']);
$settings = json_encode(['keys' => [['key' => 'MultiAccountMaxShared', 'value' => '3'], ['key' => 'MultiAccountMaxSharedComputer', 'value' => '3'],
    ['key' => 'MultiAccountMaxLinks', 'value' => '6'], ['key' => 'MultiAccountMinLinks', 'value' => '1'], ['key' => 'MultiAccountByAddress', 'value' => '1']]]);
$e->src->prepare("INSERT INTO af_web_servers (server_id, version, name, port, seen_at, settings) VALUES (21, '2.2.0', 'aflinks', 23073, ?, ?)")
    ->execute([$fx['profiles'][0]['updated_at'], $settings]);
$ins = $e->src->prepare('INSERT INTO af_db_profiles (id, name, steam, computer, address, last_played, time_played, data, version, seq, updated_by, updated_at) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ($fx['profiles'] as $p) {
    $ins->execute([$p['id'], $p['name'], $p['steam'], $p['computer'], $p['address'], $p['last_played'], $p['time_played'],
        $p['data'] === null ? null : base64_decode($p['data'], true), $p['version'], $p['seq'], $p['updated_by'], $p['updated_at']]);
}
$ins = $e->src->prepare('INSERT INTO af_db_verdicts (a, b, verdict, decided, decided_by, seq, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach ($fx['verdicts'] as $v) $ins->execute([$v['a'], $v['b'], $v['verdict'], $v['decided'], $v['decided_by'], $v['seq'], $v['updated_by']]);
$e->pass();
$e->pass(['links' => true]);
same(count($fx['profiles']), (int) $e->val('SELECT COUNT(*) FROM afx_accounts WHERE state = 0'), 'every made-up account is indexed');
af_db($e->dst);
$rules = af_link_rules([af_settings_values($settings)]);
same(['by_address' => true, 'shared' => 3, 'shared_pc' => 3, 'report' => 55, 'signals' => 1, 'max_links' => 6], $rules, 'the limits of the servers');
same($rules, af_link_limits($e->w), 'the worker reads the same limits');

// "count|other:bits:score:signals:verdict:name|..." - other is the number of the game
$parse = static function (string $answer): array {
    $out = [];
    if ($answer === '') return $out;
    $parts = explode('|', $answer);
    $count = (int) array_shift($parts);
    foreach ($parts as $p) {
        [$other, $bits, $score, $signals, $verdict] = explode(':', $p, 6);
        $out[af_id((int) $other)] = [(int) $bits, (int) $score, (int) $signals, (int) $verdict];
    }
    if ($count !== count($out)) $out['count'] = $count;
    return $out;
};
$compared = 0;
$capped = 0;
foreach ($fx['export'] as $idx => $answer) {
    $id = af_id((int) $idx);
    $game = $parse((string) $answer);
    $ours = [];
    foreach (af_links_of($id, $rules) as $other => $l) $ours[$other] = [$l['bits'], $l['score'], $l['signals'], $l['verdict']];
    ksort($game);
    ksort($ours);
    if (count($ours) <= $rules['max_links']) {
        same($game, $ours, 'account #' . $idx . ' has the links of Get_Multi_Links');
        $compared++;
    } else {
        // the game stops at MultiAccountMaxLinks; the website lists them all (PLAN.md 3.7)
        same($rules['max_links'], count($game), 'account #' . $idx . ': the game stops at MultiAccountMaxLinks');
        foreach ($game as $other => $v) same($v, $ours[$other] ?? null, 'account #' . $idx . ': the game\'s link to #' . af_no($other) . ' is among the website\'s');
        $capped++;
    }
}
same(42, $compared, 'every account with no more links than MultiAccountMaxLinks is compared');
same(1, $capped, 'the account over the limit (the hub of seven) is compared as a part');
// the limits themselves: exactly at the limit counts, one over says nothing
same([], af_links_of(af_id(5), $rules), 'a computer of four accounts says nothing (Fox)');
same(AF_LINK_COMPUTER, af_links_of(af_id(2), $rules)[af_id(3)]['bits'], 'a computer of exactly three counts (Zenek - Rambo)');
same(AF_LINK_NETWORK, af_links_of(af_id(20), $rules)[af_id(21)]['bits'], 'four addresses of one account do not fill a network (Ula - Vik)');
same(2, count(af_links_of(af_id(35), $rules)), 'a network of exactly three accounts counts (Adam)');
same([], af_links_of(af_id(38), $rules), 'a network of four accounts says nothing (Darek)');
same([55, 25], [af_links_of(af_id(40), $rules)[af_id(41)]['score'], af_links_of(af_id(40), $rules)[af_id(42)]['score']], 'names of signs alone are alike only when they are the same');
same(AF_LINK_COMPUTER | AF_LINK_ADDRESS, af_links_of(af_id(32), $rules)[af_id(33)]['bits'], 'a computer and an address, no network beside the address');
same(1, af_links_of(af_id(2), $rules)[af_id(3)]['verdict'], 'the verdict "same person" comes with the link');
same(0, af_links_of(af_id(0), $rules)[af_id(1)]['verdict'], 'a verdict taken back is 0');

// the index of all pairs says the same as the live links of each account
$stored = 0;
foreach ($e->rows('SELECT a, b, bits, score, signals FROM afx_links ORDER BY a, b') as $l) {
    $live = af_links_of((int) $l['a'], $rules)[(int) $l['b']] ?? null;
    same([(int) $l['bits'], (int) $l['score'], (int) $l['signals']], $live === null ? null : [$live['bits'], $live['score'], $live['signals']],
        'afx_links ' . $l['a'] . '-' . $l['b'] . ' is the live link');
    $stored++;
}
$live = 0;
foreach (array_keys($fx['export']) as $idx) $live += count(af_links_of(af_id((int) $idx), $rules));
same($live, $stored * 2, 'no live link is missing from afx_links');
// MultiAccountByAddress = 0 drops addresses and networks
$noAddr = ['by_address' => false] + $rules;
same([], af_links_of(af_id(9), $noAddr), 'without MultiAccountByAddress an address links nothing (Jan)');
same(AF_LINK_COMPUTER, af_links_of(af_id(32), $noAddr)[af_id(33)]['bits'], 'without it only the computer is left (Both1)');
$GLOBALS['aft_admin'] = false;
try {
    af_links_of(1, $rules);
    check(false, 'af_links_of refuses without an admin');
} catch (AfRefusal $x) {
    check(true, 'af_links_of refuses without an admin');
}
$GLOBALS['aft_admin'] = true;

// ---------------- the patterns: pure functions (PLAN.md 3.7) ----------------
$v = static function (string $start, int $seconds, ?string $seen = null): array {
    return ['started' => $start, 'seconds' => $seconds, 'last_seen' => $seen];
};
$pv = static fn(array $rows): array => af_pattern_visits($rows);
$times = static fn(array $a, array $b): array => af_pair_times($pv($a)['visits'], $pv($b)['visits']);
$a = [$v('2026-12-10 10:00:00', 3600)];
same(['handovers' => 1, 'overlaps' => 0], $times($a, [$v('2026-12-10 10:58:01', 1800)]), 'an overlap of 119 s is a switch of account');
same(['handovers' => 0, 'overlaps' => 1], $times($a, [$v('2026-12-10 10:58:00', 1800)]), 'an overlap of 120 s is playing at the same time');
same(['handovers' => 1, 'overlaps' => 0], $times($a, [$v('2026-12-10 11:10:00', 1800)]), 'starting 10 minutes after the end is a switch');
same(['handovers' => 0, 'overlaps' => 0], $times($a, [$v('2026-12-10 11:10:01', 1800)]), 'starting later than 10 minutes after is none');
same(['handovers' => 0, 'overlaps' => 0], $times($a, [$v('2026-12-10 11:01:00', 20)]), 'a visit of 20 s (a correction) is no switch');
same(['handovers' => 2, 'overlaps' => 0], $times($a, [$v('2026-12-10 09:00:00', 3540), $v('2026-12-10 11:02:00', 600)]), 'a switch either way counts');
// the end of a visit with a break: last_seen when the worker saw it grow
$broken = [$v('2026-12-10 10:00:00', 1800, '2026-12-10 11:00:00')];
same(['handovers' => 1, 'overlaps' => 0], $times($broken, [$v('2026-12-10 11:05:00', 600)]), 'the end is last_seen: 5 minutes after it is a switch');
same(['handovers' => 0, 'overlaps' => 0], $times([$v('2026-12-10 10:00:00', 1800)], [$v('2026-12-10 11:05:00', 600)]), 'without last_seen the end is 35 minutes earlier');
same(['handovers' => 0, 'overlaps' => 1], $times($broken, [$v('2026-12-10 10:40:00', 600)]), 'inside the stretch up to last_seen it is playing together');
// days: the day a visit of a minute or more starts on
$pa = $pv([$v('2026-12-01 23:30:00', 3600), $v('2026-12-03 12:00:00', 30), $v('2026-12-05 12:00:00', 600)]);
same(['2026-12-01', '2026-12-05'], array_keys($pa['days']), 'a session through midnight counts on the day it began');
same(['2026-12-03'], array_keys($pa['short']), 'a day of play shorter than a minute is apart');
$pb = $pv([$v('2026-12-02 18:00:00', 600), $v('2026-12-05 20:00:00', 600)]);
$d = af_pair_days($pa['days'], $pb['days'], $pa['short'], $pb['short'], '2026-12-01', '2026-12-10');
same(['days_both' => 1, 'days_a' => 1, 'days_b' => 1, 'day_turns' => 1, 'days_skipped' => 1, 'days_from' => '2026-12-01'], $d,
    'the midnight session makes no shared day; the short day is skipped');
same(0, af_pair_days($pa['days'], $pb['days'], [], [], '2026-12-02', '2026-12-10')['days_a'], 'a day before the window does not count');
// the labels: 14 days of window, 3 days each, no shared day
same(['never', 'after'], af_days_labels(0, 5, 5, 1, 14), 'one stopped, the other began: one after the other');
same(['never', 'turns'], af_days_labels(0, 5, 5, 4, 30), 'two changes or more: taking turns');
same([], af_days_labels(0, 5, 5, 1, 13), 'no label below 14 days of window');
same([], af_days_labels(1, 5, 5, 1, 60), 'a shared day: no label');
same([], af_days_labels(0, 2, 9, 1, 60), 'fewer than 3 days of one account: no label');
// the window: a year back, not before the data of either account begins
same('2025-12-15', af_pattern_from('2026-12-14'), 'the window is the last 365 days');
same('2026-11-20', af_pattern_from('2026-12-14', '2026-11-20', '2026-10-01'), 'the later beginning of the data of the two');

// ---------------- the patterns written by the worker (WWW-48) ----------------
$w = new AftEnv([], '2026-12-14 20:00:00');
$vis = static fn(string $at, int $s): array => aft_visit($at, $s, '192.0.2.10', 'AAAA00000000000A');
$ka = [$vis('2026-12-01 10:00:00', 3600), $vis('2026-12-03 10:00:00', 3600), $vis('2026-12-05 10:00:00', 3600), $vis('2026-12-07 10:00:00', 3600)];
$kb = [$vis('2026-12-02 11:00:00', 1800), $vis('2026-12-04 11:00:00', 1800), $vis('2026-12-06 11:05:00', 1800), $vis('2026-12-07 11:05:00', 1800)];
$w->record(1, aft_player('Kowal', '', 'AAAA00000000000A', '192.0.2.10', $ka));
$w->record(2, aft_player('Zenek', '', 'AAAA00000000000A', '192.0.2.10', $kb));
$w->pass(['links' => true]);
$row = $w->rows('SELECT handovers, overlaps, days_both, days_a, days_b, day_turns, days_from, days_skipped FROM afx_links WHERE a = 1 AND b = 2')[0] ?? null;
af_db($w->dst);
af_game_now((int) af_unix('2026-12-14 20:00:00'));
$want = af_pair_patterns(af_pattern_account($w->dst, true, 1, '2025-12-15'), af_pattern_account($w->dst, true, 2, '2025-12-15'), '2026-12-14');
same(['handovers' => '1', 'overlaps' => '0', 'days_both' => '1', 'days_a' => '3', 'days_b' => '3', 'day_turns' => '5', 'days_from' => '2025-12-15',
    'days_skipped' => '0'], $row, 'the worker writes the patterns of the new pair (one switch on the 7th, the days of both)');
$sorted = static function (array $x): array { ksort($x); return $x; };
same($sorted(array_map('strval', $want)), $sorted($row), 'the same as the pure functions');
same(0, $w->pass()['writes'], 'a second pass writes nothing');
$links = af_links_patterns(1, af_links_of(1, af_link_rules([])));
same($want, $links[2]['live'], 'the account page counts the same live');
same(3, $links[2]['strip']['2026-12-07'], 'the strip of the days: both played on the 7th');
same(1, $links[2]['strip']['2026-12-01'], 'only the first one on the 1st');
// a new visit of a linked account: the pair is counted again after its 10 minutes
$w->t += 700;
$ka[] = $vis('2026-12-07 11:40:00', 1200);   // 5 minutes after the end of Zenek's visit of 11:05
$w->record(1, aft_player('Kowal', '', 'AAAA00000000000A', '192.0.2.10', $ka));
$w->pass();
same('2', (string) $w->val('SELECT handovers FROM afx_links WHERE a = 1 AND b = 2'), 'a new visit right after the other\'s end is counted at the next pass');
// with the archive off the mirror gives the visits
$m = new AftEnv(['archive_visit_days' => 0], '2026-12-14 20:00:00');
$m->record(1, aft_player('Kowal', '', 'AAAA00000000000A', '192.0.2.10', $ka));
$m->record(2, aft_player('Zenek', '', 'AAAA00000000000A', '192.0.2.10', $kb));
$m->pass(['links' => true]);
same('2', (string) $m->val('SELECT handovers FROM afx_links WHERE a = 1 AND b = 2'), 'with the archive off the mirror of visits gives the patterns');

echo "antifake links: the index and the live links match Get_Multi_Links at every limit; switches, time together, days, labels and the worker's patterns behave\n";
