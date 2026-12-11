<?php
// php tests/website/pack_files_inside.php: 7.7.0 (audit WWW-04). The archives of All maps take a file only from its
// own folder, as one asset does (lib/assets.php asset_find): a link in maps/, textures/ or scenery-gfx/ that leads out
// of its folder is left out of the list of the archive (lib/allmaps.php allmaps_pack_files), and a download stops at
// such a file (lib/zipstream.php zip_stored_send). A link inside the folder still counts. Where links cannot be made
// (Windows without the right to make them) only the plain files are checked.
declare(strict_types=1);
require __DIR__ . '/../../website/lib/zipstream.php';
require __DIR__ . '/../../website/lib/assets.php';
require __DIR__ . '/../../website/lib/allmaps.php';

$root = sys_get_temp_dir() . '/zs-pack-' . bin2hex(random_bytes(6));
$GLOBALS['ZS_CFG'] = ['servers' => [1 => ['name' => 'Test']], 'asset_dirs' => [$root . '/game']];
function cfg(string $k, $d = null) { return $GLOBALS['ZS_CFG'][$k] ?? $d; }
function server_id(): int { return 1; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

foreach (['game/maps', 'game/textures', 'game/scenery-gfx', 'secret'] as $d) mkdir($root . '/' . $d, 0777, true);
file_put_contents($root . '/game/maps/ctf_A.pms', str_repeat('a', 100));
file_put_contents($root . '/game/textures/rock.png', str_repeat('t', 50));
file_put_contents($root . '/secret/passwords.pms', str_repeat('s', 70));
file_put_contents($root . '/secret/key.png', str_repeat('k', 30));
try {
    $links = @symlink($root . '/secret/passwords.pms', $root . '/game/maps/ctf_Out.pms')
        && @symlink($root . '/secret/key.png', $root . '/game/textures/out.png')
        && @symlink($root . '/game/maps/ctf_A.pms', $root . '/game/maps/ctf_Same.pms');
    check(zip_file_inside($root . '/game/maps/ctf_A.pms'), 'a plain file is inside its folder');
    check(!zip_file_inside($root . '/game/maps/ctf_None.pms'), 'a missing file is not');
    $names = array_column(allmaps_pack_files(1)['full'], 'name');
    if (!$links) {
        check($names === ['maps/ctf_A.pms', 'textures/rock.png'], 'the archive lists the plain files');
        echo "[SKIP] no links can be made here: the links out of a folder are checked where they can be made\n";
    } else {
        check(!zip_file_inside($root . '/game/maps/ctf_Out.pms'), 'a link out of the folder is not inside it');
        check(zip_file_inside($root . '/game/maps/ctf_Same.pms'), 'a link to a file of the same folder is');
        check($names === ['maps/ctf_A.pms', 'maps/ctf_Same.pms', 'textures/rock.png'],
            'the archive leaves out the links that lead out of their folders: ' . implode(', ', $names));
        // a file of the layout that became a link out of its folder since: the download stops
        $entries = [];
        foreach (['ctf_A.pms', 'ctf_Same.pms'] as $f) {
            $file = $root . '/game/maps/' . $f;
            $entries[] = ['name' => 'maps/' . $f, 'file' => $file, 'size' => 100, 'mtime' => (int) filemtime($file), 'crc' => crc32(str_repeat('a', 100))];
        }
        $layout = zip_stored_layout($entries);
        ob_start();
        $ok = zip_stored_send($layout, 0, $layout['size'] - 1, 60);
        ob_end_clean();
        check($ok === 'ok', 'a link inside the folder is sent');
        unlink($root . '/game/maps/ctf_Same.pms');
        file_put_contents($root . '/secret/same-size.pms', str_repeat('a', 100));
        touch($root . '/secret/same-size.pms', $entries[1]['mtime']);
        symlink($root . '/secret/same-size.pms', $root . '/game/maps/ctf_Same.pms');
        ob_start();
        $ok = zip_stored_send($layout, 0, $layout['size'] - 1, 60);
        ob_end_clean();
        check($ok === 'changed', 'a file that leads out of its folder now stops the download');
    }
} finally {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) {
        if ($f->isLink() || $f->isFile()) @unlink($f->getPathname()); else @rmdir($f->getPathname());
    }
    @rmdir($root);
}
echo "Archive files inside their folders OK\n";
