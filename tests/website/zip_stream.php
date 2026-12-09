<?php
declare(strict_types=1);
// The archives written on the fly (website/lib/zipstream.php): every range of a stored archive is the same bytes
// as the whole one, the CRC-32 and the ZIP64 records read back with ZipArchive, a changed file breaks off.
require __DIR__.'/../../website/lib/zipstream.php';
date_default_timezone_set('UTC');

function zip_test_send(array $layout, int $first, int $last): string
{
    ob_start();
    $sent = -1;
    $state = zip_stored_send($layout, $first, $last, 60, 1, $sent);
    $out = (string) ob_get_clean();
    if ($state !== 'ok') throw new RuntimeException('send: '.$state);
    // the bytes sent are counted for the daily limit of the archives
    if ($sent !== strlen($out)) throw new RuntimeException('sent '.$sent.' of '.strlen($out).' bytes');
    return $out;
}

function zip_test_read(string $path, array $entries): void
{
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::CHECKCONS) !== true || $z->numFiles !== count($entries)) throw new RuntimeException('open '.basename($path));
    foreach (array_values($entries) as $i => $e) {
        $s = $z->statIndex($i);
        if ($s['name'] !== $e['name'] || $s['size'] !== strlen($e['data']) || $s['crc'] !== crc32($e['data'])
            || $z->getFromIndex($i) !== $e['data']) throw new RuntimeException('entry '.$e['name']);
    }
    $z->close();
}

if (zip_dos_time(0) !== [0, 33] || zip_dos_time(gmmktime(13, 37, 42, 7, 9, 2024)) !== [(13 << 11) | (37 << 5) | 21, (44 << 9) | (7 << 5) | 9]) {
    throw new RuntimeException('MS-DOS time');
}

$dir = sys_get_temp_dir().'/zs-zip-'.bin2hex(random_bytes(6));
mkdir($dir);
try {
    // one map: deflated where that is smaller, stored otherwise
    $small = [['name'=>'maps/ctf_Test.pms', 'data'=>str_repeat('soldat ', 900)], ['name'=>'textures/zażółć.png', 'data'=>random_bytes(700)]];
    file_put_contents($dir.'/map.zip', zip_build(array_map(static fn(array $e): array => [$e['name'], $e['data'], 1700000000], $small)));
    zip_test_read($dir.'/map.zip', $small);

    $entries = [];
    foreach (['maps/a.pms'=>3000, 'maps/zażółć.pms'=>0, 'textures/b.png'=>70000, 'textures/edges/c.png'=>1, 'scenery-gfx/d.bmp'=>5000] as $name => $size) {
        $file = $dir.'/'.count($entries).'.bin';
        $data = $size > 0 ? random_bytes($size) : '';
        file_put_contents($file, $data);
        clearstatcache();
        $entries[] = ['name'=>$name, 'file'=>$file, 'size'=>$size, 'mtime'=>(int) filemtime($file), 'crc'=>crc32($data), 'data'=>$data];
    }
    // the real limits, and limits a test lowers so that the ZIP64 records and fields are written
    foreach ([[0xFFFFFFFF, 0xFFFF], [4000, 3]] as [$wide, $many]) {
        $layout = zip_stored_layout($entries, $wide, $many);
        $size = $layout['size'];
        $whole = zip_test_send($layout, 0, $size - 1);
        if (strlen($whole) !== $size) throw new RuntimeException('length');
        foreach ([[0, 0], [1, 29], [30, 3100], [3000, $size - 2000], [$size - 30, $size - 1], [77, $size - 1], [$size - 1, $size - 1]] as [$a, $b]) {
            if (zip_test_send($layout, $a, $b) !== substr($whole, $a, $b - $a + 1)) throw new RuntimeException("range $a-$b");
        }
        if (str_contains($layout['tail'], "PK\x06\x06") !== ($wide !== 0xFFFFFFFF)) throw new RuntimeException('ZIP64 records');
        file_put_contents($dir.'/all.zip', $whole);
        zip_test_read($dir.'/all.zip', $entries);
    }
    // 7.5.0: an entry made on the spot (the missing-assets.txt of a list of maps) has its bytes and no file
    $text = "maps/zażółć.pms: textures/missing.png\r\n";
    $mixed = [$entries[0], ['name'=>'missing-assets.txt', 'size'=>strlen($text), 'mtime'=>1700000000, 'crc'=>crc32($text), 'data'=>$text]];
    $layout = zip_stored_layout($mixed);
    $whole = zip_test_send($layout, 0, $layout['size'] - 1);
    if (zip_test_send($layout, 40, $layout['size'] - 1) !== substr($whole, 40)) throw new RuntimeException('range of an entry made on the spot');
    file_put_contents($dir.'/mixed.zip', $whole);
    zip_test_read($dir.'/mixed.zip', $mixed);
    // a file changed after the layout: the download breaks off (its CRC-32 would not match), also when the
    // entry carries its bytes for the check above
    file_put_contents($entries[2]['file'], 'x');
    ob_start();
    $state = zip_stored_send(zip_stored_layout($entries), 0, PHP_INT_MAX, 60);
    ob_end_clean();
    if ($state !== 'changed') throw new RuntimeException('changed file: '.$state);
} finally {
    foreach (glob($dir.'/*') ?: [] as $f) unlink($f);
    rmdir($dir);
}
echo "ZIP archives: one map, ranges of the stored archive, CRC-32, ZIP64 records and a changed file OK.\n";
