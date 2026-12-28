<?php
// E2, decision 0 and PLAN.md 3.5: the switches of the panel reach the background worker as jobs in the database
// (afx_jobs kind 'site'), never through a file of the website: a save makes the job, the worker applies the newest
// valid one and keeps it in afx_state, a malformed or unknown job is refused and logged, the defaults (the public list
// off) hold until the first job, and the worker runs with no access to data_dir at all (a child process under
// open_basedir). The public set follows the list: empty while it is off (also rows an older worker wrote), filled from
// the index when it comes on (a page of accounts a pass, shown only once whole), emptied at once when it goes off -
// also while the source cannot be read - and when the game servers do not allow the list.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';
require_once AFT_ROOT . '/website/lib/antifake_index.php';

// ---------------- the child: the worker under open_basedir, without data_dir ----------------
if (($argv[1] ?? '') === '--child') {
    $dataDir = (string) $argv[2];
    $blocked = @file_get_contents($dataDir . '/antifake.json') === false && !@is_dir($dataDir);
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        throw new ErrorException($msg, 0, $no, $file, $line);
    });
    $e = new AftEnv();
    $e->record(1, aft_player('Child', '', 'C0FFEE0000000009', '192.0.2.90', [aft_visit('2026-12-14 10:00:00', 600, '192.0.2.90', 'C0FFEE0000000009')]));
    $e->site(['pub_visitors' => true, 'pub_unknown_ok' => true, 'index_seconds' => 9]);
    $r = $e->pass();
    echo json_encode(['blocked' => $blocked, 'basedir' => ini_get('open_basedir') !== '', 'status' => $r['status'], 'site' => $e->w->site,
        'public' => (int) $e->val('SELECT COUNT(*) FROM zs_afpub_accounts')]), "\n";
    exit(0);
}

function is_admin(): bool { return $GLOBALS['admin'] ?? true; }
function admin_name(): string { return 'Admin1'; }
function write_site_file(string $name, string $data): void { $GLOBALS['files'][$name] = $data; }

$vis = static fn(string $at, int $s = 600, string $ip = '192.0.2.10', string $hw = 'A1B2C3D4E5F60718'): array => aft_visit($at, $s, $ip, $hw);
$on = ['pub_visitors' => true, 'pub_unknown_ok' => true];
$log = [];
$listen = static function (AftEnv $e) use (&$log): void {
    $e->w->say = static function (string $line) use (&$log): void {
        $log[] = $line;
    };
};
$pub = static fn(AftEnv $e): array => [(int) $e->val('SELECT COUNT(*) FROM zs_afpub_accounts'), (int) $e->val('SELECT COUNT(*) FROM zs_afpub_visits'),
    (int) $e->val('SELECT COUNT(*) FROM zs_afpub_profiles')];
$shown = static fn(AftEnv $e): int => (int) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'visitors'");

// ---------------- a save makes the job ----------------
$e = new AftEnv();
$GLOBALS['files'] = [];
same('sent', af_site_save(['pub_visitors' => 'yes', 'pub_unknown_ok' => true, 'visitors_rows' => 50, 'reveal_minutes' => 15,
    'privacy_contact' => 'admin@example.org', 'map' => [[1, 1]]], $e->dst), 'a save of the switches sends their part to the worker');
$file = json_decode($GLOBALS['files']['antifake.json'], true);
same([15, 'admin@example.org'], [$file['reveal_minutes'], $file['privacy_contact']], 'the panel keeps every switch in its own file');
$jobs = $e->rows("SELECT kind, admin, payload, done_at FROM afx_jobs");
same(1, count($jobs), 'one job');
same(['site', 'Admin1', null], [$jobs[0]['kind'], $jobs[0]['admin'], $jobs[0]['done_at']], 'kind site, the admin, waiting');
$payload = json_decode($jobs[0]['payload'], true);
same(AF_WORKER_SITE_KEYS, array_keys($payload), 'the job carries the worker\'s keys only (no contact, no panel switch)');
same([true, true, 50, [[1, 1]]], [$payload['pub_visitors'], $payload['pub_unknown_ok'], $payload['visitors_rows'], $payload['map']], 'with their values');
$GLOBALS['admin'] = false;
try {
    af_site_save(['pub_visitors' => true], $e->dst);
    check(false, 'a save without an admin is refused');
} catch (AfRefusal $x) {
    same('1', (string) $e->val('SELECT COUNT(*) FROM afx_jobs'), 'a save without an admin is refused and makes no job');
}
$GLOBALS['admin'] = true;

