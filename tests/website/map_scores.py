"""Map ratings across pages and servers, plus the registry edit/add workflow."""
import re
from urllib.parse import urlsplit
from community_ratings import login_player, seed_rating_accounts


def check_map_scores(page, url, sql, db, state):
    if urlsplit(url).hostname not in ('localhost', '127.0.0.1', '::1') or not re.fullmatch(r'zs_qa_[0-9a-f]{12}', db):
        raise ValueError('These fixtures require a disposable installation-test database')
    maps = [f'qa_stars_{i:02}' for i in range(35)]
    registry = state / 'servers.json'
    previous = registry.read_bytes() if registry.is_file() else None
    try:
        registry.write_text('{"1":{"name":"Climb QA","mode":"climb"},"2":{"name":"RSCS QA","mode":"rscs"}}')
        general = ','.join(f"(2,{8000+i},'{name}',1,30)" for i, name in enumerate(maps))
        climb = ','.join(f"(1,'{name}',2,1,30)" for name in maps)
        runs = ','.join(f"(1,{8000+i},1,'{name}','pure','QA',600,10000,'2026-01-01','approved','qa.sdm')" for i, name in enumerate(maps))
        sql(f"""USE {db};
            INSERT INTO zs_maps(server_id,map_id,name,plays,playtime_sec) VALUES {general};
            INSERT INTO zs_climb_maps(server_id,map_name,runs,finishes,seconds) VALUES {climb};
            INSERT INTO zs_climb_runs(server_id,run_id,account_id,map_name,climb_mode,player_name,ticks,ms,run_date,status,demo) VALUES {runs};
            INSERT INTO zs_web_ratings(server_id,kind,target,voter,score) VALUES
            (1,'map','qa_stars_33',UNHEX(SHA2('a',256)),2),(1,'map','qa_stars_33',UNHEX(SHA2('b',256)),2),
            (2,'map','qa_stars_33',UNHEX(SHA2('a',256)),8),(2,'map','qa_stars_34',UNHEX(SHA2('a',256)),6),
            (1,'run','qa_stars_33',UNHEX(SHA2('a',256)),10),(777,'map','qa_stars_33',UNHEX(SHA2('a',256)),10);""")

        base = url.split('?')[0] + '?s='
        for scope, kind, first, mean in [('1','climb',33,'1,00'),('2','all',33,'4,00'),('all','all',34,'3,00')]:
            target = f'{base}{scope}&p=maps&t={kind}&lang=pl&q=qa_stars_&order=-rating'
            assert page.goto(target).status == 200
            table = page.locator('#maps table' if scope == 'all' else 'table.maps')
            rows = table.locator('tbody tr')
            assert rows.count() == 30
            assert maps[first] in rows.first.inner_text()
            badge = rows.first.locator('.table-score')
            assert mean in badge.get_attribute('aria-label') and badge.locator('.score-stars > span').count() == 5
            if scope == 'all':
                shared = rows.nth(1)
                assert maps[33] in shared.inner_text()
                # Four half-steps per vote: (2+2+8)/3. Averages of server averages would give 2.50 stars.
                assert '2,00' in shared.locator('.table-score').get_attribute('aria-label')
                assert 'Oceny: 3' in shared.inner_text() and not shared.locator('a.table-score').count()
            else:
                assert '#rating' in badge.get_attribute('href')
            next_page = page.locator('#maps .pager [rel=next]' if scope == 'all' else 'main .pager [rel=next]').first
            next_page.click()
            assert rows.count() == 5 and 'q=qa_stars_' in page.url
            assert 'Brak ocen' in rows.first.locator('.table-score').get_attribute('aria-label')
            page.goto(target.replace('-rating', 'rating'))
            assert maps[33 if scope != '2' else 34] in rows.first.inner_text()

        # The same account should see its own score in either directory.
        sql(f"DELETE FROM {db}.zs_maps WHERE server_id=2 AND name='qa_stars_20'")
        seed_rating_accounts(sql, db)
        user = page.context.browser.new_page()
        try:
            login_player(user, url, 1)
            user.goto(url+'map&map=qa_stars_20&lang=pl')
            user.locator('.rating-halves button[value="9"]').click()
            user.locator('#rating[data-mean="9"]').wait_for()
            for scope in ('1', 'all'):
                user.goto(base+scope+'&p=maps&q=qa_stars_20')
                badge = user.locator('.table-score').first
                badge.hover()
                tip = badge.locator('.score-tip')
                assert tip.is_visible() and '4,5' in tip.inner_text()
                assert tip.locator('.score-star').count() == 5
        finally:
            user.context.close()
        panel = url + 'admin&a=servers'
        for width in (320, 390, 1440):
            page.set_viewport_size({'width':width,'height':850})
            page.goto(panel)
            assert page.locator('form.registry-form').count() == 0
            page.locator('.registry-add').click()
            assert page.locator('form.registry-form').is_visible()
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            page.locator('.registry-actions a').click()
            page.locator('.registry-edit').first.click()
            assert page.locator('[name=server_id]').get_attribute('readonly') is not None
            assert page.locator('[name=name]').input_value() == 'Climb QA'
            assert page.locator('.registry-edit[aria-current]').count() == 1
        page.goto(panel + '&add=1')
        page.locator('[name=server_id]').fill('2')
        page.locator('[name=name]').fill('New QA')
        page.locator('[name=mode]').select_option('ctf')
        page.locator('.registry-actions button').click()
        assert page.get_by_role('alert').is_visible()
        assert page.locator('[name=name]').input_value() == 'New QA'
        assert page.locator('[name=mode]').input_value() == 'ctf'
        page.locator('[name=server_id]').fill('3')
        page.locator('.registry-actions button').click()
        page.locator('.registry-edit',has_text='New QA').click()
        page.locator('[name=name]').fill('Updated QA')
        page.locator('.registry-actions button').click()
        assert page.locator('.registry-edit',has_text='Updated QA').count() == 1
        print('Map ratings across 35 maps and two servers, weighted averages, pagination, and mobile registry add/edit verified.',flush=True)
    finally:
        if previous is None:
            registry.unlink(missing_ok=True)
        else:
            registry.write_bytes(previous)
        sql(f"""USE {db};
            DELETE FROM zs_web_ratings WHERE target IN ('qa_stars_20','qa_stars_33','qa_stars_34');
            DELETE FROM zs_climb_runs WHERE server_id=1 AND run_id BETWEEN 8000 AND 8034;
            DELETE FROM zs_climb_maps WHERE server_id=1 AND LEFT(map_name,9)='qa_stars_';
            DELETE FROM zs_maps WHERE server_id=2 AND map_id BETWEEN 8000 AND 8034;""")


