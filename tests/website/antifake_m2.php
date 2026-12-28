<?php
// php tests/website/antifake_m2.php: 7.11.0 (M2 of the AntiFake integration; TEST-04 for the settings, the part of
// TEST-09 points 5-6 that needs no game server, the questions of the audit of M1). (1) the 33 keys of appendix A and
// their checks: type, range, the floor of the shared values; (2) the shared values blocked in every state of the servers;
// (3) the changes and the lines of a request, the cross rules, a smaller value with its "I understand"; (4) the requests
// in af_web_requests (settings, shared, verdict, retire) and the answers of AntiFake in the page's language; (5) the
// decision buttons; (6) the groups (WWW-24) and the Days of one server (WWW-50); (7) "My AntiFake data" (WWW-32): the
// worker answers only for accounts linked by Steam, with the parts the game allows, addresses masked, journaled; the
// page never opens AntiFake; (8) the map of the servers for the public list (Q-A3); (9) the second consent of a shorter
// archive has its own reason and says what it removes (Q-A1); (10) the worker's words in the page's language (7.10.1
// notes), the checkbox of a long label (Q-A4); (11) the version. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

$GLOBALS['aft_admin'] = true;
function is_admin(): bool
{
    return $GLOBALS['aft_admin'];
}
function admin_name(): string
{
    return 'Te st<admin>';
}
function cfg(string $k, $d = null)
{
    return $k === 'servers' ? [1 => 'Climb', 2 => 'RSCS', 3 => 'Third'] : $d;
}
function read_json_file(string $p): array
{
    return [];
}
function site_state_path(string $f): string
{
    return $f;
}
function page_error(int $code, string $text): void
{
}
function all_servers_view(): bool
{
    return false;
}
function server_scope_param(): string
{
    return '1';
}
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="t">';
}
function site_icon(string $key): string
{
    return '';
}
function admin_reauth_guard(bool $required = true, string $for = ''): string
{
    return '<input type="password" name="pass">';
}
const ZS_ROOT = AFT_ROOT . '/website';
require_once AFT_ROOT . '/website/lib/util.php';
require_once AFT_ROOT . '/website/lib/lang.php';
require_once AFT_ROOT . '/website/lib/antifake.php';
require_once AFT_ROOT . '/website/lib/antifake_query.php';
preg_match('/^const AF_ADMIN_PAGES = \[([^\]]*)\];/m', (string) file_get_contents(AFT_ROOT . '/website/pages/admin.php'), $pm);
preg_match_all("/'([a-z]+)'/", $pm[1] ?? '', $pl);
define('AF_ADMIN_PAGES', $pl[1]);
require_once AFT_ROOT . '/website/pages/antifake.php';
$lang = static function (string $l): void {
    $GLOBALS['ZS_LANG'] = $l;
};
$all = site_translations();
$code = static function (string $file): string {
    $out = '';
    foreach (token_get_all((string) file_get_contents(AFT_ROOT . '/website/' . $file)) as $tk) $out .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $tk[1]) : $tk;
    return $out;
};

// ---------------- (1) the keys ----------------
same(33, count(AF_SET), 'the 33 keys of appendix A');
$w = array_keys(array_filter(AF_SET, static fn(array $m): bool => $m[4] === 'W'));
same(['Retention.AddressDays', 'Retention.MaxAddresses', 'Retention.NameDays', 'Retention.HwidDays', 'Visits.VisitKeepDays', 'Visits.VisitKeepCount', 'Geo.GeoKeepDays'], $w,
    'the seven shared keys are the limits of keeping (RET_KEYS of AntiFake)');
foreach (AF_SET as $name => [$type, $min, $max, $def, $class, $group]) {
    check(af_set_valid($name, $def, $norm, $why) && $norm === $def, "$name: its default $def is valid");
    check(in_array($group, AF_SET_GROUPS, true), "$name: a group of the page");
    foreach (['en', 'pl'] as $l) {
        foreach (['k', 'd'] as $part) check(($all[$l]['af_set_' . $part . '_' . strtolower(str_replace('.', '_', $name))] ?? '') !== '', "$name: its $part word in $l");
    }
    check($all['en']['af_set_d_' . strtolower(str_replace('.', '_', $name))] !== $all['pl']['af_set_d_' . strtolower(str_replace('.', '_', $name))], "$name: described in Polish, not copied");
}
$valid = static function (string $name, string $v, int $floor = 30): ?string {
    af_set_valid($name, $v, $norm, $why, $floor);
    return $norm;
};
same(['180', '0', '30', null, null, null, '180'], [$valid('Retention.AddressDays', '180'), $valid('Retention.AddressDays', '0'), $valid('Retention.AddressDays', '30'),
    $valid('Retention.AddressDays', '29'), $valid('Retention.AddressDays', '3651'), $valid('Retention.AddressDays', '1e3'), $valid('Retention.AddressDays', ' 180 ')],
    'days of a shared key: 0 or at least the floor, within the range, digits only');
same([null, '60'], [$valid('Visits.VisitKeepDays', '45', 60), $valid('Visits.VisitKeepDays', '60', 60)], 'the floor of the servers (WebRetentionFloor = 60)');
same(['0', null, '10', '200', null], [$valid('Visits.VisitKeepCount', '0'), $valid('Visits.VisitKeepCount', '9'), $valid('Visits.VisitKeepCount', '10'),
    $valid('Visits.VisitKeepCount', '200'), $valid('Visits.VisitKeepCount', '201')], 'counters: 0 or at least 10');
same(['1', '0', '1', null], [$valid('Geo.Enabled', 'yes'), $valid('Geo.Enabled', 'off'), $valid('Geo.Enabled', 'TRUE'), $valid('Geo.Enabled', 'maybe')], 'on and off as AntiFake reads them');
same(['all', 'self', 'off', null], [$valid('PlayerCommands.PlayerMulti', '2'), $valid('PlayerCommands.PlayerMulti', 'Self'), $valid('PlayerCommands.PlayerMulti', 'off'),
    $valid('PlayerCommands.PlayerMulti', 'everyone')], 'the reach of a player key: off, self, all (or 0, 1, 2)');
same([null, '10', '9'], [$valid('Visits.LastVisitsRows', '9'), $valid('Visits.LastVisitsRows', '10'), $valid('Visits.VisitCooldownMinutes', '9')], 'a server key has its range, no floor');
same(null, $valid('Engine.Engine', 'mysql'), 'a key outside the list is refused');
same([PHP_INT_MAX, 200, 50], [af_set_keeps('Visits.VisitKeepDays', '0'), af_set_keeps('Visits.VisitKeepCount', '0'), af_set_keeps('Visits.VisitKeepCount', '50')],
    '0 keeps the most; VisitKeepCount 0 means 200');

