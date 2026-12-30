<?php
// php tests/website/moderator_rights.php: 7.30.0. What the admins let the moderators do (lib/rights.php, Admin -> Community): as
// installed it is what every moderator did before; a right that needs another one is off without it; an admin may do everything,
// a member nothing; the card saves what was ticked and gives back the first values; the packages of maps, the lists and the
// commands of the game ask for the right they belong to. Runs itself once for each visitor.
declare(strict_types=1);

require __DIR__ . '/moderation.inc';
foreach (['rights', 'webcmd'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require ZS_ROOT . '/pages/map-packages.php';
function map_files_members(int $sid): array { return []; }

// the settings of the site with $on added to the ones of the installation
[$as, $on] = [$argv[1] ?? '', array_filter(explode(',', $argv[2] ?? ''))];
moderation_site($as === '' ? 'moderator' : $as);
$GLOBALS['settings'] = array_fill_keys($on, true);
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
        'kick' => webcmd_may(['n' => ['kick'], 'k' => 's']), 'say' => webcmd_may(['n' => ['say'], 'k' => 's'])]), "\n";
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
$see = static fn(string $who, string $on = ''): array => json_decode(moderation_as(__FILE__, $who, $on), true);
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

// ---- the commands of the game
same([true, false], array_values(array_intersect_key($see('moderator', 'mod_cmd_kick'), ['kick' => 1, 'say' => 1])), 'one right, its commands');
same(array_keys(MOD_RIGHTS['game'][1]), array_keys(WEBCMD_RIGHTS), 'every right of the game has its commands');

// ---- the card: what was ticked, and the first values
$_POST = ['mod_packs' => '1', 'mod_max_days' => '3', 'mod_nothing' => '1'];
$sent = mod_rights_posted(false);
same([$every, ['mod_packs'], '3'], [array_keys($sent), array_keys(array_filter($sent, static fn($v): bool => $v === true)), $sent['mod_max_days']], 'a switch that was not ticked is off, nothing else comes in');
same($rights, array_merge($rights, mod_rights_posted(true)), 'the first values');
$html = mod_rights_card('?p=admin&a=community');
foreach ($every as $right) check(str_contains($html, 'name="' . $right . '"') && t('set_' . $right) !== 'set_' . $right, "the card has $right in words");
check(str_contains($html, 'data-needs="mod_packs_yes"><input type="checkbox" name="mod_packs_swap"'), 'a switch says which one it needs');
echo "The rights of the moderators OK\n";
