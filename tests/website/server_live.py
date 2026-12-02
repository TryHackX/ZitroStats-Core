"""Exercise expiry and recovery on a public server page with a fresh live snapshot."""
import argparse

from playwright.sync_api import sync_playwright


def check_live(page, url):
    page.clock.install()
    page.goto(url)
    card = page.locator(".server-live")
    current = card.locator("[data-live-current]")
    assert current.is_visible(), "Use a server that is publishing live snapshots"
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    remaining = int(card.get_attribute("data-remaining"))
    snapshot = card.evaluate("(element) => element.outerHTML")

    def offline(route):
        route.abort()

    endpoint = lambda url: "f=live" in url
    page.route(endpoint, offline)
    page.clock.fast_forward((remaining + 2) * 1000)
    assert card.locator("[data-live-stale]").is_visible()
    assert current.count() == 0, "Disconnected browsers must stop showing the old roster"

    page.unroute(endpoint, offline)
    page.route(endpoint, lambda route: route.fulfill(json={"html": snapshot}))
    page.clock.fast_forward(15100)
    current.wait_for(state="visible", timeout=5000)
    assert not card.locator("[data-live-stale]").is_visible()


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("url", help="Home or server URL for a server with a fresh snapshot")
    parser.add_argument("--chrome", help="Path to an installed Chromium browser")
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chrome, headless=True)
        try:
            check_live(browser.new_page(viewport={"width": 360, "height": 740}), args.url)
        finally:
            browser.close()
    print("Live roster expires during an outage and returns after a successful refresh.")