// ---------------- (2) the shared values blocked in every state of the servers ----------------
$keys = static function (array $v = []): array {
    $out = [];
    foreach (AF_SET as $name => $m) $out[$name] = ['value' => $v[$name] ?? $m[3], 'set' => isset($v[$name]), 'def' => $m[3], 'floor' => null];
    return $out;
};
$srv = static fn(int $id, array $o = []): array => $o + ['id' => $id, 'joined' => true, 'retired' => false, 'published' => true, 'modern' => true, 'running' => true,
    'website_in_use' => ['WebState' => 1, 'WebSettings' => 1, 'WebVerdicts' => 1, 'WebRetentionFloor' => 30], 'website_file' => ['WebSettings' => 1], 'hash' => str_repeat('ab', 20),
    'keys' => $keys(), 'readonly' => [], 'label' => 'S' . $id, 'name' => 'S' . $id, 'floor' => 30, 'version' => '2.2.0', 'seen_age' => 5, 'shared_gen' => 1, 'shared_wanted' => 1,
    'effect' => [], 'held' => false, 'hold' => '', 'port' => 0, 'codepage' => 1250, 'settings' => [], 'website' => [], 'active_file' => '', 'shared_keys' => []];
same([], af_set_shared_block([1 => $srv(1), 2 => $srv(2)]), 'two running servers of 2.2.0 with WebSettings = 1: open');
same([2 => 'old'], af_set_shared_block([1 => $srv(1), 2 => $srv(2, ['modern' => false, 'version' => '2.1.1'])]), 'one server of AntiFake 2.1.1: blocked by it');
same([2 => 'offline'], af_set_shared_block([1 => $srv(1), 2 => $srv(2, ['running' => false, 'seen_age' => 900])]), 'one server that does not answer: blocked');
same([1 => 'web_off'], af_set_shared_block([1 => $srv(1, ['website_in_use' => ['WebSettings' => 0], 'website_file' => ['WebSettings' => 0]]), 2 => $srv(2)]), 'WebSettings = 0: blocked');
same([1 => 'web_restart'], af_set_shared_block([1 => $srv(1, ['website_in_use' => ['WebSettings' => 0], 'website_file' => ['WebSettings' => 1]]), 2 => $srv(2)]),
    'the file says 1, the running server 0 (AF220-07: what is in use counts): blocked until a restart');
same([2 => 'unpublished'], af_set_shared_block([1 => $srv(1), 2 => $srv(2, ['published' => false, 'modern' => false])]), 'a joined server that published nothing: blocked');
same([], af_set_shared_block([1 => $srv(1), 2 => $srv(2, ['retired' => true, 'running' => false]), 3 => $srv(3, ['joined' => false, 'modern' => false])]),
    'a retired server and one that never joined do not block');
same([0 => 'none'], af_set_shared_block([]), 'no server at all: blocked');
same(['', 'retired', 'old', 'offline', 'no_file'], [af_set_server_why($srv(1)), af_set_server_why($srv(1, ['retired' => true])), af_set_server_why($srv(1, ['modern' => false])),
    af_set_server_why($srv(1, ['running' => false])), af_set_server_why($srv(1, ['hash' => '']))], 'why a server takes no change of its own settings');
same(60, af_set_floor([1 => $srv(1, ['floor' => 60]), 2 => $srv(2)]), 'the floor of the shared values: the highest of the servers');

// a key only the file can change, with words where its name alone says too little
foreach (['en' => 'after the month ended', 'pl' => 'od końca miesiąca'] as $l => $words) {
    $lang($l);
    ob_start();
    af_set_card_readonly([1 => $srv(1, ['readonly' => ['Diagnostics.LogKeepDays' => ['secret' => false, 'value' => '90'], 'Engine.Engine' => ['secret' => false, 'value' => 'mysql']]])]);
    $card = (string) ob_get_clean();
    check(str_contains($card, '<code>Diagnostics.LogKeepDays</code></dt><dd>90 ') && str_contains($card, $words) && str_contains($card, '<code>Engine.Engine</code></dt><dd>mysql</dd>'),
        "LogKeepDays is explained ($l), a key without words is shown as before");
}
$lang('en');

// ---------------- (3) the changes, the lines of a request, the cross rules ----------------
$posted = static fn(array $values = [], array $defaults = [], array $forget = [], array $shown = []): array => ['values' => $values, 'defaults' => array_fill_keys($defaults, true),
    'forget' => array_fill_keys($forget, true), 'shown' => $shown];
$one = [1 => $srv(1, ['keys' => $keys(['Visits.LastVisitsRows' => '500']), 'label' => 'Climb'])];
[$ch, $err, $warn] = af_set_server_changes($one, $posted(['Visits.LastVisitsRows' => '501', 'Retention.AddressDays' => '90']), []);
same([1 => ['Visits.LastVisitsRows=501']], array_map(static fn(array $l): array => array_column($l, 'line'), $ch), 'LastVisitsRows 500 -> 501: one line; a shared key is not a key of a server');
[$ch] = af_set_server_changes($one, $posted([], ['Visits.LastVisitsRows', 'Geo.Enabled']), []);
same([1 => ['Visits.LastVisitsRows']], array_map(static fn(array $l): array => array_column($l, 'line'), $ch), 'back to the default: the key alone, only where the file has it');
[$ch, $err] = af_set_server_changes($one, $posted(['Visits.LastVisitsRows' => '9']), []);
check(!$ch && isset($err['Visits.LastVisitsRows']) && str_contains($err['Visits.LastVisitsRows'], af_set_label('Visits.LastVisitsRows')), 'a value out of range: an error naming the setting');
$two = [1 => $srv(1, ['keys' => $keys(['Visits.LastVisitsRows' => '500'])]), 2 => $srv(2, ['keys' => $keys(['Visits.LastVisitsRows' => '300'])])];
[$ch] = af_set_server_changes($two, $posted(['Visits.LastVisitsRows' => '500', 'Geo.RefreshDays' => '90'], [], [], ['Visits.LastVisitsRows' => '500', 'Geo.RefreshDays' => '90']), []);
same([], $ch, 'every server at once: fields the admin did not touch change nothing, even where the servers differ');
[$ch] = af_set_server_changes($two, $posted(['Visits.LastVisitsRows' => '400'], [], [], ['Visits.LastVisitsRows' => '500']), []);
same([1 => ['Visits.LastVisitsRows=400'], 2 => ['Visits.LastVisitsRows=400']], array_map(static fn(array $l): array => array_column($l, 'line'), $ch), 'an edited field goes to every server');
[, , $warn] = af_set_server_changes($one, $posted(['Visits.VisitCooldownMinutes' => '0', 'PlayerCommands.PlayerMulti' => 'all', 'Geo.RefreshDays' => '400']),
    ['Geo.GeoKeepDays' => ['effect' => '365']]);
