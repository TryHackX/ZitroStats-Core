<?php
// php tests/website/package_removal.php: an accepted map package leaves the list of Admin -> Map submissions, or its maps
// leave the server, all of them or one (pages/map-packages.php, lib/rotation.php). The removal goes to every server that got
// a copy of the package, to the lead of shared map files last, and not while one of the maps is played; the page tells it by
// the answer of the game host. The exchanges are folders in the temporary directory; the files themselves are the worker's
// (map_rotation_test.py).
declare(strict_types=1);
require __DIR__ . '/common.inc';
const ZS_ROOT = __DIR__ . '/../../website';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/rotation.php';
require __DIR__ . '/../../website/lib/uploads.php';
require __DIR__ . '/../../website/pages/map-packages.php';
require __DIR__ . '/../../website/pages/maplist.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/zs-removal-' . bin2hex(random_bytes(6));
foreach ([1, 2, 3] as $sid) foreach (['inbox', 'jobs', 'reviews', 'removed'] as $folder) mkdir("$root/$sid/$folder", 0777, true);
mkdir("$root/data");
[$played, $mates] = [[], [2]];     // the maps played now, the servers that share the files of 1
function cfg(string $key, $default = null)
{
    return match ($key) {
        'servers' => [1 => 'Climb', 2 => 'RSCS', 3 => 'Third'],
        'rotation_dirs' => array_map(static fn(int $sid): string => $GLOBALS['root'] . '/' . $sid, [1 => 1, 2 => 2, 3 => 3]),
        default => $default,
    };
}
function registered_servers(): array { return [1 => ['name' => 'Climb'], 2 => ['name' => 'RSCS'], 3 => ['name' => 'Third']]; }
function site_state_path(string $file): string { return $GLOBALS['root'] . '/data/' . $file; }
function write_site_file(string $name, string $data): void { file_put_contents(site_state_path($name), $data); }
function read_json_file(string $path, array $default = [], int $depth = 64): array { return is_file($path) ? json_decode((string) file_get_contents($path), true, $depth, JSON_THROW_ON_ERROR) : $default; }
function map_files_members(int $sid): array { return $sid === 1 ? $GLOBALS['mates'] : []; }
function server_live_map(int $sid): string { return $GLOBALS['played'][$sid] ?? ''; }
function admin_name(): string { return 'Admin'; }
function mod_may(string $right): bool { return true; }
function is_admin(): bool { return true; }
function site_icon(string $key): string { return ''; }
function all_servers_view(): bool { return false; }
function csrf_field(): string { return ''; }
function admin_reauth_guard(bool $required = true, string $for = ''): string { return '<password>'; }
function registered_map_names(int $sid, array $names): array { return []; }
function community_ready(): bool { return false; }
$GLOBALS['ZS_LANG'] = 'pl';
$put = static fn(int $sid, array $review) => file_put_contents(rotation_dir($sid) . '/reviews/' . $review['id'] . '.json', json_encode($review));
$jobs = static function (int $sid): array {
    return array_map(static fn(string $f): array => json_decode((string) file_get_contents($f), true), glob(rotation_dir($sid) . '/inbox/*.json'));
};
$page = static function (int $view): string {
    ob_start();
    rotation_admin_reviews(rotation_dir(server_id()), '<fields>', $view, ['p' => 'admin', 'a' => 'submissions', 's' => server_id()], false);
    return (string) ob_get_clean();
};
$fails = static function (callable $what): string {
    try { $what(); } catch (DomainException $e) { return $e->getMessage(); }
    return '';
};
$map = static fn(string $name): array => ['name' => $name, 'files' => ["maps/$name.pms", 'textures/own.png'], 'assets' => ['textures/own.png'], 'missing' => [], 'conflicts' => []];
$files = static fn(string ...$names): array => array_fill_keys(array_map(static fn(string $n): string => "maps/$n.pms", $names), ['bytes' => 9, 'sha256' => str_repeat('a', 64)]);
$ref = str_repeat('a1', 16);
$package = ['id' => $ref, 'status' => 'approved', 'maps' => [$map('One'), $map('Two'), $map('Left')], 'files' => $files('One', 'Two', 'Left'), 'changes' => ['maps/One.pms', 'maps/Two.pms'],
    'decisions' => ['One' => 'rotation', 'Two' => 'files', 'Left' => 'skip'], 'bytes' => 27];

