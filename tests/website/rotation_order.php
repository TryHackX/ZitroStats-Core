<?php
// php tests/website/rotation_order.php: the page of the rotation shows the maps in the order the game plays them; its list counts
// visits and downloads; servers with shared map files have one upload rule; "Give points" only where the marks count.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
foreach (['stats', 'map_parts', 'map_files', 'game_settings', 'climb_points'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require_once ZS_ROOT . '/pages/maplist.php';
$scene = $argv[1] ?? '';
moderation_site($scene === '' ? 'guest' : 'admin');
$db = db();
foreach (['settings', 'data'] as $column) $db->exec("ALTER TABLE zs_server ADD COLUMN $column TEXT");
$keys = static fn(string $mode, int $hours): string => (string) json_encode(['hash' => 'x', 'keys' => array_map(static fn(string $k, string $v): array => ['section' => 'MapVote', 'key' => $k, 'type' => 'text',
    'value' => $v, 'def' => $v], ['ShuffleMapList', 'ShuffleHours'], [$mode, (string) $hours])]);

// ---- "Give points" and "Take points away" on the page of a map
if ($scene !== '') {
    foreach (['scores', 'ranked'] as $column) $db->exec("ALTER TABLE zs_climb_maps ADD COLUMN $column INTEGER DEFAULT 0");
    q('UPDATE zs_server SET data = ?', [json_encode(['climb_points' => ['ranked_maps' => $scene]])]);
    echo str_contains(map_ranked_action(1, ['map_name' => 'climb_a', 'ranked' => 0]), 'Give points') ? 'shown' : 'none', "\n";
    exit(0);
}
same(['none', 'shown'], [moderation_as(__FILE__, 'all'), moderation_as(__FILE__, 'marked')], 'the button of the points: only when marked maps alone give points');

// ---- three servers with a rotation of their own: #1 random by hours, #2 in the order of its list, #3 random at the start
$dirs = [];
foreach ([1, 2, 3] as $sid) {
    mkdir(($dirs[$sid] = $GLOBALS['state_dir'] . '-rotation' . $sid) . '/inbox', 0700, true);
    file_put_contents($dirs[$sid] . '/catalog.json', json_encode(['revision' => 'r', 'rows' => array_map(static fn(string $n): array => ['name' => $n, 'members' => [$n . '.pms']], ['Alpha', 'beta', 'Gamma', 'New', 'beta'])]));
    file_put_contents($dirs[$sid] . '/order.json', json_encode(['revision' => 'r', 'names' => ['gamma', 'ALPHA', 'beta', 'gone', 'Beta'], 'at' => 1]));
}
register_shutdown_function(static function () use ($dirs): void {
    foreach ($dirs as $dir) {
        array_map('unlink', glob($dir . '/*.json'));
        rmdir($dir . '/inbox');
        rmdir($dir);
    }
});
$GLOBALS['cfg'] = ['rotation_dirs' => $dirs];
$at = time() - 3600;
q('UPDATE zs_server SET settings = ?, data = ? WHERE server_id = 1', [$keys('hours', 24), json_encode(['maplist_random_at' => $at])]);
q('UPDATE zs_server SET settings = ?, data = ? WHERE server_id = 2', [$keys('off', 24), json_encode(['maplist_random_at' => 0])]);
q('UPDATE zs_server SET settings = ?, data = ? WHERE server_id = 3', [$keys('start', 24), json_encode(['maplist_random_at' => 0])]);
$shown = static fn(int $sid, string $find = ''): string => implode(', ', array_map(static fn(array $r): string => $r['pos'] . ' ' . $r['name'], rotation_rows([$sid => true], $find, false)));
same('1 Gamma, 2 Alpha, 3 beta, 5 beta, 6 New', $shown(1), 'the order the game drew: the place of a map that is gone stays free, a map it has not drawn yet stands last');
same('3 beta, 5 beta', $shown(1, 'BET'), 'the search keeps the places');
same('1 Alpha, 2 beta, 3 Gamma, 4 New, 5 beta', $shown(2), 'in the order of its list');
same($shown(2), $shown(3), 'no random order said by the game yet: as the list');
same([$at, $at + 86400], [rotation_game_order(1)['at'], rotation_game_order(1)['next']], 'when it was drawn and when the next one comes');
$words = rotation_order_words(1, ['map' => 'gamma', 'next' => 'alpha'], true);
check(str_contains($words, 'random, drawn ' . date('Y-m-d H:i', $at)) && str_contains($words, 'after ' . date('Y-m-d H:i', $at + 86400)), 'it says when: ' . $words);
check(str_contains($words, '#rot-1">Gamma (#1)</a>') && str_contains($words, '#rot-2">Alpha (#2)</a>'), 'the map of now and the next one lead to their rows');
$words = rotation_order_words(2, ['map' => 'gamma'], true);
check(str_contains($words, 'The game plays the maps in this order.') && str_contains($words, '#rot-3">Gamma (#3)</a>'), 'the order of the list: ' . $words);
check(str_contains(rotation_order_words(3, [], true), 'in a random order'), 'random, but the game has not told the order');

// ---- the counters of the list of a rotation: once a day for a visitor, as those of a player's list; it has no hearts
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Firefox/140.0';
same([1 => ['server_id' => 1, 'pins' => null, 'views' => 0, 'downloads' => 0]], rotation_hits([1]), 'nobody yet');
foreach (['view', 'view', 'download'] as $kind) rotation_hit(1, $kind);
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
rotation_hit(1, 'view');
rotation_hit(2, 'download');
$_SERVER['HTTP_USER_AGENT'] = 'Somebot/1.0';
rotation_hit(1, 'download');
same([[2, 1], [0, 1]], array_map(static fn(array $h): array => [$h['views'], $h['downloads']], array_values(rotation_hits([1, 2]))), 'two visitors and one download on #1, one download on #2, no robots');

// ---- one upload rule for servers with shared files
rotation_policy_save(3, ['group' => 'all']);
write_site_file('map-files.json', (string) json_encode(['shared' => [1, 2]]));
rotation_policy_save(2, ['group' => 'members', 'size' => 32]);
same(['members', 'members', 'all'], array_map(static fn(int $sid): string => rotation_policy($sid)['group'], [1, 2, 3]), 'a change on one of them counts for both, another server keeps its own');
check(is_file(site_state_path('map-uploads-1.json')) && !is_file(site_state_path('map-uploads-2.json')), 'kept with the server that takes the packages');
echo "The order of the rotation OK\n";
