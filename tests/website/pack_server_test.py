"""The archive server of All maps and of the map rotation (website/tools/pack_server.py) on the website's layout
of an archive: the signed links, the whole archive and its ranges, the admin's settings, the daily limit, the
slots, a client that stops reading, a file that changed, the rotation's own limits shared with PHP, and (with
ZS_PHP naming a PHP binary) the same bytes as lib/zipstream.php.

    ZS_PHP=/usr/bin/php python3 tests/website/pack_server_test.py
"""
import hashlib
import hmac
import http.client
import importlib.util
import io
import json
import os
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import unittest
import zipfile
import zlib
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('pack_server', ROOT / 'website' / 'tools' / 'pack_server.py')
ps = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(ps)

KEY = '5a' * 32
LOCAL = '7f000001'
PHP_SCRIPT = r"""<?php
declare(strict_types=1);
require $argv[1] . '/website/lib/zipstream.php';
$doc = json_decode((string) file_get_contents($argv[2]), true);
$entries = [];
foreach ($doc['files'] as $f) {
    [$name, $file, $size, $mtime, $crc, $dos] = $f;
    $entries[] = ['name' => $name, 'size' => $size, 'mtime' => $mtime, 'crc' => $crc, 'dos' => $dos] + ($file === null ? ['data' => $f[6]] : ['file' => $file]);
}
$layout = zip_stored_layout($entries);
ob_start();
$state = zip_stored_send($layout, 0, $layout['size'] - 1, 60);
file_put_contents($argv[3], ob_get_clean());
$small = zip_stored_layout($entries, 200, 2);
echo json_encode(['state' => $state, 'size' => $layout['size'], 'small_size' => $small['size'], 'small_tail' => bin2hex($small['tail'])]);
"""


