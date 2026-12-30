"""The downloads of the map rotation: the ZIP of all of it is made of the files of the game folder while it is sent, one map
and its preview come from there too; only a website that does not see that folder takes the archive of the game host.

    python tests/website/rotation_download.py      (Pillow required; ZS_PHP names another PHP, without PHP it is skipped)

The worker of the game host (tools/map_rotation.py) writes the catalog, the page runs on PHP's own web server; the parts
of the website that need a database are stood in for."""
import io
import json
import os
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

from site_without_database import PHP, WEBSITE, Site

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from map_rotation_test import Worker, map_bytes, scenery_map

PAGE = r"""<?php
declare(strict_types=1);
define('ZS_ROOT', WEBSITE_FOLDER);
$GLOBALS['ZS_CFG'] = json_decode(file_get_contents(__DIR__ . '/../config.json'), true);
function cfg(string $key, $default = null) { return $GLOBALS['ZS_CFG'][$key] ?? $default; }
function read_json_file(string $path, array $default = [], int $depth = 64): array
{
    $v = is_file($path) ? json_decode((string) file_get_contents($path), true, $depth) : null;
    return is_array($v) ? $v : $default;
}
function is_admin(): bool { return false; }
function site_icon(string $k): string { return ''; }
function has_table(string $t): bool { return false; }
function page_error(int $code, string $text): void { http_response_code($code); echo $text; }
function rotation_hit(int $sid, string $kind): void { file_put_contents(__DIR__ . '/../hits.txt', "$sid $kind\n", FILE_APPEND); }
if (isset($_GET['fpm'])) { function fastcgi_finish_request(): bool { return true; } }
foreach (['servers', 'util', 'lang', 'site_settings', 'assets', 'thumb', 'pms', 'zipstream', 'allmaps', 'rotation', 'map_files', 'uploads'] as $lib) require ZS_ROOT . '/lib/' . $lib . '.php';
$_SESSION = ['lang' => 'en'];
if (isset($_GET['button'])) { echo rotation_zip_button(server_id()); exit; }
if (isset($_GET['zero'])) { echo json_encode([rotation_pack_build(server_id(), 0), rotation_pack_state(server_id())]); exit; }
if (get_str('p') === 'preview') { require ZS_ROOT . '/pages/preview.php'; page_preview(); exit; }
require ZS_ROOT . '/pages/maplist.php';
page_maplist();
"""
ZIP = '/index.php?p=maplist&s=%d&download=zip'
ONE = '/index.php?p=maplist&s=%d&download=map&map=%s'
BUTTON = '/index.php?button=1&s=%d'


