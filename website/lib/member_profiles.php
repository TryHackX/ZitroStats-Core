<?php
declare(strict_types=1);

// 7.6.0 (the game): the member a profile of the game belongs to, for the game (zs_web_member_profiles). The library tells
// a player on the server of new messages with it (source_dll/zs_mysql.pas, ReadInbox): the owner of a profile is a keyed
// hash of its identity (community_owner) the game cannot make, so the website writes what it knows. A signed-in member's
// profiles - every profile of its identity and of the accounts of the game linked to it, as player_current lists them -
// are written when they change and at least once an hour while it uses the website; a profile that no longer belongs to
// it goes. A player somebody writes to before it came to the website gets the row of that profile at once
// (people_member_for_profile), so the game can tell it of the message. Merges move the rows (lib/social_merge.php);
// tools/community.sql starts the table with the home and the social profile of every member.

const MEMBER_PROFILES_EVERY = 3600;

// The table is there and the messages of the website are on: while they are off the game is told of none (the map is
// emptied when they are switched off, member_profiles_switch, and nothing writes it)
function member_profiles_ready(): bool
{
    static $ok = null;
    return ($ok ??= has_table('zs_web_member_profiles')) && people_messages_on();
}

// The home and the social profile of every member (a profile two members name - the row a merge left behind and the
// member it joined - goes to the one seen last); tools/community.sql does the same when it makes the table
const MEMBER_PROFILES_SEED = 'INSERT IGNORE INTO zs_web_member_profiles (server_id, profile_id, member_id, seen) SELECT sid, pid, id, 0 FROM'
    . ' (SELECT home_sid AS sid, home_pid AS pid, id, last_seen FROM zs_web_members WHERE home_sid>0 AND home_pid>0'
    . ' UNION ALL SELECT social_sid, social_pid, id, last_seen FROM zs_web_members WHERE social_sid>0 AND social_pid>0) x ORDER BY last_seen DESC, id DESC';

// Admin -> Community switched the messages of the website off or on. Off: the map is emptied, so no player hears in
// the game of messages the website does not show. On: every member's home and social profile at once, the other
// profiles of a member when it next uses the website (the memo of each member is forgotten, so that is the next pulse).
// 7.7.0 (audit WWW-06): true when it was done. A failure is said to the admin, and while the messages are off the map
// is emptied again at every save of the settings and by the hourly clean-up (member_profiles_settle) until it is.
function member_profiles_switch(bool $on): bool
{
    static $ok = null;
    if (!($ok ??= has_table('zs_web_member_profiles'))) return true;
    try {
        q($on ? MEMBER_PROFILES_SEED : 'DELETE FROM zs_web_member_profiles');
        if (function_exists('apcu_enabled') && apcu_enabled() && class_exists('APCUIterator')) apcu_delete(new APCUIterator('/^zs_mp_/'));
        return true;
    } catch (Throwable $e) {
        error_log('ZitroStats website: member profiles: ' . $e->getMessage());
        return false;
    }
}

// 7.7.0 (audit WWW-06): while the messages of the website are off the game is told of none, so a map left behind (an
// emptying that failed, the table made by tools/community.sql while they were off) is emptied. true: nothing is left.
function member_profiles_left(): bool
{
    return !community_set('pm_enabled') && has_table('zs_web_member_profiles') && (bool) val('SELECT 1 FROM zs_web_member_profiles LIMIT 1');
}

function member_profiles_settle(): bool
{
    try {
        if (!member_profiles_left()) return true;
    } catch (Throwable $e) {
        error_log('ZitroStats website: member profiles: ' . $e->getMessage());
        return false;
    }
    return member_profiles_switch(false);
}

// The profiles a signed-in viewer has now: [[server, profile], ...], one each, sorted
function member_profiles_of(array $viewer): array
{
    $out = [];
    foreach ((array) ($viewer['profiles'] ?? []) as $p) {
        $sid = (int) ($p['server_id'] ?? 0);
        $pid = (int) ($p['profile_id'] ?? 0);
        if ($sid > 0 && $pid > 0) $out[sprintf('%010d:%010d', $sid, $pid)] = [$sid, $pid];
    }
    ksort($out);
    return array_values($out);
}

