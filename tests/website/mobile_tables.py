"""Touch regressions for a disposable copy of the public installer with two server fixtures.

The installation test supplies a SQL function, its unique QA database, the local site
URL, and its temporary administrator password. Screenshots contain only test data.
"""
import json
import re
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

def seed_combat(sql,db):
    if not re.fullmatch(r'zs_qa_[0-9a-f]{12}',db):
        raise ValueError('RSCS fixtures require a disposable installation-test database')
    def packed(value): return json.dumps(value,separators=(',',':'))
    archived=[dict(id=n+100,name=f'Arena {n:02}',season_points=str(72-n),kills=n%4,deaths=n,wins=0) for n in range(36)]
    snapshot={'season':{'id':2},'seasons':[{'id':1,'top':archived}],
              'weapons':[{'key':'ak','name':'AK-74','kills':189,'shots':500},{'key':'mp5','kills':25,'shots':90}]}
    sql(f"UPDATE {db}.zs_server SET data='{packed(snapshot)}' WHERE server_id=2")
    keys=('ak','mp5','socom','barrett','minimi')
    mapdata={'matchups':[[a,b,5*i+j+1] for i,a in enumerate(keys) for j,b in enumerate(keys) if i!=j]}
    sql(f"UPDATE {db}.zs_maps SET data='{packed(mapdata)}' WHERE server_id=2 AND name='ctf_Ash'")
    vals=[]; maps=[]
    for n in range(36):
        stats={'season':2,'season_points':72-n,'season_kills':n%4,'season_time_sec':60,'season_wins':1,
               'weapons':{'ak':{'kills':n%4,'deaths':n,'hits':n,'shots':2*n,'time_sec':n*50,'longest_hit_m':n/2}}}
        vals.append(f"(2,{n+100},'Arena {n:02}',301,'{packed(stats)}')")
        maps.append(f"(2,{n+100},'ctf_Ash',{n%4},{n},2)")
    sql(f"INSERT INTO {db}.zs_players(server_id,profile_id,name,playtime_sec,data) VALUES"+','.join(vals))
    sql(f"INSERT INTO {db}.zs_player_map_stats(server_id,account_id,map_name,kills,deaths,matches) VALUES"+','.join(maps))
    vals=','.join(f"(INET6_ATON('192.0.2.{n}'),{n%3+1},1999999900+{n},{int(n==32)})" for n in range(1,36))
    sql(f"INSERT INTO {db}.zs_web_login_limits(ip,strikes,until_at,permanent) VALUES"+vals)
    vals=','.join(f"(1888888800+{n},INET6_ATON('192.0.2.{n}'),'failed','Tester {n:02}')" for n in range(1,36))
    sql(f"INSERT INTO {db}.zs_web_login_events(at_time,ip,event,actor) VALUES"+vals)

def no_overflow(page):
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'),page.url

def tap_sort(page,container,column):
    link=page.locator(f'{container} a.order-link[data-column="{column}"]')
    link.scroll_into_view_if_needed()
    box=link.bounding_box()
    assert box and box['width']>=43.9 and box['height']>=43.9,(column,box,page.url)
    left=link.evaluate("a => a.closest('.scroll').scrollLeft")
    with page.expect_navigation(wait_until='load'):link.tap()
    no_overflow(page)
    after=page.locator(f'{container} .scroll').first.evaluate('s=>s.scrollLeft')
    assert left==0 or abs(after-left)<8,(column,left,after)
    return parse_qs(urlsplit(page.url).query)