def check_map_touch(pwctl, admin, url):
    browser = pwctl.webkit.launch()
    try:
        phone = browser.new_page(**pwctl.devices['iPhone 13'], storage_state=admin.context.storage_state())
        phone.goto(url+'maps&t=climb&q=ccw_5&lang=pl')
        score = phone.locator('.map-score a').first
        score.tap()
        score.locator('.score-tip').wait_for()
        score.tap()
        phone.wait_for_url(re.compile(r'#rating$'),timeout=5000)
        phone.locator('#rating').wait_for()
        phone.goto(url+'admin&a=servers')
        phone.locator('.registry-add').tap()
        phone.locator('input[name=name]').fill('Climb Test')
        phone.locator('.registry-actions a').tap()
        phone.locator('.registry-edit').first.tap()
        phone.locator('input[name=server_id][readonly]').wait_for()
        assert phone.locator('[name=server_id]').get_attribute('readonly') is not None
        assert phone.evaluate('document.documentElement.scrollWidth <= innerWidth')
        assert phone.locator('.registry-editor').bounding_box()['width'] <= phone.viewport_size['width']
        print('iPhone 13 WebKit touch: map rating deep link, registry editing, labels and layout verified.', flush=True)
    finally:
        browser.close()


if __name__ == '__main__':
    print('skipped: a module; a program that sets up a throwaway website and database calls its check_map_scores and check_map_touch (needs Playwright)')
    raise SystemExit(2)
