<?php
// TEST-04, the index (PLAN.md 3.4-3.7, WWW-06...WWW-09, WWW-43): the worker on SQLite with a made-up source database:
// a pass writes only differences and a second one nothing, the seq cursor, unreadable records, a failed write, the
// demo recorder, the public set, links, profiles, places, decisions, a source that went back, rebuild, verify and
// the check of the source (TEST-14 on made-up rows).
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

$vis = static fn(string $at, int $s = 600, string $ip = '192.0.2.10', string $hw = 'A1B2C3D4E5F60718', array $x = []): array => aft_visit($at, $s, $ip, $hw, $x);

// ---------------- a pass, a second pass, differences ----------------
$e = new AftEnv();
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);   // the list on: the public set is kept (3.5)
$e->record(1, aft_player('Kowal', 'S1234567', 'A1B2C3D4E5F60718', '192.0.2.10', [$vis('2026-12-14 10:00:00'), $vis('2026-12-14 11:50:00')]));
$e->record(2, aft_player('Zenek', '', 'A1B2C3D4E5F60718', '192.0.2.11', [$vis('2026-12-13 23:50:00', 1200, '192.0.2.11')]));
$r = $e->pass();
same(2, $r['accounts'], 'two accounts indexed');
check($r['writes'] > 0, 'the first pass writes');
same(0, $e->pass()['writes'], 'a second pass over the same data writes nothing');
same(['Kowal', 'Zenek'], array_column($e->rows('SELECT name FROM afx_accounts ORDER BY id'), 'name'), 'names');
same('7', (string) $e->val('SELECT COUNT(*) FROM afx_entries'), 'four lists: 2 names, 1 Steam, 2 computers (the same one twice), 2 addresses');
same('2', (string) $e->val('SELECT COUNT(*) FROM afx_entries WHERE kind = 2 AND value = ?', ['A1B2C3D4E5F60718']), 'a computer of two accounts');
same('192.0.2.', (string) $e->val('SELECT plain FROM afx_entries WHERE account_id = 1 AND kind = 3'), 'an address keeps its /24 network (Net24Of)');
same('kowal', (string) $e->val('SELECT plain FROM afx_entries WHERE account_id = 1 AND kind = 0'), 'a name keeps its plain form');
same(gmdate('Y-m-d H:i:s', (int) af_unix('2026-12-14 11:50:00')), (string) $e->val('SELECT last_visit FROM afx_accounts WHERE id = 1'), 'the last visit');
same(2, $e->xstate('profiles_seq'), 'profiles_seq = top');
check($e->xstate('beat') > 0 && $e->xstate('full_at') > 0, 'beat and full_at');

// one name changes: the account row, its name entry (out and in) and the public name; nothing else
$e->t += 60;
$e->record(1, aft_player('Kowalski', 'S1234567', 'A1B2C3D4E5F60718', '192.0.2.10', [$vis('2026-12-14 10:00:00'), $vis('2026-12-14 11:50:00')]));
$before = aft_dump($e->dst, ['afx_entries', 'afx_visits', 'afa_visits', 'afa_days']);
$r = $e->pass(['no_extras' => true]);
$after = aft_dump($e->dst, ['afx_entries', 'afx_visits', 'afa_visits', 'afa_days']);
same($before['afx_visits'], $after['afx_visits'], 'the visits are not touched by a new name');
same($before['afa_visits'], $after['afa_visits'], 'nor is the archive');
same(1, count(array_diff($after['afx_entries'], $before['afx_entries'])), 'one entry in');
same(1, count(array_diff($before['afx_entries'], $after['afx_entries'])), 'one entry out');
same('Kowalski', (string) $e->val('SELECT name FROM zs_afpub_accounts WHERE account_id = 1'), 'the public name follows');
check($r['writes'] <= 6, 'a changed name writes a handful of rows, not the account anew (' . $r['writes'] . ')');
same(1, $e->xstate('links_dirty'), 'a new name in use marks the links');

// ---------------- the cursor of seq ----------------
$e = new AftEnv();
for ($id = 1; $id <= 205; $id++) $e->record($id, aft_player("P$id", '', sprintf('HW%014d', $id), '198.51.100.' . ($id % 250), [$vis('2026-12-10 10:00:00', 300, '198.51.100.' . ($id % 250), sprintf('HW%014d', $id))]));
// one exchange: every row with the same seq (the page of 200 must not lose the 5 past it)
$e->src->exec('UPDATE af_db_profiles SET seq = 7');
$e->meta(['seq' => 7]);
// a row of an exchange still being written (seq above top) is not read yet
$e->src->exec("UPDATE af_db_profiles SET seq = 8 WHERE id = 205");
$r = $e->pass(['no_extras' => true]);
same(204, $r['accounts'], 'every account of the exchange up to top, across the page of 200');
same('0', (string) $e->val('SELECT COUNT(*) FROM afx_accounts WHERE id = 205'), 'a row above top waits');
$e->meta(['seq' => 8]);
same(1, $e->pass(['no_extras' => true])['accounts'], 'it comes with the next top');

