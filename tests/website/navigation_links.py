"""Navigation regressions for a disposable two-server installation with the base map in both rotations."""
import json
import re
from urllib.parse import parse_qs, urljoin, urlsplit


def check_links(page, url, sql, db, widths=(360, 1440)):
    if not re.fullmatch(r'zs_qa_[0-9a-f]{12}', db) or urlsplit(url).hostname != '127.0.0.1':
        raise ValueError('Navigation fixtures require a disposable local installation')
    sql(f"""INSERT INTO {db}.zs_maps(server_id,map_id,name) VALUES(2,907,'BaSe');
        UPDATE {db}.zs_players SET site_steam='76561190000000001' WHERE (server_id,profile_id) IN ((1,1),(2,3))""")

    def publish(name, people):
        body = json.dumps(dict(map=name, players=people, motion=1)).encode().hex()
        sql(f"""INSERT INTO {db}.zs_server_live(server_id,sampled_at,ttl_seconds,data)
            VALUES(1,UTC_TIMESTAMP(),60,UNHEX('{body}')) ON DUPLICATE KEY UPDATE
            sampled_at=VALUES(sampled_at),ttl_seconds=60,data=VALUES(data)""")

    def navigate(link):
        address = urljoin(page.url, link.get_attribute('href'))
        with page.expect_navigation(wait_until='domcontentloaded'):
            if page.evaluate('navigator.maxTouchPoints > 0'):
                link.tap()
            else:
                link.focus()
                page.keyboard.press('Enter')
        assert page.url == address, (page.url, address)
        if anchor := urlsplit(address).fragment:
            assert page.locator('#' + anchor).count() == 1, address
        assert page.locator('footer').count() == 1

    def open_page(route, scope='1'):
        assert page.goto(url.replace('s=1', 's=' + scope) + route, wait_until='domcontentloaded').ok
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), page.url

    for width in widths:
        page.set_viewport_size(dict(width=width, height=800))
        open_page('maplist&q=base', 'all')
        cells = page.locator('tbody .mapname')
        assert cells.count() == 2 and cells.first.locator('a[href*="p=map&"]').count() == 0
        assert cells.last.locator('a[data-map-preview]').count() == 1
        navigate(cells.last.locator('a[href*="p=map&"]'))
        assert page.locator('h1').inner_text() == 'BaSe' and 's=2' in page.url

        for index, expected in enumerate([('recent', ''), ('recent', 'approved'), ('player', 'climb-pbs'), ('player', 'podium')]):
            open_page('players&q=Runner')
            link = page.locator('.runner dt a').nth(index)
            navigate(link)
            query = parse_qs(urlsplit(page.url).query)
            assert query['p'] == [expected[0]] and query['s'] == ['1']
            if expected[0] == 'recent':
                assert query['player'] == ['1'] and query.get('status', [''])[0] == expected[1]
                assert page.locator('tbody tr').count() > 0
            else:
                assert query['id'] == ['1'] and urlsplit(page.url).fragment == expected[1]
        open_page('players&q=Partner')
        navigate(page.locator('.runner dt a').nth(2))
        assert page.locator('#climb-pbs table').count() == 0

        open_page('players&q=Soldier', '2')
        navigate(page.locator('tbody a[href$="#stats-combat"]').first)
        open_page('players&q=Soldier', 'all')
        link = page.locator('tbody a[href*="stat=kills"]')
        total = link.inner_text()
        navigate(link)
        assert total in page.locator('#network-stat h2').inner_text()
        assert page.locator('#network-stat tbody tr').count() == 2

        people = [dict(id=1, name='Runner QA'), dict(id=0, name='Runner QA')]
        publish('ccw_5', people)
        open_page('server')
        navigate(page.locator('.live-map-row strong a'))
        assert 'ccw_5' in page.locator('h1').inner_text()
        publish('ccw_5', people)
        open_page('live')
        title = page.locator('[data-map-name]')
        roster = page.locator('.live-profiles')
        roster.locator('a').wait_for()
        assert roster.locator('li').count() == 2 and roster.locator('a').count() == 1
        assert 'map=ccw_5' in title.get_attribute('href')
        roster.locator('a').focus()
        # A map rotation and name change must preserve keyboard focus on the same player's profile.
        publish('fresh map', [dict(id=1, name='Renamed'), dict(id=2, name='Partner QA')])
        roster.get_by_role('link', name='Renamed').wait_for()
        assert roster.locator('a:focus').inner_text() == 'Renamed'
        assert title.inner_text() == 'fresh map'
        navigate(title)
        assert page.locator('h1').inner_text() == 'fresh map'
        publish('ccw_5', [dict(id=2,name='Partner QA')])
        open_page('live')
        page.locator('.live-profiles a').wait_for()
        navigate(page.locator('.live-profiles a'))
        assert 'Partner QA' in page.locator('h1').inner_text()
        open_page('live')
        sql(f"UPDATE {db}.zs_server_live SET sampled_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE server_id=1")
        page.wait_for_function("document.querySelector('.motion-view').classList.contains('live-waiting')")
        assert title.get_attribute('href') is None and roster.locator('a').count() == 0
    print('Passed map rotation, player metrics, live map/profile navigation and expiry at', widths, 'px.',flush=True)
