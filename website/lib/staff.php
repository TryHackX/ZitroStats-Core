<?php
// The moderators and the admins by their SteamID (Admin -> Community, zs_web_staff) and the commands of the admins, of ZitroStats and
// of AntiFake, each of the two roles may use. The game reads the SteamIDs with their commands (source_dll/zs_engine_staff.inc) and
// lets a player use them once Steam has confirmed the player; on the website they count for the chat (lib/webcmd.php). On the
// website both roles moderate (zs_web_members.role); the panel stays with its logins. A moderator without Steam, named by a
// game profile, has the commands on the website alone: a computer or a name proves nothing in the game.
declare(strict_types=1);

// The commands by what they are for: [group => [the script, their names, other names of the same ones, an admin has them after the
// installation]]. Each group is two settings, mod_cmd_<group> and adm_cmd_<group> (lib/community.php); the words of the card are
// cm_cmd_<group>. What the website never runs itself (the last group of each script) works in the game alone.
const STAFF_COMMANDS = [
    'kick' => ['zs', 'players kick', '', true],
    'ban' => ['zs', 'ban', '', true],
    'say' => ['zs', 'say pm', 'players', true],
    'map' => ['zs', 'map nextmap restart', 'players', true],
    'teams' => ['zs', 'bal mix swap move balinfo balexclude', '', true],
    'runs' => ['zs', 'climb_pending climb_run climb_approve climb_reject', '', true],
    'climb' => ['zs', 'climb_type climb_tier climb_ranked climb_mintime climb_cp climb_ghost climb_hud tele_on tele_off tele_reload', '', true],
    'find' => ['zs', 'searcha zs_statusid zs_suspects', '', true],
    'state' => ['zs', 'zs_status zs_perf zs_mirror zs_fightbudget zs_matrixpreview zs_mapvote zs_maps zs_backups', 'zs_statusi', true],
    'upkeep' => ['zs', 'zs_reload zs_save zs_backup zs_export randomizemaplist', 'zs_sync shufflemaplist', true],
    'reset' => ['zs', 'climb_delrun zs_restore zs_merge zs_setpass zs_unregister resetplayerstats resetmapstats resetserverstats resetallplayersstats resetallmapsstats'
        . ' removeolderthan zs_fixpoints', 'yes no', false],
    'af_find' => ['af', 'af_search searchall smartsearch statusa af_status listprofiles online steam', 'afsearch afstatus advancedsearch listprofilesonline listonline showid showprofileid', true],
    'af_same' => ['af', 'privacy privacyall checkp checkd', '', true],
    'af_visits' => ['af', 'visits uniquevisits locations lastvisits lastvisitors visitstats visitsof locate locateall showlocate geosearch', 'uvisits visitmetrics whofrom', true],
    'af_multi' => ['af', 'multi multiset af_pair steamstatus', 'multiaccounts setmulti afpair', true],
    'af_data' => ['af', 'storage af_forget', 'afstorage afforget', false],
];

function staff_ready(): bool
{
    return community_ready() && has_table('zs_web_staff');
}

// the settings of the groups as after the installation: a moderator has none of them
function staff_defaults(): array
{
    $out = [];
    foreach (STAFF_COMMANDS as $group => [, , , $admin]) $out += ['mod_cmd_' . $group => false, 'adm_cmd_' . $group => $admin];
    return $out;
}

// every name of the commands a role ('moderator', 'admin') has. $settings: the ones just saved, community_settings() still has those
// from before
function staff_names(string $role, ?array $settings = null): array
{
    $settings ??= community_settings();
    $out = [];
    foreach (STAFF_COMMANDS as $group => [, $names, $others]) {
        if ($settings[($role === 'admin' ? 'adm_cmd_' : 'mod_cmd_') . $group]) array_push($out, ...explode(' ', trim($names . ' ' . $others)));
    }
    return array_values(array_unique($out));
}

// The role of the visitor for these commands: 'admin' (of the panel, or by the SteamID), 'moderator', null = none
function staff_role(): ?string
{
    static $memo = [];
    if (is_admin()) return 'admin';
    if (!community_ready() || community_role() !== 'moderator') return null;
    $key = (string) (player_current()['key'] ?? '');
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = 'moderator';
        if (preg_match('/^steam:([0-9]{17})$/D', $key, $m) && staff_ready() && val('SELECT role FROM zs_web_staff WHERE steam_id64=?', [$m[1]]) === 'admin') $memo[$key] = 'admin';
    }
    return $memo[$key];
}