// ---------------- unreadable, empty, no data, a failed write ----------------
$e = new AftEnv();
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);   // the list on: the public set is kept (3.5)
$e->record(1, aft_player('Good', '', 'C0FFEE0000000001', '192.0.2.20', [$vis('2026-12-14 09:00:00', 120, '192.0.2.20', 'C0FFEE0000000001')]));
$e->put(2, substr(aft_record(aft_player('Cut', '', '', '192.0.2.21', [])), 0, 300));
$e->put(3, aft_record([]));
$e->put(4, null);
$e->dst->exec("CREATE TRIGGER aft_fail BEFORE INSERT ON afx_entries WHEN NEW.account_id = 5 BEGIN SELECT RAISE(ABORT, 'boom'); END");
$e->record(5, aft_player('Failing', '', 'C0FFEE0000000005', '192.0.2.25', [$vis('2026-12-14 08:00:00', 300, '192.0.2.25', 'C0FFEE0000000005')]));
$e->record(6, aft_player('After', '', 'C0FFEE0000000006', '192.0.2.26', [$vis('2026-12-14 08:30:00', 300, '192.0.2.26', 'C0FFEE0000000006')]));
$r = $e->pass();
same(1, $r['skipped'], 'a row without data is skipped');
same(1, $r['failed'], 'one account failed');
$states = [];
foreach ($e->rows('SELECT id, state FROM afx_accounts ORDER BY id') as $row) $states[(int) $row['id']] = (int) $row['state'];
same([1 => 0, 2 => 2, 3 => 1, 5 => 3, 6 => 0], $states, 'states: good, unreadable, empty, failed, good after the failure');
check(str_contains((string) $e->val('SELECT note FROM afx_accounts WHERE id = 2'), 'unreadable'), 'the note of an unreadable record');
check(str_contains((string) $e->val('SELECT note FROM afx_accounts WHERE id = 5'), 'write failed'), 'the note of a failed write');
same('1', (string) $e->val('SELECT COUNT(*) FROM afa_visits WHERE account_id = 5'), 'the archive of the failed account is written alone');
same('0', (string) $e->val('SELECT COUNT(*) FROM afx_entries WHERE account_id = 5'), 'nothing of its index');
same(6, $e->xstate('cursor_id'), 'the cursor went past the failure');
same('0', (string) $e->val('SELECT COUNT(*) FROM zs_afpub_accounts WHERE account_id IN (2, 3, 5)'), 'no public row of an unreadable, empty or failed account');
$e->dst->exec('DROP TRIGGER aft_fail');
af_index_daily($e->w);
same('0', (string) $e->val('SELECT state FROM afx_accounts WHERE id = 5'), 'the daily pass tries the failed account again');

// ---------------- the demo recorder (F-25, AF-20 cases) ----------------
$rec = static function (array $x = []) use ($vis): array {
    $o = aft_player('DEMO', '', '', '0.0.0.0', [$vis('2026-12-14 06:00:00', 7200, '0.0.0.0', ''), $vis('2026-12-14 09:00:00', 3600, '0.0.0.0', '')]);
    $o['time_played'] = 0;
    $o['time_spectator'] = 10800;
    return array_replace($o, $x);
};
$cases = [
    'the signature' => [$rec(), 4],
    'a second, real address' => [$rec(['ips' => [['text' => '0.0.0.0'], ['text' => '203.0.113.9']]]), 0],
    'a visit from a real address' => [$rec(['visits' => [$vis('2026-12-14 06:00:00', 60, '203.0.113.9', '')]]), 0],
    'a computer in a visit' => [$rec(['visits' => [$vis('2026-12-14 06:00:00', 60, '0.0.0.0', 'C0FFEE00000000AA')]]), 0],
    'a computer in the list' => [$rec(['hwids' => [['text' => 'C0FFEE00000000AA']]]), 0],
    'time played' => [$rec(['time_played' => 30]), 0],
    'no address at all' => [$rec(['ips' => [], 'ip' => '']), 0],
];
foreach ($cases as $what => [$o, $want]) {
    $e = new AftEnv();
    $e->record(1, $o);
    $e->pass();
    same($want, (int) $e->val('SELECT state FROM afx_accounts WHERE id = 1'), "demo recorder: $what");
}
$e = new AftEnv();
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);   // the list on: the public set is kept (3.5)
$e->record(1, $rec());
$e->record(2, aft_player('Human', '', '', '0.0.0.0', [$vis('2026-12-14 07:00:00', 60, '0.0.0.0', '')], ['time_played' => 60]));
$e->pass();
foreach (['afx_entries', 'afx_visits', 'afx_profiles', 'afx_account_places', 'zs_afpub_visits', 'zs_afpub_profiles', 'afa_visits', 'afa_days', 'afa_accounts'] as $t) {
    same('0', (string) $e->val("SELECT COUNT(*) FROM $t WHERE account_id = 1"), "a demo recorder has nothing in $t");
}
same('0', (string) $e->val('SELECT COUNT(*) FROM zs_afpub_accounts WHERE account_id = 1'), 'nor a public row');
same('0', (string) $e->val('SELECT COUNT(*) FROM afx_links WHERE a = 1 OR b = 1'), 'nor a link (0.0.0.0 is no shared address)');
same('DEMO', (string) $e->val('SELECT name FROM afx_accounts WHERE id = 1'), 'only its account row');
$e->t += 120;
$e->record(1, $rec(['time_played' => 45]));
$e->pass();
same(0, (int) $e->val('SELECT state FROM afx_accounts WHERE id = 1'), 'an account that stops matching is indexed again');
check((int) $e->val('SELECT COUNT(*) FROM afx_visits WHERE account_id = 1') === 2, 'with its visits');

