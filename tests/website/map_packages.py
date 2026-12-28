"""Browser checks for the disposable two-server rotation fixture (base.pms installed)."""
import json
import re
import time
import zipfile
from io import BytesIO
from urllib.parse import urljoin
from urllib.parse import urlsplit


def check_preview(page, link, touch=False, polygons=1):
    tap = lambda locator: locator.tap() if touch else locator.click()
    tap(link)
    popup = page.locator('dialog[open]')
    assert popup.is_visible()
    viewer = page.frame_locator('dialog iframe')
    zoom = viewer.locator('button').filter(has=viewer.locator('i.fa-plus'))
    zoom.wait_for()
    # A working button can still be blank inside the independent iframe.
    icons = viewer.locator('.rp-icon-button i')
    glyphs = icons.evaluate_all("""async nodes => {
        await document.fonts.ready;
        const loaded = Array.from(document.fonts).filter(face => face.status === 'loaded');
        return nodes.map(icon => {
            const style = getComputedStyle(icon, '::before');
            const size = icon.getBoundingClientRect();
            return size.width > 0 && size.height > 0 &&
                loaded.some(face => face.family.includes('Font Awesome') &&
                    style.fontFamily.includes(face.family.replace(/["']/g, ''))) &&
                !!style.getPropertyValue('--fa').trim() && style.content !== 'none' && style.content !== 'normal';
        });
    }""")
    assert len(glyphs) >= 2 and all(glyphs), glyphs
    map_box = viewer.locator('.replay')
    assert map_box.evaluate('e=>e.zsViewer.pms.polys.length') == polygons
    before = map_box.evaluate('e=>e.zsViewer.cam.z')
    tap(zoom)
    assert map_box.evaluate('e=>e.zsViewer.cam.z') > before
    if touch: tap(popup.get_by_role('button', name='Zamknij'))
    else: page.keyboard.press('Escape')
    popup.wait_for(state='detached')
    assert link.evaluate('el => el === document.activeElement')