// ---------------- the worker applies it ----------------
$listen($e);
$e->record(1, aft_player('Kowal', 'S1234567', 'A1B2C3D4E5F60718', '192.0.2.10', [$vis('2026-12-14 10:00:00')]));
$e->pass();
$job = $e->rows('SELECT id, done_at, result FROM afx_jobs')[0];
check($job['done_at'] !== null, 'the job is done');
same('done: applied', $job['result'], 'its answer');
same([1, 1, 50, (int) $job['id']], [$e->xstate('site_pub_visitors'), $e->xstate('site_pub_unknown_ok'), $e->xstate('site_visitors_rows'), $e->xstate('site_job')],
    'the applied switches are kept in afx_state');
same(af_site_worker_hash($payload), (string) $e->val("SELECT note FROM afx_state WHERE name = 'site_job'"), 'with the fingerprint the panel compares');
same('1:1', (string) $e->val("SELECT note FROM afx_state WHERE name = 'site_map'"), 'the map in one row');
same($payload, $e->w->site, 'the pass works with them');
same($payload, af_site_applied($e->w), 'and reads them back the same');
same([1, 1, 0], $pub($e), 'the list is on: the public set holds the account');
same(1, $shown($e), 'and the state shows it');
$st = af_state_read($e->dst, [], af_site_clean($payload + ['reveal_minutes' => 15]), [1], $e->t, null, $e->src);
check(!in_array(['site_pending'], $st['warnings'], true), 'the panel sees its switches applied');
$st = af_state_read($e->dst, [], af_site_clean(['pub_visitors' => false]), [1], $e->t, null, $e->src);
check(in_array(['site_pending'], $st['warnings'], true), 'switches the worker does not have and no job waiting: site_pending');
same([], preg_grep('/refused/', $log), 'nothing refused');
same(['the list of last visitors is on: the public set is filled from the index'], $log, 'the log says the set was filled');

// ---------------- the newest valid job wins, the older one is superseded ----------------
$a = $e->site($on + ['visitors_rows' => 60]);
$b = $e->site($on + ['visitors_rows' => 70]);
$st = af_state_read($e->dst, [], af_site_clean($on + ['visitors_rows' => 70]), [1], $e->t, null, $e->src);
check(!in_array(['site_pending'], $st['warnings'], true), 'a job waiting: no warning yet');
$e->pass();
same('superseded by #' . $b, (string) $e->val('SELECT result FROM afx_jobs WHERE id = ?', [$a]), 'the older job is superseded');
same('done: applied', (string) $e->val('SELECT result FROM afx_jobs WHERE id = ?', [$b]), 'the newer one applied');
same(70, $e->xstate('site_visitors_rows'), 'its value');

