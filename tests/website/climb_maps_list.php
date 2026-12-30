<?php
// php tests/website/climb_maps_list.php: the list of climb maps for somebody who looks for a map to start with. The filter of
// the difficulty works together with the kind and the search and stays in every link of the page; "Easiest first" puts the
// maps without a difficulty last, among equally easy ones the most finished, then the shortest first, and wins over a column
// chosen before it. The dates have their hours, and wherever a heart stands beside a map the "+" stands with it. And what a
// visitor reads where something is missing names no setting of the game server.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/sqlite.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
foreach (['lib/util', 'lib/lang', 'lib/layout', 'lib/assets', 'lib/site_settings', 'lib/tele', 'lib/thumb', 'lib/community', 'lib/favorites', 'lib/lists', 'lib/ratings', 'lib/climb_points',
    'lib/list_search', 'lib/run_parts', 'lib/map_parts', 'lib/requests', 'pages/maps'] as $file) require ZS_ROOT . "/$file.php";
$GLOBALS['ZS_LANG'] = 'en';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['admin'] = false;
$GLOBALS['mode'] = 'climb';
function cfg(string $key, $default = null)
{
    return ['servers' => [1 => 'Climb', 2 => 'RSCS'], 'data_dir' => sys_get_temp_dir() . '/zs-none', 'climb_maps_require_demo' => false][$key] ?? $default;
}
function read_json_file(string $path, array $default = [], int $depth = 64): array { return $default; }
function cached_for(string $key, int $seconds, callable $make) { return $make(); }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb'], 2 => ['name' => 'RSCS', 'mode' => 'rscs']]; }
function all_servers_view(): bool { return false; }
function selected_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function server_scope_param(): string { return '1'; }
function server_mode(): string { return $GLOBALS['mode']; }
function server_json(): array { return []; }
function is_admin(): bool { return $GLOBALS['admin']; }
function climb_ready(): bool { return true; }
function player_current(): ?array { return null; }
function rot_label(string $en, string $pl): string { return $en; }
sqlite_site();
db()->exec('CREATE TABLE zs_climb_maps (server_id INT, map_name TEXT, kind TEXT, tier INT, tier_used INT, runs INT, finishes INT, resets INT, seconds INT, checkpoints INT, pure_finishers INT,
    save_finishers INT, pure_wr_ticks INT, pure_wr_id INT, save_wr_ticks INT, save_wr_id INT, first_date TEXT)');
db()->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_run INT, best_ticks INT, best_date TEXT, rank_pos INT)');
db()->exec('CREATE TABLE zs_climb_runs (server_id INT, run_id INT, account_id INT, map_name TEXT, climb_mode TEXT, player_name TEXT, ticks INT, status TEXT, run_date TEXT, flag_bits INT)');
db()->exec('CREATE TABLE zs_maps (server_id INT, name TEXT, plays INT, kills INT, caps INT, playtime_sec INT, last_played TEXT)');
// [name, kind, difficulty, finishers, record in ticks, runs]
foreach ([['short', 'normal', 1, 1, 300, 5], ['long', 'normal', 1, 1, 9000, 90], ['loved', 'normal', 1, 7, 9900, 20], ['norecord', 'normal', 1, 1, 0, 1],
    ['unrated', 'normal', 0, 9, 200, 400], ['medium', 'normal', 2, 2, 400, 3], ['team', 'coop', 1, 2, 500, 2], ['teamhard', 'coop', 3, 2, 500, 2]] as [$name, $kind, $tier, $done, $ticks, $runs]) {
    q('INSERT INTO zs_climb_maps (server_id, map_name, kind, tier, tier_used, runs, finishes, resets, seconds, checkpoints, pure_finishers, save_finishers, pure_wr_ticks, pure_wr_id,
        save_wr_ticks, save_wr_id, first_date) VALUES (1, ?, ?, ?, ?, ?, 1, 0, 0, 0, ?, 0, ?, 1, 0, 0, \'2026-01-01 21:07:00\')', [$name, $kind, $tier, $tier, $runs, $done, $ticks]);
}
db()->exec("INSERT INTO zs_maps VALUES (1, 'short', 3, 0, 2, 600, '2026-01-01 10:00:00')");

$html = static function (array $get, string $list = 'maps_climb_list'): string {
    $_GET = $get;
    ob_start();
    $list(8);
    return (string) ob_get_clean();
};
$maps = static fn(array $get): array => preg_match_all('~<td class="mapname-cell cell-main">.*?map=([\w-]+)~s', $html($get), $m) ? $m[1] : [];