// ---------------- the public set ----------------
$cols = [];
foreach (['zs_afpub_accounts', 'zs_afpub_visits', 'zs_afpub_profiles', 'zs_afpub_state'] as $t) {
    foreach ($e->dst->query("PRAGMA table_info($t)")->fetchAll() as $c) $cols[] = $c['name'];
}
foreach ($cols as $c) {
    check(!preg_match('/address|computer|steam|country|city|isp|hwid|ip$|place|persona/i', $c), "no forbidden column in the public set ($c)");
}

// ---------------- links (3.7) ----------------
$e = new AftEnv();
$p = static fn(string $n, string $steam, string $hw, array $ips): array => aft_player($n, $steam, $hw, $ips[0], [], ['ips' => array_map(static fn($i) => ['text' => $i], $ips)]);
$e->record(1, $p('Alpha', 'S1111111', 'AAAA000000000001', ['10.1.1.1']));
$e->record(2, $p('Alphb', 'S1111111', 'AAAA000000000002', ['10.1.1.1']));       // Steam and address
$e->record(3, $p('Gamma', '', 'AAAA000000000001', ['10.1.1.7']));                // computer of 1, network of 1 and 2
$e->record(4, $p('Delta', '', 'AAAA000000000009', ['10.9.9.9']));                // nothing in common
$e->pass(['links' => true]);
$links = [];
foreach ($e->rows('SELECT a, b, bits, score, signals FROM afx_links ORDER BY a, b') as $l) $links[$l['a'] . '-' . $l['b']] = [(int) $l['bits'], (int) $l['score'], (int) $l['signals']];
$sim12 = af_similarity_plain(af_name_plain('Alpha'), af_name_plain('Alphb'));
[$score12] = af_link_score(AF_LINK_STEAM | AF_LINK_ADDRESS, true, $sim12);
same([AF_LINK_STEAM | AF_LINK_ADDRESS, $score12], array_slice($links['1-2'], 0, 2), 'Steam and address, no network beside the address');
same(AF_LINK_COMPUTER | AF_LINK_NETWORK, $links['1-3'][0], 'computer and network');
same(AF_LINK_NETWORK, $links['2-3'][0], 'network only');
check(!isset($links['1-4']) && !isset($links['2-4']) && !isset($links['3-4']), 'no link without anything in common');
same(0, $e->xstate('links_dirty'), 'links counted');
// limits: a computer of more accounts than MultiAccountMaxSharedComputer says nothing, exactly at the limit counts;
// a network with more address entries than MultiAccountMaxShared says nothing
// (the settings as 2.2.0 publishes them, af_setedit.inc AfSettingsJson: [Website] from the file and in use - AF220-07;
// the table with one column more, as AF-21 may add it: it is read by the names of its columns)
$settings = json_encode(['hash' => 'abc', 'active' => true, 'warnings' => 0, 'gen' => 1,
    'website' => ['WebState' => 1, 'WebSettings' => 0, 'WebVerdicts' => 0, 'WebRetentionFloor' => 30],
    'website_in_use' => ['WebState' => 1, 'WebSettings' => 1, 'WebVerdicts' => 1, 'WebRetentionFloor' => 30],
    'keys' => [['section' => 'MultiAccounts', 'key' => 'MultiAccountMaxSharedComputer', 'type' => 'int', 'min' => 2, 'max' => 5000, 'value' => '2', 'set' => true, 'def' => '200', 'class' => 'W'],
        ['section' => 'MultiAccounts', 'key' => 'MultiAccountMaxShared', 'type' => 'int', 'min' => 2, 'max' => 1000, 'value' => '3', 'set' => true, 'def' => '20', 'class' => 'W']],
    'readonly' => []]);