// ---------------- malformed and unknown jobs are refused and logged ----------------
$good = af_site_worker_part($on + ['visitors_rows' => 70]);
$bad = [
    'no switches' => null,
    'not an object of switches' => 'not json',
    'not an object of switches ' => '[true, false]',
    'unknown key reveal_minutes' => json_encode($good + ['reveal_minutes' => 5]),
    'missing key links_minutes' => json_encode(array_diff_key($good, ['links_minutes' => 1])),
    'bad value of visitors_rows' => json_encode(['visitors_rows' => 5000] + $good),
    'bad value of pub_visitors' => json_encode(['pub_visitors' => 'yes'] + $good),
    'bad value of index_seconds' => json_encode(['index_seconds' => 5.5] + $good),
    'bad value of map' => json_encode(['map' => [[1, 1], [2, 1]]] + $good),
    'bad value of map ' => json_encode(['map' => [[2, 2], [1, 1]]] + $good),
    'too long' => json_encode($good + ['x' => str_repeat('a', 5000)]),
];
$ids = [];
$ins = $e->dst->prepare("INSERT INTO afx_jobs (kind, admin, created_at, payload) VALUES ('site', 'x', CURRENT_TIMESTAMP, ?)");
foreach ($bad as $why => $p) {
    $ins->execute([$p]);
    $ids[trim($why)][] = (int) $e->dst->lastInsertId();
}
$e->dst->exec("INSERT INTO afx_jobs (kind, admin, created_at) VALUES ('bogus', 'x', CURRENT_TIMESTAMP)");
$bogus = (int) $e->dst->lastInsertId();
$log = [];
$e->pass();
foreach ($ids as $why => $list) {
    foreach ($list as $id) {
        same('refused: ' . $why, (string) $e->val('SELECT result FROM afx_jobs WHERE id = ?', [$id]), "a job is refused: $why");
        check((bool) preg_grep('/^job #' . $id . ' \(switches of the site\) refused: ' . preg_quote($why, '/') . '$/', $log), "and logged: $why");
    }
}
same('refused: unknown job', (string) $e->val('SELECT result FROM afx_jobs WHERE id = ?', [$bogus]), 'a job of an unknown kind is refused');
check((bool) preg_grep('/^job #' . $bogus . ' \(bogus\) refused: unknown job$/', $log), 'and logged');
same('0', (string) $e->val('SELECT COUNT(*) FROM afx_jobs WHERE done_at IS NULL'), 'no job is left waiting');
same([70, 1], [$e->xstate('site_visitors_rows'), $e->xstate('site_pub_visitors')], 'a refused job changes nothing: the last applied switches stay');

// ---------------- the defaults until the first job; rows an older worker wrote ----------------
$e = new AftEnv();
$log = [];
$listen($e);
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES (1, 10, 'Kowal', '" . af_steam_forms('S1234567')[1] . "', NULL)");
$e->record(1, aft_player('Kowal', 'S1234567', 'A1B2C3D4E5F60718', '192.0.2.10', [$vis('2026-12-14 10:00:00'), $vis('2026-12-14 11:00:00')]));
$e->record(2, aft_player('Zenek', '', 'A1B2C3D4E5F60719', '192.0.2.11', [$vis('2026-12-14 09:00:00', 300, '192.0.2.11', 'A1B2C3D4E5F60719')]));
// what a worker of E1 left with the list off (TEST-14 on the VPS: 205 accounts, 308 visits)
$e->dst->exec("INSERT INTO zs_afpub_accounts (account_id, name, last_visit, updated_at) VALUES (1, 'Kowal', '2026-12-14 11:00:00', '2026-12-14 11:00:00'), (9, 'Gone', NULL, '2026-12-14 11:00:00')");
$e->dst->exec("INSERT INTO zs_afpub_visits (account_id, pos, started, seconds, servers) VALUES (1, 0, '2026-12-14 10:00:00', 600, 0), (9, 0, '2026-12-01 10:00:00', 60, 0)");
$e->dst->exec("INSERT INTO zs_afpub_profiles (account_id, server_id, profile_id, how) VALUES (1, 1, 10, 1)");
$e->dst->exec("INSERT INTO zs_afpub_state (name, value) VALUES ('visitors', 1)");
$r = $e->pass();
same(af_site_worker_part([]), $e->w->site, 'no job yet: the defaults');
same(false, $e->w->site['pub_visitors'], 'the public list off');
same([0, 0, 0], $pub($e), 'the list off: the public set holds no account, visit or profile - also none an older worker left');
same(0, $shown($e), 'and the state says the list is not shown');
check((bool) preg_grep('/^the list of last visitors is off: 5 row\(s\) of the public set removed$/', $log), 'the clean-up is logged');
same(['arch_days', 'clock_known', 'clock_offset', 'day_days', 'map', 'own', 'ready', 'rows', 'server_masks', 'updated', 'visitors'], array_column($e->rows('SELECT name FROM zs_afpub_state ORDER BY name'), 'name'),
    'what the public database still holds: the numbers of zs_afpub_state');
same(0, $e->pass()['writes'], 'a second pass writes nothing');
$v = af_index_verify($e->w);
same(0, $v['differences'], 'verify: no difference with the list off');

