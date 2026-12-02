"""Browser regression checks for a populated run list, its controls and the Climb dashboard."""
from urllib.parse import parse_qs, urlsplit


def query(page):
    return parse_qs(urlsplit(page.url).query)


def check_order(page, url, map_name, player):
    from urllib.parse import urlencode
    page.goto(url + 'recent&' + urlencode({'map': map_name, 'lang': 'pl'}))
    search = page.locator('#run-search input[type=search]')
    assert search.get_attribute('placeholder') == 'Szukaj gracza'
    search.fill(player)
    page.locator('.run-filters summary').click()
    page.locator('[name=from]').fill('0,001')
    page.locator('[name=to]').fill('5:00.000')
    page.locator('.run-filter-fields button').click()
    for key in ('player', 'time', 'date'):
        page.locator(f'a[data-column="{key}"]').click()
    active = query(page)
    assert active['order'] == ['player,time,date']
    assert active['map'] == [map_name] and active['q'] == [player] and active['from'] == ['0,001']
    assert page.locator('th .sort-mark sup').all_text_contents() == ['3', '1', '2']
    assert page.locator('th[aria-sort=ascending] [data-column=player]').count() == 1
    page.locator('[data-column=time]').click()
    assert query(page)['order'] == ['player,-time,date']
    page.locator('[data-column=time]').click()
    assert query(page)['order'] == ['player,date']
    page.locator('.run-filter-fields select').select_option('flag_teleport')
    page.locator('.run-filter-fields button').click()
    for cell in page.locator('tbody tr td:nth-last-child(2)').all():
        assert 'teleport' in cell.inner_text().lower()
    page.locator('[name=to]').fill('9:77')
    page.locator('.run-filter-fields button').click()
    assert page.locator('.note.warn').is_visible() and not page.locator('main tbody').count()


def check_dashboard_icons(page, url, family):
    page.goto(url + 'home')
    icons = page.locator('.tiles').first.locator('.tile-icon > i.fa-solid')
    assert icons.count() == 7
    info = icons.evaluate_all("""async (icons, family) => {
      await document.fonts.load('900 20px '+family);
      const c=document.createElement('canvas');
      c.width=40; c.height=40;
      const ctx=c.getContext('2d');
      function glyph(text) {
        ctx.clearRect(0,0,40,40);
        ctx.fillText(text,2,30);
        return c.toDataURL();
      }
      return icons.map(i => {
        const font=getComputedStyle(i).fontFamily;
        ctx.font='900 24px '+font;
        const content = getComputedStyle(i,'::before').content.match(/^"([^"]+)"/);
        const painted = content && glyph(content[1]);
        return [i.getAttribute('aria-hidden'),font,!!painted && painted!==glyph(String.fromCodePoint(0x10ffff)),painted];
      });
    }""", family)
    assert all(hidden == 'true' and family in font and painted for hidden, font, painted, _ in info)
    assert len({data for _, _, _, data in info}) == 7
    for width in (320, 589, 1440, 2560):
        page.set_viewport_size({'width': width, 'height': 860})
        assert icons.evaluate_all("""icons => icons.every(i => {
          const a=i.getBoundingClientRect(), b=i.parentElement.getBoundingClientRect();
          const v=i.previousElementSibling.getBoundingClientRect();
          return a.right<=b.right && a.left>=v.right-1;
        })""")


if __name__ == '__main__':
    import argparse
    from urllib.parse import urlencode, urlunsplit
    from playwright.sync_api import sync_playwright

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('url', help='URL of a Climb site, including its server ID')
    parser.add_argument('--map', required=True)
    parser.add_argument('--player', required=True)
    parser.add_argument('--chrome', help='Chromium executable')
    args = parser.parse_args()
    parts = urlsplit(args.url)
    scope = parse_qs(parts.query).get('s', ['1'])[0]
    base = urlunsplit(parts._replace(query=urlencode({'s': scope}), fragment='')) + '&p='
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chrome)
        page = browser.new_page()
        page.goto(base + 'home')
        icon = page.locator('.tile-icon i.fa-solid').first
        family = icon.evaluate("e=>getComputedStyle(e).fontFamily.split(',')[0].trim()")
        check_dashboard_icons(page, base, family)
        check_order(page, base, args.map, args.player)
        browser.close()
    print('Run filters, ordering and dashboard icons passed.')