$e = new AftEnv();
$e->src->exec('ALTER TABLE af_web_servers ADD COLUMN seq INTEGER NOT NULL DEFAULT 0');
$e->src->prepare("INSERT INTO af_web_servers (server_id, version, codepage, settings, seq) VALUES (1, '2.2.0', 1250, ?, 7)")->execute([$settings]);
$e->record(1, $p('One', '', 'BBBB000000000001', ['172.16.5.1']));
$e->record(2, $p('Two', '', 'BBBB000000000001', ['172.16.6.1']));                // computer of 2 accounts: = limit
$e->record(3, $p('Three', '', 'CCCC000000000001', ['172.16.7.1', '172.16.7.2']));
$e->record(4, $p('Four', '', 'CCCC000000000001', ['172.16.7.3']));
$e->record(5, $p('Five', '', 'CCCC000000000001', ['172.16.8.1']));              // computer of 3 accounts: over the limit
$e->pass(['links' => true]);
$bits = [];
foreach ($e->rows('SELECT a, b, bits FROM afx_links') as $l) $bits[$l['a'] . '-' . $l['b']] = (int) $l['bits'];
same(AF_LINK_COMPUTER, $bits['1-2'] ?? null, 'a computer exactly at the limit counts');
check(!isset($bits['3-5']) && !isset($bits['4-5']), 'a computer over the limit says nothing');
same(AF_LINK_NETWORK, $bits['3-4'] ?? null, 'a network of 2 accounts counts');
$e->t += 600;
$e->record(6, $p('Six', '', 'DDDD000000000001', ['172.16.7.4']));               // the network now has 4 addresses, but 3 accounts
$e->pass(['links' => true]);
same('3', (string) $e->val('SELECT COUNT(*) FROM afx_links WHERE a IN (3, 4) AND b IN (4, 6)'), 'a network of 3 accounts (= the limit) counts, however many addresses they had');
$e->t += 600;
$e->record(7, $p('Seven', '', 'EEEE000000000001', ['172.16.7.5']));
$e->pass(['links' => true]);
same('0', (string) $e->val('SELECT COUNT(*) FROM afx_links WHERE bits = ' . AF_LINK_NETWORK), 'a network of more accounts than the limit says nothing');
$e = new AftEnv();
$e->record(1, $p('Many', '', 'AAAA000000000001', array_map(static fn(int $n): string => "172.16.9.$n", range(1, 20))));
$e->record(2, $p('Other', '', 'BBBB000000000001', ['172.16.9.99']));
$e->pass(['links' => true]);
same('1', (string) $e->val('SELECT COUNT(*) FROM afx_links WHERE a = 1 AND b = 2'), 'twenty addresses of one account do not fill the network of another');

// ---------------- ZitroStats profiles (F-11, WWW-09) ----------------
$e = new AftEnv(['servers' => [1 => 1, 2 => 2]]);
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);   // the list on: the public set is kept (3.5)
[$s32, $s64] = af_steam_forms('S1234567');
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES
    (1, 10, 'Kowal', '$s64', NULL), (2, 20, 'kowal', NULL, NULL), (1, 11, 'Nosteam', NULL, 'H:" . md5('ABCDEF0000000001') . "'),
    (1, 12, 'Byname', NULL, NULL), (2, 21, 'Other', '$s32', NULL)");
$e->record(1, aft_player('Kowal', 'S1234567', 'AB00000000000001', '192.0.2.40', []));
$e->record(2, aft_player('Nosteam', '', 'abcdef0000000001', '192.0.2.41', []));
$e->record(3, aft_player('Byname', '', '', '192.0.2.42', []));
$e->pass();
$how = [];
foreach ($e->rows('SELECT account_id, server_id, profile_id, how FROM afx_profiles ORDER BY account_id, server_id, profile_id') as $r) $how[] = implode(':', $r);
same(['1:1:10:1', '1:2:21:1', '2:1:11:2', '3:1:12:3'], $how, 'how: Steam (both forms) before the name, the computer\'s key, the name alone');
same($how, array_map(static fn($r) => implode(':', $r), $e->rows('SELECT account_id, server_id, profile_id, how FROM zs_afpub_profiles ORDER BY account_id, server_id, profile_id')),
    'the public set has the same links (how says which may be shown)');
// a profile made later joins at the next refresh (every 10 minutes for the accounts of the last 30 days)
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES (2, 22, 'Byname', NULL, NULL)");
$e->t += 601;
af_profiles_refresh($e->w);
same('2', (string) $e->val('SELECT COUNT(*) FROM afx_profiles WHERE account_id = 3'), 'a later profile is linked by the refresh');
// ---- by the computer, as the game finds an account (7.32.0): the accounts the games share in the database say whose it is
$e = new AftEnv(['servers' => [1 => 1, 2 => 2]]);
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam) VALUES (1, 30, 'Before', NULL), (1, 31, 'Wobbly', 'S555'), (2, 40, 'Elsewhere', NULL),
    (1, 32, 'Moved', NULL), (1, 33, 'Now on Steam', 'S556')");
