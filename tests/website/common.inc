<?php
// Shared by the tests of the website (tests/website/*.php). Not a test itself: the runner takes *.php only.
declare(strict_types=1);

// a test stops at its first check that fails; $GLOBALS['checks'] counts those that passed
$GLOBALS['checks'] = 0;
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    $GLOBALS['checks']++;
}

function same($want, $got, string $what): void
{
    check($want === $got, $what . ($want === $got ? '' : "\n  want " . var_export($want, true) . "\n  got  " . var_export($got, true)));
}

// The text of a source file with LF line ends. A checkout on Windows may hold CRLF, and a pattern or a text of several
// lines would not match code that is right.
function aft_source(string $path): string
{
    $text = file_get_contents($path);
    if ($text === false) throw new RuntimeException('cannot read ' . $path);
    return str_replace("\r\n", "\n", $text);
}

// The styles of a page of the panel, in the order a page loads them: assets/style.css, then assets/panel.css, which holds the
// rules nobody but an admin or a moderator needs.
function site_css(): string
{
    return aft_source(__DIR__ . '/../../website/assets/style.css') . "\n" . aft_source(__DIR__ . '/../../website/assets/panel.css');
}

// The bytes of a small made-up map, for the tests that would otherwise need a map of the game: a floor, two walls and
// two platforms (ten polygons) in one texture, a spawn point and a flag of each team, no scenery.
function small_map(string $texture = 'zs_test.bmp'): string
{
    $name = static fn(string $s, int $max): string => chr(strlen($s)) . str_pad($s, $max, "\0");
    $triangle = static function (array $points): string {
        $out = '';
        foreach ($points as [$x, $y]) $out .= pack('g4C4g2', $x, $y, 0, 1, 255, 255, 255, 255, $x / 64, $y / 64);
        return $out . str_repeat(pack('g3', 0, 0, 1), 3) . "\0";
    };
    $polygons = '';
    foreach ([[-400, 200, 400, 300], [-400, -200, -300, 200], [300, -200, 400, 200], [-200, 50, -50, 90], [50, -60, 200, -20]] as [$x0, $y0, $x1, $y1]) {
        $polygons .= $triangle([[$x0, $y0], [$x1, $y0], [$x1, $y1]]) . $triangle([[$x0, $y0], [$x1, $y1], [$x0, $y1]]);
    }
    $spawns = '';
    foreach ([[-250, 190, 1], [250, 190, 2], [-280, 190, 5], [280, 190, 6]] as [$x, $y, $team]) $spawns .= pack('V4', 1, $x, $y, $team);
    return pack('V', 11) . $name('Small map', 38) . $name($texture, 24) . pack('C8V', 90, 60, 40, 255, 30, 20, 10, 255, 190) . "\2\2\0\0" . pack('V', 0)
        . pack('V', strlen($polygons) / 121) . $polygons . pack('V2v', 100, 0, 0) . pack('V3', 0, 0, 0) . pack('V', strlen($spawns) / 16) . $spawns . pack('V', 0);
}
