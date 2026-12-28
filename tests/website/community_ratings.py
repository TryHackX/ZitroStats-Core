"""Regression checks against the disposable installed website and MariaDB fixtures."""
import hashlib


def seed_rating_accounts(sql, db):
    for profile in (1,2):
        salt=hashlib.sha256(f'rating-test-{profile}'.encode()).hexdigest()[:32]
        result=hashlib.pbkdf2_hmac('sha256',b'RatingTest!2026',bytes.fromhex(salt),10000)
        verifier=hashlib.sha256(result.hex().encode('ascii')).hexdigest()
        stamp=hashlib.sha256(f'disposable-account-{profile}'.encode()).hexdigest()
        sql(f"""UPDATE {db}.zs_players SET site_steam='' WHERE server_id=1 AND profile_id={profile};
          INSERT INTO {db}.zs_player_credentials(server_id,profile_id,account_stamp,salt,iterations,verifier,codepage)
          VALUES(1,{profile},'{stamp}','{salt}',10000,'{verifier}',1250)
          ON DUPLICATE KEY UPDATE account_stamp=VALUES(account_stamp),salt=VALUES(salt),iterations=10000,verifier=VALUES(verifier),codepage=1250;""")


def submit_password(page,profile,password):
    form=page.locator('form').filter(has=page.locator('input[name=password]'))
    form.locator('[name=account]').fill('#'+str(profile))
    form.locator('[name=password]').fill(password)
    with page.expect_navigation():form.locator('button[type=submit],button:not([type])').first.click()


def login_player(page,url,profile):
    page.goto(url+'account&lang=pl')
    submit_password(page,profile,'RatingTest!2026')


def capture_tooltip(page,control,path):
    tip=control.locator('.score-tip')
    stars=tip.locator('.score-star')
    assert tip.is_visible() and stars.count()==5
    # Verify painted visibility, including clipping by any overflow ancestors.
    for star in stars.all():
        assert star.evaluate('''s=>{const r=s.getBoundingClientRect(),x=r.x+r.width/2,y=r.y+r.height/2;
            const style=s.closest('.score-tip').style;style.pointerEvents='auto';
            try{return s.contains(document.elementFromPoint(x,y))}finally{style.pointerEvents=''}}''')
    box=control.bounding_box(); popup=tip.bounding_box()
    scroll=page.evaluate('({x:scrollX,y:scrollY,w:innerWidth,h:innerHeight})')
    left=max(0,min(box['x'],popup['x'])-12); top=max(0,min(box['y'],popup['y'])-12)
    right=min(scroll['w'],max(box['x']+box['width'],popup['x']+popup['width'])+12)
    bottom=min(scroll['h'],max(box['y']+box['height'],popup['y']+popup['height'])+12)
    page.screenshot(path=str(path),clip={'x':left+scroll['x'],'y':top+scroll['y'],'width':right-left,'height':bottom-top})


