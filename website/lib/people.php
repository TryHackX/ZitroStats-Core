<?php
declare(strict_types=1);

// the people of the community: the profile a member shows in comments, messages and among friends, friends (one row per pair: a request, then a
// friendship), blocks (one way), who may write to a member or invite it, the limits of the social actions and the
// search of players. A member is zs_web_members.id; names are never unique, so everything goes by id.

const SOCIAL_AVATARS = 8;
// an invitation from the same member again within this time (seconds) waits on the list without a notification: neither
// a refusal nor "invite, take back, invite" rings twice
const PEOPLE_ASK_QUIET = 7 * 86400;

function talk_ready(): bool
{
    return social_ready('talk');
}

function people_friends_on(): bool
{
    return talk_ready() && (bool) community_set('fr_enabled');
}

function people_messages_on(): bool
{
    return talk_ready() && (bool) community_set('pm_enabled');
}

// The signed-in member's row (null before its first action); the pages that only read use it.
function people_me(): ?array
{
    $viewer = community_viewer();
    return $viewer === null || !talk_ready() ? null : $viewer['member'];
}

function people_me_id(): int
{
    return (int) (people_me()['id'] ?? 0);
}

// Inside community_atomic: the signed-in member's row, created and locked, with the profile it shows chosen at its
// first social action (its profile on this server, else its first one; Privacy changes it). Social pages need HTTPS
// as the account does.
function social_lock_me(array $viewer): array
{
    if (!player_private_transport()) throw new CommunityRefusal(403, t('soc_https'));
    $m = community_lock_member($viewer);
    // chosen once, and again when that profile is not the member's any more (an account of the game unlinked, merged)
    $shown = [(int) ($m['social_sid'] ?? 0), (int) ($m['social_pid'] ?? 0)];
    $mine = array_filter($viewer['profiles'], static fn(array $p): bool => [(int) $p['server_id'], (int) $p['profile_id']] === $shown);
    if ($shown[1] <= 0 || !$mine) {
        [$sid, $pid] = community_home($viewer);
        if ($pid > 0) {
            q('UPDATE zs_web_members SET social_sid=?, social_pid=? WHERE id=?', [$sid, $pid, (int) $m['id']]);
            $m['social_sid'] = $sid;
            $m['social_pid'] = $pid;
        }
    }
    $m['owner_hex'] = strtolower((string) $m['owner_hex']);
    return $m;
}

// ---------------- names ----------------

