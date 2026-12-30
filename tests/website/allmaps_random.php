<?php
// php tests/website/allmaps_random.php: the random order of the Map archive (lib/allmaps.php allmaps_find). One draw has the
// same order on every page and when a map is added; another draw has another one; the filters stay as they are.
declare(strict_types=1);

require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/allmaps.php';

$names = [];
for ($i = 1; $i <= 200; $i++) $names[] = sprintf('%s_Test%03d', ['ctf', 'inf', 'Climb'][$i % 3], $i);
$index = ['names' => $names, 'sizes' => array_fill(0, 200, 1), 'times' => array_fill(0, 200, 1)];
$find = static fn(array $index, int $draw, string $q = ''): array => array_map(static fn(int $i): string => $index['names'][$i],
    allmaps_find($index, $q, '', null, '', null, '', 'random', [], $draw));

$one = $find($index, 7);
same($one, $find($index, 7), 'one draw is one order');
$sorted = $one;
sort($sorted);
$all = $names;
sort($all);
same($all, $sorted, 'every map once');
check($one !== $names, 'it is not the order of the names');
$two = $find($index, 8);
check($one !== $two, 'another draw is another order');
// not only blocks of it moved about: few maps keep the map after them
$after = static fn(array $l): array => array_combine(array_slice($l, 0, -1), array_slice($l, 1));
check(count(array_intersect_assoc($after($one), $after($two))) < 10, 'the neighbours change too');

// a map added between two pages moves no other
$more = $index;
$more['names'][] = 'ctf_Added';
$more['sizes'][] = $more['times'][] = 1;
same($one, array_values(array_diff($find($more, 7), ['ctf_Added'])), 'an added map moves no other');
$inf = array_values(array_filter($one, static fn(string $n): bool => str_starts_with($n, 'inf')));
same($inf, $find($index, 7, 'inf_'), 'a search keeps the order of the draw');

echo "OK: {$GLOBALS['checks']} checks\n";