// A SteamID in any of its forms - 7656119..., STEAM_0:1:..., [U:1:...], the address of a profile - as the SteamID64; null = none
function staff_steam(string $text): ?string
{
    $text = trim($text);
    if (preg_match('~/profiles/([0-9]{17})(?:[/?#].*)?$~D', $text, $m) || preg_match('/^([0-9]{17})$/D', $text, $m)) return community_steam_id64($m[1]);
    if (preg_match('/^STEAM_[0-9]:([01]):([0-9]{1,10})$/Di', $text, $m)) return community_steam_id64('S' . sprintf('%.0f', 2 * (float) $m[2] + (int) $m[1]));
    if (preg_match('/^\[?U:1:([1-9][0-9]{0,9})\]?$/Di', $text, $m)) return community_steam_id64('S' . $m[1]);
    return null;
}

// the account of the website (hex) a SteamID signs in to
function staff_owner(string $id): string
{
    $owner = community_owner('steam:' . $id);
    return profile_link_target($owner) ?? $owner;
}

// Writes the commands of the roles to the people who have them, where they changed: the game reads them there
function staff_sync(?array $settings = null): void
{
    if (!staff_ready()) return;
    foreach (['moderator', 'admin'] as $role) {
        $words = implode(' ', staff_names($role, $settings));
        q('UPDATE zs_web_staff SET commands=? WHERE role=? AND commands<>?', [$words, $role, $words]);
    }
}