def check_packages(page, url, state, browser):
    from map_rotation import Worker
    if urlsplit(url).hostname != '127.0.0.1' or not (state / 'map.zip').is_file():
        raise ValueError('Requires a disposable local map rotation fixture')
    page.goto(url + 'admin&a=maplist')
    page.select_option('select[name=group]', 'all')
    page.locator('button[value=policy]').click()
    worker = Worker(state/'game', state/'exchange')
    worker.scan()
    guest = browser.new_context(viewport={'width': 360, 'height': 820})
    uploader = guest.new_page()
    target = url + 'maplist'
    errors = []
    uploader.on('pageerror', lambda e: errors.append(str(e)))

    def open_form():
        assert uploader.goto(target).ok
        uploader.locator('#map-upload > summary').click()
        assert uploader.evaluate('document.documentElement.scrollWidth <= innerWidth')
        return uploader.locator('.package-form')

    def challenge(context, form):
        # Read only the locally generated fixture session, whose answer is random.
        nonce = form.locator('[name=nonce]').input_value()
        cookie = next(c['value'] for c in context.cookies() if c['name'] == 'zsweb')
        file = state / ('sess_' + cookie)
        for _ in range(40):
            try: session = file.read_text(encoding='utf-8')
            except PermissionError:
                time.sleep(.05)
                continue
            match = re.search(r'"answer";s:6:"([A-Z0-9]+)"', session.partition(nonce)[2])
            if match: return match[1]
            time.sleep(.05)
        raise AssertionError('Fixture challenge not found')

    form = open_form()
    file = form.locator('[type=file]')
    file.set_input_files({'name':'test.txt', 'mimeType':'text/plain', 'buffer':b'fixture'})
    assert not file.evaluate('el => el.checkValidity()')
    original = guest.request.get(target + '&download=map&map=base').body()
    throttled = None
    if browser.browser_type.name == 'chromium':
        # A normal ZIP comment gives this tiny map enough bytes to observe
        # transfer progress without changing any maps or assets.
        packed = BytesIO(original)
        with zipfile.ZipFile(packed, 'a') as archive: archive.comment = b'fixture' * 8000
        original = packed.getvalue()
    file.set_input_files({'name':'rotation.zip', 'mimeType':'application/zip','buffer':original})
    assert file.evaluate('el => el.checkValidity()')
    form.locator('[name=code]').fill('000000')
    old_nonce = form.locator('[name=nonce]').input_value()
    form.locator('button[type=submit]').click()
    uploader.wait_for_function('previous => document.querySelector("[name=nonce]").value !== previous', arg=old_nonce)
    assert file.evaluate('el => el.files.length') == 1
    form.locator('[name=code]').fill(challenge(guest, form))
    if browser.browser_type.name == 'chromium':
        throttled = guest.new_cdp_session(uploader)
        throttled.send('Network.enable')
        throttled.send('Network.emulateNetworkConditions', dict(offline=False, latency=0,
                       downloadThroughput=-1, uploadThroughput=18000))
    with uploader.expect_navigation():
        form.locator('button[type=submit]').click()
        if throttled:
            form.locator('progress[value]:not([value="0"]):not([value="100"])').wait_for()
    if throttled: throttled.detach()
    receipt = uploader.locator('#package-receipt')
    assert receipt.get_attribute('data-state') == 'waiting'
    receipt_url = uploader.url
    assert page.context.request.get(receipt_url).status == 404
    worker.jobs()
    uploader.locator('#package-receipt[data-state=duplicate]').wait_for()
    assert 'zainstalowane' in receipt.inner_text()

    js_off = browser.new_context(java_script_enabled=False)
    basic = js_off.new_page()
    basic.goto(target + '&upload=1')
    form = basic.locator('.package-form')
    from map_rotation_test import map_bytes
    staged = BytesIO()
    texture = (state/'game/textures/a.png').read_bytes()
    with zipfile.ZipFile(staged,'w') as archive:
        archive.writestr('maps/new.pms',map_bytes().replace(b'a.png',b'b.png'))
        archive.writestr('textures/b.png',texture)
    form.locator('input[type=file]').set_input_files({'name':'new.zip','mimeType':'application/zip','buffer':staged.getvalue()})
    form.locator('[name=code]').fill(challenge(js_off, form))
    with basic.expect_navigation():
        form.locator('button[type=submit]').click()
    assert basic.locator('#package-receipt').get_attribute('data-state') == 'waiting'
    worker.jobs()
    basic.reload()
    assert basic.locator('#package-receipt').get_attribute('data-state') == 'pending'
    for width in (360, 1440):
        uploader.set_viewport_size({'width':width, 'height':820})
        uploader.goto(target)
        check_preview(uploader, uploader.locator('tbody a[data-map-preview]').first)
        page.set_viewport_size({'width':width, 'height':820})
        page.goto(url + 'admin&a=maplist')
        review = page.locator('.package-review').filter(has_text='new')
        review.locator(':scope > summary').click()
        assert review.locator('.package-metrics').is_visible()
        assert not review.locator('.package-folder li').first.is_visible()
        review.locator('.package-paths > summary').click()
        review.locator('.package-folder > summary').first.click()
        assert review.locator('.package-folder li').first.is_visible()
        private_preview=review.locator('.package-map a[data-map-preview]')
        private_href=urljoin(page.url,private_preview.get_attribute('href'))
        assert guest.request.get(private_href).status==404
        assert page.context.request.get(private_href+'&kind=texture&name=b.png').body()==texture
        check_preview(page,private_preview)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        duplicate = page.locator('.package-review').filter(has_text='Duplikat paczki')
        assert duplicate.locator('button[value=approve]').count() == 0
    for width in (360,1440):
        page.set_viewport_size({'width':width,'height':820})
        if width==1440:
            # Legacy workers kept the ZIP and classified an installed duplicate as pending.
            legacy='d'*32
            staged_zip=state/'exchange/inbox'/(legacy+'.zip')
            staged_zip.write_bytes(original)
            worker.apply(dict(action='inspect',id=legacy))
            record=state/'exchange/reviews'/(legacy+'.json')
            review=json.loads(record.read_text(encoding='utf-8'))
            review.update(status='pending',blocked_reason='installed')
            record.write_text(json.dumps(review),encoding='utf-8')
            staged_zip.write_bytes(original)
        page.goto(url+'admin&a=maplist')
        duplicate=page.locator('.package-review').filter(has_text='Duplikat paczki')
        duplicate.locator(':scope > summary').click()
        remove=duplicate.get_by_role('button',name='Usuń duplikat')
        assert remove.is_visible()
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        with page.expect_navigation():
            remove.click()
        worker.jobs()
        duplicate.wait_for(state='detached')
        page.reload()
        assert duplicate.count()==0
        assert page.locator('.package-review').filter(has_text='new').count()==1
        assert worker.root.joinpath('maps/base.pms').is_file()
        if width==1440: assert not staged_zip.exists()
    assert uploader.goto(receipt_url).ok
    assert receipt.get_attribute('data-state')=='duplicate_removed'
    assert page.context.request.get(receipt_url).status==404
    assert not errors, errors
    js_off.close()
    guest.close()


if __name__ == '__main__':
    print('skipped: a module; a program that sets up a throwaway website and map rotation calls its check_packages and check_preview (needs Playwright)')
    raise SystemExit(2)
