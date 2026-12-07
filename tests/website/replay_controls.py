"""Check real touch and keyboard input on a public run that has a playable .zrep."""
import argparse

from playwright.sync_api import sync_playwright


def check_viewer(browser, url):
    context = browser.new_context(viewport={"width": 430, "height": 850}, has_touch=True)
    page = context.new_page()
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.goto(url.split("#")[0] + "#tick=40")
    page.locator(".replay .rp-bar").first.wait_for()
    box = page.locator(".replay").first
    canvas = box.locator(".rp-ov")
    canvas.scroll_into_view_if_needed()
    canvas.focus()
    assert box.evaluate("b => b.zsViewer.t === 40 && !b.zsViewer.playing")
    canvas.press("ArrowRight")
    assert box.evaluate("b => b.zsViewer.t === 100")
    bounds = canvas.bounding_box()
    x = bounds["x"] + bounds["width"] / 2
    y = bounds["y"] + bounds["height"] / 2
    cdp = context.new_cdp_session(page)

    def touch(kind, offsets):
        cdp.send("Input.dispatchTouchEvent", {
            "type": kind,
            "touchPoints": [{"id": i + 1, "x": x + offset, "y": y} for i, offset in enumerate(offsets)],
        })
        # Chromium may coalesce pointer moves until the next render frame.
        page.evaluate('() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)))')

    touch("touchStart", [-35, 35])
    before = box.evaluate("b => b.zsViewer.cam.z")
    touch("touchMove", [-62, 62])
    expanded = box.evaluate("b => b.zsViewer.cam.z")
    touch("touchMove", [-20, 20])
    contracted = box.evaluate("b => b.zsViewer.cam.z")
    touch("touchCancel", [])
    assert expanded >= before and contracted < expanded, (before, expanded, contracted)
    assert box.evaluate("b => !b.zsViewer.playing && !b.querySelector('.rp-ov').classList.contains('drag')")
    touch("touchStart", [0])
    touch("touchEnd", [])
    assert box.evaluate("b => b.zsViewer.playing")
    assert not errors, errors
    context.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("url")
    parser.add_argument("--chrome")
    args = parser.parse_args()
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=args.chrome, args=["--disable-webgl"])
        check_viewer(browser, args.url)
        browser.close()
    print("Replay controls OK, linked tick, keyboard, pinch, cancellation and tap in Canvas 2D.")
