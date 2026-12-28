"""A texture the browser cannot read (.tga) in the preview of a map: a picture made of it is kept by the browser for good,
the file itself, sent while the server is too busy to make the picture, is not (pages/preview.php).

    python tests/website/preview_texture.py      (ZS_PHP names another PHP; without PHP it is skipped)

The page runs on PHP's own web server over a made-up rotation of one map; the rest of the website is stood in for."""
import os
import shutil
import struct
import subprocess
import tempfile
import unittest
import zipfile
from pathlib import Path

from site_without_database import PHP, WEBSITE, Site

PAGE = r"""<?php
declare(strict_types=1);
define('ZS_ROOT', WEBSITE_FOLDER);
function cfg(string $key, $default = null) { return $key === 'data_dir' ? __DIR__ : $default; }
function get_str(string $k, int $max = 64): string { return mb_substr((string) ($_GET[$k] ?? ''), 0, $max); }
function all_servers_view(): bool { return false; }
function server_id(): int { return 1; }
function url(array $p): string { return '?' . http_build_query($p); }
function rotation_dir(int $sid): string { return __DIR__; }
// this website does not see the game folder: the files come out of the archive of the game host
function rotation_map_file(int $sid, array $row): ?string { return null; }
function rotation_catalog(int $sid): array
{
    return ['archive_id' => 'v1', 'rows' => [['name' => 'Map', 'members' => ['maps/Map.pms', 'textures/stone.tga', 'textures/wood.png']]]];
}

function client_rate_ok(string $what, int $limit, int $seconds): bool { return !is_file(__DIR__ . '/busy'); }
require ZS_ROOT . '/lib/assets.php';
require ZS_ROOT . '/lib/thumb.php';
require ZS_ROOT . '/pages/preview.php';
page_preview();
"""
# 2 x 2 pixels of 24 bits, the first line at the top
TGA = bytes([0, 0, 2]) + bytes(9) + struct.pack('<HHBB', 2, 2, 24, 0x20) + bytes(range(12))
PNG = b'\x89PNG\r\n\x1a\n'
STONE = '/index.php?p=preview&s=1&map=Map&rotation=1&v=v1&kind=texture&name=stone.tga'


def can_convert():
    ask = 'exit(function_exists("imagecreatefromtga") && class_exists("ZipArchive") ? 0 : 1);'
    return PHP and subprocess.run([PHP, '-d', 'xdebug.mode=off', '-r', ask], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0


@unittest.skipUnless(can_convert(), 'no PHP with GD and ZIP')
class TextureTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = tempfile.TemporaryDirectory(ignore_cleanup_errors=True)
        cls.addClassCleanup(tmp.cleanup)
        cls.root = Path(tmp.name)

        (cls.root / 'index.php').write_text(PAGE.replace('WEBSITE_FOLDER', repr(WEBSITE.as_posix())), 'utf-8')
        with zipfile.ZipFile(cls.root / 'rotation.zip', 'w') as z:
            z.writestr('maps/Map.pms', b'map')
            z.writestr('textures/stone.tga', TGA)
            z.writestr('textures/wood.png', PNG + b'made up')
            z.comment = b'v1'
        cls.site = Site(PHP, cls.root, cls.root)
        cls.addClassCleanup(cls.site.close)

    def test_texture(self):
        code, headers, _ = self.site.ask(STONE)
        self.assertEqual((code, headers['content-length']), (200, str(len(TGA))))
        self.assertIn('immutable', headers['cache-control'], 'the file at its own address never changes')
        plain = headers['etag']

        busy = self.root / 'busy'
        busy.touch()
        code, headers, _ = self.site.ask(STONE + '&png=1')
        self.assertEqual((code, headers['content-length']), (200, str(len(TGA))), 'no picture now: the file itself')
        self.assertEqual(headers['cache-control'], 'no-store', 'not kept as the picture')
        self.assertNotIn('etag', headers)

        busy.unlink()
        code, headers, text = self.site.ask(STONE + '&png=1')
        self.assertEqual((code, headers['content-type'], text[1:4]), (200, 'image/png', 'PNG'), 'the same address later: the picture')
        self.assertIn('immutable', headers['cache-control'])
        self.assertNotEqual(headers['etag'], plain)
        self.assertEqual(self.site.ask(STONE + '&png=1', If_None_Match=headers['etag'])[0], 304)

        busy.touch()
        self.addCleanup(busy.unlink)
        code, headers, text = self.site.ask(STONE + '&png=1')
        self.assertEqual(text[1:4], 'PNG', 'a picture made once is there also for a busy server')
        self.assertEqual(len(list((self.root / 'thumbs').glob('conv-*.png'))), 1)


if __name__ == '__main__':
    unittest.main()
