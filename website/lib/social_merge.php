<?php
declare(strict_types=1);

// what two members of one person had of comments, votes, friends, blocks, conversations and reports becomes
// the new member's when their accounts join (lib/profile_links.php member_rekey_member, both rows there; the old row
// stays, empty of these). In the transaction of the merge. Never an error of a unique key, nothing deleted comes back:
// - comments: the author changes; votes: the new member's own vote of a comment stays, its votes on its own comments
//   go, the counts of the comments touched are counted again;
// - friends: one row a pair; where both had the same third person the friendship wins over an invitation; none with
//   oneself, none with someone blocked either way;
// - blocks: both ways, none of oneself;
// - conversations: the one of the two members with each other goes (one person); a conversation of the old member
//   with somebody the new one never wrote to is the new one's; where both wrote to the same person, the messages join
//   the new member's conversation and each side keeps the furthest it deleted (GREATEST of its floors: a message of
//   one conversation older than what was deleted in the other may hide with it; nothing deleted comes back), stays
//   archived only when both were, and its trash time is the later one;
// - reports: the new member's own report of a thing stays (a unique key: one open report of a thing a member),
//   the author and the earlier sender of a reported message follow, a report of oneself goes;
// - the warnings of the moderation follow the person, the notes of invitations lead to the new member.

function social_merge_members(int $old, int $new): void
{
    if ($old <= 0 || $new <= 0 || $old === $new || !has_table('zs_web_friends')) return;
    social_merge_comments($old, $new);
    social_merge_blocks($old, $new);
    social_merge_friends($old, $new);
    social_merge_threads($old, $new);
    social_merge_reports($old, $new);
    member_rekey_soft('zs_web_moderation_log', "UPDATE zs_web_moderation_log SET subject_id=? WHERE subject_id=? AND action='warn'", [$new, $old]);
    if (has_table('zs_web_notifications')) {
        q("UPDATE zs_web_notifications SET detail=? WHERE kind IN ('fr_request', 'fr_accepted') AND detail=?", [(string) $new, (string) $old]);
    }
    // the profiles of the game the old member had (lib/member_profiles.php): the new one's (one row a profile); a grant
    // not given yet does not stop the merge (the next visit of the member writes them)
    if (member_profiles_ready()) {
        try {
            q('UPDATE zs_web_member_profiles SET member_id=? WHERE member_id=?', [$new, $old]);
        } catch (Throwable $e) {
            member_profiles_soft($e);
        }
    }
}

function social_merge_comments(int $old, int $new): void
{
    $touched = array_map('intval', array_merge(
        array_column(rows('SELECT comment_id FROM zs_web_comment_votes WHERE member_id=?', [$old]), 'comment_id'),
        array_column(rows('SELECT id FROM zs_web_comments WHERE author_id IN (?, ?)', [$old, $new]), 'id')));
    q('UPDATE zs_web_comments SET author_id=? WHERE author_id=?', [$new, $old]);
    q('UPDATE IGNORE zs_web_comment_votes SET member_id=? WHERE member_id=?', [$new, $old]);
    q('DELETE FROM zs_web_comment_votes WHERE member_id=?', [$old]);
    q('DELETE v FROM zs_web_comment_votes v JOIN zs_web_comments c ON c.id=v.comment_id WHERE v.member_id=? AND c.author_id=?', [$new, $new]);
    foreach (array_chunk(array_values(array_unique($touched)), 500) as $ids) {
        $in = implode(',', $ids);
        q("UPDATE zs_web_comments c LEFT JOIN (SELECT comment_id, SUM(vote>0) AS u, SUM(vote<0) AS d FROM zs_web_comment_votes WHERE comment_id IN ($in)
            GROUP BY comment_id) v ON v.comment_id=c.id SET c.ups=IFNULL(v.u, 0), c.downs=IFNULL(v.d, 0), c.score=IFNULL(v.u, 0)-IFNULL(v.d, 0) WHERE c.id IN ($in)");
    }
}

function social_merge_blocks(int $old, int $new): void
{
    q('UPDATE IGNORE zs_web_blocks SET member_id=? WHERE member_id=?', [$new, $old]);
    q('UPDATE IGNORE zs_web_blocks SET blocked_id=? WHERE blocked_id=?', [$new, $old]);
    q('DELETE FROM zs_web_blocks WHERE member_id=? OR blocked_id=? OR member_id=blocked_id', [$old, $old]);
}

