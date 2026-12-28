<?php
// php tests/website/pms_read_limit.php: 7.7.0 (audit WWW-22). The reader of a map file for the pictures and the frame of
// the map view (lib/thumb.php pms_read) asks the size first and reads no more than a map file may have (PMS_MAX_BYTES,
// the limit of the details of lib/pms.php): a large file in a folder of maps is refused before a byte is read. Both
// readers agree about a small made-up map.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/thumb.php';
require __DIR__ . '/../../website/lib/pms.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function refused(string $file): string
{
    try {
        pms_read($file);
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}

$dir = sys_get_temp_dir() . '/zs-pms-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    // one byte past the limit: refused, and the memory shows nothing of it was read
    $big = $dir . '/big.pms';
    $h = fopen($big, 'wb');
    ftruncate($h, PMS_MAX_BYTES + 1);
    fclose($h);
    $before = memory_get_usage();
    $why = refused($big);
    check($why === 'bad map file', 'a file past PMS_MAX_BYTES is refused (' . $why . ')');
    check(memory_get_peak_usage() - $before < PMS_MAX_BYTES / 2, 'without being read');
    // a short file and a missing one: refused as before
    file_put_contents($dir . '/short.pms', str_repeat("\0", 50));
    check(refused($dir . '/short.pms') === 'short map file', 'a short file');
    check(refused($dir . '/none.pms') === 'bad map file', 'a missing file');
    file_put_contents($dir . '/small.pms', small_map('zs_test.bmp'));
    $m = pms_read($dir . '/small.pms');
    $d = pms_details(small_map('zs_test.bmp'));
    check(count($m['polys']) === 10 && $m['texture'] === 'zs_test.bmp' && $m['polys'][0]['a1'] === -400.0, 'the reader of the pictures: the polygons and the texture of a map');
    check($d['polygons'] === 10 && $d['texture'] === 'zs_test.bmp' && $d['width'] === 800 && $d['height'] === 500 && $d['spawns'] === [1 => 1, 2 => 1, 5 => 1, 6 => 1],
        'the reader of the details: the same, its size and its spawn points');
    file_put_contents($dir . '/cut.pms', substr(small_map(), 0, 500));
    check(refused($dir . '/cut.pms') === 'bad polygon count', 'a map cut in the middle of its polygons');
} finally {
    foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}
echo "PMS read limit OK\n";
