<?php
// php tests/website/notify_types.php: 7.8.0. The notifications by type (website/lib/notify_prefs.php) and what happens to
// a member's things (website/lib/notify_events.php): every type has one section, one default and one sound
// (lib/sounds.php), every kind one type; a member's choices (JSON, and the switches of comments of 7.6.0 while the JSON
// does not name a type); the always-received and the asked-for types; the owners a notification goes to; a repeated
// notification changes the unread one (lib/requests.php notify_count); the look at the rotation tells the senders of
// the maps that came and went and the members who asked for the new maps, and the first look only remembers. The
// tables are SQLite in memory; nothing is mailed (mail_notify is recorded).
declare(strict_types=1);

const CMT_BITS = ['reply' => 1, 'mention' => 2, 'mine' => 4, 'thread' => 8];
const ZS_ROOT = __DIR__;
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['pdo']->sqliteCreateFunction('UNHEX', static fn(?string $h): ?string => $h === null ? null : (string) hex2bin($h), 1);
$GLOBALS['pdo']->sqliteCreateFunction('GET_LOCK', static fn($n, $t): int => 1, 2);
$GLOBALS['pdo']->sqliteCreateFunction('RELEASE_LOCK', static fn($n): int => 1, 1);
$GLOBALS['mailed'] = [];
$GLOBALS['state'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-notify-' . bin2hex(random_bytes(4));
$GLOBALS['rotdir'] = $GLOBALS['state'] . DIRECTORY_SEPARATOR . 'rot';
mkdir($GLOBALS['rotdir'], 0777, true);

function q(string $sql, array $args = []): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare($sql);
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []) { $r = q($sql, $args)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function community_ready(): bool { return true; }
function community_set(string $k) { return true; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return true; }
function social_ready(string $w): bool { return true; }
function uploads_ready(): bool { return true; }
function community_atomic(callable $fn) { return $fn(); }
function community_profile_owner(int $sid, int $pid): ?string { return $GLOBALS['profiles'][$sid . ':' . $pid] ?? null; }
function mail_notify(array $owners, string $kind, int $sid, string $target, string $detail): void { $GLOBALS['mailed'][] = [$kind, count($owners)]; }
function registered_servers(): array { return [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS']]; }
function rotation_dir(int $sid): ?string { return $sid === 1 ? $GLOBALS['rotdir'] : null; }
function cfg(string $k, $d = null) { return $k === 'db' ? ['name' => 'test'] : $d; }
function site_state_path(string $f): string { return $GLOBALS['state'] . DIRECTORY_SEPARATOR . $f; }
function write_site_file(string $f, string $data): void { file_put_contents(site_state_path($f), $data); }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    $v = is_file($path) ? json_decode((string) file_get_contents($path), true, $depth) : null;
    return is_array($v) ? $v : $default;
}
function lang(): string { return $GLOBALS['lang'] ?? 'en'; }
function t(string $k, ...$a): string { return $k . ($a ? '(' . implode(';', $a) . ')' : ''); }
function url(array $p = []): string { return '?' . http_build_query($p); }
function fmt_num($n): string { return (string) $n; }

require __DIR__ . '/../../website/lib/sounds.php';
require __DIR__ . '/../../website/lib/requests.php';
require __DIR__ . '/../../website/lib/notify_prefs.php';
require __DIR__ . '/../../website/lib/notify_events.php';

$checks = 0;
function check(bool $ok, string $what): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    $checks++;
}

// ---- the catalogue
$inSections = [];
foreach (NOTIFY_SECTIONS as $section => [$icon, $types]) foreach ($types as $type) $inSections[] = $type;
check(count($inSections) === count(array_unique($inSections)), 'every type in one section only');
$keys = array_keys(NOTIFY_DEFAULTS);
sort($inSections);
sort($keys);
check($inSections === $keys, 'the sections hold exactly the types');
$events = SOUND_EVENTS;
sort($events);
check($events === $keys, 'every type has its sound event and every event is a type');
foreach (NOTIFY_DEFAULTS as $type => $def) check(in_array($def, [0, 1, 2], true), "$type has a default");
foreach (['comment_reply', 'comment_mention', 'comment', 'friend', 'notification', 'message', 'message_friend'] as $old) {
    check(in_array($old, SOUND_EVENTS, true), "the event $old of 7.6.0 keeps its name");
}
check(NOTIFY_DEFAULTS['rot_new'] === 0 && NOTIFY_DEFAULTS['sanction'] === 2 && NOTIFY_DEFAULTS['moderation'] === 2 && NOTIFY_DEFAULTS['rate_map'] === 1,
    'the new maps only on the member\'s word, the moderation always, a rating by default');

// ---- the kinds
foreach (['pm' => 'message', 'fr_request' => 'friend', 'fr_accepted' => 'friend', 'cmt_reply' => 'comment_reply', 'cmt_mention' => 'comment_mention',
    'cmt_run' => 'cmt_run', 'cmt_map' => 'cmt_map', 'cmt_thread' => 'comment', 'rate_map' => 'rate_map', 'rate_player' => 'rate_player',
    'fav_map' => 'fav_map', 'fav_list' => 'fav_map', 'list_add' => 'list_add', 'up_done' => 'up_done', 'up_removed' => 'up_removed',
    'rot_added' => 'rot_added', 'rot_removed' => 'rot_removed', 'rot_new' => 'rot_new', 'req_ok_rotation' => 'req_ok', 'req_no_unrotate' => 'req_no',
    'req_failed_coop' => 'req_failed', 'tier_set' => 'tier_set', 'run_ok' => 'run_ok', 'run_no' => 'run_no', 'my_beaten' => 'my_beaten',
    'fw_climb' => 'fw_climb', 'fw_ach' => 'fw_ach', 'block_chat' => 'sanction', 'unblock_pm' => 'sanction', 'warn' => 'sanction',
    'mod_hide' => 'moderation', 'list_hide' => 'moderation', 'cmt_removed' => 'moderation', 'pm_removed' => 'moderation',
    'crep_handled' => 'reports', 'something_new' => 'notification'] as $kind => $type) {
    check(notify_type($kind) === $type, "$kind is of the type $type");
}

// ---- a member's choices
$all = notify_prefs_of(null);
check(!isset($all['sanction']) && !isset($all['message']) && $all['rate_map'] === 1 && $all['rot_new'] === 0, 'the defaults; the always-received are no choice');
$p = notify_prefs_of(['notify_prefs' => '{"rate_map":0,"rot_new":1,"sanction":0,"nonsense":1,"fw_ach":"0"}', 'cmt_notify' => null]);
check($p['rate_map'] === 0 && $p['rot_new'] === 1 && $p['fw_ach'] === 1 && !isset($p['nonsense']), 'the JSON changes its types; a wrong value is the default');
check(notify_receives(['notify_prefs' => '{"sanction":0}'], 'sanction') && notify_receives(null, 'moderation'), 'the moderation always comes');
$p = notify_prefs_of(['notify_prefs' => null, 'cmt_notify' => 4]);
check($p['comment_reply'] === 0 && $p['comment_mention'] === 0 && $p['cmt_run'] === 1 && $p['cmt_map'] === 1 && $p['comment'] === 0,
    'the switches of comments of 7.6.0 count without the JSON');
$p = notify_prefs_of(['notify_prefs' => '{"comment_reply":1}', 'cmt_notify' => 0]);
check($p['comment_reply'] === 1 && $p['comment_mention'] === 0, 'the JSON wins over the switch of 7.6.0');
check(notify_prefs_of(['notify_prefs' => 'not json']) === notify_prefs_of(null), 'a broken JSON is the defaults');

// ---- the owners a notification goes to
q('CREATE TABLE zs_web_members (id INTEGER PRIMARY KEY, owner BLOB, cmt_notify INTEGER, notify_prefs TEXT)');
q('CREATE TABLE zs_web_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, owner BLOB, created INTEGER, seen INTEGER DEFAULT 0, kind TEXT,
    server_id INTEGER, target TEXT, detail TEXT)');
q('CREATE TABLE zs_web_upload_maps (server_id INTEGER, target TEXT, owner BLOB)');
q('CREATE TABLE zs_web_lists (id INTEGER PRIMARY KEY, owner BLOB)');
q('CREATE TABLE zs_climb_runs (server_id INTEGER, run_id INTEGER, account_id INTEGER)');
q('CREATE TABLE zs_climb_run_members (server_id INTEGER, run_id INTEGER, account_id INTEGER)');
$A = str_repeat('a1', 32);
$B = str_repeat('b2', 32);
$C = str_repeat('c3', 32);
$D = str_repeat('d4', 32);
q('INSERT INTO zs_web_members (owner, cmt_notify, notify_prefs) VALUES (UNHEX(?), NULL, ?), (UNHEX(?), NULL, ?), (UNHEX(?), 0, NULL)',
    [$A, '{"rate_map":0}', $B, '{"rot_new":1}', $C]);
check(notify_filter([$A, $B, $C, $D], 'rate_map') === [$B, $C, $D], 'a member who switched a type off does not get it; no row: the defaults');
check(notify_filter([$A, $B, $C, $D], 'cmt_thread') === [$A, $B, $D], 'the comments follow the switches of 7.6.0');
check(notify_filter([$A, $B, $C, $D], 'rot_new') === [$B], 'the new maps only to who asked');
check(notify_filter([$A, $C], 'warn') === [$A, $C], 'a warning to everybody');
check(notify_opted_in('rot_new') === [strtoupper($B)], 'who asked for the new maps');

// ---- the form of Account -> Privacy saved: only the types it showed change; only what differs from the default stays
function post_str(string $k, int $max): string { return substr((string) ($_POST[$k] ?? ''), 0, $max); }
function social_lock_me(array $viewer): array { return row('SELECT * FROM zs_web_members WHERE owner = UNHEX(?)', [$viewer['owner']]); }
$E = str_repeat('e5', 32);
$F = str_repeat('f6', 32);
q('INSERT INTO zs_web_members (owner, cmt_notify, notify_prefs) VALUES (UNHEX(?), NULL, ?), (UNHEX(?), 5, NULL)', [$E, '{"rot_new":1}', $F]);
$saved = static fn(string $o): array => row('SELECT notify_prefs, cmt_notify FROM zs_web_members WHERE owner = UNHEX(?)', [$o]);
$_POST = ['nt_shown' => 'rate_map,rate_run,comment_reply,sanction,bogus', 'nt_rate_run' => '1', 'nt_comment_reply' => '1'];
notify_prefs_save(['owner' => $E]);
check(json_decode((string) $saved($E)['notify_prefs'], true) == ['rate_map' => 0, 'rot_new' => 1] && $saved($E)['cmt_notify'] === null,
    'a type the form did not show keeps its choice; a box left empty is off; the defaults are not stored');
$_POST = ['nt_shown' => 'comment_mention'];
notify_prefs_save(['owner' => $E]);
check(json_decode((string) $saved($E)['notify_prefs'], true) == ['rate_map' => 0, 'rot_new' => 1, 'comment_mention' => 0]
    && (int) $saved($E)['cmt_notify'] === array_sum(CMT_BITS) - CMT_BITS['mention'], 'a type of comments off: its switch of 7.6.0 too');
$_POST = ['nt_shown' => 'comment_mention,rate_map,rot_new', 'nt_comment_mention' => '1', 'nt_rate_map' => '1'];
notify_prefs_save(['owner' => $E]);
check($saved($E) === ['notify_prefs' => null, 'cmt_notify' => null], 'all back to the defaults: nothing stored');
$_POST = ['nt_shown' => 'rate_map'];
notify_prefs_save(['owner' => $F]);
check(notify_filter([$F], 'cmt_thread') === [] && notify_filter([$F], 'cmt_reply') === [$F] && notify_filter([$F], 'rate_map') === []
    && (int) $saved($F)['cmt_notify'] === 5, 'a member of 7.6.0 keeps its switches of comments through a save');
$_POST = [];
q('DELETE FROM zs_web_members WHERE owner IN (UNHEX(?), UNHEX(?))', [$E, $F]);

// ---- a repeated notification changes the unread one
$count = static fn(string $old): string => notify_bump($old) . '|x';
notify_count([$B, $C], 'rate_map', 1, 'mapone', $count);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 2 && $GLOBALS['mailed'] === [['rate_map', 2]], 'the first one: a row each, mailed once');
notify_count([$B], 'rate_map', 1, 'mapone', $count);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 2, 'the next one: no new row');
check(val('SELECT detail FROM zs_web_notifications WHERE owner=UNHEX(?)', [$B]) === '2|x' && count($GLOBALS['mailed']) === 1, 'it counts on the unread one, no second e-mail');
q('UPDATE zs_web_notifications SET seen=1');
notify_count([$B], 'rate_map', 1, 'mapone', $count);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?)', [$B]) === 2
    && val('SELECT detail FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0', [$B]) === '1|x', 'after it was seen: a new one');
