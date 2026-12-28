"""A replay plays as soon as its recording is there (assets/replay.js, assets/app.js): the demo of the run, much bigger, joins
it later, and what did not load is said under the viewer.

    python tests/website/replay_start.py      (needs Playwright with a browser, else it is skipped; no website is needed)

The recordings are made up here and the reader of demos is a small stand-in; the answers are held back as long as a test wants."""
import json
import unittest
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

ASSETS = Path(__file__).resolve().parents[2] / 'website/assets'
SITE = 'http://site.test/'
LABELS = {'failed': 'FAILED', 'nomap': 'NOMAP', 'absent': 'Did not load:', 'worldPending': 'PENDING', 'worldUnavailable': 'UNAVAILABLE',
          'raw': 'Recorded positions', 'play': 'Play', 'pause': 'Pause'}
FRAMES = [[tick, 10 + tick, 20, 0, 40, 20, 100, 0] for tick in range(0, 601)]
READER = '''window.ZsDemo = {parseAsync: async bytes => ({recs: [], ticks: 600, size: bytes.byteLength}), runOffset: () => 0, kitTracks: () => [], fieldTracks: () => [],
    summary: () => ({players: [], history: {}, firstCamera: 1})};'''


class Site:
    """The page of one or two runs. held: the kinds of answers kept back; gone: the addresses that answer 404."""

    def __init__(self, page, runs=(1,), held=(), gone=(), demo_file=False):
        self.page, self.held, self.gone, self.waiting, self.asked, self.errors = page, set(held), set(gone), [], [], []
        page.on('pageerror', lambda error: self.errors.append(str(error)))
        tracks = [{'url': f'/run?run={n}', 'run': n, 'label': f'Player{n} 0:10.000', 'color': '#38bdf8', 'worldDemo': f'/demo?run={n}'} for n in runs]
        self.html = f'''<!doctype html><title>Run</title><link rel="stylesheet" href="/style.css"><script src="/app.js" defer></script><main id="content">
            <div class="replay large" style="width:900px;height:500px" data-js="/replay.js" data-controls-js="/replay-controls.js" data-sdm-js="/sdm.js"
                data-geo="/geo" data-pms="" data-assets="" data-cps="" data-tracks='{json.dumps(tracks)}' data-labels='{json.dumps(LABELS)}'>
            <canvas class="rp-gl"></canvas><canvas class="rp-ov"></canvas><div class="rp-msg">Loading</div></div>
            {'<p id="demo-file-status" role="status"></p>' if demo_file else ''}</main>'''
        page.route('**/*', self.answer)
        page.goto(SITE)

    def answer(self, route):
        path = urlsplit(route.request.url).path.lstrip('/')
        self.asked.append(route.request.url[len(SITE):])
        if self.asked[-1] in self.gone or path in self.gone:
            return route.fulfill(status=404, content_type='application/json', body='{"error":"none"}')
        if path in self.held:
            return self.waiting.append(route)
        self.fulfil(route, path)

    def fulfil(self, route, path):
        if path == '':
            return route.fulfill(content_type='text/html', body=self.html)
        if path == 'run':
            run = int(parse_qs(urlsplit(route.request.url).query)['run'][0])
            return route.fulfill(json={'map': 'ctf_a', 'start_tick': 0, 'frames': FRAMES[:601 - run], 'splits': []})
        if path == 'demo':
            return route.fulfill(content_type='application/octet-stream', body=b'x' * 64)
        if path == 'geo':
            return route.fulfill(json={'polygons': [[0, 40, 900, 40, 450, 90, 0]], 'colliders': [], 'spawns': []})
        if path == 'sdm.js':
            return route.fulfill(content_type='text/javascript', body=READER)
        if path in ('app.js', 'replay.js', 'replay-controls.js', 'style.css'):
            kind = 'text/css' if path.endswith('css') else 'text/javascript'
            return route.fulfill(content_type=kind + '; charset=utf-8', body=(ASSETS / path).read_text('utf-8'))
        route.fulfill(status=404, body='')

    def release(self, kind='demo'):
        """Let the answers of a kind go, those kept back and those to come."""
        self.held.discard(kind)
        waiting, self.waiting = self.waiting, []
        for route in waiting:
            self.fulfil(route, urlsplit(route.request.url).path.lstrip('/'))

    def viewer(self, script):
        return self.page.evaluate('() => { const v = document.querySelector(".replay").zsViewer; return ' + script + '; }')

    def until(self, script):
        self.page.wait_for_function('() => { const v = document.querySelector(".replay").zsViewer; return v && (' + script + '); }')

    def note(self):
        return self.page.evaluate('() => { const n = document.querySelector(".replay + p[role=status]"); return n ? n.textContent : ""; }')


