<?php
declare(strict_types=1);

// Accounts of the game linked to an account of the website.
// An account signed in with Steam sees the profiles that play with its Steam (zs_players.site_steam). A profile played
// without Steam belongs to an account of the game (of the computer, with its password from the game, /register), apart
// from it. Its owner moves that account into the Steam account with the name of one of its profiles and the password
// (profile_move), checked as a sign-in with them is (player_password_check: limited_login, PBKDF2, zs_web_check_player),
// and with the button of the e-mail that goes to the confirmed address of that account (profile_move_confirm); then
// the game merges the two. The move links the old sign-in to the Steam account, so it signs in there. Links a player made
// without a move (earlier versions let them) stay until their owner unlinks them.
// A link maps the identity of the account (profile_identity: the key of a shared account, or game:server:profile:stamp of
// a single profile) to the member, so every profile of it is the member's own: on the account, for following, ratings,
// privacy and who sent a map (community_profile_owner, follow_owners), and it signs in with the member's account only. A
// new registration of a single profile changes its identity and ends the link. The table keeps keyed hashes only
// (community_owner), as the other tables of the community do.

function profile_links_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = community_ready() && has_table('zs_web_profile_links') && has_table('zs_players');
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

// forgets what this request read of the links (after a change)
function profile_links_forget(): void
{
    $GLOBALS['ZS_LINK_TARGETS'] = $GLOBALS['ZS_PROFILE_OWNERS'] = [];
}

// the member (hex) the identity of an account of the game (its owner, hex) is linked to; null when it is not
function profile_link_target(string $hex): ?string
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $hex) || !profile_links_ready()) return null;
    $memo = &$GLOBALS['ZS_LINK_TARGETS'];
    if (!is_array($memo)) $memo = [];
    if (!array_key_exists($hex, $memo)) {
        $owner = val('SELECT LOWER(HEX(owner)) FROM zs_web_profile_links WHERE linked=UNHEX(?)', [$hex]);
        $memo[$hex] = is_string($owner) && $owner !== '' ? $owner : null;
    }
    return $memo[$hex];
}

// the members many identities of the game are linked to at once: [owner hex => member hex]
function profile_link_targets(array $hexes): array
{
    $hexes = array_values(array_unique(array_filter($hexes, static fn($h): bool => is_string($h) && preg_match('/^[a-f0-9]{64}$/D', $h) === 1)));
    if (!$hexes || !profile_links_ready()) return [];
    $out = [];
    foreach (array_chunk($hexes, 500) as $chunk) {
        foreach (rows('SELECT LOWER(HEX(linked)) AS linked, LOWER(HEX(owner)) AS owner FROM zs_web_profile_links WHERE linked IN ('
            . implode(',', array_fill(0, count($chunk), 'UNHEX(?)')) . ')', $chunk) as $r) $out[(string) $r['linked']] = (string) $r['owner'];
    }
    return $out;
}

