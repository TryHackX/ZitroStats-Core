<?php
// php tests/website/lists_official.php: the lists of the server (lib/lists.php list_official): a public list an admin marked, or
// the one chosen for the page "Start here". Its author is the server, it comes first in the directory and takes no place of the
// member who made it; every admin changes it as its owner does, nobody else, and only its owner deletes it or hides it from
// the others. The website works without the column.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/list_names.php';
require ZS_ROOT . '/pages/moderate.php';
require ZS_ROOT . '/pages/lists.php';
function registered_map_names(int $sid, array $names): array { return array_combine(array_map('mb_strtolower', $names), $names) ?: []; }
function player_signin_url(): string { return 'signin'; }
function allmaps_downloads_allowed(int $sid): bool { return false; }

// of member #3: 5 marked, 6 public, 7 private; of #4: 9, chosen for "Start here"
function lists_there(string $role): void
{
    moderation_site($role, ['lists' => true, 'lists_max' => 2, 'start_list' => 9]);
    foreach (['Map_a', 'Map_b', 'Map_c', 'Map_d'] as $map) q('INSERT INTO zs_climb_maps (server_id, map_name) VALUES (1, ?)', [$map]);
    foreach ([[5, 3, 'Easy', 'public', 1, 0], [6, 3, 'Any', 'public', 0, 9], [7, 3, 'Secret', 'private', 0, 0], [9, 4, 'First steps', 'public', 0, 0]] as [$id, $by, $title, $who, $official, $pins]) {
        q('INSERT INTO zs_web_lists (id, owner, server_id, title, note, visibility, state, official, items, pins, created, updated) VALUES (?, UNHEX(?), 1, ?, ?, ?, ?, ?, 1, ?, 100, 100)',
            [$id, community_owner('steam:' . $by), $title, 'words', $who, 'ok', $official, $pins]);
        q('INSERT INTO zs_web_list_items (list_id, target, name, created) VALUES (?, ?, ?, 50)', [$id, 'map_a', 'Map_a']);
    }
}
// a change of the list $id as pages/community.php makes it: '' when it was made
function changed(int $id, callable $what): string
{
    $viewer = list_changer(community_viewer(), $id);
    return $viewer === null ? '401' : substr(refusal(static fn() => $what($viewer, $id)), 0, 3);
}
function marked(int $id, bool $on): string
{
    $_POST = ['list' => (string) $id];
    return substr(refusal(static fn() => moderate_list_official(community_actor(), $on)), 0, 3);
}
function found(array $o): array { return array_map('intval', array_column(lists_find($o + ['servers' => [1]])[0], 'id')); }
function buttons(int $id): string
{
    ob_start();
    $l = list_row($id);
    list_actions($l, list_own($l), list_editable($l), []);
    preg_match_all('/name="op" value="(\w+)"|name="(public)"/', (string) ob_get_clean(), $m);
    return implode(' ', array_unique(array_map(static fn(string $op, string $field): string => $op . $field, $m[1], $m[2])));
}

if (isset($argv[1])) {
    lists_there($argv[1]);
    $_GET = ['s' => '1'];
    $out = ['buttons' => array_map('buttons', [5 => 5, 6 => 6, 9 => 9])];
    // the block and the pace of the member who made the list are not the admin's
    if ($argv[1] !== 'member') {
        q('UPDATE zs_web_members SET fav_until=? WHERE id=3', [time() + 9999]);
        for ($i = 0; $i < 200; $i++) community_event(community_owner('steam:3'), 'ab', 'fav');
    }
    $events = static fn(): int => (int) val('SELECT COUNT(*) FROM zs_web_member_events');
    $before = $events();
    foreach ([5, 6, 7, 9] as $id) {
        $out['title'][] = changed($id, static fn(array $v, int $id) => list_edit($v, $id, "New $id", 'other words', null));
        $out['map'][] = changed($id, static fn(array $v, int $id) => list_toggle($v, $id, 'Map_b', true));
        $out['many'][] = changed($id, static fn(array $v, int $id) => list_add_many($v, $id, ['Map_c', 'Map_d']));
        $out['off'][] = changed($id, static fn(array $v, int $id) => list_toggle($v, $id, 'Map_a', false));
    }
    $out['saved'] = array_map(static fn(array $l): string => $l['title'] . ' ' . $l['items'], rows('SELECT title, items FROM zs_web_lists ORDER BY id'));
    $out['counted'] = $events() - $before;
    $out['hide'] = changed(5, static fn(array $v, int $id) => list_edit($v, $id, 'New 5', 'other words', false));
    $out['visibility'] = val('SELECT visibility FROM zs_web_lists WHERE id=5') . ' ' . val('SELECT official FROM zs_web_lists WHERE id=5');
    $out['mark'] = [marked(6, true), marked(6, true), (int) val('SELECT official FROM zs_web_lists WHERE id=6'), marked(7, true), marked(6, false), (int) val('SELECT official FROM zs_web_lists WHERE id=6')];
    $out['log'] = array_map(static fn(array $r): string => $r['action'] . ' ' . $r['target'] . ' ' . $r['subject_id'], rows('SELECT action, target, subject_id FROM zs_web_moderation_log ORDER BY id'));
    $_POST = ['list' => '9', 'reason' => ''];
    $out['away'] = substr(refusal(static fn() => moderate_list(community_actor(), true)), 0, 3);
    $out['ended'] = substr(refusal(static fn() => list_edit(['owner' => community_owner('steam:3'), 'admin' => true], 6, 'Mine now', '', null)), 0, 3);
    $out['delete'] = changed(9, static fn(array $v, int $id) => list_delete(community_viewer() ?? throw new CommunityRefusal(401, ''), $id));
    echo json_encode($out);
    exit(0);
}