@unittest.skipUnless(PHP, 'no PHP')
class RotationDownload(unittest.TestCase):
    """Server 1: the website sees the game folder. Server 2: it sees another installation, with a map of the same name."""

    def setUp(self):
        tmp = tempfile.TemporaryDirectory(ignore_cleanup_errors=True)
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.workers = {}
        for sid in (1, 2):
            game = self.root / ('game%d' % sid)
            for folder in ('maps', 'textures/edges', 'scenery-gfx', 'scripts/ZitroStats-Core'):
                (game / folder).mkdir(parents=True)
            for name in ('textures/a.png', 'textures/edges/a.png'):
                (game / name).write_bytes(name.encode() * 40)
            (game / 'maps/ctf_Aa.pms').write_bytes(map_bytes())
            (game / 'maps/ctf_Żaba.pms').write_bytes(map_bytes() + b'\0')
            # a map that lacks a scenery
            (game / 'maps/ctf_Bb.pms').write_bytes(scenery_map([b'none.png']))
            self.workers[sid] = Worker(game, self.root / ('exchange%d' % sid), sid == 2)
            self.order(sid, 'ctf_Bb', 'ctf_Żaba', 'ctf_Aa')
        other = self.root / 'other'
        (other / 'maps').mkdir(parents=True)
        (other / 'maps/ctf_Aa.pms').write_bytes(b'another map of this name')
        config = {'servers': {'1': 'One', '2': 'Two'}, 'data_dir': str(self.root / 'data'), 'language': 'en',
                  'rotation_dirs': {'1': str(self.root / 'exchange1'), '2': str(self.root / 'exchange2')},
                  'server_asset_dirs': {'1': [str(self.root / 'game1')], '2': [str(other)]}}
        (self.root / 'config.json').write_text(json.dumps(config), 'utf-8')
        for folder in ('data', 'site'):
            (self.root / folder).mkdir()
        (self.root / 'site/index.php').write_text(PAGE.replace('WEBSITE_FOLDER', repr(WEBSITE.as_posix())), 'utf-8')
        site = Site(PHP, self.root / 'site', self.root)
        self.addCleanup(site.close)
        self.site = site

    def order(self, sid, *names):
        """The game host lists these maps, in this order."""
        worker = self.workers[sid]
        (worker.root / 'mapslist.txt').write_text('\n'.join(names) + '\n', 'utf-8')
        worker.scan()
        worker.catalog()

    def ask(self, address, code=200, **headers):
        got, headers, body = self.site.ask_bytes(address, **headers)
        self.assertEqual(got, code, body[:300])
        return headers, body

    def unzip(self, body):
        with zipfile.ZipFile(io.BytesIO(body)) as z:
            self.assertIsNone(z.testzip())
            return {name: z.read(name) for name in z.namelist()}

    def state(self):
        return json.loads((self.root / 'data/rotation-pack-1.json').read_text())

    def test_the_whole_rotation(self):
        game = self.root / 'game1'
        self.assertFalse((self.root / 'exchange1/rotation.zip').exists())
        headers, whole = self.ask(ZIP % 1)
        self.assertEqual((headers['content-length'], headers['content-disposition']), (str(len(whole)), 'attachment; filename="soldat-rotation-1.zip"'))
        files = self.unzip(whole)
        wanted = ['maps/ctf_Aa.pms', 'maps/ctf_Bb.pms', 'maps/ctf_Żaba.pms', 'textures/a.png', 'textures/edges/a.png']
        self.assertEqual(list(files), ['mapslist_rotation.txt', *wanted, 'missing-assets.txt'], 'every file once, though two maps use the texture')
        for name in wanted:
            self.assertEqual(files[name], (game / name).read_bytes())
        self.assertEqual(files['mapslist_rotation.txt'].decode(), 'ctf_Bb\r\nctf_Żaba\r\nctf_Aa\r\n', 'in the order of the rotation')
        self.assertEqual(files['mapslist_rotation.txt'], self.ask('/index.php?p=maplist&s=1&download=txt')[1], 'as the TXT')
        self.assertEqual(files['missing-assets.txt'], b'ctf_Bb: scenery-gfx/none.png\r\n')
        self.assertIn('ZIP · %.1f KiB' % (len(whole) / 1024), self.ask(BUTTON % 1)[1].decode())
        # a download that broke off goes on
        headers, part = self.ask(ZIP % 1, 206, Range='bytes=50-', If_Range=headers['etag'])
        self.assertEqual((headers['content-range'], part), ('bytes 50-%d/%d' % (len(whole) - 1, len(whole)), whole[50:]))
        self.assertEqual(self.ask(ZIP % 1, 416, Range='bytes=%d-' % len(whole))[0]['content-range'], 'bytes */%d' % len(whole))
        self.assertEqual((self.root / 'hits.txt').read_text(), '1 download\n' * 2, 'the ZIP and the TXT count, the rest of a broken download does not')

        # the game shuffles its list at every start: another archive at once, without reading a file again
        self.assertGreater(self.state()['total'], 0)
        self.order(1, 'ctf_Aa', 'ctf_Bb', 'ctf_Żaba')
        again, shuffled = self.ask(ZIP % 1, Range='bytes=50-', If_Range=headers['etag'])
        self.assertNotEqual(again['etag'], headers['etag'])
        self.assertEqual(self.unzip(shuffled)['mapslist_rotation.txt'].decode(), 'ctf_Aa\r\nctf_Bb\r\nctf_Żaba\r\n')
        self.assertEqual((self.state()['total'], self.state()['variants']['rotation']['etag']), (0, again['etag'].strip('"')))

    def test_a_file_that_changes(self):
        self.ask(ZIP % 1)
        texture = self.root / 'game1/textures/a.png'
        texture.write_bytes(b'another texture')
        # the archive as it was laid out cannot be sent any more: the download breaks off, the next one has the new file
        with self.assertRaises(Exception):
            self.ask(ZIP % 1)
        self.assertEqual(self.unzip(self.ask(ZIP % 1)[1])['textures/a.png'], b'another texture')
        # gone before the game host looked again
        texture.unlink()
        with self.assertRaises(Exception):
            self.ask(ZIP % 1)
        files = self.unzip(self.ask(ZIP % 1)[1])
        self.assertNotIn('textures/a.png', files)
        self.assertEqual(files['missing-assets.txt'].decode().splitlines(),
                         ['ctf_Bb: scenery-gfx/none.png', 'ctf_Bb: textures/a.png', 'ctf_Żaba: textures/a.png', 'ctf_Aa: textures/a.png'])

    def test_while_the_files_are_read_for_the_first_time(self):
        done, state = json.loads(self.ask('/index.php?zero=1&s=1')[1])
        self.assertEqual((done, state['status'], state['done'], state['fresh']), (False, 'building', 0, False))
        # without PHP-FPM a click goes on with it; with it the page does, after it went out, and says so meanwhile
        self.assertRegex(self.ask(BUTTON % 1)[1].decode(), r'^<a [^>]+>.*ZIP</a>$')
        self.assertEqual(self.ask(BUTTON % 1 + '&fpm=1')[1].decode(), '<span class="dim small"> Preparing the archive: 0%</span>')
        self.assertRegex(self.ask(BUTTON % 1 + '&fpm=1')[1].decode(), r'ZIP · [\d.]+ KiB</a>$')
        self.assertEqual(self.state()['status'], 'ready')

    def test_one_map(self):
        game = self.root / 'game1'
        headers, body = self.ask(ONE % (1, 'ctf_Bb'))
        self.assertIn("filename*=UTF-8''ctf_Bb.zip", headers['content-disposition'])
        self.assertEqual(self.unzip(body), {'maps/ctf_Bb.pms': (game / 'maps/ctf_Bb.pms').read_bytes(), 'textures/a.png': (game / 'textures/a.png').read_bytes(),
                                            'textures/edges/a.png': (game / 'textures/edges/a.png').read_bytes(), 'missing-assets.txt': b'scenery-gfx/none.png\r\n'})
        self.ask(ONE % (1, 'ctf_None'), 404)
        revision = json.loads((self.root / 'exchange1/catalog.json').read_text('utf-8'))['archive_id']
        part = '/index.php?p=preview&s=1&map=ctf_Bb&rotation=1&v=%s&kind=%s&name=%s'
        self.assertEqual(self.ask(part % (revision, 'pms', ''))[1], (game / 'maps/ctf_Bb.pms').read_bytes())
        self.assertEqual(self.ask(part % (revision, 'edge', 'a.png'))[1], (game / 'textures/edges/a.png').read_bytes())
        (game / 'textures/b.png').write_bytes(b'of no map')
        self.ask(part % (revision, 'texture', 'b.png'), 404)

    def test_a_website_that_does_not_see_the_game_folder(self):
        archive = self.root / 'exchange2/rotation.zip'
        self.assertEqual(self.ask(ZIP % 2)[1], archive.read_bytes())
        self.assertIn('ZIP · %.1f KiB' % (archive.stat().st_size / 1024), self.ask(BUTTON % 2)[1].decode())
        # never the map of the same name of the installation it sees
        real = (self.root / 'game2/maps/ctf_Aa.pms').read_bytes()
        self.assertEqual(self.unzip(self.ask(ONE % (2, 'ctf_Aa'))[1])['maps/ctf_Aa.pms'], real)
        revision = json.loads((self.root / 'exchange2/catalog.json').read_text('utf-8'))['archive_id']
        self.assertEqual(self.ask('/index.php?p=preview&s=2&map=ctf_Aa&rotation=1&v=%s&kind=pms' % revision)[1], real)

        # the option --no-archive is not for this website: it has nothing of these files left
        self.workers[2].archive = False
        self.workers[2].catalog()
        (self.root / 'other/maps/ctf_Aa.pms').unlink()
        self.assertFalse(archive.exists())
        self.ask(ZIP % 2, 404)
        self.ask(ONE % (2, 'ctf_Aa'), 404)
        self.assertEqual(self.ask(BUTTON % 2)[1], b'', 'no button that leads nowhere')


if __name__ == '__main__':
    unittest.main()
