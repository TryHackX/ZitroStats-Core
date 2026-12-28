<?php
declare(strict_types=1);
// The set of a map's teleports and pads as the website checks it and tells it to the game (lib/tele.php tele_clean and
// tele_game_text). A boost zone - a pad of the mode boost, with its multipliers across (kx) and up and down (ky) - is kept
// without an angle and told as "b" with both multipliers in tenths; the ways of its parts (dx any/left/right, dy any/up/down)
// are kept only when they are not "any" and told after the b ("bau"); the other pads stay as they are.
// Run: php tests/website/tele_sets.php
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/tele.php';

function cfg(string $key, $fallback = null) { return $fallback; }

$rect = fn(int $x): array => ['type' => 'rect', 'x' => $x, 'y' => 0, 'w' => 40, 'h' => 40];
$circle = ['type' => 'circle', 'x' => 200, 'y' => 0, 'r' => 30];
$in = ['v' => 2, 'tunnels' => [], 'pads' => [
    ['id' => 'P1', 'mode' => 'boost', 'kx' => 1.5, 'ky' => 1.2, 'arm' => 1, 'angle' => 45, 'shape' => $rect(0)],
    ['id' => 'P2', 'mode' => 'set', 'angle' => 90, 'power' => 6, 'shape' => $circle],
]];
$err = [];
$set = tele_clean($in, $err);
check($set !== null, 'a set with a boost zone passes ' . implode(' ', $err));
$p1 = $set['pads'][0];
check($p1['mode'] === 'boost' && $p1['kx'] === 1.5 && $p1['ky'] === 1.2 && !array_key_exists('angle', $p1)
    && !array_key_exists('k', $p1) && !array_key_exists('power', $p1), 'the boost keeps kx and ky, no angle');
check(array_keys($set['pads'][1]) === ['id', 'color', 'trigger', 'flag', 'mode', 'angle', 'power', 'arm', 'shape'],
    'a launch pad keeps its keys in their old order');
$text = tele_game_text($set, 7, '');
check(str_contains($text, ';P,P1,a,a,10,b,15,12,r,0,0,40,40;'), 'the game gets b with both multipliers in tenths: ' . $text);
check(str_ends_with($text, ';P,P2,a,a,10,s,90,60,c,200,0,30'), 'the launch pad as before');

$bad = $in;
$bad['pads'][0]['kx'] = 4.5;
check(tele_clean($bad, $err) === null && $err !== [], 'a boost over x4.0 is refused');
$bad = $in;
unset($bad['pads'][0]['ky']);
check(tele_clean($bad, $err) === null && $err !== [], 'a boost without its vertical multiplier is refused');
$odd = $in;
$odd['pads'][0] = ['id' => 'P1', 'mode' => 'warp', 'angle' => 10, 'power' => 5, 'shape' => $rect(0)];
$set = tele_clean($odd, $err);
check($set !== null && $set['pads'][0]['mode'] === 'set', 'an unknown mode is read as a launch pad');

// the ways of the parts of a boost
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
check(array_keys($p4) === ['id', 'color', 'trigger', 'flag', 'mode', 'kx', 'ky', 'arm', 'shape'], 'a boost without ways keeps the keys it always had');
check(!array_key_exists('dx', $p5) && !array_key_exists('dy', $p5), 'unknown ways count as both ways');
check(!array_key_exists('dx', $p6) && $p6['mode'] === 'set', 'a launch pad has no ways');
$text = tele_game_text($set, 9, '');
check(str_contains($text, ';P,P1,a,a,10,bau,20,25,r,0,0,40,40;'), 'up only: bau ' . $text);
check(str_contains($text, ';P,P2,a,a,10,bra,20,10,r,100,0,40,40;'), 'right only: bra');
check(str_contains($text, ';P,P3,a,a,10,bld,10,20,r,200,0,40,40;'), 'left and down: bld');
check(str_contains($text, ';P,P4,a,a,10,b,15,15,r,300,0,40,40;') && str_contains($text, ';P,P5,a,a,10,b,15,15,r,400,0,40,40;'),
    'no ways: b alone');
check(str_ends_with($text, ';P,P6,a,a,10,s,90,60,r,500,0,40,40'), 'the launch pad as before');

// a rectangle turned about its middle: kept with its degrees, told to the game as the polygon of its corners (the same
// corners as in the browser: tele_editor.py)
$flat = ['type' => 'rect', 'x' => 100, 'y' => 100, 'w' => 40, 'h' => 20, 'square' => false];
$pad = static function (array $shape) use (&$err): ?array {
    $err = [];
    return tele_clean(['v' => 2, 'tunnels' => [], 'pads' => [['id' => 'P1', 'mode' => 'set', 'angle' => 90, 'power' => 6, 'shape' => $shape]]], $err);
};
$set = $pad($flat + ['a' => 90]);
check($set !== null && $set['pads'][0]['shape']['a'] === 90.0, 'the turn is kept ' . implode(' ', $err));
check(str_ends_with($text = tele_game_text($set, 3, ''), ',s,90,60,p,4,110,130,110,90,130,90,130,130'), 'a quarter of a turn: ' . $text);
check(str_ends_with($text = tele_game_text($pad($flat + ['a' => 30]), 3, ''), ',p,4,97.7,111.3,132.3,91.3,142.3,108.7,107.7,128.7'), '30 degrees: ' . $text);
$set = $pad($flat + ['a' => 0]);
check(!array_key_exists('a', $set['pads'][0]['shape']) && str_ends_with(tele_game_text($set, 3, ''), ',r,100,100,40,20'), 'a straight one stays a rectangle');
foreach ([360, -5, 'x', NAN] as $a) check($pad($flat + ['a' => $a]) === null && $err !== [], 'no such turn: ' . $a);
$dot = ['type' => 'circle', 'x' => 101, 'y' => 101, 'r' => 1];
check(tele_shapes_meet($flat, $dot) && !tele_shapes_meet($flat + ['a' => 90], $dot), 'what it touches follows its turn');
foreach (['tle_boost_dx', 'tle_boost_dy', 'tle_dir_any', 'tle_dir_left', 'tle_dir_right', 'tle_dir_up', 'tle_dir_down'] as $k) {
    check(t($k) !== $k && t($k) !== '', 'the editor text ' . $k);
}
echo "Tele sets OK\n";
