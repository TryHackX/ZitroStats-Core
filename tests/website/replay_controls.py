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


def check_time_bar(browser, url):
    """The handle follows the replay also after a click on the bar; the keys of the map work on the bar too."""
    context = browser.new_context(viewport={"width": 1200, "height": 900})
    page = context.new_page()
    page.goto(url.split("#")[0])
    page.locator(".replay .rp-bar").first.wait_for()
    box = page.locator(".replay").first
    bar = box.locator("input[type=range]")
    bar.scroll_into_view_if_needed()
    # the run is long enough for the test at half its speed
    box.evaluate("b => { b.zsViewer.speed = .5; b.zsViewer.toggle(); }")
    place = bar.bounding_box()
    x, y = place["x"] + place["width"] * .2, place["y"] + place["height"] / 2

    def moves(what):
        first = int(bar.input_value())
        page.wait_for_timeout(300)
        assert int(bar.input_value()) > first, what

    page.mouse.click(x, y)
    moves("the handle stands after a click on the bar")
    page.mouse.move(x, y)
    page.mouse.down()
    page.mouse.move(x + 40, y)
    held = int(bar.input_value())
    page.wait_for_timeout(300)
    assert int(bar.input_value()) == held, "the handle leaves the pointer that holds it"
    page.mouse.move(x + 40, y - 200)
    page.mouse.up()
    moves("the handle stands after the pointer was let go beside the bar")
    page.keyboard.press("Space")
    assert box.evaluate("b => !b.zsViewer.playing"), "Space on the bar pauses"
    at = box.evaluate("b => b.zsViewer.t")
    page.keyboard.press("ArrowRight")
    assert box.evaluate("b => b.zsViewer.t") == at + 60, "an arrow on the bar moves by a second"
    page.keyboard.press("ArrowDown")
    assert box.evaluate("b => b.zsViewer.t") == at, "down is back"
    page.keyboard.press("Home")
    assert box.evaluate("b => b.zsViewer.t") == 0
    # the handle follows with the next frame, and the browser steps from where it stands
    page.wait_for_function("() => document.querySelector('.replay input[type=range]').value === '0'")
    page.keyboard.press("Control+ArrowRight")
    assert box.evaluate("b => b.zsViewer.t") <= 1, "a key with Ctrl is the browser's"
    # a viewer another demo replaces listens to the window no more
    assert box.evaluate("""b => { const v = b.zsViewer; v.scrub = true; dispatchEvent(new PointerEvent('pointerup'));
        const heard = !v.scrub; v.unbind(); v.scrub = true; dispatchEvent(new PointerEvent('pointerup')); return heard && v.scrub; }""")
    context.close()


def check_early_full_screen(browser, url):
    """'Enlarge' while the replay still loads: the full screen at once, or the cover of the page once its controls are there."""
    context = browser.new_context(viewport={"width": 1200, "height": 900})
    page = context.new_page()

    waiting = []
    page.route(lambda address: "f=replay" in address, lambda route: waiting.append(route))
    page.add_init_script("""window.asked = 0;
        Element.prototype.requestFullscreen = function () { ++window.asked; return Promise.reject(new Error('refused')); };""")
    for clicks, covered in ((1, True), (2, False)):
        page.goto(url.split("#")[0], wait_until="domcontentloaded")
        page.wait_for_function("() => document.querySelector('.replay')?.zsViewer")
        box = page.locator(".replay").first
        for _ in range(clicks):
            box.evaluate("b => b.zsViewer.toggleFull()")
            page.wait_for_timeout(50)
        assert page.evaluate("asked") == clicks, "the browser is asked while the replay loads"
        assert not box.evaluate("b => b.classList.contains('rp-pseudo-full')"), "no cover without the button that ends it"
        while waiting:
            waiting.pop().continue_()
        box.locator(".rp-full").wait_for()
        assert box.evaluate("b => b.classList.contains('rp-pseudo-full')") == covered, clicks
    context.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("url")
    parser.add_argument("--chrome")
    args = parser.parse_args()
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=args.chrome, args=["--disable-webgl"])
        check_viewer(browser, args.url)
        check_time_bar(browser, args.url)
        check_early_full_screen(browser, args.url)
        browser.close()
    print("Replay controls OK, linked tick, keyboard, time bar, full screen, pinch, cancellation and tap in Canvas 2D.")