// The members of $ids as the pages show them, in one query: [id => [id, name, sid, pid, owner_hex, role, joined]].
// The name is the current one of the profile the member shows (its home profile until it chose one).
function people_cards(array $ids): array
{
    static $memo = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    $need = array_values(array_filter($ids, static fn(int $i): bool => !isset($memo[$i])));
    foreach (array_chunk($need, 500) as $chunk) {
        $rows = rows('SELECT m.id, HEX(m.owner) AS owner_hex, m.display, m.role, m.joined, IF(m.social_pid>0, m.social_sid, m.home_sid) AS sid,
            IF(m.social_pid>0, m.social_pid, m.home_pid) AS pid, p.name AS pname FROM zs_web_members m
            LEFT JOIN zs_players p ON p.server_id=IF(m.social_pid>0, m.social_sid, m.home_sid) AND p.profile_id=IF(m.social_pid>0, m.social_pid, m.home_pid)
            WHERE m.id IN (' . implode(',', $chunk) . ')');
        foreach ($rows as $r) {
            $name = trim((string) ($r['pname'] ?? ''));
            if ($name === '') $name = trim((string) $r['display']);
            $memo[(int) $r['id']] = ['id'=>(int) $r['id'], 'name'=>$name !== '' ? $name : '#' . $r['id'], 'sid'=>(int) $r['sid'], 'pid'=>(int) $r['pid'],
                'owner_hex'=>strtolower((string) $r['owner_hex']), 'role'=>(string) $r['role'], 'joined'=>(int) $r['joined']];
        }
        foreach ($chunk as $i) {
            $memo[$i] ??= ['id'=>$i, 'name'=>t('soc_gone'), 'sid'=>0, 'pid'=>0, 'owner_hex'=>'', 'role'=>'member', 'joined'=>0, 'gone'=>true];
        }
    }
    $out = [];
    foreach ($ids as $i) $out[$i] = $memo[$i];
    return $out;
}

// The account in $column has a name like $q, the one its card shows or the one it had at its last action: [condition, arguments]
function people_named_sql(string $column, string $q): array
{
    $like = like($q);
    if (!talk_ready()) return ["$column IN (SELECT n.id FROM zs_web_members n WHERE n.display LIKE ?)", [$like]];
    return ["$column IN (SELECT n.id FROM zs_web_members n LEFT JOIN zs_players np ON np.server_id=IF(n.social_pid>0, n.social_sid, n.home_sid)
        AND np.profile_id=IF(n.social_pid>0, n.social_pid, n.home_pid) WHERE np.name LIKE ? OR n.display LIKE ?)", [$like, $like]];
}

function people_card(int $id): array
{
    return people_cards([$id])[$id] ?? ['id'=>$id, 'name'=>t('soc_gone'), 'sid'=>0, 'pid'=>0, 'owner_hex'=>'', 'role'=>'member', 'joined'=>0, 'gone'=>true];
}

function people_profile_url(array $c): string
{
    return $c['pid'] > 0 && isset(registered_servers()[$c['sid']]) ? url(['s'=>$c['sid'], 'p'=>'player', 'id'=>$c['pid']]) : '';
}

// The letter of a member in one of the colours of the palette (no pictures on this site)
function people_avatar(array $c, string $class = ''): string
{
    $name = ltrim((string) $c['name']);
    $letter = $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
    return '<span class="soc-av soc-av-' . ($c['id'] % SOCIAL_AVATARS) . ($class !== '' ? ' ' . $class : '') . '" aria-hidden="true">' . h($letter) . '</span>';
}

function people_server_label(array $c): string
{
    $servers = registered_servers();
    if (count($servers) < 2 || !isset($servers[$c['sid']])) return '';
    return '<span class="soc-srv">' . h((string) $servers[$c['sid']]['name']) . '</span>';
}

// The member's name as a link to its profile, with its letter and the label of its server
function people_name_html(array $c, bool $avatar = true): string
{
    $name = '<span class="soc-name">' . h($c['name']) . '</span>';
    $href = people_profile_url($c);
    return ($avatar ? people_avatar($c) : '') . ($href !== '' ? '<a class="soc-who" href="' . h($href) . '">' . $name . '</a>' : '<span class="soc-who">' . $name . '</span>')
        . people_server_label($c);
}

// The member of the account of a game profile, its row made when it has none yet (someone writes to it or invites it
// before it came to the website: its joined stays 0 until its own first action). Null for a profile nobody can sign
// in with.
function people_member_for_profile(int $sid, int $pid): ?array
{
    if ($pid <= 0 || !isset(registered_servers()[$sid])) return null;
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null) return null;
    $m = community_member_by_owner($owner);
    if ($m === null) {
        $name = (string) (val('SELECT name FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $pid]) ?? '');
        q('INSERT IGNORE INTO zs_web_members (owner, display, home_sid, home_pid, created, last_seen) VALUES (UNHEX(?), ?, ?, ?, ?, 0)',
            [$owner, mb_substr($name, 0, 64), $sid, $pid, time()]);
        $m = community_member_by_owner($owner);
    }
    // the game tells this player of new messages from now on (lib/member_profiles.php)
    if ($m !== null) member_profiles_add($sid, $pid, (int) $m['id']);
    return $m;
}

// The member a form names: member=<id>, or profile=<sid>:<pid> (a player found by the search who has no row yet)
function people_member_from_request(array $src): ?array
{
    $id = (string) ($src['member'] ?? '');
    if (preg_match('/^[1-9][0-9]{0,9}$/D', $id)) return community_member_by_id((int) $id);
    $profile = (string) ($src['profile'] ?? '');
    if (preg_match('/^([1-9][0-9]{0,8}):([1-9][0-9]{0,9})$/D', $profile, $m)) return people_member_for_profile((int) $m[1], (int) $m[2]);
    return null;
}

// A new account: younger than cmt_new_days, counted from its own first action. Its links are drawn as text and
// its pauses are longer.
function people_is_new(array $m): bool
{
    $days = (int) community_set('cmt_new_days');
    if ($days <= 0 || ($m['role'] ?? '') === 'moderator') return false;
    $joined = (int) ($m['joined'] ?? 0);
    return $joined === 0 || $joined > time() - $days * 86400;
}

// ---------------- consent ----------------

// Who may write to member $m: 'all', 'friends' or 'nobody' (its own choice, else the site's). With friends off the
// member's own "friends" means nobody (it wanted fewer), the site's "friends" means all.
function people_pm_who(array $m): string
{
    $friends = (bool) community_set('fr_enabled');
    $own = $m['pm_who'] ?? null;
    if (is_string($own) && in_array($own, ['all', 'friends', 'nobody'], true)) return $own === 'friends' && !$friends ? 'nobody' : $own;
    $site = (string) community_set('pm_who');
    return $site === 'friends' && !$friends ? 'all' : $site;
}

function people_fr_who(array $m): string
{
    return ($m['fr_who'] ?? null) === 'nobody' ? 'nobody' : 'all';
}

// ---------------- blocks ----------------

// [a blocks b, b blocks a]
function people_blocks_between(int $a, int $b): array
{
    if ($a <= 0 || $b <= 0) return [false, false];
    $ids = array_map('intval', array_column(rows('SELECT member_id FROM zs_web_blocks WHERE (member_id=? AND blocked_id=?) OR (member_id=? AND blocked_id=?)',
        [$a, $b, $b, $a]), 'member_id'));
    return [in_array($a, $ids, true), in_array($b, $ids, true)];
}

// The members $me blocks (for the folded comments) and, with $both, also those who block $me (for notifications)
function people_block_ids(int $me, bool $both = false): array
{
    static $memo = [];
    $key = $me . ($both ? 'b' : 'o');
    if (isset($memo[$key])) return $memo[$key];
    if ($me <= 0 || !talk_ready()) return $memo[$key] = [];
    $ids = array_map('intval', array_column(rows('SELECT blocked_id FROM zs_web_blocks WHERE member_id=?', [$me]), 'blocked_id'));
    if ($both) $ids = array_merge($ids, array_map('intval', array_column(rows('SELECT member_id FROM zs_web_blocks WHERE blocked_id=?', [$me]), 'member_id')));
    return $memo[$key] = array_values(array_unique($ids));
}

// The members who block $me (who may not be answered under their comments); read anew each time, also inside a write
function people_blocker_ids(int $me): array
{
    if ($me <= 0 || !talk_ready()) return [];
    return array_map('intval', array_column(rows('SELECT member_id FROM zs_web_blocks WHERE blocked_id=?', [$me]), 'member_id'));
}

// ---------------- friends ----------------

function people_pair(int $a, int $b): array
{
    return $a < $b ? [$a, $b] : [$b, $a];
}

// none, friends, sent (I asked) or received (they asked)
function people_friend_state(int $me, int $other): string
{
    if ($me <= 0 || $other <= 0 || $me === $other) return 'none';
    [$lo, $hi] = people_pair($me, $other);
    $r = row('SELECT requester_id, status FROM zs_web_friends WHERE u_low=? AND u_high=?', [$lo, $hi]);
    if ($r === null) return 'none';
    if ($r['status'] === 'accepted') return 'friends';
    return (int) $r['requester_id'] === $me ? 'sent' : 'received';
}

function people_are_friends(int $a, int $b): bool
{
    return people_friends_on() && people_friend_state($a, $b) === 'friends';
}

// The rows of one list of the friends tab: friends, incoming, sent or blocked: [[other, at], ...] newest first
function people_list(int $me, string $view, int $limit = 1000): array
{
    if ($view === 'blocked') {
        $rows = rows('SELECT blocked_id AS other, created AS at FROM zs_web_blocks WHERE member_id=? ORDER BY created DESC LIMIT ?', [$me, $limit]);
    } else {
        $where = $view === 'friends' ? "status='accepted'" : ($view === 'sent' ? "status='pending' AND requester_id=?" : "status='pending' AND requester_id<>?");
        $at = $view === 'friends' ? 'accepted' : 'created';
        $sql = "SELECT u_high AS other, $at AS at FROM zs_web_friends WHERE u_low=? AND $where UNION ALL SELECT u_low AS other, $at AS at FROM zs_web_friends WHERE u_high=? AND $where";
        // the arguments: u_low, (requester), u_high, (requester)
        $args = $view === 'friends' ? [$me, $me] : [$me, $me, $me, $me];
        $rows = rows("SELECT other, at FROM ($sql) x ORDER BY at DESC LIMIT ?", array_merge($args, [$limit]));
    }
    return array_map(static fn(array $r): array => ['other'=>(int) $r['other'], 'at'=>(int) $r['at']], $rows);
}

// The numbers of the four lists
function people_counts(int $me): array
{
    $out = ['friends'=>0, 'incoming'=>0, 'sent'=>0, 'blocked'=>0];
    if ($me <= 0 || !talk_ready()) return $out;
    foreach (rows("SELECT status, requester_id=? AS mine, COUNT(*) AS n FROM zs_web_friends WHERE u_low=? GROUP BY status, mine
        UNION ALL SELECT status, requester_id=? AS mine, COUNT(*) AS n FROM zs_web_friends WHERE u_high=? GROUP BY status, mine", [$me, $me, $me, $me]) as $r) {
        $key = $r['status'] === 'accepted' ? 'friends' : ((int) $r['mine'] ? 'sent' : 'incoming');
        $out[$key] += (int) $r['n'];
    }
    $out['blocked'] = (int) val('SELECT COUNT(*) FROM zs_web_blocks WHERE member_id=?', [$me]);
    return $out;
}

// Removes the unread "X invites you" of $from to $to (the request was accepted, or a block came)
function people_forget_request(array $to, int $from): void
{
    if (!notifications_ready() || ($to['owner_hex'] ?? '') === '') return;
    q("DELETE FROM zs_web_notifications WHERE owner=UNHEX(?) AND seen=0 AND kind='fr_request' AND detail=?", [(string) $to['owner_hex'], (string) $from]);
}

// The request was declined or taken back: its notification counts as read and stays, as the trace of when $from asked
// last (PEOPLE_ASK_QUIET)
function people_settle_request(array $to, int $from): void
{
    if (!notifications_ready() || ($to['owner_hex'] ?? '') === '') return;
    q("UPDATE zs_web_notifications SET seen=? WHERE owner=UNHEX(?) AND seen=0 AND kind='fr_request' AND detail=?", [time(), (string) $to['owner_hex'], (string) $from]);
}

// The operations of the friends tab and of a player's profile. Each one inside one transaction: the signed-in member
// locked first, then the pair's row, so two requests in opposite directions at the same moment end as a friendship
// (the second one finds the first and answers it; a deadlock between them is tried again by community_atomic).
// op: ask (asks, or accepts the other's request), accept, decline, cancel, remove, block, unblock.
function people_op(array $viewer, string $op, array $other): array
{
    if (!talk_ready()) throw new CommunityRefusal(503, t('community_off'));
    if (!in_array($op, ['block', 'unblock'], true) && !people_friends_on()) throw new CommunityRefusal(403, t('fr_off'));
    return community_atomic(static function () use ($viewer, $op, $other): array {
        $me = social_lock_me($viewer);
        $myId = (int) $me['id'];
        $otherId = (int) $other['id'];
        if ($otherId === $myId) throw new CommunityRefusal(422, t('fr_self'));
        $o = row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE id=? FOR UPDATE', [$otherId]);
        if ($o === null) throw new CommunityRefusal(404, t('soc_no_member'));
        $o['owner_hex'] = strtolower((string) $o['owner_hex']);
        social_net_window('people', 3600, 240);
        social_event($me, 'people');
        [$lo, $hi] = people_pair($myId, $otherId);
        $pair = row('SELECT requester_id, status FROM zs_web_friends WHERE u_low=? AND u_high=? FOR UPDATE', [$lo, $hi]);
        $name = people_card($otherId)['name'];
        $state = $pair === null ? 'none' : ($pair['status'] === 'accepted' ? 'friends' : ((int) $pair['requester_id'] === $myId ? 'sent' : 'received'));
        $out = ['member'=>$otherId];
        switch ($op) {
            case 'ask':
                if ($state === 'friends') return $out + ['state'=>'friends', 'message'=>t('fr_already', $name)];
                if ($state === 'sent') return $out + ['state'=>'sent', 'message'=>t('fr_already_sent', $name)];
                if ($state === 'received') return $out + people_accept($me, $o, $lo, $hi, $name);
                [$iBlock, $theyBlock] = people_blocks_between($myId, $otherId);
                if ($iBlock) throw new CommunityRefusal(403, t('fr_you_block'));
                if ($theyBlock || people_fr_who($o) === 'nobody') throw new CommunityRefusal(403, t('fr_not_taking'));
                $max = (int) community_set('fr_max');
                if (people_counts($myId)['friends'] >= $max) throw new CommunityRefusal(403, t('fr_max', $max));
                if (people_counts($otherId)['friends'] >= $max) throw new CommunityRefusal(403, t('fr_max_other', $max));
                social_window($me, 'friend', 86400, (int) community_set('fr_day'));
                q("INSERT INTO zs_web_friends (u_low, u_high, requester_id, status, created) VALUES (?, ?, ?, 'pending', ?)
                    ON DUPLICATE KEY UPDATE accepted=IF(status='pending' AND requester_id<>VALUES(requester_id), VALUES(created), accepted),
                    status=IF(status='pending' AND requester_id<>VALUES(requester_id), 'accepted', status)", [$lo, $hi, $myId, time()]);
                social_event($me, 'friend');
                // one unread request at a time from the same member, and none for a while after the last one
                if (notifications_ready() && !val("SELECT 1 FROM zs_web_notifications WHERE owner=UNHEX(?) AND (seen=0 OR created>?) AND kind='fr_request' AND detail=? LIMIT 1",
                    [$o['owner_hex'], time() - PEOPLE_ASK_QUIET, (string) $myId])) {
                    notify([$o['owner_hex']], 'fr_request', 0, '', (string) $myId);
                }
                return $out + ['state'=>'sent', 'message'=>t('fr_sent', $name)];
            case 'accept':
                if ($state !== 'received') return $out + ['state'=>$state, 'message'=>t('fr_nothing')];
                return $out + people_accept($me, $o, $lo, $hi, $name);
            case 'decline':
                if ($state === 'received') q("DELETE FROM zs_web_friends WHERE u_low=? AND u_high=? AND status='pending' AND requester_id=?", [$lo, $hi, $otherId]);
                people_settle_request($me, $otherId);
                return $out + ['state'=>'none', 'message'=>t('fr_declined', $name)];
            case 'cancel':
                if ($state === 'sent') q("DELETE FROM zs_web_friends WHERE u_low=? AND u_high=? AND status='pending' AND requester_id=?", [$lo, $hi, $myId]);
                people_settle_request($o, $myId);
                return $out + ['state'=>'none', 'message'=>t('fr_cancelled', $name)];
            case 'remove':
                if ($state === 'friends') q("DELETE FROM zs_web_friends WHERE u_low=? AND u_high=? AND status='accepted'", [$lo, $hi]);
                return $out + ['state'=>'none', 'message'=>t('fr_removed', $name)];
            case 'block':
                q('INSERT IGNORE INTO zs_web_blocks (member_id, blocked_id, created) VALUES (?, ?, ?)', [$myId, $otherId, time()]);
                // a block ends the friendship and the requests of both, and their unread invitations
                q('DELETE FROM zs_web_friends WHERE u_low=? AND u_high=?', [$lo, $hi]);
                people_forget_request($me, $otherId);
                people_forget_request($o, $myId);
                return $out + ['state'=>'none', 'blocked'=>true, 'message'=>t('blk_done', $name)];
            case 'unblock':
                q('DELETE FROM zs_web_blocks WHERE member_id=? AND blocked_id=?', [$myId, $otherId]);
                return $out + ['state'=>$state, 'blocked'=>false, 'message'=>t('blk_undone', $name)];
        }
        throw new CommunityRefusal(400, t('failed'));
    });
}

// Accepting the other's request (or a request that crossed it): both are friends; the asking one hears of it. Either
// side at the limit stops it (the asking one may have sent many invitations while it had room).
function people_accept(array $me, array $other, int $lo, int $hi, string $name): array
{
    $max = (int) community_set('fr_max');
    if (people_counts((int) $me['id'])['friends'] >= $max) throw new CommunityRefusal(403, t('fr_max', $max));
    if (people_counts((int) $other['id'])['friends'] >= $max) throw new CommunityRefusal(403, t('fr_max_other', $max));
    q("UPDATE zs_web_friends SET status='accepted', accepted=? WHERE u_low=? AND u_high=? AND status='pending'", [time(), $lo, $hi]);
    people_forget_request($me, (int) $other['id']);
    notify([(string) $other['owner_hex']], 'fr_accepted', 0, '', (string) $me['id']);
    return ['state'=>'friends', 'message'=>t('fr_accepted_now', $name)];
}

// ---------------- the buttons of a player ----------------

// A button of what a member can do with another one: its form for p=talk. $fields: who it is about, as hidden fields;
// $back: the page to come back to without JavaScript
function people_op_form(string $op, string $icon, string $words, string $fields, string $back, string $class, string $confirm, string $attrs = ''): string
{
    return '<form method="post" class="soc-op" action="' . h(url(['p'=>'talk'])) . '"' . $attrs . ($confirm !== '' ? ' data-soc-confirm="' . h($confirm) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="op" value="' . $op . '">' . $fields
        . '<input type="hidden" name="back" value="' . h($back) . '"><button type="submit" class="' . $class . '">' . site_icon($icon) . '<span>' . h($words) . '</span></button></form>';
}

// What the signed-in member can do with a player: invite it to friends (or the state of the invitation, accept,
// remove), write to it (while it may, or while their conversation is there) and block it. $pick: 'profile' (all of
// them, beside the name on a player's page) or 'find' (the friendship and the message, a result of the search of the
// friends tab). $other: the member, or 0 for a profile without a member row yet ($profile 'sid:pid'; the first form
// makes the row). The forms go to p=talk; with pick its answer has the buttons drawn again (assets/social.js).
function people_buttons(int $other, string $pick = 'profile', string $profile = '', ?string $back = null): string
{
    if (!talk_ready() || community_viewer() === null) return '';
    $me = people_me() ?? ['id'=>0, 'pm_until'=>0, 'pm_reason'=>''];
    $mid = (int) $me['id'];
    if ($other > 0 && $other === $mid) return '';
    if ($other <= 0 && !preg_match('/^([1-9][0-9]{0,8}):([1-9][0-9]{0,9})$/D', $profile, $pm)) return '';
    $pick = $pick === 'find' ? 'find' : 'profile';
    $state = $mid > 0 && $other > 0 ? people_friend_state($mid, $other) : 'none';
    [$iBlock] = $mid > 0 && $other > 0 ? people_blocks_between($mid, $other) : [false, false];
    $name = $other > 0 ? people_card($other)['name'] : (string) (val('SELECT name FROM zs_players WHERE server_id=? AND profile_id=?', [(int) $pm[1], (int) $pm[2]]) ?? '');
    $back ??= community_here();
    if (!preg_match('/^[A-Za-z0-9_.~%+=&;\-]{0,600}(?:#[a-z0-9\-]{1,30})?$/D', $back)) $back = '';
    $fields = ($other > 0 ? '<input type="hidden" name="member" value="' . $other . '">' : '<input type="hidden" name="profile" value="' . h($profile) . '">')
        . '<input type="hidden" name="pick" value="' . $pick . '">';
    $form = static fn(string $op, string $icon, string $words, string $class = 'btn small', string $confirm = ''): string
        => people_op_form($op, $icon, $words, $fields, $back, $class, $confirm);
    $out = '';
    if (people_friends_on() && !$iBlock) {
        $out .= match ($state) {
            'friends' => '<span class="soc-state ok">' . site_icon('following') . '<span>' . h(t('fr_is_friend')) . '</span></span>'
                . $form('fr_remove', 'friend_remove', t('fr_remove'), 'btn small', t('fr_remove_q', $name)),
            'sent' => '<span class="soc-state">' . site_icon('pending') . '<span>' . h(t('fr_is_sent')) . '</span></span>' . $form('fr_cancel', 'reject', t('fr_cancel')),
            'received' => $form('fr_accept', 'check', t('fr_accept'), 'btn small primary') . $form('fr_decline', 'reject', t('fr_decline')),
            default => $form('fr_ask', 'friend_add', t('fr_ask')),
        };
    }
    if (messages_on() && !$iBlock) {
        $member = $other > 0 ? community_member_by_id($other) : ['id'=>0, 'pm_who'=>null, 'fr_who'=>null];
        $thread = $other > 0 && $mid > 0 ? pm_thread_with($mid, $other) : null;
        if ($member !== null && ($thread !== null || pm_can_write($me, $member) === null)) {
            $out .= '<a class="btn small" href="' . h(url(['p'=>'messages'] + ($other > 0 ? ['with'=>$other] : ['profile'=>$profile]))) . '">' . site_icon('messages')
                . '<span>' . h(t('pm_write')) . '</span></a>';
        }
    }
    if ($pick === 'profile') {
        $out .= $iBlock ? $form('blk_unblock', 'unlock', t('blk_unblock')) : $form('blk_block', 'block', t('blk_block'), 'btn small', t('blk_q', $name));
    }
    return $out === '' ? '' : '<div class="soc-buttons" data-soc-buttons>' . $out . '</div>';
}

// The buttons beside the name on a player's page (pages/player.php): none for a guest, for the member's own profile
// and for a profile nobody can sign in with
function people_profile_buttons(int $sid, int $pid): string
{
    if (!talk_ready() || all_servers_view() || community_viewer() === null) return '';
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null || strcasecmp($owner, (string) community_viewer()['owner']) === 0) return '';
    $m = community_member_by_owner($owner);
    return people_buttons($m !== null ? (int) $m['id'] : 0, 'profile', $m !== null ? '' : $sid . ':' . $pid);
}

// ---------------- limits ----------------

// How long ago, in a few words ("5 min ago"); the date after a month
function soc_ago(int $t): string
{
    $d = max(0, time() - $t);
    if ($d < 60) return t('soc_now');
    if ($d < 3600) return t('soc_ago_min', intdiv($d, 60));
    if ($d < 86400) return t('soc_ago_h', intdiv($d, 3600));
    if ($d < 2 * 86400) return t('soc_ago_day');
    if ($d < 30 * 86400) return t('soc_ago_days', intdiv($d, 86400));
    return community_date($t, false);
}

// Does this visitor get assets/social.js: a member, or an admin (the library of the sounds needs no account)
function social_signed(): bool
{
    return community_viewer() !== null || is_admin();
}

// Who is signed in, as the scripts compare it with the page they are on: a short mark of the account, 'admin' for an
// admin without one, '' for nobody
function social_me_key(): string
{
    $viewer = community_viewer();
    return $viewer !== null ? substr(hash('sha256', 'me|' . $viewer['owner']), 0, 16) : (is_admin() ? 'admin' : '');
}

// The answer to a script whose form holds another token than the session: [status, fields]. Nobody is signed in any more
// (the session ended), or somebody is: then the token of now goes with who that is, and the script sends the form once
// more when it is the same person (assets/social.js send).
function social_token_refusal(): array
{
    $me = social_me_key();
    return $me === '' ? [401, ['error'=>t('soc_expired')]] : [403, ['error'=>t('form_expired'), 'csrf'=>csrf_token(), 'me'=>$me]];
}

// What the scripts need of the texts of players: the words, the addresses they ask and the period of the pulse
// (lib/layout.php prints it in a <script type="application/json">). A guest only reads: the few words of app.js (ZsTalk).
function social_script_data(): array
{
    $keys = ['failed', 'rt_spoiler_show', 'cmt_link_copied', 'cmt_fold', 'cmt_unfold', 'soc_leave_title', 'soc_leave_text', 'soc_leave_go'];
    if (!social_signed()) return ['lang'=>lang(), 'talk'=>url(['p'=>'talk']), 'w'=>array_combine($keys, array_map(t(...), $keys))];
    array_push($keys, 'confirm_cancel', 'rt_text', 'rt_name', 'rt_too_long', 'rt_too_many_lines', 'rt_t_link', 'rt_t_emoji', 'rt_link_ask',
        'rt_link_addr', 'rt_link_ok', 'rt_link_bad', 'rt_loading', 'rt_preview_empty', 'rt_emoji_search', 'rt_emoji_none',
        'rt_emoji_recent_none', 'rt_emoji_results', 'rt_emoji_tone', 'rt_emoji_close', 'rt_emoji_hold', 'rt_emoji_variants', 'rt_hints',
        'cmt_reply_ph', 'cmt_send_reply', 'cmt_save', 'cmt_edit_reason', 'nt_unread', 'mod_open_count', 'panel_open_count',
        'pm_unread', 'pm_seen', 'pm_new_below', 'pm_undo', 'pm_undo_n', 'soc_out', 'soc_other', 'snd_testing', 'snd_test_played', 'snd_test_blocked', 'snd_test_none',
        'snd_test_unsupported', 'snd_test_missing',
        'crep_title_comment', 'crep_title_message', 'crep_why', 'crep_text', 'crep_text_ph', 'crep_seen_comment', 'crep_seen_message', 'crep_send', 'crep_pick',
        'crep_say_why', 'cmt_drop_q', 'ml_discard', 'ml_keep_editing');
    foreach (CREP_CATEGORIES as $c) array_push($keys, 'crep_cat_' . $c, 'crep_cat_' . $c . '_help');
    foreach (['recent', 'smileys', 'people', 'animals', 'food', 'travel', 'activities', 'objects', 'symbols', 'flags'] as $g) $keys[] = 'rt_emoji_g_' . $g;
    for ($i = 0; $i <= 5; $i++) $keys[] = 'rt_tone_' . $i;
    $words = [];
    foreach ($keys as $k) $words[$k] = t($k);
    $signed = community_viewer() !== null;
    // sounds, the member's sounds resolved (lib/sounds.php; null: none)
    return ['lang'=>lang(), 'talk'=>url(['p'=>'talk']), 'signed'=>$signed, 'me'=>social_me_key(), 'live'=>$signed ? (int) community_set('live_seconds') : 0,
        'emoji'=>['en'=>asset('emoji/emoji-en.json'), 'pl'=>asset('emoji/emoji-pl.json')], 'w'=>$words,
        'sounds'=>$signed ? sound_client_config() : null];
}

// <time> with the full date in its hint
function soc_time(int $t, string $class = ''): string
{
    return '<time' . ($class !== '' ? ' class="' . $class . '"' : '') . ' datetime="' . gmdate('Y-m-d\TH:i:s\Z', $t) . '" title="' . h(community_date($t)) . '">'
        . h(soc_ago($t)) . '</time>';
}

// A sliding window of the member's actions of one or more kinds (the counters of zs_web_member_events)
function social_window(array $m, string|array $action, int $span, int $max, string $words = 'soc_slow'): void
{
    if ($max <= 0) return;
    $actions = array_values((array) $action);
    $r = row('SELECT COUNT(*) AS n, MIN(at_time) AS first FROM zs_web_member_events WHERE owner=UNHEX(?) AND action IN ('
        . implode(',', array_fill(0, count($actions), '?')) . ') AND at_time>?', array_merge([(string) $m['owner_hex']], $actions, [time() - $span]));
    if ((int) $r['n'] >= $max) {
        $wait = max(1, (int) $r['first'] + $span - time() + 1);
        throw new CommunityRefusal(429, t($words, community_wait($wait)), $wait);
    }
}

// The same for the visitor's network
function social_net_window(string $action, int $span, int $max): void
{
    $r = row('SELECT COUNT(*) AS n, MIN(at_time) AS first FROM zs_web_member_events WHERE network=UNHEX(?) AND action=? AND at_time>?',
        [community_network(), $action, time() - $span]);
    if ((int) $r['n'] >= $max) {
        $wait = max(1, (int) $r['first'] + $span - time() + 1);
        throw new CommunityRefusal(429, t('community_slow_network', community_wait($wait)), $wait);
    }
}

function social_event(array $m, string $action): void
{
    community_event((string) $m['owner_hex'], community_network(), $action);
}

// The pauses of an action, against spam: $free actions in a row, then a pause of each step in
// turn, the ladder starting over after $reset quiet seconds; twice as long for a new account; moderators and admins
// never wait.
function social_ladder(array $m, string $action, int $free, array $steps, int $reset): void
{
    if (($m['role'] ?? '') === 'moderator' || is_admin()) return;
    $now = time();
    $times = array_map('intval', array_column(rows('SELECT at_time FROM zs_web_member_events WHERE owner=UNHEX(?) AND action=? AND at_time>?
        ORDER BY at_time DESC LIMIT 40', [(string) $m['owner_hex'], $action, $now - 86400]), 'at_time'));
    $run = 0;
    $prev = $now;
    foreach ($times as $at) {
        if ($prev - $at > $reset) break;
        $run++;
        $prev = $at;
    }
    if ($run < $free || !$times) return;
    $step = $steps[min($run - $free, count($steps) - 1)] * (people_is_new($m) ? 2 : 1);
    $wait = $times[0] + $step - $now;
    if ($wait > 0) throw new CommunityRefusal(429, t('soc_wait', community_wait($wait)), $wait);
}

// The quick requests of a page (preview, typing, polling, search, names): per network in APCu; without APCu per
// session (only signed-in members get these answers)
function social_quick_ok(string $what, int $limit, int $seconds): bool
{
    if (function_exists('apcu_enabled') && apcu_enabled()) return client_rate_ok('soc.' . $what, $limit, $seconds);
    if (session_status() !== PHP_SESSION_ACTIVE) return true;
    $slot = intdiv(time(), $seconds);
    $k = 'soc_rate_' . $what;
    $cur = $_SESSION[$k] ?? null;
    if (!is_array($cur) || ($cur[0] ?? -1) !== $slot) $cur = [$slot, 0];
    $cur[1]++;
    $_SESSION[$k] = $cur;
    return $cur[1] <= $limit;
}

// ---------------- search ----------------

// Players to invite or to write to: members whose shown name has $q, then profiles of this server with an account
// that have no member row yet (at most 20 looked at, their owners read once). [['member'=>id] or ['profile'=>'sid:pid',
// 'name', 'sid', 'pid'], ...], at most $limit, never the member $exclude.
function people_search(string $q, int $limit = 8, int $exclude = 0): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2 || !talk_ready()) return [];
    $like = like($q);
    $start = addcslashes($q, '%_\\') . '%';
    $ids = array_map('intval', array_column(rows('SELECT m.id FROM zs_web_members m
        LEFT JOIN zs_players p ON p.server_id=IF(m.social_pid>0, m.social_sid, m.home_sid) AND p.profile_id=IF(m.social_pid>0, m.social_pid, m.home_pid)
        WHERE (p.name LIKE ? OR m.display LIKE ?) AND m.id<>? AND (m.joined>0 OR m.home_pid>0)
        ORDER BY (COALESCE(p.name, m.display) LIKE ?) DESC, m.last_seen DESC LIMIT ?', [$like, $like, $exclude, $start, $limit]), 'id'));
    $out = [];
    foreach ($ids as $id) $out[] = ['member'=>$id];
    if (count($out) >= $limit || all_servers_view()) return $out;
    $sid = server_id();
    $known = [];
    foreach (people_cards($ids) as $c) $known[$c['sid'] . ':' . $c['pid']] = true;
    $profiles = rows('SELECT profile_id, name FROM zs_players WHERE server_id=? AND name LIKE ? ORDER BY (name LIKE ?) DESC, points DESC LIMIT 20',
        [$sid, $like, $start]);
    $owners = [];
    foreach ($profiles as $p) {
        $key = $sid . ':' . (int) $p['profile_id'];
        if (isset($known[$key])) continue;
        $owner = community_profile_owner($sid, (int) $p['profile_id']);
        if ($owner === null || isset($owners[$owner])) continue;
        $owners[$owner] = ['profile'=>$key, 'name'=>(string) $p['name'], 'sid'=>$sid, 'pid'=>(int) $p['profile_id']];
    }
    if (!$owners) return $out;
    // the owners that have a member row already are that member
    $rows = rows('SELECT id, LOWER(HEX(owner)) AS o FROM zs_web_members WHERE owner IN (' . implode(',', array_fill(0, count($owners), 'UNHEX(?)')) . ')', array_keys($owners));
    $members = array_column($rows, 'id', 'o');
    foreach ($owners as $owner => $p) {
        if (count($out) >= $limit) break;
        $id = (int) ($members[strtolower($owner)] ?? 0);
        if ($id === $exclude && $id > 0) continue;
        if ($id > 0) {
            if (!in_array($id, $ids, true)) $out[] = ['member'=>$id];
        } else {
            $out[] = $p;
        }
    }
    return $out;
}

// The search's results with names: [[key, name, sid, member id or 0, profile 'sid:pid' or ''], ...]
function people_search_cards(array $found): array
{
    $cards = people_cards(array_column(array_filter($found, static fn(array $f): bool => isset($f['member'])), 'member'));
    $out = [];
    foreach ($found as $f) {
        if (isset($f['member'])) {
            $c = $cards[(int) $f['member']];
            $out[] = ['card'=>$c, 'member'=>$c['id'], 'profile'=>''];
        } else {
            $c = ['id'=>(int) $f['pid'], 'name'=>(string) $f['name'], 'sid'=>(int) $f['sid'], 'pid'=>(int) $f['pid'], 'owner_hex'=>'', 'role'=>'member', 'joined'=>0];
            $out[] = ['card'=>$c, 'member'=>0, 'profile'=>(string) $f['profile']];
        }
    }
    return $out;
}

// ---------------- notifications ----------------

// The words of the notifications about friends, comments, reports, warnings and mutes (lib/notify.php notify_view asks
// here first): [icon, text, link] or null
function social_notify_view(array $n): ?array
{
    $kind = (string) $n['kind'];
    $detail = trim((string) $n['detail']);
    if ($kind === 'fr_request' || $kind === 'fr_accepted') {
        $c = people_card((int) $detail);
        return $kind === 'fr_request'
            ? ['follow', t('nt_fr_request', $c['name']), url(['p'=>'account', 'tab'=>'friends', 'view'=>'incoming'])]
            : ['following', t('nt_fr_accepted', $c['name']), people_profile_url($c)];
    }
    if (in_array($kind, ['block_comment', 'block_pm'], true)) {
        [$until, $why] = array_pad(explode('|', $detail, 2), 2, '');
        // the account's standing lists it while it lasts
        return ['ban', t('nt_' . $kind, (int) $until >= COMMUNITY_FOREVER ? t('nt_forever') : community_date((int) $until))
            . ($why !== '' ? ' ' . t('blocked_reason', $why) : ''), (int) $until > time() ? url(['p'=>'account', 'tab'=>'standing']) : ''];
    }
    if ($kind === 'unblock_comment' || $kind === 'unblock_pm') return ['unlock', t('nt_' . $kind), ''];
    if (str_starts_with($kind, 'cmt_')) return comments_notify_view($n);
    if (str_starts_with($kind, 'crep_') || $kind === 'warn' || $kind === 'pm_removed') return reports_notify_view($n);
    return null;
}

// The members and the comments a page of notifications names, read at once (people_cards and comments_quotes keep them)
function social_notify_prefetch(array $items): void
{
    if (!talk_ready()) return;
    $members = $comments = [];
    foreach ($items as $n) {
        $kind = (string) $n['kind'];
        $detail = trim((string) $n['detail']);
        if ($kind === 'fr_request' || $kind === 'fr_accepted') $members[] = (int) $detail;
        elseif (str_starts_with($kind, 'cmt_')) {
            [$cid, $rest] = array_pad(explode('|', $detail, 2), 2, '');
            $comments[] = (int) $cid;
            if (ctype_digit($rest)) $members[] = (int) $rest;
        }
    }
    if ($members) people_cards($members);
    if ($comments) comments_quotes($comments);
}