same(['af_set_warn_cooldown', 'af_set_warn_geo_refresh', 'af_set_warn_players'], (static function (array $x): array { sort($x); return $x; })(array_column($warn, 0)), 'the cross rules of 5.5 for a server: cooldown 0, wider player keys, GeoKeepDays <= RefreshDays');
$shared = static function (array $effect, array $desired = []): array {
    $out = [];
    foreach (AF_SET as $name => $m) {
        if ($m[4] !== 'W') continue;
        $out[$name] = ['desired' => isset($desired[$name]) ? ['value' => $desired[$name], 'admin' => 'web:a', 'changed_at' => '2026-12-15 10:00:00', 'gen' => 1] : null,
            'files' => [1 => $effect[$name] ?? $m[3]], 'effect' => $effect[$name] ?? $m[3], 'differ' => false];
    }
    return $out;
};
$now = $shared([]);
$shown = array_map(static fn(array $s): string => (string) $s['effect'], $now);
[$ch] = af_set_shared_changes($now, $posted($shown, [], [], $shown), 30, false);
same([], $ch, 'no desired state, the form as shown, no "set the shared values": nothing to send');
[$ch, $err] = af_set_shared_changes($now, $posted($shown, [], [], $shown), 30, true);
same(['Retention.AddressDays=180', 'Retention.MaxAddresses=50', 'Retention.NameDays=0', 'Retention.HwidDays=0', 'Visits.VisitKeepDays=365', 'Visits.VisitKeepCount=50', 'Geo.GeoKeepDays=365'],
    array_column($ch, 'line'), '"Share all these values" with the values in effect: every key, no change of the data');
check(!array_filter(array_column($ch, 'less')) && !$err, 'and none of them keeps less');
$set = $shared([], array_map('strval', $shown));
[$ch, , $warn] = af_set_shared_changes($set, $posted(['Visits.VisitKeepDays' => '180', 'Visits.VisitKeepCount' => '0', 'Retention.AddressDays' => '0'], [], ['Retention.HwidDays']), 30, false);
same([['Retention.AddressDays=0', false], ['Retention.HwidDays', true], ['Visits.VisitKeepDays=180', true], ['Visits.VisitKeepCount=0', false]],
    array_map(static fn(array $c): array => [$c['forget'] ? $c['name'] : $c['line'], $c['forget'] || $c['less']], $ch), 'shorter visits keep less; 0 keeps more; a forgotten key');
same('forget=Retention.HwidDays', $ch[1]['line'], 'a forgotten shared value is the line forget=Section.Key');
[$ch, $err] = af_set_shared_changes($set, $posted(['Visits.VisitKeepDays' => '45']), 60, false);
check(!$ch && str_contains($err['Visits.VisitKeepDays'] ?? '', '60'), 'under the floor of the servers: refused before it is sent');
[, , $warn] = af_set_shared_changes($set, $posted(['Geo.GeoKeepDays' => '60', 'Retention.MaxAddresses' => '20']), 30, false,
    [1 => $srv(1, ['keys' => $keys(['Geo.RefreshDays' => '90'])])]);
same(['af_set_warn_geo_refresh', 'af_set_warn_geo_address', 'af_set_hint_max_addresses'], array_column($warn, 0), 'the cross rules of 5.5 for the shared values');
check(af_set_digest([1 => [['line' => 'a=1']]]) !== af_set_digest([1 => [['line' => 'a=2']]]) && af_set_digest([['line' => 'x']]) === af_set_digest([['line' => 'x']]),
    'the review digest follows the lines');

// ---------------- (4) the requests and the answers ----------------
$db = aft_pdo();
foreach (aft_ddl(AFT_ROOT . '/website/tools/antifake.sql') as $s) $db->exec($s);
$db->exec("CREATE TABLE af_web_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER NOT NULL, kind TEXT NOT NULL, batch TEXT NULL, admin TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, file_hash TEXT NOT NULL DEFAULT '', payload TEXT NULL, taken_by INTEGER NOT NULL DEFAULT 0, applied_at TEXT NULL,
    result TEXT NULL, changes TEXT NULL)");
$db->exec("CREATE TABLE af_web_shared (name TEXT PRIMARY KEY, value TEXT NOT NULL, admin TEXT NULL, changed_at TEXT NULL, gen INTEGER NOT NULL DEFAULT 0)");
af_db($db);
foreach ([[1, 'Alpha'], [2, 'Beta'], [3, 'Gamma'], [4, 'Delta'], [5, 'Eps'], [6, 'Zeta'], [7, 'Eta']] as [$id, $n]) {
    $db->prepare("INSERT INTO afx_accounts (id, name, name_plain, state, indexed_at) VALUES (?, ?, ?, 0, CURRENT_TIMESTAMP)")->execute([$id, $n, strtolower($n)]);
}
// audit M2 (AM2-02): every change is an entry of its own (each server of a batch, a second decision, a switch on and
// off again); the same view twice within AF_AUDIT_MERGE is still one
$audits = static fn(): int => (int) $db->query('SELECT COUNT(*) FROM afx_audit')->fetchColumn();
$before = $audits();
af_audit('settings', null, '', '', 'server 1: Visits.LastVisitsRows=400');
af_audit('settings', null, '', '', 'server 2: Visits.LastVisitsRows=400');
af_audit('verdict', 1, '', '', '#0 #1: same');
af_audit('verdict', 1, '', '', '#0 #2: family');
af_audit('site', null, '', '', 'own_view=1');
af_audit('site', null, '', '', 'own_view=0');
af_audit('shared', null, '', '', 'Visits.VisitKeepDays=300');
af_audit('shared', null, '', '', 'Visits.VisitKeepDays=365');
same(8, $audits() - $before, 'eight changes, eight entries of the journal');
af_audit('search', null, 'name', 'Alpha');
af_audit('search', null, 'name', 'Alpha');
same(9, $audits() - $before, 'the same search twice: one entry');
$db->exec('DELETE FROM afx_audit');
same('web:Testadmin', af_req_who(), 'the admin as the library takes it: web: and letters, digits, . _ -');
same(31, strlen(af_req_who(31) . str_repeat('x', 0)) <= 31 ? 31 : 0, 'at most 31 characters for a decision');
$id = af_req_insert(1, 'settings', 'Visits.LastVisitsRows=501', str_repeat('ab', 20));
same(['1', 'settings', 'Visits.LastVisitsRows=501', str_repeat('ab', 20), 'web:Testadmin'], array_values(array_map('strval', $db->query("SELECT server_id, kind, payload, file_hash, admin FROM af_web_requests WHERE id = $id")
    ->fetch(PDO::FETCH_ASSOC))), 'a change of a server: its number, the line, the hash of the file it was read from');
