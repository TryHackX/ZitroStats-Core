<?php
// php tests/website/rotation_index.php: the short list of a rotation's maps says what its whole catalog says, follows the
// file, never keeps an empty catalog; the page of a map whose file is here does not read the catalog at all.
declare(strict_types=1);
require __DIR__ . '/common.inc';
if (extension_loaded('apcu')) {
    fwrite(STDERR, "skipped: this PHP has APCu, the test brings its own\n");
    exit(2);
}
$GLOBALS['apcu'] = [];
function apcu_enabled(): bool { return true; }
function apcu_fetch(string $key) { return $GLOBALS['apcu'][$key] ?? false; }
function apcu_store(string $key, $value, int $ttl = 0): bool { $GLOBALS['apcu'][$key] = $value; return true; }

$site = realpath(__DIR__ . '/../../website');
define('ZS_ROOT', $site);
$dir = sys_get_temp_dir() . '/zs-rotation-' . getmypid();
foreach (['', '/inbox', '/maps'] as $sub) @mkdir($dir . $sub, 0700, true);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*/*') as $f) @unlink($f);
    foreach (glob($dir . '/*') as $f) is_dir($f) ? @rmdir($f) : @unlink($f);
    @rmdir($dir);
});
$GLOBALS['ZS_CFG'] = ['servers' => array_fill_keys(range(1, 8), 'Server'), 'server_registry_file' => $dir . '/none.json'];
$GLOBALS['ZS_CFG']['rotation_dirs'] = array_fill_keys(range(1, 8), $dir);
$GLOBALS['reads'] = 0;
function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }
// as lib/bootstrap.php, counted
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    if (basename($path) === 'catalog.json') ++$GLOBALS['reads'];
    $value = is_file($path) ? json_decode((string) file_get_contents($path), true, $depth) : null;
    return is_array($value) ? $value : $default;
}
function lang(): string { return 'en'; }
function t(string $k, ...$a): string { return $k; }
function site_icon(string $k): string { return ''; }
function map_zip_html(string $href, string $map, bool $short = false): string { return $href; }
function is_admin(): bool { return false; }
function community_ready(): bool { return true; }
function community_viewer(): ?array { return null; }
function allmaps_visible(int $sid): bool { return false; }
function asset_name_ok(string $n): bool { return true; }
function asset_find(string $kind, string $name, ?int $sid = null): ?string { $f = $GLOBALS['mapdir'] . '/' . $name; return is_file($f) ? $f : null; }
require $site . '/lib/util.php';
require $site . '/lib/servers.php';
require $site . '/lib/rotation.php';
require $site . '/lib/requests.php';
// the one function of the pages under test
$src = aft_source($site . '/pages/map.php');
$from = strpos($src, 'function map_file_source(');
eval(substr($src, $from, strpos($src, "\n}\n", $from) + 3 - $from));

$GLOBALS['mapdir'] = $dir . '/maps';
file_put_contents($dir . '/maps/ctf_Here.pms', 'x');
$put = static function (?array $catalog, int $age) use ($dir): void {
    file_put_contents($dir . '/catalog.json', $catalog === null ? '{"rows": [{"na' : json_encode($catalog));
    touch($dir . '/catalog.json', time() - $age);
    clearstatcache();
};
$put(['revision' => 'r1', 'rows' => [['name' => 'ctf_Żabka', 'members' => ['a.pms']], ['name' => 'ctf_Bare', 'members' => []], 'no row', ['members' => ['x']],
    ['name' => 'ctf_Here', 'members' => ['b.pms'], 'bytes' => 5], ['name' => '1234', 'members' => ['c.pms']]]], 100);

// each server number stands for one request: the functions remember their answer until it ends
same(['r1', 4, 6], [rotation_index(1)['revision'], count(rotation_index(1)['maps']), rotation_index(1)['count']], 'the revision, the maps and the lines of the catalog');
check(rotation_ready(1) && rotation_has(1, 'CTF_ŻABKA') && rotation_has(1, '1234') && !rotation_has(1, 'ctf_Zabka'), 'maps are found whatever the letter case');
same('ctf_Żabka', rotation_map_name(1, 'ctf_żabka'), 'the name as the rotation writes it');
check(str_contains(rotation_map_link(1, 'ctf_żabka'), rawurlencode('ctf_Żabka')) && rotation_map_link(1, 'ctf_Bare') === '' && rotation_map_link(1, 'ctf_None') === '',
    'the ZIP only of a map whose files the server has');
same(1, $GLOBALS['reads'], 'the catalog was read once');
rotation_index(2);
same(1, $GLOBALS['reads'], 'the next request does not read it');
$src = map_file_source(3, 'ctf_here', false);
same(['ctf_Here', true, null], [$src['name'], $src['listed'], $src['row']], 'a map with its file here');
same(1, $GLOBALS['reads'], 'its page does not read the catalog');
$src = map_file_source(3, 'ctf_żabka', false);
same(['ctf_Żabka', null, ['a.pms']], [$src['name'], $src['file'], $src['row']['members']], 'a map without its file here has the row of the catalog');
same(null, map_file_source(3, 'ctf_None', false), 'an unknown map');
$here = static fn(): array => array_map(static fn(string $map): bool => map_file_here(3, $map), ['ctf_Here', 'ctf_żabka', 'ctf_Bare', 'ctf_None']);
same([true, false, false, false], $here(), 'the maps the website can show: the ones in the game folder');
touch($dir . '/rotation.zip');
clearstatcache();
same([true, true, false, false], $here(), 'and the ones in the archive of the game host');
unlink($dir . '/rotation.zip');
// what waits in the inbox for one map: the newest job of it, a removal with the end of its undo while the game host has not taken it
$job = static function (string $id, array $job, string $as = 'json', int $age = 0) use ($dir): void {
    file_put_contents($file = $dir . '/inbox/' . str_repeat($id, 32) . '.' . $as, json_encode($job));
    touch($file, time() - $age);
    clearstatcache();
};
same(null, rotation_waiting($dir, 'ctf_Here'), 'nothing waits');
$job('a', ['action' => 'add', 'name' => 'ctf_Other']);
$job('b', ['action' => 'replace', 'names' => ['ctf_Here']]);
same(null, rotation_waiting($dir, 'ctf_Here'), 'neither another map nor a whole list');
$job('c', ['action' => 'add', 'name' => 'ctf_HERE'], 'json', 60);
$job('d', ['action' => 'remove', 'name' => 'ctf_Here', 'not_before' => 99], 'json', 5);
same([str_repeat('d', 32), 'remove', 99], array_values((array) rotation_waiting($dir, 'ctf_here')), 'the newest one, with its undo');
rename($dir . '/inbox/' . str_repeat('d', 32) . '.json', $dir . '/inbox/' . str_repeat('d', 32) . '.work');
same(0, rotation_waiting($dir, 'ctf_here')['until'], 'taken by the game host: too late');
array_map('unlink', glob($dir . '/inbox/*'));

$put(['revision' => 'r2', 'rows' => [['name' => 'ctf_New', 'members' => ['n.pms']]]], 50);
check(rotation_has(4, 'ctf_New') && !rotation_has(4, 'ctf_Here') && rotation_index(4)['revision'] === 'r2', 'another file is read at once');
$kept = count($GLOBALS['apcu']);
$put(null, 40);
check(!rotation_ready(5) && rotation_index(5)['maps'] === [], 'a catalog cut short decides nothing');
$put(['revision' => 'r3', 'rows' => []], 30);
check(!rotation_ready(6), 'an empty one neither');
same($kept, count($GLOBALS['apcu']), 'and neither is kept');
unlink($dir . '/catalog.json');
clearstatcache();
check(!rotation_ready(7) && rotation_map_link(7, 'ctf_New') === '', 'no catalog at all');
echo "The short list of the rotation OK\n";