// ---- whose copies go too
$put(1, $package);
$copy = ['origin' => 1, 'files' => array_reverse($package['files'], true)] + $package;
$put(2, ['id' => str_repeat('b2', 16)] + $copy);
$put(3, ['id' => str_repeat('c3', 16)] + $copy);
$put(3, ['id' => str_repeat('d4', 16), 'origin' => 2] + $copy);
$put(3, ['id' => str_repeat('e5', 16), 'files' => $files('One')] + $copy);
$put(3, ['id' => str_repeat('f6', 16), 'status' => 'removed', 'removed' => []] + $copy);
// (another package, of server 2: on 3 one of its two maps is left)
$pair = ['id' => str_repeat('77', 16), 'maps' => [$map('Up'), $map('Down')], 'files' => $files('Up', 'Down'), 'decisions' => ['Up' => 'rotation', 'Down' => 'files']] + $package;
$put(2, $pair);
$put(3, ['id' => str_repeat('88', 16), 'origin' => 2, 'decisions' => ['Up' => 'removed', 'Down' => 'files']] + $pair);
$both = ['One', 'Two'];
same([2 => [str_repeat('b2', 16)], 3 => [str_repeat('c3', 16)]], rotation_package_elsewhere(1, $package, $both), 'the copies: sent from here, with the same files, still accepted');
same([[], [3 => [str_repeat('88', 16)]]], [rotation_package_elsewhere(2, $pair, ['Up']), rotation_package_elsewhere(2, $pair, ['Up', 'Down'])], 'and only where one of the maps is');
same([$both, ['Down']], [rotation_package_installed($package), rotation_package_installed(['decisions' => ['Up' => 'removed', 'Down' => 'files']] + $pair)], 'its maps are those that were let in and are there');
same([[], [], []], [rotation_package_installed(['status' => 'rejected'] + $package), rotation_package_installed(array_diff_key($package, ['changes' => 1])),
    rotation_package_installed(['decisions' => []] + $package)], 'a package that brought nothing, or does not say what, has none');

// ---- the card of an accepted package
$html = $page(1);
check(str_contains($html, 'value="shelve"') && str_contains($html, '<password><button class="bad" name="action" value="uninstall">') && str_contains($html, 'Mapy: One, Two.')
    && str_contains($html, 'Tak samo na: RSCS, Third') && !str_contains($html, 'all=2'), 'two buttons, the second with the password and the names of the maps and servers');
$own = static fn(string $html): array => preg_match_all('~class="package-map-remove".*?name="map" value="(\w+)"><password><button class="ghost" name="action" value="uninstall">~s', $html, $m) ? $m[1] : [];
same($both, $own($html), 'and each map that was let in has a button of its own, with the password');
$_GET['s'] = 2;
check(str_contains($page(1), 'Na serwerze Climb nic się nie zmieni.'), 'the card of a copy says where nothing changes');
$_GET['s'] = 3;
$html = $page(1);
check(str_contains($html, 'Usuń razem z mapą<') && str_contains($html, 'Mapa Down zniknie') && !in_array('Down', $own($html), true) && str_contains($html, '>Usunięta<'), 'a package with one map left: one button for both');
$_GET['s'] = 1;

// ---- off the list and back
rotation_shelve(1, rotation_review_index(rotation_dir(1)), $ref, true);
check(!str_contains($page(1), 'package-review"') && str_contains($page(0), 'all=2') && str_contains($page(2), 'value="unshelve"') && str_contains($page(2), 'value="uninstall"'), 'taken off the list: on its own page');
rotation_shelve(1, rotation_review_index(rotation_dir(1)), $ref, false);
check(str_contains($page(1), 'value="shelve"') && !str_contains($page(1), 'all=2'), 'and back');
write_site_file('map-packages-shelf-1.json', json_encode([str_repeat('9', 32) => 5]));
rotation_shelve(1, rotation_review_index(rotation_dir(1)), $ref, true);
same([$ref], array_keys(rotation_shelf(1)), 'a package that is gone is forgotten');

// ---- the removal
$played = [3 => 'TWO'];
same('Na mapie TWO trwa teraz gra (serwer Third). Spróbuj ponownie po zmianie mapy.', $fails(static fn() => rotation_package_uninstall(rotation_dir(1), 1, $ref)), 'not while a map is played');
same([0, 0, 0], array_map(static fn(int $s): int => count($jobs($s)), [1, 2, 3]), 'then nothing is sent');
$played = [];
$id = rotation_package_uninstall(rotation_dir(1), 1, $ref);
[$first, $second, $third] = [$jobs(1)[0], $jobs(2)[0], $jobs(3)[0]];
same(['uninstall', $ref, [[2, $second['id']]], $id], [$first['action'], $first['ref'], $first['after'], $first['id']], 'here after the server with shared files, not after the other one');
same([['uninstall', str_repeat('b2', 16), $both], ['uninstall', str_repeat('c3', 16), $both]], [[$second['action'], $second['ref'], $second['maps']], [$third['action'], $third['ref'], $third['maps']]],
    'the copies by their own numbers');
