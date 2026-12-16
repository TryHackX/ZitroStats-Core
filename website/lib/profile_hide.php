<?php
// 7.10.0 (WWW-39): the parts of their public profiles the owners of many game profiles hide (Account -> Privacy), in
// a few queries for a whole list instead of three a row. The same answer as community_hidden_parts() of the owner of
// each profile (profile_identity, the link to a website account, zs_web_member_privacy) - and, unlike
// community_profile_hidden(), no exception for the viewer: a list for everybody (the last visitors, PLAN.md 8.1) leaves
// out what the owner hides whoever looks, the owner and the admins too.
declare(strict_types=1);

// [profile id => [part => true]] for the profiles of one server; a profile nobody can sign in with hides nothing
function community_hidden_batch(int $sid, array $pids): array
{
    $pids = array_values(array_unique(array_map('intval', $pids)));
    $out = array_fill_keys($pids, []);
    if (!$pids || !community_ready() || !has_table('zs_web_member_privacy') || !has_table('zs_players')) return $out;
    // the identity of each profile, as profile_identity() makes it
    $identity = [];
    $rest = [];
    foreach (array_chunk($pids, 500) as $chunk) {
        foreach (rows('SELECT profile_id, site_steam FROM zs_players WHERE server_id=? AND profile_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
            array_merge([$sid], $chunk)) as $p) {
            $pid = (int) $p['profile_id'];
            $steam = trim((string) ($p['site_steam'] ?? ''));
            if (!in_array($steam, ['', '0', 'S0'], true)) {
                $id = community_steam_id64($steam);
                if ($id !== null) $identity[$pid] = 'steam:' . $id;
            } else {
                $rest[] = $pid;
            }
        }
    }
    $directory = has_table('zs_web_login_directory');
    foreach (array_chunk($rest, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        if ($directory) {
            foreach (rows('SELECT profile_id, account_id, vote_key, account_stamp FROM zs_web_login_directory WHERE server_id=? AND profile_id IN (' . $in . ')',
                array_merge([$sid], $chunk)) as $d) {
                $pid = (int) $d['profile_id'];
                if ((int) $d['account_id'] > 0) {
                    if ((string) $d['vote_key'] !== '') $identity[$pid] = (string) $d['vote_key'];
                } else {
                    $identity[$pid] = 'game:' . $sid . ':' . $pid . ':' . $d['account_stamp'];
                }
            }
        } elseif (has_table('zs_player_credentials')) {
            foreach (rows('SELECT profile_id, account_stamp FROM zs_player_credentials WHERE server_id=? AND profile_id IN (' . $in . ')', array_merge([$sid], $chunk)) as $c) {
                if (is_string($c['account_stamp']) && $c['account_stamp'] !== '') $identity[(int) $c['profile_id']] = 'game:' . $sid . ':' . (int) $c['profile_id'] . ':' . $c['account_stamp'];
            }
        }
    }
    if (!$identity) return $out;
    // the owner of each, and the website account its game account is linked to (lib/profile_links.php)
    $owner = [];
    foreach ($identity as $pid => $i) $owner[$pid] = community_owner($i);
    $targets = profile_link_targets(array_values($owner));
    foreach ($owner as $pid => $o) $owner[$pid] = $targets[$o] ?? $o;
    $hidden = [];
    foreach (array_chunk(array_values(array_unique($owner)), 500) as $chunk) {
        foreach (rows('SELECT LOWER(HEX(owner)) AS owner, hidden FROM zs_web_member_privacy WHERE owner IN (' . implode(',', array_fill(0, count($chunk), 'UNHEX(?)')) . ')',
            $chunk) as $r) {
            $parts = [];
            foreach (explode(',', (string) $r['hidden']) as $part) {
                if (in_array($part, PROFILE_PARTS, true)) $parts[$part] = true;
            }
            $hidden[(string) $r['owner']] = $parts;
        }
    }
    foreach ($owner as $pid => $o) $out[$pid] = $hidden[$o] ?? [];
    return $out;
}

// The generation of what the shared caches of the public lists (APCu: the fight log, the last visitors) may hold:
// raised when a member changes the privacy of its profiles or a link of accounts is made or undone, so a list made
// before is never served again (the caches put it in their keys). Without APCu there is no shared cache: 0.
function profile_hide_gen(): int
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return 0;
    $g = apcu_fetch('zitrostats.hidegen.' . hash('sha256', ZS_ROOT));
    return is_int($g) ? $g : 0;
}

function profile_hide_bump(): void
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return;
    $k = 'zitrostats.hidegen.' . hash('sha256', ZS_ROOT);
    apcu_add($k, 0);
    apcu_inc($k);
}
