<?php
// php tests/website/antifake_public.php: 7.10.0 (TEST-06, SEC-02, SEC-03, AP-13). The pages for everybody read only
// the public set (zs_afpub_*) on the website's own connection; the set has no column of an address, a place, a
// computer, Steam or a name of a visit, and no technical account. The code of the site and of the worker locks
// nothing of the games' tables, writes none of them and puts no request data into SQL. The list of the last visitors
// leaves out an account whose any matched profile (Steam, computer or only the name) belongs to someone who hides the
// activity - the same for every viewer - and the cache holds only that filtered list; community_hidden_batch() gives
// what community_hidden_parts() gives each owner. Every word of the pages exists in English and Polish.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

const W = AFT_ROOT . '/website/';
$src = static fn(string $f): string => (string) file_get_contents(W . $f);
// the code without its comments
$code = static function (string $f): string {
    $out = '';
    foreach (token_get_all((string) file_get_contents(W . $f)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

// ---------------- the sources ----------------
$public = ['lib/antifake_public.php', 'lib/profile_hide.php', 'pages/visitors.php', 'pages/privacy.php'];
foreach ($public as $f) {
    foreach (['af_db(', 'af_cfg(', 'afx_', 'afa_', 'antifake_query', 'antifake_index', "'/antifake.php'"] as $bad) {
        check(!str_contains($code($f), $bad), "$f does not use $bad");
    }
    foreach (['is_admin(', 'community_viewer(', 'community_profile_hidden(', 'player_current('] as $viewer) {
        check(!str_contains($code($f), $viewer), "$f does not depend on the viewer ($viewer)");
    }
}
$card = $code('pages/server.php');
$card = substr($card, (int) strpos($card, 'function server_visitors_card'), 600);
check(str_contains($card, "require_once __DIR__ . '/../lib/antifake_public.php'") && !str_contains($card, 'af_db(') && !str_contains($card, 'af_cfg('),
    'the card of the server page loads only the public library');
// the columns of the public set
preg_match_all('/CREATE TABLE IF NOT EXISTS (zs_afpub_\w+) \((.*?)\)\s*ENGINE/s', $src('tools/antifake-site.sql'), $tables, PREG_SET_ORDER);
$allowed = ['zs_afpub_accounts' => ['account_id', 'name', 'last_visit', 'updated_at'], 'zs_afpub_visits' => ['account_id', 'pos', 'started', 'seconds', 'servers'],
    'zs_afpub_profiles' => ['account_id', 'server_id', 'profile_id', 'how'], 'zs_afpub_state' => ['name', 'value', 'note'],
    // 7.11.0 (WWW-32): "My AntiFake data" - an ask of a signed-in person and the answer for that person alone (10 minutes)
    'zs_afpub_own_asks' => ['id', 'owner', 'profiles', 'created_at', 'done_at', 'result'], 'zs_afpub_own' => ['ask_id', 'owner', 'made_at', 'expires_at', 'data']];
check(count($tables) === 6, 'six public tables (two of them for My AntiFake data)');
foreach ($tables as [, $table, $body]) {
    preg_match_all('/^\s*(?!PRIMARY|KEY|UNIQUE)(\w+)\s/m', str_replace(', ', ",\n  ", $body), $cols);
    check(array_diff($cols[1], $allowed[$table]) === [], "$table has only " . implode(', ', $allowed[$table]));
}
// no lock of the games' tables, no write of them, no request data in SQL (SEC-03)
$all = array_merge($public, ['lib/antifake.php', 'lib/antifake_index.php', 'lib/antifake_check.php', 'lib/antifake_query.php', 'lib/antifake_codec.php', 'tools/antifake-worker.php'], AFT_PANEL);
foreach ($all as $f) {
    $c = $code($f);
    check(!preg_match('/FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE|LOCK\s+TABLES/i', $c), "$f locks nothing");
    check(!preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+[`"]?af_db_/i', $c), "$f writes no af_db_ table");
    foreach (explode("\n", $c) as $n => $line) {
        if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|ORDER BY|LIMIT)\b/', $line) && preg_match('/\.\s*(\$_(GET|POST|REQUEST|COOKIE)|get_str\(|get_int\(|post_str\()/', $line)) {
            check(false, "$f:" . ($n + 1) . ' puts request data into SQL');
        }
    }
}
check(str_contains($code('pages/visitors.php'), "header('X-Robots-Tag: noindex, nofollow');"), '?p=visitors tells search engines to stay away');

// ---------------- the public set and the list ----------------
$e = new AftEnv(['servers' => [1 => 1]], '2026-12-14 20:00:00');
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam) VALUES (1, 10, 'Zenek', 'S100031676'), (1, 11, 'Kowal', NULL), (1, 12, 'Ola', NULL)");
$e->record(1, aft_player('Zenek', 'S100031676', 'A1B2C3D4E5F60701', '198.18.1.10', [aft_visit('2026-12-14 18:00:00', 600, '198.18.1.10', 'A1B2C3D4E5F60701')]));
$e->record(2, aft_player('Kowal', '', 'A1B2C3D4E5F60702', '198.18.2.10', [aft_visit('2026-12-14 17:00:00', 900, '198.18.2.10', 'A1B2C3D4E5F60702')]));
$e->record(3, aft_player('Ola', '', 'A1B2C3D4E5F60703', '198.18.3.10', [aft_visit('2026-12-14 19:58:30', 1200, '198.18.3.10', 'A1B2C3D4E5F60703')]));
$e->record(4, aft_player('DEMO', '', '', '0.0.0.0', [aft_visit('2026-12-14 10:00:00', 30000, '0.0.0.0', '')], ['time_played' => 0]));
$e->site(['pub_visitors' => true, 'pub_unknown_ok' => true]);
// the archive has measured the game's clock (the same as the database's): "plays now" may be said
af_astate_set($e->w, 'clock_offset', 0);
$e->pass();
$ids = array_map('intval', array_column($e->rows('SELECT account_id FROM zs_afpub_accounts ORDER BY account_id'), 'account_id'));
same([1, 2, 3], $ids, 'the public set: the three players, not the recorder');
same(1, (int) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'visitors'"), 'the list may be shown');

// the website around lib/antifake_public.php, on the same database
$db = $e->dst;
// UNHEX(): SQLite 3.41+ has it (PHP 8.4, 8.5); the older one of PHP 8.0 gets it here
try {
    $db->query("SELECT unhex('41')");
    $blob = PDO::PARAM_LOB;
} catch (PDOException $x) {
    // its answer is text, so the owners are kept as text there
    $db->sqliteCreateFunction('UNHEX', static fn($h) => $h === null ? null : hex2bin((string) $h), 1);
    $blob = PDO::PARAM_STR;
}
foreach (['zs_web_members', 'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_member_events', 'zs_web_moderation_log', 'zs_web_ratings'] as $t) $db->exec("CREATE TABLE $t (id INTEGER)");
$db->exec('CREATE TABLE zs_web_member_privacy (owner BLOB, hidden TEXT, updated INTEGER)');
$db->exec('CREATE TABLE zs_web_login_directory (server_id INTEGER, profile_id INTEGER, account_id INTEGER, vote_key TEXT, account_stamp TEXT)');
$db->exec('CREATE TABLE zs_web_profile_links (owner BLOB, linked BLOB)');
$db->exec("INSERT INTO zs_web_login_directory VALUES (1, 11, 0, '', 'stampK'), (1, 12, 0, '', 'stampO')");
$GLOBALS['aft_queries'] = 0;
$GLOBALS['aft_admin'] = false;
function db(): PDO { return $GLOBALS['aft_db']; }
function q(string $sql, array $args = []): PDOStatement { $GLOBALS['aft_queries']++; $st = db()->prepare($sql); $st->execute(array_values($args)); return $st; }
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function row(string $sql, array $args = []): ?array { $r = q($sql, $args)->fetch(PDO::FETCH_ASSOC); return $r === false ? null : $r; }
// the database's clock is the game's (afpub_now)
function val(string $sql, array $args = []) { if ($sql === 'SELECT NOW()') return '2026-12-14 20:00:00'; $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function has_table(string $t): bool { return (bool) db()->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . db()->quote($t))->fetchColumn(); }
function rating_key(): string { return str_repeat('ab', 32); }
function site_state_path(string $f): string { return sys_get_temp_dir() . '/zs-afpub-test-' . $f; }
function read_json_file(string $p): array { return ['pub_visitors' => true, 'visitors_rows' => 100, 'visitors_span' => '0']; }
function cfg(string $k, $d = null) { return $k === 'servers' ? [1 => 'Climb'] : $d; }
function is_admin(): bool { return $GLOBALS['aft_admin']; }
function url(array $p): string { return '?' . http_build_query($p); }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function site_icon(string $k): string { return ''; }
function soc_ago(int $t): string { return 'ago'; }
function fmt_num($n, int $d = 0): string { return number_format((float) $n, $d); }
function fmt_hours($s): string { return (string) $s; }
$GLOBALS['aft_db'] = $db;
const ZS_ROOT = AFT_ROOT . '/website';
touch(site_state_path('community-gc.stamp'));
require_once W . 'lib/lang.php';
require_once W . 'lib/player_auth.php';
require_once W . 'lib/community.php';
require_once W . 'lib/profile_links.php';
require_once W . 'lib/antifake_public.php';

$owner = static fn(string $identity): string => community_owner($identity);
$ins = $db->prepare('INSERT INTO zs_web_member_privacy (owner, hidden, updated) VALUES (?, ?, 1)');
// the owner as a BLOB, as MariaDB keeps BINARY(32)
$hide = static function (string $identity, string $parts) use ($ins, $owner, $blob): void {
    $ins->bindValue(1, hex2bin($owner($identity)), $blob);
    $ins->bindValue(2, $parts);
    $ins->execute();
};
// Zenek hides the activity of his Steam profile; Kowal (matched to his profile by the name only) too; Ola the statistics
$hide('steam:' . (76561197960265728 + 100031676), 'activity,stats');
$hide('game:1:11:stampK', 'activity');
$hide('game:1:12:stampO', 'stats');
$how = [];
foreach ($e->rows('SELECT account_id, profile_id, how FROM zs_afpub_profiles') as $r) $how[(int) $r['account_id']] = [(int) $r['profile_id'], (int) $r['how']];
same([1 => [10, 1], 2 => [11, 3], 3 => [12, 3]], $how, 'the profiles: Zenek by Steam, Kowal and Ola by the name only');

// the batch is the owners' own answer
$batch = community_hidden_batch(1, [10, 11, 12, 99]);
foreach ([10, 11, 12] as $pid) {
    $o = community_profile_owner(1, $pid);
    same($o === null ? [] : community_hidden_parts($o), $batch[$pid], "community_hidden_batch of profile $pid = community_hidden_parts of its owner");
}
same([], $batch[99], 'a profile nobody can sign in with hides nothing');
same([10 => ['activity' => true, 'stats' => true], 11 => ['activity' => true], 12 => ['stats' => true]], array_intersect_key($batch, [10 => 1, 11 => 1, 12 => 1]),
    'what each owner hides');

check(afpub_visible(), 'the list is visible');
foreach ([false, true] as $admin) {
    $GLOBALS['aft_admin'] = $admin;
    $list = afpub_list('0');
    same(['Ola'], array_column($list, 'name'), 'the list for ' . ($admin ? 'an admin' : 'a guest') . ': Zenek (Steam) and Kowal (the name only) hide the activity');
}
same(true, $list[0]['now'], 'Ola still plays (a visit that went on 2 minutes ago)');
same(1, (int) $e->val("SELECT value FROM zs_afpub_state WHERE name = 'clock_known'"), 'the public set says the clock is known');
same(null, $list[0]['profile'], 'a profile matched by the name only is no link');
$before = $GLOBALS['aft_queries'];
afpub_list('0');
same($before, $GLOBALS['aft_queries'], 'the second ask comes from the cache');
$key = 'list.0.' . afpub_limit() . '.' . (afpub_state()['updated'] ?? 0);
same(['Ola'], array_column(afpub_cache($key), 'name'), 'the cache holds the filtered list only');
// found by the computer it is one, whatever the player is called now; of several the one that played last, and one of Steam first
$e->dst->exec("INSERT INTO zs_players (server_id, profile_id, name, last_seen) VALUES (1, 13, 'Ola before', '2026-12-14 19:59:00'), (2, 14, 'Ola on Steam', '2026-11-01 10:00:00')");
$link = static function (string $rows) use ($e): ?array {
    static $n = 0;
    $e->dst->exec('DELETE FROM zs_afpub_profiles WHERE account_id = 3');
    if ($rows !== '') $e->dst->exec("INSERT INTO zs_afpub_profiles (account_id, server_id, profile_id, how) VALUES $rows");
    // another pass of the worker: the lists kept until now are old
    $e->dst->exec("UPDATE zs_afpub_state SET value = value + 1 WHERE name = 'updated'");
    afpub_state(true);
    $list = afpub_list('7');
    same(['Ola'], array_column($list, 'name'), 'the list, once more ' . ++$n);
    return $list[0]['profile'];
};
same([1, 12], $link('(3, 1, 12, 2)'), 'a profile found by the computer is a link');
same([1, 13], $link('(3, 1, 12, 2), (3, 1, 13, 2)'), 'of two the one that played last');
same([2, 14], $link('(3, 1, 13, 2), (3, 2, 14, 1)'), 'the one of Steam before the one of the computer');
same(null, $link('(3, 1, 99, 2)'), 'a profile that is gone is no link');
same(null, $link('(3, 1, 12, 3)'), 'and the name alone still is none');
// somebody who only looked in is not on it; short visits add up
foreach ([[901, 'Looked in', 140], [902, 'Stayed', 180]] as [$id, $name, $seconds]) {
    q("INSERT INTO zs_afpub_accounts (account_id, name, last_visit, updated_at) VALUES (?, ?, '2026-12-14 11:00:00', '2026-12-14 11:00:00')", [$id, $name]);
    foreach (['10:00:00', '11:00:00'] as $pos => $at) q("INSERT INTO zs_afpub_visits (account_id, pos, started, seconds, servers) VALUES (?, ?, ?, ?, 1)", [$id, $pos, "2026-12-14 $at", $seconds]);
}
same(['Ola', 'Stayed'], array_column(afpub_list('1'), 'name'), 'five minutes in the period put a player on the list');
// the HTML of the card and the table: no address, computer or Steam
$html = afpub_card() . afpub_table($list);
check(!preg_match('/198\.18\.|0\.0\.0\.0|A1B2C3D4|S1000|7656119/', $html), 'the card shows no address, computer or Steam');
check(str_contains($html, 'Ola') && !str_contains($html, 'Zenek') && !str_contains($html, 'Kowal'), 'the card lists Ola only');

// ---------------- the words of the public pages ----------------
$words = site_translations();
$n = 0;
foreach (array_merge($public, ['lib/layout.php']) as $f) {
    preg_match_all("/\\bt\\('((?:af|part)_[a-z0-9_]+)'/", $code($f), $m);
    foreach (array_unique($m[1]) as $k) {
        foreach (['en', 'pl'] as $l) check(isset($words[$l][$k]), "$f: the $l word $k");
        $n++;
    }
}
check($n > 40, "$n words of the public pages in both languages");
check(str_contains($words['pl']['part_activity_help'], 'odwiedzających') && str_contains($words['en']['part_activity_help'], 'last visitors'),
    'the part "activity" of the privacy of an account names the list');
// audit M2 (AM2-06): the profiles of an ask of "My AntiFake data" are whole entries within the 255 characters of the
// column (a value cut there would name another profile), 20 at most, no doubles
$long = afpub_own_profiles(['profiles' => array_map(static fn(int $i): array => ['server_id' => 999999, 'profile_id' => 100000000 + $i], range(1, 30))]);
check(strlen($long) <= 255 && count(explode(',', $long)) === 15 && preg_match('/^(?:999999:1000000\d\d,)*999999:1000000\d\d$/D', $long) === 1, "a long list keeps whole entries: $long");
same('1:5,2:7', afpub_own_profiles(['profiles' => [['server_id' => 1, 'profile_id' => 5], ['server_id' => 1, 'profile_id' => 5], ['server_id' => 2, 'profile_id' => 7], ['x']]]),
    'no doubles, no broken entry');
same(20, count(explode(',', afpub_own_profiles(['profiles' => array_map(static fn(int $i): array => ['server_id' => 1, 'profile_id' => $i], range(1, 25))]))), '20 profiles at most');
@unlink(site_state_path('community-gc.stamp'));
echo "antifake public: the public pages read the public set only, the list leaves out the hidden activity for everybody, no lock or write of the games' tables\n";
