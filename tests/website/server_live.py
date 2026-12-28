"""A server that stops sending (or a visitor without a network) leaves its last state on the card, marked as such, and the card
is fresh again with the next sample. Needs a page of a server that is sending now."""
import argparse

from playwright.sync_api import sync_playwright


def check_live(page, url):
    page.clock.install()
    page.goto(url)
    card = page.locator(".server-live")
    stale = card.locator(".sl-off")
    assert not stale.is_visible(), "Use a server that is publishing live snapshots"
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    remaining = int(card.get_attribute("data-remaining"))
    snapshot = card.evaluate("(element) => element.outerHTML")

    def offline(route):
        route.abort()

    endpoint = lambda url: "f=live" in url
    page.route(endpoint, offline)
    page.clock.fast_forward((remaining + 2) * 1000)
    assert stale.is_visible() and card.locator(".sl-note").is_visible(), "the card says since when it knows nothing new"
    assert card.locator(".sl-players").is_visible(), "the last known state stays"
    assert not card.locator("[data-live-left]").is_visible(), "a clock of a match nobody knows of does not run"

    page.unroute(endpoint, offline)
    page.route(endpoint, lambda route: route.fulfill(json={"html": snapshot}))
    page.clock.fast_forward(15100)
    stale.wait_for(state="hidden", timeout=5000)
    assert not card.locator(".sl-note").is_visible()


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
    print("The last state stays marked during an outage and is fresh again after a successful refresh.")