// The profiles of a link while it holds, null when it no longer does: every profile of its shared account (as a sign-in
// with the password lists them, player_current), or its single profile; the servers of the website only.
function profile_link_profiles(array $link): ?array
{
    $aid = (int) $link['account_id'];
    if ($aid > 0) {
        if (!has_table('zs_web_login_directory')) return null;
        $rows = rows("SELECT d.server_id, d.profile_id, d.vote_key, p.name FROM zs_web_login_directory d
            JOIN zs_players p ON p.server_id=d.server_id AND p.profile_id=d.profile_id
            WHERE d.account_id=? AND (p.site_steam IS NULL OR p.site_steam IN ('','0','S0')) ORDER BY d.server_id, d.profile_id LIMIT 100", [$aid]);
        if (!$rows || (string) $rows[0]['vote_key'] === '' || !hash_equals((string) $link['linked'], community_owner((string) $rows[0]['vote_key']))) return null;
    } else {
        $identity = profile_identity((int) $link['server_id'], (int) $link['profile_id']);
        if ($identity === null || !hash_equals((string) $link['linked'], community_owner($identity))) return null;
        $rows = rows('SELECT server_id, profile_id, name FROM zs_players WHERE server_id=? AND profile_id=?', [(int) $link['server_id'], (int) $link['profile_id']]);
    }
    $servers = registered_servers();
    $out = [];
    foreach ($rows as $r) {
        if (isset($servers[(int) $r['server_id']])) $out[] = ['server_id' => (int) $r['server_id'], 'profile_id' => (int) $r['profile_id'], 'name' => (string) $r['name']];
    }
    return $out;
}

// The links of a member that hold, oldest first: [['linked' => hex, 'profiles' => [...]], ...]
function profile_links_of(string $ownerHex): array
{
    if (!profile_links_ready() || !preg_match('/^[a-f0-9]{64}$/D', $ownerHex)) return [];
    $out = [];
    foreach (rows('SELECT LOWER(HEX(linked)) AS linked, server_id, profile_id, account_id FROM zs_web_profile_links WHERE owner=UNHEX(?) ORDER BY created, server_id, profile_id LIMIT 100', [$ownerHex]) as $r) {
        $profiles = profile_link_profiles($r);
        if ($profiles !== null) $out[] = ['linked' => (string) $r['linked'], 'profiles' => $profiles];
    }
    return $out;
}

// Unlinks the account of the game of a profile from the signed-in account; true when it was linked to it
function profile_link_remove(array $user, int $sid, int $pid): bool
{
    if (!profile_links_ready() || $sid <= 0 || $pid <= 0) return false;
    $identity = profile_identity($sid, $pid);
    if ($identity === null) return false;
    $ids = [community_owner($identity), community_owner((string) $user['key'])];
    $link = row('SELECT LOWER(HEX(linked)) AS linked, server_id, profile_id, account_id FROM zs_web_profile_links WHERE linked=UNHEX(?) AND owner=UNHEX(?)', $ids);
    $profiles = $link === null ? [] : (profile_link_profiles($link) ?? []);
    $done = q('DELETE FROM zs_web_profile_links WHERE linked=UNHEX(?) AND owner=UNHEX(?)', $ids)->rowCount() > 0;
    // the comments and messages of the member do not go on under a profile that is not theirs any more: the next
    // action chooses among those left (social_lock_me)
    if ($done && talk_ready()) {
        foreach ($profiles as $p) {
            q('UPDATE zs_web_members SET social_sid=0, social_pid=0 WHERE owner=UNHEX(?) AND social_sid=? AND social_pid=?',
                [$ids[1], (int) $p['server_id'], (int) $p['profile_id']]);
        }
    }
    profile_links_forget();
    // the profile now hides by its own account's choices: the shared lists made before are not served again
    require_once __DIR__ . '/profile_hide.php';
    if ($done) profile_hide_bump();
    return $done;
}

// ---------------- an account without Steam moved into the Steam account ----------------
// A player who played without Steam (an account of the computer, with a password from the game: /register) and plays
// with Steam now moves that account into the profile of their Steam account on the same server. The game merges them as
// an admin's /zs_merge does, with a backup before it: kills, climb times and runs add up in the Steam profile, of the
// points the better result counts (JoinedGain of zs_db.pas: two accounts cannot be played for one sum), and the old
// account is gone (a later game without Steam on that computer starts a new, empty one: the game never joins a computer
// to a Steam account by itself). The password of the old account opens the question, the button of the e-mail to its
// confirmed address answers it: whoever learned the password alone moves nothing. An account without a confirmed
// address, or a website without e-mails, leaves it to an admin. What the
// old account kept on the website (favourites, ratings, lists, follows, notifications) moves to the Steam account once
// the game has confirmed the merge (its job done), and then its sign-in leads to the Steam account. An admin merges any
// two accounts in Admin -> Server data.

// Steam profiles only: a profile without Steam is an account of a computer
function profile_is_steam(?array $p): bool
{
    return $p !== null && !in_array(trim((string) ($p['site_steam'] ?? '')), ['', '0', 'S0'], true);
}

// A merge for the game (zs_climb_decisions, as the operations of Admin -> Server data): $from into $into on $sid.
// $by: who asked (the admin, or "player:" and the name). $reason: "<new owner>:<old owner>:<account>" (hex, hex, the
// number of the old sign-in's shared account or 0) of a player's move, whose website data moves once the game
// merged them; "<new owner>:<old owner>" of a move asked before 7.7.0, whose data moved at once; ":<old owner>" of an
// admin's merge, whose data moves once the game merged them (profile_merge_followups). $known: a player asks from a network the
// old account has been played from for long; without it the game lets an account with a new password wait
// (TIdentityManager.MoveRefused).
function profile_merge_queue(int $sid, int $from, int $into, string $by, ?string $reason = null, bool $known = false): void
{
    q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, ?, ?, ?, ?)',
        [$sid, 'merge', $reason, mb_substr($by, 0, 64), $known ? 'known' : null, $from . '>' . $into]);
}

// whether profile $pid of server $sid is the only profile its sign-in has: a merge of it ends that sign-in, so what its
// owner kept on the website goes along
function profile_identity_sole(int $sid, int $pid): bool
{
    $identity = profile_identity($sid, $pid);
    if ($identity === null) return false;
    if (str_starts_with($identity, 'steam:')) return count(player_steam_profiles(substr($identity, 6))) <= 1;
    if (str_starts_with($identity, 'game:') || !has_table('zs_web_login_directory')) return true;
    $aid = (int) val('SELECT account_id FROM zs_web_login_directory WHERE server_id=? AND profile_id=?', [$sid, $pid]);
    return $aid <= 0 || (int) val('SELECT COUNT(*) FROM zs_web_login_directory WHERE account_id=?', [$aid]) <= 1;
}