// ---------------- how long the game keeps addresses and visits, for the page of the privacy policy ----------------
$kept = static fn(): array => array_column($e->rows("SELECT name, value FROM zs_afpub_state WHERE name IN ('address_days', 'visit_days') ORDER BY name"), 'value', 'name');
$state = static function (array $servers) use ($e, $kept): array {
    $e->src->exec('DELETE FROM af_web_servers');
    foreach ($servers as $id => $keep) $e->src->exec("INSERT INTO af_web_servers (server_id, version, retention) VALUES ($id, '2.2.0', '$keep')");
    $e->pass();
    return array_map('intval', $kept());
};
same(['address_days' => 180, 'visit_days' => 365], $state([1 => 'AddressDays=180;VisitKeepDays=365']), 'the periods a server states');
same(['address_days' => 200, 'visit_days' => 0], $state([1 => 'AddressDays=180;VisitKeepDays=365', 2 => 'AddressDays=200;VisitKeepDays=0']), 'of two servers the longer one, no limit above all');
same(['address_days' => 90], $state([1 => 'AddressDays=90']), 'a period nobody states any more goes');
same([], $state([]), 'and so does the last one');

// ---------------- the list comes on: filled from the index, a page a pass, shown once whole ----------------
for ($id = 3; $id <= 5; $id++) $e->record($id, aft_player("P$id", '', sprintf('HW%014d', $id), '198.51.100.' . $id, [$vis('2026-12-10 10:00:00', 300, '198.51.100.' . $id, sprintf('HW%014d', $id))]));
$e->pass();
same([0, 0, 0], $pub($e), 'accounts indexed with the list off leave nothing in the public set');
$e->w->pubFillPage = 2;
$e->site($on);
$e->pass();
same([2, 3, 1], $pub($e), 'the list on: the first page of the fill (accounts 1 and 2, their visits and links)');
same(0, $shown($e), 'not shown while the set is not whole');
$e->pass();
same(0, $shown($e), 'the second page');
$e->pass();
same([5, 6, 1], $pub($e), 'the whole set after three pages');
same(1, $shown($e), 'shown once whole');
same($e->rows('SELECT id AS account_id, name, last_visit FROM afx_accounts WHERE state = 0 ORDER BY id'),
    $e->rows('SELECT account_id, name, last_visit FROM zs_afpub_accounts ORDER BY account_id'), 'the accounts are the index\'s good accounts');
same($e->rows('SELECT account_id, pos, started, seconds, servers FROM afx_visits ORDER BY account_id, pos'),
    $e->rows('SELECT account_id, pos, started, seconds, servers FROM zs_afpub_visits ORDER BY account_id, pos'), 'the visits carry times and servers only');
same($e->rows('SELECT account_id, server_id, profile_id, how FROM afx_profiles ORDER BY account_id'),
    $e->rows('SELECT account_id, server_id, profile_id, how FROM zs_afpub_profiles ORDER BY account_id'), 'the links to profiles');
same(0, $e->pass()['writes'], 'a pass over a whole set writes nothing');
same(0, af_index_verify($e->w)['differences'], 'verify: no difference with the list on');
$e->t += 60;
$e->record(2, aft_player('Zenek2', '', 'A1B2C3D4E5F60719', '192.0.2.11', [$vis('2026-12-14 09:00:00', 300, '192.0.2.11', 'A1B2C3D4E5F60719')]));
$e->pass();
same('Zenek2', (string) $e->val('SELECT name FROM zs_afpub_accounts WHERE account_id = 2'), 'a whole set follows the accounts as before');

// ---------------- the game servers do not allow the list ----------------
$e->src->exec("INSERT INTO af_web_servers (server_id, version, settings) VALUES (1, '2.2.0', '"
    . json_encode(['keys' => [['key' => 'PlayerLastVisitors', 'value' => 'self'], ['key' => 'PublicCommands', 'value' => '1']]]) . "')");
$e->pass();
same([0, 0, 0], $pub($e), 'PlayerLastVisitors = self on a mapped server: the set is emptied though the switch is on');
same(0, $shown($e), 'not shown');
$e->src->exec("UPDATE af_web_servers SET settings = '" . json_encode(['keys' => [['key' => 'PlayerLastVisitors', 'value' => 'all'],
    ['key' => 'PublicCommands', 'value' => '1']]]) . "'");