def check_ratings(pwctl,p,url,sql,dbname,out):
    seed_rating_accounts(sql,dbname)
    # Simulate an anonymous historical vote from the earlier release.
    sql(f"""INSERT INTO {dbname}.zs_web_ratings(server_id,kind,target,voter,score)
        SELECT server_id,'run',CONCAT(run_id,'@',run_date),UNHEX(REPEAT('aa',32)),4
        FROM {dbname}.zs_climb_runs WHERE server_id=1 AND run_id=2""")
    context=p.context.browser.new_context(viewport={'width':1280,'height':850},color_scheme='dark')
    user=context.new_page()
    run=url+'run&run=2&lang=pl'
    user.goto(run)
    widget=user.locator('#rating')
    assert widget.locator('.rating-signin').count()==1 and widget.locator('.score-star').count()==5
    assert 'Oceny: 1' in widget.inner_text()
    assert widget.locator('.rating-halves').count()==0
    denied=user.request.post(run,form={'rating_vote':'1','score':'6'},headers={'Accept':'application/json'})
    assert denied.status==401

    login_player(user,url,1)
    user.goto(run)
    halves=widget.locator('.rating-halves')
    assert halves.locator('button').count()==10 and halves.locator('[aria-pressed=true]').count()==0
    first=halves.locator('button').first
    first.focus()
    for _ in range(6): user.keyboard.press('ArrowRight')
    assert user.locator(':focus').get_attribute('value')=='7'
    assert widget.get_attribute('data-mean')=='4'
    with user.expect_response(lambda r:r.request.method=='POST'):
        user.keyboard.press('Space')
    user.locator('#rating[data-mean="5.5"]').wait_for()
    widget.locator('.rating-count').first.hover()
    assert widget.locator('.score-tip').is_visible()
    assert '3,5' in widget.locator('.score-tip').inner_text() and widget.locator('.score-tip .score-star').count()==5
    capture_tooltip(user,widget.locator('.community-rating'),out/'rating-desktop.png')
    user.keyboard.press('Escape')
    assert not widget.locator('.score-tip').is_visible()

    # Second real account, same source network, using the ordinary HTML POST fallback.
    other=p.context.browser.new_context(java_script_enabled=False)
    try:
        user2=other.new_page();login_player(user2,url,2);user2.goto(run)
        with user2.expect_navigation():user2.locator('.rating-halves button[value="4"]').click()
        assert user2.locator('#rating').get_attribute('data-mean')=='5'
        assert user2.locator('.rating-halves [aria-pressed=true]').get_attribute('data-step')=='4'
    finally:other.close()
    user.reload()
    assert widget.locator('.rating-halves [aria-pressed=true]').get_attribute('data-step')=='7'
    assert 'Oceny: 3' in widget.inner_text()
    halves.locator('button[value="9"]').click()
    user.locator('#rating .rating-halves button[data-step="9"][aria-pressed=true]').wait_for()
    assert 'Oceny: 3' in widget.inner_text()
    # the step already given removes the rating
    halves.locator('button[data-step="9"]').click()
    user.locator('#rating[data-mean="4"]').wait_for()
    assert 'Oceny: 2' in widget.inner_text()

    user.goto(url+'map&map=ccw_5')
    assert 'Oceny: 0' in widget.inner_text()
    token=widget.locator('.score-form input[name=csrf]').input_value()
    for val,csrf,status in [('11',token,422),('0',token,422),('6','wrong',403)]:
        result=user.request.post(user.url,form={'rating_vote':'1','score':val,'op':'save','csrf':csrf},headers={'Accept':'application/json'})
        assert result.status==status
    assert sql(f"SELECT count(*) FROM {dbname}.zs_web_ratings WHERE kind='map'").strip()=='0'
    widget.locator('.rating-halves button[value="1"]').click()
    user.locator('#rating[data-mean="1"]').wait_for()
    user.goto(url+'map&map=CCW_5')
    assert widget.get_attribute('data-mean')=='1'
    user.goto(url+'maps&t=climb&q=ccw_5&lang=pl')
    table_score=user.locator('.map-score .table-score').first
    assert table_score.locator(':scope > .score-stars .score-star').count()==5
    table_score.hover()
    assert table_score.locator('.score-tip').is_visible() and '0,5' in table_score.locator('.score-tip').inner_text()
    capture_tooltip(user,table_score,out/'map-table-rating-desktop.png')
    sql(f"INSERT INTO {dbname}.zs_maps(server_id,map_id,name,plays,playtime_sec) VALUES(2,752,'ccw_5',1,40)")
    user.goto(url.replace('s=1','s=2')+'map&map=ccw_5&lang=en')
    assert 'Ratings: 0' in widget.inner_text()
    sql(f"DELETE FROM {dbname}.zs_maps WHERE server_id=2 AND map_id=752")
    user.goto(url+'players&lang=pl')
    def thumbnails(page):
        boxes=page.locator('.recent-run').evaluate_all("""rows=>rows.map(r=>[r.clientWidth,r.scrollWidth,
            r.querySelector('.run-preview').getBoundingClientRect().width,r.querySelector('.run-caption').clientWidth])""")
        assert boxes and all(scroll<=width+1 and thumb<=125 and caption>=100 for width,scroll,thumb,caption in boxes),boxes
    thumbnails(user)
    user.goto(url+'players&q=Runner')
    solo=user.locator('.runner:only-child')
    assert solo.count()==1
    assert solo.bounding_box()['width']>user.locator('.climb-directory').bounding_box()['width']*.9
    for width in (320,390,1280):
        p.set_viewport_size({'width':width,'height':850})
        for route in ('admin&a=servers','admin&a=icons','players'):
            p.goto(url+route+'&lang=pl')
            assert p.evaluate('document.documentElement.scrollWidth<=innerWidth'),(width,route)
            if route=='players':thumbnails(p)
            if width in (390,1280): p.locator('main').screenshot(path=str(out/(route.split('=')[-1]+'-'+str(width)+'.png')))
    # A password change invalidates active sessions. A fresh login still owns the map vote.
    salt='ab'*16
    password='ChangedRatingTest!2026'
    proof=hashlib.pbkdf2_hmac('sha256',password.encode('ascii'),bytes.fromhex(salt),10000)
    check=hashlib.sha256(proof.hex().encode('ascii')).hexdigest()
    sql(f"UPDATE {dbname}.zs_player_credentials SET salt='{salt}',verifier='{check}' WHERE server_id=1 AND profile_id=1")
    user.goto(url+'map&map=ccw_5')
    widget.locator('.rating-signin').click()
    submit_password(user,1,'RatingTest!2026')
    assert user.locator('.note.bad').count()==1
    submit_password(user,1,password)
    assert user.locator('#rating .rating-halves [aria-pressed=true]').get_attribute('data-step')=='1'
    context.close()
    browser=pwctl.webkit.launch()
    try:
        phone=browser.new_page(**pwctl.devices['iPhone 13'],color_scheme='dark')
        login_player(phone,url,2);phone.goto(run)
        phone.locator('#rating .rating-halves button[value="9"]').tap()
        phone.locator('#rating[data-mean="6.5"]').wait_for()
        assert phone.locator('.rating-strip .score-star').nth(3).evaluate("s=>getComputedStyle(s).getPropertyValue('--score-cut')").strip()=='75%'
        assert '4,5' in phone.locator('#rating .score-tip').inner_text()
        capture_tooltip(phone,phone.locator('.community-rating'),out/'rating-iphone.png')
        phone.goto(url+'map&map=ccw_5&lang=pl')
        phone.locator('.rating-halves button[value="7"]').tap()
        phone.locator('#rating[data-mean="4"]').wait_for()
        phone.goto(url+'maps&t=climb&q=ccw_5')
        cell=phone.locator('.map-score .table-score').first
        cell.tap()
        assert '3,5' in cell.locator('.score-tip').inner_text()
        capture_tooltip(phone,cell,out/'map-table-rating-iphone.png')
        cell.tap()
        phone.locator('.rating-wrap').wait_for()
    finally:browser.close()
    print('Ratings: historical vote, verified guest gate, two game accounts on one IP, direct half-stars, average, tooltip, changes, removal, keyboard, native POST, iPhone touch passed.',flush=True)


if __name__ == '__main__':
    print('skipped: a module; a program that sets up a throwaway website and database calls its check_ratings (needs Playwright)')
    raise SystemExit(2)
