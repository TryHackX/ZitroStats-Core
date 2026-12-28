<?php
// WWW-01, WWW-02, WWW-38 (PLAN.md 4.1-4.3): the files of settings, the switches of the site, the mapping of the
// servers, the reach of the player settings, the worker's own settings and af_state_read() - its codes, features and
// warnings from the state rows and af_web_servers as AntiFake 2.2.0 publishes it.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/antifake.php';

// ---------------- files of settings ----------------
$php = tempnam(sys_get_temp_dir(), 'aft');
$json = $php . '.json';
file_put_contents($php, "<?php\nreturn ['db' => ['host' => '127.0.0.1', 'name' => 'soldat_antifake'], 'servers' => [1 => 1]];\n");
file_put_contents($json, '{"db": {"host": "127.0.0.1", "name": "soldat_antifake"}, "servers": {"1": 1}}');
try {
    same('soldat_antifake', af_read_config($php)['db']['name'], 'a PHP file returning an array');
    same('soldat_antifake', af_read_config($json)['db']['name'], 'a JSON file of the same build');
    file_put_contents($json, '[1, 2');
    $refused = false;
    try {
        af_read_config($json);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    check($refused, 'a damaged file is refused');
    // what install.py writes, under the name the guides give the file made by hand
    ob_start();
    file_put_contents($php, "\xEF\xBB\xBF{\"db\": {\"name\": \"soldat_antifake\", \"pass\": \"not to be shown\"}}\n");
    same('soldat_antifake', af_read_config($php)['db']['name'], 'JSON in a file named otherwise');
    file_put_contents($php, '"pass": "not to be shown"');
    $refused = false;
    try {
        af_read_config($php);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    same([true, ''], [$refused, (string) ob_get_clean()], 'a file that is neither is refused, and nothing of it is printed');
} finally {
    @unlink($php);
    @unlink($json);
}

// ---------------- the switches of the site ----------------
$s = af_site_clean(['pub_visitors' => 'yes', 'visitors_rows' => 5000, 'visitors_span' => '30', 'reveal_minutes' => '1', 'audit_days' => 'x',
    'privacy_contact' => "  admin@example.com\n\x07 or the forum  ", 'unknown' => 1, 'index_seconds' => 4,
    'map' => [[1, 2], [2, 2], [3, 0], ['a', 1], 4 => 4]]);
same(true, $s['pub_visitors'], 'a flag from a word');
same([500, '30', 5, 365, 4], [$s['visitors_rows'], $s['visitors_span'], $s['reveal_minutes'], $s['audit_days'], $s['index_seconds']],
    'numbers kept in their ranges, choices in their lists, a wrong value leaves the default');
same('7', af_site_clean(['visitors_span' => '8'])['visitors_span'], 'a choice outside its list leaves the default');
same('admin@example.com or the forum', $s['privacy_contact'], 'the contact: one line, no control characters');
same(200, mb_strlen(af_site_clean(['privacy_contact' => str_repeat('ą', 300)])['privacy_contact'], 'UTF-8'), 'the contact: at most 200 characters');
check(!isset($s['unknown']), 'an unknown key is dropped');
same([[1, 2], [3, 0], [4, 4]], $s['map'], 'the map: pairs, an AntiFake server at most once, 0 = none');
same(af_site_defaults(), af_site_clean([]), 'nothing set: the defaults');

// ---------------- the mapping of the servers ----------------
same([1 => 1, 2 => 2], af_server_map([], [], [1, 2]), 'the same numbers by default');
same([1 => 7, 2 => 2], af_server_map(['servers' => [1 => 7]], [], [1, 2]), 'the connection file maps');
same([2 => 7], af_server_map(['servers' => [1 => 7]], ['map' => [[1, 0], [2, 7]]], [1, 2]), 'the panel\'s map wins; 0 drops; one AntiFake server once');

// ---------------- the reach of player settings ----------------
$srv = static fn(array $set): array => ['settings' => $set];
same(2, af_scope_of([1 => $srv(['PlayerLastVisitors' => 'all']), 2 => $srv(['PlayerLastVisitors' => 'all'])], [1 => 1, 2 => 2], 'PlayerLastVisitors'), 'all on every server');
same(1, af_scope_of([1 => $srv(['PlayerLastVisitors' => 'all']), 2 => $srv(['PlayerLastVisitors' => 'self'])], [1 => 1, 2 => 2], 'PlayerLastVisitors'), 'the strictest');
same(0, af_scope_of([1 => $srv(['PlayerLastVisitors' => 'all', 'PublicCommands' => '0'])], [1 => 1], 'PlayerLastVisitors'), 'PublicCommands = 0 turns it off');
same(-1, af_scope_of([1 => $srv([])], [1 => 1], 'PlayerLastVisitors'), 'a server without published settings: unknown');
same(-1, af_scope_of([], [], 'PlayerLastVisitors'), 'no mapped server: unknown');

// ---------------- the worker's own settings ----------------
same([365, 400], [af_worker_archive_value([], 'archive_visit_days'), af_worker_archive_value([], 'archive_day_days')], 'the defaults of the archive');
foreach ([[0, 0], [29, null], [30, 30], [1095, 1095], [1096, null], ['x', null]] as [$in, $want]) {
    same($want, af_worker_archive_value(['archive_visit_days' => $in], 'archive_visit_days'), "archive_visit_days $in");
}
same([null, 90, null], [af_worker_archive_value(['archive_visit_days' => 30, 'archive_day_days' => 89], 'archive_day_days'),
    af_worker_archive_value(['archive_visit_days' => 30, 'archive_day_days' => 90], 'archive_day_days'),
    af_worker_archive_value(['archive_visit_days' => 365, 'archive_day_days' => 300], 'archive_day_days')], 'archive_day_days: 90-1825 and not below the visits');
$good = ['reader' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'soldat_antifake', 'user' => 'zs_af_reader', 'pass' => 'x'],
    'writer' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'soldat_antifake', 'user' => 'zs_af_worker', 'pass' => 'y'],
    'stats_db' => 'soldat_stats', 'codepage' => 1250, 'archive_visit_days' => 365, 'archive_day_days' => 400,
    'backfill_old_limit' => 50, 'backfill_limit_at' => '2026-12-14 18:22'];
