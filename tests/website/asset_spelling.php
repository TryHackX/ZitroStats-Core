<?php
// php tests/website/asset_spelling.php: a file of the game whose name on disk is spelled another way (lib/assets.php
// asset_find): the spelling asked for comes first, then small letters, then what the folder has; what the folder said is
// kept until it changes, "none" only for a minute. On Windows, where the letter case of a name does not matter, only the
// kept answers are checked.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/apcu.inc';
$dir = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/zs-assets-' . bin2hex(random_bytes(5));
define('ZS_ROOT', $dir . '/site');
mkdir($dir . '/textures', 0700, true);
register_shutdown_function(static function () use ($dir): void {
    array_map('unlink', glob($dir . '/textures/*'));
    rmdir($dir . '/textures');
    rmdir($dir);
});
function cfg(string $key, $default = null) { return $key === 'asset_dirs' ? [$GLOBALS['dir']] : $default; }
function server_id(): int { return 1; }
require dirname(__DIR__, 2) . '/website/lib/assets.php';
$found = static fn(string $name): ?string => ($f = asset_find('texture', $name)) === null ? null : basename($f);
foreach (['Stone.BMP', 'river.bmp', 'Wood.png', 'wood.bmp'] as $f) file_put_contents("$dir/textures/$f", 'x');
touch($dir . '/textures', 1700000000);
clearstatcache();

same('river.bmp', $found('river.bmp'), 'no .png of it: the picture itself');
same('Wood.png', $found('wood.bmp'), 'the .png of the game before the .bmp, in any spelling');
same(null, $found('none.bmp'), 'no such picture');
$none = $GLOBALS['apcu_ttl'][array_search('', $GLOBALS['apcu'], true)];
check($none > 0 && $none <= 60, 'that a file is not there is kept for a minute at most');
if (is_file($dir . '/textures/STONE.bmp')) {
    // the folder of Windows answers every spelling itself
    same('Stone.BMP', $found('stone.bmp'), 'the name on disk');
} else {
    same('Stone.BMP', $found('sTONE.bmp'), 'found by reading the folder');
    same(3600, $GLOBALS['apcu_ttl'][array_search('Stone.BMP', $GLOBALS['apcu'], true)], 'and kept for an hour');
    file_put_contents($dir . '/textures/stone.bmp', 'x');
    same('stone.bmp', $found('stone.bmp'), 'the spelling asked for before another one');
    unlink($dir . '/textures/stone.bmp');
}
// the answer kept for the folder as it is; a new time of the folder asks again
$key = array_search('', $GLOBALS['apcu'], true);
file_put_contents($dir . '/textures/NEW.png', 'x');
touch($dir . '/textures', 1700000000);
clearstatcache();
same('', asset_spelling($dir . '/textures', 'none.png'), 'the folder is not read again while its time is the same');
touch($dir . '/textures', 1700000100);
clearstatcache();
$count = count($GLOBALS['apcu']);
asset_spelling($dir . '/textures', 'none.png');
same($count + 1, count($GLOBALS['apcu']), 'a changed folder is asked anew');
echo "Asset spelling OK\n";