check(af_req_open(1) !== null && af_req_open(2) === null, 'an open request of that server, none of another');
$db->exec("UPDATE af_web_requests SET applied_at = CURRENT_TIMESTAMP, result = 'done: 1 setting(s) changed and in use (the old file: settings-backups/settings-20261215-120000.ini)' WHERE id = $id");
check(af_req_open(1) === null, 'answered: no longer open');
same(2, af_req_verdict(af_id(1), af_id(0), 'same') === null ? 0 : 2, 'a decision about #0 and #1 is sent');
same('a=1;b=2;verdict=same', (string) $db->query("SELECT payload FROM af_web_requests WHERE kind = 'verdict'")->fetchColumn(), 'the decision names the numbers of the database, the smaller first');
same(['0', 'web:Testadmin'], array_map('strval', array_values($db->query("SELECT server_id, admin FROM af_web_requests WHERE kind = 'verdict'")->fetch(PDO::FETCH_ASSOC))),
    'for any game server, from the admin');
same(null, af_req_verdict(2, 1, 'clear'), 'a second decision about the same pair waits for the first');
same(null, af_req_verdict(1, 99, 'same'), 'an account outside the index: nothing sent');
same(null, af_req_verdict(3, 3, 'same'), 'an account with itself: nothing sent');
$req = af_verdict_requests(true)['1:2'];
same(['same', true, 'waiting'], [$req['word'], $req['open'], $req['state']], 'the pair waits for the game server');
$db->exec("UPDATE af_web_requests SET result = 'running' WHERE kind = 'verdict'");
same('running', af_verdict_requests(true)['1:2']['state'], 'taken by a game server: running');
$db->exec("UPDATE af_web_requests SET applied_at = CURRENT_TIMESTAMP, result = 'done: #0 and #1 marked as same' WHERE kind = 'verdict'");
$req = af_verdict_requests(true)['1:2'];
same([false, true], [$req['open'], $req['done']], 'answered');
same('ok', af_req_answer(['created_at' => gmdate('Y-m-d H:i:s'), 'applied_at' => gmdate('Y-m-d H:i:s'), 'result' => 'done: x'])['class'], 'done is ok');
same('expired', af_req_answer(['created_at' => gmdate('Y-m-d H:i:s', time() - 7200), 'applied_at' => null, 'result' => null])['state'], 'not taken within an hour: expired');
// every answer AntiFake 2.2.0 can give, in both languages: no placeholder left, the numbers kept, no English in Polish
$answers = ['done: 1 setting(s) changed and in use (the old file: settings-backups/a.ini)' => ['1'], 'done: 2 setting(s) changed and in use (the old file: x); warning: y' => ['2'],
    'done: 7 shared value(s) set and 0 forgotten (number 3); every server puts them into its settings.ini at its next exchange' => ['7', '3'],
    'done: #12 and #34 marked as family' => ['12', '34'], 'done: the decision about #12 and #34 was cleared' => ['12', '34'],
    'done: server 3 is retired: it no longer holds back the cleanup of the others (it counts again when it comes back)' => ['3'],
    'refused: expired: no game server took it within an hour' => [], 'refused: expired: game server 2 does not answer' => ['2'],
    'refused: changes from the website are off on this game server ([Website] WebSettings = 0)' => [], 'refused: decisions from the website are off on this game server ([Website] WebVerdicts = 0)' => [],
    'refused: settings.ini was changed on the game server after the website read it; load the page again and repeat the change' => [],
    'refused: settings.ini was changed on the game server meanwhile; load the page again and repeat the change' => [],
    'refused: nothing to change, settings.ini already says so' => [], 'refused: too many changes: 30 an hour at most' => ['30'], 'refused: too many decisions: 300 an hour at most' => ['300'],
    'refused: Visits.VisitKeepDays: 20 days is under the floor of this server (WebRetentionFloor = 30): 0 or at least 30' => ['30'],
    'refused: Visits.VisitKeepCount: 5 is too few: 0 or at least 10' => ['10'], 'refused: "Engine" is not a setting a website may change' => [],
    'failed: one of the accounts is not known on this game server' => [], 'failed: the decision could not be written down (too many decisions?)' => [],
    'unknown: the game server stopped before it answered; look at the server before you repeat it' => [],
    'refused: server 2 was seen in the last 7 days; only a server that is gone can be retired' => ['2', '7'],
    'refused: server 2 wrote accounts in the last 7 days; only a server that is gone can be retired' => ['2', '7'], 'refused: server 9 never joined this database' => ['9'],
    'refused: a server does not retire itself (it is running)' => [], 'refused: a change of settings.ini names its game server' => [],
    'failed: the copy of settings.ini could not be written to settings-backups' => [], 'failed: settings.ini could not be written (the rights of the file or of its folder); nothing was changed' => [],
    'failed: this game server started without settings.ini; there is no file to change' => [], 'failed: settings.ini cannot be read on the game server' => []];
foreach (['en', 'pl'] as $l) {
    $lang($l);
    foreach ($answers as $res => $nums) {
        $said = af_req_said($res);
        check($said !== t('af_said_other') && !preg_match('/%\d*\$?[sd]/', $said), "$l: \"$res\" has its own sentence");
        foreach ($nums as $n) check(str_contains($said, $n), "$l: \"$res\" keeps $n");
        if ($l === 'pl') foreach (['refused', 'server', 'decision', 'the game'] as $e) check(!str_contains($said, $e), "pl: no English ($e) in the answer to \"$res\"");
    }
    same(t('af_said_other'), af_req_said('refused: a sentence of AntiFake 2.3'), "$l: an unknown answer: the sentence of the panel");
}
$lang('pl');
check(str_contains(af_req_said('done: #12 and #34 marked as family'), t('af_verdict_2')), 'pl: the decision named in Polish');
$lang('en');
// the history: a change of two servers is one batch
af_req_insert(1, 'settings', 'Visits.LastVisitsRows=400', 'h1', 'b0b0b0b0b0b0b0b0');
af_req_insert(2, 'settings', 'Visits.LastVisitsRows=400', 'h2', 'b0b0b0b0b0b0b0b0');
af_req_insert(0, 'shared', "Visits.VisitKeepDays=365\nforget=Retention.HwidDays");
af_req_insert(0, 'retire', 'server=3');
$hist = af_set_history();
same([['retire'], ['shared'], ['settings', 'settings'], ['settings']], array_map(static fn(array $g): array => array_column($g, 'kind'), $hist), 'the history: newest first, a batch together, no decisions');

