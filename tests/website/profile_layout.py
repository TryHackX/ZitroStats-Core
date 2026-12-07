"""Check a public profile with FullJson, using its URL or the standalone preview."""
import argparse
from pathlib import Path

from playwright.sync_api import sync_playwright


def check_profile(page, url):
    page.goto(url)
    grid = page.locator(".profile-stat-grid")
    cards = grid.locator(".profile-stat-card")
    assert cards.count() >= 3, "Use a profile with a full statistics export"
    total = cards.locator("dt").count()
    for width, columns in [(320, 1), (390, 1), (768, 2), (1127, 3), (1440, 4), (1920, 4)]:
        page.set_viewport_size({"width": width, "height": 900})
        assert grid.evaluate("e => getComputedStyle(e).gridTemplateColumns.split(' ').length") == columns, width
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        for card in cards.all():
            assert card.locator("dt:visible").count() == min(4, card.locator("dt").count())
    page.set_viewport_size({"width": 1127, "height": 900})
    card = page.locator("#stats-combat")
    card.locator(".stat-drill").press("Enter")
    assert grid.locator(".profile-stat-card:visible").count() == 1
    assert card.locator("dt:visible").count() == card.locator("dt").count() > 4
    assert card.locator("dl").evaluate("e => getComputedStyle(e).gridTemplateColumns.split(' ').length") >= 3
    page.reload()
    assert card.locator("dt:visible").count() == card.locator("dt").count()
    card.locator(".stat-back").press("Enter")
    page.locator(".stat-show-all").click()
    assert cards.locator("dt:visible").count() == total
    page.go_back()
    assert card.locator("dt:visible").count() == 4


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("profile")
    parser.add_argument("--channel", help="Installed Chromium channel, e.g. chrome")
    args = parser.parse_args()
    url = args.profile if "://" in args.profile else Path(args.profile).resolve().as_uri()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=args.channel)
        try:
            # Fragment navigation and the responsive cards also work without JavaScript.
            page = browser.new_page(java_script_enabled=False)
            check_profile(page, url)
        finally:
            browser.close()
    print("Profile layout and navigation passed at six viewport widths.")
