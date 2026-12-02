"""Screenshots of the main pages at four widths, with the console errors and the horizontal overflow
of each page, to compare a layout before and after a change.

    python tests/website/visual_snapshots.py <base-url> <out-dir>

e.g. python tests/website/visual_snapshots.py http://127.0.0.1:18931/ .shots/before
"""
import json
import sys
from pathlib import Path

from playwright.sync_api import sync_playwright

WIDTHS = [375, 768, 1280, 1920]
PAGES = {
    'home': 'index.php',
    'maps': 'index.php?p=maps',
    'climbers': 'index.php?p=climbers',
    'recent': 'index.php?p=recent',
    'players': 'index.php?p=players',
    'live': 'index.php?p=live',
    'search': 'index.php?p=search&q=a',
    'account': 'index.php?p=account',
    'login': 'index.php?p=login',
}


def main(base: str, out: Path) -> int:
    out.mkdir(parents=True, exist_ok=True)
    report = {}
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        for width in WIDTHS:
            page = browser.new_page(viewport={'width': width, 'height': 900})
            for name, path in PAGES.items():
                errors = []

                def on_console(msg, errors=errors):
                    if msg.type == 'error':
                        errors.append(msg.text)

                def on_error(exc, errors=errors):
                    errors.append(str(exc))

                page.on('console', on_console)
                page.on('pageerror', on_error)
                try:
                    response = page.goto(base.rstrip('/') + '/' + path, wait_until='load', timeout=30000)
                    page.wait_for_timeout(600)
                    overflow = page.evaluate('document.documentElement.scrollWidth - document.documentElement.clientWidth')
                    header = page.evaluate("(document.querySelector('header.top')||{}).offsetHeight||0")
                    page.screenshot(path=str(out / f'{name}-{width}.png'), full_page=True)
                    report[f'{name}-{width}'] = {'status': response.status if response else 0, 'errors': errors,
                                                  'overflow_px': overflow, 'header_px': header}
                finally:
                    page.remove_listener('console', on_console)
                    page.remove_listener('pageerror', on_error)
            page.close()
        browser.close()
    (out / 'report.json').write_text(json.dumps(report, indent=1), encoding='utf8')
    bad = {k: v for k, v in report.items() if v['errors'] or v['overflow_px'] > 1 or v['status'] >= 400}
    for key, value in bad.items():
        print(key, value)
    print(f'{len(report)} shots, {len(bad)} with errors, overflow or a server error')
    return int(bool(bad))


if __name__ == '__main__':
    sys.exit(main(sys.argv[1], Path(sys.argv[2])))