// Inside the transaction of a message or of a merge: a grant, a table or a column not there yet (an upgrade not
// finished) is no error of it, the game just learns later. Anything else is: a deadlock or a lock wait rolled the
// transaction back, and community_atomic tries it again only when it sees the error.
function member_profiles_soft(Throwable $e): void
{
    $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
    if (!in_array($code, [1142, 1146, 1054], true)) throw $e;
    error_log('ZitroStats website: member profiles: ' . $e->getMessage());
}

// One profile of the game that belongs to a member, as community_profile_owner says now (someone writes to a player who
// has not come to the website yet, an admin makes a player a moderator): a row another member had is this one's.
function member_profiles_add(int $sid, int $pid, int $member): void
{
    if ($sid <= 0 || $pid <= 0 || $member <= 0 || !member_profiles_ready()) return;
    try {
        q('INSERT INTO zs_web_member_profiles (server_id, profile_id, member_id, seen) VALUES (?, ?, ?, 0)
            ON DUPLICATE KEY UPDATE member_id=VALUES(member_id)', [$sid, $pid, $member]);
    } catch (Throwable $e) {
        member_profiles_soft($e);
    }
}

// Writes the signed-in member's profiles when they changed or were written more than an hour ago. Otherwise one read of
// its rows (with APCu not even that). Never an error for the page: the game just learns later.
function member_profiles_note(?array $viewer = null): void
{
    try {
        $viewer ??= community_viewer();
        $member = is_array($viewer) ? ($viewer['member'] ?? null) : null;
        if (!is_array($member) || !member_profiles_ready()) return;
        $id = (int) $member['id'];
        $pairs = member_profiles_of($viewer);
        if ($id <= 0 || !$pairs) return;
        $print = hash('crc32b', json_encode($pairs));
        $cache = function_exists('apcu_fetch') ? 'zs_mp_' . $id : null;
        if ($cache !== null && apcu_fetch($cache) === $print) return;
        $now = time();
        $have = [];
        $oldest = PHP_INT_MAX;
        foreach (rows('SELECT server_id, profile_id, seen FROM zs_web_member_profiles WHERE member_id=?', [$id]) as $r) {
            $have[sprintf('%010d:%010d', (int) $r['server_id'], (int) $r['profile_id'])] = true;
            $oldest = min($oldest, (int) $r['seen']);
        }
        $want = [];
        foreach ($pairs as [$sid, $pid]) $want[sprintf('%010d:%010d', $sid, $pid)] = true;
        if ($have == $want && $oldest > $now - MEMBER_PROFILES_EVERY) {
            if ($cache !== null) apcu_store($cache, $print, MEMBER_PROFILES_EVERY);
            return;
        }
        // a profile another member had is this one's now (a link of accounts moved it); rows not written now go
        $values = implode(',', array_fill(0, count($pairs), '(?, ?, ?, ?)'));
        $args = [];
        foreach ($pairs as [$sid, $pid]) array_push($args, $sid, $pid, $id, $now);
        q("INSERT INTO zs_web_member_profiles (server_id, profile_id, member_id, seen) VALUES $values
            ON DUPLICATE KEY UPDATE member_id=VALUES(member_id), seen=VALUES(seen)", $args);
        // the member's rows that are not its profiles now go by their keys, not by the second they were written: a
        // write of the same second from before an unlinking must not keep the profile that left
        $keys = implode(',', array_fill(0, count($pairs), '(?, ?)'));
        $args = [$id];
        foreach ($pairs as [$sid, $pid]) array_push($args, $sid, $pid);
        q("DELETE FROM zs_web_member_profiles WHERE member_id=? AND (server_id, profile_id) NOT IN ($keys)", $args);
        if ($cache !== null) apcu_store($cache, $print, MEMBER_PROFILES_EVERY);
    } catch (Throwable $e) {
        error_log('ZitroStats website: member profiles: ' . $e->getMessage());
    }
}
