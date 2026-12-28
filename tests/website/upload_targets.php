<?php
// php tests/website/upload_targets.php: 7.12.1 (the owner's review of 7.12.0, point 1). Map packages of servers with
// shared map files: the page of every shared server and the view of several servers take a package, it goes to the
// lead (the lowest ID of the shared servers) and the lead's upload policy decides; a receipt comes back to the page it
// was sent from; the admin's pages of another shared server point to the lead; the lead's approval ticks the other
// shared servers (their workers link the files to the lead's). lib/map_files.php and pages/map-packages.php with the
// exchange folders of the servers in the temporary directory; the whole way with two real workers is the fixture's.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/map_files.php';
require __DIR__ . '/../../website/pages/map-packages.php';

$root = sys_get_temp_dir() . '/zs-targets-' . bin2hex(random_bytes(6));
$GLOBALS['dirs'] = [];
foreach ([1, 2, 3] as $sid) {
    $GLOBALS['dirs'][$sid] = $root . '/' . $sid;
    mkdir($GLOBALS['dirs'][$sid] . '/inbox', 0777, true);
}
$GLOBALS['state'] = [];
$GLOBALS['sid'] = 1;
$GLOBALS['runs'] = [];
// of lib/rotation.php
const PACKAGE_MAPS_MAX = 16;
const PACKAGE_FILES_MAX = 768;
function rotation_duplicate(array $review): string { return ''; }
function registered_servers(): array { return [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS'], 3 => ['name' => 'Third'], 4 => ['name' => 'Fourth']]; }
function rotation_dir(int $sid): ?string { return $GLOBALS['dirs'][$sid] ?? null; }
function site_state_path(string $f): string { return $f; }
function read_json_file(string $p, $d = [], int $depth = 8): array { return $GLOBALS['state'][$p] ?? $d; }
function rotation_policy(int $sid): array
{
    return ($GLOBALS['state']['map-uploads-' . $sid . '.json'] ?? []) + ['group' => 'off', 'count' => 3, 'period' => 1, 'unit' => 'hours', 'size' => 12, 'daily' => 32];
}
// the visitor is an admin: every group but "off" lets him send
function rotation_can_upload(array $policy): bool { return !empty($GLOBALS['guest']) ? false : in_array($policy['group'], ['admins', 'members', 'all'], true); }
function is_admin(): bool { return empty($GLOBALS['guest']); }
function player_rating_identity(): ?string { return !empty($GLOBALS['guest']) ? null : 'steam:1'; }
function player_signin_url(): string { return '?p=signin'; }
function captcha_for(string $form): ?array { return null; }
function t(string $k, ...$a): string { return $a ? $k . '(' . implode('|', $a) . ')' : $k; }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function url(array $p = []): string { return '?' . http_build_query($p); }
function site_icon(string $k): string { return ''; }
function get_int(string $k, int $d = 0): int { return $d; }
function rot_label(string $en, string $pl): string { return $en; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="x">'; }
function local_challenge(string $run): string { $GLOBALS['runs'][] = $run; return 'n' . count($GLOBALS['runs']); }
function server_id(): int { return $GLOBALS['sid']; }
function count_label(int $n, string $a, string $b, string $c, string $d, string $e): string { return $n . ' ' . ($n === 1 ? $a : $b); }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}
function form(array $sids): string
{
    ob_start();
    rotation_upload_form($sids);
    return (string) ob_get_clean();
}
function share(array $ids): void { $GLOBALS['state']['map-files.json'] = ['shared' => $ids]; }
function policy(int $sid, string $group, int $size = 12): void { $GLOBALS['state']['map-uploads-' . $sid . '.json'] = ['group' => $group, 'size' => $size]; }
// the options of the choice of the target, without what the script reads of them
function options(string $html): string { return (string) preg_replace('/ data-(?:max|limit)="[^"]*"/', '', $html); }

try {
    // Climb (1) and RSCS (2) share their map files, Third (3) has its own, Fourth (4) has no rotation
    share([2, 1]);
    check(map_files_upload_target(1) === 1 && map_files_upload_target(2) === 1 && map_files_upload_target(3) === 3, 'a shared server sends to the lead, the others to themselves');
    check(map_files_members(1) === [2] && map_files_members(2) === [] && map_files_members(3) === [], 'the lead\'s other shared servers');
    check(map_files_upload_targets([2]) === [1 => [2]], 'the page of RSCS sends to Climb');
    check(map_files_upload_targets([3, 1, 2]) === [1 => [1, 2], 3 => [3]], 'the view of all servers: Climb for both shared ones, Third for itself');
    check(map_files_upload_targets([4]) === [], 'a server without the folder of its rotation takes no package');
    share([2, 3]);
    check(map_files_upload_target(3) === 2 && map_files_upload_target(1) === 1, 'the lead is the lowest ID of the shared servers, not server 1');
    share([2]);
    check(map_files_upload_target(2) === 2 && map_files_members(2) === [], 'one shared server alone shares nothing');

    // the form: Climb takes packages from admins, RSCS from nobody (its own policy, the default)
    share([1, 2]);
    policy(1, 'admins');
    $html = form([2]);
    check($html !== '' && str_contains($html, 'name="to" value="1"'), 'the page of RSCS has the form, and it sends to Climb (the case of the review: no form before)');
    check(str_contains($html, 'up_shared_note(Climb + RSCS|Climb)'), 'the form says where the package goes and that the files are shared');
    check(end($GLOBALS['runs']) === 'upload:1', 'its image code is made for the server that takes the package');
    check(str_contains($html, 'action="?p=maplist"'), 'it posts to the page\'s own address (its servers)');
    $html = form([1, 2, 3]);
    check(str_contains($html, 'name="to" value="1"') && !str_contains($html, '<select name="to"'), 'all servers, Third closed: one target, no choice');
    policy(3, 'members');
    $html = form([1, 2, 3]);
    check(str_contains(options($html), '<select name="to" required><option value="1">Climb + RSCS</option><option value="3">Third</option></select>'),
        'all servers, Third open too: a choice of the targets, the shared servers as one');
    policy(3, 'members', 1);
    $most = rotation_upload_byte_limit(rotation_policy(1));
    $words = $most % 1048576 === 0 ? $most / 1048576 . ' MiB' : rotation_size($most);
    $html = form([1, 2, 3]);
    check(str_contains($html, '<option value="1" data-max="' . $most . '" data-limit="One ZIP up to ' . $words . '">Climb + RSCS · ' . $words . '</option>'
        . '<option value="3" data-max="1048576" data-limit="One ZIP up to 1 MiB">Third · 1 MiB</option>'), 'two limits: each target says its own, and the script gets both');
    check(str_contains($html, '<span data-file-size>One ZIP up to ' . $words . '</span>') && str_contains($html, '<span>ZIP</span>'), 'the field starts with the limit of the first target');
    check(str_contains(form([1]), '<span>ZIP · ' . $words . '</span>'), 'one target: its limit stands in the head of the form');
    policy(3, 'members');
    policy(1, 'off');
    policy(2, 'admins');
    check(form([2]) === '', 'the lead\'s policy decides for the shared servers (RSCS\'s own "admins" opens nothing)');
    share([]);
    $html = form([2]);
    check(str_contains($html, 'name="to" value="2"') && !str_contains($html, 'up_shared_note'), 'own files again: RSCS takes its packages itself');
    check(form([4]) === '', 'no rotation, no form');

    // a guest reads that signing in opens the form only where it does
    $GLOBALS['guest'] = true;
    policy(3, 'members');
    check(str_contains(form([3]), 'href="?p=signin"') && !str_contains(form([3]), '<form'), 'signed-in players may send: a guest gets the way to sign in');
    policy(3, 'admins');
    check(form([3]) === '', 'only admins may send: a guest reads nothing');
    policy(3, 'off');
    check(form([3]) === '', 'nobody may send: a guest reads nothing');
    check(form([4]) === '', 'no rotation: a guest reads nothing');
    policy(3, 'members');
    $GLOBALS['guest'] = false;

    // two targets, the first closed to the visitor: the code of the form is made for the second, and that is the server
    // the page checks it against (pages/maplist.php)
    share([]);
    policy(1, 'off');
    policy(2, 'members');
    policy(3, 'members');
    $GLOBALS['runs'] = [];
    check(form([1, 2, 3]) !== '' && $GLOBALS['runs'] === ['upload:' . array_key_first(rotation_upload_targets([1, 2, 3]))], 'the form and the check start from the same server');
    check(array_keys(rotation_upload_targets([1, 2, 3])) === [2, 3], 'the servers this visitor may send to');
    policy(1, 'admins');

    // the receipt of a package sent from the page of RSCS is held by Climb, and found from the pages that send there
    share([1, 2]);
    $id = str_repeat('ab', 16);
    $_SESSION['map_receipts'] = [$id => ['server' => 1, 'until' => time() + 60]];
    check(rotation_receipt_server([2], $id) === 1 && rotation_receipt_server([1, 2], $id) === 1, 'the receipt shows on the page of RSCS and on all servers');
    check(rotation_receipt_server([3], $id) === null, 'not on the page of a server that sends elsewhere');
    $_SESSION['map_receipts'][$id]['until'] = time() - 1;
    check(rotation_receipt_server([2], $id) === null, 'an old receipt is gone');

    // the admin's pages of RSCS point to Climb; Climb's say nothing
    check(str_contains(rotation_lead_note(2, 'submissions'), 'up_lead_queue(Climb)') && str_contains(rotation_lead_note(2, 'submissions'), 'a=submissions&amp;s=1'),
        'Map submissions of RSCS: the packages wait in Climb\'s, with a link');
    check(str_contains(rotation_lead_note(2, 'maplist', '#upload-policy'), 'up_lead_policy(Climb)'), 'the upload policy of RSCS: Climb\'s applies');
    check(rotation_lead_note(1, 'submissions') === '' && rotation_lead_note(3, 'maplist') === '', 'no note on the lead or an unshared server');

    // the approval of a package on Climb: RSCS ticked by itself, Third not
    $review = ['id' => str_repeat('c', 32), 'status' => 'pending', 'maps' => [['name' => 'ctf_Test', 'files' => [], 'width' => 10, 'height' => 8, 'polygons' => 4, 'assets' => []]]];
    $card = static function (int $sid) use ($review): string {
        $GLOBALS['sid'] = $sid;
        ob_start();
        rotation_review_card($review, '', [], array_diff_key([1 => 'Climb', 2 => 'RSCS', 3 => 'Third'], [$sid => true]));
        return (string) ob_get_clean();
    };
    $html = $card(1);
    check(str_contains($html, 'name="servers[]" value="2" checked> RSCS') && str_contains($html, 'name="servers[]" value="3"> Third'), 'on Climb: RSCS ticked (shared files), Third not');
    check(str_contains($html, 'up_shared_tick'), 'and the card says why');
    $html = $card(3);
    check(!preg_match('/name="servers\[\]" value="\d+" checked/', $html) && !str_contains($html, 'up_shared_tick'), 'on a server that is not a lead: no server ticked');
    echo "Upload targets OK\n";
} finally {
    foreach ([1, 2, 3] as $sid) {
        @rmdir($GLOBALS['dirs'][$sid] . '/inbox');
        @rmdir($GLOBALS['dirs'][$sid]);
    }
    @rmdir($root);
}
