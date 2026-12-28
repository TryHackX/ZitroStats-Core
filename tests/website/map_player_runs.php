<?php
// php tests/website/map_player_runs.php: 7.12.4. Every run of one player on a map (lib/climb_history.php
// map_player_runs): the dialog of the board "Personal records" and the page of a shared address (?p=map&runs=<account>)
// use the same inside. The mode of the board's tab by default or all of them (a COOP run of a team the player was in
// counts), the states, the orders and 25 runs a page; the PB mark and the gap to the player's best of the mode; the runs
// that can be watched; the links keep the dialog (runs=) and the board in view (#map-pbs); a player without a run here
// and filters without a run; every name escaped; the words of the columns on the cells (a phone's cards). And the page:
// the fetch (&fmt=json) is answered before the page is built, app.js opens, closes and keeps the address. SQLite.
declare(strict_types=1);

$_SERVER['SCRIPT_NAME'] = '/index.php';
$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function cfg(string $key, $default = null) { return $key === 'language' ? 'en' : ($key === 'servers' ? [1 => 'Climb'] : $default); }
function all_servers_view(): bool { return false; }
function server_scope_param(): string { return '1'; }
function q(string $sql, array $args = []): PDOStatement
{
    $st = $GLOBALS['pdo']->prepare($sql);
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
function row(string $sql, array $args = []): ?array { return rows($sql, $args)[0] ?? null; }
function val(string $sql, array $args = []) { $r = q($sql, $args)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function has_table(string $t): bool { return true; }
function has_column(string $t, string $c): bool { return false; }
function registered_servers(): array { return [1 => ['name' => 'Climb', 'mode' => 'climb']]; }
// as pages/public.php with the table of the members of a COOP run
function run_member_filter(int $id, array &$args, ?int $sid = null): string
{
    $args[] = $sid ?? 1;
    $args[] = $id;
    return 'run_id IN (SELECT run_id FROM zs_climb_run_members WHERE server_id = ? AND account_id = ?)';
}
const ZS_ROOT = __DIR__ . '/../../website';
require ZS_ROOT . '/lib/util.php';
require ZS_ROOT . '/lib/lang.php';
require ZS_ROOT . '/lib/layout.php';
require ZS_ROOT . '/lib/climb_history.php';
require ZS_ROOT . '/lib/tele.php';
$GLOBALS['ZS_LANG'] = 'en';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE zs_climb_runs (server_id INTEGER, run_id INTEGER, account_id INTEGER, map_name TEXT, climb_mode TEXT, player_name TEXT, ticks INTEGER,
    ms INTEGER, run_date TEXT, status TEXT, flag_bits INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE zs_climb_run_members (server_id INTEGER, run_id INTEGER, account_id INTEGER)');
$db->exec('CREATE TABLE zs_climb_times (server_id INTEGER, account_id INTEGER, map_name TEXT, climb_mode TEXT, best_run INTEGER, best_ms INTEGER, best_ticks INTEGER)');
$db->exec('CREATE TABLE zs_players (server_id INTEGER, profile_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE zs_climb_replays (server_id INTEGER, run_id INTEGER, bytes INTEGER)');
$db->exec('CREATE TABLE zs_climb_demos (server_id INTEGER, run_id INTEGER, bytes INTEGER)');
$run = static function (int $id, int $account, string $mode, int $ms, string $date, string $status, int $flags = 0, array $team = []) use ($db): void {
    $db->prepare('INSERT INTO zs_climb_runs VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$id, $account, 'climb_x', $mode, 'p' . $account, intdiv($ms * 60, 1000), $ms, $date, $status, $flags]);
    foreach (array_merge([$account], $team) as $member) $db->prepare('INSERT INTO zs_climb_run_members VALUES (1, ?, ?)')->execute([$id, $member]);
};
// player 7 ("<b>Seven</b>"): three PURE runs, a SAVE one, a COOP run of player 8's team, a run on another map
$run(101, 7, 'pure', 65000, '2026-12-10 10:00:00', 'approved', CRF_WR);
$run(102, 7, 'pure', 61500, '2026-12-11 10:00:00', 'pending');
$run(103, 7, 'pure', 70000, '2026-12-12 10:00:00', 'rejected', CRF_TELEPORT);
$run(104, 7, 'save', 80000, '2026-12-09 10:00:00', 'approved');
$run(105, 8, 'coop', 90000, '2026-12-08 10:00:00', 'approved', 0, [7]);
$run(106, 8, 'pure', 64000, '2026-12-07 10:00:00', 'approved');
$db->exec("INSERT INTO zs_climb_runs VALUES (1, 107, 7, 'other_map', 'pure', 'p7', 900, 15000, '2026-12-01', 'approved', 0)");
$db->exec("INSERT INTO zs_climb_run_members VALUES (1, 107, 7)");
$db->exec("INSERT INTO zs_climb_times VALUES (1, 7, 'climb_x', 'pure', 101, 65000, 3900), (1, 7, 'climb_x', 'save', 104, 80000, 4800)");
$db->exec("INSERT INTO zs_players VALUES (1, 7, '<b>Seven</b>'), (1, 8, 'Eight')");
$db->exec('INSERT INTO zs_climb_replays VALUES (1, 101, 2048), (1, 102, 0)');
$db->exec('INSERT INTO zs_climb_demos VALUES (1, 104, 4096)');

$ids = static fn(string $html): array => preg_match_all('~<td class="cell-main"><a href="[^"]*">#(\d+)</a>~', $html, $m) ? array_map('intval', $m[1]) : [];
$list = static function (array $get, int $account = 7, string $mode = 'pure'): array {
    $_GET = $get;
    return map_player_runs(1, 'climb_x', $mode, $account);
};

$r = $list([]);
check($r['found'] && $ids($r['html']) === [102, 101, 103], 'by default the mode of the board (PURE), every state, the fastest first');
check($r['title'] === 'Runs of <b>Seven</b> on climb_x' && !str_contains($r['html'], '<b>Seven</b>'), 'the title is text (the page escapes it), the list escapes the name');
check(substr_count($r['html'], '>PB</span>') === 1 && preg_match('~#101</a></td><td class="r mono" data-label="Time"><a href="[^"]*">1:05\.000</a> <span class="badge ok"~', $r['html']) === 1,
    'the PB mark on the board\'s best run only');
check(str_contains($r['html'], 'data-label="Gap">+5.000</td>') && preg_match('~#102</a>.*?data-label="Gap">−3\.500</td>~u', $r['html']) === 1
    && preg_match('~#101</a>.*?data-label="Gap"></td>~', $r['html']) === 1,
    'the gap to the player\'s PB of the mode, below it for a faster run waiting for a decision ("−3.500"), none for the PB');
check(player_run_gap(337) === '+0.337' && player_run_gap(-337) === '−0.337' && player_run_gap(-61500) === '−1:01.500' && player_run_gap(0) === '',
    'the gap in the format of fmt_gap, with a minus below the best');
check(substr_count($r['html'], '<span class="pr-filter-label" aria-hidden="true">') === 3
    && preg_match('~role="group" aria-label="Mode"><span class="pr-filter-label" aria-hidden="true">Mode</span>~', $r['html']) === 1
    && preg_match('~role="group" aria-label="Status"><span class="pr-filter-label" aria-hidden="true">Status</span>~', $r['html']) === 1
    && preg_match('~role="group" aria-label="Order"><span class="pr-filter-label" aria-hidden="true">Order</span>~', $r['html']) === 1,
    'each group of chips under its visible word (Mode, Status, Order), the aria-labels kept');
check(substr_count($r['html'], '#run-replay') === 1, 'one run can be watched (a replay of 0 bytes is none)');
check(str_contains($r['html'], 'data-label="Time"') && str_contains($r['html'], 'data-label="Marks"') && str_contains($r['html'], 'class="list stack-sm'),
    'the words of the columns on the cells (cards on a phone)');
check(str_contains($r['html'], 'runs: 3') && str_contains($r['html'], 'p=recent&amp;player=7&amp;map=climb_x'), 'the count and the way to the page Runs');

$r = $list(['rmode' => 'all']);
check($ids($r['html']) === [102, 101, 103, 104, 105], 'all modes: the SAVE run and the COOP run of the team the player was in');
check(substr_count($r['html'], '>PB</span>') === 2, 'the PB of each mode');
$r = $list(['rmode' => 'coop']);
check($ids($r['html']) === [105], 'COOP: the team\'s run');
$r = $list(['rstatus' => 'rejected']);
check($ids($r['html']) === [103] && str_contains($r['html'], 'class="badge bad"'), 'one state: the rejected run with its badge');
$r = $list(['rsort' => 'date']);
check($ids($r['html']) === [103, 102, 101], 'the newest first');
$r = $list(['rsort' => 'run', 'rmode' => 'all']);
check($ids($r['html']) === [105, 104, 103, 102, 101], 'by number');
$r = $list(['rmode' => 'drop table', 'rstatus' => 'x', 'rsort' => 'ms; --']);
check($ids($r['html']) === [102, 101, 103], 'unknown filters: the defaults');
$r = $list(['rmode' => 'save', 'rstatus' => 'rejected']);
check($r['found'] && $ids($r['html']) === [] && str_contains($r['html'], 'No run fits the filters.') && str_contains($r['html'], 'pr-filters'),
    'filters without a run: the filters stay, a sentence');
$r = $list([], 999);
check(!$r['found'] && str_contains($r['html'], 'This player has no runs on this map.'), 'a player without a run here (or none at all)');
$r = $list([], 8);
check($ids($r['html']) === [106], 'another player: his own runs');

// the links: the dialog's address with its filters, the board in view; the board's mode is no filter of its own
$r = $list(['rmode' => 'all', 'rstatus' => 'approved']);
check(str_contains($r['html'], 'href="/index.php?p=map&amp;map=climb_x&amp;mode=pure&amp;runs=7&amp;rmode=all&amp;rsort=date#map-pbs"')
    || str_contains($r['html'], 'runs=7&amp;rmode=all&amp;rstatus=approved&amp;rsort=date#map-pbs'), 'a chip keeps the other filters and the anchor');
check(str_contains($r['html'], 'href="/index.php?p=map&amp;map=climb_x&amp;mode=pure&amp;runs=7&amp;rstatus=approved#map-pbs"'),
    'the chip of the board\'s mode drops rmode');
for ($i = 0; $i < 30; $i++) $run(200 + $i, 7, 'pure', 100000 + $i, '2026-12-13 10:00:00', 'approved');
$r = $list([]);
check(count($ids($r['html'])) === PLAYER_RUNS_PER_PAGE && str_contains($r['html'], 'rpage=2#map-pbs'), '25 a page, the pages keep the dialog');
$r = $list(['rpage' => '9']);
check(count($ids($r['html'])) === 8, 'a page past the end: the last one');

// the dialog of a shared address
$_GET = [];
$d = map_player_runs_dialog(1, 'climb_x', 'pure', 7, ['p' => 'map', 'map' => 'climb_x', 'mode' => 'pure']);
check(str_starts_with($d, '<dialog class="ml-dialog player-runs-dialog" id="player-runs" open') && str_contains($d, 'data-player-runs-open="7"')
    && str_contains($d, '&lt;b&gt;Seven&lt;/b&gt;'), 'a shared address: the dialog written open, the name escaped');
check(str_contains($d, 'class="btn ml-dialog-close" href="/index.php?p=map&amp;map=climb_x&amp;mode=pure#map-pbs"'), 'its X is a link to the page without it');

// the page: the fetch ends before the page is built; the board's button; app.js
$page = (string) file_get_contents(ZS_ROOT . '/pages/public.php');
$fn = substr($page, strpos($page, 'function page_map(): void'), 9000);
$json = strpos($fn, "get_str('fmt', 4) === 'json'");
check($json !== false && $json < strpos($fn, 'page_head(') && str_contains($fn, "header('Cache-Control: private, max-age=30');")
    && str_contains($fn, "header('Content-Type: application/json; charset=utf-8');") && str_contains($fn, 'http_response_code(404)'),
    'the fetch of the dialog: JSON before page_head, cached 30 s privately, 404 for a player without a run');
check(str_contains($page, 'data-player-runs="\' . $id . \'"') && str_contains($page, "site_icon('list_ol')"), 'the board\'s button of a row');
$app = (string) file_get_contents(ZS_ROOT . '/assets/app.js');
foreach (['history.pushState(', "window.addEventListener('popstate'", 'history.replaceState(history.state', 'history.back()', "u.searchParams.set('fmt', 'json')",
    "history.scrollRestoration = 'manual'", 'secButton()', "shared.hasAttribute('data-player-runs-open')"] as $part) {
    check(str_contains($app, $part), 'app.js: ' . $part);
}
echo "Player runs OK\n";
