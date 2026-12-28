"""The website answers over HTTP while its database is away: what a guest's browser may keep, who gets a session, the
language of the browser, and a signed-in person who gets a page that says so (page_of_an_error.php: also when the database
goes away in the middle of a page), the game's files for the replay viewer.

    python tests/website/site_without_database.py      (ZS_PHP names another PHP; without PHP it is skipped)

The site of this folder runs on PHP's own web server with a configuration in a temporary folder; its database is a port
that hangs up at once, so every page is the page of an error."""
import hashlib
import hmac
import http.client
import json
import os
import re
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import unittest
from pathlib import Path

WEBSITE = Path(__file__).resolve().parents[2] / 'website'
PHP = os.environ.get('ZS_PHP') or shutil.which('php')


class Site:
    """A folder of the website on PHP's own web server. tests/installer_database.py uses it too."""

    def __init__(self, php, folder, private, config=None):
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            self.port = probe.getsockname()[1]
        env = dict(os.environ)
        if config:
            env['ZS_WEB_CONFIG'] = str(config)
        self.process = subprocess.Popen([php, '-d', 'xdebug.mode=off', '-d', f'session.save_path={private}', '-d', f'error_log={Path(private) / "php.log"}',
                                         '-S', f'127.0.0.1:{self.port}', '-t', str(folder)],
                                        env=env, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            try:
                socket.create_connection(('127.0.0.1', self.port), 1).close()
                break
            except OSError:
                time.sleep(0.1)

    def close(self):
        self.process.kill()
        self.process.wait()

    def ask(self, address, method='GET', body=None, **headers):
        """The answer: its code, headers (lower-case name: value) and text."""
        code, found, data = self.ask_bytes(address, method, body, **headers)
        return code, found, data.decode('utf-8', 'replace')

    def ask_bytes(self, address, method='GET', body=None, **headers):
        connection = http.client.HTTPConnection('127.0.0.1', self.port, timeout=30)
        try:
            headers = {k.replace('_', '-'): v for k, v in headers.items()}
            if body is not None:
                headers.setdefault('Content-Type', 'application/x-www-form-urlencoded')
            connection.request(method, address, body, headers)
            answer = connection.getresponse()
            data = answer.read()
            found = {}
            for name, value in answer.getheaders():
                found[name.lower()] = ', '.join(filter(None, (found.get(name.lower()), value)))
            return answer.status, found, data
        finally:
            connection.close()


@unittest.skipUnless(PHP, 'no PHP')
class SiteTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(tmp.cleanup)
        cls.database = socket.create_server(('127.0.0.1', 0))
        cls.addClassCleanup(cls.database.close)
        threading.Thread(target=cls.hang_up, daemon=True).start()
        cls.root = root = Path(tmp.name)
        config = {'db': {'host': '127.0.0.1', 'port': cls.database.getsockname()[1], 'name': 'x', 'user': 'x', 'pass': 'x'}, 'admins': {'root': 'hash'},
                  'servers': {'1': 'One', '2': 'Two'}, 'server_modes': {'1': 'climb', '2': 'climb'}, 'data_dir': str(root), 'language': 'pl',
                  'asset_dirs': [str(root / 'game')]}
        (root / 'config.json').write_text(json.dumps(config), 'utf-8')
        (root / 'config.php').write_text("<?php\nreturn json_decode(file_get_contents(__DIR__ . '/config.json'), true);\n", 'utf-8')
        site = Site(PHP, WEBSITE, root, root / 'config.php')
        cls.addClassCleanup(site.close)
        cls.ask = staticmethod(site.ask)

    @classmethod
    def hang_up(cls):
        while True:
            try:
                cls.database.accept()[0].close()
            except OSError:
                return

    def session(self, **values):
        """The cookie of a visitor whose session holds the values (as PHP keeps them in its file)."""
        def php(value):
            if isinstance(value, dict):
                return 'a:%d:{%s}' % (len(value), ''.join(php(k) + php(v) for k, v in value.items()))
            return 'i:%d;' % value if isinstance(value, int) else 's:%d:"%s";' % (len(value), value)
        name = hashlib.sha256(repr(values).encode()).hexdigest()[:32]
        (self.root / f'sess_{name}').write_text(''.join(f'{k}|{php(v)}' for k, v in values.items()), 'utf-8')
        return name

    def test_an_error_is_not_kept(self):
        """A browser that kept the page of an error for a minute would show it again when the fault is over."""
        for address, code in (('?p=players', 503), ('?p=map&map=x', 503), ('?p=nothing', 404)):
            with self.subTest(address):
                status, headers, _ = self.ask('/index.php' + address)
                self.assertEqual((status, headers['cache-control']), (code, 'private, no-store'))

    def test_a_signed_in_person_is_told(self):
        now = int(time.time())
        tag = hmac.new(b'zitrostats-admin-session', b'root\0hash', 'sha256').hexdigest()
        people = {'player': {'player': {'type': 'steam', 'steam': '76561202255233023', 'expires': now + 3600}},
                  'admin': {'admin': 'root', 'admin_since': now, 'admin_seen': now, 'admin_tag': tag}}
        for who, values in people.items():
            for address in ('?s=1', '?s=1&p=account', '?s=1&p=admin'):
                with self.subTest(who=who, address=address):
                    name = self.session(**values)
                    status, _, text = self.ask('/index.php' + address, Cookie='zsweb=' + name)
                    self.assertEqual(status, 503)
                    self.assertIn('Baza danych nie odpowiada', text)
                    self.assertIn('</html>', text)
                    # the sign-in itself is kept: the next page knows the person again
                    self.assertIn(who + '|', (self.root / f'sess_{name}').read_text('utf-8'))

    def test_the_language_of_the_browser(self):
        for name, headers in (('pl', {}), ('en', {'Accept-Language': 'de-DE,de;q=0.9'}), ('pl', {'Accept-Language': 'pl-PL'}),
                              ('pl', {'Accept-Language': 'de-DE', 'Cookie': 'zslang=pl'})):
            with self.subTest(headers):
                _, answer, text = self.ask('/index.php?p=nothing', **headers)
                self.assertIn(f'<html lang="{name}"', text)
                # a page kept for a minute is asked for again in another language
                self.assertIn('accept-language', answer['vary'].lower())

    def test_the_animations_come_in_one_answer(self):
        script, page = ((WEBSITE / name).read_text('utf-8') for name in ('assets/replay.js', 'lib/assets.php'))
        used = re.findall(r": \['(\w+)', \d+, (?:true|false)\]", re.search(r'var ANIMS = \{(.*?)\n  \};', script, re.S)[1])
        given = re.findall(r"'(\w+)'", re.search(r'const REPLAY_ANIMS = \[(.*?)\];', page, re.S)[1])
        self.assertEqual(sorted(set(used)), sorted(given), 'the files of the script and of the answer')
        game = self.root / 'game'
        for folder in ('anims', 'textures', 'gostek-gfx'):
            (game / folder).mkdir(parents=True, exist_ok=True)
        (game / 'anims/stoi.poa').write_bytes(b'1\n0\n0\n1\nENDFILE\n')
        (game / 'anims/biega.poa').write_bytes(b'1\n5\n0\n1\n\xff\nENDFILE\n')
        (game / 'anims/other.poa').write_bytes(b'1\n')
        (game / 'textures/wall.png').write_bytes(b'x')
        (game / 'gostek-gfx/morda.png').write_bytes(b'x')
        files = '/index.php?p=api&f=asset&kind='
        status, headers, text = self.ask(files + 'anims')
        self.assertEqual((status, headers['cache-control']), (200, 'public, max-age=604800'))
        found = json.loads(text)
        self.assertEqual(sorted(found), ['biega', 'stoi'], 'the files that are there, the damaged one too')
        self.assertEqual(found['stoi'], '1\n0\n0\n1\nENDFILE\n')
        self.assertEqual(self.ask(files + 'anims', If_None_Match=headers['etag'])[::2], (304, ''))
        (game / 'anims/skok.poa').write_bytes(b'1\n')
        self.assertEqual(self.ask(files + 'anims', If_None_Match=headers['etag'])[0], 200, 'another file, another answer')
        # one file at a time: the game's own for a week, those of maps for a day
        for name, age in (('anim&name=stoi.poa', 604800), ('gostek&name=morda.png', 604800), ('texture&name=wall.png', 86400)):
            self.assertEqual(self.ask(files + name)[1]['cache-control'], f'public, max-age={age}', name)

    def test_a_play_of_a_run_starts_no_session(self):
        play = '/index.php?s=1&p=api&f=runview'
        status, headers, _ = self.ask(play, 'POST', 'run=5&date=2026-12-01+10%3A00%3A00', Sec_Fetch_Site='same-origin')
        self.assertEqual(status, 503)
        self.assertNotIn('set-cookie', headers)
        # a play counts for the account of a visitor who has a session: it is read as before
        _, headers, _ = self.ask(play, 'POST', 'run=5', Sec_Fetch_Site='same-origin', Cookie='zsweb=gone')
        self.assertIn('zsweb=', headers.get('set-cookie', ''))
        # the other forms need the session of their code
        _, headers, _ = self.ask('/index.php?s=1&p=map&map=x', 'POST', 'score=5')
        self.assertIn('zsweb=', headers.get('set-cookie', ''))


if __name__ == '__main__':
    unittest.main()
