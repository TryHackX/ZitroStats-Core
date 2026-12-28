<?php
// php tests/website/own_rows.php: a signed-in player finds the own place on the board of a map. The profiles are those of the
// chosen server (one person may have several), a guest has none and gets no session; the place is the best of them, and a
// team of a COOP map is one place however many play in it. The row of the own team stands out by a word, not only by a colour.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/sqlite.inc';
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
foreach (['lib/util', 'lib/lang', 'lib/layout', 'lib/climb_history', 'pages/public'] as $file) require ZS_ROOT . "/$file.php";
$GLOBALS['ZS_LANG'] = 'en';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['me'] = null;
function cfg(string $key, $default = null) { return $key === 'servers' ? [1 => 'Climb'] : $default; }
function all_servers_view(): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
function player_current(): ?array { return $GLOBALS['me']; }
sqlite_site();
db()->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_run INT, best_ticks INT, best_ms INT, best_date TEXT, rank_pos INT, status TEXT)');
// [account, mode, run, ticks, place]; the last one waits for a review: it has a time and no place yet
foreach ([[5, 'pure', 1, 100, 1], [6, 'pure', 2, 200, 2], [7, 'pure', 3, 300, 3], [8, 'pure', 4, 400, 0],
    [5, 'coop', 10, 500, 1], [6, 'coop', 10, 500, 1], [7, 'coop', 11, 900, 2], [9, 'coop', 0, 950, 3], [10, 'coop', 0, 960, 4]] as [$who, $mode, $run, $ticks, $place]) {
    q("INSERT INTO zs_climb_times VALUES (1, ?, 'ctf_a', ?, ?, ?, ?, '2026-01-01', ?, 'approved')", [$who, $mode, $run, $ticks, $ticks * 16, $place]);
}

same([], my_profile_ids(1), 'a guest has no profile');
same(PHP_SESSION_NONE, session_status(), 'and gets no session');
$GLOBALS['me'] = ['key' => 'x', 'profiles' => [['server_id' => 1, 'profile_id' => 7], ['server_id' => 2, 'profile_id' => 5], ['server_id' => 1, 'profile_id' => 6]]];
same([7, 6], my_profile_ids(1), 'the profiles of this server only');

same([2, 4], map_board_place(1, 'ctf_a', 'pure', [7, 6]), 'the best place of the two, of everybody with a time');
same(null, map_board_place(1, 'ctf_a', 'pure', [8]), 'a time that waits for a review has no place');
same(null, map_board_place(1, 'ctf_a', 'save', [7]), 'no time in this mode');
same([2, 4], map_board_place(1, 'ctf_a', 'coop', [7]), 'a team is one place; two players without a known run are two');

$board = static function (array $own): string {
    ob_start();
    coop_board(rows("SELECT * FROM zs_climb_times WHERE climb_mode = 'coop' ORDER BY rank_pos, account_id"), [5 => 'Ada', 6 => 'Bob', 7 => 'Cyd', 9 => 'Dan', 10 => 'Eve'], 500, 0, $own);
    return (string) ob_get_clean();
};
same(0, substr_count($board([]), 'mine'), 'a guest sees no marked row');
$html = $board([6, 9]);
preg_match_all('~<tr class="mine">.*?</tr>~s', $html, $rows);
same(2, count($rows[0]), 'the team with one of the own profiles, and the player alone with the other');
check(str_contains($rows[0][0], 'Ada') && str_contains($rows[0][0], 'Bob') && str_contains($rows[0][0], '>You<'), 'the whole team is one row, with the word');
check(str_contains($rows[0][1], 'Dan') && !str_contains($rows[0][1], 'Eve'), 'and only the own row');
echo "own rows: the profiles of a server, the place, the marked team OK\n";
