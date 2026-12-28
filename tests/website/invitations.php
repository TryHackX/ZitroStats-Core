<?php
// php tests/website/invitations.php: what a player chose about others stays as it was. An invitation declined or taken
// back does not ring again within a week (lib/people.php), and "friends only" for messages survives a save while the
// friends of the site are switched off (pages/friends.php, pages/talk.php).
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/pages/friends.php';
require ZS_ROOT . '/pages/talk.php';
$noFriends = ($argv[1] ?? '') === 'off';
moderation_site('member', ['fr_enabled' => !$noFriends]);
$member = static fn(int $id): array => community_member_by_id($id);

if ($noFriends) {
    // the form as the browser sends it back: the chosen option, or the first one when none is
    $save = static function () use ($member): string {
        ob_start();
        social_privacy_card(['member' => $member(3), 'profiles' => []] + community_viewer());
        $html = (string) ob_get_clean();
        preg_match('~<select name="pm_who">(.*?)</select>~s', $html, $list);
        preg_match('~value="([a-z]*)" selected~', $list[1], $chosen);
        $_POST = ['pm_who' => $chosen[1] ?? '', 'pg_form' => '1'];
        talk_prefs(community_viewer());
        return $list[1];
    };
    q("UPDATE zs_web_members SET pm_who='friends' WHERE id=3");
    $list = $save();
    same(['friends', 'nobody'], [$member(3)['pm_who'], people_pm_who($member(3))], 'another setting saved: the choice stays, nobody may write');
    check(str_contains($list, 'Friends only (friends are switched off, so nobody)'), 'the option says what it means now');
    q("UPDATE zs_web_members SET pm_who='nobody' WHERE id=3");
    check(!str_contains($save(), 'friends') && $member(3)['pm_who'] === 'nobody', 'who did not choose it is not offered it');
    exit(0);
}

$as = static function (string $role, string $op, int $other) use ($member): array {
    $GLOBALS['role'] = $role;
    [$id, $name] = PEOPLE[$role];
    return people_op(['owner' => community_owner('steam:' . $id), 'member' => $member($id), 'profiles' => player_current()['profiles'], 'identity' => 'steam:' . $id], $op, $member($other));
};
// the notifications #4 has of the invitations of #3: [unread, all]
$rung = static fn(): array => [(int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='fr_request' AND detail='3' AND seen=0"),
    (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='fr_request' AND detail='3'")];
$waits = static fn(): int => people_counts(4)['incoming'];

$as('member', 'ask', 4);
same([[1, 1], 1], [$rung(), $waits()], 'an invitation rings');
$r = $as('other', 'decline', 3);
same([[0, 1], 0], [$rung(), $waits()], 'declined: read, and gone from the list');
check(str_contains($r['message'], 'Block'), 'the answer says how to stop further ones');
same('sent', $as('member', 'ask', 4)['state'], 'invited again');
same([[0, 1], 1], [$rung(), $waits()], 'it waits on the list and does not ring');
for ($i = 0; $i < 3; $i++) {
    $as('member', 'cancel', 4);
    $as('member', 'ask', 4);
}
same([[0, 1], 1], [$rung(), $waits()], 'nor does invite, take back, invite');
$as('member', 'cancel', 4);
q('UPDATE zs_web_notifications SET created=created-?', [PEOPLE_ASK_QUIET + 5]);
$as('member', 'ask', 4);
same([[1, 2], 1], [$rung(), $waits()], 'after a week it rings');
$as('other', 'accept', 3);
same([0, 'friends'], [$rung()[0], people_friend_state(3, 4)], 'accepted: nothing left to answer');
// another member's invitation is not kept back by it
$as('peer', 'ask', 4);
same(1, (int) val("SELECT COUNT(*) FROM zs_web_notifications WHERE kind='fr_request' AND detail='2' AND seen=0"), 'another member rings');

exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, 'off'])) . ' 2>&1', $out, $code);
check($code === 0, 'with the friends switched off: ' . implode("\n", $out));
echo "Invitations OK\n";