same([], af_worker_config_problems($good), 'a complete file');
same(1, count(af_worker_config_problems(['writer' => ['user' => 'zs_af_reader'] + $good['writer']] + $good)), 'one account for both connections is refused');
same(1, count(af_worker_config_problems(['stats_db' => 'soldat stats; DROP'] + $good)), 'a wrong database name');
same(1, count(af_worker_config_problems(['archive_visit_days' => 400, 'archive_day_days' => 365] + $good)), 'days below the visits');
same(2, count(af_worker_config_problems(['archive_visit_days' => 1200, 'archive_day_days' => 50] + $good)), 'both periods out of range');
same(1, count(af_worker_config_problems(['backfill_limit_at' => ''] + $good)), 'backfill_old_limit needs its date');

// ---------------- af_state_read ----------------
$db = aft_pdo();
$st = af_state_read($db, [], [], [], 1797249600, '2026-12-14 12:00:00');
same('no_index_tables', $st['code'], 'no tables of the index');
foreach (aft_ddl(AFT_ROOT . '/website/tools/antifake.sql') as $q) $db->exec($q);
same('worker_never_ran', af_state_read($db, [], [], [], 1797249600, '2026-12-14 12:00:00')['code'], 'the worker never ran');
$now = (int) af_unix('2026-12-14 12:00:00');
$set = static function (PDO $db, string $table, array $rows): void {
    foreach ($rows as $k => $v) {
        $db->prepare("DELETE FROM $table WHERE name = ?")->execute([$k]);
        $db->prepare("INSERT INTO $table (name, value, note) VALUES (?, ?, ?)")->execute([$k, is_array($v) ? $v[0] : $v, is_array($v) ? $v[1] : null]);
    }
};
$set($db, 'afx_state', ['src_ok' => 1, 'beat' => $now - 5, 'full_at' => $now - 3600, 'joined' => [2, '1,2'], 'retired' => [0, '']]);
$st = af_state_read($db, [], [], [1, 2], $now, '2026-12-14 12:00:00');
same(['ok', true], [$st['code'], $st['features']['read']], 'ok: the index reads');
same([['old_version', 1], ['old_version', 2]], $st['warnings'], 'servers without a row in af_web_servers (AntiFake 2.1.x, or a row deleted on the way back): old_version, nothing else');
$set($db, 'afx_state', ['src_ok' => [0, 'down'], 'src_error' => [1, 'down']]);
same('down', af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00')['code'], 'the source does not answer the worker');
$set($db, 'afx_state', ['src_ok' => 0, 'src_error' => [1, 'format_unknown'], 'src_format' => 7]);
$st = af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00');
same(['format_unknown', ['format_unknown', 7]], [$st['code'], $st['warnings'][count($st['warnings']) - 1]], 'an unknown format');
$set($db, 'afx_state', ['src_ok' => 1, 'src_error' => [0, null], 'beat' => $now - 600]);
same('worker_down', af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00')['code'], 'no pass for 10 minutes');
$set($db, 'afx_state', ['beat' => $now - 5, 'behind_since' => $now - 300]);
same('index_stale', af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00')['code'], 'behind the source for 5 minutes');
$set($db, 'afx_state', ['behind_since' => 0]);
// audit AM1-06: the first pass or a rebuild still going (full_at 0) is "building", not "up to date"
$set($db, 'afx_state', ['full_at' => 0]);
$st = af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00');
same(['building', false], [$st['code'], $st['features']['read']], 'a worker that has not finished its first pass: building, nothing to read yet');
$set($db, 'afx_state', ['full_at' => $now - 3600]);
// AntiFake 2.2.0: what a server publishes. The features follow website_in_use (the switches in effect), never website
// (what the file says until the next start - AF220-07).
$db->exec("CREATE TABLE af_web_servers (server_id INTEGER PRIMARY KEY, version TEXT NOT NULL DEFAULT '', name TEXT NULL, port INTEGER NOT NULL DEFAULT 0,
    codepage INTEGER NOT NULL DEFAULT 1250, data_format INTEGER NOT NULL DEFAULT 6, started_at TEXT NULL, seen_at TEXT NULL, retention TEXT NOT NULL DEFAULT '',
    shared_gen INTEGER NOT NULL DEFAULT 0, settings_gen INTEGER NOT NULL DEFAULT 0, settings TEXT NULL, status TEXT NULL, seq INTEGER NOT NULL DEFAULT 0)");
$db->exec('CREATE TABLE af_web_shared (name TEXT PRIMARY KEY, value TEXT NOT NULL, admin TEXT NULL, changed_at TEXT NULL, gen INTEGER NOT NULL DEFAULT 0)');
$settings = static fn(array $inUse, array $file, bool $active, string $share, string $visitors) => json_encode(['hash' => 'abc', 'active' => $active, 'warnings' => 0, 'gen' => 3,
    'website' => $file + ['WebState' => 1, 'WebRetentionFloor' => 30], 'website_in_use' => $inUse + ['WebState' => 1, 'WebRetentionFloor' => 30],
    'keys' => [['section' => 'MultiAccounts', 'key' => 'MultiAccountMaxShared', 'type' => 'int', 'value' => $share, 'set' => true, 'def' => '20', 'class' => 'W'],
        ['section' => 'PlayerCommands', 'key' => 'PlayerLastVisitors', 'type' => 'choice', 'value' => $visitors, 'set' => true, 'def' => 'all', 'class' => 'S']],
    'readonly' => [['section' => 'Commands', 'key' => 'PublicCommands', 'value' => '1']]]);
$status = static fn(bool $held, int $gen, int $wanted) => json_encode(['accounts' => 10, 'retention' => ['in_effect' => '', 'hold' => $held ? 'server 2 has not published its limits' : '',
    'hold_server' => 0, 'held' => $held], 'shared' => ['gen' => $gen, 'wanted' => $wanted, 'note' => '']]);
$ins = $db->prepare('INSERT INTO af_web_servers (server_id, version, name, port, codepage, seen_at, shared_gen, settings, status) VALUES (?, ?, ?, ?, 1250, ?, ?, ?, ?)');
$ins->execute([1, '2.2.0', 'Climb', 23073, '2026-12-14 11:59:30', 5, $settings(['WebSettings' => 1, 'WebVerdicts' => 1], ['WebSettings' => 0, 'WebVerdicts' => 0], true, '20', 'all'),
    $status(false, 5, 5)]);
$ins->execute([2, '2.2.0', 'RSCS', 23074, '2026-12-14 11:56:00', 3, $settings(['WebSettings' => 0, 'WebVerdicts' => 0], ['WebSettings' => 1, 'WebVerdicts' => 1], false, '25', 'self'),
    $status(true, 3, 5)]);
$db->exec("INSERT INTO af_web_shared (name, value, gen) VALUES ('MultiAccountMaxShared', '20', 5)");
$st = af_state_read($db, ['servers' => [1 => 1, 2 => 2, 3 => 9]], [], [1, 2, 3, 4], $now, '2026-12-14 12:00:00');
same(['read' => true, 'settings' => true, 'verdicts' => true, 'shared' => false, 'masks' => false], $st['features'],
    'features from website_in_use: server 1 takes settings and decisions; shared needs every server (server 2 has WebSettings 0 in use); masks need every mapped server 2.2.0');
same([true, false, 'Climb', 23073], [$st['servers'][1]['running'], $st['servers'][2]['running'], $st['servers'][1]['name'], $st['servers'][1]['port']], 'running by seen_at (90 s)');
$codes = array_map(static fn(array $w): string => implode(':', array_map('strval', $w)), $st['warnings']);
foreach (['server_offline:2', 'inactive_file:2', 'retention_paused:2:server 2 has not published its limits', 'shared_pending:2',
    'settings_differ:MultiAccountMaxShared', 'map_missing:3:9', 'map_missing:4:4'] as $want) {
    check(in_array($want, $codes, true), "warning $want (" . implode(', ', $codes) . ')');
}
check(!in_array('inactive_file:1', $codes, true) && !in_array('old_version:1', $codes, true), 'no warning for the server that is fine');
same(1, af_scope_of($st['servers'], [1 => 1, 2 => 2], 'PlayerLastVisitors'), 'the reach from the published settings: the strictest (self)');
// the worker's --status: its writer reads the index but not af_web_* - the servers come through the reader
$index = aft_pdo();
foreach (aft_ddl(AFT_ROOT . '/website/tools/antifake.sql') as $q) $index->exec($q);
aft_restore($index, aft_dump($db, ['afx_state', 'afa_state']));
$alone = af_state_read($index, ['servers' => [1 => 1, 2 => 2, 3 => 9]], [], [1, 2, 3, 4], $now, '2026-12-14 12:00:00');
check(in_array(['old_version', 1], $alone['warnings'], true), 'without the exchange the servers look old (what the writer alone would say)');
$split = af_state_read($index, ['servers' => [1 => 1, 2 => 2, 3 => 9]], [], [1, 2, 3, 4], $now, '2026-12-14 12:00:00', $db);
foreach (['code', 'features', 'warnings', 'servers', 'map'] as $k) same($st[$k], $split[$k], "with the exchange on its own connection: the same $k as on one connection");
// audit AM1-08: --status prints the state rows, the cursor of the places (an address) only as "(an address)"
check(preg_match("/'geo_cursor'.{0,80}'\\(an address\\)'/s", (string) file_get_contents(AFT_ROOT . '/website/tools/antifake-worker.php')) === 1,
    '--status never prints the address of the cursor of the places');
// the archive's warnings
$set($db, 'afa_state', ['pause_source' => [1, 'seq went back'], 'pause_clock' => [1, 'x'], 'cut_accounts' => 4, 'full_from' => [20261215, '2026-12-15'],
    'holes' => 2, 'held' => 1, 'stretched' => 3, 'clock_offset' => -400]);
$set($db, 'afx_state', ['source_rewound' => $now - 60, 'failed' => 2]);
$codes = array_map(static fn(array $w): string => implode(':', array_map('strval', $w)), af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00')['warnings']);
foreach (['archive_paused:pause_source,pause_clock', 'archive_gap:4:2026-12-15', 'archive_holes:2', 'archive_held:1', 'archive_stretched:3',
    'source_rewound:' . ($now - 60), 'clock_offset:-400', 'failed_accounts:2'] as $want) {
    check(in_array($want, $codes, true), "warning $want (" . implode(', ', $codes) . ')');
}
$set($db, 'afx_state', ['source_rewound' => $now - 2 * 86400]);
$set($db, 'afa_state', ['clock_offset' => 200]);
$codes = array_map(static fn(array $w): string => $w[0], af_state_read($db, [], [], [], $now, '2026-12-14 12:00:00')['warnings']);
check(!in_array('source_rewound', $codes, true) && !in_array('clock_offset', $codes, true), 'an old rewind and a small offset say nothing');

// ---------------- the forgotten account of Appendix D (2.1.1 by hand): steam NULL, 341 zero bytes ----------------
$e = new AftEnv();
$e->record(1, aft_player('Gone', 'S7654321', 'AAAA0000000000FF', '192.0.2.90', [aft_visit('2026-12-14 10:00:00', 600, '192.0.2.90', 'AAAA0000000000FF')]));
$e->pass();
$e->src->exec("UPDATE af_db_profiles SET data = zeroblob(341), name = '', steam = NULL, computer = '', address = '', last_played = NULL, time_played = 0,
    version = version + 1, seq = 2, updated_by = 0 WHERE id = 1");
$e->meta(['seq' => 2]);
$c = af_index_check_source($e->w);
same([0, 0, 1], [count($c['mismatch']), count($c['unreadable']), $c['empty']], 'check-source: the forgotten row (steam NULL) matches and is empty');
$e->t += 60;
$e->pass();
same([1, '0'], [(int) $e->val('SELECT state FROM afx_accounts WHERE id = 1'), (string) $e->val('SELECT COUNT(*) FROM afa_visits')], 'the index takes it as empty and the archive forgets it');

// ---------------- the web root: Apache serves neither the sample nor a misplaced copy of the panel's file ----------------
check((bool) preg_match('/<FilesMatch "([^"]+)">\s*Require all denied/', (string) file_get_contents(AFT_ROOT . '/website/.htaccess'), $m), '.htaccess has its FilesMatch');
foreach (['antifake.sample.php' => 1, 'antifake.php' => 1, 'AntiFake.PHP' => 1, 'antifake.php~' => 1, 'config.sample.php' => 1, 'index.php' => 0,
    'antifake_view.php' => 0] as $name => $denied) {
    same($denied, preg_match('#' . $m[1] . '#', $name), ".htaccess: $name " . ($denied ? 'denied' : 'served'));
}

echo "antifake config: files, switches, mapping, reach, the worker's settings and af_state codes, features and warnings behave\n";
