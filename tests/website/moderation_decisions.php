<?php
// php tests/website/moderation_decisions.php: what becomes of a decision of the moderation. A reason always reaches the
// author and an empty one tells nobody; what an admin removed a moderator does not bring back; a report does not shorten
// a longer mute; an edit leaves the author's words in the log; a server that decides in the game takes no decision here.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/webchat.php';
require ZS_ROOT . '/lib/server_live.php';
require ZS_ROOT . '/pages/moderate.php';
function registered_map_names(int $sid, array $names): array { return array_combine(array_map('mb_strtolower', $names), $names) ?: []; }

if (isset($argv[1])) {
    moderation_site($argv[1]);
    foreach ([[11, "deleted_by='admin', delete_reason='rude'"], [12, "deleted_by='mod', delete_reason='rude'"], [13, "deleted_by='mod', delete_reason=''"]] as [$id, $set]) {
        q('INSERT INTO zs_web_comments (id, server_id, kind, target, author_id, body, format, created) VALUES (?, 1, ?, ?, 3, ?, ?, 1)', [$id, 'map', 'm', 'words', 'bbcode']);
        q("UPDATE zs_web_comments SET state='deleted', deleted=1, $set WHERE id=?", [$id]);
    }
    $out = [];
    foreach ([11, 12, 13] as $id) {
        $out['button'][] = comments_can_restore(row('SELECT * FROM zs_web_comments WHERE id=?', [$id]));
        $out['refused'][] = refusal(static fn() => comments_moderate('cmt_restore', $id, ''));
        $out['state'][] = val('SELECT state FROM zs_web_comments WHERE id=?', [$id]);
    }
    $out['told'] = array_column(rows('SELECT kind, detail FROM zs_web_notifications ORDER BY id'), 'detail', 'kind');
    q("INSERT INTO zs_climb_runs (server_id, run_id, map_name, account_id, player_name, status, ms) VALUES (3, 5, 'm', 40, 'x', 'pending', 9)");
    $_GET['s'] = '3';
    $out['run'] = queue_run_decision(5, 'approve', '', true, $argv[1] === 'moderator')[1];
    $out['sent'] = (int) val('SELECT COUNT(*) FROM zs_climb_decisions');
    echo json_encode($out);
    exit(0);
}

$as = static fn(string $role): array => json_decode(moderation_as(__FILE__, $role), true);
$mod = $as('moderator');
same([[false, true, true], ['403 An admin removed this comment: only an admin restores it.', '', ''], ['deleted', 'visible', 'visible']], [$mod['button'], $mod['refused'], $mod['state']],
    'a moderator restores what the moderators removed');
same(['cmt_restored' => '12'], $mod['told'], 'the author of a comment removed with a reason hears that it is back, the one of a quiet removal nothing');
$admin = $as('admin');
same([[true, true, true], ['visible', 'visible', 'visible']], [$admin['button'], $admin['state']], 'an admin restores every one');
same(['On this server the runs are decided in the game.', 0], [$mod['run'], $mod['sent']], 'a decision the game would refuse is not sent');
check(str_contains($admin['run'], '[Climb] ReviewSource') && $admin['sent'] === 0, 'the admin reads which setting it is');

