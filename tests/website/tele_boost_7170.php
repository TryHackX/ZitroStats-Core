<?php
declare(strict_types=1);
// 7.17.0: the ways of a boost's parts - dx any/left/right, dy any/up/down - are checked, kept only when they are not
// "any" and told to the game after the b ("bau"); a boost without ways stays "b" with the keys of 7.16.0.
// Run: php tests/website/tele_boost_7170.php
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/tele.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

$rect = fn(int $x): array => ['type' => 'rect', 'x' => $x, 'y' => 0, 'w' => 40, 'h' => 40];
$in = ['v' => 2, 'tunnels' => [], 'pads' => [
    ['id' => 'P1', 'mode' => 'boost', 'kx' => 2, 'ky' => 2.5, 'dy' => 'up', 'shape' => $rect(0)],
    ['id' => 'P2', 'mode' => 'boost', 'kx' => 2, 'ky' => 1, 'dx' => 'right', 'dy' => 'any', 'shape' => $rect(100)],
    ['id' => 'P3', 'mode' => 'boost', 'kx' => 1, 'ky' => 2, 'dx' => 'left', 'dy' => 'down', 'shape' => $rect(200)],
    ['id' => 'P4', 'mode' => 'boost', 'kx' => 1.5, 'ky' => 1.5, 'dx' => 'any', 'shape' => $rect(300)],
    ['id' => 'P5', 'mode' => 'boost', 'kx' => 1.5, 'ky' => 1.5, 'dx' => 'sideways', 'dy' => 7, 'shape' => $rect(400)],
    ['id' => 'P6', 'mode' => 'set', 'angle' => 90, 'power' => 6, 'dx' => 'left', 'shape' => $rect(500)],
]];
$err = [];
$set = tele_clean($in, $err);
check($set !== null, 'a set with ways passes ' . implode(' ', $err));
[$p1, $p2, $p3, $p4, $p5, $p6] = $set['pads'];
check(($p1['dy'] ?? null) === 'up' && !array_key_exists('dx', $p1), 'up only is kept, "any" across is not');
check(($p2['dx'] ?? null) === 'right' && !array_key_exists('dy', $p2), 'right only is kept, "any" is not');
check(($p3['dx'] ?? null) === 'left' && ($p3['dy'] ?? null) === 'down', 'left and down are kept');
check(array_keys($p4) === ['id', 'color', 'trigger', 'flag', 'mode', 'kx', 'ky', 'arm', 'shape'], 'a boost without ways keeps the keys of 7.16.0');
check(!array_key_exists('dx', $p5) && !array_key_exists('dy', $p5), 'unknown ways count as both ways');
check(!array_key_exists('dx', $p6) && $p6['mode'] === 'set', 'a launch pad has no ways');
$text = tele_game_text($set, 9, '');
check(str_contains($text, ';P,P1,a,a,10,bau,20,25,r,0,0,40,40;'), 'up only: bau ' . $text);
check(str_contains($text, ';P,P2,a,a,10,bra,20,10,r,100,0,40,40;'), 'right only: bra');
check(str_contains($text, ';P,P3,a,a,10,bld,10,20,r,200,0,40,40;'), 'left and down: bld');
check(str_contains($text, ';P,P4,a,a,10,b,15,15,r,300,0,40,40;') && str_contains($text, ';P,P5,a,a,10,b,15,15,r,400,0,40,40;'),
    'no ways: b as in 7.16.0');
check(str_ends_with($text, ';P,P6,a,a,10,s,90,60,r,500,0,40,40'), 'the launch pad as before');
foreach (['tle_boost_dx', 'tle_boost_dy', 'tle_dir_any', 'tle_dir_left', 'tle_dir_right', 'tle_dir_up', 'tle_dir_down'] as $k) {
    check(t($k) !== $k && t($k) !== '', 'the editor text ' . $k);
}