function social_merge_friends(int $old, int $new): void
{
    foreach (rows('SELECT * FROM zs_web_friends WHERE u_low=? OR u_high=? FOR UPDATE', [$old, $old]) as $f) {
        q('DELETE FROM zs_web_friends WHERE u_low=? AND u_high=?', [(int) $f['u_low'], (int) $f['u_high']]);
        $other = (int) $f['u_low'] === $old ? (int) $f['u_high'] : (int) $f['u_low'];
        if ($other === $new) continue;
        $lo = min($new, $other);
        $hi = max($new, $other);
        $by = (int) $f['requester_id'] === $old ? $new : (int) $f['requester_id'];
        $have = row('SELECT status FROM zs_web_friends WHERE u_low=? AND u_high=? FOR UPDATE', [$lo, $hi]);
        if ($have === null) {
            q('INSERT INTO zs_web_friends (u_low, u_high, requester_id, status, created, accepted) VALUES (?, ?, ?, ?, ?, ?)',
                [$lo, $hi, $by, (string) $f['status'], (int) $f['created'], (int) $f['accepted']]);
        } elseif ($have['status'] === 'pending' && $f['status'] === 'accepted') {
            q("UPDATE zs_web_friends SET status='accepted', requester_id=?, created=?, accepted=? WHERE u_low=? AND u_high=?",
                [$by, (int) $f['created'], (int) $f['accepted'], $lo, $hi]);
        }
    }
    // a block ends a friendship and an invitation (as people_op does)
    q('DELETE f FROM zs_web_friends f JOIN zs_web_blocks b ON (b.member_id=f.u_low AND b.blocked_id=f.u_high) OR (b.member_id=f.u_high AND b.blocked_id=f.u_low)
        WHERE f.u_low=? OR f.u_high=?', [$new, $new]);
}

// The place of one side of a conversation: [archived, cleared, trash, trashed]
function social_merge_side(array $t, string $side): array
{
    return [(int) $t[$side . '_archived'], (int) $t[$side . '_cleared'], (int) $t[$side . '_trash'], (int) $t[$side . '_trashed']];
}

function social_merge_threads(int $old, int $new): void
{
    q('DELETE FROM zs_web_pm_typing WHERE member_id=?', [$old]);
    // one person with itself: that conversation goes, its messages with it
    $self = row('SELECT id FROM zs_web_pm_threads WHERE u_low=? AND u_high=? FOR UPDATE', [min($old, $new), max($old, $new)]);
    if ($self !== null) {
        q('DELETE FROM zs_web_pm_messages WHERE thread_id=?', [(int) $self['id']]);
        q('DELETE FROM zs_web_pm_typing WHERE thread_id=?', [(int) $self['id']]);
        q('DELETE FROM zs_web_pm_threads WHERE id=?', [(int) $self['id']]);
    }
    $cols = ['archived', 'cleared', 'trash', 'trashed'];
    foreach (rows('SELECT * FROM zs_web_pm_threads WHERE u_low=? OR u_high=? ORDER BY id FOR UPDATE', [$old, $old]) as $t) {
        $tid = (int) $t['id'];
        $other = (int) $t['u_low'] === $old ? (int) $t['u_high'] : (int) $t['u_low'];
        $mineOld = (int) $t['u_low'] === $old ? 'low' : 'high';
        $theirsOld = $mineOld === 'low' ? 'high' : 'low';
        $lo = min($new, $other);
        $hi = max($new, $other);
        $mineNew = $new < $other ? 'low' : 'high';
        $theirsNew = $mineNew === 'low' ? 'high' : 'low';
        $n = row('SELECT * FROM zs_web_pm_threads WHERE u_low=? AND u_high=? FOR UPDATE', [$lo, $hi]);
        if ($n === null) {
            // the same conversation under the new member: its sides follow their members
            $set = ['u_low'=>$lo, 'u_high'=>$hi, 'starter_id'=>(int) $t['starter_id'] === $old ? $new : (int) $t['starter_id']];
            foreach ([[$mineOld, $mineNew], [$theirsOld, $theirsNew]] as [$from, $to]) {
                foreach ($cols as $c) $set[$to . '_' . $c] = (int) $t[$from . '_' . $c];
            }
            q('UPDATE zs_web_pm_threads SET ' . implode(', ', array_map(static fn(string $c): string => $c . '=?', array_keys($set))) . ' WHERE id=?',
                array_merge(array_values($set), [$tid]));
            continue;
        }
        // both wrote to the same person: one conversation (the new member's), each side as far as it deleted
        $nid = (int) $n['id'];
        q('UPDATE zs_web_pm_messages SET thread_id=? WHERE thread_id=?', [$nid, $tid]);
        q('DELETE FROM zs_web_pm_typing WHERE thread_id=?', [$tid]);
        $set = [];
        foreach ([[$mineOld, $mineNew], [$theirsOld, $theirsNew]] as [$from, $to]) {
            [$aOld, $cOld, $trOld, $tdOld] = social_merge_side($t, $from);
            [$aNew, $cNew, $trNew, $tdNew] = social_merge_side($n, $to);
            $set[$to . '_archived'] = $aOld && $aNew ? 1 : 0;
            $set[$to . '_cleared'] = max($cOld, $cNew);
            $set[$to . '_trash'] = max($trOld, $trNew);
            $set[$to . '_trashed'] = max($tdOld, $tdNew);
        }
        $last = row('SELECT MAX(id) AS id, MAX(created) AS at FROM zs_web_pm_messages WHERE thread_id=?', [$nid]);
        $set['last_id'] = (int) ($last['id'] ?? 0);
        $set['last_at'] = (int) ($last['at'] ?? 0);
        $set['created'] = min((int) $n['created'], (int) $t['created']);
        q('UPDATE zs_web_pm_threads SET ' . implode(', ', array_map(static fn(string $c): string => $c . '=?', array_keys($set))) . ' WHERE id=?',
            array_merge(array_values($set), [$nid]));
        q('DELETE FROM zs_web_pm_threads WHERE id=?', [$tid]);
    }
    q('UPDATE zs_web_pm_messages SET sender_id=? WHERE sender_id=?', [$new, $old]);
    q('UPDATE zs_web_pm_threads SET starter_id=? WHERE starter_id=?', [$new, $old]);
}

function social_merge_reports(int $old, int $new): void
{
    if (!has_table('zs_web_content_reports')) return;
    q('UPDATE IGNORE zs_web_content_reports SET reporter_id=? WHERE reporter_id=?', [$new, $old]);
    q('DELETE FROM zs_web_content_reports WHERE reporter_id=?', [$old]);
    q('UPDATE zs_web_content_reports SET author_id=? WHERE author_id=?', [$new, $old]);
    q('UPDATE zs_web_content_reports SET context_sender=? WHERE context_sender=?', [$new, $old]);
    q('DELETE FROM zs_web_content_reports WHERE reporter_id=author_id');
}
