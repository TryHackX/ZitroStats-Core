<?php
// php tests/website/moderator_rights.php: 7.30.0. What the admins let the moderators do (lib/rights.php, Admin -> Community): as
// installed it is what every moderator did before; a right that needs another one is off without it; an admin may do everything,
// a member nothing; the card saves what was ticked and gives back the first values; the packages of maps, the lists and the
// commands of the game ask for the right they belong to. Runs itself once for each visitor.
declare(strict_types=1);

require __DIR__ . '/moderation.inc';
foreach (['rights', 'webcmd', 'profile_links', 'member_profiles'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require ZS_ROOT . '/pages/map-packages.php';
function map_files_members(int $sid): array { return []; }

// the settings of the site with $on added to the ones of the installation
[$as, $on, $steam] = [$argv[1] ?? '', array_filter(explode(',', $argv[2] ?? '')), $argv[3] ?? ''];
moderation_site($as === '' ? 'moderator' : $as);
$GLOBALS['settings'] = array_fill_keys($on, true);
// the sign-in of the site is the stand-in of moderation.inc: only what is about a SteamID comes from the real one
$auth = (string) file_get_contents(ZS_ROOT . '/lib/player_auth.php');
foreach (['/^const PLAYER_STEAM_BASE.*?;$/m', '/^function player_game_steam_key\(.*?^}$/ms', '/^function player_steam_profiles\(.*?^}$/ms'] as $part) {
    check(preg_match($part, $auth, $m) === 1, "lib/player_auth.php has $part");
    eval($m[0]);
}
db()->exec('ALTER TABLE zs_players ADD COLUMN site_steam TEXT');
// a visitor who signed in with this SteamID, an admin by it
if ($steam !== '') {
    $GLOBALS['as_steam'] = $steam;
    staff_add($steam, 'admin');
}
$every = array_merge(...array_map(static fn(array $g): array => array_keys($g[1]), array_values(MOD_RIGHTS)));
$has = array_values(array_filter($every, 'mod_may'));

if ($as !== '') {
    // the card of a package that waits for a decision, as this visitor sees it
    $map = static fn(string $name, array $conflicts = []): array => ['name' => $name, 'files' => ["maps/$name.pms"], 'assets' => [], 'missing' => [], 'conflicts' => $conflicts, 'width' => 9, 'height' => 9,
        'polygons' => 9, 'scenery' => 0, 'scenery_removed' => []];
    $card = static function (array $review) use ($map): string {
        ob_start();
        rotation_review_card($review + ['id' => str_repeat('8d0af4ed', 4), 'files' => [], 'conflicts' => [], 'bytes' => 100, 'maps' => [$map('One'), $map('Two', ['textures/a.png'])]], '', []);
        preg_match_all('~name="action" value="(\w+)"~', (string) ob_get_clean(), $m);
        return implode(' ', array_unique($m[1]));
    };
    echo json_encode(['has' => $has, 'pending' => $card(['status' => 'pending']), 'approved' => $card(['status' => 'approved', 'decided_at' => time(), 'changes' => ['maps/One.pms' => 'new'], 'decisions' => ['One' => 'rotation', 'Two' => 'archive']]),
        'kick' => webcmd_may(['n' => ['kick'], 'k' => 's']), 'say' => webcmd_may(['n' => ['say'], 'k' => 's']),
        'merge' => webcmd_may(['n' => ['zs_merge'], 'k' => 'a']), 'role' => staff_role()]), "\n";
    exit;
}

// ---- as installed: what every moderator did before 7.30.0
$rights = array_intersect_key(community_defaults(), array_fill_keys($every, true));
same([['mod_rotation', 'mod_block', 'mod_max_days', 'mod_chat', 'mod_lists', 'cmt_mod'], count($every)], [$has, count($rights)], 'the rights of a new website');
foreach ($every as $right) {
    $needs = mod_right_needs($right);
    check($needs === '' || in_array($needs, $every, true), "$right needs a right there is");
}
same(false, mod_may(''), 'what no right is named for stays with the admins');
$see = static fn(string $who, string $on = '', string $steam = ''): array => json_decode(moderation_as(__FILE__, $who, $on, $steam), true);
same([$every, [], []], [$see('admin')['has'], $see('member')['has'], $see('guest', implode(',', $every))['has']], 'an admin has them all, nobody else but a moderator has any');

// ---- the packages of maps
same(['', false, false], array_values(array_intersect_key($see('moderator'), ['pending' => 1, 'kick' => 1, 'say' => 1])), 'by default they only stand in the panel');
$all = $see('admin');
$look = $see('moderator', 'mod_packs');
same('', $look['pending'], 'who may only look has no button');
foreach (['mod_packs,mod_packs_yes' => 'approve', 'mod_packs,mod_packs_no' => 'reject'] as $with => $action) same($action, $see('moderator', $with)['pending'], "the button of $with");
same('approve reject', $see('moderator', 'mod_packs,mod_packs_yes,mod_packs_no')['pending'], 'both of them');
same('', $see('moderator', 'mod_packs_yes,mod_packs_no')['pending'], 'without the right to see the packages the others mean nothing');
same(['', $all['approved']], [$look['approved'], $see('moderator', 'mod_packs,mod_packs_off,mod_packs_del')['approved']], 'the maps on the server: what the rights allow');
check($all['approved'] !== '' && $see('moderator', 'mod_packs,mod_packs_off')['approved'] !== $all['approved'], 'the deletion of maps has a right of its own: ' . $all['approved']);
// every action of the page asks for a right of the packages; one it does not know is an admin's
foreach (PACKAGE_RIGHTS as $action => $right) check(isset(MOD_RIGHTS['packs'][1][$right]), "the action $action");
check(!isset(PACKAGE_RIGHTS['policy']), 'who may send maps is for the admins');

// ---- the commands of the game (7.32.0: lib/staff.php), by the role
same([true, false], array_values(array_intersect_key($see('moderator', 'mod_cmd_kick'), ['kick' => 1, 'say' => 1])), 'one group, its commands');
same([true, true], array_values(array_intersect_key($see('moderator', 'mod_cmd_say,mod_cmd_kick'), ['kick' => 1, 'say' => 1])), 'two of them');
same([false, false], array_values(array_intersect_key($see('moderator', 'adm_cmd_kick,adm_cmd_say'), ['kick' => 1, 'say' => 1])), 'those of the admins are none of a moderator');
same([false, false], array_values(array_intersect_key($see('member', 'mod_cmd_kick,mod_cmd_say'), ['kick' => 1, 'say' => 1])), 'nor of a member');
$has = static fn(array $as): array => array_map(static fn(string $k) => $as[$k], ['role', 'kick', 'say', 'merge']);
same([['admin', true, true, true], ['moderator', false, false, false], [null, false, false, false], [null, false, false, false]],
    [$has($see('admin')), $has($see('moderator')), $has($see('member')), $has($see('guest'))], 'after the installation: an admin of the panel every one, a moderator none');
same([['admin', true, true, false], ['admin', true, true, true]], [$has($see('moderator', '', '76561197960268730')), $has($see('moderator', 'adm_cmd_reset', '76561197960268730'))],
    'an admin by the SteamID: what the switches of the admins allow');
$names = static fn(string $prefix, array $in): array => array_keys(array_filter($in, static fn($v, string $k): bool => $v === true && str_starts_with($k, $prefix), ARRAY_FILTER_USE_BOTH));
same([[], ['adm_cmd_reset', 'adm_cmd_af_data']], [$names('mod_cmd_', staff_defaults()), array_values(array_diff($names('adm_cmd_', array_fill_keys(array_keys(staff_defaults()), true)), $names('adm_cmd_', staff_defaults())))],
    'after the installation: a moderator none, an admin all but the ones that delete');
// every command of the admins of the library is in one group, and nothing else is
$lib = (string) file_get_contents(dirname(ZS_ROOT) . '/source_dll/zs_commands.pas');
preg_match("/ADMIN_COMMANDS = (.*?);/s", substr($lib, (int) strpos($lib, "\n  ADMIN_COMMANDS =")), $m);
$there = array_values(array_filter(explode(' ', preg_replace("/'\\s*\\+\\s*'|'/", '', $m[1]))));
$of = static fn(string $script): array => array_merge(...array_map(static fn(array $g): array => explode(' ', trim($g[1] . ' ' . $g[2])), array_values(array_filter(STAFF_COMMANDS, static fn(array $g): bool => $g[0] === $script))));
sort($there);
$mine = array_values(array_unique(array_diff($of('zs'), ['players', 'kick', 'ban', 'say', 'pm', 'map', 'nextmap', 'restart', 'bal'])));
sort($mine);
same($there, $mine, 'the commands of the admins of ZitroStats');
$twice = array_diff_assoc($all = array_merge(...array_map(static fn(array $g): array => explode(' ', $g[1]), array_values(STAFF_COMMANDS))), array_unique($all));
same([], array_values($twice), 'each command in one group');

// ---- the people by their SteamID

foreach (['76561197960268729' => '76561197960268729', ' https://steamcommunity.com/profiles/76561197960268729/ ' => '76561197960268729', 'steamcommunity.com/profiles/76561197960268729?l=polish' => '76561197960268729',
    'STEAM_0:1:1500' => '76561197960268729', 'steam_1:1:1500' => '76561197960268729', '[U:1:3001]' => '76561197960268729', 'U:1:3001' => '76561197960268729'] as $text => $id) same($id, staff_steam((string) $text), "a SteamID: $text");
foreach (['', 'zabobeba', '3001', 'https://steamcommunity.com/id/somebody/', '76561197960265728', '7656119796026872', 'STEAM_0:2:15', '[U:1:0]', '99999999999999999'] as $text) same(null, staff_steam($text), "none: $text");
q('INSERT INTO zs_players (server_id, profile_id, name, points, site_steam) VALUES (2, 77, ?, 0, ?)', ['Zenek', 'S3001']);
same('Zenek is a moderator now.', staff_add('STEAM_0:1:1500', 'moderator'), 'a player who has played');
same('76561197960268730 is an admin now.', staff_add('76561197960268730', 'admin'), 'and one who has not');
$row = static fn(string $id): ?array => row('SELECT role, commands FROM zs_web_staff WHERE steam_id64=?', [$id]);
same(['role' => 'moderator', 'commands' => ''], $row('76561197960268729'), 'what the game reads of a moderator after the installation');
$admin = explode(' ', (string) $row('76561197960268730')['commands']);
check(in_array('zs_perf', $admin, true) && in_array('searchall', $admin, true) && in_array('whofrom', $admin, true) && !in_array('zs_merge', $admin, true) && !in_array('storage', $admin, true), 'and of an admin');
same(['moderator', 'Zenek', 2, 77], array_values(row('SELECT role, display, home_sid, home_pid FROM zs_web_members WHERE owner=UNHEX(?)', [staff_owner('76561197960268729')]) ?? []), 'the account of the website moderates');
try { staff_add('zabobeba', 'admin'); check(false, 'a name is refused'); } catch (CommunityRefusal $e) { same(422, $e->status, 'a name is refused'); }
try { staff_add('76561197960268731', 'owner'); check(false, 'no other role'); } catch (CommunityRefusal $e) { same(null, $row('76561197960268731'), 'no other role'); }
$people = staff_people();
same([['admin', '76561197960268730'], ['moderator', '76561197960268729']], array_values(array_map(static fn(array $p): array => [$p['role'], $p['steam']], array_filter($people, static fn(array $p): bool => $p['steam'] !== null))), 'the admins first');
check(count($people) === 4 && count(array_filter($people, static fn(array $p): bool => $p['steam'] === null)) === 2, 'beside them the moderators by a profile');
$html = staff_card('?p=admin&a=community');
check(str_contains($html, 'Zenek') && str_contains($html, 'name="steam" value="76561197960268729"') && str_contains($html, 'value="admin"') && substr_count($html, '<li>') === 4, 'the card');
// another role, and what the roles may do: the game reads it at the next look
staff_add('76561197960268729', 'admin');
same('admin', $row('76561197960268729')['role'], 'another role');
staff_add('76561197960268729', 'moderator');
same(['moderator', ''], array_values($row('76561197960268729')), 'and back, with the commands of that role');
$commands = static fn(string $id): array => explode(' ', (string) $row($id)['commands']);
staff_sync(['mod_cmd_kick' => true, 'mod_cmd_af_multi' => true, 'adm_cmd_ban' => false] + community_settings());
same(explode(' ', 'players kick multi multiset af_pair steamstatus multiaccounts setmulti afpair'), $commands('76561197960268729'), 'two groups for the moderators, with every name of their commands');
check(!in_array('ban', $commands('76561197960268730'), true) && in_array('kick', $commands('76561197960268730'), true), 'one taken from the admins');
staff_people();
same([[''], true], [$commands('76561197960268729'), in_array('ban', $commands('76561197960268730'), true)], 'the page puts right what does not match the settings');
same('Zenek', staff_remove('76561197960268729'), 'taken away');
same([null, 'member'], [$row('76561197960268729'), val('SELECT role FROM zs_web_members WHERE owner=UNHEX(?)', [staff_owner('76561197960268729')])], 'in the game and on the website');
try { staff_remove('76561197960268729'); check(false, 'once'); } catch (CommunityRefusal $e) { same(404, $e->status, 'once'); }
// a moderator named by a profile of a Steam account has the role by the SteamID too
$owner = community_owner('steam:76561197960268732');
q("INSERT INTO zs_players (server_id, profile_id, name, points, site_steam) VALUES (1, 88, 'Old', 0, 'S3004')");
q("INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen) VALUES (UNHEX(?), 'Old', 1, 88, 'moderator', 1, 1)", [$owner]);
staff_people();
same('moderator', $row('76561197960268732')['role'] ?? '', 'the moderators from before');
$_POST = ['mod_cmd_ban' => '1', 'adm_cmd_kick' => '1', 'mod_cmd_nothing' => '1'];
$sent = staff_posted(false);
same([array_keys(staff_defaults()), ['adm_cmd_kick', 'mod_cmd_ban']], [array_keys($sent), array_values(array_diff(array_keys(array_filter($sent)), ['']))], 'the switches as they were sent');
same(staff_defaults(), staff_posted(true), 'and the first ones');
$html = staff_commands_card('?p=admin&a=community');
foreach (STAFF_COMMANDS as $group => $_) check(str_contains($html, 'name="mod_cmd_' . $group . '"') && str_contains($html, 'name="adm_cmd_' . $group . '"') && t('cm_cmd_' . $group) !== 'cm_cmd_' . $group, "the card has $group in words");
$_POST = [];

// ---- the card: what was ticked, and the first values
$_POST = ['mod_packs' => '1', 'mod_max_days' => '3', 'mod_nothing' => '1'];
$sent = mod_rights_posted(false);
same([$every, ['mod_packs'], '3'], [array_keys($sent), array_keys(array_filter($sent, static fn($v): bool => $v === true)), $sent['mod_max_days']], 'a switch that was not ticked is off, nothing else comes in');
same($rights, array_merge($rights, mod_rights_posted(true)), 'the first values');
$html = mod_rights_card('?p=admin&a=community');
foreach ($every as $right) check(str_contains($html, 'name="' . $right . '"') && t('set_' . $right) !== 'set_' . $right, "the card has $right in words");
check(str_contains($html, 'data-needs="mod_packs_yes"><input type="checkbox" name="mod_packs_swap"'), 'a switch says which one it needs');
echo "The rights of the moderators OK\n";
