<?php
// php tests/website/upload_duplicates.php: a package of maps that repeats what is installed or was sent earlier waits for no
// decision (lib/rotation.php rotation_duplicate); its sender hears once why it was not accepted (lib/uploads.php
// uploads_credit_sync, lib/notify_events.php). A long list of packages says that it shows the newest ones, and the
// profile everybody sees never counts the refused ones.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/uploads.php';
require ZS_ROOT . '/lib/notify_events.php';
require ZS_ROOT . '/pages/map-packages.php';
moderation_site('member');
$me = community_owner('steam:3');
$dir = $GLOBALS['state_dir'];
$GLOBALS['cfg'] = ['rotation_dirs' => [1 => $dir]];
foreach (['reviews', 'inbox', 'jobs'] as $sub) mkdir("$dir/$sub");
register_shutdown_function(static function () use ($dir): void {
    foreach (['reviews', 'inbox', 'jobs'] as $sub) {
        array_map('unlink', glob("$dir/$sub/*"));
        rmdir("$dir/$sub");
    }
});
$package = static function (string $token, array $review, int $sent = 1000) use ($dir, $me): string {
    $id = str_pad($token, 32, '0', STR_PAD_LEFT);
    file_put_contents("$dir/reviews/$id.json", json_encode($review + ['id' => $id, 'maps' => [['name' => 'climb_' . $token]]]));
    q('INSERT INTO zs_web_uploads (id, server_id, owner, created, told) VALUES (?, 1, UNHEX(?), ?, 0)', [$id, $me, $sent]);
    return $id;
};
$told = static function (): array {
    $out = [];
    foreach (rows("SELECT kind, server_id, target, detail FROM zs_web_notifications ORDER BY id") as $n) {
        $out[ltrim($n['target'], '0')] = $n['kind'] === 'up_removed' ? notify_view($n + ['count' => 1])[1] : $n['kind'];
    }
    return $out;
};

$package('a1', ['status' => 'duplicate', 'reason' => 'installed']);
$package('a2', ['status' => 'duplicate', 'reason' => 'pending']);
$package('a3', ['status' => 'pending', 'blocked_reason' => 'installed']);
$package('a4', ['status' => 'pending']);
$package('a5', ['status' => 'invalid', 'error' => 'textures/a.bmp: Unreadable image', 'maps' => []]);
$package('a6', ['status' => 'pending', 'blocked_reason' => 'conflict']);
touch($dir . '/reviews/' . $package('a7', ['status' => 'duplicate', 'reason' => 'installed']) . '.json', time() - 3 * 86400);
same(['duplicate', 'duplicate', 'duplicate', 'duplicate', 'invalid', 'pending', 'pending'], (static function () use ($dir): array {
    $states = array_column(rotation_review_index($dir), 1);
    sort($states);
    return $states;
})(), 'the states of the packages');
same(2, rotation_submissions_waiting($dir), 'only what an admin can decide waits for a decision');
uploads_credit_sync();
$here = 'Your map package on Climb was not accepted: the same maps are on the server already.';
$words = ['a1' => $here, 'a2' => 'Your map package on Climb was not accepted: the same package was sent earlier, and an admin decides about that one.', 'a3' => $here,
    'a5' => 'Your map package on Climb did not pass the check and was removed: textures/a.bmp: Unreadable image'];
$got = $told();
ksort($got);
same($words, $got, 'the sender hears the reason of each; an older duplicate and the waiting packages tell nothing');
uploads_credit_sync();
same(count($words), count($told()), 'once');
$GLOBALS['ZS_LANG'] = 'pl';
same('nie da się odczytać obrazu (zapisz go ponownie)', explode(': ', map_check_error_text('textures/a.bmp: Unreadable image'), 2)[1], 'the reason in Polish');
$GLOBALS['ZS_LANG'] = 'en';

// ---- the list of a member with many packages
q('DELETE FROM zs_web_uploads');
array_map('unlink', glob("$dir/reviews/*"));
foreach (range(1, 75) as $i) $package('b' . $i, ['status' => $i > 45 ? 'approved' : 'rejected', 'decisions' => ['climb_b' . $i => 'rotation']], $i);
[$list, $counts, $more] = uploads_of($me);
same([60, 60, true, 75], [count($list), array_sum($counts), $more, uploads_count($me)], 'the newest sixty of seventy-five, and it says so');
[$public, , $more] = uploads_of($me, 0, 30, true);
same([30, false], [count($public), $more], 'the profile has every package that got in: nothing is left out, whatever was refused');
$package('b99', ['status' => 'approved', 'decisions' => ['climb_b99' => 'files']], 99);
same(true, uploads_of($me, 0, 30, true)[2], 'one more: the oldest is left out');
q('DELETE FROM zs_web_uploads WHERE created<=16');
same([60, false], [count(uploads_of($me)[0]), uploads_of($me)[2]], 'sixty: the whole list');
echo "Upload duplicates OK\n";
