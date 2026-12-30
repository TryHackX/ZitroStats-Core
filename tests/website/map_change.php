<?php
// php tests/website/map_change.php: the window "Suggest a change" / "Change the map" (lib/map_change.php). The choices are the same
// for a map somebody played, one of the rotation nobody played and a file of the maps folder; a player asks (or supports others),
// whoever may decide does it at once; what waits, was asked or was refused cannot be chosen again; the kinds of a map (coop, nade,
// normal) are asked for, decided, told and brought in line with the game (lib/requests.php). SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
function asset_name_ok(string $n): bool { return true; }
function asset_find(string $kind, string $name, ?int $sid = null): ?string
{
    foreach (['climb_Old', 'climb_Listed', 'climb_New', 'climb_Done'] as $map) if (strcasecmp($map . '.pms', $name) === 0) return '/maps/' . $map . '.pms';
    return null;
}
function allmaps_visible(int $sid): bool { return true; }
function registered_map_names(int $sid, array $names): array
{
    $known = ['climb_old' => 'climb_Old', 'climb_lost' => 'climb_Lost'];
    return array_intersect_key($known, array_flip(array_map(static fn($n) => mb_strtolower((string) $n), $names)));
}
function map_thumb(string $map, string $size = 'sm', ?int $origin = null): string { return ''; }
function map_reports_allowed(): bool { return true; }
require ZS_ROOT . '/lib/map_change.php';

moderation_site($argv[1] ?? 'member', ['req_rotation' => true, 'req_unrotate' => true, 'req_coop' => true, 'min_minutes' => 0, 'req_day' => 50, 'req_open' => 50, 'notify' => true]);
// the rotation of Climb has two of the maps, the one of Fights has one
$dir = $GLOBALS['state_dir'] . '-rotation';
foreach (['', '/1', '/1/inbox', '/1/jobs', '/2', '/2/inbox', '/2/jobs'] as $sub) mkdir($dir . $sub);
register_shutdown_function(static function () use ($dir): void {
    foreach (array_merge(glob($dir . '/*/*/*'), glob($dir . '/*/*'), glob($dir . '/*'), [$dir]) as $f) is_dir($f) ? rmdir($f) : unlink($f);
});
foreach ([1 => ['climb_Listed', 'climb_Second'], 2 => ['ctf_Ash']] as $sid => $maps) {
    file_put_contents("$dir/$sid/catalog.json", json_encode(['revision' => 'r', 'rows' => array_map(static fn(string $n): array => ['name' => $n, 'members' => []], $maps)]));
}
$GLOBALS['cfg'] = ['rotation_dirs' => [1 => $dir . '/1', 2 => $dir . '/2']];
q("INSERT INTO zs_climb_maps (server_id, map_name, kind) VALUES (1, 'climb_Old', 'normal'), (1, 'climb_Done', 'coop')");
$owner = static fn(string $who): string => community_owner('steam:' . PEOPLE[$who][0]);
// what stands in the window: the choices, '-' before one that cannot be chosen, '+' before one done at once
$offers = static function (string $map, int $sid = 1): string {
    $html = map_change_view($sid, $map)['html'];
    preg_match_all('~<(label|div) class="mc-card(?: shut)?"><span class="mc-icon (\w+)"~', $html, $m, PREG_SET_ORDER);
    $ways = preg_match('~data-ways="([^"]*)"~', $html, $w) ? json_decode(html_entity_decode($w[1], ENT_QUOTES), true) : [];
    return implode(' ', array_map(static fn(array $c): string => ($c[1] === 'div' ? '-' : (in_array($ways[$c[2]][1], [t('mc_apply')], true) ? '+' : '')) . $c[2], $m));
};
// a request of somebody else, as the database has it
$asked = static function (string $kind, string $map, string $who, string $state = 'open', array $more = []) use ($owner): int {
    $set = $more + ['server_id' => 1, 'kind' => $kind, 'target' => mb_strtolower($map), 'name' => $map, 'state' => $state, 'created' => time(),
        'open_key' => $state === 'open' ? $kind . ':' . mb_strtolower($map) : null];
    q('INSERT INTO zs_web_requests (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')', array_values($set));
    $id = (int) db()->lastInsertId();
    q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), 1)', [$id, $owner($who)]);
    return $id;
};
$told = static fn(): array => array_map(static fn(array $n): string => $n['kind'] . ' ' . $n['target'], rows('SELECT kind, target FROM zs_web_notifications ORDER BY id'));
$jobs = static fn(): array => array_map(static fn(string $f): array => json_decode(file_get_contents($f), true), glob($dir . '/1/inbox/*.json'));
$role = $GLOBALS['role'];

