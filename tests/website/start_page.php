<?php
// php tests/website/start_page.php: "Start here" shows the address, what climbing is and the first maps of the public list
// the admin chose; without the list only the text, without a climb server nothing.
declare(strict_types=1);
require __DIR__ . '/common.inc';
final class Redirected extends RuntimeException {}
$file = tempnam(sys_get_temp_dir(), 'zs');
register_shutdown_function(static fn() => @unlink($file));
$GLOBALS['ZS_CFG'] = ['servers' => [1 => 'Fights'], 'server_modes' => [1 => 'rscs'], 'server_registry_file' => $file];
file_put_contents($file, json_encode(($argv[1] ?? '') === 'fights' ? [] : [2 => ['name' => 'Climb', 'mode' => 'climb', 'address' => '203.0.113.5:23073'], 3 => ['name' => 'Other', 'mode' => 'mixed']]));
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
function read_json_file(string $path, array $default = [], int $depth = 64): array { return json_decode((string) @file_get_contents($path), true) ?: $default; }
function cfg(string $key, $default = null) { return $key === 'servers' ? array_map(static fn(array $s): string => $s['name'], registered_servers()) : $default; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return true; }
function site_icon(string $k): string { return ''; }
function page_head(string $title, string $active = '', string $description = '', array $canonical = [], string $map = ''): void { echo "<head>$title|$description</head>"; }
function page_foot(): void { echo '<foot>'; }
function page_error(int $code, string $text): void { echo "error $code"; }
function climb_ready(): bool { return true; }
function community_ready(): bool { return true; }
function community_set(string $key) { return $GLOBALS['set'][$key] ?? true; }
function allmaps_downloads_allowed(int $sid): bool { return $GLOBALS['zip']; }
function map_thumb_preview(string $map, string $size): string { return ''; }
// one list of 13 maps, climbed in one of them
function row(string $sql, array $args = []): ?array { return str_contains($sql, 'zs_web_lists') && $args === [7] ? $GLOBALS['list'] : null; }
function rows(string $sql, array $args = []): array
{
    if (str_contains($sql, 'zs_web_list_items')) return array_map(static fn(int $i): array => ['target' => "map$i", 'name' => "Map$i<b>", 'created' => $i], range(1, 13));
    if (str_contains($sql, 'FROM zs_climb_maps')) return [['map_name' => 'map2<B>', 'kind' => 'normal', 'tier_used' => 1, 'runs' => 5, 'finishes' => 2, 'pure_wr_ticks' => 600, 'pure_wr_id' => 9]];
    return [];
}
function val(string $sql, array $args = []) { return null; }
require ZS_ROOT . '/lib/util.php';
require ZS_ROOT . '/lib/lang.php';
require ZS_ROOT . '/lib/servers.php';
require ZS_ROOT . '/lib/server_live.php';
require ZS_ROOT . '/lib/lists.php';
require ZS_ROOT . '/lib/map_parts.php';
require ZS_ROOT . '/pages/start.php';
$GLOBALS['ZS_LANG'] = 'en';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$page = static function (string $s, int $chosen, array $list = [], bool $zip = true): string {
    $_GET = ['s' => $s];
    $GLOBALS['set'] = ['start_list' => $chosen];
    $GLOBALS['zip'] = $zip;
    $GLOBALS['list'] = $list + ['id' => 7, 'server_id' => 2, 'title' => 'Easy', 'visibility' => 'public', 'state' => 'ok', 'owner_hex' => 'AA'];
    ob_start();
    page_start();
    return (string) ob_get_clean();
};
if (($argv[1] ?? '') === 'fights') {
    same(['error 404', null, ''], [$page('1', 7), start_server(), start_link(1)], 'without a climb server there is no such page and no link to it');
    exit(0);
}
// the servers are read once: the case without a climb server is a process of its own
exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off ' . escapeshellarg(__FILE__) . ' fights 2>&1', $out, $code);
same(0, $code, 'a website of fights only: ' . implode(' ', $out));

$html = $page('2', 7);
check(str_contains($html, 'data-copy-text="203.0.113.5:23073"') && str_contains($html, 'store.steampowered.com/app/638490/'), 'the game and the address');
check(str_contains($html, '!mode save') && substr_count($html, 'class="mode"') === 3, 'the three modes');
preg_match_all('/class="mc-name"><a [^>]*>([^<]*)</', $html, $m);
// a climbed map has the name of its row, the others the one in the list
same(array_map(static fn(int $i): string => "map$i&lt;b&gt;", range(1, 12)), array_map('strtolower', $m[1]), 'the first twelve maps, in the order of the list');
check(str_contains($html, '0:10.000') && str_contains($html, 'download=zip'), 'the record of a climbed map and the ZIP of the list');
check(!str_contains($page('2', 7, [], false), 'download=zip'), 'no ZIP where maps are not given away');
foreach ([['no list chosen', 0, []], ['a private list', 7, ['visibility' => 'private']], ['a hidden list', 7, ['state' => 'hidden']], ['a list of a server of fights', 7, ['server_id' => 1]]] as [$what, $chosen, $list]) {
    $html = $page('2', $chosen, $list);
    check(str_contains($html, '!mode save') && !str_contains($html, 'mapcard'), "$what: only the text");
    check(str_contains($html, 'kind=normal&amp;sort=easy'), "$what: and the way to the easiest maps");
}
check(!str_contains($page('2', 7), '<b>'), 'the names of the maps are escaped');
$html = $page('3', 7, ['server_id' => 3]);
check(str_contains($html, 'find the server Other on the list') && !str_contains($html, 'data-copy-text'), 'a server without an address is found by its name');
same([' <a href="/index.php?s=2&amp;p=start">First time here? Start here</a>', ''], [start_link(2), start_link(1)], 'the link to it stands on climb servers');
echo "The page \"Start here\" OK\n";
