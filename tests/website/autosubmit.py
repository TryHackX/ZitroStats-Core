"""The lists that send their form with another choice (assets/app.js, select[data-autosubmit]: the servers in the header, the
orders of the page Lists), in every browser Playwright has here.

    python tests/website/autosubmit.py      (needs Playwright with a browser, else it is skipped; no website is needed)

A page the visitor comes back to shows its own server in the list again, and the other one can be chosen a second time. The
arrows on a closed list lead nowhere until Enter or the button beside the list."""
import unittest
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

SCRIPT = (Path(__file__).resolve().parents[2] / 'website/assets/app.js').read_text('utf-8')
SITE = 'http://site.test/'


def answer(route):
    """A page of the server ?s= with its list, and one with the orders, whose first choice carries no mark."""
    if route.request.url.endswith('app.js'):
        return route.fulfill(content_type='text/javascript', body=SCRIPT)
    chosen = parse_qs(urlsplit(route.request.url).query).get('s', ['1'])[0]
    servers = ''.join('<option value="%s"%s>Server %s</option>' % (n, ' selected' if n == chosen else '', n) for n in '123')
    route.fulfill(content_type='text/html', body=f'''<!doctype html><title>{chosen}</title><script src="/app.js" defer></script><main id="content">
        <form action="/"><select name="s" data-autosubmit data-apply="Apply">{servers}</select></form>
        <form action="/"><select name="sort" data-autosubmit data-apply="Apply"><option value="">Orders</option><option value="new">New</option></select></form></main>''')


@unittest.skipUnless(sync_playwright, 'no Playwright')
class Autosubmit(unittest.TestCase):
    def in_each_browser(self, steps, names=('chromium', 'firefox', 'webkit')):
        ran = 0
        with sync_playwright() as pw:
            for name in names:
                try:
                    browser = getattr(pw, name).launch()
                except Error:
                    continue  # this one is not installed
                with self.subTest(browser=name):
                    page = browser.new_page()
                    page.route('**/*', answer)
                    page.goto(SITE + '?s=1')
                    steps(page, page.locator('select').nth(0), page.locator('select').nth(1))
                browser.close()
                ran += 1
        if not ran:
            self.skipTest('no browser of Playwright is installed')

    def test_back(self):
        def steps(page, servers, orders):
            for _ in range(2):
                servers.select_option('2')
                page.wait_for_url('**/?s=2')
                self.assertEqual(servers.input_value(), '2')
                page.go_back()
                page.wait_for_url('**/?s=1')
                page.wait_for_function('document.readyState === "complete"')
                self.assertEqual((page.title(), servers.input_value()), ('1', '1'))
            orders.select_option('new')
            page.wait_for_url('**/?sort=new')
            page.go_back()
            page.wait_for_url('**/?s=1')
            page.wait_for_function('document.readyState === "complete"')
            self.assertEqual(orders.input_value(), '')
        self.in_each_browser(steps)

    def test_arrows(self):
        def steps(page, servers, orders):
            for sent in ('Enter', 'button'):
                servers.focus()
                page.keyboard.press('ArrowDown')
                page.keyboard.press('ArrowDown')
                page.wait_for_timeout(200)
                self.assertEqual((page.url, servers.input_value()), (SITE + '?s=1', '3'))
                button = page.get_by_role('button', name='Apply')
                self.assertEqual(button.count(), 1)
                if sent == 'Enter':
                    page.keyboard.press('Enter')
                else:
                    button.click()
                page.wait_for_url('**/?s=3')
                self.assertEqual(page.get_by_role('button', name='Apply').count(), 0)
                page.go_back()
                page.wait_for_url('**/?s=1')
                page.wait_for_function('document.readyState === "complete"')
                self.assertEqual((servers.input_value(), page.get_by_role('button', name='Apply').count()), ('1', 0))
        self.in_each_browser(steps)

    def test_the_opened_list(self):
        def steps(page, servers, orders):
            servers.focus()
            page.keyboard.press('Alt+ArrowDown')
            page.wait_for_timeout(300)
            page.keyboard.press('ArrowDown')
            page.keyboard.press('Enter')
            page.wait_for_url('**/?s=2', timeout=3000)
        # the opened list of Firefox takes no keys from Playwright, WebKit's here goes on like a closed one
        self.in_each_browser(steps, ('chromium',))


if __name__ == '__main__':
    unittest.main()