// ---------------- the reports, as a moderator ----------------
moderation_site('moderator');
// a mute of the chat alone is on the list of the blocked accounts too
[$where, $args] = moderate_blocked_sql('m.');
same(webchat_moderated(), str_contains($where, 'chat_until'), 'the blocked accounts: the chat is looked at where it is moderated');
$blocked = static fn(): array => array_column(rows("SELECT m.id FROM zs_web_members m WHERE $where", $args), 'id');
$were = $blocked();
if (webchat_moderated()) {
    q('UPDATE zs_web_members SET chat_until=? WHERE id=3', [time() + 600]);
    same(3, (int) array_values(array_diff($blocked(), $were))[0], 'a member muted in the chat');
    q('UPDATE zs_web_members SET chat_until=0 WHERE id=3');
}
$n = 20;
$report = static function (string $words = 'the reported words') use (&$n): int {
    $n++;
    q('INSERT INTO zs_web_comments (id, server_id, kind, target, author_id, body, format, created) VALUES (?, 1, ?, ?, 3, ?, ?, 1)', [$n, 'map', 'm', $words, 'bbcode']);
    q("INSERT INTO zs_web_content_reports (kind, target_id, server_id, author_id, reporter_id, category, snapshot, status, created) VALUES ('comment', ?, 1, 3, 4, 'spam', ?, 'open', 1)", [$n, $words]);
    return $n;
};
$act = static function (string $op, int $id, array $post): string {
    $_POST = $post + ['sum' => sha1((string) val('SELECT body FROM zs_web_comments WHERE id=?', [$id]))];
    return refusal(static fn() => reports_act($op, 'comment', $id));
};
$told = static function (): array {
    $out = array_map(static fn(array $r): string => $r['kind'] . ' ' . $r['detail'], rows('SELECT kind, detail FROM zs_web_notifications WHERE owner=(SELECT owner FROM zs_web_members WHERE id=3) ORDER BY id'));
    q('DELETE FROM zs_web_notifications');
    return $out;
};
$left = static fn(int $id): string => (string) val("SELECT status FROM zs_web_content_reports WHERE target_id=?", [$id]);

$id = $report();
same(['', []], [$act('crep_remove', $id, ['reason' => '']), $told()], 'removed without a reason: quietly');
same(['deleted', 'closed'], [val('SELECT state FROM zs_web_comments WHERE id=?', [$id]), $left($id)], 'the comment is gone, the report closed');
$id = $report();
same(['', ["cmt_removed $id|No insults here"]], [$act('crep_remove', $id, ['reason' => 'No insults here', 'mode' => 'silent']), $told()], 'a reason always reaches the author');
$id = $report();
q("INSERT INTO zs_web_content_reports (kind, target_id, server_id, author_id, reporter_id, category, snapshot, status, created) VALUES ('comment', ?, 1, 3, 2, 'other', 'x', 'open', 2)", [$id]);
$closed = $act('crep_close', $id, ['reason' => 'typed and not used']);
$news = rows('SELECT m.id, n.kind FROM zs_web_notifications n JOIN zs_web_members m ON m.owner=n.owner ORDER BY n.id');
same(['', 'visible', [[4, 'crep_closed'], [2, 'crep_closed']]], [$closed, val('SELECT state FROM zs_web_comments WHERE id=?', [$id]), array_map(static fn(array $r): array => [(int) $r['id'], $r['kind']], $news)],
    'closed without action: the comment stays, its author hears nothing and each person who reported it once');
$told();
$id = $report();
check(str_starts_with($act('crep_warn', $id, ['reason' => ' ']), '422 ') && $left($id) === 'open', 'a warning needs a reason');
$html = reports_actions(community_actor(), 'comment', $id, 'x', false);
check(preg_match('/<input name="reason" maxlength="200" required/', $html) === 1 && !str_contains($html, 'name="mode"'), 'the browser asks for it before the page is left');
foreach (['crep_close', 'crep_remove', 'crep_mute'] as $op) check(preg_match('/value="' . $op . '"[^>]* formnovalidate/', $html) === 1, "$op goes without a reason");
check(preg_match('/value="crep_warn"[^>]*formnovalidate/', $html) === 0, 'the warning does not');
check(substr_count($html, 'type="submit"') === 4 && substr_count($html, 'data-confirm="') === 4, 'nothing of it can be taken back, so each button asks first');

// a mute that lasts longer than the days chosen in the report
$until = time() + 20 * 86400;
q("UPDATE zs_web_members SET comment_until=?, comment_by='mod' WHERE id=3", [$until]);
check(str_starts_with($act('crep_mute', $id, ['days' => '3']), '422 This account is muted for longer already') && $left($id) === 'open' && (int) val('SELECT comment_until FROM zs_web_members WHERE id=3') === $until,
    'a report does not shorten a mute');
q("UPDATE zs_web_members SET comment_until=? WHERE id=3", [time() + 86400]);
check($act('crep_mute', $id, ['days' => '3']) === '' && (int) val('SELECT comment_until FROM zs_web_members WHERE id=3') > time() + 2 * 86400, 'it prolongs a shorter one');