$e->record(1, aft_player('Wobbly', '', 'c0ffee00001', '192.0.2.50', []));      // called as somebody else's profile, on the computer of #30 and of #40 there
$e->record(2, aft_player('Someone', '', 'C0FFEE00002', '192.0.2.51', []));     // the account of this computer is one of Steam now
$e->record(3, aft_player('Steamer', 'S777', 'C0FFEE00003', '192.0.2.52', []));  // Steam knows no profile of this player here: the computer does
$e->record(4, aft_player('Reused', '', 'C0FFEE00009', '192.0.2.53', []));      // the number of this computer's profile was given to another one since
$e->record(5, aft_player('Wobbly', 'S555', 'C0FFEE00001', '192.0.2.54', []));  // Steam first, the computer of somebody else after it
$e->pass();
$found = static fn(): array => array_map(static fn(array $r): string => implode(':', $r), $e->rows('SELECT account_id, server_id, profile_id, how FROM zs_afpub_profiles ORDER BY 1, 2, 3'));
same(['1:1:31:3', '5:1:31:1'], $found(), 'without the tables of the shared accounts: by Steam, else the name');
$key = static fn(string $computer): string => hash('sha256', 'hw:' . $computer);
$e->dst->exec('CREATE TABLE zs_account_members (server_id INTEGER, profile_id INTEGER, born TEXT, account_id INTEGER)');
$e->dst->exec("INSERT INTO zs_account_members VALUES (1, 30, '40E6000000000002', 5), (2, 40, '40E6000000000001', 5), (1, 99, '40E6000000000001', 5), (1, 33, '40E6000000000001', 6),
    (1, 32, '40E6000000000001', 8), (1, 30, '40E6000000000001', 9)");
$e->dst->exec('CREATE TABLE zs_account_aliases (alias_key TEXT PRIMARY KEY, account_id INTEGER)');
$e->dst->exec("INSERT INTO zs_account_aliases VALUES ('{$key('C0FFEE00001')}', 5), ('{$key('C0FFEE00002')}', 6), ('{$key('C0FFEE00009')}', 9)");
$e->dst->exec('CREATE TABLE zs_account_computers (computer TEXT, net TEXT, account_id INTEGER, seen INTEGER)');
$e->dst->exec("INSERT INTO zs_account_computers VALUES ('{$key('C0FFEE00003')}', '192.0.2', 8, 1), ('{$key('C0FFEE00003')}', '198.51.100', 8, 2)");
// nobody of them played in the last 30 days: the new rule goes through every account once
$e->t += 40 * 86400;
$rule = (int) $e->val("SELECT value FROM afx_state WHERE name = 'profiles_rule'");
$e->pass();
same(['1:1:30:2', '1:2:40:2', '3:1:32:2', '5:1:31:1', '5:2:40:2'], $found(), 'by the computer, never one of Steam, one that is gone or one whose number is somebody else\'s now');
same($rule + 1, (int) $e->val("SELECT value FROM afx_state WHERE name = 'profiles_rule'"), 'the worker keeps that it has seen them');

$e = new AftEnv(['servers' => [1 => 1, 2 => 2]]);
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES
    (1, 10, 'Kowal', '$s64', NULL), (2, 20, 'kowal', NULL, NULL), (1, 11, 'Nosteam', NULL, 'H:" . md5('ABCDEF0000000001') . "'),
    (1, 12, 'Byname', NULL, NULL), (2, 21, 'Other', '$s32', NULL), (2, 22, 'Byname', NULL, NULL)");
$e->record(1, aft_player('Kowal', 'S1234567', 'AB00000000000001', '192.0.2.40', []));
$e->record(2, aft_player('Nosteam', '', 'abcdef0000000001', '192.0.2.41', []));
$e->record(3, aft_player('Byname', '', '', '192.0.2.42', []));
$e->pass();
// The profiles cannot be read for a while (the whole table, then only its columns): no link is taken away, the list of
// the last visitors is hidden until the links were made again - also of accounts new since then, also by a new worker.
$said = [];
$e->w->say = static function (string $line) use (&$said): void {
    if (str_contains($line, 'the profiles of ZitroStats')) $said[] = $line;
};
$public = static fn(int $below = 9): array => $e->rows("SELECT account_id, server_id, profile_id, how FROM zs_afpub_profiles WHERE account_id < $below ORDER BY 1, 2, 3");
$shown = static fn(): string => (string) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'visitors'");
$warned = static fn(): bool => in_array('players_failed', array_column(af_state_read($e->dst, [], [], [], $e->t, gmdate('Y-m-d H:i:s', $e->t), $e->src)['warnings'], 0), true);
$e->pass();
$links = $public();
same(['1', false], [$shown(), $warned()], 'the list is shown while the profiles can be read');
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam, steam_id) VALUES (1, 13, 'Late', 'S7654321', NULL)");
$e->dst->exec('ALTER TABLE zs_players RENAME TO zs_players_away');
$e->t += 601;
$e->record(2, aft_player('Nosteam', '', 'abcdef0000000001', '192.0.2.44', []));
$e->record(4, aft_player('Late', 'S7654321', 'AB00000000000004', '192.0.2.45', []));
$e->pass();
same([$links, '0', true], [$public(4), $shown(), $warned()], 'no table of profiles: the links stay, the list is hidden, the panel says why');
$e->dst->exec('CREATE TABLE zs_players (server_id INTEGER, profile_id INTEGER, name TEXT)');
$e->dst->exec("INSERT INTO zs_players VALUES (1, 10, 'Kowal'), (2, 20, 'kowal')");
$e->t += 61;
$e->pass();
$e->w->players = null;      // a worker started now
$e->t += 601;
$e->pass();
same([$links, '0'], [$public(4), $shown()], 'a table without the columns, a new worker: the same');
same(1, count($said), 'one line in the log for all of it');
$e->dst->exec('DROP TABLE zs_players');
$e->dst->exec('ALTER TABLE zs_players_away RENAME TO zs_players');
$e->w->players = null;
$e->pass();
same([1, '0'], [count($e->rows('SELECT * FROM zs_afpub_profiles WHERE account_id = 4 AND how = 1')), $shown()], 'the profiles are back: first the links, also of the new account');
$e->pass();
same([$links, '1', false], [$public(4), $shown(), $warned()], 'then the list');

