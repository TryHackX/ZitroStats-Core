<?php
// The cross table of the weapons (pages/weapons.php, map.php, player_stats.php, network.php): a row for each weapon of the one
// who kills, a column for each weapon of the one who dies. Of a server and of a map it says the kills; of a player his kills and
// his deaths with each weapon against each.
declare(strict_types=1);

function weapon_label(string $key): string
{
    return WEAPON_NAMES[$key] ?? ucfirst($key);
}

// $duels: [[weapon of the killer, of the victim, kills], ...]; $own: [[his weapon, theirs, his kills, his deaths], ...].
// $most: that many weapons, the most used first. '' without a duel.
function duel_grid(array $duels, int $most = 21, bool $own = false): string
{
    $cell = $rows = $cols = $all = $lost = $won = [];
    foreach ($duels as $d) {
        if (!is_array($d) || !is_string($d[0] ?? null) || !is_string($d[1] ?? null)) continue;
        [$a, $b] = $d;
        $k = max(0, (int) ($d[2] ?? 0));
        $l = $own ? max(0, (int) ($d[3] ?? 0)) : 0;
        if ($k + $l === 0) continue;
        $cell[$a][$b] = [($cell[$a][$b][0] ?? 0) + $k, ($cell[$a][$b][1] ?? 0) + $l];
        $rows[$a] = [($rows[$a][0] ?? 0) + $k, ($rows[$a][1] ?? 0) + $l];
        $cols[$b] = [($cols[$b][0] ?? 0) + $k, ($cols[$b][1] ?? 0) + $l];
        $won[$a] = ($won[$a] ?? 0) + $k + $l;
        $lost[$b] = ($lost[$b] ?? 0) + $k + $l;
        foreach ([$a, $b] as $w) $all[$w] = ($all[$w] ?? 0) + $k + $l;
    }
    if (!$cell) return '';
    // of a server both sides have the same weapons in the same order, so a pair and its mirror are easy to find; a player's own
    // few weapons stand against many of the others
    if (!$own) $won = $lost = $all;
    arsort($won);
    arsort($lost);
    $left = array_slice(array_keys($won), 0, $most);
    $top = array_slice(array_keys($lost), 0, $most);
    $max = 1;
    foreach ($left as $a) foreach ($top as $b) $max = max($max, array_sum($cell[$a][$b] ?? [0]));
    $text = static fn(array $v): string => $own ? fmt_num($v[0]) . '<i>:</i>' . fmt_num($v[1]) : ($v[0] > 0 ? fmt_num($v[0]) : '');
    $out = '<p class="dim small pad duel-help">' . h(t($own ? 'duel_help_own' : 'duel_help')) . '</p><div class="scroll"><table class="heatgrid duels' . ($own ? ' own' : '')
        . (count($top) > 12 ? ' many' : '') . '"><thead><tr><th></th>';
    foreach ($top as $b) $out .= '<th class="vert" scope="col"><span>' . h(weapon_label($b)) . '</span></th>';
    $out .= '<th class="vert sum" scope="col"><span>' . h(t('duel_sum')) . '</span></th></tr></thead><tbody>';
    foreach ($left as $a) {
        $out .= '<tr><th class="nowrap" scope="row">' . h(weapon_label($a)) . '</th>';
        foreach ($top as $b) {
            $v = $cell[$a][$b] ?? null;
            if ($v === null) {
                $out .= '<td class="h0"></td>';
                continue;
            }
            $pair = weapon_label($a) . ' > ' . weapon_label($b) . ': ';
            $out .= '<td class="' . ($own ? duel_class($v[0], $v[1]) : heat_class($v[0], $max)) . '" title="'
                . h($pair . ($own ? t('duel_own_cell', fmt_num($v[0]), fmt_num($v[1])) : fmt_num($v[0]))) . '">' . $text($v) . '</td>';
        }
        $out .= '<td class="sum">' . $text($rows[$a] ?? [0, 0]) . '</td></tr>';
    }
    $out .= '</tbody><tfoot><tr><th class="nowrap" scope="row">' . h(t('duel_sum')) . '</th>';
    $total = [0, 0];
    foreach ($cols as $v) $total = [$total[0] + $v[0], $total[1] + $v[1]];
    foreach ($top as $b) $out .= '<td class="sum">' . $text($cols[$b] ?? [0, 0]) . '</td>';
    $out .= '<td class="sum">' . $text($total) . '</td></tr></tfoot></table></div>';
    $more = max(count($won) - count($left), count($lost) - count($top));
    return $out . ($more > 0 ? '<p class="dim small pad">' . h(t('duel_most', $most)) . '</p>' : '');
}

// the colour of a duel of a player: green where he wins more of them, red where he loses more; stronger, the clearer it is
function duel_class(int $won, int $lost): string
{
    if ($won === $lost) return 'de';
    $share = $won / max(1, $won + $lost);
    $step = abs($share - 0.5) > 0.3 ? 3 : (abs($share - 0.5) > 0.12 ? 2 : 1);
    return ($share > 0.5 ? 'dw' : 'dl') . $step;
}
