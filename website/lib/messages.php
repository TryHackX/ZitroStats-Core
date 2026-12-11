<?php
declare(strict_types=1);

// 7.6.0: private messages between two members, the tracker's model (includes/people.php). One conversation per pair
// (u_low < u_high). Each side has its own Archive (archived), its own floor of what it deleted for good (cleared) and its
// own Trash: the messages over cleared up to trash, put there at trashed. What a side is shown starts over
// max(cleared, trash): the list, its line of preview, the counts, the search, the poll and the badge. Every operation
// is explicit and idempotent (archive, unarchive, trash, restore, purge, empty), so an Undo is the opposite operation
// and a late Undo changes nothing. Nothing a side deleted comes back; the words under the floors of both sides leave
// the database (messages_gc). A message cannot be edited; only the moderation takes its words out, for both
// (pm_remove_by_mod, after a report that keeps them).

const PM_PAGE = 50;
const PM_LIST = 30;
const PM_LIST_PAGES = 20;   // "Show more" up to this many pages of conversations; older ones through the search
const PM_VIEWS = ['inbox', 'archive', 'trash'];

function messages_on(): bool
{
    return talk_ready() && people_messages_on();
}

// ---------------- one side of a conversation ----------------

function pm_side(array $t, int $me): string
{
    return (int) $t['u_low'] === $me ? 'low' : 'high';
}

function pm_other_id(array $t, int $me): int
{
    return (int) $t['u_low'] === $me ? (int) $t['u_high'] : (int) $t['u_low'];
}

function pm_in(array $t, int $me): bool
{
    return $me > 0 && ((int) $t['u_low'] === $me || (int) $t['u_high'] === $me);
}

function pm_cleared(array $t, int $me): int
{
    return (int) $t[pm_side($t, $me) . '_cleared'];
}

function pm_trash_upto(array $t, int $me): int
{
    return (int) $t[pm_side($t, $me) . '_trash'];
}

// The floor of what the side is shown: neither deleted nor in its Trash
function pm_floor(array $t, int $me): int
{
    return max(pm_cleared($t, $me), pm_trash_upto($t, $me));
}

function pm_archived(array $t, int $me): bool
{
    return (int) $t[pm_side($t, $me) . '_archived'] === 1;
}

function pm_trash_days(): int
{
    return (int) community_set('pm_trash_days');
}

// Where the conversation is for the side: place (inbox / archive: something shown; trash: only its Trash; none), live,
// trash (how many messages are in its Trash) and until (when they go for good)
function pm_state(array $t, int $me): array
{
    $floor = pm_floor($t, $me);
    $live = (int) $t['last_id'] > $floor;
    $cleared = pm_cleared($t, $me);
    $upto = pm_trash_upto($t, $me);
    $inTrash = $upto > $cleared ? (int) val('SELECT COUNT(*) FROM zs_web_pm_messages WHERE thread_id=? AND id>? AND id<=?', [(int) $t['id'], $cleared, $upto]) : 0;
    $at = (int) $t[pm_side($t, $me) . '_trashed'];
    $archived = pm_archived($t, $me);
    return ['place'=>$live ? ($archived ? 'archive' : 'inbox') : ($inTrash > 0 ? 'trash' : 'none'), 'archived'=>$archived, 'live'=>$live,
        'trash'=>$inTrash, 'until'=>$inTrash > 0 && $at > 0 ? $at + pm_trash_days() * 86400 : 0];
}

// The member's conversations with the columns of its own side, as a derived table (two ranges of two indexes, never an
// OR across them); two ? for the member
function pm_mine_sql(): string
{
    return '(SELECT t.id, t.u_high AS other, t.low_archived AS archived, t.low_cleared AS cleared, t.low_trash AS trash, t.low_trashed AS trashed,'
        . ' t.last_id, t.last_at FROM zs_web_pm_threads t WHERE t.u_low=?'
        . ' UNION ALL SELECT t.id, t.u_low, t.high_archived, t.high_cleared, t.high_trash, t.high_trashed, t.last_id, t.last_at'
        . ' FROM zs_web_pm_threads t WHERE t.u_high=?)';
}

