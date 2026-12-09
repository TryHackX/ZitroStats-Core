<?php
declare(strict_types=1);

// 7.5.1: accounts of the game linked to an account of the website with a password from the game (/register).
// An account signed in with Steam sees the profiles that play with its Steam (zs_players.site_steam). A profile played
// without Steam belongs to an account of the game (of the computer, with its password from the game), apart from it.
// Its owner links that account here with the name of one of its profiles and the password, checked as a sign-in with
// them is (player_password_check: limited_login, PBKDF2, zs_web_check_player). The link maps the identity of that
// account (profile_identity: the key of a shared account, or game:server:profile:stamp of a single profile) to the
// member, so every profile of it is the member's own: on the account, for following, ratings, privacy and who sent a
// map (community_profile_owner, follow_owners), and it signs in with the member's account only. A new registration of
// a single profile changes its identity and ends the link. The table keeps keyed hashes only (community_owner), as the
// other tables of the community do.

const PROFILE_LINKS_MAX = 20;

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
    $GLOBALS['ZS_LINK_TARGETS'] = [];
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

// The links of a member that hold, oldest first: [['linked' => hex, 'profiles' => [...]], ...]. The links that no longer
// hold are left out, and with $drop deleted.
function profile_links_of(string $ownerHex, bool $drop = false): array
{
    if (!profile_links_ready() || !preg_match('/^[a-f0-9]{64}$/D', $ownerHex)) return [];
    $out = [];
    foreach (rows('SELECT LOWER(HEX(linked)) AS linked, server_id, profile_id, account_id FROM zs_web_profile_links WHERE owner=UNHEX(?) ORDER BY created, server_id, profile_id LIMIT 100', [$ownerHex]) as $r) {
        $profiles = profile_link_profiles($r);
        if ($profiles !== null) {
            $out[] = ['linked' => (string) $r['linked'], 'profiles' => $profiles];
        } elseif ($drop) {
            q('DELETE FROM zs_web_profile_links WHERE linked=UNHEX(?) AND owner=UNHEX(?)', [(string) $r['linked'], $ownerHex]);
        }
    }
    return $out;
}

// Links the account of the game of the profile $login (a name or #number) of server $sid to the signed-in account $user
// (player_current) with its password: 'ok' ($linked: the profile), 'mine' (on the account already), 'limit', or the
// answer of the check of the password ('bad', 'locked', 'wait', 'busy'). The password proves the account of the game:
// one linked to another member before moves to this one, and so do the links it made while it signed in itself.
function profile_link_add(array $user, int $sid, string $login, string $pass, ?array &$linked = null): string
{
    $linked = null;
    if (!profile_links_ready() || !isset(registered_servers()[$sid])) return 'bad';
    $candidate = null;
    $status = player_password_check($sid, trim($login), $pass, $candidate);
    if ($status !== 'ok') return $status;
    if (!is_array($candidate)) return 'bad';
    $csid = (int) $candidate['server_id'];
    $cpid = (int) $candidate['profile_id'];
    $identity = profile_identity($csid, $cpid);
    if ($identity === null) return 'bad';
    $hex = community_owner($identity);
    $owner = community_owner((string) $user['key']);
    if (hash_equals($owner, $hex)) return 'mine';
    foreach ($user['profiles'] as $p) if ((int) $p['server_id'] === $csid && (int) $p['profile_id'] === $cpid) return 'mine';
    if (count(profile_links_of($owner, true)) >= PROFILE_LINKS_MAX) return 'limit';
    q('INSERT INTO zs_web_profile_links (linked, owner, server_id, profile_id, account_id, created) VALUES (UNHEX(?), UNHEX(?), ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE owner=VALUES(owner), server_id=VALUES(server_id), profile_id=VALUES(profile_id), account_id=VALUES(account_id), created=VALUES(created)',
        [$hex, $owner, $csid, $cpid, max(0, (int) ($candidate['account_id'] ?? 0)), time()]);
    q('UPDATE zs_web_profile_links SET owner=UNHEX(?) WHERE owner=UNHEX(?)', [$owner, $hex]);
    profile_links_forget();
    $linked = $candidate;
    return 'ok';
}

// Unlinks the account of the game of a profile from the signed-in account; true when it was linked to it
function profile_link_remove(array $user, int $sid, int $pid): bool
{
    if (!profile_links_ready() || $sid <= 0 || $pid <= 0) return false;
    $identity = profile_identity($sid, $pid);
    if ($identity === null) return false;
    $done = q('DELETE FROM zs_web_profile_links WHERE linked=UNHEX(?) AND owner=UNHEX(?)',
        [community_owner($identity), community_owner((string) $user['key'])])->rowCount() > 0;
    profile_links_forget();
    return $done;
}

// The card that links an account of the game on the account's page: closed, or open where the chosen server has no
// profile of the account and after a refusal. The captcha of the sign-in of players goes with it when one is asked.
function profile_link_form(bool $open, string $actionUrl, string $csrf): string
{
    if (!profile_links_ready()) return '';
    $servers = registered_servers();
    $here = all_servers_view() || !isset($servers[server_id()]) ? 0 : server_id();
    $options = '';
    foreach ($servers as $sid => $srv) $options .= '<option value="' . (int) $sid . '"' . ((int) $sid === $here ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    return '<details class="card account-link-card" id="link-profile"' . ($open ? ' open' : '') . '><summary>' . site_icon('link') . '<strong>' . h(t('acc_link_title')) . '</strong></summary>'
        . '<p class="dim">' . h(t('acc_link_help')) . '</p>'
        . '<form method="post" class="form account-link-form" action="' . $actionUrl . '">' . $csrf . '<input type="hidden" name="action" value="link">'
        . '<div class="account-link-fields"><label>' . h(t('acc_link_server')) . '<select name="link_sid" required>' . $options . '</select></label>'
        . '<label>' . h(t('acc_link_profile')) . '<input name="link_profile" required maxlength="64" autocomplete="off" spellcheck="false"></label>'
        . '<label>' . h(t('acc_link_pass')) . '<input type="password" name="link_pass" required maxlength="128" autocomplete="off"></label></div>'
        . '<div class="account-link-go">' . captcha_widget('player', true)
        . '<button class="primary" type="submit">' . site_icon('link') . h(t('acc_link_btn')) . '</button></div></form></details>';
}