@unittest.skipUnless(sync_playwright, 'no Playwright')
class ReplayStart(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pw = sync_playwright().start()
        cls.addClassCleanup(cls.pw.stop)
        try:
            cls.browser = cls.pw.chromium.launch()
        except Error:
            raise unittest.SkipTest('no browser of Playwright is installed')
        cls.addClassCleanup(cls.browser.close)

    def site(self, **how):
        page = self.browser.new_page()
        self.addCleanup(page.close)
        return Site(page, **how)

    def test_the_demo_joins_a_replay_that_plays(self):
        site = self.site(runs=(1, 2), held=['demo'])
        site.until('v.bar && v.tracks.length === 2')
        self.assertEqual(site.viewer('v.tracks.map(t => !!t.world)'), [False, False])
        self.assertEqual(site.note(), '', 'nothing is said about a demo on its first way')
        site.page.get_by_role('button', name='Play', exact=True).click()
        site.until('v.t > 10')
        site.release()
        site.until('v.tracks.every(t => t.world)')
        self.assertTrue(site.viewer('v.playing'), 'it plays on')
        self.assertEqual((site.note(), site.errors), ('', []))

    def test_the_other_positions_meanwhile(self):
        site = self.site(runs=(1, 2), held=['demo'])
        site.until('v.bar')
        site.viewer('v.first = v.tracks[0]')
        site.page.get_by_role('button', name='Recorded positions').click()
        site.until('v.raw && v.tracks[0] !== v.first')
        site.release()
        site.until('v.tracks.every(t => t.world)')
        self.assertEqual(sum(a.startswith('demo') for a in site.asked), 2, 'each demo is asked for once')
        site.page.get_by_role('button', name='Recorded positions').click()
        site.until('!v.raw')
        self.assertTrue(site.viewer('v.tracks.every(t => t.world)'), 'a demo that is there stays')

    def test_what_did_not_load(self):
        site = self.site(runs=(1, 2, 3), gone=['run?run=2', 'demo?run=3'])
        site.until('v.tracks.length === 2 && v.tracks[0].world && v.worldNotice')
        self.assertEqual(site.note(), 'Did not load: Player2 0:10.000. #3 — UNAVAILABLE')
        site = self.site(runs=(1, 2), gone=['run?run=1'])
        site.page.wait_for_function('() => document.querySelector(".rp-msg").textContent === "FAILED"')

    def test_a_switch_that_fails_says_so_for_a_while(self):
        site = self.site()
        site.until('v.bar')
        site.gone.add('run')
        site.page.get_by_role('button', name='Recorded positions').click()
        site.until('v.msg.textContent === "FAILED"')
        self.assertFalse(site.viewer('v.raw'))
        site.gone.clear()
        site.page.get_by_role('button', name='Recorded positions').click()
        site.until('v.raw && v.msg.textContent === ""')

    def test_a_page_the_browser_kept(self):
        site = self.site(held=['demo'])
        site.until('v.bar && v.tracks.length')
        site.page.evaluate('() => dispatchEvent(new PageTransitionEvent("pagehide", {persisted: true}))')
        site.page.wait_for_timeout(100)
        self.assertEqual(site.note(), '', 'a stopped demo is not a missing one')
        site.held.clear()
        site.waiting.clear()
        site.page.evaluate('() => dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}))')
        site.until('v.tracks[0].world')

    def test_a_viewer_that_does_not_load(self):
        for missing in ('replay.js', 'replay-controls.js'):
            with self.subTest(missing=missing):
                site = self.site(gone=[missing], demo_file=True)
                site.page.wait_for_function('() => document.querySelector(".rp-msg").textContent === "FAILED"')
                self.assertEqual(site.page.locator('#demo-file-status').text_content(), 'FAILED')


if __name__ == '__main__':
    unittest.main()
