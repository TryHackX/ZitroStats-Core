<?php
// php tests/website/lists_page.php: the page Lists begins with the map list each server plays now (lib/lists.php
// lists_rotation_cards), by itself: on the first page alone, in a search only when it matches, never among one member's lists; a
// server without a rotation folder, or with a catalog that cannot be read, has none.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
foreach (['assets', 'thumb', 'pms', 'zipstream', 'allmaps', 'list_names'] as $lib) require ZS_ROOT . '/lib/' . $lib . '.php';
require ZS_ROOT . '/pages/lists.php';
function page_title(string $h1, string $tools = ''): string { return $h1 . $tools; }
function page_head(string $title, string $active = '', string $description = ''): void {}
function page_foot(): void {}
function page_error(int $code, string $text): void { echo "error $code"; }
function player_signin_url(): string { return 'signin'; }

$dir = sys_get_temp_dir() . '/zs-lists-' . getmypid();
foreach (['1/inbox', '3/inbox'] as $sub) mkdir("$dir/$sub", 0700, true);
register_shutdown_function(static function () use ($dir): void {
    foreach ([1, 3] as $sid) {
        array_map('unlink', array_filter(glob("$dir/$sid/*"), 'is_file'));
        rmdir("$dir/$sid/inbox");
        rmdir("$dir/$sid");
    }
    rmdir($dir);
});
// a map stands twice in the rotation of Climb; Fights has no folder, the catalog of Quiet is not one
file_put_contents("$dir/1/catalog.json", json_encode(['revision' => 'r', 'archive_id' => 'a', 'rows' => array_map(static fn(string $name): array => ['name' => $name, 'members' => ["maps/$name.pms"]], ['Map_a', 'Map_b', 'Map_a'])]));
file_put_contents("$dir/1/rotation.zip", str_repeat('x', 3 << 20));
file_put_contents("$dir/3/catalog.json", '{"rows": 5}');
$GLOBALS['cfg'] = ['rotation_dirs' => [1 => "$dir/1", 3 => "$dir/3"]];

moderation_site('guest', ['lists' => true]);
$page = static function (array $get, int $sid = 1): array {
    $_GET = ['s' => (string) $sid, 'p' => 'lists'] + $get;
    ob_start();
    page_lists();
    $html = (string) ob_get_clean();
    preg_match('/ml-count-line">([^<]*)</', $html, $found);
    preg_match_all('~<h3 class="ml-card-title"><a href="[^"]*">([^<]*)</a>~', $html, $titles);
    return [$found[1] ?? '', $titles[1], preg_match('~<section class="card"><p class="dim">([^<]*)~', $html, $note) ? $note[1] : '', $html];
};
$now = 'Climb: current map list';

[$found, $titles, $note, $html] = $page([]);
same(['Lists: 1', [$now], t('ml_none')], [$found, $titles, $note], 'before anybody made a list');
preg_match('~<li class="card ml-card">.*?</li>~s', $html, $card);
same("Climb: current map list 3 maps · always up to date Server's list TXT ZIP · 3.0 MiB", trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $card[0])), ENT_QUOTES))), 'what the card says');
preg_match_all('/href="([^"]*)"/', $card[0], $links);
same(['p=maplist', 'p=maplist', 'p=maplist&download=txt', 'p=maplist&download=zip'], array_map(static fn(string $u): string => preg_replace('/^.*?\?(?:s=1&)?|&s=1/', '', html_entity_decode($u)), $links[1]), 'and where it leads');
same([[], []], [$page([], 2)[1], $page([], 3)[1]], 'no folder, no catalog: no card');

for ($i = 1; $i <= LISTS_PER_PAGE + 2; $i++) {
    q("INSERT INTO zs_web_lists (id, owner, server_id, title, visibility, state, items, created, updated) VALUES (?, UNHEX(?), 1, ?, 'public', 'ok', 1, 100, 100)", [$i, community_owner('steam:3'), "List $i"]);
}
q("INSERT INTO zs_web_list_items (list_id, target, name, created) VALUES (1, 'map_b', 'Map_b', 1), (2, 'map_c', 'Map_c', 1)");
[$found, $titles] = $page([]);
same(['Lists: ' . (LISTS_PER_PAGE + 3), $now, LISTS_PER_PAGE + 1], [$found, $titles[0], count($titles)], 'in front of the lists of the players');
[$found, $titles] = $page(['page' => '2']);
same(['Lists: ' . (LISTS_PER_PAGE + 3), 2, false], [$found, count($titles), in_array($now, $titles, true)], 'not on the next page');
same([[$now], ''], array_slice($page(['q' => 'CURRENT']), 1, 2), 'a search for it');
same([['List 9'], []], [$page(['q' => 'list 9'])[1], $page(['q' => 'nothing like it'])[1]], 'a search for something else');
same([[$now, 'List 1'], ['List 2']], [$page(['map' => 'map_B'])[1], $page(['map' => 'Map_c'])[1]], 'the lists with a map');
check(!in_array($now, $page(['by' => '3'])[1], true), 'it is no list of a member');
echo "The page Lists OK\n";