check($fails(static fn() => rotation_package_uninstall(rotation_dir(1), 1, $ref)) !== '' && count($jobs(1)) === 1, 'once is enough');
check(str_contains($page(2), 'Trwa usuwanie') && !str_contains($page(2), 'value="uninstall"'), 'meanwhile the card says so, without buttons');
foreach (['zz', str_repeat('0', 32)] as $wrong) check($fails(static fn() => rotation_package_uninstall(rotation_dir(1), 1, $wrong)) !== '', 'no such package');
foreach (['Left', 'one', 'Nobody'] as $wrong) check($fails(static fn() => rotation_package_uninstall(rotation_dir(1), 1, $ref, $wrong)) !== '', 'no such map of the package');
$log = static fn(int $sid): string => rotation_log_text(rotation_log_entries($sid)[0]);
same('usunięcie paczki razem z mapami: One, Two · także z serwera RSCS, Third · czeka na serwer gry', $log(1), 'the history while it waits');

// one map: only where it is
$played = [2 => 'Down', 3 => 'Up'];
$id = rotation_package_uninstall(rotation_dir(2), 2, $pair['id'], 'Up');
$one = array_values(array_filter($jobs(2), static fn(array $j): bool => $j['id'] === $id))[0];
same([['Up'], $pair['id'], false, 1], [$one['maps'], $one['ref'], isset($one['after']), count($jobs(3))], 'one map goes while another is played, and only from the servers that have it');
same('usunięcie mapy Up z paczki · czeka na serwer gry', $log(2), 'the history of one map');
unlink(rotation_dir(2) . '/inbox/' . $id . '.json');
$played = [];

// ---- when the game hosts have done it
$done = static function (int $sid, array $job, array $answer) use ($put): void {
    unlink(rotation_dir($sid) . '/inbox/' . $job['id'] . '.json');
    file_put_contents(rotation_dir($sid) . '/jobs/' . $job['id'] . '.json', json_encode(['action' => 'uninstall'] + $answer));
};
$done(1, $first, ['status' => 'ok', 'removed' => ['One'], 'back' => ['Two'], 'kept' => []]);
$done(2, $second, ['status' => 'ok', 'removed' => [], 'back' => [], 'kept' => ['One']]);
$done(3, $third, ['status' => 'error', 'message' => 'Rotation must contain 1 to 20000 maps']);
same('usunięcie paczki razem z mapami: One, Two · także z serwera RSCS, Third · usunięto: One; wróciła wcześniejsza wersja: Two', $log(1), 'what went and what came back');
same('usunięcie paczki razem z mapami: One, Two · zlecone na serwerze Climb · zostały na serwerze: One', rotation_log_text(rotation_log_entries(2)[1]), 'what stayed');
check(str_ends_with($log(3), '· odmowa: Maplista musi mieć od 1 do 20000 map'), 'why a server refused');
$gone = ['status' => 'removed', 'decisions' => ['One' => 'removed', 'Two' => 'back', 'Left' => 'skip'],
    'removed' => ['maps' => $both, 'files' => ['maps/One.pms'], 'kept' => ['textures/own.png' => 'map', 'textures/other.png' => 'shared']]] + $package;
$put(1, $gone);
file_put_contents(rotation_dir(1) . '/removed/' . $ref . '.zip', 'PK');
clearstatcache();
touch(rotation_dir(1) . '/reviews', time() + 5);     // (the index is kept by the time of the folder)
$html = $page(2);
check(str_contains($html, 'Usunięto z serwera') && str_contains($html, '>Usunięta<') && str_contains($html, '>Wróciła wcześniejsza wersja<') && str_contains($html, '>Odrzucona<')
    && str_contains($html, 'textures/own.png – używa go inna mapa') && str_contains($html, 'textures/other.png – ma go inny serwer') && str_contains($html, 'removed=' . $ref)
    && !str_contains($html, 'name="action"'), 'a removed package: what became of each map and file, and its archive');
unlink(rotation_dir(1) . '/removed/' . $ref . '.zip');
check(!str_contains($page(2), 'removed=' . $ref), 'no archive any more, no link');
check(!str_contains($page(1), 'package-review"'), 'it is not on the list');
same([['One', 'removed'], ['Two', 'removed'], ['Left', 'rejected']], upload_review_maps($gone), 'the sender sees it on their list');
same(3, upload_refused_maps(upload_review_maps($gone)), 'where it can be tidied away; the public profile leaves it out');
same([['Up', 'removed'], ['Down', 'files']], upload_review_maps(['decisions' => ['Up' => 'removed', 'Down' => 'files']] + $pair), 'also one map of a package');
same('Usunięto z serwera', rotation_receipt_status(rotation_dir(1), $ref)['label'], 'the receipt says it too');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
rmdir($root);
echo "OK\n";