def check_touch(pwctl,url,sql,db,password,artifacts,chrome=None):
    if urlsplit(url).hostname not in ('localhost','127.0.0.1','::1'):
        raise ValueError('The seeded admin test requires a local website')
    artifacts=Path(artifacts)
    seed_combat(sql,db)
    base=url.split('?')[0]+'?s=2&p='
    for model,engine in [('Pixel 7','chromium'),('iPhone 13','webkit')]:
        device=dict(pwctl.devices[model]);device.pop('default_browser_type',None)
        browser=getattr(pwctl,engine).launch(**({'executable_path':chrome} if chrome and engine=='chromium' else {}))
        ctx=browser.new_context(**device,locale='pl-PL')
        p=ctx.new_page();p.set_default_timeout(8000)
        console=[];p.on('pageerror',lambda e:console.append(str(e)))
        p.goto(base+'weapons&w=ak&q=Arena')
        assert p.evaluate("matchMedia('(pointer:coarse)').matches")
        assert p.locator('.srv select').evaluate("e=>getComputedStyle(e).colorScheme")=='dark'
        assert p.locator('#best tbody tr').count()==25
        assert p.locator('.menu-toggle').is_visible()
        p.evaluate("document.addEventListener('touchstart',()=>document.body.dataset.touch='yes',{once:true})")
        p.locator('.menu-toggle').tap();assert p.locator('.menu a[href*="p=players"]').is_visible()
        assert p.locator('body').get_attribute('data-touch')=='yes'
        p.locator('.menu-toggle').tap()
        tap_sort(p,'#best','kills')
        assert tap_sort(p,'#best','time')['order']==['kills,time']
        assert p.locator('#best .sort-mark sup').all_text_contents()==['1','2']
        assert p.locator('#best tbody tr td:nth-child(2)').first.inner_text()=='Arena 00'
        with p.expect_navigation():p.locator('#best a[rel=next]').tap()
        assert p.locator('#best tbody tr').count()==11 and 'q=Arena' in p.url
        assert p.locator('#best tbody tr td:nth-child(2)').first.inner_text()=='Arena 30'
        p.screenshot(path=artifacts/f'{engine}-bron.png')
        p.goto(base+'map&map=ctf_Ash&q=Arena&order=player')
        tap_sort(p,'#map-duels','kills');state=tap_sort(p,'#map-duels','victim')
        assert state['order']==['player'] and state['q']==['Arena']
        with p.expect_navigation():p.locator('#map-duels a[rel=next]').tap()
        assert p.locator('#map-duels tbody tr').count()==5
        state=tap_sort(p,'#map-players','kills')
        assert state['duelorder']==['kills,victim'] and state['duelpage']==['2']
        for season in (1,2):
            p.goto(base+f'seasons&season={season}&order=-player,kills')
            assert p.locator('tbody tr').first.locator('td').first.inner_text()=='36',p.locator('main').inner_text()[:600]
            assert 'Arena 35' in p.locator('tbody tr').first.inner_text()
            with p.expect_navigation():p.locator('.pager a[rel=next]').tap()
            assert 'Arena 05' in p.locator('tbody tr').first.inner_text()
        for route in ['server','players','map&map=ctf_Ash','player&id=100','weapons','demo','seasons']:
            p.goto(base+route);no_overflow(p)
        p.goto(base+'admin&a=security');assert 'p=login' in p.url
        p.locator('[name=name]').fill('QA');p.locator('[name=pass]').fill(password)
        with p.expect_navigation():p.locator('button.primary').tap()
        p.goto(base+'admin&a=security')
        tap_sort(p,'#blocks','strikes');tap_sort(p,'#blocks','ip')
        assert tap_sort(p,'#login-log','action')['blockorder']==['strikes,ip']
        state=tap_sort(p,'#login-log','actor');assert state['logorder']==['action,actor']
        with p.expect_navigation():p.locator('#blocks a[rel=next]').tap()
        assert p.locator('#blocks tbody tr').count()==5 and p.locator('#login-log tbody tr').count()==30
        with p.expect_navigation():p.locator('#login-log a[rel=next]').tap()
        state=parse_qs(urlsplit(p.url).query)
        assert state['blocks']==state['page']==['2'] and state['blockorder']==['strikes,ip']
        p.screenshot(path=artifacts/f'{engine}-administrator.png')
        for route in ('admin&a=servers','admin&a=security','admin&a=icons','admin&a=history','demo'):
            p.goto(base+route);no_overflow(p)
        height,width=device['viewport']['height'],device['viewport']['width']
        p.set_viewport_size({'width':height,'height':width})
        p.goto(base+'weapons&q=Arena&order=deaths,-kills');no_overflow(p)
        assert p.locator('#best tbody tr').count()==25
        p.goto(base+'admin&a=security');no_overflow(p)
        assert not console,console
        browser.close()
        print('Verified guest and admin, mobile touch, rotation, paginated scoped and independent sorts:',model,engine,flush=True)


if __name__ == '__main__':
    print('skipped: a module; a program that sets up a throwaway website and database calls its check_touch (needs Playwright)')
    raise SystemExit(2)
