<?php
// php tests/website/thumb_scope.php: 7.7.0 (audit WWW-23). The picture of a map is drawn with the textures and
// sceneries of the server of its map file (lib/thumb.php thumb_draw, thumb_texture, thumb_scenery), and a server with
// folders of textures and sceneries of its own has a key of its own (thumb_scope): one map file in two servers whose
// textures differ no longer shares one picture. The first server and the servers with its folders keep the keys of
// before (no picture drawn again). The folders of three servers in the temporary directory; a map of the game server
// next to this repository draws the pictures when there is one (else only the keys are checked).
declare(strict_types=1);
define('ZS_ROOT', dirname(__DIR__, 2) . '/website');
require __DIR__ . '/../../website/lib/assets.php';
require __DIR__ . '/../../website/lib/thumb.php';
require __DIR__ . '/../../website/lib/pms.php';

$root = sys_get_temp_dir() . '/zs-scope-' . bin2hex(random_bytes(6));
$GLOBALS['cfg'] = ['servers'=>[1=>'One', 2=>'Two', 3=>'Three'], 'asset_dirs'=>[],
    'server_asset_dirs'=>[1=>[$root . '/one'], 2=>[$root . '/two'], 3=>[$root . '/one']]];
function cfg(string $key, $fallback = null) { return $GLOBALS['cfg'][$key] ?? $fallback; }
function server_id(): int { return 1; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
// the average colour of a picture: [r, g, b]
function average($im): array
{
    $sum = [0, 0, 0];
    $w = imagesx($im);
    $h = imagesy($im);
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
        $c = imagecolorat($im, $x, $y);
        $sum[0] += ($c >> 16) & 255;
        $sum[1] += ($c >> 8) & 255;
        $sum[2] += $c & 255;
    }
    return array_map(static fn(int $v): int => (int) round($v / ($w * $h)), $sum);
}
function texture(string $file, array $rgb): void
{
    $im = imagecreatetruecolor(32, 32);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    imagepng($im, $file);
}

try {
    foreach (['one', 'two'] as $s) foreach (['maps', 'textures', 'scenery-gfx'] as $sub) mkdir("$root/$s/$sub", 0777, true);
    // ---- the keys
    check(thumb_scope(1) === '' && thumb_scope(3) === '', 'the first server and a server with its folders: the keys of before');
    check(thumb_scope(2) !== '' && thumb_scope(2) === thumb_scope(2), 'a server with folders of its own: a part of the key of its own');
    check(thumb_key('a.pms', 10, 20) === thumb_key('a.pms', 10, 20, thumb_scope(1)), 'without a part the key is the key of 7.6');
    check(thumb_key('a.pms', 10, 20, thumb_scope(1)) !== thumb_key('a.pms', 10, 20, thumb_scope(2)), 'one map file, two keys where the folders differ');

    // ---- the pictures: the same map file in both servers, a red texture in one and a blue one in the other
    $maps = glob(__DIR__ . '/../../../../maps/*.pms') ?: [];
    $map = null;
    foreach ($maps as $f) if (filesize($f) > 1000 && filesize($f) <= 300000) { $map = $f; break; }
    if ($map === null || !function_exists('imagecreatetruecolor')) {
        echo "[SKIP] no map of the game server here (or no GD): the pictures are not drawn\n";
    } else {
        $name = pathinfo($map, PATHINFO_FILENAME);
        foreach (['one', 'two'] as $s) {
            copy($map, "$root/$s/maps/$name.pms");
            touch("$root/$s/maps/$name.pms", 1700000000);
        }
        $tex = pathinfo((string) pms_read($map)['texture'], PATHINFO_FILENAME) . '.png';
        texture("$root/one/textures/$tex", [220, 20, 20]);
        texture("$root/two/textures/$tex", [20, 20, 220]);
        $one = thumb_source($name, 1);
        $two = thumb_source($name, 2);
        check($one !== null && $two !== null && $one[1] !== $two[1] && $one[2] === 1 && $two[2] === 2, 'thumb_source: the file of each server, two keys, the server');
        $red = average(thumb_draw($one[0], 96, $one[2]));
        $blue = average(thumb_draw($two[0], 96, $two[2]));
        check($red !== $blue && $red[0] - $red[2] > $blue[0] - $blue[2], sprintf('each server draws with its own texture (rgb %s / %s)', implode(',', $red), implode(',', $blue)));
        // drawn from a page of server 1 (or the tool, whose page is the first server): the textures of the map's server
        check(average(thumb_draw($two[0], 96, 2)) === $blue && average(thumb_draw($two[0], 96)) === $red, 'the server of the map, not the page, picks the textures');
    }
} finally {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) {
        if ($f->isFile()) @unlink($f->getPathname()); else @rmdir($f->getPathname());
    }
    @rmdir($root);
}
echo "Thumb scope OK\n";
