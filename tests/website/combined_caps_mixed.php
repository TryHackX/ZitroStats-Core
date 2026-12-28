<?php
// php tests/website/combined_caps_mixed.php: 7.7.0 (audit WWW-33). The players' table over the chosen servers shows
// the last three finishes of each player (pages/public.php combined_player_caps). It took them from the servers of
// kind climb alone: a mixed server (climb with fights, lib/servers.php SERVER_MODE_GROUPS) lost its finishes, and with
// only mixed servers chosen the column was gone. Now every kind with the climb counts, as the profile over the
// servers counts them (pages/network.php). SQLite in memory.
declare(strict_types=1);
// the kinds of server as the registry has them (lib/servers.php: its functions are stood in for below)
preg_match('/^const SERVER_MODE_GROUPS = \[.*?^\];/ms', (string) file_get_contents(__DIR__ . '/../../website/lib/servers.php'), $kinds) || exit(1);
eval($kinds[0]);
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/pages/public.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['chosen'] = [];
function rows(string $sql, array $args = []): array
{
    $st = $GLOBALS['pdo']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st->fetchAll();
}
function selected_servers(): array { return $GLOBALS['chosen']; }
function has_table(string $t): bool { return true; }
// no column squad and no run_members_at: the members of a run are its account (run_member_filter)
function has_column(string $t, string $c): bool { return false; }
function stats_account_key(): string { return "('steam:' || p.steam_id)"; }
function registered_servers(): array { return [1=>['mode'=>'climb'], 2=>['mode'=>'mixed'], 3=>['mode'=>'ctf']]; }
function all_servers_view(): bool { return false; }
function cfg(string $k, $d = null) { return $d; }
function t(string $k, ...$a): string { return $k; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_players (server_id INT, profile_id INT, steam_id TEXT)');
$pdo->exec('CREATE TABLE zs_climb_runs (run_id INT, server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, run_date TEXT, ms INT, ticks INT, status TEXT)');
// one player: profile 4 on the climb server 1, profile 9 on the mixed server 2, profile 3 on the server of fights 3
$pdo->exec("INSERT INTO zs_players VALUES (1, 4, '765'), (2, 9, '765'), (3, 3, '765')");
$pdo->exec("INSERT INTO zs_climb_runs VALUES (10, 1, 4, 'climb_A', 'pure', '2026-12-08 10:00:00', 9000, 563, 'superseded'),
    (11, 1, 4, 'climb_B', 'pure', '2026-12-09 10:00:00', 9000, 563, 'pending'),
    (12, 1, 4, 'climb_E', 'pure', '2026-12-11 10:00:00', 9000, 563, 'rejected'),
    (20, 2, 9, 'mixed_C', 'pure', '2026-12-10 10:00:00', 9000, 563, 'approved'),
    (30, 3, 3, 'ctf_D', 'pure', '2026-12-10 11:00:00', 9000, 563, 'approved')");
$player = [['account_key'=>'steam:765']];

$GLOBALS['chosen'] = [1=>['mode'=>'climb'], 2=>['mode'=>'mixed'], 3=>['mode'=>'ctf']];
$caps = combined_player_caps($player);
$last = $caps['steam:765'] ?? [];
check(count($last) === 3 && (int) $last[0]['run_id'] === 20 && (int) $last[0]['server_id'] === 2, 'the last finish (on the mixed server) comes first, with its server');
check(array_map(static fn($r) => (int) $r['run_id'], $last) === [20, 11, 10], 'then those of the climb server; none of the server of fights, no refused run');
$html = recent_caps_list($last);
check(substr_count($html, 'badge') === 1 && preg_match('~climb_B</a>.*?st_pending</span></small></li><li><a [^>]*>climb_A~s', $html) === 1, 'the run that waits for a decision says so');
$GLOBALS['chosen'] = [2=>['mode'=>'mixed']];
$caps = combined_player_caps($player);
check($caps !== null && array_map(static fn($r) => (int) $r['run_id'], $caps['steam:765'] ?? []) === [20], 'only a mixed server chosen: the column stays, with its finish');
$GLOBALS['chosen'] = [3=>['mode'=>'ctf']];
check(combined_player_caps($player) === null, 'servers of fights alone: no column');
echo "Combined caps OK\n";
