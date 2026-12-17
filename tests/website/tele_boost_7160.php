<?php
declare(strict_types=1);
// 7.16.0: a boost zone - a pad of the mode boost, with its multipliers across (kx) and up and down (ky) - is checked,
// kept without an angle and told to the game as "b" with both multipliers in tenths; the other pads stay as they were.
// Run: php tests/website/tele_boost_7160.php
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/tele.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

$rect = ['type' => 'rect', 'x' => 0, 'y' => 0, 'w' => 40, 'h' => 40];
$circle = ['type' => 'circle', 'x' => 200, 'y' => 0, 'r' => 30];
$in = ['v' => 2, 'tunnels' => [], 'pads' => [
    ['id' => 'P1', 'mode' => 'boost', 'kx' => 1.5, 'ky' => 1.2, 'arm' => 1, 'angle' => 45, 'shape' => $rect],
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
$odd['pads'][0] = ['id' => 'P1', 'mode' => 'warp', 'angle' => 10, 'power' => 5, 'shape' => $rect];
$set = tele_clean($odd, $err);
check($set !== null && $set['pads'][0]['mode'] === 'set', 'an unknown mode is read as a launch pad');
echo "tele boost OK\n";
