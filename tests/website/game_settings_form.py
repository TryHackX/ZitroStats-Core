"""Panel -> Game settings in a browser: "Restore the default" would win over the value of its field, so a value that is
changed after it takes the tick away (assets/panel.js); a tick set after the value stays.

    python tests/website/game_settings_form.py      (needs Playwright with Chromium and PHP, else it is skipped; ZS_PHP
                                                     names another PHP)"""
import os
import shutil
import subprocess
import unittest
from pathlib import Path

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

HERE = Path(__file__).resolve().parent
APP = ''.join((HERE.parents[1] / 'website/assets' / name).read_text('utf-8') for name in ('app.js', 'panel.js'))
PHP = os.environ.get('ZS_PHP') or shutil.which('php')


@unittest.skipUnless(sync_playwright and PHP, 'no Playwright or no PHP')
class GameSettingsForm(unittest.TestCase):
    def test_a_later_value_wins_over_the_default(self):
        form = subprocess.run([PHP, '-n', '-d', 'extension_dir=' + str(Path(PHP).parent / 'ext'), '-d', 'extension=mbstring',
            str(HERE / 'game_settings_page.php'), '--form'], capture_output=True, encoding='utf-8', timeout=60).stdout
        self.assertIn('gs-form', form)
        with sync_playwright() as pw:
            try:
                browser = pw.chromium.launch()
            except Error:
                self.skipTest('no Chromium for Playwright')
            page = browser.new_page()
            page.route('**/*', lambda route: route.fulfill(content_type='text/javascript', body=APP) if route.request.url.endswith('.js') else
                route.fulfill(content_type='text/html', body='<!doctype html><title>x</title><script src="/app.js" defer></script><main id="content">' + form + '</main>'))
            page.goto('http://site.test/')
            for name, change in (('Climb.TimeLimitMinutes', lambda value: value.fill('45')), ('Climb.Review', lambda value: value.select_option('all'))):
                value, tick = page.locator(f'[name="k[{name}]"]'), page.locator(f'[name="d[{name}]"]')
                tick.check()
                self.assertTrue(tick.is_checked(), name)
                change(value)
                self.assertFalse(tick.is_checked(), name + ': the value came later')
                tick.check()
                self.assertTrue(tick.is_checked(), name + ': the tick came later')
            browser.close()


if __name__ == '__main__':
    unittest.main()