// ---------------- places and decisions (WWW-43) ----------------
$e = new AftEnv();
$e->record(1, aft_player('Geo', '', 'EE00000000000001', '192.0.2.50', []));
$e->record(2, aft_player('Geo2', '', 'EE00000000000002', '192.0.2.50', []));
$e->src->prepare('INSERT INTO af_db_geo (address, data, looked_up, seq) VALUES (?, ?, ?, ?)')->execute(['192.0.2.50',
    aft_geo(['ip' => '192.0.2.50', 'country' => 'Poland', 'country_code' => 'PL', 'city' => "\xA3\xF3d\x9F", 'isp' => 'Orange', 'mobile' => 1]), aft_td('2026-12-01 10:00:00'), 2]);
$e->src->prepare('INSERT INTO af_db_geo (address, data, looked_up, seq) VALUES (?, ?, ?, ?)')->execute(['192.0.2.99', 'short', 0, 2]);
$e->src->prepare('INSERT INTO af_db_verdicts (a, b, verdict, decided, decided_by, seq) VALUES (1, 2, 1, ?, ?, 2)')->execute([aft_td('2026-12-14 10:00:00'), 'admin']);
$e->pass();
same('Łódź', (string) $e->val('SELECT city FROM afx_geo WHERE address = ?', ['192.0.2.50']), 'a city in the console code page (1250)');
same('1', (string) $e->val('SELECT mobile FROM afx_geo'), 'flags of a place');
same('2', (string) $e->val('SELECT accounts FROM afx_places WHERE country_code = ?', ['PL']), 'two accounts in the place');
same('2', (string) $e->val('SELECT COUNT(*) FROM afx_account_places'), 'each account has the place');
same(1, $e->xstate('geo_bad'), 'a place of a wrong size is counted, not indexed');
same(['1', '2026-12-14 10:00:00', 'admin'], array_values(array_map('strval', $e->rows('SELECT verdict, decided, decided_by FROM afx_verdicts')[0])), 'the decision is copied');
$e->src->exec('UPDATE af_db_verdicts SET verdict = 0, seq = 3');
$e->meta(['seq' => 3]);
$e->pass();
same('0', (string) $e->val('SELECT verdict FROM afx_verdicts WHERE a = 1 AND b = 2'), 'a decision taken back');

// ---------------- the source went back, rebuild, verify, check-source ----------------
$e = new AftEnv();
$e->record(1, aft_player('Back', '', 'FF00000000000001', '192.0.2.60', [$vis('2026-12-14 10:00:00')]));
$e->record(2, aft_player('Forth', '', 'FF00000000000002', '192.0.2.61', [$vis('2026-12-14 10:30:00', 300, '192.0.2.61', 'FF00000000000002')]));
$e->pass();
same(0, af_index_verify($e->w)['differences'], 'verify: no difference after a pass');
// the rows of an account in another order (MariaDB reads them in the order of the primary key): no difference
$e->record(3, aft_player('Zed', '', 'FF00000000000003', '192.0.2.63', [$vis('2026-12-14 10:40:00', 300, '192.0.2.63', 'FF00000000000003')],
    ['names' => [['text' => 'Zed'], ['text' => 'Alpha'], ['text' => 'Mid']], 'ips' => [['text' => '192.0.2.63'], ['text' => '192.0.2.62']]]));