// the moves a member asked for, newest first (their rows of zs_climb_decisions)
function profile_moves_of(string $ownerHex, int $limit = 5): array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $ownerHex)) return [];
    return rows("SELECT id, server_id, action, value, reason, map_name, admin, created_at, applied_at, result, " . server_op_ages_sql()
        . " FROM zs_climb_decisions WHERE action='merge' AND run_id=0 AND reason LIKE ? ORDER BY id DESC LIMIT " . max(1, min(20, $limit)), [$ownerHex . ':%']);
}

const MOVE_MAIL_MINUTES = 60;   // the button of the e-mail works for so long
const MOVE_MAILS = 3;           // e-mails about moves to one address within an hour

// whether this website can ask the owner of an account of the game by e-mail
function profile_move_mail_ready(): bool
{
    return mail_ready() && has_table('zs_mail_contacts') && mail_site_url() !== '' && mail_settings()['enabled'];
}

// The confirmed address of account $c (player_password_candidate), '' = none. The profiles of one player on several servers
// share the password and the address; a server hears of a new one at the next visit there, so the one changed last counts.
function profile_move_address(array $c): string
{
    $aid = (int) ($c['account_id'] ?? 0);
    $email = trim((string) ($aid > 0 && has_table('zs_web_login_directory')
        ? val('SELECT m.email FROM zs_mail_contacts m JOIN zs_web_login_directory d ON d.server_id=m.server_id AND d.profile_id=m.profile_id
            WHERE d.account_id=? ORDER BY m.updated DESC LIMIT 1', [$aid])
        : val('SELECT email FROM zs_mail_contacts WHERE server_id=? AND profile_id=?', [(int) $c['server_id'], (int) $c['profile_id']])));
    return mail_address_ok($email) ? $email : '';
}

// The signature of the button: account $c (player_password_candidate) goes into profile $into, that of identity $to
// (steam:<id>), until $expires. A new password or a new registration of the account ends it.
function profile_move_token(array $c, string $to, int $into, int $expires, bool $known): string
{
    return substr(hash_hmac('sha256', implode("\0", ['profile-move', (int) $c['server_id'], (int) $c['profile_id'], $into, $expires, $known ? 1 : 0,
        community_owner($to), (string) $c['account_stamp'], (string) $c['salt']]), rating_key()), 0, 40);
}

// The click on the button of the e-mail (pages/mail.php): 'ok' (the link is good, the page asks; $info: server, from, into, the
// names), with $go 'sent' (the game has it), 'bad' (used, too old, not ours, or the account changed since), 'reported',
// 'op_busy'. Nobody has to be signed in: the e-mail is the proof.
function profile_move_confirm(int $sid, int $from, int $into, int $expires, bool $known, string $token, bool $go, ?array &$info = null): string
{
    $info = null;
    if (!profile_links_ready() || !server_ops_ready() || !isset(registered_servers()[$sid]) || $from <= 0 || $into <= 0 || $expires < time()) return 'bad';
    $c = player_password_candidate($sid, '#' . $from);
    $to = $c !== null ? profile_identity($sid, $into) : null;
    if ($to === null || !str_starts_with($to, 'steam:') || !hash_equals(profile_move_token($c, $to, $into, $expires, $known), $token)) return 'bad';
    require_once __DIR__ . '/account_reports.php';
    if (lost_waits($sid, $from, (int) ($c['account_id'] ?? 0))) return 'reported';
    $info = ['server' => (string) registered_servers()[$sid]['name'], 'from' => $from, 'into' => $into, 'from_name' => (string) ($c['name'] ?? '#' . $from),
        'into_name' => (string) (val('SELECT name FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $into]) ?: '#' . $into)];
    // used twice: this very move is on its way already
    $open = server_op_open($sid);
    if ($open !== null) return ($open['action'] ?? '') === 'merge' && ($open['value'] ?? '') === $from . '>' . $into ? 'sent' : 'op_busy';
    if (!$go) return 'ok';
    $identity = profile_identity($sid, $from);
    // nothing of the website changes before the game merged the accounts. The game may refuse
    // (the old account is playing, its store is read-only): then the old account keeps its favourites, ratings, lists,
    // conversations and its own sign-in. The row of the game keeps both owners and the old sign-in's shared account,
    // and profile_merge_followups moves the website's data and links the old sign-in once the game answers "done".
    profile_merge_queue($sid, $from, $into, 'player:' . $info['into_name'],
        community_owner($to) . ':' . ($identity !== null ? community_owner($identity) : '') . ':' . max(0, (int) ($c['account_id'] ?? 0)), $known);
    return 'sent';
}

// Asks to move the account of the game of profile $login (a name or #number) of server $sid into the Steam profile of the
// signed-in account on that server; its owner answers with the button of an e-mail. 'ok' ($info: from, into, the names, to = the
// masked address), 'steam_only' (not signed in with Steam), 'none_here' (the Steam account has no profile there yet),
// 'is_steam' (that profile plays with Steam), 'mine', 'reported' (somebody says that account was taken from them, /stolen),
// 'op_busy' (an operation of that server waits), 'mail_off' (this website sends no e-mails), 'no_mail' (the account has no
// confirmed address), 'mail_wait' (enough e-mails went there), or the answer of the check of the password.
function profile_move(array $user, int $sid, string $login, string $pass, ?array &$info = null, ?int &$blockedUntil = null): string
{
    $info = null;
    if (!profile_links_ready() || !server_ops_ready() || !isset(registered_servers()[$sid])) return 'bad';
    $key = (string) $user['key'];
    if (!str_starts_with($key, 'steam:')) return 'steam_only';
    $into = null;
    foreach ($user['profiles'] as $p) {
        if ((int) $p['server_id'] === $sid && empty($p['linked'])) {
            $into = $p;
            break;
        }
    }
    if ($into === null) return 'none_here';
    if (!profile_move_mail_ready()) return 'mail_off';
    $candidate = null;
    $status = player_password_check($sid, trim($login), $pass, $candidate, $blockedUntil);
    if ($status !== 'ok') return $status;
    if (!is_array($candidate) || (int) $candidate['server_id'] !== $sid) return 'bad';
    $from = (int) $candidate['profile_id'];
    if ($from === (int) $into['profile_id']) return 'mine';
    if (profile_is_steam(row('SELECT site_steam FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $from]))) return 'is_steam';
    require_once __DIR__ . '/account_reports.php';
    if (lost_waits($sid, $from, (int) ($candidate['account_id'] ?? 0))) return 'reported';
    if (server_op_open($sid) !== null) return 'op_busy';
    $email = profile_move_address($candidate);
    if ($email === '') return 'no_mail';
    if (!client_rate_ok('move-mail', 5, 3600) || (int) val("SELECT COUNT(*) FROM zs_web_mail WHERE kind='move' AND server_id=? AND created>=? AND recipient IN (?, ?)",
        [$sid, time() - 3600, $email, mail_mask($email)]) >= MOVE_MAILS) return 'mail_wait';
    $info = ['from' => $from, 'into' => (int) $into['profile_id'], 'from_name' => (string) ($candidate['name'] ?? '#' . $from), 'into_name' => (string) $into['name'],
        'to' => mail_mask($email)];
    $expires = time() + MOVE_MAIL_MINUTES * 60;
    // whether the account has been played from here for long is seen now, not where the e-mail is read
    $known = lost_place_known($sid, $from);
    $link = mail_site_url() . 'index.php?' . http_build_query(['p' => 'mail', 'op' => 'move', 's' => $sid, 'f' => $from, 'i' => $info['into'], 'e' => $expires,
        'k' => $known ? 1 : 0, 't' => profile_move_token($candidate, $key, $info['into'], $expires, $known)], '', '&');
    mail_enqueue('move', $email, ['account' => $from, 'name' => $info['from_name'], 'into' => $info['into'], 'into_name' => $info['into_name'],
        'server' => (string) registered_servers()[$sid]['name'], 'minutes' => MOVE_MAIL_MINUTES, 'link' => $link], null, lang(), $sid);
    return 'ok';
}

// What a member kept on the website moves from the old owner to the new one (both hex). A row the new owner has of the
// same thing (a favourite, a follow, a vote) stays and the old one goes. The ratings move with the voter of the new
// identity ($identity, as rating_account_hash takes it; without it they stay where they are).
function member_rekey(string $old, string $new, ?string $identity = null): void
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $old) || !preg_match('/^[a-f0-9]{64}$/D', $new) || hash_equals($old, $new)) return;
    member_rekey_member($old, $new);
    // the tables with a key of the owner: the old rows the new owner has already are left out, then deleted
    // the choice of e-mails (zs_web_mail_prefs) as the choice of what the profile shows
    foreach (['zs_web_favorites', 'zs_web_member_privacy', 'zs_web_follows', 'zs_web_follow_marks', 'zs_web_tier_votes', 'zs_web_mail_prefs'] as $table) {
        if (!has_table($table)) continue;
        q("UPDATE IGNORE $table SET owner=UNHEX(?) WHERE owner=UNHEX(?)", [$new, $old]);
        q("DELETE FROM $table WHERE owner=UNHEX(?)", [$old]);
    }
    foreach (['zs_web_notifications', 'zs_web_uploads', 'zs_web_lists', 'zs_web_upload_maps', 'zs_web_profile_links', 'zs_web_mail', 'zs_web_tele_sets'] as $table) {
        if (has_table($table)) q("UPDATE $table SET owner=UNHEX(?) WHERE owner=UNHEX(?)", [$new, $old]);
    }
    // the chat of the website and what a moderator decided (tests/website/merge_tables.php has the whole list)
    member_rekey_soft('zs_web_chat_lines', 'UPDATE zs_web_chat_lines SET owner=UNHEX(?) WHERE owner=UNHEX(?)', [$new, $old]);
    member_rekey_soft('zs_web_moderation_log', 'UPDATE zs_web_moderation_log SET actor_owner=UNHEX(?) WHERE actor_owner=UNHEX(?)', [$new, $old]);
    // the website may only add and delete these
    foreach (['zs_web_request_votes' => 'request_id', 'zs_web_list_pins' => 'list_id'] as $table => $col) {
        if (!has_table($table)) continue;
        q("INSERT IGNORE INTO $table ($col, owner, created) SELECT $col, UNHEX(?), created FROM $table WHERE owner=UNHEX(?)", [$new, $old]);
        q("DELETE FROM $table WHERE owner=UNHEX(?)", [$old]);
    }
    if ($identity === null || !has_table('zs_web_member_ratings')) return;
    // a rating counts once per account: its vote (zs_web_ratings, by the voter's hash) moves to the hash of the new one
    $lists = false;
    foreach (rows('SELECT server_id, kind, target, LOWER(HEX(voter)) AS voter FROM zs_web_member_ratings WHERE owner=UNHEX(?) FOR UPDATE', [$old]) as $r) {
        $key = [(int) $r['server_id'], (string) $r['kind'], (string) $r['target']];
        $shared = rating_shared((string) $r['kind']);
        $lists = $lists || $r['kind'] === 'list';
        if (val('SELECT 1 FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?', array_merge([$new], $key))) {
            // the new account rated it too: its own rating stands
            q('DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?', array_merge([$old], $key));
        } else {
            $voter = rating_account_hash($identity, ...$key);
            q('UPDATE zs_web_member_ratings SET owner=UNHEX(?), voter=UNHEX(?) WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
                array_merge([$new, $voter, $old], $key));
            if ($shared) q('UPDATE IGNORE zs_web_ratings SET voter=UNHEX(?) WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)',
                array_merge([$voter], $key, [(string) $r['voter']]));
        }
        if ($shared) q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', array_merge($key, [(string) $r['voter']]));
    }
    if ($lists) lists_rescore();
}

// A change of a table the website may not change yet (the right comes with web-grants.sql of 7.24.0): those rows stay
// where they are and the merge goes on.
function member_rekey_soft(string $table, string $sql, array $args): void
{
    if (!has_table($table)) return;
    try {
        q($sql, $args);
    } catch (Throwable $e) {
        member_profiles_soft($e);
    }
}

// What nobody may do to themselves may come out of a merge: the follow and the rating of the own player, and the
// ratings of the own lists go, and the sums of those lists are counted again.
function member_drop_own(string $owner, int $sid, int $pid): void
{
    $ratings = has_table('zs_web_member_ratings');
    if (has_table('zs_web_follows')) q('DELETE FROM zs_web_follows WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?', [$owner, $sid, $pid]);
    if ($ratings) q("DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind='player' AND target=?", [$owner, $sid, (string) $pid]);
    if (!has_table('zs_web_lists')) return;
    $lists = array_map('intval', array_column(rows('SELECT id FROM zs_web_lists WHERE owner=UNHEX(?)', [$owner]), 'id'));
    if (!$lists) return;
    if ($ratings) {
        q("DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND kind='list' AND target IN (" . implode(',', array_fill(0, count($lists), '?')) . ')',
            array_merge([$owner], array_map('strval', $lists)));
        lists_rescore($lists);
    }
    foreach ($lists as $id) list_recount($id, false);
}

// The member of the old owner joins the new one: the row itself when the new owner has none yet, else the moderator's
// role, the limits of the moderation that last longer and the choices the new one has not made. The old row stays for
// what still points at its number, but it is nobody any more: not found, no moderator, without limits.
function member_rekey_member(string $old, string $new): void
{
    $o = row('SELECT * FROM zs_web_members WHERE owner=UNHEX(?) FOR UPDATE', [$old]);
    if ($o === null) return;
    $n = row('SELECT * FROM zs_web_members WHERE owner=UNHEX(?) FOR UPDATE', [$new]);
    if ($n === null) {
        q('UPDATE zs_web_members SET owner=UNHEX(?) WHERE owner=UNHEX(?)', [$new, $old]);
        return;
    }
    $talk = array_key_exists('pm_who', $o);
    // joined before (the same merge followed up again): the choices made since then stay
    if ($talk && (int) $o['joined'] === 0 && (int) $o['home_pid'] === 0 && (int) $o['social_pid'] === 0) {
        social_merge_members((int) $o['id'], (int) $n['id']);
        return;
    }
    $set = ['hold_until' => max((int) $n['hold_until'], (int) $o['hold_until']), 'flagged_at' => max((int) $n['flagged_at'], (int) $o['flagged_at'])];
    if ($o['role'] === 'moderator') $set['role'] = 'moderator';
    // the mutes of comments and messages as the other limits
    foreach (['rate', 'fav', 'chat', 'comment', 'pm'] as $what) {
        if (!array_key_exists($what . '_until', $o) || (int) $o[$what . '_until'] <= (int) $n[$what . '_until']) continue;
        $set[$what . '_until'] = (int) $o[$what . '_until'];
        $set[$what . '_by'] = $o[$what . '_by'];
        $set[$what . '_reason'] = (string) $o[$what . '_reason'];
    }
    foreach (['fav_visibility', 'rated_visibility'] as $c) if ($n[$c] === null && $o[$c] !== null) $set[$c] = $o[$c];
    if ((int) $n['home_pid'] === 0 && (int) $o['home_pid'] > 0) $set += ['home_sid' => (int) $o['home_sid'], 'home_pid' => (int) $o['home_pid']];
    // who may write and invite, the notifications of comments and the profile shown: the new member's choice,
    // else the old one's; the age of the account from the earlier first action
    if (array_key_exists('pm_who', $o)) {
        foreach (['pm_who', 'fr_who', 'cmt_notify'] as $c) if ($n[$c] === null && $o[$c] !== null) $set[$c] = $o[$c];
        if ((int) $n['social_pid'] === 0 && (int) $o['social_pid'] > 0) $set += ['social_sid' => (int) $o['social_sid'], 'social_pid' => (int) $o['social_pid']];
        $joined = array_filter([(int) $n['joined'], (int) $o['joined']]);
        if ($joined) $set['joined'] = min($joined);
    }
    // the sounds of the new member, else the old one's; a "no" to new messages in the
    // game stays a no
    if (array_key_exists('pm_game', $o)) {
        if ($n['sound_prefs'] === null && $o['sound_prefs'] !== null) $set['sound_prefs'] = $o['sound_prefs'];
        if ((int) $o['pm_game'] === 0) $set['pm_game'] = 0;
    }
    // the notifications by type: the new member's choice, else the old one's (with its switches of comments)
    if (array_key_exists('notify_prefs', $o) && $n['notify_prefs'] === null && $o['notify_prefs'] !== null) {
        $set['notify_prefs'] = $o['notify_prefs'];
        if (array_key_exists('cmt_notify', $o)) $set['cmt_notify'] = $o['cmt_notify'];
    }
    // "nobody follows me" and "no notes of my beaten times" stay a no; the week of the AntiFake report the old member
    // changed is kept while the new one has not changed it; who may rate the player is the new member's choice
    foreach (['follow_me', 'beaten_on'] as $c) if (array_key_exists($c, $o) && (int) $o[$c] === 0) $set[$c] = 0;
    if (array_key_exists('af_week', $o) && (int) $n['af_week'] === 1 && (int) $o['af_week'] !== 1) $set['af_week'] = (int) $o['af_week'];
    $write = static function (array $set, string $owner): void {
        q('UPDATE zs_web_members SET ' . implode(', ', array_map(static fn(string $c): string => $c . '=?', array_keys($set))) . ' WHERE owner=UNHEX(?)',
            array_merge(array_values($set), [$owner]));
    };
    $write($set, $new);
    $gone = ['home_sid' => 0, 'home_pid' => 0, 'role' => 'member', 'flagged_at' => 0];
    foreach (array_keys($o) as $c) if (str_ends_with($c, '_until') || in_array($c, ['joined', 'social_sid', 'social_pid'], true)) $gone[$c] = 0;
    $write($gone, $old);
    // comments, votes, friends, blocks, conversations and reports (lib/social_merge.php)
    if ($talk) social_merge_members((int) $o['id'], (int) $n['id']);
}

// The merges the game finished ("done: account #A was merged into #B"): the website's own rows of profile A of that
// server become B's (the follows of other members, the ratings of the player, a home profile), and after an admin's
// merge or a player's move what the owner of A kept moves to the owner of B. Each once; a merge the game
// refused or never finished changes nothing here.
// every finished merge is followed up, also one older than a month or past the first 200 of a
// look: the state (merges-done.json) keeps 'below', the number up to which every merge is settled (followed up, or it
// ended another way: refused, failed, unknown, or it waited longer than a day, after which the game never runs it), and
// 'ids', the merges above it followed up already. Following up is the same again when it repeats (a stop between the
// rows and the state, a state that cannot be written). Also called by the hourly clean-up (lib/community.php).
const PROFILE_MERGE_SETTLED = 86400;

function profile_merge_followups(): void
{
    static $done = false;
    if ($done || !server_ops_ready() || !community_ready()) return;
    $done = true;
    profile_merge_followups_run();
}

// one look at the merges of the game (once a request: profile_merge_followups)
function profile_merge_followups_run(): void
{
    try {
        $state = read_json_file(site_state_path('merges-done.json'), [], 4);
        $below = max(0, (int) ($state['below'] ?? 0));
        $seen = array_flip(array_map('intval', (array) ($state['ids'] ?? [])));
        $rows = rows("SELECT id, server_id, reason, result, applied_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sent FROM zs_climb_decisions
            WHERE action='merge' AND run_id=0 AND id>? ORDER BY id LIMIT 200", [$below]);
        $fresh = false;
        $settled = true;
        $to = $below;
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $result = (string) $r['result'];
            $kind = $r['applied_at'] === null ? '' : strtolower(trim((string) strstr($result, ':', true)));
            if (!in_array($kind, ['done', 'failed', 'refused', 'unknown'], true) && (int) $r['age_sent'] <= PROFILE_MERGE_SETTLED) $settled = false;
            if ($kind === 'done' && !isset($seen[$id])) {
                // one that fails (the database busy) is tried again next time and holds 'below'; the others go on
                try {
                    profile_merge_followup((int) $r['server_id'], $result, (string) $r['reason']);
                    $seen[$id] = true;
                    $fresh = true;
                } catch (Throwable $e) {
                    error_log('ZitroStats website: merge ' . $id . ': ' . $e->getMessage());
                    $settled = false;
                }
            }
            if ($settled) $to = $id;
        }
        if ($fresh || $to !== $below) {
            $ids = array_values(array_filter(array_keys($seen), static fn(int $i): bool => $i > $to));
            write_site_file('merges-done.json', json_encode(['below' => $to, 'ids' => array_slice($ids, -2000)], JSON_THROW_ON_ERROR));
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: merges: ' . $e->getMessage());
    }
}

// One merge the game finished ("done: account #A was merged into #B" of server $sid; $reason: profile_merge_queue)
function profile_merge_followup(int $sid, string $result, string $reason): void
{
    if (!preg_match('/^done: account #([0-9]+) was merged into #([0-9]+)/', $result, $m)) return;
    [$from, $into] = [(int) $m[1], (int) $m[2]];
    $parts = explode(':', $reason);
    [$movedTo, $oldOwner] = array_pad($parts, 2, '');
    // a player's move, whose website data waited for the game (three parts: the old sign-in's shared account last)
    $account = count($parts) >= 3 ? (int) $parts[2] : null;
    community_atomic(static function () use ($sid, $from, $into, $movedTo, $oldOwner, $account): void {
        if (has_table('zs_web_follows')) {
            // the place and the achievements a follower was told of were A's: B's are only remembered at the next look
            $followers = rows('SELECT LOWER(HEX(owner)) AS owner, state FROM zs_web_follows WHERE server_id=? AND profile_id=? FOR UPDATE', [$sid, $from]);
            $band = $followers ? follow_state_start($sid, $into)['band'] : 0;
            foreach ($followers as $f) {
                q('UPDATE zs_web_follows SET state=? WHERE owner=UNHEX(?) AND server_id=? AND profile_id=?',
                    [follow_state_text(['band' => $band, 'ach' => null] + follow_state((string) $f['state'])), (string) $f['owner'], $sid, $from]);
            }
            q('UPDATE IGNORE zs_web_follows SET profile_id=? WHERE server_id=? AND profile_id=?', [$into, $sid, $from]);
            q('DELETE FROM zs_web_follows WHERE server_id=? AND profile_id=?', [$sid, $from]);
        }
        if (has_table('zs_web_member_ratings')) {
            q("UPDATE IGNORE zs_web_member_ratings SET target=? WHERE server_id=? AND kind='player' AND target=?", [(string) $into, $sid, (string) $from]);
            q("DELETE FROM zs_web_member_ratings WHERE server_id=? AND kind='player' AND target=?", [$sid, (string) $from]);
        }
        q('UPDATE zs_web_members SET home_pid=? WHERE home_sid=? AND home_pid=?', [$into, $sid, $from]);
        // the profile a member shows in comments, messages and among friends follows the merge too
        if (talk_ready()) q('UPDATE zs_web_members SET social_pid=? WHERE social_sid=? AND social_pid=?', [$into, $sid, $from]);
        // the account whose address the e-mails go to
        if (has_table('zs_web_mail_prefs')) q('UPDATE zs_web_mail_prefs SET profile_id=? WHERE server_id=? AND profile_id=?', [$into, $sid, $from]);
        if (!preg_match('/^[a-f0-9]{64}$/D', $oldOwner)) return;
        if ($movedTo === '') {
            // an admin's merge: what the owner of A kept goes to the owner of B (or to the member B's sign-in is linked to)
            $identity = profile_identity($sid, $into);
            if ($identity === null) return;
            $own = community_owner($identity);
            $target = profile_link_target($own);
            member_rekey($oldOwner, $target ?? $own, $target === null ? $identity : null);
            return;
        }
        // a player's move: what the old account kept goes to the Steam account now, and the old
        // sign-in leads there (as a linked one does, for the profiles of its other servers). A move asked before 7.7.0
        // moved all that at once (two parts): nothing is left to move.
        if ($account === null || !preg_match('/^[a-f0-9]{64}$/D', $movedTo) || hash_equals($oldOwner, $movedTo)) return;
        $identity = profile_identity($sid, $into);
        member_rekey($oldOwner, $movedTo, $identity !== null && hash_equals(community_owner($identity), $movedTo) ? $identity : null);
        q('INSERT INTO zs_web_profile_links (linked, owner, server_id, profile_id, account_id, created) VALUES (UNHEX(?), UNHEX(?), ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE owner=VALUES(owner), server_id=VALUES(server_id), profile_id=VALUES(profile_id), account_id=VALUES(account_id)',
            [$oldOwner, $movedTo, $sid, $from, max(0, $account), time()]);
    });
    profile_links_forget();
    $owner = community_profile_owner($sid, $into);
    if ($owner !== null) community_atomic(static fn() => member_drop_own($owner, $sid, $into));
    require_once __DIR__ . '/profile_hide.php';
    profile_hide_bump();
}

// The card of the account's page: a Steam account moves an account of the game into it (the server, a profile of the
// old account and its password; the e-mail then asks its owner); the moves confirmed lately below.
function profile_move_form(array $user, bool $open, string $actionUrl, string $csrf): string
{
    if (!profile_links_ready() || !server_ops_ready()) return '';
    // a move sent within the hour keeps the card open: its state shows at once
    $moves = str_starts_with((string) $user['key'], 'steam:') ? profile_moves_of(community_owner((string) $user['key'])) : [];
    if ($moves && server_op_since($moves[0], 'created_at') < 3600) $open = true;
    $html = '<details class="card account-link-card" id="link-profile"' . ($open ? ' open' : '') . '><summary>' . site_icon('link') . '<strong>'
        . h(t('acc_move_title')) . '</strong></summary><p class="dim">' . h(t('acc_move_help')) . '</p>';
    if (!str_starts_with((string) $user['key'], 'steam:')) {
        return $html . '<p class="note info">' . site_icon('question') . '<span>' . h(t('acc_move_steam_only')) . '</span></p></details>';
    }
    $servers = registered_servers();
    $mine = [];
    foreach ($user['profiles'] as $p) if (empty($p['linked'])) $mine[(int) $p['server_id']] ??= (string) $p['name'];
    $here = all_servers_view() || !isset($servers[server_id()]) ? 0 : server_id();
    // after a refusal of this form its server and its account stay chosen
    $again = post_str('action', 16) === 'move';
    if ($again && isset($mine[(int) post_str('link_sid', 10)])) $here = (int) post_str('link_sid', 10);
    $options = '';
    foreach ($servers as $sid => $srv) {
        if (!isset($mine[(int) $sid])) continue;
        $options .= '<option value="' . (int) $sid . '"' . ((int) $sid === $here ? ' selected' : '') . '>' . h($srv['name']) . ' → ' . h($mine[(int) $sid]) . '</option>';
    }
    if ($options === '') {
        $html .= '<p class="note info">' . site_icon('question') . '<span>' . h(t('acc_move_no_profiles')) . '</span></p>';
    } elseif (!profile_move_mail_ready()) {
        $html .= '<p class="note info">' . site_icon('question') . '<span>' . h(t('acc_move_mail_off')) . '</span></p>';
    } else {
        $html .= '<form method="post" class="form account-link-form" action="' . $actionUrl . '">' . $csrf . '<input type="hidden" name="action" value="move">'
            . '<div class="account-link-fields"><label>' . h(t('acc_move_server')) . '<select name="link_sid" required>' . $options . '</select></label>'
            . '<label>' . h(t('acc_link_profile')) . '<input name="link_profile" required maxlength="64" autocomplete="off" spellcheck="false" value="' . h($again ? post_str('link_profile', 64) : '') . '"></label>'
            . '<label>' . h(t('acc_link_pass')) . '<input type="password" name="link_pass" required maxlength="128" autocomplete="off"></label></div>'
            . '<div class="account-link-go">' . captcha_widget('player', true)
            . '<button class="primary" type="submit">' . site_icon('messages') . h(t('acc_move_btn')) . '</button></div></form>';
    }
    if ($moves) {
        $html .= '<ul class="account-moves">';
        foreach ($moves as $d) {
            [$from, $into] = array_map('intval', array_pad(explode('>', (string) $d['value'], 2), 2, '0'));
            $a = admin_op_answer($d);
            $html .= '<li><span>' . h(t('acc_move_row', $servers[(int) $d['server_id']]['name'] ?? ('#' . $d['server_id']), $from, $into)) . '</span>' . admin_op_badge($a)
                . ($a['detail'] !== '' && $a['class'] === 'bad' ? '<span class="small dim">' . h($a['detail']) . '</span>' : '') . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</details>';
}
