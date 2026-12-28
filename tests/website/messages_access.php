<?php
// php tests/website/messages_access.php: a private conversation belongs to its two people. A third one opens, moves and
// reports nothing of it, a moderator included; what one side deleted for good does not come back to it and stays with the
// other; a blocked or muted player writes nothing.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
moderation_site('member');

$tid = 0;
$write = static function (int $from, int $to, string $words) use (&$tid): int {
    q('INSERT IGNORE INTO zs_web_pm_threads (u_low, u_high, starter_id, created) VALUES (?, ?, ?, 1)', [min($from, $to), max($from, $to), $from]);
    $tid = (int) val('SELECT id FROM zs_web_pm_threads WHERE u_low=? AND u_high=?', [min($from, $to), max($from, $to)]);
    q('INSERT INTO zs_web_pm_messages (thread_id, sender_id, body, format, created) VALUES (?, ?, ?, ?, ?)', [$tid, $from, $words, 'bbcode', time() - 3600]);
    $id = (int) db()->lastInsertId();
    q('UPDATE zs_web_pm_threads SET last_id=?, last_at=1 WHERE id=?', [$id, $tid]);
    return $id;
};
// #3 and #4 write to each other; #1 is a moderator, #2 a stranger to them
$first = $write(3, 4, 'first words');
$second = $write(4, 3, 'second words');
$t = static fn(): array => (array) pm_thread($tid);
$read = static fn(int $who, string $part = 'live'): array => array_column(pm_messages($t(), $who, $part)[0], 'body');

same([true, true, false, false, false], array_map(static fn(int $who): bool => pm_in($t(), $who), [3, 4, 1, 2, 0]), 'two people are in it, no third one and no guest');
foreach ([1, 2, 0] as $stranger) {
    foreach (['pm_trash', 'pm_restore', 'pm_purge'] as $move) check(str_starts_with(refusal(static fn() => $move($tid, $stranger)), '404 '), "$move: not for #$stranger");
    check(str_starts_with(refusal(static fn() => pm_set_archived($tid, $stranger, true)), '404 '), "the archive: not for #$stranger");
    same([[], []], [pm_list($stranger, 'inbox')[0], pm_search_ids($stranger, 'inbox', 'words', true)], "#$stranger has no conversation and finds none of its words");
}
same([1, 1], [count(pm_list(3, 'inbox')[0]), count(pm_search_ids(3, 'inbox', 'first words', true))], 'its people do');
check(preg_match('~\$t = pm_thread\(\$tid\);\s+if \(\$t === null \|\| !pm_in\(\$t, \$mid\)\) throw~', aft_source(ZS_ROOT . '/pages/messages.php')) === 1, 'the page asks for them before it opens a number');

// a report: one of the two, of the other one's message
$report = static fn(int $id, int $who): string => substr(refusal(static fn() => reports_target('message', $id, $who)), 0, 3);
same(['', '422', '404', '404'], [$report($first, 4), $report($first, 3), $report($first, 1), $report($first, 2)], 'nobody else reports a message, nor reads it that way');

// deleted for good by one side: gone for it, there for the other
pm_trash($tid, 3, $first);
same([['second words'], ['first words'], ['first words', 'second words']], [$read(3), $read(3, 'trash'), $read(4)], 'in the Trash of one side');
check(pm_purge($tid, 3), 'emptied');
same([['second words'], [], ['first words', 'second words']], [$read(3), $read(3, 'trash'), $read(4)], 'deleted for good');
pm_restore($tid, 3);
same(['second words'], $read(3), 'nothing brings it back');
same(['404', ''], [$report($second, 1), $report($second, 3)], 'the words of the other one can still be reported');
same([], pm_search_ids(3, 'inbox', 'first words', true), 'nor does the search find it');
$third = $write(4, 3, 'third words');
same(['second words', 'third words'], $read(3), 'the conversation goes on after it');

// who may write
$can = static fn(int $from, int $to): ?string => pm_can_write(community_member_by_id($from), community_member_by_id($to));
same(null, $can(3, 4), 'they may write');
q('INSERT INTO zs_web_blocks (member_id, blocked_id, created) VALUES (4, 3, 1)');
same([t('pm_nobody'), t('pm_you_block')], [$can(3, 4), $can(4, 3)], 'a block stops both; the blocked one is not told of it');
q('DELETE FROM zs_web_blocks');
q("UPDATE zs_web_members SET pm_who='nobody' WHERE id=4");
same(t('pm_nobody'), $can(3, 4), 'who takes no messages gets none');
q("UPDATE zs_web_members SET pm_who='friends' WHERE id=4");
same([null, t('pm_friends_only')], [$can(3, 4), $can(2, 4)], 'friends only: an answer to what it wrote itself still comes, a stranger does not');
q("UPDATE zs_web_members SET pm_who='all', pm_until=? WHERE id=3", [time() + 60]);
check($can(3, 4) !== null && $can(4, 3) !== t('pm_nobody'), 'a muted player writes nothing');
q('UPDATE zs_web_members SET pm_until=0');
$sent = pm_send(community_viewer(), ['member' => 4], 'sent words', 'bbcode');
same([$tid, 3, 'sent words'], array_values((array) row('SELECT thread_id, sender_id, body FROM zs_web_pm_messages WHERE id=?', [$sent['id']])), 'a message of the one signed in goes under its own number');
echo "Messages OK\n";
