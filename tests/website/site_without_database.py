"""The website answers over HTTP while its database is away: what a guest's browser may keep, who gets a session, the
language of the browser.

    python tests/website/site_without_database.py      (ZS_PHP names another PHP; without PHP it is skipped)

The site of this folder runs on PHP's own web server with a configuration in a temporary folder; its database is a port
that hangs up at once, so every page is the page of an error."""
import http.client
import json
import os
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
        connection = http.client.HTTPConnection('127.0.0.1', self.port, timeout=30)
        try:
            headers = {k.replace('_', '-'): v for k, v in headers.items()}
            if body is not None:
                headers.setdefault('Content-Type', 'application/x-www-form-urlencoded')
            connection.request(method, address, body, headers)
            answer = connection.getresponse()
            text = answer.read().decode('utf-8', 'replace')
            found = {}
            for name, value in answer.getheaders():
                found[name.lower()] = ', '.join(filter(None, (found.get(name.lower()), value)))
            return answer.status, found, text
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
        root = Path(tmp.name)
        config = {'db': {'host': '127.0.0.1', 'port': cls.database.getsockname()[1], 'name': 'x', 'user': 'x', 'pass': 'x'},
                  'servers': {'1': 'One', '2': 'Two'}, 'server_modes': {'1': 'climb', '2': 'climb'}, 'data_dir': str(root), 'language': 'pl'}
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

    def test_an_error_is_not_kept(self):
        """A browser that kept the page of an error for a minute would show it again when the fault is over."""
        for address, code in (('?p=players', 503), ('?p=map&map=x', 503), ('?p=nothing', 404)):
            with self.subTest(address):
                status, headers, _ = self.ask('/index.php' + address)
                self.assertEqual((status, headers['cache-control']), (code, 'private, no-store'))

    def test_the_language_of_the_browser(self):
        for name, headers in (('pl', {}), ('en', {'Accept-Language': 'de-DE,de;q=0.9'}), ('pl', {'Accept-Language': 'pl-PL'}),
                              ('pl', {'Accept-Language': 'de-DE', 'Cookie': 'zslang=pl'})):
            with self.subTest(headers):
                _, answer, text = self.ask('/index.php?p=nothing', **headers)
                self.assertIn(f'<html lang="{name}"', text)
                # a page kept for a minute is asked for again in another language
                self.assertIn('accept-language', answer['vary'].lower())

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