notify_count([$B], 'rate_map', 2, 'mapone', $count);
notify_count([$B], 'rate_map', 1, 'maptwo', $count);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0', [$B]) === 3, 'another server or map: its own');
notify_count([$A], 'rate_map', 1, 'mapone', $count);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications WHERE owner=UNHEX(?)', [$A]) === 0, 'switched off: nothing');
q('DELETE FROM zs_web_notifications');

// ---- the ratings: anonymous, the owners of the subject, never the rater
q('INSERT INTO zs_web_upload_maps VALUES (1, ?, UNHEX(?)), (1, ?, UNHEX(?))', ['mapone', $B, 'maptwo', $D]);
q('INSERT INTO zs_web_lists VALUES (7, UNHEX(?))', [$C]);
q('INSERT INTO zs_climb_runs VALUES (1, 55, 501)');
q('INSERT INTO zs_climb_run_members VALUES (1, 55, 502)');
$GLOBALS['profiles'] = ['1:501' => $D, '1:502' => $C, '1:900' => $B];
rating_tell($A, 1, 'map', 'MapOne', 7, 'MapOne');
check(rows('SELECT LOWER(HEX(owner)) AS o, kind, target, detail FROM zs_web_notifications') === [['o' => $B, 'kind' => 'rate_map', 'target' => 'mapone', 'detail' => '1|7|MapOne']],
    'a map\'s rating to its sender, with the score, not who');