// Gives a role to a SteamID, or another one. The person need not have played or signed in yet
function staff_add(string $text, string $role): string
{
    if (!staff_ready()) throw new CommunityRefusal(503, t('cm_staff_missing'));
    $id = staff_steam($text);
    if ($id === null) throw new CommunityRefusal(422, t('cm_no_steam'));
    if (!in_array($role, ['moderator', 'admin'], true)) throw new CommunityRefusal(422, t('failed'));
    $profiles = player_steam_profiles($id);
    $home = $profiles[0] ?? null;
    $name = $home === null ? $id : mb_substr((string) $home['name'], 0, 64);
    $owner = staff_owner($id);
    $now = time();
    community_atomic(static function () use ($id, $role, $home, $name, $owner, $now): void {
        q("INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen) VALUES (UNHEX(?), ?, ?, ?, 'moderator', ?, ?)
            ON DUPLICATE KEY UPDATE role='moderator'", [$owner, $name, (int) ($home['server_id'] ?? 0), (int) ($home['profile_id'] ?? 0), $now, $now]);
        q('INSERT INTO zs_web_staff (steam_id64, role, commands, added_by, created) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE role=VALUES(role), commands=VALUES(commands)', [$id, $role, implode(' ', staff_names($role)), mb_substr(admin_name(), 0, 64), $now]);
    });
    $member = community_member_by_owner($owner);
    if ($member !== null) foreach ($profiles as $p) member_profiles_add((int) $p['server_id'], (int) $p['profile_id'], (int) $member['id']);
    community_log(['admin', null, admin_name()], 'grant', $member, 0, '', '', t('cm_role_' . $role));
    return t($role === 'admin' ? 'cm_granted_admin' : 'cm_granted', $name);
}

// Takes the role of a SteamID away, in the game and on the website; the name for the message
function staff_remove(string $id): string
{
    if (!staff_ready() || !preg_match('/^[0-9]{17}$/D', $id) || val('SELECT role FROM zs_web_staff WHERE steam_id64=?', [$id]) === null) throw new CommunityRefusal(404, t('mod_no_member'));
    $member = community_member_by_owner(staff_owner($id));
    community_atomic(static function () use ($id, $member): void {
        q('DELETE FROM zs_web_staff WHERE steam_id64=?', [$id]);
        if ($member !== null) q("UPDATE zs_web_members SET role='member' WHERE id=?", [(int) $member['id']]);
    });
    community_log(['admin', null, admin_name()], 'revoke', $member);
    return (string) ($member['display'] ?? $id);
}

// A moderator named by a profile that belongs to a Steam account has the role by that SteamID too: the ones from before 7.32.0
// and those named by a profile since
function staff_adopt(): void
{
    if (!staff_ready()) return;
    $words = implode(' ', staff_names('moderator'));
    foreach (rows("SELECT LOWER(HEX(owner)) AS owner, home_sid, home_pid FROM zs_web_members WHERE role='moderator' AND home_pid>0") as $m) {
        $identity = (string) profile_identity((int) $m['home_sid'], (int) $m['home_pid']);
        if (!preg_match('/^steam:([0-9]{17})$/D', $identity, $s) || !hash_equals((string) $m['owner'], strtolower(staff_owner($s[1])))) continue;
        q('INSERT IGNORE INTO zs_web_staff (steam_id64, role, commands, added_by, created) VALUES (?, ?, ?, ?, ?)', [$s[1], 'moderator', $words, mb_substr(admin_name(), 0, 64), time()]);
    }
}

// The people of the card, the admins first: [steam (null = by a profile alone), role, name, sid, pid (0 = never played), id (of the member)]
function staff_people(): array
{
    staff_adopt();
    staff_sync();
    $members = [];
    foreach (rows("SELECT id, LOWER(HEX(owner)) AS owner, display, home_sid, home_pid FROM zs_web_members WHERE role='moderator'") as $m) $members[$m['owner']] = $m;
    $out = [];
    foreach (staff_ready() ? rows('SELECT steam_id64, role FROM zs_web_staff') : [] as $s) {
        $id = (string) $s['steam_id64'];
        $owner = strtolower(staff_owner($id));
        $m = $members[$owner] ?? null;
        unset($members[$owner]);
        $home = player_steam_profiles($id)[0] ?? null;
        $out[] = ['steam' => $id, 'role' => (string) $s['role'], 'name' => (string) ($home['name'] ?? $m['display'] ?? $id), 'sid' => (int) ($home['server_id'] ?? 0),
            'pid' => (int) ($home['profile_id'] ?? 0), 'id' => (int) ($m['id'] ?? 0)];
    }
    foreach ($members as $m) $out[] = ['steam' => null, 'role' => 'moderator', 'name' => (string) $m['display'], 'sid' => (int) $m['home_sid'], 'pid' => (int) $m['home_pid'], 'id' => (int) $m['id']];
    usort($out, static fn(array $a, array $b): int => [$a['role'] !== 'admin', mb_strtolower($a['name'])] <=> [$b['role'] !== 'admin', mb_strtolower($b['name'])]);
    return $out;
}

// The card of the people: who they are, one form for a SteamID, one for a profile without Steam
function staff_card(string $action): string
{
    $people = staff_people();
    $servers = registered_servers();
    $form = static fn(string $do, array $with, string $button, string $ask = ''): string => '<form method="post" action="' . h($action) . '"'
        . ($ask === '' ? '' : ' data-confirm="' . h($ask) . '"') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $do . '">'
        . implode('', array_map(static fn(string $k, $v): string => '<input type="hidden" name="' . $k . '" value="' . h((string) $v) . '">', array_keys($with), $with)) . $button . '</form>';
    $out = '<section class="card" id="moderators"><h2>' . site_icon('moderate') . h(t('cm_moderators')) . ($people ? '<span class="tab-count">' . count($people) . '</span>' : '')
        . '</h2><p class="dim small cm-lead">' . h(t('cm_moderators_help')) . '</p>';
    if (!staff_ready()) $out .= '<p class="note">' . h(t('cm_staff_missing')) . ' <code>python3 install.py grants …</code></p>';
    if (!$people) $out .= '<p class="cm-empty">' . site_icon('moderate') . h(t('cm_no_mods')) . '</p>';
    else {
        $out .= '<ul class="cm-mods cm-staff">';
        foreach ($people as $p) {
            $name = $p['pid'] > 0 ? '<a href="' . h(url(['s'=>$p['sid'] ?: server_id(), 'p'=>'player', 'id'=>$p['pid']])) . '">' . h($p['name']) . '</a>' : '<b>' . h($p['name']) . '</b>';
            $other = $p['role'] === 'admin' ? 'moderator' : 'admin';
            $out .= '<li><span class="cm-mod">' . site_icon($p['role'] === 'admin' ? 'admin' : 'moderate') . '<span>' . $name . '<small class="dim">'
                . ($p['steam'] !== null ? ($p['name'] === $p['steam'] ? h(t('cm_not_seen')) : 'Steam ' . h($p['steam'])) : h(t('cm_no_steam_mod', $servers[$p['sid']]['name'] ?? '#' . $p['sid']))) . '</small></span>'
                . '<span class="cm-role ' . $p['role'] . '">' . h(t('cm_role_' . $p['role'])) . '</span></span><span class="cm-mod-does">'
                . ($p['steam'] !== null ? $form('staff', ['steam' => $p['steam'], 'role' => $other], '<button class="small">' . site_icon('edit') . h(t('cm_make_' . $other)) . '</button>') : '')
                . $form('revoke', $p['steam'] !== null ? ['steam' => $p['steam']] : ['m' => $p['id']], '<button class="small bad">' . site_icon('reject') . h(t('cm_revoke')) . '</button>',
                    t('cm_revoke_confirm', $p['name'])) . '</span></li>';
        }
        $out .= '</ul>';
    }
    if (staff_ready()) {
        $out .= '<form method="post" class="form cm-grant" action="' . h($action) . '">' . csrf_field() . '<input type="hidden" name="action" value="staff">'
            . '<label class="cm-steam">' . h(t('cm_steam')) . '<input name="steam" required maxlength="120" autocomplete="off" spellcheck="false" placeholder="' . h(t('cm_steam_ph')) . '"></label>'
            . '<label>' . h(t('cm_role')) . '<select name="role"><option value="moderator">' . h(t('cm_role_moderator')) . '</option><option value="admin">' . h(t('cm_role_admin')) . '</option></select></label>'
            . '<button class="primary">' . site_icon('add') . h(t('cm_add')) . '</button></form>';
    }
    $out .= '<details class="cm-by-profile"><summary>' . h(t('cm_by_profile')) . '</summary><p class="dim small">' . h(t('cm_by_profile_help')) . '</p><form method="post" class="form cm-grant" action="'
        . h($action) . '">' . csrf_field() . '<input type="hidden" name="action" value="grant"><label>' . h(t('list_server')) . '<select name="sid">';
    foreach ($servers as $id => $srv) $out .= '<option value="' . (int) $id . '"' . ($id === server_id() ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    return $out . '</select></label><label>' . h(t('cm_profile')) . '<input name="profile" required maxlength="64" placeholder="' . h(t('cm_profile_ph')) . '"></label>'
        . '<button class="primary">' . site_icon('add') . h(t('cm_grant')) . '</button></form></details></section>';
}

// The switches of the card of the commands as they were sent ($default: as after the installation), for community_save
function staff_posted(bool $default): array
{
    $out = staff_defaults();
    if (!$default) foreach ($out as $key => $was) $out[$key] = isset($_POST[$key]);
    return $out;
}

// The card of the commands: a row for each group, a switch for each role
function staff_commands_card(string $action): string
{
    $s = community_settings();
    $out = '<section class="card settings-card cm-settings cm-rights" id="commands"><h2>' . site_icon('command') . h(t('cm_commands')) . '</h2><p class="dim small cm-lead">' . h(t('cm_commands_help')) . '</p>'
        . '<form method="post" class="form cm-settings-form" action="' . h($action) . '">' . csrf_field() . '<input type="hidden" name="action" value="commands">'
        . '<table class="cm-matrix"><thead><tr><th scope="col">' . h(t('cm_commands_of')) . '</th><th scope="col">' . h(t('cm_role_moderator')) . '</th><th scope="col">' . h(t('cm_role_admin')) . '</th></tr></thead>';
    $script = '';
    foreach (STAFF_COMMANDS as $group => [$of, $names]) {
        if ($of !== $script) {
            $out .= ($script === '' ? '' : '</tbody>') . '<tbody><tr class="cm-script"><th colspan="3" scope="colgroup">' . ($of === 'af' ? 'AntiFake' : 'ZitroStats') . '</th></tr>';
            $script = $of;
        }
        $words = implode(' ', array_map(static fn(string $n): string => '<code>/' . $n . '</code>', explode(' ', $names)));
        $out .= '<tr><th scope="row"><b>' . h(t('cm_cmd_' . $group)) . '</b><small>' . $words . '</small></th>';
        foreach (['moderator' => 'mod_cmd_', 'admin' => 'adm_cmd_'] as $role => $prefix) {
            $key = $prefix . $group;
            $out .= '<td><label class="check switch"><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '><span class="sr-only">' . h(t('cm_role_' . $role) . ': ' . t('cm_cmd_' . $group)) . '</span></label></td>';
        }
        $out .= '</tr>';
    }
    return $out . '</tbody></table><div class="cm-save"><button class="primary">' . site_icon('save') . h(t('cm_rights_save')) . '</button><button name="default" value="1" formnovalidate>'
        . site_icon('reset') . h(t('cm_rights_default')) . '</button></div></form></section>';
}