$as = static fn(string $role): array => json_decode(moderation_as(__FILE__, $role), true);
// ---- an admin of the panel, without a game account
$admin = $as('admin');
same(['', '401', '401', ''], $admin['title'], 'an admin renames the lists of the server alone');
foreach (['map', 'many', 'off'] as $what) same(['', '401', '401', ''], $admin[$what], "and adds and takes their maps ($what)");
same(['New 5 3', 'Any 1', 'Secret 1', 'New 9 3'], $admin['saved'], 'what became of them');
same(0, $admin['counted'], 'nothing of it counts for the member who made the list');
same(['', 'public 1'], [$admin['hide'], $admin['visibility']], 'who sees the list is not the admin\'s choice');
same(['', '409', 1, '404', '', 0], $admin['mark'], 'a public list becomes the server\'s and a player\'s again, a private one does not');
same(['list_official 6 3', 'list_player 6 3'], $admin['log'], 'both stand in the log');
same(['', '401', '404'], [$admin['away'], $admin['delete'], $admin['ended']], 'an admin hides such a list and deletes none; one that is a player\'s again meanwhile stays as it is');
same([5 => 'listnames listedit listplayer listhide', 6 => 'listofficial listhide', 9 => 'listnames listedit listhide'], $admin['buttons'],
    'the buttons of an admin: no choice of who sees it, no deleting; the list of "Start here" is the server\'s by that choice');
// ---- a moderator, the member who made it, another one
$mod = $as('moderator');
same([['404', '404', '404', '404'], ['403', '403', 0, '403', '403', 0]], [$mod['title'], $mod['mark']], 'a moderator changes no list of the server and marks none');
same(['403', []], [$mod['away'], $mod['log']], 'nor hides one');
same([5 => 'listpin', 6 => 'listpin listhide', 9 => 'listpin'], $mod['buttons'], 'and has no buttons for it');
$member = $as('member');
same([['', '', '', '404'], ['', '', '', '404']], [$member['title'], $member['map']], 'the member who made the lists changes them as before');
same(['', 'private 0'], [$member['hide'], $member['visibility']], 'taken back to private the list is the server\'s no more');
same('listpin listnames listedit public listdelete', $member['buttons']['5'], 'with all the buttons of an owner');
same([['404', '404', '404', ''], '403'], [$as('other')['title'], $as('other')['mark'][0]], 'another member changes the own list alone');

// ---- where they stand, and whose they are
lists_there('member');
same([[9, 5, 6], [5, 9, 6], [9, 5, 6]], [found([]), found(['sort' => 'az']), found(['sort' => 'new', 'map' => 'map_a'])], 'first in the directory, whatever its order');
same([[6], [5], [6]], [found(['q' => 'Player']), found(['q' => 'easy']), found(['by' => 3])], 'found by their title, not by who made them, and not on that profile');
same([7, 6, 5], found(['mine' => community_viewer()['owner'], 'sort' => 'new']), 'among the own lists of that member');
$author = static fn(int $id): string => list_author(row('SELECT l.*, m.display, m.id AS mid FROM zs_web_lists l JOIN zs_web_members m ON m.owner=l.owner WHERE l.id=?', [$id]))[0];
same(['Climb', 'Player', 'Climb'], [$author(5), $author(6), $author(9)], 'the server is the author');
// two places: the marked list takes none
q('DELETE FROM zs_web_lists WHERE id=7');
$new = static fn(string $title): string => substr(refusal(static fn() => list_create(community_viewer(), $title, false)), 0, 3);
same(['', '422'], [$new('One more'), $new('Too many')], 'a list of the server takes no place of its maker');
check(!lists_have_room(lists_pick_rows(community_viewer()['owner'], 1, 'map_a')), 'the dialog of the "+" counts the same');
q('UPDATE zs_web_lists SET official=1 WHERE id=6');
check(lists_have_room(lists_pick_rows(community_viewer()['owner'], 1, 'map_a')), 'and has room again');
$dialog = static fn(): array => array_map(static fn(array $r): array => [(int) $r['id'], (int) $r['own']], lists_pick_rows(community_owner('steam:4'), 1, 'map_a'));
same([[9, 1]], $dialog(), 'the dialog has the own lists');
$GLOBALS['role'] = 'admin';
same([[9, 1], [6, 0], [5, 0]], $dialog(), "an admin's has the ones of the server after them");
$GLOBALS['role'] = 'member';

// ---- before the SQL of the upgrade ran
q('ALTER TABLE zs_web_lists DROP COLUMN official');
same([false, true], [list_official(list_row(5)), list_official(list_row(9))], 'without the column only the list of "Start here"');
same([9, 6, 5], found(['sort' => 'az']), 'the directory works');
$GLOBALS['role'] = 'admin';
same(['503', false], [marked(5, true), str_contains(buttons(5), 'listofficial')], 'no list can be marked yet');
echo "The lists of the server OK\n";
