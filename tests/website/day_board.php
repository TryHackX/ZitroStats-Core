<?php
// php tests/website/day_board.php: 7.7.0 (audit WWW-32). The board of the map of the day (pages/public.php
// climb_day_card) takes the best run of each account first and then the five fastest, as the game's !today does
// (ClimbTodayBoard): the 200 fastest runs of the day could all be one player's, and the board showed one line. On a
// tie of one account's runs its oldest is shown (the game keeps the oldest too). SQLite in memory; MariaDB's
// "? + INTERVAL 1 DAY" is SQLite's date(?, '+1 day') here.
declare(strict_types=1);
require __DIR__ . '/../../website/pages/public.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['pdo']->prepare(str_replace('? + INTERVAL 1 DAY', "date(?, '+1 day')", $sql));
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll();
}
function site_icon(string $k): string { return ''; }
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
function t(string $k, ...$a): string { return $k; }
function map_thumb_preview(...$a): string { return ''; }
function map_link(string $m, ?int $s = null): string { return $m; }
function fmt_date($d, bool $time = true): string { return (string) $d; }
function player_link(int $id, $name): string { return '<p' . $id . '>'; }
function run_link(int $id, string $text): string { return '<r' . $id . '>'; }
function fmt_ms($ms): string { return (string) $ms; }
function status_badge(string $st, ?bool $manual = null): string { return '<b' . $st . '>'; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_climb_runs (run_id INTEGER PRIMARY KEY, server_id INT, map_name TEXT, climb_mode TEXT, status TEXT, ticks INT, ms INT, run_date TEXT, account_id INT, player_name TEXT)');
$ins = $pdo->prepare("INSERT INTO zs_climb_runs VALUES (?, 1, 'climb_A', ?, ?, ?, ?, ?, ?, ?)");
$id = 0;
// account 1: the 200 fastest runs of the day
for ($i = 0; $i < 200; $i++) $ins->execute([++$id, 'pure', 'approved', 1000 + $i, (1000 + $i) * 16, '2026-12-10 10:' . sprintf('%02d', $i % 60) . ':00', 1, 'Fast']);
// accounts 2-5 one slower run each; account 3 twice at one time (the older run is the one shown)
$ins->execute([++$id, 'pure', 'approved', 1500, 24000, '2026-12-10 12:00:00', 2, 'Two']);
$ins->execute([++$id, 'pure', 'pending', 1600, 25600, '2026-12-10 13:00:00', 3, 'Three']);
$tieOld = $id;
$ins->execute([++$id, 'pure', 'approved', 1600, 25600, '2026-12-10 14:00:00', 3, 'Three']);
$ins->execute([++$id, 'pure', 'approved', 1700, 27200, '2026-12-10 15:00:00', 4, 'Four']);
$ins->execute([++$id, 'pure', 'approved', 1800, 28800, '2026-12-10 16:00:00', 5, 'Five']);
// not on the board: another day, SAVE, a rejected run, a sixth account
$ins->execute([++$id, 'pure', 'approved', 900, 14400, '2026-12-09 23:59:59', 6, 'Yesterday']);
$ins->execute([++$id, 'save', 'approved', 800, 12800, '2026-12-10 11:00:00', 7, 'Save']);
$ins->execute([++$id, 'pure', 'rejected', 700, 11200, '2026-12-10 11:00:00', 8, 'Rejected']);
$ins->execute([++$id, 'pure', 'approved', 1900, 30400, '2026-12-10 17:00:00', 9, 'Sixth']);

$html = climb_day_card(1, 'climb_A', '2026-12-10');
// a run that waits for a check counts, marked as such (GAME-29)
preg_match_all('/<li><p(\d+)> <r(\d+)>(?: <bpending>)?<\/li>/', $html, $m);
check(str_contains($html, '<p3> <r' . $tieOld . '> <bpending></li>'), 'the run waiting for a check carries its mark');
check(count($m[1]) === 5, 'five players on the board (before: one)');
check($m[1] === ['1', '2', '3', '4', '5'], 'the fastest first, each player once');
check((int) $m[2][0] === 1 && (int) $m[2][2] === $tieOld, 'each with the best run; on a tie its oldest');
check(!preg_match('/<p[6-9]>/', $html), 'another day, SAVE, a rejected run and the sixth player are not on it');
echo "Day board OK\n";
