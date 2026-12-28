<?php
// php tests/website/fightlog_pages.php: 7.12.0 (KL-23, PLAN.md 9.10, 9.12, SEC-16). The pages and cards of the fight log
// on a database in memory whose tables are made from the library's own column lists (source_dll/zs_fightlog.pas), the
// details being the records of the real packer (fixtures/fightlog). Privacy: a player who hides the statistics or the
// activity of his profile is "hidden player" without a name or a link on the list of the server, on the cards and on
// the fight page (the detail, the tables, the notes of the HUD) - for a guest, for another player, for the admin and
// for himself - and the cache holds only that; the filter of an opponent never finds him; his own card stays for
// himself and the admins (pages/player.php). Accounts: merged (a chain), detached, removed on request, gone. The
// list: newest first, pages by the number of the fight without gaps or repeats, the weapon and the teammates as
// filters, a window of numbers for a filtered page. No table or a log switched off without fights: no card, and the
// routes answer that the log is off. The pages are never indexed; nothing of the request goes into SQL.
declare(strict_types=1);

const W = __DIR__ . '/../../website/';
const ZS_ROOT = __DIR__ . '/../../website';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
}

function same($want, $got, string $what): void
{
    if ($want !== $got) throw new RuntimeException('FAILED: ' . $what . "\n  want " . var_export($want, true) . "\n  got  " . var_export($got, true));
}

