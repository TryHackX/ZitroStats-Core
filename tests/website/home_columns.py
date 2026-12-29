"""The two columns of the home page (assets/app.js data-fill-rows, assets/style.css day-map): they end together.

    python tests/website/home_columns.py      (needs Playwright with a browser, else it is skipped; no website is needed)

The last records show as many rows as the cards beside them are tall, also after the window or those cards change; one under the
other they show the usual ten. The name of the map of the week stands beside its picture, and the words under it break there."""
import unittest

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

from pathlib import Path

ASSETS = Path(__file__).resolve().parents[2] / 'website/assets'
ROW = '<tr%s><td class="cell-main">map_%d</td><td>player</td><td class="r">0:27.900</td></tr>'
HALF = ('<div class="day-map-half"><h2>Map</h2><div class="day-map-body"><a href="#"><img class="thumb sm" width="160" height="120" alt=""></a><div>'
        '<p class="day-map-name"><a href="#">ctf_fz_dedic</a> <small><span class="nowrap">2026-12-28 –</span> <span class="nowrap">2027-01-03</span></small></p>'
        '<p class="dim">Nikt jeszcze w tym tygodniu jej nie ukończył, a to jest długi opis.</p></div></div></div>')


def page_of(rows):
    return ('<!doctype html><html lang="en"><meta name="viewport" content="width=device-width"><title>t</title><link rel="stylesheet" href="/style.css">'
            '<script src="/app.js" defer></script><body><main id="content"><div class="grid2"><div class="card-stack"><section class="card day-map">'
            '<div class="day-map-halves">' + HALF * 2 + '</div></section><section class="card" id="start" style="min-height:460px"></section></div>'
            '<section class="card" data-fill-rows="10"><h2>Records</h2><div class="scroll"><table class="list stack-sm"><thead><tr><th>Map</th><th>Player</th>'
            '<th>Time</th></tr></thead><tbody>' + ''.join(ROW % (' hidden' if i >= 10 else '', i) for i in range(rows)) +
            '</tbody></table></div><p class="more"><a href="#">All</a></p></section></div></main></body></html>')


@unittest.skipUnless(sync_playwright, 'no Playwright')
class HomeColumns(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pw = sync_playwright().start()
        cls.addClassCleanup(cls.pw.stop)
        try:
            cls.browser = cls.pw.chromium.launch()
        except Error:
            raise unittest.SkipTest('no browser of Playwright is installed')
        cls.addClassCleanup(cls.browser.close)

    def open(self, width, rows=30):
        page = self.browser.new_page(viewport={'width': width, 'height': 900})
        self.addCleanup(page.close)
        page.route('**/*', lambda r: r.fulfill(path=ASSETS / r.request.url.rsplit('/', 1)[1]) if r.request.url.endswith(('app.js', 'style.css'))
                   else r.fulfill(content_type='text/html; charset=utf-8', body=page_of(rows)) if r.request.url.endswith('/home') else r.abort())
        page.goto('http://site.test/home')
        page.wait_for_function('document.readyState === "complete"')
        return page

    def ends(self, page):
        page.wait_for_timeout(120)
        return page.evaluate('''() => {
          const card = document.querySelector('[data-fill-rows]'), r = e => e.getBoundingClientRect();
          return [Math.abs(r(card).bottom - r(card.previousElementSibling).bottom) < 1.5, [...card.querySelectorAll('tbody tr')].filter(e => !e.hidden).length];
        }''')

    def test_the_columns_end_together(self):
        page = self.open(1600)
        same, first = self.ends(page)
        self.assertTrue(same)
        page.evaluate("document.getElementById('start').style.minHeight = '760px'")
        same, more = self.ends(page)
        self.assertTrue(same)
        self.assertGreater(more, first + 3, 'a taller column takes more rows')
        page.evaluate("document.getElementById('start').style.minHeight = '0'")
        self.assertEqual(self.ends(page)[1], 5, 'five rows at least')
        page.set_viewport_size({'width': 1000, 'height': 900})
        self.assertTrue(self.ends(page)[1] >= 5)

    def test_one_column_and_few_records(self):
        self.assertEqual(self.ends(self.open(700))[1], 10, 'one under the other: the usual number')
        self.assertEqual(self.ends(self.open(1600, 4))[1], 4, 'fewer records than room: all of them')

    def test_the_name_stands_beside_the_picture(self):
        for width in (1920, 1280, 390):
            page = self.open(width)
            beside = page.evaluate('''() => [...document.querySelectorAll('.day-map-body')].map(b => {
              const r = e => e.getBoundingClientRect(), pic = r(b.querySelector('img')), words = r(b.lastElementChild);
              return words.left >= pic.right && words.top < pic.bottom && words.right <= r(b).right + 1;
            })''')
            self.assertEqual(beside, [True, True], width)


if __name__ == '__main__':
    unittest.main()