same(['loved', 'short', 'long', 'norecord', 'medium', 'unrated'], $maps(['sort' => 'easy', 'kind' => 'normal']), 'easiest first: the most finished, then the shortest; no record after them, no difficulty last');
same(['medium'], $maps(['tier' => '2']), 'one difficulty');
same(['teamhard'], $maps(['tier' => '3', 'kind' => 'coop']), 'together with the kind');
same([], $maps(['tier' => '3', 'kind' => 'normal']), 'both must fit');
same(['long'], $maps(['tier' => '1', 'q' => 'lon']), 'together with the search');
same(8, count($maps(['tier' => '9'])), 'no such difficulty: all of them');
same('unrated', $maps(['sort' => 'runs'])[0], 'the most played first');

// every link and form of the list keeps the difficulty; the words of the order drop a column chosen in the table
$page = $html(['tier' => '1', 'kind' => 'normal', 'q' => 'o', 'sort' => 'easy', 'order' => '-name']);
preg_match_all('~<a class="(chip[^"]*)" href="([^"]+)"[^>]*>(?:<[^>]+></[^>]+>)?\s*([^<]*)</a>~', $page, $chips, PREG_SET_ORDER);
$orders = 0;
foreach ($chips as [, $class, $href, $label]) {
    parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $to);
    same('1', $to['tier'] ?? '', "the chip $label keeps the difficulty");
    same('o', $to['q'] ?? '', "the chip $label keeps the search");
    if (!in_array($label, ['Last record', 'Easiest first', 'Most played'], true)) continue;
    $orders++;
    same('', $to['order'] ?? '', "$label drops the chosen column");
    same('normal', $to['kind'] ?? '', "$label keeps the kind");
    check(!str_contains($class, ' on'), "$label is not the order while a column is chosen");
}
same(3, $orders, 'three words of the order');
same(2, substr_count($page, '<input type="hidden" name="kind" value="normal">'), 'the search and the list of difficulties keep the kind');
check(str_contains($page, '<option value="1" selected>Easy</option>'), 'the chosen difficulty shows');
check((bool) preg_match('~<a class="chip on"[^>]*>Easiest first</a>~', $html(['sort' => 'easy'])), 'the order in force is marked');

// a climb server counts neither matches nor kills: the list of the maps played there has no columns of zeros
$heads = static fn(string $page): int => substr_count((string) strstr((string) strstr($page, '<thead>'), '</thead>', true), '<th');
$climb = $heads($html([], 'maps_all_list'));
$GLOBALS['mode'] = 'ctf';
same($climb + 2, $heads($html([], 'maps_all_list')), 'matches and kills only where fights count');

// ---- the hour stands with the day, and the "+" with the heart
$GLOBALS['mode'] = 'climb';
same(8, preg_match_all('~<td[^>]*map-when[^>]*>(?:(?!</td>).)*21:07~s', $html([])), 'the hour of the first finish');
same(1, preg_match_all('~<td[^>]*>(?:(?!</td>).)*10:00~s', $html([], 'maps_all_list')), 'the hour of the last play');
$hearts = 0;
foreach (array_merge(glob(ZS_ROOT . '/pages/*.php'), glob(ZS_ROOT . '/lib/*.php')) as $file) {
    // the heart of a tile of the favourites and the one in the window of the lists stand alone
    preg_match_all('~^.*(?<!function )community_(?:list_)?heart\(\$?(?!.*(?:fav-tile-heart|ml-heart)).*$~m', aft_source($file), $m);
    foreach ($m[0] as $line) {
        if (str_contains($line, 'return community_heart(')) continue;
        $hearts++;
        check((bool) preg_match('~map_acts\(community_(?:list_)?heart\(.*list_add_button\(~', $line), basename($file) . ': the "+" stands with the heart: ' . trim($line));
    }
}
check($hearts >= 10, "the hearts are found: $hearts");
$GLOBALS['mode'] = 'ctf';

// ---- what is missing, for a visitor and for an admin
$used = [];
foreach (array_merge(glob(ZS_ROOT . '/pages/*.php'), glob(ZS_ROOT . '/lib/*.php')) as $file) {
    preg_match_all("~public_note\('(\w+)', '(\w+)'\)~", aft_source($file), $m, PREG_SET_ORDER);
    foreach ($m as [, $all, $detail]) $used[$all] = $detail;
}
check(count($used) >= 6, 'the notes are found');
$setting = '~\[\w+\]|\w = \w|\.ini|\.php~';
foreach (['en', 'pl'] as $GLOBALS['ZS_LANG']) {
    foreach ($used as $all => $detail) {
        $GLOBALS['admin'] = false;
        check(!preg_match($setting, public_note($all, $detail)), "$all in {$GLOBALS['ZS_LANG']}: a visitor reads no setting");
        $GLOBALS['admin'] = true;
        check((bool) preg_match($setting, public_note($all, $detail)), "$all in {$GLOBALS['ZS_LANG']}: an admin reads which one it is");
    }
}
echo "climb maps: the difficulty, the easiest first, the words of the order, hours, hearts with their plus; notes without settings for visitors OK\n";