rating_tell($B, 1, 'map', 'mapone', 10, 'MapOne');
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 1, 'the sender\'s own rating tells nobody');
rating_tell($A, 1, 'run', '55@2026-12-01', 4, 'MapTwo');
check(array_column(rows("SELECT LOWER(HEX(owner)) AS o FROM zs_web_notifications WHERE kind='rate_run' ORDER BY o"), 'o') === [$C, $D], 'a run\'s rating to its players');
rating_tell($A, 1, 'list', '7', 9, 'Best');
rating_tell($A, 1, 'player', '900', 6, 'Bee');
check((int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rate_list' AND owner=UNHEX(?)", [$C]) === 1
    && (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rate_player' AND owner=UNHEX(?)", [$B]) === 1, 'a list\'s to its owner, a player\'s to the player');
rating_tell($B, 1, 'map', 'maptwo', 2, 'MapTwo');
rating_tell($C, 1, 'map', 'mapone', 3, 'MapOne');
check((int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rate_map'") === 2
    && (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rate_map' AND owner=UNHEX(?)", [$A]) === 0, 'the senders hear of them: B and D');
q('DELETE FROM zs_web_notifications');

// ---- favourites and lists
fav_map_tell($A, 1, 'mapone', 'MapOne');
fav_map_tell($A, 1, 'mapone', 'MapOne');
check(val("SELECT detail FROM zs_web_notifications WHERE kind='fav_map'") === '2|MapOne', 'a map among the favourites, counted');
fav_map_tell($B, 1, 'mapone', 'MapOne');
check(val("SELECT detail FROM zs_web_notifications WHERE kind='fav_map'") === '2|MapOne', 'the sender\'s own heart tells nobody');
fav_list_tell($A, ['owner_hex' => strtoupper($C), 'server_id' => 1, 'id' => 7, 'title' => 'Best|of']);
check(val("SELECT detail FROM zs_web_notifications WHERE kind='fav_list'") === '1|Best/of', 'a list among the favourites; no separator in its title');

// ---- what is taken back is not counted: a heart pressed five times is one heart
$now = time();
$unread = static fn(string $kind): array => array_column(rows('SELECT detail FROM zs_web_notifications WHERE kind=? AND seen=0', [$kind]), 'detail');
q('DELETE FROM zs_web_notifications');
for ($i = 0; $i < 5; $i++) {
    fav_map_tell($A, 1, 'mapone', 'MapOne');
    check($unread('fav_map') === ['1|MapOne'], 'one heart');
    fav_map_untell($A, 1, 'mapone', $now);
}
check($unread('fav_map') === [], 'none');
fav_map_tell($C, 1, 'mapone', 'MapOne');
for ($i = 0; $i < 3; $i++) {
    fav_map_tell($A, 1, 'mapone', 'MapOne');
    fav_map_untell($A, 1, 'mapone', $now);
}
fav_map_untell($B, 1, 'mapone', $now);
check($unread('fav_map') === ['1|MapOne'], 'the heart of another member stays, the sender\'s own was never counted');
fav_map_untell($A, 1, 'mapone', $now - 86400);
check($unread('fav_map') === ['1|MapOne'], 'a heart of long ago was told in another notification');
q('UPDATE zs_web_notifications SET seen=1');
fav_map_untell($C, 1, 'mapone', $now);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 1, 'what was read stays');
rating_tell($A, 1, 'map', 'MapOne', 7, 'MapOne');
rating_tell($C, 1, 'map', 'MapOne', 9, 'MapOne');
rating_untell($A, 1, 'map', 'MapOne', $now);
check($unread('rate_map') === ['1|9|MapOne'], 'a rating taken back');
q('DELETE FROM zs_web_notifications');
fav_list_tell($A, ['owner_hex' => strtoupper($C), 'server_id' => 1, 'id' => 7, 'title' => 'Best|of']);

list_maps_tell($A, 1, 7, 'Best', ['MapOne', 'MapTwo', 'Unknown']);
list_maps_tell($A, 1, 7, 'Best', ['MapOne']);
check(rows("SELECT LOWER(HEX(owner)) AS o, target, detail FROM zs_web_notifications WHERE kind='list_add' ORDER BY o") === [
    ['o' => $B, 'target' => '7', 'detail' => '2|Best|MapOne'], ['o' => $D, 'target' => '7', 'detail' => '1|Best|MapTwo']], 'maps on a list: one notification a sender and list');
q('DELETE FROM zs_web_notifications');

// ---- the rotation
$cat = static function (array $names): void {
    file_put_contents($GLOBALS['rotdir'] . '/catalog.json', json_encode(['revision' => hash('sha256', implode("\n", $names)),
        'rows' => array_map(static fn(string $n): array => ['name' => $n], $names)]));
    touch($GLOBALS['rotdir'] . '/catalog.json', time() + random_int(1, 100000));
    clearstatcache();
};
$cat(['MapOne', 'Other']);
rotation_watch(1);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 0 && is_file(site_state_path('rotation-seen-1.json')), 'the first look only remembers');
$cat(['Other', 'MapTwo', 'Third']);
rotation_watch(1);
check(rows("SELECT LOWER(HEX(owner)) AS o, kind, target, detail FROM zs_web_notifications ORDER BY id") === [
    ['o' => $D, 'kind' => 'rot_added', 'target' => '', 'detail' => "1|MapTwo"],
    ['o' => $B, 'kind' => 'rot_removed', 'target' => '', 'detail' => "1|MapOne"],
    ['o' => $B, 'kind' => 'rot_new', 'target' => '', 'detail' => "2|MapTwo\tThird"]], 'the senders of what came and went, and the member who asked for the new maps');
rotation_watch(1);
check((int) val('SELECT COUNT(*) FROM zs_web_notifications') === 3, 'nothing new: nothing more');
$cat(['Other', 'MapTwo', 'Third', 'Fourth', 'MapOne']);
rotation_watch(1);
check(val("SELECT detail FROM zs_web_notifications WHERE kind='rot_new'") === "4|Fourth\tMapOne\tMapTwo\tThird"
    && val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rot_added' AND owner=UNHEX(?)", [$B]) === 1, 'the unread one grows; a map back in the rotation tells its sender');
file_put_contents($GLOBALS['rotdir'] . '/catalog.json', '{"revision":"' . str_repeat('0', 64) . '","rows":[]}');
touch($GLOBALS['rotdir'] . '/catalog.json', time() + 200001);
clearstatcache();
rotation_watch(1);
check((int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='rot_removed'") === 1, 'an empty catalog is no rotation without maps');
check(str_starts_with(notify_rot_detail('', array_map(static fn(int $i): string => 'map' . $i, range(1, 40))), '40|map1'), 'forty new maps: the number is all of them');
check(substr_count(notify_rot_detail('', array_map(static fn(int $i): string => 'map' . $i, range(1, 40))), "\t") === NOTIFY_ROT_NAMES - 1, 'their names only the first few');

// ---- in words
$GLOBALS['lang'] = 'pl';
check(notify_stars(7) === '3,5' && notify_stars(8) === '4' && notify_stars(99) === '5', 'the stars of a score in Polish');
$GLOBALS['lang'] = 'en';
$v = notify_events_view(['kind' => 'rate_map', 'server_id' => 1, 'target' => 'mapone', 'detail' => '3|9|MapOne']);
check($v[1] === 'nt_rate_map_n(MapOne;Climb;4.5;3)' && str_contains($v[2], 'map=MapOne'), 'three ratings of a map in words, with its link');
$v = notify_events_view(['kind' => 'rot_new', 'server_id' => 1, 'target' => '', 'detail' => "14|a\tb"]);
check($v[1] === 'nt_rot_new_n(a, b …;Climb;14)', 'more maps than names: the dots');
$v = notify_events_view(['kind' => 'up_removed', 'server_id' => 1, 'target' => 'x', 'detail' => 'duplicate|']);
check($v[1] === 'nt_up_removed_dup(Climb;)' && notify_tone('up_removed') === 'bad' && notify_tone('rate_map') === 'ok' && notify_tone('rot_removed') === 'warn',
    'a removed package in words and colours');
check(notify_events_view(['kind' => 'fw_climb', 'server_id' => 1, 'target' => '', 'detail' => '']) === null, 'another kind is not this file\'s');

array_map('unlink', glob($GLOBALS['rotdir'] . '/*'));
rmdir($GLOBALS['rotdir']);
array_map('unlink', glob($GLOBALS['state'] . '/*'));
rmdir($GLOBALS['state']);
echo "notify types: $checks checks passed\n";