// ---------------- the sources ----------------
$code = static function (string $f): string {
    $out = '';
    foreach (token_get_all((string) file_get_contents(W . $f)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};
foreach (['lib/fightlog.php', 'pages/fights.php'] as $f) {
    $c = $code($f);
    check(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|FOR\s+UPDATE|LOCK\s+TABLES)\b/i', $c), "$f reads only");
    foreach (['is_admin(', 'community_viewer(', 'community_profile_hidden(', 'player_current(', 'remote_addr', 'REMOTE_ADDR'] as $bad) {
        check(!str_contains($c, $bad), "$f does not depend on the viewer or the address ($bad)");
    }
    foreach (explode("\n", $c) as $n => $line) {
        if (preg_match('/\b(SELECT|WHERE|ORDER BY|LIMIT)\b/', $line) && preg_match('/\.\s*(\$_(GET|POST|REQUEST|COOKIE)|get_str\(|get_int\(|post_str\()/', $line)) {
            check(false, "$f:" . ($n + 1) . ' puts request data into SQL');
        }
    }
}
$pages = $code('pages/fights.php');
check(str_contains($pages, "header('X-Robots-Tag: noindex, nofollow');") && str_contains($pages, "client_rate_ok('fights', FL_RATE, 60)"), 'the pages: noindex and a limit of requests');
foreach (['page_fights', 'page_fight'] as $fn) {
    $body = substr($pages, (int) strpos($pages, "function $fn(): void"), 160);
    check(str_contains($body, 'fl_page_open($sid)'), "$fn opens with fl_page_open");
}
check(str_contains($code('lib/fightlog.php'), 'community_hidden_batch($sid'), 'the hidden profiles come from the shared function of M1 (WWW-39)');
$player = $code('pages/player.php');
check(str_contains($player, "\$showFights = !isset(\$hide['stats']) && !isset(\$hide['activity']) && fl_on(\$sid);"), 'the card of a profile: gone for the others when he hides his statistics or activity');
check(str_contains($code('index.php'), "'fights' => 'fights.php', 'fight' => 'fights.php'"), 'the two routes');
check(str_contains($code('pages/public.php'), 'echo server_fights_card();'), 'the card of the server page');
check(str_contains($code('lib/server_ops.php'), 'echo fl_admin_line($sid);'), 'the line of Admin -> Server data');
check(str_contains($code('pages/privacy.php'), 'fl_privacy_paragraphs()'), 'the paragraph of the page Privacy');

// ---------------- the database ----------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
try {
    $db->query("SELECT unhex('41')");
    $blob = PDO::PARAM_LOB;
} catch (PDOException $x) {
    $db->sqliteCreateFunction('UNHEX', static fn($h) => $h === null ? null : hex2bin((string) $h), 1);
    $blob = PDO::PARAM_STR;
}
// the tables of the fight log as the library makes them (FIGHT_COLS, FIGHT_STATE_COLS, FIGHT_ACC_COLS and the keys)
$pas = (string) file_get_contents(__DIR__ . '/../../source_dll/zs_fightlog.pas');
$table = static function (string $const, string $name) use ($pas, $db): array {
    check((bool) preg_match('/' . $const . ': array\[0\.\.\d+\] of AnsiString = \((.*?)\);/s', $pas, $m), "$const in zs_fightlog.pas");
    preg_match_all("/'((?:[^']|'')*)'/", $m[1], $cols);
    $defs = [];
    $names = [];
    foreach ($cols[1] as $col) {
        $col = str_replace("''", "'", $col);
        [$n, $type] = explode(' ', $col, 2);
        $names[] = $n;
        $kind = preg_match('/^(INT|BIGINT|TINYINT|SMALLINT)/', $type) ? 'INTEGER' : (str_starts_with($type, 'VARBINARY') ? 'BLOB' : 'TEXT');
        $defs[] = $n . ' ' . $kind . (preg_match("/DEFAULT ('[^']*'|-?\d+)/", $type, $d) ? ' DEFAULT ' . $d[1] : '');
    }
    $db->exec("CREATE TABLE $name (" . implode(', ', $defs) . ')');
    return $names;
};
$fightCols = $table('FIGHT_COLS', 'zs_fights');
same(['server_id', 'fight_id', 'at_time', 'map_name', 'victim_id', 'victim_name', 'killer_id', 'killer_name', 'kind', 'weapon', 'flags', 'zone', 'dist_px',
    'flight_ms', 'dodge', 'lost', 'gained', 'assists', 'life_ms', 'events', 'missed', 'bytes', 'detail'], $fightCols, 'the columns of zs_fights');
$table('FIGHT_STATE_COLS', 'zs_fight_state');
$table('FIGHT_ACC_COLS', 'zs_fight_accounts');
$db->exec('CREATE UNIQUE INDEX k1 ON zs_fights (server_id, fight_id)');
$db->exec('CREATE TABLE zs_players (server_id INTEGER, profile_id INTEGER, name TEXT, site_steam TEXT)');
foreach (['zs_web_members', 'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_member_events', 'zs_web_moderation_log', 'zs_web_ratings'] as $t) $db->exec("CREATE TABLE $t (id INTEGER)");
$db->exec('CREATE TABLE zs_web_member_privacy (owner BLOB, hidden TEXT, updated INTEGER)');
$db->exec('CREATE TABLE zs_web_login_directory (server_id INTEGER, profile_id INTEGER, account_id INTEGER, vote_key TEXT, account_stamp TEXT)');
$db->exec('CREATE TABLE zs_web_profile_links (owner BLOB, linked BLOB)');

// ---------------- the website around lib/fightlog.php ----------------
$GLOBALS['q'] = 0;
$GLOBALS['admin'] = false;
$GLOBALS['errors'] = [];
$GLOBALS['tables'] = true;
function db(): PDO { return $GLOBALS['db']; }
function q(string $sql, array $args = []): PDOStatement { $GLOBALS['q']++; $st = db()->prepare($sql); $st->execute(array_values($args)); return $st; }
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function row(string $sql, array $args = []): ?array { $r = q($sql, $args)->fetch(PDO::FETCH_ASSOC); return $r === false ? null : $r; }
function val(string $sql, array $args = []) { $v = q($sql, $args)->fetchColumn(); return $v === false ? null : $v; }
function has_table(string $t): bool
{
    if (!$GLOBALS['tables'] && str_starts_with($t, 'zs_fight')) return false;
    return (bool) db()->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . db()->quote($t))->fetchColumn();
}
function rating_key(): string { return str_repeat('ab', 32); }
function site_state_path(string $f): string { return sys_get_temp_dir() . '/zs-fl-test-' . $f; }
function cfg(string $k, $d = null) { return $k === 'servers' ? [2 => 'RSCS'] : $d; }
function is_admin(): bool { return $GLOBALS['admin']; }
function url(array $p): string { return '?' . http_build_query(array_filter($p, static fn($v) => $v !== null && $v !== '')); }
function base_path(): string { return '/'; }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function site_icon(string $k): string { return ''; }
function fmt_num($n, int $d = 0): string { return number_format((float) $n, $d, '.', "\u{00A0}"); }
function fmt_date($dt, bool $time = true): string { return $dt === null ? '-' : substr((string) $dt, 0, $time ? 19 : 10); }
function server_id(): int { return $GLOBALS['sid'] ?? 2; }
function server_name(): string { return 'RSCS'; }
function get_int(string $k, int $d = 0): int { $v = $_GET[$k] ?? null; return is_string($v) && preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : $d; }
function get_str(string $k, int $max = 64): string { $v = $_GET[$k] ?? ''; return is_string($v) ? mb_substr(trim($v), 0, $max) : ''; }
function client_rate_ok(string $what, int $limit, int $seconds): bool { return true; }
function client_rate_refuse(int $seconds, bool $json = false): void { throw new RuntimeException('refused'); }
function page_head(string $title, string $active = '', string $description = '', array $canonical = []): void { echo "<title>$title</title>"; }
function page_foot(): void {}
function more_text(string $text, string $label = ''): string { return "<details><summary>$label</summary>$text</details>"; }
function head_tools(string $inner = ''): string { return '<span class="head-tools" data-head-tools>' . $inner . '</span>'; }
function page_error(int $code, string $text): void { $GLOBALS['errors'][] = [$code, $text]; }
$GLOBALS['db'] = $db;
$GLOBALS['ZS_LANG'] = 'en';
touch(site_state_path('community-gc.stamp'));
register_shutdown_function(static fn() => @unlink(site_state_path('community-gc.stamp')));
require_once W . 'lib/lang.php';
require_once W . 'lib/player_auth.php';
require_once W . 'lib/community.php';
require_once W . 'lib/profile_links.php';
require_once W . 'lib/stats.php';
require_once W . 'lib/fightlog.php';
require_once W . 'pages/fights.php';

// the players of RSCS (server 2): Zenek hides his statistics (Steam), Ola her activity (only the name), Kowal and Ania
// nothing; #50 played and was removed (no row)
$db->exec("INSERT INTO zs_players (server_id, profile_id, name, site_steam) VALUES (2, 10, 'Zenek', 'S100031676'), (2, 11, 'Kowal', NULL), (2, 12, 'Ola', NULL), "
    . "(2, 13, 'Ania', NULL), (2, 20, 'Merged', NULL), (2, 21, 'Chain', NULL)");
$db->exec("INSERT INTO zs_web_login_directory VALUES (2, 11, 0, '', 'stampK'), (2, 12, 0, '', 'stampO'), (2, 13, 0, '', 'stampA')");
$ins = $db->prepare('INSERT INTO zs_web_member_privacy (owner, hidden, updated) VALUES (?, ?, 1)');
$hide = static function (string $identity, string $parts) use ($ins, $blob): void {
    $ins->bindValue(1, hex2bin(community_owner($identity)), $blob);
    $ins->bindValue(2, $parts);
    $ins->execute();
};
$hide('steam:' . (76561197960265728 + 100031676), 'stats');
$hide('game:2:12:stampO', 'activity');
$hide('game:2:13:stampA', 'weapons,maps');
same([10 => 'hidden', 11 => 'link', 12 => 'hidden', 13 => 'link'], fl_account_states(2, [10, 11, 12, 13, 50]), 'statistics or activity hidden: a hidden player; another part: not; #50 is gone');

// the records of the packer: basic (Alice #101 killed by Bob #102), notes (Łukasz #301 by Ola #302), bots_assists, left, teamkill
$fx = static function (string $name): array {
    $j = json_decode((string) file_get_contents(__DIR__ . "/fixtures/fightlog/$name.json"), true);
    return [$j['row'], (string) file_get_contents(__DIR__ . "/fixtures/fightlog/$name.bin"), $j['detail'] ?? null];
};
$put = $db->prepare('INSERT INTO zs_fights (' . implode(', ', $fightCols) . ') VALUES (' . implode(', ', array_fill(0, count($fightCols), '?')) . ')');
$add = static function (int $id, string $fixture, array $over = []) use ($put, $fx, $blob): void {
    [$row, $bin] = $fx($fixture);
    $row = array_replace($row, $over);
    $vals = [2, $id];
    foreach (['at_time', 'map_name', 'victim_id', 'victim_name', 'killer_id', 'killer_name', 'kind', 'weapon', 'flags', 'zone', 'dist_px', 'flight_ms', 'dodge', 'lost',
        'gained', 'assists', 'life_ms', 'events', 'missed', 'bytes'] as $k) $vals[] = $row[$k];
    foreach ($vals as $i => $v) $put->bindValue($i + 1, $v);
    $put->bindValue(count($vals) + 1, $over['detail'] ?? $bin, $blob);
    $put->execute();
};
// 75 fights 1..75: Kowal kills Zenek with the AK (3), every 5th one Ania kills Kowal with the Barrett (8), #41 a team kill
// (Ania kills Kowal with a grenade)
for ($i = 1; $i <= 75; $i++) {
    if ($i % 5 === 0) $add($i, 'basic', ['victim_id' => 11, 'victim_name' => 'Kowal', 'killer_id' => 13, 'killer_name' => 'Ania', 'weapon' => 8, 'at_time' => sprintf('2026-12-15 20:%02d:00', $i % 60)]);
    elseif ($i === 41) $add($i, 'teamkill', ['victim_id' => 11, 'victim_name' => 'Kowal', 'killer_id' => 13, 'killer_name' => 'Ania']);
    else $add($i, 'basic', ['victim_id' => 10, 'victim_name' => 'Zenek', 'killer_id' => 11, 'killer_name' => 'Kowal']);
}
$db->exec("INSERT INTO zs_fight_state (server_id, enabled, fights, bytes, oldest_id, newest_id, lost, keep_days, limit_mb, reset_upto, updated_at) "
    . "VALUES (2, 1, 75, 6150, 1, 75, 0, 365, 2048, 0, '2026-12-15 21:00:00')");

// the operations on accounts (read once a request, as the pages do)
$db->exec("INSERT INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, done, at_time) VALUES "
    . "(2, 101, 101, 100, 20, 0, 1, '2026-12-15'), (2, 20, 20, 120, 21, 0, 1, '2026-12-15'), "   // 101 -> 20 (fights <= 100), then 20 -> 21 (<= 120)
    . "(2, 102, 102, 90, 0, 0, 1, '2026-12-15'), "                                               // 102 detached (fights <= 90)
    . "(2, 301, 305, 300, 0, 1, 1, '2026-12-15'), "                                              // 301-305 removed on request
    . "(2, 102, 102, 50, 21, 0, 1, '2026-12-15')");                                              // an older merge of 102 (fights <= 50)

// ---------------- the state ----------------
check(fl_on(2), 'the log of RSCS is on');
check(!fl_on(1), 'no row of the Climb server: no log');

// ---------------- the list of the server ----------------
[$page1, $next1] = fl_list(2, -1, false, 0);
same(30, count($page1), 'a page of 30');
same(75, $page1[0]['id'], 'the newest first');
same(range(75, 46), array_column($page1, 'id'), 'numbers 75..46');
same(46, $next1, 'the next page goes on below the last');
$seen = array_column($page1, 'id');
$before = $next1;
while ($before > 0) {
    [$p, $before] = fl_list(2, -1, false, $before);
    $seen = array_merge($seen, array_column($p, 'id'));
}
$want = array_values(array_diff(range(75, 1), [41]));
same($want, $seen, 'every fight once, newest first, the team kill left out by default');
[$withTeam] = fl_list(2, -1, true, 42);
same(41, $withTeam[0]['id'], 'with the teammates the team kill is there');
same(FLK_TEAM, $withTeam[0]['kind'], 'its kind');
[$barrett, $bn] = fl_list(2, 8, false, 0);
same([75, 70, 65, 60, 55, 50, 45, 40, 35, 30, 25, 20, 15, 10, 5], array_column($barrett, 'id'), 'the Barrett only');
same(0, $bn, 'no more pages');
// privacy on the list: the same for every viewer, the cache holds only that
$z = $page1[1];
same(74, $z['id'], 'a kill of Zenek');
same(['name' => '', 'id' => 0, 'kind' => 'hidden'], $z['victim'], 'Zenek (statistics hidden) is a hidden player, no name, no link');
same(['name' => 'Kowal', 'id' => 11, 'kind' => 'player'], $z['killer'], 'Kowal with his link');
$q = $GLOBALS['q'];
$GLOBALS['admin'] = true;
same([$page1, $next1], fl_list(2, -1, false, 0), 'the admin gets the same list');
same($q, $GLOBALS['q'], 'from the cache: no query');
$GLOBALS['admin'] = false;
$html = fl_rows_table($page1, 'list');
check(!str_contains($html, 'Zenek') && str_contains($html, 'hidden player') && str_contains($html, 'fl-hidden'), 'the list names no hidden player');
check(str_contains($html, '?p=player&amp;id=11'), 'a visible player is a link');
check(!str_contains($html, 'id=10'), 'no link to the hidden one');
// a window of numbers for a filtered page: server 6 has fights 1-3 and 11991-12000 (copies of 1-3 and 1-10 of RSCS)
$cols = implode(', ', array_slice($fightCols, 2));
$db->exec("INSERT INTO zs_fights (server_id, fight_id, $cols) SELECT 6, fight_id, $cols FROM zs_fights WHERE server_id = 2 AND fight_id <= 3");
$db->exec("INSERT INTO zs_fights (server_id, fight_id, $cols) SELECT 6, fight_id + 11990, $cols FROM zs_fights WHERE server_id = 2 AND fight_id <= 10");
$db->exec("INSERT INTO zs_fight_state (server_id, enabled, fights, bytes, oldest_id, newest_id, lost, keep_days, limit_mb, reset_upto, updated_at) "
    . "VALUES (6, 1, 13, 1066, 1, 12000, 0, 365, 2048, 0, '2026-12-15')");
[$none, $after] = fl_list(6, 14, false, 0);
same([], $none, 'no flamer kill in the newest window');
same(12000 + 1 - FL_WINDOW, $after, 'the next page goes on below the window');
// after a reset of the statistics nothing is left, but the numbers go on from where they were
$db->exec("INSERT INTO zs_fight_state (server_id, enabled, fights, bytes, oldest_id, newest_id, lost, keep_days, limit_mb, reset_upto, updated_at) "
    . "VALUES (8, 1, 0, 0, 0, 20000, 0, 365, 2048, 20000, '2026-12-15')");
same([[], 0], fl_list(8, 14, false, 0), 'an empty log has no older fights');
$walk = static function (int $weapon): array {
    $seen = [];
    $pages = 0;
    $b = 0;
    do {
        [$p, $b] = fl_list(6, $weapon, false, $b);
        $seen = array_merge($seen, array_column($p, 'id'));
        $pages++;
    } while ($b > 0 && $pages < 100);
    return [$seen, $pages];
};
same([[], (int) ceil(12000 / FL_WINDOW)], $walk(14), 'no flamer kill: one empty page a window, then the end');
same([[11999, 11998, 11997, 11996, 11994, 11993, 11992, 11991, 3, 2, 1], (int) ceil(12000 / FL_WINDOW)], $walk(3), 'the AK kills of every window, newest first, then the end');

// ---------------- accounts: merged, a chain, detached, removed on request, gone ----------------
same([21, 'ok'], fl_resolve(2, 101, 99), '101 in fight 99: merged into 20, then 20 into 21');
same([20, 'ok'], fl_resolve(2, 20, 121), 'an operation before the fight does not touch it');
same([21, 'ok'], fl_resolve(2, 20, 110), '20 in fight 110: merged into 21');
same([0, 'gone'], fl_resolve(2, 102, 70), '102 in fight 70: detached');
same([21, 'ok'], fl_resolve(2, 102, 40), '102 in fight 40: the older merge first');
same([102, 'ok'], fl_resolve(2, 102, 95), '102 after its operations: itself');
same([0, 'removed'], fl_resolve(2, 303, 10), 'a removed name (a range)');
same([0, 'none'], fl_resolve(2, 0, 10), 'no account');

// ---------------- one fight ----------------
// #200: basic with Alice #101 (merged -> 20 -> 21, but 101 is not in an operation for fight 200: herself, gone) and
// Bob #102 (after its operations: himself, gone - no row in zs_players)
$add(200, 'basic');
$f = fl_fight(2, 200);
same(0, $f['result'], 'the detail is read');
same(['name' => 'Alice', 'id' => 0, 'kind' => 'none'], $f['victim'], 'an account that is gone: its stored name without a link');
// #99: the same record in fight 99 - Alice is merged into 21 (Chain), Bob into 21 too (the older merge, <= 50? no: 99 > 90, himself)
$add(99, 'basic');
$f = fl_fight(2, 99);
same(['name' => 'Alice', 'id' => 21, 'kind' => 'player'], $f['people'][0], 'the victim inside the detail follows the merges (a link to #21, the name of the fight)');
same(['name' => 'Bob', 'id' => 0, 'kind' => 'none'], $f['people'][1], 'the killer: gone');
// #120: notes - Łukasz #301 removed on request, Ola #302 too (the range 301-305)
$add(120, 'notes');
$f = fl_fight(2, 120);
same('removed', $f['people'][0]['kind'], 'removed inside the detail');
same('removed', $f['victim']['kind'], 'and in the summary');
$_GET = ['id' => '120'];
ob_start();
page_fight();
$out = ob_get_clean();
check(!str_contains($out, 'Łukasz') && !str_contains($out, 'Ola') && str_contains($out, 'removed player'), 'the fight page names nobody removed');
// the procedure "forgetting an account" (INSTALL.md): account 0 and an empty name in the columns of the fights he won
same(['name' => '', 'id' => 0, 'kind' => 'removed'], fl_person('none', 0, '', []), 'no account and no name: a removed player');
same(['name' => '', 'id' => 0, 'kind' => 'removed'], fl_person('gone', 0, '', []), 'the same after a detached account');
same(['name' => 'Bob', 'id' => 0, 'kind' => 'none'], fl_person('none', 0, 'Bob', []), 'a player without an account keeps his name');
$forgot = fl_people_of_rows(2, [['fight_id' => 150, 'at_time' => '2026-12-15 21:00:00', 'map_name' => 'ctf_Ash', 'kind' => 1, 'weapon' => 3,
    'flags' => 1, 'zone' => 0, 'dist_px' => 300, 'lost' => 5, 'gained' => 5, 'victim_id' => 11, 'victim_name' => 'Kowal', 'killer_id' => 0, 'killer_name' => '']]);
same('removed', $forgot[0]['killer']['kind'], 'a row of the procedure: the killer is a removed player in the lists');
same('removed player', fl_name($forgot[0]['killer']), 'and named so');
check(str_contains($out, 'Flag captured') && str_contains($out, 'Zażółć gęślą'), 'the notes of the HUD');
// a hidden player inside a fight: Zenek kills Kowal in #130 with Zenek in the detail as the killer; Dominating Zenek
$detail = (string) file_get_contents(__DIR__ . '/fixtures/fightlog/basic.bin');
fl_unpack($detail, $d);
$pack = static function (array $d): string {
    $s = pack('CCCCCCvv', 1, $d['flags'], count($d['players']), count($d['events']), $d['before_s'], $d['after_s'], $d['from_dt'] & 0xFFFF, $d['end_dt'] & 0xFFFF);
    foreach ($d['players'] as $p) $s .= pack('VCC', $p['account'] & 0xFFFFFFFF, $p['flags'], strlen($p['name'])) . $p['name'];
    foreach ($d['events'] as $e) {
        if ($e['kind'] === FLE_NOTE) {
            $s .= pack('CCvV', 4, strlen($e['text']), $e['dt'] & 0xFFFF, $e['points'] & 0xFFFFFFFF) . $e['text'];
            continue;
        }
        $s .= pack('CCvvvCCCCCCCvvvvvC', $e['kind'], $e['who'], $e['dt'] & 0xFFFF, $e['span'], $e['count'], $e['weapon'], $e['flags'], $e['last_zone'], ...array_merge($e['zones'],
            [$e['damage'], $e['health'], $e['dist'], $e['flight'], $e['speed'], $e['dodge']]));
    }
    return $s;
};
same($detail, $pack($d), 'the test packer writes the record of the library again');
$d['players'] = [['account' => 11, 'flags' => 0, 'name' => 'Kowal'], ['account' => 10, 'flags' => FLP_KILLER, 'name' => 'Zenek'], ['account' => 12, 'flags' => FLP_ASSIST, 'name' => 'Ola']];
$d['events'][] = ['kind' => FLE_NOTE, 'dt' => 30, 'points' => 0, 'text' => 'Zenek is dominating you'];
$d['events'][] = ['kind' => FLE_NOTE, 'dt' => 31, 'points' => 0, 'text' => 'Shut down Ola\'s spree'];
$d['events'][] = ['kind' => FLE_NOTE, 'dt' => 32, 'points' => 0, 'text' => 'Dominating Kowal'];
$d['events'][] = ['kind' => FLE_TAKEN, 'who' => 2, 'dt' => -30, 'span' => 0, 'count' => 1, 'weapon' => 6, 'flags' => 0, 'last_zone' => 1, 'zones' => [0, 1, 0, 0],
    'damage' => 380, 'health' => 1500, 'dist' => 322, 'flight' => 120, 'speed' => 40, 'dodge' => 1];
usort($d['events'], static fn($a, $b) => $a['dt'] <=> $b['dt']);
$bin = $pack($d);
$add(130, 'basic', ['victim_id' => 11, 'victim_name' => 'Kowal', 'killer_id' => 10, 'killer_name' => 'Zenek', 'events' => count($d['events']), 'bytes' => strlen($bin), 'detail' => $bin]);
foreach ([false, true] as $admin) {
    $GLOBALS['admin'] = $admin;
    $_GET = ['id' => '130', 'hl' => 'k'];
    ob_start();
    page_fight();
    $out = ob_get_clean();
    check(!str_contains($out, 'Zenek') && !str_contains($out, 'Ola'), 'the fight page names no hidden player' . ($admin ? ' (admin)' : ''));
    check(substr_count($out, 'hidden player') >= 4, 'they are hidden players there (summary, timeline, tables, notes)');
    check(str_contains($out, 'another player is dominating you') && str_contains($out, 'Shut down another player&#039;s spree') && str_contains($out, 'Dominating Kowal'),
        'a note names a hidden player as another one, a visible one by his name');
    check(str_contains($out, '?p=player&amp;id=11') && !str_contains($out, 'id=10') && !str_contains($out, 'id=12'), 'links only to the visible player');
    check(preg_match('/<tr class="[^"]*\bfl-hl\b/', $out) === 1 && preg_match('/<tr class="[^"]*\bfl-lethal\b/', $out) === 1 && str_contains($out, 'Ruger 77'),
        'the timeline: highlight, the killing hit, the weapons');
}
$GLOBALS['admin'] = false;
// AFL-01 (the audit of 7.12.0): the game keeps 31 characters of a note, so a long name cuts the end of a HUD note off,
// and "+N pts (selfkill of X)" names a player as well - neither may name a player who is not shown
$vis = ['Kowal', 'Kowalski_Jan_Mistrz_1'];
same("Shut down another player's spree", fl_note_text("Shut down Zenon_Zwyciezca_1999'", $vis), 'AFL-01: a cut "Shut down" note names no other player');
same('another player is dominating you', fl_note_text('Zenon_Zwyciezca_1999 is dominat', $vis), 'AFL-01: a cut "is dominating you" note names no other player');
same('+5 pts (selfkill of another player)', fl_note_text('+5 pts (selfkill of Zenek)', $vis), 'AFL-01: the selfkill note names no other player');
same('+12 pts (selfkill of another player)', fl_note_text('+12 pts (selfkill of Zenon_Zwyc', $vis), 'AFL-01: ... cut too');
same('Dominating another player', fl_note_text('Dominating Zbigniew_Wielki_Strz', $vis), 'AFL-01: a cut "Dominating" note names no other player');
same('Shut down Kowalski_Jan_Mistrz_1', fl_note_text('Shut down Kowalski_Jan_Mistrz_1', $vis), 'AFL-01: a cut "Shut down" note of a player shown stays');
same('+5 pts (selfkill of Kowal)', fl_note_text('+5 pts (selfkill of Kowal)', $vis), 'AFL-01: a player shown keeps his name in the selfkill note');
same('Dominating Kowalski_Jan_Mistrz_', fl_note_text('Dominating Kowalski_Jan_Mistrz_', $vis), 'AFL-01: ... and in a cut note');
same('Kowalski_Jan_Mistrz_1 is domina', fl_note_text('Kowalski_Jan_Mistrz_1 is domina', $vis), 'AFL-01: ... the name first, cut as well');
same('Shut down another player\'s spree', fl_note_text('Shut down Kowalski_Jan_Mistrz_2', $vis), 'AFL-01: a cut note of another name than the one shown');
same('Revenge!', fl_note_text('Revenge!', $vis), 'AFL-01: a note without a name stays');
$d2 = $d;
$d2['events'][] = ['kind' => FLE_NOTE, 'dt' => 33, 'points' => 0, 'text' => "Shut down Zenon_Zwyciezca_1999'"];
$d2['events'][] = ['kind' => FLE_NOTE, 'dt' => 34, 'points' => 0, 'text' => 'Zenon_Zwyciezca_1999 is dominat'];
$d2['events'][] = ['kind' => FLE_NOTE, 'dt' => 35, 'points' => 5, 'text' => '+5 pts (selfkill of Zenek)'];
$bin2 = $pack($d2);
$add(131, 'basic', ['victim_id' => 11, 'victim_name' => 'Kowal', 'killer_id' => 10, 'killer_name' => 'Zenek', 'events' => count($d2['events']), 'bytes' => strlen($bin2), 'detail' => $bin2]);
$_GET = ['id' => '131'];
ob_start();
page_fight();
$out = ob_get_clean();
check(!str_contains($out, 'Zenon') && !str_contains($out, 'Zenek') && str_contains($out, '+5 pts (selfkill of another player)'),
    'AFL-01: the fight page names no hidden player in a cut note or in a selfkill note');
db()->exec('DELETE FROM zs_fights WHERE server_id = 2 AND fight_id = 131');
// the page of a fight that is not there, and of a newer format
$_GET = ['id' => '999'];
$GLOBALS['errors'] = [];
page_fight();
same([[404, t('fl_no_fight')]], $GLOBALS['errors'], 'a fight that is not there');
$add(140, 'future_version');
$_GET = ['id' => '140'];
ob_start();
page_fight();
check(str_contains(ob_get_clean(), t('fl_newer')), 'a fight of a newer format: the summary and the note');
$add(141, 'broken');
$_GET = ['id' => '141'];
ob_start();
page_fight();
check(str_contains(ob_get_clean(), t('fl_broken')), 'a damaged record: the summary and the note');

// ---------------- the card of a profile ----------------
[$deaths] = fl_card(2, 11, 'deaths', 0, -1, 0);
same(17, count($deaths), 'the deaths of Kowal: 15 by the Barrett, the team kill, #130');
same(130, $deaths[0]['id'], 'the newest first');
same('hidden', $deaths[0]['killer']['kind'], 'his killer Zenek is hidden on his card');
[$kills, $kn] = fl_card(2, 11, 'kills', 0, -1, 0);
same(20, count($kills), '20 rows');
check($kn > 0, 'older kills');
foreach ($kills as $r) same('hidden', $r['victim']['kind'], 'his victim Zenek is hidden');
[$opps, $weps] = fl_card_choices(2, 11, 'kills');
same([], $opps, 'the filter of the other side never offers a hidden player');
same([3], $weps, 'the weapons of his kills');
[$opps] = fl_card_choices(2, 11, 'deaths');
same([13 => 'Ania'], $opps, 'Ania is offered, Zenek is not');
$_GET = ['p' => 'player', 'id' => '11', 'ft' => 'kills', 'fo' => '10'];
ob_start();
fl_profile_card(2, 11);
$card = ob_get_clean();
check(str_contains($card, t('fl_none_range')) && !str_contains($card, 'Zenek'), 'the filter by a hidden player finds nothing and names nobody');
$_GET = ['p' => 'player', 'id' => '11', 'fo' => '13'];
ob_start();
fl_profile_card(2, 11);
$card = ob_get_clean();
check(str_contains($card, 'Ania') && str_contains($card, 'id="fights"'), 'the filter by a visible player');
[$aw] = fl_card(2, 11, 'deaths', 13, 8, 0);
same(15, count($aw), 'opponent and weapon together (the window of his fights)');

// ---------------- no table, a log switched off ----------------
$GLOBALS['tables'] = false;
$GLOBALS['sid'] = 3;
check(!fl_on(3), 'no table: no log');
$GLOBALS['errors'] = [];
$_GET = [];
page_fights();
$_GET = ['id' => '1'];
page_fight();
same([[404, t('fl_off')], [404, t('fl_off')]], $GLOBALS['errors'], 'without a table both routes say the log is not on');
same('', fl_server_card(3), 'no card on the server page');
ob_start();
fl_profile_card(3, 11);
same('', ob_get_clean(), 'no card on a profile');
same('', fl_admin_line(3), 'no line in Admin -> Server data');
$GLOBALS['tables'] = true;
$GLOBALS['sid'] = 2;
$db->exec("INSERT INTO zs_fight_state (server_id, enabled, fights, bytes, oldest_id, newest_id, lost, keep_days, limit_mb, reset_upto, updated_at) VALUES "
    . "(4, 0, 0, 0, 0, 0, 0, 90, 256, 0, '2026-12-15'), (5, 0, 12, 900, 3, 14, 2, 90, 256, 0, '2026-12-15')");
check(!fl_on(4), 'switched off without fights: no log');
check(fl_on(5), 'switched off with fights: the fights written before are shown');
check(str_contains(fl_admin_line(4), t('fl_admin_off')) && str_contains(fl_admin_line(5), t('fl_admin_off_kept')), 'the line says it is off, and what it still shows');
$line = strip_tags(fl_admin_line(2));
check(str_contains($line, '75 fights') && str_contains($line, "2\u{00A0}048 MB") && str_contains($line, 'kept 365 days') && str_contains($line, 'lost: 0'),
    'the line of RSCS: fights, size of the limit, keeping, lost: ' . $line);
same(4, count(fl_privacy_paragraphs()), 'the page Privacy has the paragraphs of the log');
same(t('fl_privacy_keep', 365), fl_privacy_paragraphs()[1], 'the longest keeping of a server that logs');

echo "fightlog pages: privacy for every viewer and in the cache, accounts merged, detached, removed and gone, the list by numbers, the filters, the cards, the fight page\n";