$e->pass();
$rows = $e->rows('SELECT * FROM afx_entries WHERE account_id = 3');
check(count($rows) >= 5, 'several entries of one kind');
$e->dst->exec('DELETE FROM afx_entries WHERE account_id = 3');
foreach (array_reverse($rows) as $r) afw_insert($e->w, 'afx_entries', $r);
same(0, af_index_verify($e->w)['differences'], 'verify: the same entries in another order are no difference');
$e->dst->exec("UPDATE afx_accounts SET name = 'Tampered' WHERE id = 2");
$v = af_index_verify($e->w);
check($v['differences'] >= 1 && in_array(2, $v['ids'], true), 'verify: a changed row is found, with its account');
$archive = aft_dump($e->dst, array_merge(AFT_ARCHIVE, ['afx_audit']));
af_index_rebuild($e->w);
same(0, af_index_verify($e->w)['differences'], 'rebuild: the index agrees again');
$after = aft_dump($e->dst, array_merge(AFT_ARCHIVE, ['afx_audit']));
same($archive, $after, 'rebuild never changes the archive (afa_state included, audit AM1-03) or the journal');
// an account a game writes while the check runs is no difference: it is left out and counted
$n = new AftEnv();
$n->record(1, aft_player('Back', '', 'FF00000000000001', '192.0.2.60', [$vis('2026-12-14 10:00:00')]));
$n->record(2, aft_player('Gone', '', 'FF00000000000002', '192.0.2.61', []));
$n->pass();
$n->record(1, aft_player('Back', '', 'FF00000000000001', '192.0.2.60', [$vis('2026-12-14 10:00:00', 900)]));
$n->record(3, aft_player('Fresh', '', 'FF00000000000003', '192.0.2.62', []));
$v = af_index_verify($n->w);
same([0, 2], [$v['differences'], $v['changed']], 'verify: accounts written since the last pass are no differences');
$n->src->exec('DELETE FROM af_db_profiles WHERE id = 2');
same([2], af_index_verify($n->w)['ids'], 'verify: an account the source no longer has is one');
$n->dst->exec("INSERT INTO afx_jobs (kind, admin, created_at) VALUES ('verify', 'test', CURRENT_TIMESTAMP)");
af_jobs_run($n->w);
same('done: 1 differences, 2 changed meanwhile', (string) $n->val("SELECT result FROM afx_jobs WHERE kind = 'verify'"), 'the job says both');
// ---------------- an index an earlier version built ----------------
$o = new AftEnv();
$steam = ['steam_id' => '76561197960265729', 'fetched' => aft_td('2026-12-14 11:00:00'), 'visible' => 1, 'unsure' => true];
$o->record(1, aft_player('Main', 'S1234567', 'FF00000000000021', '192.0.2.81', [$vis('2026-12-14 10:00:00', 600, '192.0.2.81', 'FF00000000000021')],
    ['names' => [['text' => 'Main', 'logins' => 300], ['text' => 'Second', 'logins' => 10]], 'steam_info' => $steam]));
$o->pass();
$now = static fn(): array => $o->rows('SELECT logins, bans_unsure, state FROM afx_accounts')[0];
same(['logins' => '310', 'bans_unsure' => '1', 'state' => '0'], $now(), 'the logins under every name of the account, the doubt about its bans');
$o->dst->exec('UPDATE afx_accounts SET logins = 300, bans_unsure = 0');
$o->t += 5;
$o->pass();
same('300', $now()['logins'], 'an account that did not change is not read again');
$o->dst->exec("DELETE FROM afx_state WHERE name = 'index_build'");
$o->t += 5;
$archive = aft_dump($o->dst, AFT_ARCHIVE);
$r = $o->pass();
same([1, '310', '1'], [$r['accounts'], $now()['logins'], $now()['bans_unsure']], 'the first pass of a version that takes more from a record reads every account');
same($archive, aft_dump($o->dst, AFT_ARCHIVE), 'without a change to the archive');
$o->t += 5;
same(0, $o->pass()['accounts'], 'once');
$o->dst->exec('ALTER TABLE afx_accounts DROP COLUMN bans_unsure');
$o->dst->exec("DELETE FROM afx_state WHERE name = 'index_build'");
$said = '';
try {
    $o->pass();
} catch (RuntimeException $x) {
    $said = $x->getMessage();
}
check(str_contains($said, 'tools/antifake.sql'), 'without the column of this version the worker stops and names the file to apply');
same('0', (string) $o->val('SELECT state FROM afx_accounts'), 'and marks no account as failed');