// ---------------- (5) the decision buttons ----------------
// audit M2 (AM2-04, AM2-05): what the cell of a pair shows - the request until the index takes it, but never over a
// decision the index has from after the answer; a request no game server took says so
$done = ['open' => false, 'done' => true, 'state' => 'done', 'word' => 'same', 'at' => '2026-12-15 12:00:30'];
same([1, 'asked'], af_verdict_shown(0, '2026-12-01 10:00:00', $done), 'answered, the index still has the old one: the decision asked');
same([1, ''], af_verdict_shown(1, '2026-12-15 12:00:10', $done), 'the index took it');
same([0, ''], af_verdict_shown(0, '2026-12-15 12:05:00', $done), 'cleared in the game after the answer: the index, not the request');
same([3, ''], af_verdict_shown(3, '2026-12-15 12:05:00', $done), 'decided again in the game after the answer');
same([0, 'asked'], af_verdict_shown(1, '2026-12-14 09:00:00', ['word' => 'clear'] + $done), 'a clearing answered: none shown until the index takes it');
same([2, 'expired'], af_verdict_shown(2, null, ['open' => false, 'done' => false, 'state' => 'expired', 'word' => 'same', 'at' => null]), 'not taken within an hour: said so');
same([2, 'refused'], af_verdict_shown(2, null, ['open' => false, 'done' => false, 'state' => 'refused', 'word' => 'same', 'at' => '2026-12-15 12:00:30']), 'refused');
same([2, 'wait'], af_verdict_shown(2, null, ['open' => true, 'done' => false, 'state' => 'waiting', 'word' => 'same', 'at' => null]), 'waiting');
same([2, ''], af_verdict_shown(2, null, null), 'no request');
check(str_contains($code('pages/antifake.php'), "isset(\$r['decided']) ? (string) \$r['decided'] : null") && str_contains($code('pages/antifake.php'), "isset(\$l['decided']) ? (string) \$l['decided'] : null"),
    'both lists of pairs give the cell the time of the decision');
$GLOBALS['ZS_AF_FEATURES'] = null;
$html = af_verdict_cell(0, null, 3, 4, 'afmulti.watch');
check(str_contains($html, 'disabled') && !str_contains($html, '<form'), 'without a game server that takes decisions: the buttons only show what is missing');
check(str_contains((string) file_get_contents(AFT_ROOT . '/website/pages/antifake_settings.php'), "if (!af_feature('verdicts') || \$a <= 0 || \$b <= 0)"), 'the buttons need the feature verdicts');
$cell = $code('pages/antifake_settings.php');
check(str_contains($cell, '<form method="post" action="\' . h(af_url(\'afmulti\'))') && str_contains($cell, 'name="va" value="\' . af_no($a)'), 'a decision is a POST with the numbers of the game');
check(!preg_match('/af_url\([^)]*(?:value|hash|payload|address)/i', $cell), 'no value of a setting or of an account in an address');
foreach (['hidden" name="h[', 'hidden" name="reviewed"', 'hidden" name="o['] as $f) check(str_contains($cell, $f), "the form carries $f (a hash, a digest, the value shown)");
preg_match_all('/hidden" name="([a-z]+)\b[^"]*" value="\'\s*\.\s*(.+?)\s*\.\s*\'"/s', $cell, $hm, PREG_SET_ORDER);
$allowed = ['srv' => '$srv', 'h' => 'h($s[\'hash\'])', 'reviewed' => 'h(af_set_digest($changes))', 'back' => 'h($back)', 'va' => 'af_no($a)', 'vb' => 'af_no($b)',
    'server' => '(int) $id', 'o' => 'h((string) ($o[\'shown\'] ?? $value))'];
foreach ($hm as [, $hn, $hx]) {
    if ($hn === 'reviewed' && str_contains($hx, 'af_set_digest($form')) continue;
    check(($allowed[$hn] ?? null) === preg_replace('/\s+/', ' ', $hx), "the hidden field $hn holds $hx");
}
check(str_contains($cell, "af_rate_ok('verdict', AF_VERDICT_PER_HOUR, 3600)") && str_contains($cell, "af_rate_ok('settings', AF_SET_PER_HOUR, 3600)"), 'the limits of an admin: 120 decisions, 20 changes an hour');
check(substr_count($cell, 'admin_reauth()') === 3, 'the password again: a change of a server, the shared values, a retirement (not a decision)');
foreach (["af_audit('verdict'", "af_audit('settings'", "af_audit('shared'", "af_audit('retire'"] as $a) check(str_contains($cell, $a), "journaled: $a");
check(str_contains($cell, "post_str('understood', 1) !== '1'"), 'a smaller shared value needs "I understand"');
// audit M2 (AM2-08): retiring a server lets the others clean up what it held back - the card says so in both languages
check(str_contains($all['en']['af_set_retire_note'], 'cannot be undone') && str_contains($all['pl']['af_set_retire_note'], 'nie da się cofnąć'),
    'the retirement says that the others then remove older data for good');

// ---------------- (6) groups and the Days of one server ----------------
$link = $db->prepare('INSERT INTO afx_links (a, b, bits, score, signals) VALUES (?, ?, 1, ?, 2)');
foreach ([[1, 2, 80], [2, 3, 70], [4, 5, 90], [5, 6, 60], [6, 7, 20]] as [$a, $b, $s]) $link->execute([$a, $b, $s]);
$db->exec("INSERT INTO afx_verdicts (a, b, verdict, decided, decided_by) VALUES (5, 6, 3, 1, 'web:x')");
$g = af_groups();
same([[1, 2, 3]], array_map(static fn(array $r): array => array_keys($r['accounts']), $g['rows']),
    'A-B and B-C make one group; an ignored pair and one under the threshold do not join');
same([2, 80, 'Alpha'], [$g['rows'][0]['pairs'], $g['rows'][0]['score'], $g['rows'][0]['accounts'][1]], 'its pairs, its strongest score, the names');
$day = $db->prepare('INSERT INTO afa_days (account_id, day, seconds, visits, servers, is_first, adjusted) VALUES (?, ?, 60, 1, ?, ?, 0)');
$today = af_today();
foreach ([[1, 0, 1, 1], [2, 0, 3, 0], [3, 0, 2, 0], [1, 1, 2, 0], [2, 40, 1, 0]] as [$acc, $ago, $mask, $first]) $day->execute([$acc, af_day_add($today, -$ago), $mask, $first]);
$series = af_days_series_server(30, 1);
same([2, 1, 0], [$series['rows'][$today]['accounts'], $series['rows'][$today]['new'], $series['rows'][af_day_add($today, -1)]['accounts']], 'server 1: the accounts of its visits only');
same(af_day_add($today, -40), $series['since'], 'since the first day a visit named server 1');
same(30, count($series['rows']), 'the days of the period');
same(92, count(af_days_series_server(365, 2)['rows']), 'one server: 92 days at most');

