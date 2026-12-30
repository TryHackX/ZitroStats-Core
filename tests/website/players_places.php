<?php
// php tests/website/players_places.php: the column # of the tables of players says a place only where there is one: by points
// the place in the game's own ranking (also of a player searched for), by another figure the line of the whole list with the
// best first, else a dash. A league is no figure to sort by. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/common.inc';
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['ranks'] = true;
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['db']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll();
}
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []): mixed { $r = row($sql, $args); return $r === null ? null : reset($r); }
function t(string $key, ...$args): string { return $key . ($args ? ':' . implode(',', $args) : ''); }
function cfg(string $key, $default = null) { return $default; }
function cached_for(string $what, int $seconds, callable $calculate): array { return $calculate(); }
function site_icon(string $key): string { return ''; }
function all_servers_view(): bool { return $GLOBALS['every'] ?? false; }
function registered_servers(): array { return [1 => ['name' => 'Fights', 'mode' => 'rscs']]; }
function server_scope_param(): string { return '1'; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return $c !== 'data' && ($c !== 'rank_pos' || $GLOBALS['ranks']); }
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/stats.php';
require __DIR__ . '/../../website/pages/players.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['db']->exec('CREATE TABLE zs_players (server_id INT, profile_id INT, name TEXT, points INT, rank_pos INT, kills INT, deaths INT, last_seen TEXT)');
// Away was hidden by the game after a long absence, with the most points of all; Late and Early have the same points
$GLOBALS['db']->exec("INSERT INTO zs_players VALUES (1, 4, 'Away', 9000, 0, 50, 5, '2026-01-01'), (1, 7, 'Best', 5000, 1, 10, 9, '2026-12-01'),
    (1, 9, 'Early', 3000, 2, 90, 1, '2026-12-02'), (1, 8, 'Late', 3000, 3, 70, 7, '2026-12-03'), (1, 5, 'Ann', 1000, 4, 0, 0, '2026-12-04')");
$cols = ['points', 'kills', 'deaths', 'last_seen'];
// the table as the page makes it: 'name=place' of every line
$table = static function (string $sort, bool $asc, string $find = '', array $stack = []) use ($cols): string {
    [$list, , $off] = stats_list($cols, $sort, $asc, $find, false, 1, 1, $stack);
    $html = stats_table($cols, $list, $off, array_key_first($stack) ?? $sort, $asc, ['p' => 'players', 'q' => $find], $stack);
    preg_match_all('~<tr><td class="pos( p\d+)?"( title="[^"]*")?>([^<]*)</td><td><a [^>]*>([^<]*)</a>~', $html, $m, PREG_SET_ORDER);
    return implode(' ', array_map(static fn(array $x): string => $x[4] . '=' . $x[3] . ($x[1] !== '' ? '' : '.') . ($x[2] !== '' ? '?' : ''), $m));
};
same('Best=1 Early=2 Late=3 Ann=4 Away=–.?', $table('points', false), 'by points: the order and the places of the game, a hidden account last with the reason');
same('Early=2 Late=3 Ann=4 Away=–.?', $table('points', false, 'a'), 'the results of a search keep the places they have');
same('Ann=4 Late=3 Early=2 Best=1 Away=–.?', $table('points', true), 'the worst first: still the places of the game');
same('Early=1 Late=2 Away=3 Best=4 Ann=5', $table('kills', false), 'by another figure the best first: the line');
same('Ann=–. Best=–. Away=–. Late=–. Early=–.', $table('kills', true), 'the worst first: no places');
same('Late=–.', $table('kills', false, 'late'), 'a search by another figure: no places');
same('Ann=1 Early=2 Away=3 Late=4 Best=5', $table('deaths', true), 'fewer deaths are better');
same('Best=–.', explode(' ', $table('deaths', false))[0], 'the most deaths first: no places');
same('Ann=–. Away=–. Best=–. Early=–. Late=–.', $table('points', false, '', ['player' => 'asc']), 'by name: no places');
same('Ann=–.', explode(' ', $table('last_seen', false))[0], 'a date gives no place');
same('Early=1 Late=2', implode(' ', array_slice(explode(' ', $table('points', false, '', ['kills' => 'desc', 'points' => 'asc'])), 0, 2)), 'more than one column: the first one decides');
$GLOBALS['ranks'] = false;
same('Away=1 Best=2', implode(' ', array_slice(explode(' ', $table('points', false)), 0, 2)), 'a database without the places of the game: the line');

same(['points', 'rating', 'season_points'], stat_sorts(['points', 'rating', 'league', 'tier', 'season_points']), 'a league and a title are no order');
$head = stats_table(['points', 'league'], [], 0, 'points', false, ['p' => 'players'], []);
check(str_contains($head, 'data-column="points"') && !str_contains($head, 'data-column="league"') && str_contains($head, '>st_league</th>'), 'the head of the league is no link');
same(['league_placement:3,10', 'Gold II', '-'], array_map(static fn($v) => stat_fmt('league', $v), ['Placement 3/10', 'Gold II', '']), 'the matches before the first league are translated');

same([true, false, false, false, true, false], [list_has_places('', 'kills', 'desc'), list_has_places('x', 'kills', 'desc'), list_has_places('', 'kills', 'asc'),
    list_has_places('', 'player', 'asc'), list_has_places('', 'deaths', 'asc'), list_has_places('', 'last', 'desc', ['player', 'last'])], 'the rule for the players of a map and the weapons');
echo "Places OK\n";