function pm_thread(int $id): ?array
{
    return $id > 0 ? row('SELECT * FROM zs_web_pm_threads WHERE id=?', [$id]) : null;
}

function pm_thread_with(int $me, int $other): ?array
{
    if ($me <= 0 || $other <= 0 || $me === $other) return null;
    return row('SELECT * FROM zs_web_pm_threads WHERE u_low=? AND u_high=?', [min($me, $other), max($me, $other)]);
}

// ---------------- the numbers ----------------

// The unread messages of the signed-in member, the Inbox's and the Archive's (the badge of the envelope)
function messages_unread_count(): int
{
    static $memo = null;
    if ($memo !== null) return $memo;
    $me = people_me_id();
    if ($me <= 0 || !messages_on()) return $memo = 0;
    return $memo = (int) val('SELECT COUNT(*) FROM ' . pm_mine_sql() . ' x JOIN zs_web_pm_messages m ON m.thread_id=x.id AND m.id>GREATEST(x.cleared, x.trash)'
        . " WHERE x.last_id>GREATEST(x.cleared, x.trash) AND m.sender_id<>? AND m.read_at=0 AND m.removed=''", [$me, $me, $me]);
}

// The sizes of the three places and the unread messages of the two counted
function pm_box_counts(int $me): array
{
    $r = row('SELECT COALESCE(SUM(x.last_id>GREATEST(x.cleared, x.trash) AND x.archived=0), 0) AS inbox,'
        . ' COALESCE(SUM(x.last_id>GREATEST(x.cleared, x.trash) AND x.archived=1), 0) AS archive, COALESCE(SUM(x.trash>x.cleared), 0) AS trash'
        . ' FROM ' . pm_mine_sql() . ' x', [$me, $me]) ?? [];
    $out = ['inbox'=>(int) ($r['inbox'] ?? 0), 'archive'=>(int) ($r['archive'] ?? 0), 'trash'=>(int) ($r['trash'] ?? 0), 'unread_inbox'=>0, 'unread_archive'=>0];
    foreach (rows('SELECT x.archived, COUNT(*) AS n FROM ' . pm_mine_sql() . ' x JOIN zs_web_pm_messages m ON m.thread_id=x.id AND m.id>GREATEST(x.cleared, x.trash)'
        . " WHERE x.last_id>GREATEST(x.cleared, x.trash) AND m.sender_id<>? AND m.read_at=0 AND m.removed='' GROUP BY x.archived", [$me, $me, $me]) as $u) {
        $out[(int) $u['archived'] === 1 ? 'unread_archive' : 'unread_inbox'] = (int) $u['n'];
    }
    return $out;
}

// The newest moment of the member's conversations: whether a drawn list is still the truth
function pm_stamp(int $me): int
{
    return (int) val('SELECT COALESCE(MAX(x.last_at), 0) FROM ' . pm_mine_sql() . ' x', [$me, $me]);
}

// ---------------- reading ----------------

