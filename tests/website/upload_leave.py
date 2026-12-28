"""A page is not left by a stray click while a map package or music goes up from it (assets/map-packages.js, music-upload.js).

    python tests/website/upload_leave.py      (needs Playwright with Chromium, else it is skipped; no website is needed)

The browser asks while the file is on its way and does not ask once the server took the package. The limit of a package is
the one of the server chosen for it, and a track that failed can be taken off the list again."""
import json
import unittest
from pathlib import Path

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

ASSETS = Path(__file__).resolve().parents[2] / 'website/assets'
SITE = 'http://site.test/'
PACKAGE = '''<form class="package-form" action="/send" data-provider="turnstile"><select name="to">
<option value="1" data-max="9000" data-limit="One ZIP up to 9 kB">One</option><option value="2" data-max="10" data-limit="One ZIP up to 10 B">Two</option></select>
<label class="package-drop"><strong data-file-name>Choose</strong><span data-file-size>One ZIP up to 9 kB</span><input type="file" name="package"></label>
<button type="submit">Send</button><div class="package-feedback" hidden><progress max="100"></progress><span role="status"></span></div></form>'''
LABELS = {'failed': 'Failed: %s', 'done': 'Added', 'sending': '%d%%', 'waiting': 'Waiting', 'remove': 'Remove', 'network': 'No line'}
MUSIC = f'''<form data-music-upload data-max="0" data-endpoint="/send?" data-labels='{json.dumps(LABELS)}'><input type="hidden" name="csrf" value="x"><input name="title">
<div class="dropzone"><input type="file"></div><ul class="upload-queue" hidden></ul><button type="submit">Send</button></form>'''


@unittest.skipUnless(sync_playwright, 'no Playwright')
class UploadLeave(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pw = sync_playwright().start()
        cls.addClassCleanup(cls.pw.stop)
        try:
            cls.browser = cls.pw.chromium.launch()
        except Error:
            raise unittest.SkipTest('Playwright has no Chromium here')
        cls.addClassCleanup(cls.browser.close)

    def open(self, form, script):
        page = self.browser.new_page()
        self.addCleanup(page.close)
        self.held, self.asked = [], []

        def answer(route):
            address = route.request.url
            if route.request.method == 'POST':
                self.held.append(route)
            elif address.endswith('.js'):
                route.fulfill(content_type='text/javascript', body=(ASSETS / script).read_text('utf-8'))
            else:
                route.fulfill(content_type='text/html', body=f'<!doctype html><html lang="en"><meta charset="utf-8"><title>{address}</title>{form}<a href="/away">away</a><script src="/{script}"></script>')
        page.route('**/*', answer)
        page.on('dialog', self.asks)
        page.goto(SITE)
        return page

    def asks(self, dialog):
        self.asked.append(dialog.type)
        dialog.dismiss()

    def wait_held(self, page):
        for _ in range(50):
            if self.held:
                return self.held.pop()
            page.wait_for_timeout(50)
        self.fail('nothing was sent')

    def leave(self, page):
        """Does the browser ask when the link is clicked?"""
        self.asked.clear()
        page.get_by_role('link', name='away').click(no_wait_after=True)
        page.wait_for_timeout(400)
        return self.asked == ['beforeunload'], page.url == SITE + 'away'

    def test_a_package(self):
        page = self.open(PACKAGE, 'map-packages.js')
        file = {'name': 'maps.zip', 'mimeType': 'application/zip', 'buffer': b'x' * 2000}
        page.locator('input[type=file]').set_input_files(file)
        self.assertIn('Change file', page.locator('[data-file-size]').inner_text())
        page.locator('select').select_option('2')
        self.assertEqual(page.locator('[role=status]').inner_text(), 'One ZIP up to 10 B')
        page.get_by_role('button', name='Send').click()
        page.wait_for_timeout(300)
        self.assertEqual(self.held, [])
        page.locator('select').select_option('1')
        page.get_by_role('button', name='Send').click()
        request = self.wait_held(page)
        self.assertEqual(self.leave(page), (True, False))
        # refused: nothing is on its way any more
        request.fulfill(status=422, content_type='application/json', body='{"error": "Not this one"}')
        page.get_by_text('Not this one').wait_for()
        page.get_by_role('button', name='Send').click()
        # taken: the page goes on to the receipt without a question
        self.asked.clear()
        self.wait_held(page).fulfill(status=202, content_type='application/json', body='{"location": "/receipt"}')
        page.wait_for_url(SITE + 'receipt')
        self.assertEqual(self.asked, [])

    def test_music(self):
        page = self.open(MUSIC, 'music-upload.js')
        page.locator('input[type=file]').set_input_files([{'name': name, 'mimeType': 'audio/mpeg', 'buffer': b'x' * 99} for name in ('a.mp3', 'b.mp3')])
        page.get_by_role('button', name='Send').click()
        request = self.wait_held(page)
        self.assertEqual(self.leave(page), (True, False))
        self.assertEqual(page.get_by_role('button', name='Remove').count(), 0)
        refusal = {'status': 422, 'content_type': 'application/json', 'body': '{"error": "No room"}'}
        request.fulfill(**refusal)
        self.wait_held(page).fulfill(**refusal)
        page.get_by_text('Failed: No room').last.wait_for()
        page.get_by_role('button', name='Remove: a.mp3').click()
        self.assertEqual(page.locator('.upload-name').all_inner_texts(), ['b.mp3 · 1 KB'])
        self.assertEqual(self.leave(page), (False, True))


if __name__ == '__main__':
    unittest.main()