if ($role === 'guest') {
    echo json_encode([map_change_on(1), map_change_button(1, 'climb_Old')]) . "\n";
    exit;
}
if ($role === 'moderator') {
    same('+rotation +coop +nade +broken', $offers('climb_New'), 'a moderator does what the admin lets him');
    same('unrotate +coop +nade +broken', $offers('climb_Listed'), 'an admin decides what leaves the rotation');
    $wait = $asked('nade', 'climb_New', 'member');
    check(str_contains(map_change_view(1, 'climb_New')['html'], h(t('mc_asked', 1))), 'and sees who asks for it');
    [$said, $job] = map_change_do(1, 'climb_New', 'nade');
    same([t('req_approved_mark', 'climb_New', 'nade'), 'd1'], [$said, $job], 'the kind at once');
    same([1, 'kind', 'climb_New', 'nade', 'Mod (mod)'], array_values(row('SELECT server_id, action, map_name, value, admin FROM zs_climb_decisions')), 'the decision for the game');
    same(['approved', 'd1', ['req_ok_nade climb_New']], [val('SELECT state FROM zs_web_requests WHERE id=?', [$wait]), val('SELECT job FROM zs_web_requests WHERE id=?', [$wait]), $told()],
        'the player who asked for it hears of it');
    same(['request_ok', 'map_kind'], array_column(rows('SELECT action FROM zs_web_moderation_log ORDER BY id'), 'action'), 'the log of the moderation has both');
    same('+rotation +coop -nade +broken', $offers('climb_New'), 'on its way to the game: not again');
    check(map_change_view(1, 'climb_New')['wait'] && map_change_result(1, 'climb_New', 'd1') === null, 'the window looks again');
    q("UPDATE zs_climb_decisions SET applied_at='2026-01-01', result='ok: climb_New is a nade map now'");
    q("INSERT INTO zs_climb_maps (server_id, map_name, kind) VALUES (1, 'climb_New', 'nade')");
    same(['ok', t('mc_done')], map_change_result(1, 'climb_New', 'd1'), 'the game did it');
    same(null, map_change_result(1, 'climb_Old', 'd1'), 'the number of another map tells nothing');
    same('+rotation +coop +normal +broken', $offers('climb_New'), 'now it can be made a normal one');
    q("UPDATE zs_climb_decisions SET result='refused: no map'");
    same(['bad', t('mc_not_done', 'no map')], map_change_result(1, 'climb_New', 'd1'), 'or refused it');
    [$said, $job] = map_change_do(1, 'climb_New', 'rotation');
    same([t('rot_added', 'climb_New'), 'add', 'climb_New'], [$said, $jobs()[0]['action'], $jobs()[0]['name']], 'into the rotation at once');
    same('-rotation +coop +normal +broken', $offers('climb_New'), 'not twice');
    same('403 ' . t('req_admin_only'), refusal(static fn() => map_change_do(1, 'climb_New', '', $job)), 'nothing to take back for a moderator');
    file_put_contents("$dir/1/jobs/$job.json", '{"status":"error","message":"no such file"}');
    array_map('unlink', glob($dir . '/1/inbox/*'));
    same('bad', map_change_result(1, 'climb_New', $job)[0], 'what the game host answered');
    echo "ok\n";
    exit;
}
if ($role === 'admin') {
    same(t('mc_change'), map_change_title(1), 'an admin changes the map');
    [, $job] = map_change_do(1, 'climb_Listed', 'unrotate');
    check($jobs()[0]['action'] === 'remove' && $jobs()[0]['not_before'] > time() + 25, 'a removal waits');
    $html = map_change_view(1, 'climb_Listed')['html'];
    check($offers('climb_Listed') === '-unrotate +coop +nade +broken' && str_contains($html, 'name="undo" value="' . $job . '"'), 'and can be taken back');
    same([t('mc_undone'), ''], map_change_do(1, 'climb_Listed', 'coop', $job), 'taken back, whatever is chosen');
    same([[], 0], [$jobs(), (int) val('SELECT COUNT(*) FROM zs_climb_decisions')], 'nothing is left of it');
    same('409 ' . t('mc_undo_late'), refusal(static fn() => map_change_do(1, 'climb_Listed', '', $job)), 'once');
    same(['undo', 'remove'], array_column(rotation_log_entries(1), 'what'), 'both stand in the log of the rotation');
    // the requests of the players: decided one by one, whatever the kind
    $id = $asked('normal', 'climb_Done', 'member');
    same(t('req_approved_mark', 'climb_Done', 'normal'), request_decide($id, true, '', request_actor()), 'a coop map becomes a normal one');
    $id = $asked('coop', 'climb_Done', 'member');
    same(t('req_was_done', 'climb_Done'), request_decide($id, true, '', request_actor()), 'one that is coop already');
    $id = $asked('nade', 'climb_Second', 'member');
    request_decide($id, false, 'no grenades', request_actor());
    same(['req_ok_normal climb_Done', 'req_ok_coop climb_Done', 'req_no_nade climb_Second'], $told(), 'each player hears of it');
    echo "ok\n";
    exit;
}