// a restored source: seq goes back
$e->meta(['seq' => 1]);
$e->src->exec('UPDATE af_db_profiles SET seq = 1');
$e->t += 30;
$e->pass();
check($e->xstate('source_rewound') > 0, 'source_rewound');
same(1, $e->xstate('src_seq'), 'the index follows the source back');
same(1, $e->astate('pause_source'), 'the archive waits');
// check-source: the columns written beside the record
$c = af_index_check_source($e->w);
same([0, 0], [count($c['mismatch']), count($c['unreadable'])], 'check-source: the columns match the records');
$e->src->exec("UPDATE af_db_profiles SET name = 'Other' WHERE id = 1");
$e->src->exec("UPDATE af_db_profiles SET last_played = '2026-12-14 10:00:01' WHERE id = 2");
$c = af_index_check_source($e->w);
same([1 => ['name'], 2 => ['last_played']], $c['mismatch'], 'check-source: the rows and columns that differ');
same(['name' => 1, 'last_played' => 1], $c['columns'], 'check-source: counts by column');

// ---------------- audit M1: a rebuild after quiet hours, a rebuild job, the list during a rebuild ----------------
// AM1-03 (P-3): the service keeps passing for two quiet hours; a rebuild reads the newest row again, and its age is
// no offset of the clocks - the archive and its state stay as they were
$e = new AftEnv();
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);
$e->record(1, aft_player('Quiet', '', 'FF00000000000011', '192.0.2.71', [$vis('2026-12-14 10:00:00', 600, '192.0.2.71', 'FF00000000000011')]));
$e->record(2, aft_player('Night', '', 'FF00000000000012', '192.0.2.72', [$vis('2026-12-14 11:00:00', 600, '192.0.2.72', 'FF00000000000012')]));
$e->pass();
for ($i = 0; $i < 4; $i++) {
    $e->t += 1800;
    $e->pass();
}
$e->t += 5;
$archive = aft_dump($e->dst, AFT_ARCHIVE);
af_index_rebuild($e->w);
same(null, $e->val("SELECT value FROM afa_state WHERE name = 'clock_offset'"), 'a rebuild after quiet hours measures no offset of the clocks (P-3)');
same($archive, aft_dump($e->dst, AFT_ARCHIVE), 'a rebuild after quiet hours changes no row of the archive, afa_state included');
same('1', (string) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'visitors'"), 'the list is shown again once the rebuilt set is whole');
// a new exchange right after: measured as before
$e->t += 5;
$e->gameT = $e->t - 3;
$e->record(2, aft_player('Night', '', 'FF00000000000012', '192.0.2.72', [$vis('2026-12-14 11:00:00', 600, '192.0.2.72', 'FF00000000000012'),
    $vis('2026-12-14 14:20:00', 60, '192.0.2.72', 'FF00000000000012')]));
$e->pass();
same('-3', (string) $e->val("SELECT value FROM afa_state WHERE name = 'clock_offset'"), 'a fresh exchange still gives the offset of the clocks');
// AM1-02: a rebuild job of the panel (or of --rebuild while the service runs) is done once - the pass of the rebuild
// takes no job, so the same open job never starts it again; AM1-07: the list waits during the rebuild
$e->t += 5;
$e->gameT = null;
$e->dst->exec("INSERT INTO afx_jobs (kind, admin, created_at) VALUES ('rebuild', 'test', CURRENT_TIMESTAMP)");
$depth = 0;
$seen = [];
$e->w->dbClock = function () use ($e, &$depth, &$seen): array {
    $depth = max($depth, count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)));
    if ($depth > 200) throw new RuntimeException('the rebuild job runs inside itself');
    $seen[] = (string) afw_val($e->dst, "SELECT value FROM zs_afpub_state WHERE name = 'visitors'");
    return [gmdate('Y-m-d H:i:s', $e->dbT ?? $e->t), $e->dbT ?? $e->t];
};
$e->pass();
check($depth <= 200, 'a rebuild job does not start itself again (stack depth ' . $depth . ')');
same([['kind' => 'rebuild', 'result' => 'done: 2 accounts']], $e->rows("SELECT kind, result FROM afx_jobs WHERE kind = 'rebuild'"), 'the rebuild job is done once');
check(in_array('0', $seen, true), 'the list is not shown while the rebuilt set is not whole');
same('1', (string) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'visitors'"), 'and shown again after it');
same(0, af_index_verify($e->w)['differences'], 'the index agrees after the rebuild job');

echo "antifake index: passes, differences, cursor, failures, demo recorders, public set, links, profiles, places, decisions, rewind, rebuild, verify and check-source behave\n";
