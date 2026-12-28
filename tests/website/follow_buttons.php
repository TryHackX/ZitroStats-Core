<?php
// php tests/website/follow_buttons.php: the "Follow" buttons of a list of players (lib/follows.php follow_known) say what
// the button of one profile says: none on the viewer's own profiles, "Following" on the followed ones, none where the
// member does not want to be followed.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/follows.php';
require_once ZS_ROOT . '/lib/profile_links.php';
const PLAYER_STEAM_BASE = '76561197960265728';   // of lib/player_auth.php
function player_signin_url(): string { return '/sign-in'; }
moderation_site($argv[1] ?? 'member', ['follow' => true, 'fav_guest_login' => true]);
db()->exec('ALTER TABLE zs_players ADD COLUMN site_steam TEXT');
db()->exec('CREATE TABLE zs_web_login_directory (server_id INTEGER, profile_id INTEGER, account_id INTEGER, vote_key TEXT, account_stamp TEXT)');
$member = static function (string $identity, int $follow): string {
    $owner = community_owner($identity);
    q('INSERT INTO zs_web_members (owner, display, role, created, last_seen, follow_me) VALUES (UNHEX(?), ?, ?, 1, 1, ?)', [$owner, 'M', 'member', $follow]);
    return $owner;
};
$steam = static fn(int $n): string => 'steam:' . community_steam_id64('S' . $n);
// 30 the viewer's; 50 of a Steam account that may be followed, 51 of one that may not, 52 the same but followed already;
// 53 of a game account linked to the viewer's; 54 and 55 of game accounts; 56 of nobody
foreach ([50 => 'S1001', 51 => 'S1002', 52 => 'S1003', 53 => null, 54 => null, 55 => null, 56 => null] as $pid => $key) q('INSERT INTO zs_players VALUES (1, ?, ?, 0, ?)', [$pid, 'P' . $pid, $key]);
foreach ([53, 54, 55] as $pid) q("INSERT INTO zs_web_login_directory VALUES (1, ?, 0, '', ?)", [$pid, 'stamp' . $pid]);
$member($steam(1001), 1);
$member($steam(1002), 0);
$member($steam(1003), 0);
$member('game:1:54:stamp54', 0);
$me = community_owner('steam:3');
q('INSERT INTO zs_web_profile_links (linked, owner, server_id, profile_id, created) VALUES (UNHEX(?), UNHEX(?), 1, 53, 1)', [community_owner('game:1:53:stamp53'), $me]);
foreach ([52, 54] as $pid) q("INSERT INTO zs_web_follows (owner, server_id, profile_id, name, what, state, created) VALUES (UNHEX(?), 1, ?, 'x', 'wr', '', 1)", [$me, $pid]);
q("INSERT INTO zs_web_follows (owner, server_id, profile_id, name, what, state, created) VALUES (UNHEX(?), 2, 50, 'x', 'wr', '', 1)", [$me]);

$all = [30, 50, 51, 52, 53, 54, 55, 56, 99];
$button = static fn(string $html): string => $html === '' ? '-' : (str_contains($html, '/sign-in') ? 'guest' : (str_contains($html, ' on"') ? 'on' : 'off'));
$known = follow_known(1, $all);
$listed = array_map(static fn(int $pid): string => $button(follow_button(1, $pid, 'P', true, $known)), $all);
if (($argv[1] ?? '') === 'guest') {
    echo implode(' ', $listed), "\n";
    exit;
}
same(['-', 'off', '-', 'on', '-', 'on', 'off', 'off', 'off'], $listed, 'the viewer, may, may not, followed, linked, followed, no wish, nobody, no such profile');
same($listed, array_map(static fn(int $pid): string => $button(follow_button(1, $pid, 'P', true)), $all), 'the button alone says the same');
foreach ($all as $i => $pid) {
    $viewer = community_viewer();
    $on = follow_row($me, 1, $pid) !== null;
    same([rating_kind_own($viewer, 'player', 1, (string) $pid), $on, follow_allowed(1, $pid)], $known[$pid], "#$pid as following itself checks it");
}
same(implode(' ', array_fill(0, count($all), 'guest')), moderation_as(__FILE__, 'guest'), 'a guest is sent to the sign-in');
echo "Follow buttons OK\n";