// ---------------- the words of the author stay in the log ----------------
$id = $report('[b]Old[/b] words of the author');
comments_edit(community_viewer(), $id, 'new words', 'bbcode', str_repeat('why ', 60));
$log = (string) val("SELECT detail FROM zs_web_moderation_log WHERE action='cmt_edit'");
check(str_ends_with($log, ' · before: “Old words of the author”') && mb_strlen($log) < 200, 'the log keeps what an edit replaced, after a short reason');
$id = $report(str_repeat('long ', 150));
comments_edit(community_viewer(), $id, 'short', 'bbcode', '');
$log = (string) val("SELECT detail FROM zs_web_moderation_log WHERE action='cmt_edit' ORDER BY id DESC");
check(str_starts_with($log, 'before: “long long') && str_ends_with($log, '”') && mb_strlen($log) < 230, 'the beginning of a long text');

// ---------------- a line of the live chat ----------------
db()->exec('CREATE TABLE zs_server_live (server_id INTEGER, data TEXT)');
$now = time();
q('INSERT INTO zs_server_live VALUES (1, ?)', [json_encode(['map' => 'm', 'players' => [], 'chat' => [['n' => 1, 't' => $now, 'name' => 'Rude', 'text' => 'the bad words'], ['n' => 2, 't' => $now, 'name' => 'Kind', 'text' => 'hello']]])]);
foreach ([[1, 1], [2, 2], [3, 3]] as [$line, $mid]) q('INSERT INTO zs_web_chat_lines (id, server_id, owner, name, text, at, game) VALUES (?, 1, (SELECT owner FROM zs_web_members WHERE id=?), ?, ?, ?, 0)', [$line, $mid, 'n', "text $line", $now]);
$_GET['s'] = '1';
$off = static function (string $line): string {
    $_POST = ['line' => $line];
    return refusal(static fn() => moderate_chat_line(community_actor()));
};
$shown = static fn(): array => array_column(live_chat_lines(json_decode((string) val('SELECT data FROM zs_server_live'), true), 1), 'text');
same(['', ['hello']], [$off("g1.$now"), $shown()], 'a line of the game leaves the website');
same(['404 This message is no longer there.', '404 This message is no longer there.', '404 This message is no longer there.'], [$off("g1.$now"), $off('g2.' . ($now - 1)), $off('2')], 'once, and only a line there is');
same(['', '403 ' . t('mod_not_peer'), '403 ' . t('mod_not_self')], [$off('w3'), $off('w2'), $off('w1')], 'a message written on the website: of members');
same([2, 1], [(int) val('SELECT COUNT(*) FROM zs_web_chat_lines'), (int) val('SELECT MIN(id) FROM zs_web_chat_lines')], 'it is deleted');
same([['Rude: the bad words', '0'], ['text 3', '3']], array_map(static fn(array $r): array => [$r['detail'], (string) $r['subject_id']], rows("SELECT detail, subject_id FROM zs_web_moderation_log WHERE action='chat_remove' ORDER BY id")), 'both are in the journal');

// ---------------- the run the game sent back ----------------
q("INSERT INTO zs_climb_runs (server_id, run_id, map_name, account_id, player_name, status, ms) VALUES (1, 6, 'm', 40, 'x', 'pending', 9)");
q("INSERT INTO zs_climb_decisions (server_id, run_id, action, applied_at, result) VALUES (1, 6, 'approve', '2026-12-01 10:00:00', 'refused: the run is being checked')");
$_GET['s'] = '1';
$card = static fn(int $sid): string => run_mod_card(row('SELECT * FROM zs_climb_runs WHERE server_id=? AND run_id=6', [$sid]));
check(str_contains($card(1), 'The game did not take the last decision: the run is being checked') && str_contains($card(1), 'value="run_approve"'), 'the moderator reads why the run waits again');
q("INSERT INTO zs_climb_decisions (server_id, run_id, action, applied_at, result) VALUES (1, 6, 'approve', '2026-12-01 11:00:00', 'ok')");
check(!str_contains($card(1), 'did not take'), 'only of the last decision');
echo "Decisions OK\n";