// ---------------- (7) "My AntiFake data" (the worker) ----------------
$e = new AftEnv([], '2026-12-15 12:00:00');
$set = static fn(array $over = []): string => json_encode(['hash' => str_repeat('a', 40), 'keys' => array_map(static fn(array $k): array => ['section' => $k[0], 'key' => $k[1], 'value' => $k[2], 'set' => true],
    array_merge([['PlayerCommands', 'PlayerStatus', 'self'], ['PlayerCommands', 'PlayerNames', 'self'], ['PlayerCommands', 'PlayerVisits', 'self'], ['PlayerCommands', 'PlayerLocate', 'self'],
        ['PlayerCommands', 'PlayerSteam', 'self'], ['PlayerCommands', 'PlayerLastVisitors', 'all'], ['Geo', 'Enabled', '1']], $over)), 'readonly' => [['section' => 'Commands', 'key' => 'PublicCommands', 'value' => '1']]]);
$e->src->prepare("INSERT INTO af_web_servers (server_id, version, name, seen_at, settings) VALUES (1, '2.2.0', 'Climb [AF]', ?, ?)")->execute([gmdate('Y-m-d H:i:s', $e->t), $set()]);
[, $s64] = af_steam_forms('S1234567');
$e->record(1, aft_player('Owner', 'S1234567', 'A1B2C3D4E5F60718', '198.18.43.68', [aft_visit('2026-12-14 10:00:00', 600, '198.18.43.68')]));
$e->record(2, aft_player('Other', 'S7654321', 'A1B2C3D4E5F60718', '198.18.43.69', [aft_visit('2026-12-14 11:00:00', 600, '198.18.43.69')]));
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES (1, 10, 'Owner', '$s64', NULL)");
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES (1, 11, 'Other', NULL, NULL)");
$e->pass();
$e->dst->exec("INSERT OR IGNORE INTO afx_profiles (account_id, server_id, profile_id, how) VALUES (2, 1, 11, 2)");
$profiles = $e->rows('SELECT account_id, server_id, profile_id, how FROM afx_profiles ORDER BY account_id, how');
check(in_array(['account_id' => 1, 'server_id' => 1, 'profile_id' => 10, 'how' => 1], array_map(static fn(array $r): array => array_map('intval', $r), $profiles), true),
    'the owner\'s account is linked to his profile by Steam');
$ask = static function (AftEnv $e, string $profiles): int {
    $e->dst->prepare("INSERT INTO zs_afpub_own_asks (owner, profiles, created_at) VALUES (?, ?, ?)")->execute([str_repeat("\x01", 32), $profiles, gmdate('Y-m-d H:i:s', $e->t)]);
    return (int) $e->dst->lastInsertId();
};
$a1 = $ask($e, '1:10,1:11');
$e->t += 5;
$e->pass();
same('off', (string) $e->val('SELECT result FROM zs_afpub_own_asks WHERE id = ?', [$a1]), 'the switch off (the default): the ask is closed, no data');
same('0', (string) $e->val('SELECT COUNT(*) FROM zs_afpub_own'), 'and nothing is prepared');
same(0, (int) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'own'"), 'the public set says the view is off');
$e->site(['pub_visitors' => false, 'own_view' => true]);
$e->t += 5;
$e->pass();
same(1, (int) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'own'"), 'switched on: the public set says so');
$a2 = $ask($e, '1:10,1:11');
$e->t += 5;
$e->pass();
same('done', (string) $e->val('SELECT result FROM zs_afpub_own_asks WHERE id = ?', [$a2]), 'answered');
$data = json_decode((string) $e->val('SELECT data FROM zs_afpub_own WHERE ask_id = ?', [$a2]), true);
same([0], array_column($data['accounts'], 'no'), 'only the account linked by Steam (#0), never the one linked by the computer');
$json = (string) $e->val('SELECT data FROM zs_afpub_own WHERE ask_id = ?', [$a2]);
foreach (['198.18.43.68', '198.18.43.69', 'A1B2C3D4E5F60718', $s64, '1234567', 'Other'] as $secret) check(!str_contains($json, $secret), "the answer holds no $secret");
check(str_contains($json, '198.18.*.*'), 'the address masked');
same(['summary' => true, 'names' => true, 'visits' => true, 'place' => true, 'steam' => true], $data['parts'], 'the parts the game allows the player about himself');
same(1, (int) $e->val("SELECT COUNT(*) FROM afx_audit WHERE action = 'own_view'"), 'journaled as own_view');
check((int) af_unix((string) $e->val('SELECT expires_at FROM zs_afpub_own WHERE ask_id = ?', [$a2])) - $e->t === AF_OWN_TTL, 'kept for 10 minutes');
$e->src->prepare('UPDATE af_web_servers SET settings = ? WHERE server_id = 1')->execute([$set([['PlayerCommands', 'PlayerVisits', 'off'], ['Geo', 'Enabled', '0']])]);
$a3 = $ask($e, '1:10');
$e->t += 5;
$e->pass();
$data = json_decode((string) $e->val('SELECT data FROM zs_afpub_own WHERE ask_id = ?', [$a3]), true);
same([false, false, true], [$data['parts']['visits'], $data['parts']['place'], $data['parts']['summary']], 'PlayerVisits off and no locating: no visits, no place');
check(!isset($data['accounts'][0]['visits']) && !isset($data['accounts'][0]['place']), 'and the answer has none');
same('none', (function () use ($e, $ask): string {
    $id = $ask($e, '1:11');
    $e->t += 5;
    $e->pass();
    return (string) $e->val('SELECT result FROM zs_afpub_own_asks WHERE id = ?', [$id]);
})(), 'a profile linked only by the computer: no account');
same('bad', (function () use ($e, $ask): string {
    $id = $ask($e, 'x;DROP');
    $e->t += 5;
    $e->pass();
    return (string) $e->val('SELECT result FROM zs_afpub_own_asks WHERE id = ?', [$id]);
})(), 'profiles that are not "server:profile": refused');
$e->t += AF_OWN_TTL + 60;
$e->pass();
same('0', (string) $e->val('SELECT COUNT(*) FROM zs_afpub_own WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', $e->t)]), 'old answers are removed');
// audit M2 (AM2-01): an account linked to the owner's Steam that was also used with another Steam account holds another
// person's names, visits and Steam card - it is left out and only counted
$st = static fn(string $s): array => ['text' => $s, 'logins' => 1, 'played' => 600, 'first' => aft_td('2026-12-14 12:00:00'), 'last' => aft_td('2026-12-14 12:00:00'),
    'last_used' => 1, 'first_used' => 1];