$e->w->pubFillPage = 2000;
$e->pass();
same([5, 6, 1], $pub($e), 'PlayerLastVisitors = all: filled again');
same(1, $shown($e), 'shown');

// ---------------- off at once, even while the source cannot be read ----------------
$e->src->exec('ALTER TABLE af_db_meta RENAME TO af_db_meta_gone');
$e->site(['pub_visitors' => false]);
$r = $e->pass();
check($r['status'] !== 'ok', 'the source cannot be read (' . $r['status'] . ')');
same([0, 0, 0], $pub($e), 'the list off: the set is emptied at once');
same(0, $shown($e), 'and not shown');
$e->src->exec('ALTER TABLE af_db_meta_gone RENAME TO af_db_meta');

// ---------------- the worker needs no access to data_dir ----------------
foreach (['website/tools/antifake-worker.php', 'website/lib/antifake_index.php', 'website/lib/antifake_check.php', 'website/lib/antifake_archive.php', 'website/lib/antifake_codec.php',
    'website/lib/antifake_similarity.php'] as $f) {
    // the code without its comments (they may say what the worker does not do)
    $src = implode('', array_map(static fn($t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
        token_get_all((string) file_get_contents(AFT_ROOT . '/' . $f))));
    check(!preg_match('/site_state_path|data_dir|antifake\.json|site_file|read_json_file|af_site_settings/', $src), "$f names no file of the website");
}
$data = sys_get_temp_dir() . '/zs-af-data-' . bin2hex(random_bytes(4));
mkdir($data);
file_put_contents($data . '/antifake.json', json_encode(['pub_visitors' => false, 'index_seconds' => 60]));
$root = realpath(AFT_ROOT);
$basedir = implode(PATH_SEPARATOR, [$root . DIRECTORY_SEPARATOR . 'website' . DIRECTORY_SEPARATOR . 'lib', $root . DIRECTORY_SEPARATOR . 'website'
    . DIRECTORY_SEPARATOR . 'tools', $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'website']);
$p = proc_open([PHP_BINARY, '-d', 'open_basedir="' . $basedir . '"', '-d', 'xdebug.mode=off', __FILE__, '--child', $data], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
$code = proc_close($p);
unlink($data . '/antifake.json');
rmdir($data);
same(0, $code, 'the worker\'s pass runs under open_basedir without data_dir' . ($err !== '' ? ' (' . trim($err) . ')' : ''));
$child = json_decode(trim($out), true);
same(true, $child['basedir'] && $child['blocked'], 'the child could not read data_dir at all');
same(['ok', true, 9, 1], [$child['status'], $child['site']['pub_visitors'], $child['site']['index_seconds'], $child['public']],
    'and still applied the switches of the job (the list on, its clock)');


// the journal after audit_days (WWW-12, PLAN.md 7.11): the daily part of a pass removes the entries older than the
// value the worker applied from the panel's job; the newer ones stay
$e = new AftEnv(['servers' => [1 => 1]], '2026-12-14 20:00:00');
$e->site(['audit_days' => 90]);
$e->pass();
same(90, $e->xstate('site_audit_days'), 'the worker applied audit_days 90');
foreach ([400, 91, 89, 1] as $d) {
    $e->dst->exec('INSERT INTO afx_audit (at_time, actor_type, actor_name, action) VALUES (' . ($e->t - $d * 86400) . ", 'admin', 'aft-journal', 'reveal')");
}
$e->pass(['daily' => true]);
$left = array_map(static fn(array $r): int => intdiv($e->t - (int) $r['at_time'], 86400),
    $e->rows("SELECT at_time FROM afx_audit WHERE actor_name = 'aft-journal' ORDER BY at_time"));
same([89, 1], $left, 'the daily pass keeps the journal of the last 90 days');
echo "antifake switches: a save makes a job, the worker applies the newest valid one and refuses and logs the rest, the journal kept for audit_days, defaults until then, no access to data_dir; the public set follows the list\n";
