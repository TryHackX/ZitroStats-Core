"""Check list search controls and filter persistence on a Climb server's maps page."""
import argparse
from urllib.parse import parse_qs, urlencode, urlsplit, urlunsplit

from playwright.sync_api import sync_playwright


def check_maps(page, address):
    parts = urlsplit(address)
    params = {key: values[-1] for key, values in parse_qs(parts.query).items()}
    params.pop("q", None)
    params.update(p="maps", t="climb", kind="normal", sort="tier", page="2")
    retained = {key: [params[key]] for key in ("s", "kind", "sort", "t") if key in params}
    for language in ("pl", "en"):
        params["lang"] = language
        page.goto(urlunsplit(parts._replace(query=urlencode(params), fragment="")))
        form = page.locator("main form.search")
        for has_query in (False, True):
            if has_query:
                form.locator("input[type=search]").fill("ctf")
                form.locator("button").click()
                active = parse_qs(urlsplit(page.url).query)
                assert active["q"] == ["ctf"] and "page" not in active
                assert all(active.get(key) == value for key, value in retained.items())
            for width in (320, 390, 589, 768, 1024, 1440, 2560):
                page.set_viewport_size({"width": width, "height": 850})
                sizes = form.evaluate("""form => {
                    const input = form.querySelector('input[type=search]');
                    const field = input.getBoundingClientRect();
                    const button = form.querySelector('button').getBoundingClientRect();
                    const style = getComputedStyle(input);
                    const canvas = document.createElement('canvas').getContext('2d');
                    canvas.font = style.font;
                    const text = canvas.measureText(input.placeholder).width;
                    const padding = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight);
                    return [Math.abs(field.y+field.height/2-button.y-button.height/2),
                        input.clientWidth-padding-text, button.right, form.getBoundingClientRect().right];
                }""")
                assert sizes[0] <= 2 and sizes[1] >= 1 and sizes[2] <= sizes[3]+1, (language, width, sizes)
            if has_query:
                form.locator(".clear").click()
                active = parse_qs(urlsplit(page.url).query)
                assert "q" not in active
                assert all(active.get(key) == value for key, value in retained.items())


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("url")
    parser.add_argument("--chrome", help="Path to a Chromium executable")
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chrome)
        check_maps(browser.new_page(), args.url)
        browser.close()
    print("Map search, submit and clear passed in both languages at seven widths.")