$e->record(3, aft_player('Sibling', 'S7654321', 'B1B2C3D4E5F60718', '198.18.43.70', [aft_visit('2026-12-14 12:00:00', 600, '198.18.43.70', 'B1B2C3D4E5F60718')],
    ['steams' => [$st('S1234567'), $st('S7654321')]]));
$e->t += 5;
$e->pass();
check(in_array(['account_id' => 3, 'server_id' => 1, 'profile_id' => 10, 'how' => 1], array_map(static fn(array $r): array => array_map('intval', $r),
    $e->rows('SELECT account_id, server_id, profile_id, how FROM afx_profiles')), true), 'the shared account is linked to the owner\'s profile by Steam');
$a4 = $ask($e, '1:10');
$e->t += 5;
$e->pass();
$json = (string) $e->val('SELECT data FROM zs_afpub_own WHERE ask_id = ?', [$a4]);
$data = json_decode($json, true);
same([[0], 1], [array_column($data['accounts'], 'no'), $data['shared']], 'only the owner\'s own account; the one also used with another Steam account is counted, not shown');
foreach (['Sibling', '198.18.43.70', 'B1B2C3D4E5F60718'] as $secret) check(!str_contains($json, $secret), "the answer holds nothing of the shared account ($secret)");
same(1, (int) $e->val("SELECT COUNT(*) FROM afx_audit WHERE action = 'own_view' AND detail = ?", ['ask ' . $a4]), 'journaled for the account shown only');
foreach (['en', 'pl'] as $l) {
    $lang($l);
    check(str_contains(t('af_own_shared', 1), '1') && t('af_own_shared', 1) !== 'af_own_shared', "$l: the page says why such an account is missing");
}
$lang('en');
// the page: never a connection of AntiFake, the profiles only from the sign-in, limits, the switch off by default
// AF-14: the source as text, whatever line ends the checkout gave it
$pub = str_replace("\r\n", "\n", $code('lib/antifake_public.php'));
check(!str_contains($pub, 'af_db(') && !str_contains($pub, 'afq_'), 'the public page never opens AntiFake');
preg_match('/function afpub_own_ask\(.*?\n}\n/s', $pub, $fm);
preg_match('/function afpub_own_profiles\(.*?\n}\n/s', $pub, $fp);
check(isset($fm[0], $fp[0]) && !str_contains($fm[0] . $fp[0], '$_POST') && !str_contains($fm[0] . $fp[0], '$_GET') && str_contains($fm[0], 'afpub_own_profiles($user)')
    && str_contains($fp[0], "\$user['profiles']"), 'the profiles of an ask come from the sign-in only');
check(str_contains($pub, 'AFPUB_OWN_SITE_MINUTE') && str_contains($pub, 'AFPUB_OWN_PERSON_HOUR'), 'the limits: 30 a minute for the site, 3 an hour a person');
check(str_contains($pub, 'const AFPUB_OWN_SITE_MINUTE = 30;') && str_contains($pub, 'const AFPUB_OWN_PERSON_HOUR = 3;'), 'their values');
same(false, af_site_defaults()['own_view'], '"My AntiFake data" is off by default');
same(af_site_worker_hash(af_site_worker_part(af_site_defaults())), af_site_worker_hash(af_site_worker_part(af_site_defaults() + ['own_view' => false])),
    'the switches of 7.10 keep their fingerprint (no "send again" after the upgrade)');