// ---- a player
check(map_change_on(1) && map_change_on(2) && !map_change_on(3), 'a server without a rotation that takes its decisions in the game has no window');
same(t('mc_suggest'), map_change_title(1), 'a player suggests');
same(['rotation coop nade', 'unrotate coop nade', 'rotation coop nade'], [$offers('climb_Old'), $offers('climb_Listed'), $offers('climb_New')], 'played, on the list, only a file: the same');
same('rotation nade normal', $offers('climb_Done'), 'a coop map: what it is not');
same('unrotate', $offers('ctf_Ash', 2), 'a server without Climb: its rotation');
same('-rotation coop nade', $offers('climb_Lost'), 'a map whose file is gone does not come into the rotation');
same(['climb_New', 'normal'], array_values((array) climb_map_mark(1, 'CLIMB_new')), 'a map nobody played is a normal one, with the letters of its file');
same(null, climb_map_mark(1, 'climb_nowhere'), 'a map the server does not have');

same([t('req_sent_mark', 'climb_New', 'nade'), ''], map_change_do(1, 'climb_New', 'nade'), 'a request about a map nobody played');
same('rotation coop -nade', $offers('climb_New'), 'it waits in its card');
same(t('req_already'), map_change_do(1, 'climb_New', 'nade')[0], 'asked once');
same([1, 1], [map_change_view(1, 'climb_New')['count'], (int) val('SELECT COUNT(*) FROM zs_web_requests')], 'the button counts it');
check(str_contains(map_change_button(1, 'climb_New'), '>1</b>') && str_contains(map_change_button(1, 'climb_Old'), 'hidden>0</b>'), 'only where one waits');
$theirs = $asked('coop', 'climb_Old', 'other');
check(str_contains(map_change_view(1, 'climb_Old')['html'], h(json_encode([t('mc_how_support'), t('req_support_ok')], JSON_UNESCAPED_UNICODE))), 'others asked: supported');
same(t('req_supported_mark', 'climb_Old', 'coop'), request_text('supported', 'coop', 'climb_Old'), 'and said so');
// by one more (the row is found by LAST_INSERT_ID, which SQLite does not have)
q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), 1)', [$theirs, $owner('member')]);
same(['coop' => ['votes' => 2, 'mine' => true]], array_map(static fn(array $r): array => array_diff_key($r, ['id' => 1]), requests_open_for(1, ['climb_OLD'])['climb_old']), 'two players');
check(str_contains(requests_badge(requests_open_for(1, ['climb_Old'])['climb_old']), h(t('req_kind_coop') . ': 2')), 'the badge of the archive says what for');
$asked('nade', 'climb_Old', 'other', 'rejected', ['decided_at' => time() - 86400, 'reason' => 'no grenades']);
same('rotation -coop -nade', $offers('climb_Old'), 'refused lately: not yet again');
check(str_contains(map_change_view(1, 'climb_Old')['html'], 'no grenades'), 'with the reason');
check(str_starts_with(refusal(static fn() => map_change_do(1, 'climb_Old', 'nade')), '409 '), 'the server says the same');
same('409 ' . t('req_is_mark', 'normal'), refusal(static fn() => map_change_do(1, 'climb_Listed', 'normal')), 'a kind the map has');
same('400 ' . t('failed'), refusal(static fn() => map_change_do(1, 'climb_Old', 'broken')), 'broken is no request');
same('400 ' . t('failed'), refusal(static fn() => map_change_do(1, 'climb_Old', 'pink')), 'nor is a kind that does not exist');
same('404 ' . t('req_no_marks'), refusal(static fn() => map_change_do(3, 'climb_Old', 'nade')), 'nothing for a game that decides itself');
same('403 ' . t('req_admin_only'), refusal(static fn() => map_change_do(1, 'climb_Old', '', str_repeat('a', 32))), 'a player takes no job back');
map_change_do(1, 'climb_Listed', 'unrotate');
same([[], 0], [$jobs(), (int) val('SELECT COUNT(*) FROM zs_climb_decisions')], 'nothing of a player goes to the game');
check(!map_change_view(1, 'climb_New')['wait'], 'and nothing waits for it');

