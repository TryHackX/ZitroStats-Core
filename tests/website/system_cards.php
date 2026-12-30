<?php
// php tests/website/system_cards.php: the cards of Panel -> System status (pages/system.php) warn only of what somebody can
// do something about, and the queues lead to the page and the server where something waits.
declare(strict_types=1);
require __DIR__ . '/apcu.inc';
require __DIR__ . '/moderation.inc';
foreach (['fightlog', 'map_reports', 'map_files', 'uploads'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require ZS_ROOT . '/pages/system.php';
$GLOBALS['apcu_on'] = false;
moderation_site('admin');
// a site in another zone than UTC
date_default_timezone_set('Europe/Warsaw');
$db = db();
$db->exec('ALTER TABLE zs_climb_runs ADD COLUMN replay INTEGER DEFAULT 0');
foreach (['run' => 'run_id INTEGER', 'map' => 'map_name TEXT'] as $kind => $of) {
    $db->exec("CREATE TABLE zs_web_{$kind}_reports (id INTEGER PRIMARY KEY, server_id INTEGER, $of, created TEXT, status TEXT, handled_at TEXT)");
}
// the hourly clean-up (lib/community.php): an answered report goes a year after its answer, one that waits never
foreach (['run', 'map'] as $kind) {
    $db->exec("INSERT INTO zs_web_{$kind}_reports (id, server_id, status, handled_at) VALUES (1, 1, 'open', NULL), (2, 1, 'resolved', '2020-01-01 00:00:00'),
        (3, 1, 'dismissed', '2020-01-01 00:00:00'), (4, 1, 'resolved', '" . gmdate('Y-m-d H:i:s', time() - 86400) . "')");
    reports_answered_gc();
    same(['1', '4'], array_map('strval', array_column(rows("SELECT id FROM zs_web_{$kind}_reports ORDER BY id"), 'id')), "the old reports of a $kind");
    $db->exec("DELETE FROM zs_web_{$kind}_reports");
}
$db->exec('CREATE TABLE zs_fight_state (server_id INTEGER, enabled INTEGER, fights INTEGER, bytes INTEGER, oldest_at TEXT, newest_at TEXT, lost INTEGER, keep_days INTEGER, limit_mb INTEGER)');

// the lines of a card as [name => text], their links as [text => what its address asks for]
$lines = static function (array $card): array {
    $out = [];
    foreach ($card['lines'] as $line) {
        preg_match('~^<li><strong>(.*?)</strong><span>(.*?)</span>(<span class="badge warn">.*?</span>)?~s', $line, $m);
        $out[strip_tags($m[1])] = strip_tags($m[2]) . (isset($m[3]) ? ' !' : '');
    }
    return $out;
};
$links = static function (array $card): array {
    preg_match_all('~<a href="([^"]*)">(.*?)</a>~s', implode('', $card['lines']), $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [, $href, $text]) {
        parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $asked);
        ksort($asked);
        $out[strip_tags($text)] = http_build_query($asked);
    }
    return $out;
};

// ---- the queues
$q = sys_queues();
same(['ok', '0'], [$q['state'], $q['nums'][0][1]], 'nothing waits');
check(!isset($lines($q)['Map packages']) && $lines($q)['Runs to decide'] === 'empty', 'a site without a rotation has no line of packages; an empty queue says so');

$run = static function (int $sid, int $id, array $of) use ($db): void {
    $of += ['status' => 'approved', 'run_date' => date('Y-m-d H:i:s', time() - 86400), 'map_name' => 'climb_a', 'demo' => '', 'replay' => 1, 'flag_bits' => 0];
    q('INSERT INTO zs_climb_runs (server_id, run_id, ' . implode(', ', array_keys($of)) . ') VALUES (?, ?' . str_repeat(', ?', count($of)) . ')', [$sid, $id, ...array_values($of)]);
};
$ago = static fn(int $s): string => date('Y-m-d H:i:s', time() - $s);
$run(1, 1, ['status' => 'pending', 'run_date' => $ago(4 * 86400)]);
$run(1, 2, ['status' => 'pending', 'run_date' => $ago(60)]);
$run(3, 1, ['status' => 'pending', 'run_date' => $ago(60)]);
q("INSERT INTO zs_web_map_reports (server_id, map_name, created, status) VALUES (2, 'm', ?, 'open'), (2, 'm', ?, 'resolved')", [gmdate('Y-m-d H:i:s', time() - 600), '2020-01-01 00:00:00']);
q("INSERT INTO zs_web_run_reports (server_id, run_id, created, status) VALUES (1, 1, ?, 'open'), (9, 1, ?, 'open')", [gmdate('Y-m-d H:i:s', time() - 7300), '2020-01-01 00:00:00']);
q("INSERT INTO zs_web_content_reports (kind, target_id, author_id, reporter_id, category, snapshot, status, created) VALUES ('comment', 1, 3, 4, 'spam', 'x', 'open', ?), ('comment', 1, 3, 2, 'spam', 'x', 'open', ?)", [time() - 60, time() - 30]);
q("INSERT INTO zs_web_comments (server_id, kind, target, author_id, body, format, state, link_check, created) VALUES (2, 'map', 'm', 3, 'x', 'bbcode', 'visible', 1, ?), (2, 'map', 'm', 3, 'y', 'bbcode', 'visible', 0, 1)", [time() - 300]);
// one proposal of teleports: a request and its objects
$asked = static fn(string $kind, string $name) => q("INSERT INTO zs_web_requests (server_id, kind, name, state, created) VALUES (1, ?, ?, 'open', ?)", [$kind, $name, time() - 120]);
$asked('tele', 'climb_a');
$asked('coop', 'climb_b');
if (has_table('zs_web_tele_sets')) q("INSERT INTO zs_web_tele_sets (server_id, map_name, state, created) VALUES (1, 'climb_a', 'proposed', ?)", [time() - 120]);
q("INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, updated, created) SELECT owner, 1, 'map', 'm', owner, 8, 'held', 'm', 'm', ?, 1 FROM zs_web_members WHERE id=3", [time() - 30 * 86400]);
// servers 1 and 2 share a folder of the rotation, server 3 has none
$dir = $GLOBALS['state_dir'] . '-rotation';
foreach (['', '/inbox', '/reviews'] as $sub) mkdir($dir . $sub);
register_shutdown_function(static function () use ($dir): void {
    array_map('unlink', glob($dir . '/reviews/*'));
    foreach (['/reviews', '/inbox', ''] as $sub) rmdir($dir . $sub);
});
foreach (['a' => 'pending', 'b' => 'approved', 'c' => 'duplicate'] as $c => $status) {
    file_put_contents($file = $dir . '/reviews/' . str_repeat($c, 32) . '.json', json_encode(['id' => str_repeat($c, 32), 'status' => $status]));
    touch($file, time() - 7200);
}
$GLOBALS['cfg'] = ['rotation_dirs' => [1 => $dir, 2 => $dir]];
q("INSERT INTO zs_web_account_reports (server_id, profile_id, claim, code_hash, created, account_name, nick, net, computer, details, details_at)
    VALUES (1, 5, 'a', 'a', 1, 'n', 'n', '', '', '{}', ?), (1, 6, 'b', 'b', 1, 'n', 'n', '', '', NULL, 0)", [time() - 3 * 3600]);

$q = sys_queues();
same(['Runs to decide' => 'Climb: 2 · Quiet: 1 · oldest 4 days !', 'Run reports' => 'Climb: 1 · oldest 2 h', 'Map reports' => 'Fights: 1 · oldest 10 min', 'Map packages' => 'Climb: 1 · oldest 2 h', 'Lost accounts' => '1 · oldest 3 h',
    'Content reports' => '1 · oldest 1 min', 'Comments' => '1 · oldest 5 min', 'Map requests' => '1 · oldest 2 min', 'Teleport proposals' => '1 · oldest 2 min',
    'Suspicious ratings' => '1 · oldest 30 days', 'Difficulty by votes' => 'empty'], $lines($q), 'each queue: how much waits, on which server, since when');
same(['warn', '12', '30 days'], [$q['state'], $q['nums'][0][1], $q['nums'][1][1]], 'the sum counts everything once');
same(['Climb: 2' => 'p=admin&s=1', 'Quiet: 1' => 'p=admin&s=3', 'Climb: 1' => 'a=submissions&p=admin&s=1', 'Fights: 1' => 'a=reports&kind=maps&p=admin&s=2',
    'Lost accounts' => 'a=lost&p=admin&s=1',
    'Content reports' => 'p=moderate&s=1&t=creports', 'Comments' => 'p=moderate&s=1&t=comments', 'Map requests' => 'p=moderate&s=1&t=requests',
    'Teleport proposals' => 'p=moderate&s=1&t=requests', 'Suspicious ratings' => 'p=moderate&s=1&t=held'], $links($q), 'the links open what waits');
q("DELETE FROM zs_climb_runs WHERE run_id=1 AND server_id=1");

$q = sys_queues();
same(['ok', ''], [$q['state'], $q['hint']], 'a held rating alone does not make the card warn');
$db->exec('DROP TABLE zs_web_requests');
check(!isset($lines(sys_queues())['Map requests']) && isset($lines(sys_queues())['Comments']), 'a table that is not there leaves out its line only');

// ---- the files of the runs
$db->exec('DELETE FROM zs_climb_runs');
$db->exec('CREATE TABLE zs_climb_replays (server_id INTEGER, run_id INTEGER, bytes INTEGER)');
$db->exec('CREATE TABLE zs_climb_demos (server_id INTEGER, run_id INTEGER, bytes INTEGER)');
$run(1, 11, ['demo' => 'a.sdm']);                                                           // whole
q('INSERT INTO zs_climb_replays VALUES (1, 11, 9), (1, 14, 9)');
q('INSERT INTO zs_climb_demos VALUES (1, 11, 9), (1, 13, 9)');
$run(1, 12, ['demo' => 'a.sdm', 'replay' => 0]);                                            // beaten: the game deleted both
$run(1, 13, ['demo' => 'a.sdm', 'replay' => 0, 'flag_bits' => CRF_NO_REPLAY]);              // too long to record
$run(1, 14, ['demo' => 'b.sdm', 'run_date' => $ago(3600)]);                                 // its map still runs
$m = sys_media();
same(['ok', []], [$m['state'], $m['lines']], 'nothing is missing');
same(['4', '1', '1', '1', '1', '1'], array_column($m['nums'], 1), 'the runs, both files, a replay alone, a demo alone, those given up and those not recorded');
$run(1, 15, ['demo' => 'c.sdm']);
$run(2, 16, []);
$run(1, 17, ['demo' => 'd.sdm', 'replay' => 0, 'flag_bits' => CRF_NO_REPLAY]);
$run(1, 18, ['demo' => 'e.sdm']);                                                           // no demo came, but its replay plays
q('INSERT INTO zs_climb_replays VALUES (1, 18, 9)');
$run(1, 19, ['demo' => 'f.sdm', 'run_date' => $ago(60)]);                                   // its files may still come
$m = sys_media();
preg_match_all('~run=(\d+).*?badge warn">(.*?)<~s', implode('', $m['lines']), $gaps, PREG_SET_ORDER);
$gaps = array_column($gaps, 2, 1);
ksort($gaps);
same(['warn', [15 => 'nothing to watch', 16 => 'nothing to watch', 17 => 'nothing to watch']], [$m['state'], $gaps], 'the runs nobody can watch are told, those with a replay or a demo are not');

// ---- the columns of the page: every card once, the longest on their own, the first card in the first column
$card = static fn(string $id, int $lines): array => ['lines' => array_fill(0, $lines, 'x')] + sys_card($id, 'demo', $id, 'ok', 'OK');
$columns = array_map(static fn(array $c): array => array_values(array_column($c, 'id')), sys_columns([$card('a', 2), $card('b', 11), $card('c', 3), $card('d', 2), $card('e', 4)], 3));
same([['a', 'c'], ['b'], ['d', 'e']], $columns, 'three columns of about the same length');
same([['a']], array_map(static fn(array $c): array => array_column($c, 'id'), sys_columns([$card('a', 1)], 3)), 'one card is one column');

// ---- the fights
$fights = static function (int $lost, int $days = 0) use ($db): array {
    // the last look was $days ago
    $file = site_state_path('sys-fights-lost.json');
    if ($days && is_file($file)) {
        file_put_contents($file, json_encode(array_map(static fn(array $s): array => ['at' => $s['at'] - $days * 86400, 'told' => $s['told'] - $days * 86400] + $s,
            json_decode((string) file_get_contents($file), true))));
    }
    q('UPDATE zs_fight_state SET lost=? WHERE server_id=2', [$lost]);
    $c = sys_fights();
    return [$c['state'], $c['nums'][1][1], $c['hint']];
};
q("INSERT INTO zs_fight_state VALUES (1, 1, 0, 0, NULL, NULL, 0, 90, 2048)");
same(['Climb' => 'no fight saved yet, the limit is ' . fmt_num(2048 * FL_BUDGET_SHARE) . ' MB'], $lines(sys_fights()), 'an empty log: no size, only its limit');
q('DELETE FROM zs_fight_state');
unlink(site_state_path('sys-fights-lost.json'));
q("INSERT INTO zs_fight_state VALUES (1, 1, 10, 100, ?, ?, 4, 30, 100), (2, 1, 10, 100, ?, ?, 7, 30, 100)", [$ago(86400), $ago(60), $ago(86400), $ago(60)]);
same(['ok', '11', ''], $fights(7), 'the first look: the number, no warning');
$since = fmt_date(date('Y-m-d H:i:s', time() - 2 * 86400));
[$state, $n, $hint] = $fights(9, 2);
check($state === 'warn' && $n === '13' && str_starts_with($hint, "Fights lost since $since: 2."), 'two more since the look two days ago: ' . $hint);
[$state, , $hint] = $fights(10, 1);
check($state === 'warn' && str_contains($hint, ': 3.'), 'one more the day after: three since the same look');
same(['ok', '14', ''], $fights(10, 8), 'no more for a week: the number stays, the warning goes');
same(['ok', '4', ''], $fights(0), 'the log was reset');
same('warn', $fights(1, 1)[0], 'one lost after the reset');

// ---- the archive of AntiFake: it warns of what the pages of AntiFake warn of
file_put_contents($af = site_state_path('af.php'), "<?php return ['db' => ['name' => 'none']];");
chmod($af, 0600);
$GLOBALS['cfg']['antifake_file'] = $af;
check(af_cfg() !== [], 'AntiFake is set up');
$GLOBALS['apcu_on'] = true;
$archive = static function (string $as, array $warnings, int $held = 0): array {
    $GLOBALS['cfg']['antifake_file'] = $as;
    $GLOBALS['apcu']['zitrostats.af.state.' . hash('sha256', ZS_ROOT . "\0" . $as)] = ['code' => 'ok', 'warnings' => $warnings,
        'a' => ['full_from' => ['note' => '2026-01-01'], 'held' => ['value' => $held]]] + af_state_empty('ok');
    $c = sys_af_archive();
    return [$c['state'], $c['hint']];
};
same(['ok', ''], $archive('accepted', [['server_offline', 1]]), 'known gaps somebody accepted, and what other cards tell');
same(['warn', 'Accounts whose number looks given anew (held): 2.'], $archive('held', [['archive_held', 2]], 2), 'held accounts are told as such');
same(['warn', 'Accounts with history cut before the archive began: 3; complete from 2026-01-01. Visits gone from the middle of the lists of AntiFake (kept in the archive): 5.'],
    $archive('both', [['archive_gap', 3, '2026-01-01'], ['archive_holes', 5]]), 'each reason in its own words');

// ---- the preview of the limits stays on the server of the page
$_GET = ['s' => '2'];
check(str_contains(sys_limits_preview(), '<input type="hidden" name="s" value="' . server_scope_param() . '">'), 'the form names the server');
echo "System cards OK\n";