check(!array_key_exists('own_view', af_site_worker_part(af_site_defaults())) && af_site_worker_part(['own_view' => true] + af_site_defaults())['own_view'] === true, 'own_view goes only while on');
same(null, af_site_job_check(json_encode(af_site_worker_part(af_site_defaults()) + ['own_view' => false]), $why), 'own_view = false is no valid part (it is left out)');
$sql = (string) file_get_contents(AFT_ROOT . '/website/tools/antifake-site.sql');
check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS zs_afpub_own_asks') && str_contains($sql, 'CREATE TABLE IF NOT EXISTS zs_afpub_own ('), 'the two tables of WWW-32');
$inst = (string) file_get_contents(AFT_ROOT . '/install.py');
check(str_contains($inst, "'zs_afpub_own_asks':'SELECT,INSERT', 'zs_afpub_own':'SELECT'"), 'the website account: INSERT on the asks only (INS-01)');
check(substr_count($inst, "\r\n") === substr_count($inst, "\n"), 'install.py keeps CRLF');

// ---------------- (8) the map of the servers for the public list (Q-A3) ----------------
$e->site(['own_view' => true, 'map' => [[1, 2], [2, 1]]]);
$e->t += 3600;
$e->t += 5;
$e->pass();
same('1:2,2:1', (string) $e->val("SELECT note FROM zs_afpub_state WHERE name = 'map'"), 'the worker publishes the map of the panel');
check(str_contains($pub, "val('SELECT note FROM zs_afpub_state WHERE name = ?', ['map'])") && str_contains($pub, 'array_keys($map, $bit, true)'),
    'the public list names a visit\'s server by the published map');

// ---------------- (9) the second consent of a shorter archive (Q-A1) ----------------
$v = static fn(string $at): array => aft_visit($at, 60, '192.0.2.10');
$many = static function (string $from, int $n) use ($v): array {
    $out = [];
    for ($i = 0; $i < $n; $i++) $out[] = $v(gmdate('Y-m-d H:i:s', (int) af_unix($from) + $i * 3600));
    return $out;
};
$e = new AftEnv(['archive_visit_days' => 365, 'archive_day_days' => 400], '2026-12-01 12:00:00');
$e->record(1, aft_player('P', '', 'A1B2C3D4E5F60718', '192.0.2.10', array_merge($many('2026-10-01 00:00:00', 150), $many('2026-11-25 00:00:00', 40)),
    ['registered' => aft_td('2026-09-01 10:00:00')]));
$e->pass();
$e->w->cfg['archive_visit_days'] = 30;
$e->w->cfg['archive_day_days'] = 90;
$e->t += 60;
$e->pass();
same(1, $e->astate('pause_retention'), 'a shorter period waits for the first consent');
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 60;
$e->pass();
same([0, 30, 1], [$e->astate('pause_retention'), $e->astate('keep_visits'), $e->astate('shortened')], 'accepted: the shorter period applies and is marked');
$e->w->astate = [];
$e->t += 3600;
$e->w->started = $e->t - 3600;
$res = af_archive_cleanup($e->w);
same([false, 1, 0], [$res['done'], $e->astate('pause_shorten'), $e->astate('pause_clock')], 'the first clean-up after it removes too much at once: pause_shorten, not "the clocks"');
$note = (string) $e->val("SELECT note FROM afa_state WHERE name = 'pause_shorten'");
check((bool) preg_match('/^visits 150 before 2026-11-0\d, days \d+ before 2026-0\d-\d\d$/D', $note), "the hold says what goes: $note");
foreach (['en', 'pl'] as $l) {
    $lang($l);
    $text = af_shorten_text($note);
    check(str_contains($text, '150') && !str_contains($text, 'visits 150'), "$l: what goes, in the page's language");
    check(($all[$l]['af_archive_pause_shorten'] ?? '') !== '' && $all[$l]['af_archive_pause_shorten'] !== $all[$l]['af_archive_pause_clock'], "$l: its own reason, not the clocks");
}
$lang('en');
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 60;
$e->pass();
same([0, 0, 1], [$e->astate('pause_shorten'), $e->astate('shortened'), $e->astate('clean_once')], 'the second consent: the clean-up may remove that much once');
$e->w->astate = [];
$e->t += 3600;
$e->w->started = $e->t - 3600;
same(true, af_archive_cleanup($e->w)['done'], 'and it runs');
same([0, 0], [$e->astate('clean_once'), $e->astate('pause_clock')], 'once');
same('40', (string) $e->val('SELECT COUNT(*) FROM afa_visits'), 'the visits before the shorter period are gone, the recent ones stay');
$e->w->astate = [];
$e->dbT = $e->t + 3 * 86400;
$e->t += 120;
$e->w->started = $e->t - 3600;
af_archive_cleanup($e->w);
same([1, 0], [$e->astate('pause_clock'), $e->astate('pause_shorten')], 'a clock that jumps is still "the clocks do not agree"');
$worker = (string) file_get_contents(AFT_ROOT . '/website/tools/antifake-worker.php');
check(str_contains($worker, "af_archive_shorten_counts(\$w)") && str_contains($worker, 'pause_shorten'), 'the console says what the shorter period removes and that it asks again');
check(str_contains($worker, "when that is more than the clean-up's limit for one go"), 'and that it asks again only when that is too much for one go (audit AM2-07)');
// audit M2 (AM2-03): a shorter period accepted with one consent together with the clocks' hold does not take the clocks'
// clean_once - its first clean-up still waits for the second consent (SEC-18: two steps)
$e = new AftEnv(['archive_visit_days' => 365, 'archive_day_days' => 400], '2026-12-01 12:00:00');
$e->record(1, aft_player('P', '', 'A1B2C3D4E5F60718', '192.0.2.10', array_merge($many('2026-10-01 00:00:00', 150), $many('2026-11-25 00:00:00', 40)),
    ['registered' => aft_td('2026-09-01 10:00:00')]));
$e->pass();
af_archive_pause($e->w, 'pause_clock', 'the clocks were apart');
$e->w->cfg['archive_visit_days'] = 45;
$e->w->cfg['archive_day_days'] = 120;
$e->t += 60;
$e->pass();
same([1, 1], [$e->astate('pause_retention'), $e->astate('pause_clock')], 'both wait: the clocks and the shorter period');
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 60;
$e->pass();
same([0, 0, 45, 1, 0], [$e->astate('pause_retention'), $e->astate('pause_clock'), $e->astate('keep_visits'), $e->astate('shortened'), $e->astate('clean_once')],
    'one consent for both: the period applies and is marked, the clocks\' "once" does not carry over to it');
$e->w->astate = [];
$e->t += 3600;
$e->w->started = $e->t - 3600;
$res = af_archive_cleanup($e->w);
same([false, 1, '190'], [$res['done'], $e->astate('pause_shorten'), (string) $e->val('SELECT COUNT(*) FROM afa_visits')], 'its first clean-up still waits for the second consent; nothing removed');
// and the second consent given, a still shorter period accepted before that clean-up ran asks its own again (the
// service has just started: no clean-up in these passes)
$e->w->started = $e->t;
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 60;
$e->pass();
same(1, $e->astate('clean_once'), 'the second consent: once');
$e->w->cfg['archive_visit_days'] = 30;
$e->t += 60;
$e->pass();
af_archive_consent_store($e->w, 'accept', af_archive_accept_preview($e->w)['token']);
$e->t += 60;
$e->pass();
same([30, 1, 0], [$e->astate('keep_visits'), $e->astate('shortened'), $e->astate('clean_once')], 'a still shorter period accepted before the clean-up: its own second consent again');

// ---------------- (10) the worker's words, the checkbox of a long label ----------------
foreach (['en', 'pl'] as $l) {
    $lang($l);
    foreach (['done: applied' => '', 'superseded by #12' => '12', 'done: 1234 accounts' => '1234', 'done: 3 differences' => '3',
        'done: 3 differences, 8 changed meanwhile' => '8', 'done: 77 pairs' => '77',
        'refused: unknown job' => '', 'failed: database error 1205' => '1205'] as $res => $n) {
        $txt = af_job_text($res);
        check(!str_contains($txt, '<q') && ($n === '' || str_contains($txt, $n)), "$l: \"$res\" in the page's language");
        if ($l === 'pl') check(!preg_match('/\b(done|accounts|differences|pairs|superseded|refused|failed)\b/', strip_tags($txt)), "pl: no English in \"$res\"");
    }
    check(str_contains(af_job_text('failed: RuntimeException: x'), '<q lang="en">failed: RuntimeException: x</q>'), "$l: an error keeps the worker's own words as a detail");
    check(str_contains(af_note_text('unreadable record: bad header'), h(t('af_note_unreadable'))) && str_contains(af_note_text('unreadable record: bad header'), '<q lang="en">bad header</q>'),
        "$l: a note of an account: the kind in words, the detail as AntiFake's");
}
$css = (string) file_get_contents(AFT_ROOT . '/website/assets/style.css');
check(str_contains($css, ".form label.check input { flex: none; }"), 'a checkbox keeps its size beside a label of two lines (Q-A4)');

// ---------------- (11) the version ----------------
// 7.12.0: a later version keeps the checks of 7.11.0; 7.12.0 changes the library (the fight log)
preg_match("/define\\('ZS_WEB_VERSION', '([0-9.]+)'\\);/", (string) file_get_contents(AFT_ROOT . '/website/lib/bootstrap.php'), $vm);
check(version_compare($vm[1] ?? '0', '7.11.0', '>='), 'the website is 7.11.0 or later');

echo "antifake 7.11.0 (M2): the settings, the shared values, decisions, groups, the Days of one server, My AntiFake data, the map, the second consent, the words\n";
