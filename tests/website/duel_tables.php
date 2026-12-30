<?php
// php tests/website/duel_tables.php: the cross table of the weapons (lib/duels.php) and the duels of a profile with other players.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
foreach (['charts', 'stats'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require_once ZS_ROOT . '/pages/player_stats.php';
moderation_site('guest');

// a table as lines of text: the weapons of the top, then a line for each row
$read = static function (string $html): array {
    preg_match_all('~<tr>(.*?)</tr>~s', $html, $rows);
    return array_map(static fn(string $r): string => implode(' | ', array_map(static fn(string $c): string => strip_tags($c), preg_split('~(?<=</t[hd]>)~', $r, -1, PREG_SPLIT_NO_EMPTY))), $rows[1]);
};
same('', duel_grid([]) . duel_grid([['ak', 'aug', 0], ['ak'], 'x', [1, 2, 3]]), 'nothing to show');
$of = [['ak', 'deagle', 3], ['deagle', 'ak', 9], ['deagle', 'deagle', 1], ['deagle', 'deagle', 1], ['spas', 'ak', 2]];
same([' | Desert Eagles | AK-74 | Spas-12 | Total', 'Desert Eagles | 2 | 9 |  | 11', 'AK-74 | 3 |  |  | 3', 'Spas-12 |  | 2 |  | 2', 'Total | 5 | 11 |  | 16'], $read(duel_grid($of)),
    'of a server: the same weapons on both sides, the most used first, with their sums');
$two = duel_grid($of, 2);
same([' | Desert Eagles | AK-74 | Total', 'Desert Eagles | 2 | 9 | 11', 'AK-74 | 3 |  | 3', 'Total | 5 | 11 | 16'], $read($two), 'only the most used: the sums are of all');
check(str_contains($two, 'The 2 most used weapons are shown.') && !str_contains(duel_grid($of), 'most used weapons'), 'and it says so');
$own = duel_grid([['ak', 'spas', 7, 2], ['ak', 'deagle', 1, 1], ['ruger', 'spas', 0, 4]], 21, true);
same([' | Spas-12 | Desert Eagles | Total', 'AK-74 | 7:2 | 1:1 | 8:3', 'Ruger 77 | 0:4 |  | 0:4', 'Total | 7:6 | 1:1 | 8:7'], $read($own), 'of a player: his weapons against theirs, kills : deaths');
check(str_contains($own, 'class="dw2" title="AK-74 &gt; Spas-12:') && str_contains($own, 'class="dl3"') && str_contains($own, 'class="de"'), 'green where he wins, red where he loses');
same(['de', 'dw1', 'dw2', 'dw3', 'dl1', 'dl3'], [duel_class(4, 4), duel_class(6, 5), duel_class(7, 3), duel_class(9, 1), duel_class(5, 6), duel_class(0, 1)], 'the clearer, the stronger');

// the players he fought most
q("UPDATE zs_players SET name = 'Zed' WHERE profile_id = 20");
$fights = [['id' => 10, 'kills' => 6, 'deaths' => 2, 'damage' => 900, 'damage_taken' => 300, 'won' => 40, 'lost' => 10, 'last' => '2026-12-20T10:00:00'],
    ['id' => 20, 'kills' => 1, 'deaths' => 4, 'damage' => 100, 'damage_taken' => 500, 'won' => 2, 'lost' => 30, 'last' => ''], ['kills' => 5], 'x'];
$shown = static function (bool $noActivity, array $list) use ($read): array {
    ob_start();
    player_rivals($list, 30, $noActivity);
    return $read((string) ob_get_clean());
};
$rows = $shown(false, $fights);
same(3, count($rows), 'a row for each player, nothing for a damaged one');
same(['Mod | 6 | 2 | 75% | 900 | 300 | +30 | 2026-12-20', 'Zed | 1 | 4 | 20% | 100 | 500 | -28 | –'], [str_replace("\u{2212}", '-', $rows[1]), str_replace("\u{2212}", '-', $rows[2])], 'the numbers of each');
check(!str_contains(implode($shown(true, $fights)), '2026-12-20'), 'no day of the last fight of a player who hides when he plays');
same([], $shown(false, []), 'no section without fights');
echo "Duel tables OK\n";
