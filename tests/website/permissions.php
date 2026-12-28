<?php
// php tests/website/permissions.php: who may decide what in the moderation. Each line is one decision, each column one
// person: a guest, a player, a moderator with every right of the settings, one with none of them, an admin of the panel.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';

if (isset($argv[1])) {
    [$role, $rights] = [$argv[1], ($argv[2] ?? '') !== 'none'];
    moderation_site($role, $rights ? [] : array_fill_keys(['mod_rotation', 'mod_coop', 'mod_tier', 'mod_runs', 'cmt_mod', 'crep_mod_messages', 'mod_block'], false));
    $run = static fn(int $id, int $account) => q("INSERT INTO zs_climb_runs (server_id, run_id, map_name, account_id, player_name, status, ms) VALUES (1, ?, 'm', ?, 'x', 'pending', 9)", [$id, $account]);
    $run(1, 30);
    $run(2, 10);
    // the decision about a run as the pages ask for it: the moderation's own way, or the one of the panel
    $decide = static fn(int $id): bool => queue_run_decision($id, 'approve', '', true, $role !== 'admin')[0] === 202;
    $member = static fn(int $id): array => community_member_by_id($id);
    $actor = in_array(community_role(), ['admin', 'moderator'], true) ? community_actor() : null;
    echo json_encode([
        'opens the moderation' => community_can_moderate(),
        'adds a map to the rotation' => request_can_decide('rotation'),
        'marks a coop map' => request_can_decide('coop'),
        'takes a map out of the rotation' => request_can_decide('unrotate'),
        'changes teleports' => request_can_decide('tele') || request_can_decide('telefix'),
        'accepts the difficulty the players voted' => tier_can_decide(0),
        'sets a difficulty of his own' => tier_can_decide(3),
        'sees the waiting comments' => comments_moderator(),
        'reads a reported message' => in_array('message', reports_kinds_seen(), true),
        "decides about a player's comment" => refusal(static fn() => reports_may('comment', 3)) === '' && comments_mod_over(3, comments_ctx()),
        "decides about a moderator's comment" => refusal(static fn() => reports_may('comment', 2)) === '' && comments_mod_over(2, comments_ctx()),
        'decides about his own comment' => refusal(static fn() => reports_may('comment', 1)) === '' && comments_mod_over(1, comments_ctx()),
        "blocks a player's ratings" => $actor !== null && refusal(static fn() => community_block($actor, $member(3), 'rate', 3, '')) === '',
        'blocks for ever' => $actor !== null && refusal(static fn() => community_block($actor, $member(4), 'rate', 0, '')) === '',
        'acts on a moderator' => $actor !== null && refusal(static fn() => community_may_moderate($actor, $member(2))) === '',
        'decides about a run' => $decide(1),
        'decides about his own run' => $decide(2),
        'edits the words of a player' => comments_can_edit(['state' => 'visible', 'author_id' => 3, 'created' => 1], comments_ctx()) === null,
    ]);
    exit(0);
}

$may = [];
foreach ([['guest'], ['member'], ['moderator'], ['moderator', 'none'], ['admin']] as $who) {
    foreach (json_decode(moderation_as(__FILE__, ...$who), true) as $what => $yes) $may[$what] = ($may[$what] ?? '') . ($yes ? '1' : '0');
}
//        guest, player, moderator, moderator without the rights, admin
same([
    'opens the moderation' => '00111',
    'adds a map to the rotation' => '00101',
    'marks a coop map' => '00101',
    'takes a map out of the rotation' => '00001',
    'changes teleports' => '00001',
    'accepts the difficulty the players voted' => '00101',
    'sets a difficulty of his own' => '00001',
    'sees the waiting comments' => '00101',
    'reads a reported message' => '00101',
    "decides about a player's comment" => '00101',
    "decides about a moderator's comment" => '00001',
    'decides about his own comment' => '00001',
    "blocks a player's ratings" => '00101',
    'blocks for ever' => '00001',
    'acts on a moderator' => '00001',
    'decides about a run' => '00101',
    'decides about his own run' => '00001',
    // an edit is signed by a player's account: the admin of the panel has none here
    'edits the words of a player' => '00100',
], $may, 'who may do what');
echo "Permissions OK\n";
