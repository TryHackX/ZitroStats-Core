"""The forms and the windows of the website (assets/app.js): nothing typed is lost without a word.

    python tests/website/forms_windows.py      (needs Playwright with a browser, else it is skipped; no website is needed)

A card of settings says that it has unsaved changes, the save of another card takes them along, leaving the page asks. A field
with a limit takes a longer text in whole and the form waits. A window closes with a click that begins and ends beside it. A
request that did not come back is told in the words of the page."""
import unittest

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

from pathlib import Path

SCRIPT = (Path(__file__).resolve().parents[2] / 'website/assets/app.js').read_text('utf-8')
SITE = 'http://site.test/'
PAGE = '''<!doctype html><html lang="en"><title>t</title><script src="/app.js" defer></script>
<style>dialog { padding: 40px } main { min-height: 900px }</style>
<body data-net-failed="No answer." data-signed-out="Signed out." data-unsaved="Unsaved changes" data-too-long="{n} of {max}">
<main id="content">
<form id="a" class="settings-form" method="post" action="/?p=admin"><input name="one" value="1"><input type="checkbox" name="on" checked>
  <select name="pick"><option>x</option><option>y</option></select><input type="color" name="c" value="#ABCDEF"><button>Save</button></form>
<form id="b" class="site-settings" method="post" action="/?p=admin"><textarea name="two">words</textarea><input type="password" name="pw"><button>Save</button></form>
<form id="c" method="post" action="/sent"><textarea name="long" maxlength="5"></textarea><button formnovalidate>Send</button></form>
<form id="h" data-fav method="post" action="/fav"><input type="hidden" name="map" value="m"><input type="hidden" name="op" value="fav"><button aria-pressed="false">Like</button></form>
<a id="away" href="/?p=other">away</a></main></body></html>'''


@unittest.skipUnless(sync_playwright, 'no Playwright')
class FormsWindows(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pw = sync_playwright().start()
        cls.addClassCleanup(cls.pw.stop)
        try:
            cls.browser = cls.pw.chromium.launch()
        except Error:
            raise unittest.SkipTest('no browser of Playwright is installed')
        cls.addClassCleanup(cls.browser.close)

    def setUp(self):
        self.page = self.browser.new_page()
        self.page.set_default_timeout(5000)
        self.addCleanup(self.page.close)
        self.posts, self.asked, self.errors = [], [], []
        self.page.route('**/*', self.answer)
        self.page.on('dialog', self.dialog)
        self.page.on('pageerror', lambda e: self.errors.append(str(e)))
        self.page.goto(SITE + '?p=admin')
        self.page.wait_for_function('document.readyState === "complete"')
        self.addCleanup(lambda: self.assertEqual(self.errors, []))

    def answer(self, route):
        if route.request.url.endswith('app.js'):
            return route.fulfill(content_type='text/javascript', body=SCRIPT)
        if route.request.url.endswith('/fav'):
            return route.abort()
        if route.request.method == 'POST':
            self.posts.append(route.request.url)
        return route.fulfill(content_type='text/html', body=PAGE)

    def dialog(self, dialog):
        self.asked.append(dialog.type)
        dialog.dismiss()

    def notes(self):
        return self.page.locator('.unsaved-note').all_text_contents()

    def test_unsaved_changes(self):
        page = self.page
        self.assertEqual(self.notes(), ['', ''], 'nothing is changed on a fresh page')
        page.locator('[name=pw]').fill('secret')
        self.assertEqual(self.notes(), ['', ''], 'a password is no setting')
        page.locator('[name=one]').fill('2')
        page.locator('[name=on]').uncheck()
        page.locator('[name=pick]').select_option('y')
        self.assertEqual(self.notes(), ['Unsaved changes', ''])
        page.locator('#away').click(no_wait_after=True)
        page.wait_for_timeout(200)
        self.assertEqual((self.asked, page.url), (['beforeunload'], SITE + '?p=admin'), 'leaving asks')
        # "Save" of the other card takes them along
        page.locator('[name=two]').fill('other words')
        with page.expect_navigation():
            page.locator('#b button:not(.pw-toggle)').click()
        page.wait_for_function('document.querySelector(".unsaved-note").textContent !== ""')
        self.assertEqual((self.asked, len(self.posts)), (['beforeunload'], 1), 'saved without a question')
        self.assertEqual(page.evaluate('() => [a.one.value, a.on.checked, a.pick.value, b.two.value, b.pw.value]'), ['2', False, 'y', 'words', ''])
        self.assertEqual(self.notes(), ['Unsaved changes', ''])
        # put back by hand: nothing to save, nothing to ask
        page.locator('[name=one]').fill('1')
        page.locator('[name=on]').check()
        page.locator('[name=pick]').select_option('x')
        self.assertEqual(self.notes(), ['', ''])
        page.locator('#away').click()
        page.wait_for_url('**/?p=other')
        self.assertEqual(self.asked, ['beforeunload'])

    def test_a_limit(self):
        page, field = self.page, self.page.locator('[name=long]')
        field.fill('zażółć')
        self.assertEqual((field.input_value(), page.locator('.text-count').text_content()), ('zażółć', '6 / 5'), 'the whole text is there')
        page.locator('#c button').click()
        page.wait_for_timeout(100)
        self.assertEqual((self.posts, page.evaluate('() => [document.activeElement.name, document.activeElement.validationMessage]')), ([], ['long', '6 of 5']))
        field.fill('zażół')
        page.locator('#c button').click()
        page.wait_for_url('**/sent')

    def test_a_click_beside_a_window(self):
        page = self.page
        page.evaluate("() => { askDialog({title: 'T', text: 'x', ok: 'Yes', cancel: 'No', field: {label: 'L', max: 9, value: 'word'}}).then(yes => { window.said = yes; }); }")
        box, field = page.locator('dialog').bounding_box(), page.locator('dialog input').bounding_box()
        page.mouse.click(box['x'] + 10, box['y'] + 10)
        self.assertTrue(page.locator('dialog').is_visible(), 'the margin of the window')
        page.mouse.move(field['x'] + 20, field['y'] + field['height'] / 2)
        page.mouse.down()
        page.mouse.move(box['x'] - 30, box['y'] + 5, steps=4)
        page.mouse.up()
        self.assertTrue(page.locator('dialog').is_visible(), 'words marked up to a place outside')
        page.mouse.click(box['x'] - 30, box['y'] + 5)
        page.locator('dialog').wait_for(state='detached')
        self.assertEqual(page.evaluate('window.said'), False)

    def test_no_answer(self):
        self.page.locator('#h button').click()
        self.page.wait_for_function('document.body.textContent.includes("No answer.")')
        self.assertNotIn('Failed to fetch', self.page.locator('body').text_content())


if __name__ == '__main__':
    unittest.main()
