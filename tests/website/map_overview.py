"""Exercise a public regular map with a PMS file and a populated activity chart."""
import argparse
from pathlib import Path

from playwright.sync_api import sync_playwright


def next_frame(page):
    page.evaluate("() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)))")


def check(browser, url, flat, screenshots):
    page = browser.new_page(viewport={"width": 1460, "height": 950}, color_scheme="dark")
    errors = []
    page.on("pageerror", lambda exc: errors.append(str(exc)))
    page.goto(url)
    page.locator(".map-stage .rp-bar").wait_for()
    viewer = page.locator(".map-stage .replay")
    assert viewer.count() == 1
    assert viewer.evaluate("e => !!e.zsViewer.pms")
    if flat:
        assert viewer.evaluate("e => !e.zsViewer.gl && !!e.zsViewer.layers")
    else:
        assert viewer.evaluate("e => !!e.zsViewer.gl")
    assert page.locator(".activity-bars li").count() == 10
    cards = page.locator(".map-stat-grid .card")
    assert cards.count() == 4
    for width, columns in [(320, 1), (390, 1), (768, 2), (1127, 2), (1440, 4), (2186, 4)]:
        page.set_viewport_size({"width": width, "height": 950})
        next_frame(page)
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        groups = [round(card.bounding_box()["y"]) for card in cards.all()]
        assert groups.count(groups[0]) == columns, (width, groups)
        assert viewer.bounding_box()["height"] <= 400
        if width >= 1440:
            assert page.locator('.map-overview').bounding_box()['height'] <= viewer.bounding_box()['height'] + 72
        assert viewer.evaluate("""e => {
          const v = e.zsViewer, b = v.bounds, z = v.cam.z;
          return b && (b.x0 - v.cam.x) * z + v.W/2 >= -1 && (b.x1 - v.cam.x) * z + v.W/2 <= v.W + 1
            && (b.y0 - v.cam.y) * z + v.H/2 >= -1
            && (b.y1 - v.cam.y) * z + v.H/2 <= v.H - v.bar.offsetHeight + 1;
        }"""), width
        floors = page.locator(".activity-bars svg").evaluate_all("bars => bars.map(b => b.getBoundingClientRect().bottom)")
        assert max(floors) - min(floors) < 1, (width, floors)
        assert page.locator(".activity-bars").evaluate("""e => {
          let end = -1;
          return Array.from(e.querySelectorAll('.activity-axis')).filter(s => s.textContent).every(s => {
            const range = document.createRange(); range.selectNodeContents(s);
            const box = range.getBoundingClientRect(), separated = box.left >= end;
            end = box.right; return separated;
          });
        }"""), width
        if screenshots and not flat and width in (390, 1440):
            page.screenshot(path=screenshots / f"map-{width}.png", animations="disabled")
    viewer.locator(".rp-bar button:has(.fa-plus)").click()
    zoomed = viewer.evaluate("e => e.zsViewer.cam.z")
    page.set_viewport_size({"width": 900, "height": 750})
    next_frame(page)
    assert viewer.evaluate("e => e.zsViewer.cam.z") == zoomed
    viewer.locator(".rp-fit").click()
    assert viewer.evaluate("e => e.zsViewer.fitted")
    viewer.locator(".rp-bar button").last.click()
    page.locator(".map-stage .replay:fullscreen").wait_for()
    next_frame(page)
    assert viewer.bounding_box()["height"] >= 740
    page.evaluate("document.exitFullscreen()")
    next_frame(page)
    assert viewer.bounding_box()["height"] <= 400
    assert not errors, errors
    page.close()
    if not flat:
        # the entrance of the page's cards moves the picture while Playwright waits for it to stand still
        static = browser.new_page(java_script_enabled=False, reduced_motion="reduce")
        static.goto(url)
        thumbnail = static.locator(".map-fallback img")
        thumbnail.scroll_into_view_if_needed()
        thumbnail.evaluate("img => img.decode()")
        assert thumbnail.evaluate("img => img.naturalWidth > 0")
        static.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("url")
    parser.add_argument("--chrome")
    parser.add_argument("--screenshots", type=Path)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        for flat in (False, True):
            flags = ["--disable-webgl"] if flat else ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"]
            browser = playwright.chromium.launch(executable_path=args.chrome, args=flags)
            try:
                check(browser, args.url, flat, args.screenshots)
            finally:
                browser.close()
    print("Map overview passed at six widths, including WebGL, Canvas 2D, fit, manual zoom and fullscreen.")