// One place's conversations, newest first (the Trash: by when they went there): [rows, more]. A row: id, other,
// archived, the last message of its part (last_id, last_body, last_format, last_sender, last_created, last_removed),
// unread (Inbox, Archive) or n and trashed (Trash). $ids narrows it (a search; [] is nothing).
function pm_list(int $me, string $view, int $offset = 0, int $limit = PM_LIST, ?array $ids = null): array
{
    $in = '';
    if ($ids !== null) {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [[], false];
        $in = ' AND x.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }
    $limit = max(1, min(PM_LIST * PM_LIST_PAGES, $limit));
    $offset = max(0, $offset);
    if ($view === 'trash') {
        $rows = rows('SELECT z.*, lm.body AS last_body, lm.format AS last_format, lm.sender_id AS last_sender, lm.created AS last_created, lm.removed AS last_removed'
            . ' FROM (SELECT x.id, x.other, x.archived, x.trashed,'
            . ' (SELECT MAX(m.id) FROM zs_web_pm_messages m WHERE m.thread_id=x.id AND m.id>x.cleared AND m.id<=x.trash) AS last_id,'
            . ' (SELECT COUNT(*) FROM zs_web_pm_messages m WHERE m.thread_id=x.id AND m.id>x.cleared AND m.id<=x.trash) AS n'
            . ' FROM ' . pm_mine_sql() . ' x WHERE x.trash>x.cleared' . $in . ') z JOIN zs_web_pm_messages lm ON lm.id=z.last_id'
            . ' ORDER BY z.trashed DESC, z.id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset, array_merge([$me, $me], $ids ?? []));
    } else {
        $rows = rows('SELECT x.id, x.other, x.archived, x.last_id, x.last_at, lm.body AS last_body, lm.format AS last_format, lm.sender_id AS last_sender,'
            . ' lm.created AS last_created, lm.removed AS last_removed,'
            . " (SELECT COUNT(*) FROM zs_web_pm_messages m WHERE m.thread_id=x.id AND m.id>GREATEST(x.cleared, x.trash) AND m.sender_id<>? AND m.read_at=0 AND m.removed='') AS unread"
            . ' FROM ' . pm_mine_sql() . ' x JOIN zs_web_pm_messages lm ON lm.id=x.last_id'
            . ' WHERE x.last_id>GREATEST(x.cleared, x.trash) AND x.archived=?' . $in
            . ' ORDER BY x.last_at DESC, x.id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset, array_merge([$me, $me, $me, $view === 'archive' ? 1 : 0], $ids ?? []));
    }
    return [array_slice($rows, 0, $limit), count($rows) > $limit];
}

// The conversations of a place whose other member's name holds $q, or (deep) whose words in that place do
function pm_search_ids(int $me, string $view, string $q, bool $deep): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $where = $view === 'trash' ? 'x.trash>x.cleared' : 'x.last_id>GREATEST(x.cleared, x.trash) AND x.archived=' . ($view === 'archive' ? 1 : 0);
    $mine = rows('SELECT x.id, x.other FROM ' . pm_mine_sql() . ' x WHERE ' . $where . ' LIMIT 3000', [$me, $me]);
    $cards = people_cards(array_column($mine, 'other'));
    $ids = [];
    foreach ($mine as $r) {
        if (mb_stripos((string) ($cards[(int) $r['other']]['name'] ?? ''), $q) !== false) $ids[] = (int) $r['id'];
    }
    if ($deep) {
        $range = $view === 'trash' ? 'm.id>x.cleared AND m.id<=x.trash' : 'm.id>GREATEST(x.cleared, x.trash)';
        foreach (rows('SELECT DISTINCT x.id FROM ' . pm_mine_sql() . ' x JOIN zs_web_pm_messages m ON m.thread_id=x.id AND ' . $range
            . " WHERE $where AND m.removed='' AND m.body LIKE ? LIMIT 200", [$me, $me, people_like($q)]) as $r) $ids[] = (int) $r['id'];
    }
    return array_values(array_unique($ids));
}

// A part of a conversation, oldest first: live (over the reader's floor) or trash (its Trash). The newest PM_PAGE, or
// the older ones before $before, or the newer ones after $after (the poll): [rows, older there are]
function pm_messages(array $t, int $me, string $part, int $before = 0, int $after = 0, int $limit = PM_PAGE): array
{
    $low = $part === 'trash' ? pm_cleared($t, $me) : pm_floor($t, $me);
    $high = $part === 'trash' ? pm_trash_upto($t, $me) : PHP_INT_MAX;
    if ($high <= $low) return [[], false];
    if ($after > 0) {
        return [rows('SELECT * FROM zs_web_pm_messages WHERE thread_id=? AND id>? AND id<=? ORDER BY id LIMIT 200', [(int) $t['id'], max($low, $after), $high]), false];
    }
    $rows = rows('SELECT * FROM zs_web_pm_messages WHERE thread_id=? AND id>? AND id<=?' . ($before > 0 ? ' AND id<?' : '') . ' ORDER BY id DESC LIMIT ' . ($limit + 1),
        array_merge([(int) $t['id'], $low, $high], $before > 0 ? [$before] : []));
    return [array_reverse(array_slice($rows, 0, $limit)), count($rows) > $limit];
}

// The other's messages of the part the reader is shown, up to $upto, marked read (never one it was not shown)
function pm_mark_read(array $t, int $me, string $part, int $upto): int
{
    $low = $part === 'trash' ? pm_cleared($t, $me) : pm_floor($t, $me);
    $high = $part === 'trash' ? min($upto, pm_trash_upto($t, $me)) : $upto;
    if ($high <= $low) return 0;
    return q('UPDATE zs_web_pm_messages SET read_at=? WHERE thread_id=? AND sender_id<>? AND read_at=0 AND id>? AND id<=?',
        [time(), (int) $t['id'], $me, $low, $high])->rowCount();
}

// The newest message of the reader that the other one read
function pm_read_upto(array $t, int $me): int
{
    return (int) val('SELECT COALESCE(MAX(id), 0) FROM zs_web_pm_messages WHERE thread_id=? AND sender_id=? AND read_at>0', [(int) $t['id'], $me]);
}

// ---------------- "is writing" ----------------

function pm_typing_window(): int
{
    return max(4, min(20, 2 * (int) community_set('pm_live') + 2));
}

function pm_typing_touch(array $t, int $me): void
{
    if (!(bool) community_set('pm_typing')) return;
    q('INSERT INTO zs_web_pm_typing (thread_id, member_id, until) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE until=VALUES(until)',
        [(int) $t['id'], $me, time() + pm_typing_window()]);
}

function pm_typing_other(array $t, int $me): bool
{
    return (bool) community_set('pm_typing')
        && (bool) val('SELECT 1 FROM zs_web_pm_typing WHERE thread_id=? AND member_id=? AND until>=?', [(int) $t['id'], pm_other_id($t, $me), time()]);
}

// ---------------- writing ----------------

function pm_muted_text(array $m): string
{
    $until = (int) ($m['pm_until'] ?? 0);
    $reason = trim((string) ($m['pm_reason'] ?? ''));
    return ($until >= COMMUNITY_FOREVER ? t('blocked_forever_pm') : t('blocked_until_pm', community_date($until))) . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : '');
}

// Why $me may not write to $other now (null: it may), in the order of the tracker's pmCanWrite. $other: a member row,
// or the defaults of a profile that has none yet (id 0), or null (nobody can sign in with that profile). One change
// from the tracker: who takes messages from friends only still gets the answer to what it wrote itself (in the
// tracker its own message could not be answered); "nobody" stays nobody.
function pm_can_write(?array $me, ?array $other): ?string
{
    if (!messages_on()) return t('pm_off');
    if ($me === null) return t('soc_signin');
    if ($other === null) return t('pm_no_account');
    $oid = (int) ($other['id'] ?? 0);
    $mid = (int) ($me['id'] ?? 0);
    if ($oid > 0 && $oid === $mid) return t('pm_self');
    if ((int) ($me['pm_until'] ?? 0) > time()) return pm_muted_text($me);
    [$iBlock, $theyBlock] = $oid > 0 && $mid > 0 ? people_blocks_between($mid, $oid) : [false, false];
    // a block of the other side is not told (as with invitations): it reads as not taking messages
    if ($theyBlock) return t('pm_nobody');
    if ($iBlock) return t('pm_you_block');
    $who = people_pm_who($other);
    if ($who === 'nobody') return t('pm_nobody');
    if ($who === 'friends' && !($oid > 0 && $mid > 0 && (people_are_friends($mid, $oid) || pm_they_wrote($mid, $oid)))) return t('pm_friends_only');
    return null;
}

// $other wrote to $me in their conversation (an answer to it is welcome)
function pm_they_wrote(int $me, int $other): bool
{
    $t = pm_thread_with($me, $other);
    return $t !== null && (bool) val('SELECT 1 FROM zs_web_pm_messages WHERE thread_id=? AND sender_id=? LIMIT 1', [(int) $t['id'], $other]);
}

// A message to a member ($to: ['member'=>id] or ['sid'=>, 'pid'=>] of a profile whose member row is made now):
// ['id', 'thread', 'other', 'member']
function pm_send(array $viewer, array $to, string $body, string $format): array
{
    if (!messages_on()) throw new CommunityRefusal(403, t('pm_off'));
    $format = rt_format_in($format);
    return community_atomic(static function () use ($viewer, $to, $body, $format): array {
        $me = social_lock_me($viewer);
        community_blocked($me, 'pm');
        $other = isset($to['member']) ? community_member_by_id((int) $to['member']) : people_member_for_profile((int) ($to['sid'] ?? 0), (int) ($to['pid'] ?? 0));
        if (($why = pm_can_write($me, $other)) !== null) throw new CommunityRefusal($other === null ? 404 : 403, $why);
        $body = rt_mentions_canonical($body, $format);
        if (($problem = rt_problem($body, $format, 'pm')) !== null) throw new CommunityRefusal(422, $problem);
        $mid = (int) $me['id'];
        $oid = (int) $other['id'];
        $now = time();
        q('INSERT IGNORE INTO zs_web_pm_threads (u_low, u_high, starter_id, created) VALUES (?, ?, ?, ?)', [min($mid, $oid), max($mid, $oid), $mid, $now]);
        $t = row('SELECT * FROM zs_web_pm_threads WHERE u_low=? AND u_high=? FOR UPDATE', [min($mid, $oid), max($mid, $oid)]);
        $new = (int) $t['last_id'] === 0;
        social_window($me, 'pm', 86400, (int) community_set('pm_day'), 'pm_day_full');
        social_net_window('pm', 3600, (int) community_set('pm_net_hour'));
        if ($new) {
            social_ladder($me, 'pmnew', 3, [30, 60, 120, 300], 600);
            social_window($me, 'pmnew', 3600, (int) community_set('pm_new_hour'), 'pm_new_full');
            social_window($me, 'pmnew', 86400, (int) community_set('pm_new_day'), 'pm_new_full');
        }
        // the same words to the same player, or to a third player, within ten minutes
        $same = array_map('intval', array_column(rows('SELECT DISTINCT thread_id FROM zs_web_pm_messages WHERE sender_id=? AND created>? AND body=? LIMIT 5',
            [$mid, $now - 600, $body]), 'thread_id'));
        if (in_array((int) $t['id'], $same, true)) throw new CommunityRefusal(429, t('pm_duplicate'));
        if (count($same) >= 2) throw new CommunityRefusal(429, t('pm_spread'));
        // the other side gets the conversation out of its Archive when the site says so, and always when it had
        // nothing of it shown any more (a conversation thrown away comes back as a new one, never into the Archive)
        $otherHad = (int) $t['last_id'] > pm_floor($t, $oid);
        q('INSERT INTO zs_web_pm_messages (thread_id, sender_id, body, format, created) VALUES (?, ?, ?, ?, ?)', [(int) $t['id'], $mid, $body, $format, $now]);
        $id = (int) db()->lastInsertId();
        $ms = pm_side($t, $mid);
        $os = pm_side($t, $oid);
        $back = (bool) community_set('pm_archive_returns') || !$otherHad;
        q("UPDATE zs_web_pm_threads SET last_id=?, last_at=?, {$ms}_archived=0" . ($back ? ", {$os}_archived=0" : '') . ' WHERE id=?', [$id, $now, (int) $t['id']]);
        q('DELETE FROM zs_web_pm_typing WHERE thread_id=? AND member_id=?', [(int) $t['id'], $mid]);
        social_event($me, 'pm');
        if ($new) social_event($me, 'pmnew');
        // 7.7.0: by e-mail too, when the other side chose it (lib/mail.php: one of a kind every few minutes)
        $otherHex = (string) ($other['owner_hex'] ?? '');
        if ($otherHex !== '' && function_exists('mail_notify')) {
            // the name the page shows for the sender: the profile it chose for messages (Privacy), not the one of this server
            $from = trim((string) (people_card($mid)['name'] ?? ''));
            if ($from === '') $from = trim((string) ($me['display'] ?? ''));
            if ($from === '') $from = '#' . $mid;
            mail_notify([$otherHex], 'pm', 0, '', '', static fn(): array => ['messages', t('mail_pm_text', $from), url(['p' => 'messages', 'with' => $mid])]);
        }
        return ['id'=>$id, 'thread'=>(int) $t['id'], 'other'=>$oid, 'member'=>$me];
    });
}

// ---------------- the operations ----------------

function pm_locked(int $tid, int $me): array
{
    $t = row('SELECT * FROM zs_web_pm_threads WHERE id=? FOR UPDATE', [$tid]);
    if ($t === null || !pm_in($t, $me)) throw new CommunityRefusal(404, t('pm_gone'));
    return $t;
}

// Into the Archive or out of it: whether anything changed
function pm_set_archived(int $tid, int $me, bool $on): bool
{
    return community_atomic(static function () use ($tid, $me, $on): bool {
        $t = pm_locked($tid, $me);
        $col = pm_side($t, $me) . '_archived';
        return q("UPDATE zs_web_pm_threads SET $col=? WHERE id=? AND $col<>?", [$on ? 1 : 0, $tid, $on ? 1 : 0])->rowCount() > 0;
    });
}

// Into the Trash: what the side is shown, up to the last message the page had ($upto: a newer one stays where it is).
// With pm_trash_days 0 there is no Trash: deleted for good at once. ['changed', 'final', 'was', 'upto']
function pm_trash(int $tid, int $me, int $upto = 0): array
{
    $final = pm_trash_days() === 0;
    return community_atomic(static function () use ($tid, $me, $upto, $final): array {
        $t = pm_locked($tid, $me);
        $s = pm_side($t, $me);
        $cleared = (int) $t[$s . '_cleared'];
        $was = (int) $t[$s . '_trash'];
        $target = $upto > 0 ? min((int) $t['last_id'], $upto) : (int) $t['last_id'];
        // the edge is a message of the conversation (a number between two of them would make an empty Trash)
        if ($target < (int) $t['last_id']) $target = (int) val('SELECT COALESCE(MAX(id), 0) FROM zs_web_pm_messages WHERE thread_id=? AND id<=?', [$tid, $target]);
        if ($target <= max($cleared, $was)) return ['changed'=>false, 'final'=>$final, 'was'=>$was, 'upto'=>$was];
        if ($final) {
            q("UPDATE zs_web_pm_threads SET {$s}_cleared=GREATEST({$s}_cleared, ?), {$s}_trash=0, {$s}_trashed=0 WHERE id=?", [$target, $tid]);
            return ['changed'=>true, 'final'=>true, 'was'=>$was, 'upto'=>0];
        }
        q("UPDATE zs_web_pm_threads SET {$s}_trash=?, {$s}_trashed=? WHERE id=?", [$target, time(), $tid]);
        return ['changed'=>true, 'final'=>false, 'was'=>$was, 'upto'=>$target];
    });
}

// Out of the Trash, back where the conversation is (Inbox or Archive). An Undo names what it undoes: $from = the edge
// its Trash set, $to = the one before; when the Trash is no longer that (restored, purged, grown), it changes nothing.
function pm_restore(int $tid, int $me, ?int $to = null, ?int $from = null): array
{
    return community_atomic(static function () use ($tid, $me, $to, $from): array {
        $t = pm_locked($tid, $me);
        $s = pm_side($t, $me);
        $place = (int) $t[$s . '_archived'] === 1 ? 'archive' : 'inbox';
        $was = (int) $t[$s . '_trash'];
        if ($was === 0 || ($from !== null && $from !== $was)) return ['changed'=>false, 'stale'=>$from !== null && $from !== $was, 'place'=>$place];
        $cleared = (int) $t[$s . '_cleared'];
        $keep = $to !== null && $to > $cleared && $to < $was ? $to : 0;
        q("UPDATE zs_web_pm_threads SET {$s}_trash=?, {$s}_trashed=IF(?=0, 0, {$s}_trashed) WHERE id=?", [$keep, $keep, $tid]);
        return ['changed'=>true, 'stale'=>false, 'place'=>$place];
    });
}

// Delete for good what is in the side's Trash (the other side's copy stays)
function pm_purge(int $tid, int $me): bool
{
    return community_atomic(static function () use ($tid, $me): bool {
        $t = pm_locked($tid, $me);
        $s = pm_side($t, $me);
        // the assignments go left to right: cleared reads trash before it is emptied
        return q("UPDATE zs_web_pm_threads SET {$s}_cleared=GREATEST({$s}_cleared, {$s}_trash), {$s}_trash=0, {$s}_trashed=0 WHERE id=? AND {$s}_trash>0",
            [$tid])->rowCount() > 0;
    });
}

function pm_empty_trash(int $me): int
{
    $n = 0;
    foreach (['low', 'high'] as $s) {
        $n += q("UPDATE zs_web_pm_threads SET {$s}_cleared=GREATEST({$s}_cleared, {$s}_trash), {$s}_trash=0, {$s}_trashed=0 WHERE u_{$s}=? AND {$s}_trash>0",
            [$me])->rowCount();
    }
    return $n;
}

// The moderation takes a message's words out for both sides (a report keeps them in its snapshot)
function pm_remove_by_mod(int $id): bool
{
    return q("UPDATE zs_web_pm_messages SET body='', removed=? WHERE id=? AND removed=''", [is_admin() ? 'admin' : 'mod', $id])->rowCount() > 0;
}

// ---------------- clean-up (community_gc, once an hour) ----------------

function messages_gc(): void
{
    $cut = time() - pm_trash_days() * 86400;
    foreach (['low', 'high'] as $s) {
        for ($i = 0; $i < 10; $i++) {
            $n = q("UPDATE zs_web_pm_threads SET {$s}_cleared=GREATEST({$s}_cleared, {$s}_trash), {$s}_trash=0, {$s}_trashed=0"
                . " WHERE {$s}_trashed>0 AND {$s}_trashed<=? ORDER BY {$s}_trashed LIMIT 500", [$cut])->rowCount();
            if ($n < 500) break;
        }
    }
    // the words nobody is shown any more (under the floors of both sides) leave the database, in batches
    for ($i = 0; $i < 10; $i++) {
        $ids = array_map('intval', array_column(rows('SELECT m.id FROM zs_web_pm_messages m JOIN zs_web_pm_threads t ON t.id=m.thread_id'
            . ' WHERE m.id<=LEAST(t.low_cleared, t.high_cleared) LIMIT 2000'), 'id'));
        if (!$ids) break;
        q('DELETE FROM zs_web_pm_messages WHERE id IN (' . implode(',', $ids) . ')');
        if (count($ids) < 2000) break;
    }
    q('DELETE FROM zs_web_pm_typing WHERE until<?', [time() - 60]);
}
