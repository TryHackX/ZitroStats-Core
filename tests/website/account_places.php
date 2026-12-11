<?php
// php tests/website/account_places.php: 7.7.0 (audit WWW-31). The place of each game profile of an account on the PURE
// board of its server (pages/account.php account_numbers: the card of the account, the messages, the notifications)
// was one query a profile, each summing the whole board of the server again. Now it is one query a server for all the
// profiles of the account there. The places stay those of the query of before (ties of points and of records
// included); 20 profiles on two servers ask for the board twice, not twenty times. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/../../website/pages/account.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['boards'] = 0;
function bound(string $sql, array $args): PDOStatement
{
    if (str_contains($sql, 'ROUND(SUM(points), 6)')) $GLOBALS['boards']++;
    $st = $GLOBALS['pdo']->prepare($sql);
    foreach (array_values($args) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    return $st;
}
function rows(string $sql, array $args = []): array { return bound($sql, $args)->fetchAll(); }
function val(string $sql, array $args = []) { $r = rows($sql, $args)[0] ?? null; return $r === null ? null : reset($r); }
function registered_servers(): array { return [1=>['name'=>'Climb', 'mode'=>'climb'], 2=>['name'=>'Mixed', 'mode'=>'mixed']]; }
function climb_ready(): bool { return true; }
function climb_marked_servers(array $sids): array { return []; }
function climb_counted_cond(string $table = 'zs_climb_times', ?bool $marked = null): string { return ''; }
function climb_counted_sql(string $table = 'zs_climb_times', ?bool $marked = null): string { return ''; }
function t(string $k, ...$a): string { return $k; }
function fmt_num($n, int $d = 0): string { return number_format((float) $n, $d, '.', ''); }
function fmt_hours($s): string { return (string) $s; }
function fmt_date($d, bool $time = true): string { return (string) $d; }
// 7.7.0: no JSON column in SQLite here (the ratings are checked below with account_fight_numbers)
function has_column(string $t, string $c): bool { return false; }
function count_label(int $n, string $a, string $b, string $c, string $d, string $e): string { return "$n $b"; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE zs_players (server_id INT, profile_id INT, points INT, rank_pos INT, playtime_sec INT, last_seen TEXT,'
    . ' kills INT DEFAULT 0, deaths INT DEFAULT 0, shots INT DEFAULT 0, hits INT DEFAULT 0)');
// 7.8.0: every time two finish-line crossings of three attempts (the Climb card sums them)
$pdo->exec('CREATE TABLE zs_climb_times (server_id INT, account_id INT, map_name TEXT, climb_mode TEXT, best_ticks INT, rank_pos INT, points REAL,'
    . ' finishes INT DEFAULT 2, runs INT DEFAULT 3)');
mt_srand(770);
$ins = $pdo->prepare('INSERT INTO zs_climb_times (server_id, account_id, map_name, climb_mode, best_ticks, rank_pos, points) VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach ([1, 2] as $sid) {
    for ($a = 1; $a <= 300; $a++) {
        // ties: every tenth account has the points and the records of the one before
        $seed = $a % 10 === 0 ? $a - 1 : $a;
        mt_srand($seed * 31 + $sid);
        $maps = mt_rand(1, 12);
        for ($m = 0; $m < $maps; $m++) {
            $ins->execute([$sid, $a, "map_$m", 'pure', 1000 + $m, $m < 2 && $seed % 7 === 0 ? 1 : 3, round(mt_rand(0, 100000) / 1000, 3)]);
        }
        // a SAVE time counts for no PURE place
        $ins->execute([$sid, $a, 'map_x', 'save', 900, 1, 50.0]);
    }
}
// the account: twelve profiles on the first server, eight on the second (tied ones among them)
$profiles = [];
foreach ([[1, [5, 9, 10, 20, 30, 41, 77, 100, 150, 199, 200, 299]], [2, [1, 2, 3, 49, 50, 60, 70, 250]]] as [$sid, $ids]) {
    foreach ($ids as $id) {
        $profiles[] = ['server_id'=>$sid, 'profile_id'=>$id, 'name'=>"p$id"];
        $pdo->exec("INSERT INTO zs_players (server_id, profile_id, points, rank_pos, playtime_sec, last_seen, kills, deaths, shots, hits)"
            . " VALUES ($sid, $id, 1000, 0, 0, '2026-12-10', 30, 12, 400, 90)");
    }
}

// the places as the query of before gave them, one profile at a time
$expected = [];
foreach ($profiles as $p) {
    $sum = "SELECT account_id, ROUND(SUM(points), 6) AS pts, SUM(rank_pos=1) AS recs FROM zs_climb_times WHERE server_id=? AND climb_mode='pure' AND best_ticks>0";
    $expected[$p['server_id'] . ':' . $p['profile_id']] = '#' . (1 + (int) val("SELECT COUNT(*) FROM ($sum GROUP BY account_id) t, ($sum AND account_id=? GROUP BY account_id) m
        WHERE t.pts>m.pts OR (t.pts=m.pts AND (t.recs>m.recs OR (t.recs=m.recs AND t.account_id<m.account_id)))", [$p['server_id'], $p['server_id'], $p['profile_id']]));
}
$GLOBALS['boards'] = 0;
$numbers = account_numbers($profiles);
$got = array_map(static fn(array $n): string => (string) $n['stats']['acc_climb_place'], $numbers);
check($got === $expected, 'the places of 20 profiles on two servers are those of before (ties included)');
check($GLOBALS['boards'] === 2, 'the board is summed in one query a server (' . $GLOBALS['boards'] . ', before: 20)');
check((int) substr($got['1:10'], 1) === (int) substr($got['1:9'], 1) + 1 && (int) substr($got['2:50'], 1) === (int) substr($got['2:49'], 1) + 1,
    'two accounts with the same points and records: the lower number first, one place apart');
// one profile: one query
$GLOBALS['boards'] = 0;
account_numbers([$profiles[0]]);
check($GLOBALS['boards'] === 1, 'one profile: one query');
// 7.7.0: the cards - Climb: maps and records apart; mixed: its rating and K/D too; a server of fights: the rating of
// the family played most, K/D and accuracy (each with what it is made of)
$n = $numbers['1:5']['stats'];
// 7.8.0: four rows as the card of the fights: the finish-line crossings and the attempts of every map and mode
check(array_keys($n) === ['acc_climb_points', 'acc_climb_place', 'acc_maps_done', 'acc_records', 'acc_finishes', 'acc_attempts', 'time_climbed', 'last_seen'],
    'a Climb card: ' . implode(', ', array_keys($n)));
$times = (int) val('SELECT COUNT(*) FROM zs_climb_times WHERE server_id=1 AND account_id=5');
check($n['acc_finishes'] === (string) (2 * $times) && $n['acc_attempts'] === (string) (3 * $times), 'the crossings and the attempts of all its times');
$n = $numbers['2:1']['stats'];
check(array_keys($n) === ['acc_climb_points', 'acc_climb_place', 'acc_maps_done', 'acc_records', 'Glicko', 'st_kd', 'play_time', 'last_seen'], 'a mixed card: ' . implode(', ', array_keys($n)));
check($n['st_kd'] === ['2.50', '30 / 12'], 'K/D with its kills and deaths');
$f = account_fight_numbers(['kills' => 7, 'deaths' => 0, 'shots' => 200, 'hits' => 51, 'ratings' => json_encode([
    'ffa' => ['glicko' => 1500.4, 'glicko_rd' => 80, 'glicko_games' => 3, 'mmr' => 1490, 'mmr_games' => 3],
    'team' => ['glicko' => 1623.6, 'glicko_rd' => 45.2, 'glicko_games' => 40, 'mmr' => 1711, 'mmr_games' => 38]])]);
check($f['Glicko'] === ['1624 ±45', 'rf_team: 40 games'] && $f['MMR'] === ['1711', 'rf_team: 38 games'], 'the rating of the family played most');
check($f['st_kd'][0] === '7.00' && $f['st_acc'] === ['25.5%', '51 / 200'], 'no deaths: K/D is the kills; accuracy in per cent');
$f = account_fight_numbers(['kills' => 0, 'deaths' => 0, 'shots' => 0, 'hits' => 0, 'ratings' => 'null']);
check($f['Glicko'][0] === '–' && $f['MMR'][0] === '–' && $f['st_kd'][0] === '–' && $f['st_acc'][0] === '–', 'a profile without fights: dashes');
echo "Account places OK\n";
