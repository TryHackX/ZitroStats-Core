"""The menus of the website in a browser (lib/menu.php, assets/style.css, assets/app.js). The lists of the short menu open under
the pointer and the keyboard, Escape closes them, and on a phone every page stands open in the menu. The panel's daily work is in
sight without scrolling, and a folded group stays as it was left. No page gets wider than the window (the full menu scrolls).

    python tests/website/menu_short.py      (needs Playwright with Chromium and PHP, else it is skipped; ZS_PHP names another PHP)"""
import base64
import json
import mimetypes
import os
import shutil
import subprocess
import unittest
from pathlib import Path
from urllib.parse import urlsplit

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

HERE = Path(__file__).resolve().parent
SITE = HERE.parents[1] / 'website'
PHP = os.environ.get('ZS_PHP') or shutil.which('php')
WIDER = '''() => [...document.querySelectorAll('header *, nav *')].filter(e => e.offsetParent && !e.closest('.tabs, select')
    && (e.getBoundingClientRect().right > innerWidth + 1 || e.getBoundingClientRect().left < -1)).map(e => e.outerHTML.slice(0, 90))'''


@unittest.skipUnless(sync_playwright and PHP, 'no Playwright or no PHP')
class Menus(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pages = {}
        for menu in ('short', 'full'):
            run = subprocess.run([PHP, '-d', 'xdebug.mode=off', str(HERE / 'menu_groups.php'), 'owner', 'page', menu], capture_output=True, encoding='utf-8', timeout=60)
            if run.returncode:
                raise AssertionError(run.stdout + run.stderr)
            for name, html in json.loads(base64.b64decode(run.stdout.split('\n')[-1])).items():
                cls.pages['/%s/%s' % (menu, name)] = html
        cls.playwright = sync_playwright().start()
        try:
            cls.browser = cls.playwright.chromium.launch()
        except Error:
            cls.playwright.stop()
            raise unittest.SkipTest('no Chromium for Playwright')

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.playwright.stop()

    def open(self, name, width, height=900, browser=None, **options):
        def serve(route):
            path = urlsplit(route.request.url).path
            file = SITE / path.lstrip('/')
            if path in self.pages:
                route.fulfill(content_type='text/html; charset=utf-8', body=self.pages[path])
            elif path.startswith('/assets/') and file.is_file():
                route.fulfill(content_type=mimetypes.guess_type(path)[0] or 'application/octet-stream', body=file.read_bytes())
            else:
                route.fulfill(status=404, body='')
        page = (browser or self.browser).new_context(viewport={'width': width, 'height': height}, **options).new_page()
        self.addCleanup(page.context.close)
        page.route('**/*', serve)
        page.goto('http://site.test/' + name)
        page.wait_for_function("document.querySelector('header.has-toggle')")
        return page

    def test_no_menu_is_wider_than_the_window(self):
        for name in self.pages:
            page = self.open(name[1:], 360)
            for width in (360, 390, 768, 992, 1024, 1440):
                page.set_viewport_size({'width': width, 'height': 900})
                self.assertLessEqual(page.evaluate('document.documentElement.scrollWidth'), width, (name, width))
                if name.startswith('/short/'):
                    self.assertEqual([], page.evaluate(WIDER), (name, width))
            page.set_viewport_size({'width': 360, 'height': 900})
            page.locator('.menu-toggle').click()
            self.assertEqual([], page.evaluate(WIDER), (name, 'the open menu of a phone'))
            page.context.close()

    def test_the_lists_under_the_entries(self):
        # not in WebKit: its Tab passes over links
        for name in ('chromium', 'firefox'):
            try:
                browser = getattr(self.playwright, name).launch()
            except Error:
                continue  # this one is not installed
            self.addCleanup(browser.close)
            with self.subTest(browser=name):
                self.lists_under_the_entries(self.open('short/pl/site', 1440, browser=browser))

    def lists_under_the_entries(self, page):
        maps, ranks = page.locator('.nav-drop').nth(0), page.locator('.nav-drop').nth(1)
        lists = page.locator('.nav-pages')

        def shown(*want):
            try:
                page.wait_for_function('want => [...document.querySelectorAll(".nav-pages")].every((e, i) => !!e.offsetParent === want[i])', arg=list(want), timeout=3000)
            except Error:
                self.assertEqual(list(want), [lists.nth(i).is_visible() for i in range(lists.count())])
        shown(False, False, False)
        maps.locator('.nav-top').hover()
        shown(True, False, False)
        # the way from the entry down to the last page of its list does not close it
        box = lists.nth(0).bounding_box()
        page.mouse.move(box['x'] + 20, box['y'] + box['height'] - 12, steps=12)
        self.assertTrue(lists.nth(0).is_visible())
        page.keyboard.press('Escape')
        shown(False, False, False)
        # it opens again once the pointer has left it
        page.locator('#content').hover()
        maps.locator('.nav-top').hover()
        shown(True, False, False)
        page.locator('#content').hover()
        shown(False, False, False)
        # the keyboard: the entry, the pages of its list, the next entry
        maps.locator('.nav-top').focus()
        shown(True, False, False)
        page.keyboard.press('Tab')
        self.assertEqual(maps.locator('.nav-pages a').first.inner_text(), page.locator('*:focus').inner_text())
        page.keyboard.press('Escape')
        shown(False, False, False)
        self.assertEqual(maps.locator('.nav-top').inner_text(), page.locator('*:focus').inner_text(), 'Escape goes back to the entry')
        ranks.locator('.nav-top').focus()
        shown(False, True, False)
        # closed by the keyboard, it opens under the pointer, and the other way round
        page.keyboard.press('Escape')
        shown(False, False, False)
        ranks.locator('.nav-top').hover()
        shown(False, True, False)
        page.keyboard.press('Escape')
        shown(False, False, False)
        page.locator('#content').hover()
        maps.locator('.nav-top').focus()
        ranks.locator('.nav-top').focus()
        shown(False, True, False)
        # the open page: its entry, its place in the list and in the row under the menu
        self.assertEqual(['Rankingi', 'Gracze', 'Gracze'], [text.strip() for text in page.locator(
            '.nav-drop:has([aria-current=page]) .nav-top, .nav-pages [aria-current=page], .nav-row [aria-current=page]').all_inner_texts()])

    def test_the_menu_of_a_phone(self):
        page = self.open('short/pl/site', 390, 844, has_touch=True, is_mobile=True)
        links = page.locator('#main-menu a:not(.nav-top)')
        self.assertFalse(links.first.is_visible())
        page.locator('.menu-toggle').tap()
        self.assertEqual([], [link.inner_text() for link in links.all() if not link.is_visible()], 'every page stands open')
        self.assertEqual(['MAPY', 'RANKINGI', 'SERWER', 'KONTO'], [head.inner_text().upper() for head in page.locator('.nav-drop > .nav-top, .nav-head').all() if head.is_visible()])
        page.keyboard.press('Escape')
        self.assertFalse(links.first.is_visible())

    def test_the_panel(self):
        page = self.open('short/pl/panel', 1440)
        side = page.locator('.admin-side')
        self.assertTrue(side.evaluate('e => e.scrollHeight <= e.clientHeight'), 'the daily work without scrolling')
        for name in ('Czekające runy', 'Moderacja', 'Stan systemu', 'Dane serwera'):
            self.assertLessEqual(side.get_by_role('link', name=name).bounding_box()['y'], 860, name)
        website = side.locator('details').last
        self.assertFalse(website.evaluate('e => e.open'))
        website.locator('summary').click()
        self.assertTrue(website.locator('a').last.is_visible())
        page.reload()
        self.assertTrue(website.evaluate('e => e.open'), 'open as it was left')
        website.locator('summary').click()
        page.reload()
        self.assertFalse(website.evaluate('e => e.open'), 'and folded')

    def test_the_account_on_a_phone(self):
        page = self.open('short/pl/account', 390, 844, has_touch=True, is_mobile=True)
        toggle, parts = page.locator('.account-menu-toggle'), page.locator('.account-nav a')
        self.assertFalse(parts.first.is_visible())
        self.assertIn('Ustawienia', toggle.inner_text())
        toggle.tap()
        self.assertTrue(parts.first.is_visible() and toggle.get_attribute('aria-expanded') == 'true')
        self.assertTrue(page.locator('.account-tabs [aria-current=page]').is_visible(), 'the row of the open part')
        self.assertTrue(self.open('short/pl/profile', 390, 844).locator('.account-nav a').first.is_visible(), 'open on the profile')


if __name__ == '__main__':
    unittest.main()