def dos_of(t):
    """the MS-DOS date << 16 | time of a unix time, as lib/zipstream.php zip_dos() (local time)"""
    lt = time.localtime(max(t, 315532800))
    return ((min(lt.tm_year, 2107) - 1980) << 25 | lt.tm_mon << 21 | lt.tm_mday << 16
            | lt.tm_hour << 11 | lt.tm_min << 5 | lt.tm_sec // 2)


def network_hex(addr):
    return ps.network_of(addr)


class PackServerTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = Path(tempfile.mkdtemp(prefix='zs-pack-'))
        cls.data = cls.tmp / 'data'
        cls.data.mkdir()
        game = cls.tmp / 'game'
        for folder in ('maps', 'textures', 'scenery-gfx'):
            (game / folder).mkdir(parents=True)
        files = {'maps/ctf_Ash.pms': os.urandom(70000), 'maps/Zażółć.pms': b'B' * 50000, 'maps/empty.pms': b'',
                 'textures/rock.png': os.urandom(3000), 'scenery-gfx/big.bmp': os.urandom(24 << 20)}
        cls.contents = {}
        rows = []
        for name, data in files.items():
            path = game / name
            path.write_bytes(data)
            mtime = path.stat().st_mtime_ns // 1000000000
            rows.append([name, path.as_posix(), len(data), mtime, zlib.crc32(data), dos_of(mtime)])
            cls.contents[name] = data
        cls.rows = {'maps': [r for r in rows if r[0].startswith('maps/')], 'full': rows}
        # the rotation has two texts made on the spot, one before and one after its files
        cls.contents.update({'mapslist_rotation.txt': 'ctf_Ash\r\nZażółć\r\n'.encode(), 'missing-assets.txt': b'ctf_Ash: textures/none.png\r\n'})
        text = [[name, None, len(cls.contents[name]), 1700000000, zlib.crc32(cls.contents[name]), dos_of(1700000000), cls.contents[name].decode()]
                for name in ('mapslist_rotation.txt', 'missing-assets.txt')]
        cls.rotation = [text[0], *rows, text[1]]
        cls.srv = ps.Server(('127.0.0.1', 0), cls.data, min_rate=1 << 20, window=1, seconds=600)
        cls.port = cls.srv.server_address[1]
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()
        cls.srv.server_close()
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def setUp(self):
        (self.data / 'pack-transfer.key').write_text(KEY)
        self.settings()
        self.sizes = {}
        variants = {}
        for variant, rows in self.rows.items():
            etag = 'pk%s%d' % (variant, int(time.time() * 1000) % 1000000)
            (self.data / ('allmaps-pack-1-%s.json' % variant)).write_text(json.dumps({'etag': etag, 'files': rows}), encoding='utf-8')
            self.sizes[variant] = ps.build_layout(rows)['size']
            variants[variant] = {'files': len(rows), 'bytes': self.sizes[variant], 'etag': etag}
        self.etags = {v: '"%s"' % variants[v]['etag'] for v in variants}
        self.state = {'sig': 'test', 'format': 2, 'status': 'ready', 'built': int(time.time()), 'done': 0, 'total': 0, 'variants': variants}
        (self.data / 'allmaps-pack-1.json').write_text(json.dumps(self.state))
        etag = 'pkrotation%d' % (int(time.time() * 1000) % 1000000)
        self.sizes['rotation'] = ps.build_layout(self.rotation)['size']
        self.etags['rotation'] = '"%s"' % etag
        (self.data / 'rotation-pack-1-rotation.json').write_text(json.dumps({'etag': etag, 'files': self.rotation}), encoding='utf-8')
        (self.data / 'rotation-pack-1.json').write_text(json.dumps(dict(self.state, variants={'rotation': {'files': 7, 'bytes': self.sizes['rotation'], 'etag': etag}})))
        for name in ('pack-transfer-1-count.json', 'map-transfer-1-count.json', 'map-downloads-1.json'):
            (self.data / name).unlink(missing_ok=True)
        self.srv.day.mine.clear()
        self.srv.places.mine.clear()

    def settings(self, **changes):
        s = {'servers': {'1': True, '2': False}, 'who': 'all', 'per_page': 48, 'downloads': True, 'pack': 'both',
             'pack_parallel': 1, 'pack_daily': 20}
        s.update(changes)
        (self.data / 'allmaps.json').write_text(json.dumps(s))

    def link(self, variant='maps', sid=1, who='all', expires=None, net=LOCAL, key=KEY):
        e = expires or int(time.time()) + 3600
        t = hmac.new(key.encode(), ('pack|%d|%s|%s|%d|%s' % (sid, variant, who, e, net)).encode(), hashlib.sha256).hexdigest()
        return '/transfer/pack?s=%d&v=%s&w=%s&e=%d&t=%s' % (sid, variant, who, e, t)

    def get(self, path, headers=None, method='GET'):
        """status, headers, body; after a transfer, once the server counted it and gave its slot back"""
        conn = http.client.HTTPConnection('127.0.0.1', self.port, timeout=30)
        try:
            conn.request(method, path, headers=headers or {})
            r = conn.getresponse()
            out = r.status, {k.lower(): v for k, v in r.getheaders()}, r.read()
        finally:
            conn.close()
        if out[0] in (200, 206) and method == 'GET':
            self.assertTrue(self.wait_free())
        return out

    def used(self):
        p = self.data / 'pack-transfer-1-count.json'
        return float(json.loads(p.read_text())['used']) if p.exists() else 0.0

    def counted(self, count=None):
        """the downloads of the page Map rotation today, as PHP and the server keep them; $count: as if there were so many"""
        p = self.data / 'map-transfer-1-count.json'
        if count is not None:
            p.write_text(json.dumps({'day': ps.today(), 'count': count}))
        return json.loads(p.read_text())['count'] if p.exists() else 0

    def wait_free(self):
        for _ in range(100):
            if not self.srv.gate.networks and not self.srv.places.networks:
                return True
            time.sleep(0.05)
        return False

    def test_whole_archive_and_its_entries(self):
        code, hdr, body = self.get(self.link('maps'))
        self.assertEqual(code, 200)
        self.assertEqual(int(hdr['content-length']), self.sizes['maps'])
        self.assertEqual(len(body), self.sizes['maps'])
        self.assertEqual(hdr['etag'], self.etags['maps'])
        self.assertEqual(hdr['accept-ranges'], 'bytes')
        self.assertIn('soldat-maps-1.zip', hdr['content-disposition'])
        with zipfile.ZipFile(io.BytesIO(body)) as z:
            self.assertIsNone(z.testzip())
            self.assertEqual(z.namelist(), [r[0] for r in self.rows['maps']])
            for name in z.namelist():
                self.assertEqual(z.read(name), self.contents[name])
        self.assertAlmostEqual(self.used(), 1.0, places=5)
        code, hdr, body = self.get(self.link('full'))
        self.assertEqual((code, len(body)), (200, self.sizes['full']))
        with zipfile.ZipFile(io.BytesIO(body)) as z:
            self.assertIsNone(z.testzip())
            self.assertEqual(z.read('scenery-gfx/big.bmp'), self.contents['scenery-gfx/big.bmp'])

    def test_the_rotation(self):
        # everybody's, whatever the tab All maps does
        (self.data / 'allmaps.json').unlink()
        code, hdr, whole = self.get(self.link('rotation'))
        self.assertEqual((code, len(whole), hdr['etag']), (200, self.sizes['rotation'], self.etags['rotation']))
        self.assertIn('soldat-rotation-1.zip', hdr['content-disposition'])
        with zipfile.ZipFile(io.BytesIO(whole)) as z:
            self.assertIsNone(z.testzip())
            self.assertEqual(z.namelist(), [r[0] for r in self.rotation])
            for name in z.namelist():
                self.assertEqual(z.read(name), self.contents[name])
        self.assertEqual((self.counted(), self.used()), (1, 0.0), 'a download of the page Map rotation, not one of the tab')
        code, _, body = self.get(self.link('rotation'), {'Range': 'bytes=60-90', 'If-Range': self.etags['rotation']})
        self.assertEqual((code, body), (206, whole[60:91]), 'a range inside the text')
        self.assertEqual(self.get(self.link('rotation'), method='HEAD')[0], 200)
        self.assertEqual(self.counted(), 2)
        self.assertEqual(self.get(self.link('rotation', who='members'))[0], 403)
        self.assertEqual(self.get(self.link('rotation', sid=2))[0], 503, 'not laid out yet')

    def test_the_limits_of_the_rotation(self):
        policy = self.data / 'map-downloads-1.json'
        policy.write_text(json.dumps({'parallel': 1, 'daily': 0}))
        # PHP sends a single map: it holds the first place
        with open(self.data / 'map-transfer-1-0.lock', 'a+b') as place:
            ps.lock(place)
            code, hdr, _ = self.get(self.link('rotation'))
            self.assertEqual((code, hdr['retry-after'], self.counted()), (429, '5', 0))
            policy.write_text(json.dumps({'parallel': 2, 'daily': 0}))
            self.assertEqual(self.get(self.link('rotation'))[0], 200, 'the second place is free')
            ps.unlock(place)
        s, head = self.raw_start(self.link('rotation'))
        try:
            self.assertIn(b' 200 ', head.split(b'\r\n')[0])
            code, hdr, _ = self.get(self.link('rotation'))
            self.assertEqual((code, hdr['retry-after']), (429, '30'))
            with open(self.data / 'map-transfer-1-0.lock', 'a+b') as place:
                with self.assertRaises(OSError, msg='PHP sees the place of a running download as taken'):
                    ps.lock(place, False)
        finally:
            s.close()
        self.assertTrue(self.wait_free())
        policy.write_text(json.dumps({'parallel': 4, 'daily': 20}))
        self.counted(20)
        code, hdr, _ = self.get(self.link('rotation'))
        self.assertEqual((code, self.counted()), (429, 20))
        self.assertIn('retry-after', hdr)
        # a network takes a quarter of the day: it had two downloads above, so three more
        self.counted(0)
        self.assertEqual([self.get(self.link('rotation'), {'Range': 'bytes=0-9'})[0] for _ in range(4)], [206, 206, 206, 429])
        other = network_hex('203.0.113.9')
        self.assertEqual(self.get(self.link('rotation', net=other), {'X-Forwarded-For': '203.0.113.9'})[0], 200)
        self.assertEqual(self.counted(), 4)

    def test_ranges_head_and_if_range(self):
        _, _, whole = self.get(self.link('maps'))
        size, etag = self.sizes['maps'], self.etags['maps']
        code, hdr, body = self.get(self.link('maps'), {'Range': 'bytes=100-', 'If-Range': etag})
        self.assertEqual((code, hdr['content-range'], body), (206, 'bytes 100-%d/%d' % (size - 1, size), whole[100:]))
        code, hdr, body = self.get(self.link('maps'), {'Range': 'bytes=70010-70100'})
        self.assertEqual((code, body), (206, whole[70010:70101]))
        code, hdr, body = self.get(self.link('maps'), {'Range': 'bytes=-22'})
        self.assertEqual((code, body[:4]), (206, b'PK\x05\x06'))
        code, hdr, body = self.get(self.link('maps'), {'Range': 'bytes=100-', 'If-Range': '"pkother"'})
        self.assertEqual((code, body), (200, whole))
        code, hdr, body = self.get(self.link('maps'), {'Range': 'bytes=%d-' % size})
        self.assertEqual((code, hdr['content-range']), (416, 'bytes */%d' % size))
        before = self.used()
        code, hdr, body = self.get(self.link('maps'), method='HEAD')
        self.assertEqual((code, int(hdr['content-length']), body), (200, size, b''))
        time.sleep(0.2)
        self.assertEqual(self.used(), before)

    def test_signed_links(self):
        self.assertEqual(self.get(self.link('maps', key='00' * 32))[0], 403)
        self.assertEqual(self.get(self.link('maps', expires=int(time.time()) - 5))[0], 403)
        self.assertEqual(self.get(self.link('maps').replace('v=maps', 'v=full'))[0], 403)
        # behind Apache the visitor is the last address of X-Forwarded-For (only a local peer is believed)
        self.assertEqual(self.get(self.link('maps'), {'X-Forwarded-For': '203.0.113.9'})[0], 403)
        code, _, _ = self.get(self.link('maps', net=network_hex('203.0.113.9')), {'X-Forwarded-For': '198.51.100.1, 203.0.113.9'})
        self.assertEqual(code, 200)
        # an IPv6 visitor: his /64
        code, _, _ = self.get(self.link('maps', net=network_hex('2001:db8:1:2::')), {'X-Forwarded-For': '2001:db8:1:2:aaaa::1'})
        self.assertEqual(code, 200)
        self.assertEqual(network_hex('::ffff:192.0.2.1'), network_hex('192.0.2.1'))
        # the tab's audience changed since the link was signed
        self.settings(who='members')
        self.assertEqual(self.get(self.link('maps'))[0], 403)
        self.assertEqual(self.get(self.link('maps', who='members'))[0], 200)
        self.assertEqual(self.get('/transfer/pack?s=1&v=maps')[0], 400)
        self.assertEqual(self.get('/other')[0], 404)
        code, _, body = self.get('/health')
        self.assertEqual((code, body), (200, b'ok\n'))

    def test_settings_and_state(self):
        self.settings(pack='off')
        self.assertEqual(self.get(self.link('maps'))[0], 404)
        self.settings(pack='maps')
        self.assertEqual(self.get(self.link('full'))[0], 404)
        self.assertEqual(self.get(self.link('maps'))[0], 200)
        self.settings()
        self.assertEqual(self.get(self.link('maps', sid=2))[0], 404)
        (self.data / 'allmaps-pack-1.json').write_text(json.dumps(dict(self.state, status='building')))
        code, hdr, _ = self.get(self.link('maps'))
        self.assertEqual((code, hdr.get('retry-after')), (503, '120'))
        (self.data / 'allmaps-pack-1.json').write_text(json.dumps(dict(self.state, format=1)))
        self.assertEqual(self.get(self.link('maps'))[0], 503)

    def test_daily_limit_counts_the_data_sent(self):
        size = self.sizes['maps']
        self.get(self.link('maps'))
        self.get(self.link('maps'), {'Range': 'bytes=%d-' % (size // 2)})
        self.assertAlmostEqual(self.used(), 1.0 + (size - size // 2) / size, places=5)
        self.settings(pack_daily=1)
        code, hdr, _ = self.get(self.link('maps'))
        self.assertEqual(code, 429)
        self.assertIn('retry-after', hdr)
        self.assertEqual(self.get(self.link('maps'), {'Range': 'bytes=10-'})[0], 429)
        # one network takes a quarter of the day (at least 3 archives)
        self.settings(pack_daily=12)
        self.get(self.link('maps'))
        self.get(self.link('maps'))
        self.assertLess(self.used(), 12)
        self.assertEqual(self.get(self.link('maps'))[0], 429)
        other = network_hex('203.0.113.9')
        self.assertEqual(self.get(self.link('maps', net=other), {'X-Forwarded-For': '203.0.113.9'})[0], 200)

    def raw_start(self, path, forwarded=None):
        """a download whose client reads its headers and then nothing"""
        s = socket.create_connection(('127.0.0.1', self.port))
        s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 4096)
        extra = 'X-Forwarded-For: %s\r\n' % forwarded if forwarded else ''
        s.sendall(('GET %s HTTP/1.1\r\nHost: test\r\n%s\r\n' % (path, extra)).encode())
        head = b''
        while b'\r\n\r\n' not in head:
            head += s.recv(1)
        return s, head

    def test_slots_and_a_network_at_a_time(self):
        s, head = self.raw_start(self.link('full'))
        try:
            self.assertIn(b' 200 ', head.split(b'\r\n')[0])
            code, hdr, _ = self.get(self.link('maps'))
            self.assertEqual((code, hdr.get('retry-after')), (429, '30'))
            code, hdr, _ = self.get(self.link('maps', net=network_hex('203.0.113.9')), {'X-Forwarded-For': '203.0.113.9'})
            self.assertEqual((code, hdr.get('retry-after')), (429, '5'))
        finally:
            s.close()
        self.assertTrue(self.wait_free())
        self.assertEqual(self.get(self.link('maps', net=network_hex('203.0.113.9')), {'X-Forwarded-For': '203.0.113.9'})[0], 200)

    def test_a_client_that_stops_reading_is_let_go(self):
        s, head = self.raw_start(self.link('full'))
        try:
            began = time.monotonic()
            self.assertTrue(self.wait_free(), 'the slot was not given back')
            self.assertLess(time.monotonic() - began, 5)
            share = self.used()
            self.assertGreater(share, 0)
            self.assertLess(share, 1)
        finally:
            s.close()
        self.assertEqual(self.get(self.link('maps'))[0], 200)

    def test_a_changed_file_breaks_off_and_lays_out_again(self):
        path = Path(self.rows['maps'][1][1])
        st = path.stat()
        os.utime(path, ns=(st.st_atime_ns, st.st_mtime_ns + 5 * 1000000000))
        try:
            with self.assertRaises(http.client.IncompleteRead):
                self.get(self.link('maps'))
            self.assertTrue(self.wait_free())
            self.assertFalse((self.data / 'allmaps-pack-1.json').exists())
            self.assertEqual(self.get(self.link('maps'))[0], 503)
            self.assertTrue((self.data / 'rotation-pack-1.json').exists(), 'the archive of the rotation has a state of its own')
            with self.assertRaises(http.client.IncompleteRead):
                self.get(self.link('rotation'))
            self.assertTrue(self.wait_free())
            self.assertFalse((self.data / 'rotation-pack-1.json').exists())
        finally:
            os.utime(path, ns=(st.st_atime_ns, st.st_mtime_ns))

    @unittest.skipUnless(os.environ.get('ZS_PHP'), 'set ZS_PHP to a PHP binary to see the locks of PHP')
    def test_php_holds_a_place(self):
        (self.data / 'map-downloads-1.json').write_text(json.dumps({'parallel': 1, 'daily': 0}))
        code = "$f = fopen($argv[1], 'c'); flock($f, LOCK_EX); echo 'held'; fgets(STDIN);"
        php = subprocess.Popen([os.environ['ZS_PHP'], '-d', 'xdebug.mode=off', '-r', code, str(self.data / 'map-transfer-1-2.lock')],
                               stdin=subprocess.PIPE, stdout=subprocess.PIPE)
        try:
            self.assertEqual(php.stdout.read(4), b'held')
            self.assertEqual(self.get(self.link('rotation'))[0], 429)
        finally:
            php.communicate(b'\n')
        self.assertEqual(self.get(self.link('rotation'))[0], 200)

    @unittest.skipUnless(os.environ.get('ZS_PHP'), 'set ZS_PHP to a PHP binary to compare with lib/zipstream.php')
    def test_the_same_bytes_as_php(self):
        script = self.tmp / 'same.php'
        script.write_text(PHP_SCRIPT, encoding='utf-8')
        for variant, rows in dict(self.rows, rotation=self.rotation).items():
            out = self.tmp / ('php-%s.zip' % variant)
            run = subprocess.run([os.environ['ZS_PHP'], '-d', 'xdebug.mode=off', '-d', 'memory_limit=512M', str(script), str(ROOT),
                                  str(self.data / ('%s-pack-1-%s.json' % (ps.Layouts.kind(variant), variant))), str(out)],
                                 capture_output=True, text=True, check=True)
            php = json.loads(run.stdout)
            self.assertEqual((php['state'], php['size']), ('ok', self.sizes[variant]))
            _, _, body = self.get(self.link(variant))
            self.assertEqual(hashlib.sha256(body).hexdigest(), hashlib.sha256(out.read_bytes()).hexdigest())
            small = ps.build_layout(rows, 200, 2)
            self.assertEqual((small['size'], small['tail'].hex()), (php['small_size'], php['small_tail']))


class InsideFolderTest(unittest.TestCase):
    """7.7.0 (audit WWW-04): a file of an archive is read only from its own folder (no server needed)."""

    def test_links_out_of_the_folder(self):
        tmp = Path(tempfile.mkdtemp(prefix='zs-inside-'))
        try:
            (tmp / 'maps').mkdir()
            (tmp / 'secret').mkdir()
            (tmp / 'maps' / 'a.pms').write_bytes(b'a' * 10)
            (tmp / 'secret' / 'b.pms').write_bytes(b'b' * 10)
            self.assertTrue(ps.inside_folder(str(tmp / 'maps' / 'a.pms')))
            self.assertFalse(ps.inside_folder(str(tmp / 'maps' / 'missing.pms')))
            try:
                os.symlink(tmp / 'secret' / 'b.pms', tmp / 'maps' / 'out.pms')
                os.symlink(tmp / 'maps' / 'a.pms', tmp / 'maps' / 'same.pms')
            except (OSError, NotImplementedError):
                self.skipTest('no links can be made here')
            self.assertFalse(ps.inside_folder(str(tmp / 'maps' / 'out.pms')))
            self.assertTrue(ps.inside_folder(str(tmp / 'maps' / 'same.pms')))
        finally:
            shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    unittest.main(verbosity=2)