// what the game made of the approved ones, and what got done another way
$late = $asked('nade', 'climb_Second', 'member', 'approved', ['job' => 'd7', 'decided_at' => time()]);
$bad = $asked('normal', 'climb_Second', 'member', 'approved', ['job' => 'd8', 'decided_at' => time()]);
q("INSERT INTO zs_climb_decisions (id, server_id, run_id, action, map_name, value, applied_at, result) VALUES (7, 1, 0, 'kind', 'climb_Second', 'nade', '2026-01-01', 'ok: done'),
    (8, 1, 0, 'kind', 'climb_Second', 'normal', '2026-01-01', 'refused: no map')");
$gone = $asked('normal', 'climb_Unmarked', 'member');
q("UPDATE zs_climb_maps SET kind='coop' WHERE map_name='climb_Old'");
requests_sync();
same(['ok', 'failed', 'approved'], [val('SELECT result FROM zs_web_requests WHERE id=?', [$late]), val('SELECT state FROM zs_web_requests WHERE id=?', [$bad]),
    val('SELECT state FROM zs_web_requests WHERE id=?', [$gone])], 'done, refused, and a map without a row is a normal one');
same('approved', val("SELECT state FROM zs_web_requests WHERE kind='coop' AND target='climb_old'"), 'a kind given in the game closes its request');
same(0, (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE kind='nade' AND target='climb_new' AND state<>'open'"), 'the others wait on');

same('[false,""]', moderation_as(__FILE__, 'guest'), 'a guest has no button');
same('ok', moderation_as(__FILE__, 'moderator'), 'a moderator');
same('ok', moderation_as(__FILE__, 'admin'), 'an admin');
echo "The window of a map OK\n";
