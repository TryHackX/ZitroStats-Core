"""The editor of teleports (assets/tele-editor.js): the work somebody did is not lost, whatever comes between - a version loaded,
Undo, a reload, a request beside it, a refusal, an answer that did not come - and the viewer under it stays quiet.

    python tests/website/tele_editor.py      (needs Playwright with a browser, else it is skipped; no website is needed)

The page is made up here; Website answers as pages/tele.php does, from versions kept in memory."""
import email
import json
import math
import re
import unittest
from html import escape
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

try:
    from playwright.sync_api import Error, sync_playwright
except ImportError:
    sync_playwright = None

ROOT = Path(__file__).resolve().parents[2] / 'website'
SITE = 'http://site.test/'
# the English words of the editor (the first of the two texts of a key)
WORDS = {}
for name, words in re.findall(r"'(tle_\w+|tl_conflict\w*)' => \['((?:[^'\\]|\\.)*)'", (ROOT / 'lib/lang_teleports.php').read_text('utf-8')):
    WORDS.setdefault(name.removeprefix('tle_'), words.replace("\\'", "'"))
FRAMES = [[tick, 10 + tick, 20, 0, 40, 20, 100, 0] for tick in range(0, 601)]
SAVE, PUBLISH, REJECT, UNDO = WORDS['save'], WORDS['publish'], WORDS['reject'], '[data-tele-undo]'


def tunnel(x=100, name='A'):
    return {'id': name, 'color': '#e4572e', 'way': 1, 'trigger': 'auto', 'flag': 'any', 'k': 1, 'arm': 1,
            'in': {'type': 'circle', 'x': x, 'y': 0, 'r': 20}, 'out': {'x': x + 200, 'y': 0}}


class Website:
    """One map of a server: its versions [number, state, objects, time, the request, whose], as pages/tele.php gives them."""

    def __init__(self):
        self.versions, self.requests, self.posts, self.views, self.clock = {}, 0, [], 0, 1766000000
        self.down = self.refuse = None   # the next answer is lost, or a refusal with these words

    def add(self, state, *tunnels, admin=True, request=0, note=''):
        self.clock += 60
        number = max(self.versions, default=0) + 1
        self.versions[number] = {'state': state, 'tunnels': list(tunnels), 'time': self.clock, 'request': request, 'admin': admin, 'note': note}
        return number

    def published(self):
        return next((n for n, v in self.versions.items() if v['state'] == 'published'), 0)

    def objects(self, number):
        return {'v': 2, 'geo': 'aa', 'tunnels': self.versions[number]['tunnels'], 'pads': []}

    def state(self, admin):
        now = self.published()
        return {'geo': 'aa', 'game': {'class': 'info', 'text': ''},
                'published': {'id': now, 'geo': 'aa', 'date': 'then', 'time': self.versions[now]['time'], 'by': 'admin', 'data': self.objects(now)} if now else None,
                'versions': [{'id': n, 'state': v['state'], 'date': 'then', 'time': v['time'], 'by': 'you', 'tunnels': len(v['tunnels']), 'pads': 0,
                              'note': v['note'], 'reason': 'too easy' if v['state'] == 'rejected' else '', 'mine': v['admin'] == admin,
                              'canEdit': v['state'] == 'draft' and v['admin'] == admin, 'request': v['request'] if admin else 0}
                             for n, v in sorted(self.versions.items(), reverse=True)],
                'canPropose': not admin, 'canPublish': admin, 'minTime': '', 'resetReady': False}

    def post(self, form, admin):
        """The answer to a form: its status and what it says."""
        self.posts.append(form)
        sent = json.loads(form['data'])['tunnels'] if 'data' in form else []
        op, number = form['op'], int(form.get('id') or 0)
        if self.refuse:
            words, self.refuse = self.refuse, None
            return 422, {'error': words}
        if op == 'save':
            old = self.versions.get(number)
            if old and old['state'] == 'draft':
                self.clock += 60
                old.update(tunnels=sent, time=self.clock)
            else:
                number = self.add('draft', *sent, admin=admin)
            return 200, {'id': number, 'message': 'saved #%d' % number}
        if op == 'publish':
            now = self.published()
            if now != int(form['based_on']):
                return 409, {'error': WORDS['tl_conflict'] % now if now else WORDS['tl_conflict_off']}
            if now:
                self.versions[now]['state'] = 'superseded'
            return 200, {'id': self.add('published', *sent), 'message': 'published'}
        if op == 'propose':
            self.requests += 1
            self.add('proposed', *sent, admin=False, request=self.requests, note=form['note'])
        elif op == 'reject':
            self.versions[number]['state'] = 'rejected'
        elif op == 'off':
            self.versions[self.published()]['state'] = 'superseded'
        return 200, {'message': op + ' done'}


class Editor:
    """The page of a map in the browser, with the editor open."""

    def __init__(self, page, site, admin=True, request=0, start=True, runs=False):
        self.page, self.site, self.admin, self.errors = page, site, admin, []
        page.on('pageerror', lambda error: self.errors.append(str(error)))
        page.route('**/*', self.answer)
        self.request, self.runs = request, runs
        page.goto(SITE + ('?tele=%d' % request if request else ''))
        if start and not request:
            self.open()
        if start:
            self.ready()

    def html(self, request):
        tracks = [{'url': '/run?run=1', 'run': 1, 'label': 'Player 0:10.000', 'color': '#38bdf8', 'date': '2026-12-01', 'viewUrl': '/view'}] if self.runs else []
        labels = escape(json.dumps(WORDS), quote=True)
        return f'''<!doctype html><html lang="en"><title>Map</title><link rel="stylesheet" href="/style.css"><script src="/app.js" defer></script><main id="content">
            <button type="button" class="btn small" data-tele-edit data-tele-js="/tele-editor.js" data-tele-api="/tele" data-tele-map="ctf_a" data-tele-key="zs-tele:1:ctf_a"
                data-tele-max="65536" data-csrf="x" data-tele-role="{'admin' if self.admin else 'member'}" {f'data-tele-request="{request}"' if request else ''}
                data-tele-labels="{labels}">Edit</button>
            <div class="map-overview"><section class="card map-media"><div class="map-stage"><div class="replay large" data-js="/replay.js"
                data-controls-js="/replay-controls.js" data-sdm-js="/sdm.js" data-geo="/geo" data-pms="" data-assets="" data-cps="" data-tracks='{json.dumps(tracks)}'
                data-labels='{{"play": "Play", "pause": "Pause"}}'><canvas class="rp-gl"></canvas><canvas class="rp-ov"></canvas><div class="rp-msg">Loading</div></div></div></section>
            <div class="map-facts">facts</div></div></main></html>'''

    def answer(self, route):
        url = urlsplit(route.request.url)
        path, query = url.path.lstrip('/'), parse_qs(url.query)
        if path == '':
            return route.fulfill(content_type='text/html', body=self.html(int(query.get('tele', ['0'])[0])))
        if path == 'tele':
            if self.site.down:
                self.site.down = None
                return route.abort()
            if route.request.method == 'POST':
                kind = route.request.headers['content-type'].encode()
                parts = email.message_from_bytes(b'Content-Type: ' + kind + b'\r\n\r\n' + route.request.post_data_buffer).get_payload()
                form = {p.get_param('name', header='content-disposition'): p.get_payload(decode=True).decode() for p in parts}
                status, body = self.site.post(form, self.admin)
                return route.fulfill(status=status, json=body)
            if query['op'] == ['version']:
                number = int(query['id'][0])
                version = self.site.versions[number]
                return route.fulfill(json={'id': number, 'state': version['state'], 'geo': 'aa', 'data': self.site.objects(number), 'request': version['request']})
            return route.fulfill(json=self.site.state(self.admin))
        if path == 'view':
            self.site.views += 1
            return route.fulfill(json={})
        if path == 'run':
            return route.fulfill(json={'map': 'ctf_a', 'start_tick': 0, 'frames': FRAMES, 'splits': []})
        if path == 'geo':
            return route.fulfill(json={'polygons': [[-600, 340, 900, 340, 450, 390, 0], [-600, -300, -590, -300, -600, -290, 0]], 'colliders': [], 'spawns': []})
        if path in ('app.js', 'replay.js', 'replay-controls.js', 'tele-editor.js', 'style.css'):
            kind = 'text/css' if path.endswith('css') else 'text/javascript'
            return route.fulfill(content_type=kind + '; charset=utf-8', body=(ROOT / 'assets' / path).read_text('utf-8'))
        route.fulfill(status=404, body='')

    def open(self):
        self.page.locator('[data-tele-edit]').click()

    def ready(self):
        self.page.wait_for_selector('.tele-panel [data-tele-add=pad]:enabled')
        self.done()

    def done(self):
        """What was sent is answered."""
        self.page.wait_for_function('busy => document.querySelector(".tele-msg").textContent !== busy', arg=WORDS['busy'])

    def button(self, name):
        return self.page.locator('.tele-actions').get_by_role('button', name=name, exact=True)

    def press(self, name):
        self.button(name).click()
        self.done()

    def undo(self):
        self.page.locator(UNDO).click()

    def add(self, kind):
        self.page.locator('[data-tele-add=%s]' % kind).click()

    def names(self):
        """The objects of the list."""
        return self.page.locator('.tele-item strong').all_text_contents()

    def said(self):
        return self.page.locator('.tele-msg').text_content()

    def status(self):
        return self.page.locator('.tele-status').text_content()

    def answer_dialog(self, name):
        self.page.locator('.tele-dialog').get_by_role('button', name=name, exact=True).click()
        self.page.locator('.tele-dialog').wait_for(state='detached')
        self.done()

    def load(self, number):
        """A version of the history, the question before it answered."""
        self.page.evaluate('() => { document.querySelector(".tele-history").open = true; }')
        self.page.locator('.tele-versions li').filter(has_text='#%d ' % number).get_by_role('button', name=WORDS['load'], exact=True).click()
        if self.page.locator('.tele-dialog').count():
            self.page.locator('.tele-dialog').get_by_role('button', name=WORDS['load'], exact=True).click()
        self.page.wait_for_function('text => document.querySelector(".tele-msg").textContent === text', arg=WORDS['loaded'] % number)

    def viewer(self, script):
        return self.page.evaluate('() => { const v = document.querySelector(".replay").zsViewer; return ' + script + '; }')

    def stored(self, key='zs-tele:1:ctf_a'):
        return json.loads(self.page.evaluate('key => localStorage.getItem(key)', key) or 'null')

    def reload(self):
        self.page.reload()
        self.ready()

    def leave_copy(self):
        """The unsaved work K of an earlier visit, as an older version kept it: its proposal was decided since."""
        self.page.evaluate('text => localStorage.setItem("zs-tele:1:ctf_a", text)', json.dumps(
            {'v': 1, 'open': True, 'time': 1766000000000, 'dirty': True, 'draftId': 0, 'basedOn': 1, 'from': 5, 'request': 3, 'sel': {'kind': 't', 'i': 0, 'part': 'in'},
             'geo': 'aa', 'set': {'v': 2, 'tunnels': [tunnel(name='K')], 'pads': []}}))

    def drag(self, start, end, key=None):
        """The mouse from one place of the map to another; end: x, y and so many pixels of the screen beside it."""
        cam = self.viewer('Object.assign({W: v.W, H: v.H, left: v.canvas.getBoundingClientRect().left, top: v.canvas.getBoundingClientRect().top}, v.cam)')
        (x, y), (dx, dy) = end[:2], end[2:] or (0, 0)
        for n, (px, py) in enumerate((start, (x + dx / cam['z'], y + dy / cam['z']))):
            self.page.mouse.move(cam['left'] + cam['W'] / 2 + (px - cam['x']) * cam['z'], cam['top'] + cam['H'] / 2 + (py - cam['y']) * cam['z'], steps=4)
            if not n:
                self.page.mouse.down()
                if key:
                    self.page.keyboard.down(key)
        self.page.mouse.up()
        if key:
            self.page.keyboard.up(key)

    def shape(self):
        """The shape of the first pad."""
        return self.viewer('v.teleEditor.set.pads[0].shape')

    def corners(self):
        return self.viewer('ZsTele.pts(v.teleEditor.set.pads[0].shape)')

    def close(self):
        self.page.locator('.tele-close').click()
        self.page.locator('.tele-panel').wait_for(state='detached')


@unittest.skipUnless(sync_playwright, 'no Playwright')
class TeleEditor(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pw = sync_playwright().start()
        cls.addClassCleanup(cls.pw.stop)
        try:
            cls.browser = cls.pw.chromium.launch()
        except Error:
            raise unittest.SkipTest('no browser of Playwright is installed')
        cls.addClassCleanup(cls.browser.close)

    def editor(self, site=None, context=None, **how):
        page = context.new_page() if context else self.browser.new_page(viewport={'width': 1440, 'height': 900})
        self.addCleanup(page.close)
        editor = Editor(page, site or Website(), **how)
        self.addCleanup(lambda: self.assertEqual(editor.errors, []))
        return editor

    # ---------------- what the work belongs to ----------------
    def test_a_loaded_draft_and_the_work_before_it(self):
        site = Website()
        for x in range(4):
            draft = site.add('draft', tunnel(x * 50, 'D'))
        editor = self.editor(site)
        editor.add('pad')
        editor.load(draft)
        self.assertEqual(editor.names(), ['D'])
        editor.undo()
        self.assertEqual(editor.names(), ['P1'], 'the work before it came back')
        editor.press(SAVE)
        self.assertEqual(site.posts[-1]['id'], '0', 'as a draft of its own, not over the one loaded')
        self.assertEqual([t['id'] for t in site.versions[draft]['tunnels']], ['D'])

    def test_a_draft_keeps_its_number_through_undo(self):
        editor = self.editor()
        editor.add('tunnel')
        editor.press(SAVE)
        number = max(editor.site.versions)
        editor.undo()
        editor.add('tunnel')
        editor.press(SAVE)
        self.assertEqual(editor.site.posts[-1]['id'], str(number))
        self.assertEqual(list(editor.site.versions), [number], 'one draft')

    def test_a_request_beside_the_own_work(self):
        site = Website()
        site.add('proposed', tunnel(name='R'), admin=False, request=7)
        context = self.browser.new_context()
        self.addCleanup(context.close)
        editor = self.editor(site, context)
        editor.add('tunnel')
        editor.page.wait_for_function('() => JSON.parse(localStorage.getItem("zs-tele:1:ctf_a")).dirty')
        request = self.editor(site, context, request=7)
        self.assertEqual(request.names(), ['R'], 'the proposal, not the own work')
        self.assertIn(WORDS['other_work'].split('%s')[1], request.status())
        request.add('pad')
        request.reload()
        self.assertEqual(request.names(), ['R', 'P1'], 'the corrections of the proposal survive a reload')
        self.assertTrue(request.button(REJECT).is_visible())
        self.assertEqual([t['id'] for t in request.stored()['set']['tunnels']], ['A'], 'the own work waits under the key of the map')
        editor.reload()
        self.assertEqual(editor.names(), ['A'])

    def test_a_rejection(self):
        for changed in (True, False):
            with self.subTest(changed=changed):
                site = Website()
                site.add('published', tunnel(name='N'))
                site.add('proposed', tunnel(name='R'), admin=False, request=7, note='mine')
                editor = self.editor(site, request=7)
                self.assertTrue(editor.page.locator('.tele-from').is_visible())
                if changed:
                    editor.add('pad')
                editor.button(REJECT).click()
                editor.answer_dialog(REJECT)
                self.assertEqual(editor.names(), ['R', 'P1'] if changed else ['N'], 'work stays, a bare proposal goes')
                self.assertEqual((editor.button(REJECT).count(), editor.page.locator('.tele-from').count()), (0, 0))
                history = editor.page.locator('.tele-versions').text_content()
                self.assertIn(WORDS['note_is'] % 'mine' + WORDS['reason_is'] % 'too easy', history)
                editor.undo()
                self.assertEqual(editor.button(REJECT).count(), 0, 'a step back to the decided proposal: nothing to reject')

    def test_the_browsers_copy_of_an_older_version(self):
        site = Website()
        site.add('published', tunnel(name='N'))
        editor = self.editor(site, start=False)
        editor.leave_copy()
        editor.reload()
        self.assertEqual(editor.names(), ['K'])
        self.assertEqual(editor.button(REJECT).count(), 0, 'its proposal waits no longer')

    # ---------------- drafts that wait ----------------
    def test_a_draft_that_waits(self):
        site = Website()
        draft = site.add('draft', tunnel(name='D'), admin=False)
        site.add('published', tunnel(name='N'))
        editor = self.editor(site, admin=False)
        waits = editor.page.locator('.tele-draft')
        self.assertEqual(waits.count(), 0, 'older than the published version')
        site.post({'op': 'save', 'id': str(draft), 'data': json.dumps({'tunnels': [tunnel(name='E')]})}, False)
        editor.reload()
        self.assertIn(WORDS['draft_waits'] % (draft, 'then', 1, 0), waits.text_content())
        self.assertEqual(editor.names(), ['N'], 'never loaded by itself')
        waits.get_by_role('button').click()
        editor.page.wait_for_function('() => document.querySelector(".tele-item strong").textContent === "E"')
        self.assertEqual(waits.count(), 0, 'on the screen now')
        editor.button(WORDS['propose']).click()
        editor.page.locator('.tele-dialog textarea').fill('words')
        editor.answer_dialog(WORDS['send'])
        editor.reload()
        self.assertEqual(waits.count(), 0, 'it was sent since')

    # ---------------- what did not go ----------------
    def test_a_request_that_was_refused(self):
        site = Website()
        site.add('published', tunnel(name='N'))
        editor = self.editor(site, admin=False)
        editor.add('pad')
        send = editor.button(WORDS['propose'])
        send.click()
        note = editor.page.locator('.tele-dialog textarea')
        editor.page.locator('.tele-dialog').get_by_role('button', name=WORDS['send'], exact=True).click()
        self.assertTrue(note.is_visible(), 'a fix needs its words')
        note.fill('the wall is in the way')
        site.refuse = 'Daily limit'
        editor.answer_dialog(WORDS['send'])
        self.assertEqual(editor.said(), 'Daily limit')
        send.click()
        self.assertEqual(note.input_value(), 'the wall is in the way')
        editor.answer_dialog(WORDS['cancel'])
        editor.reload()
        send.click()
        self.assertEqual(note.input_value(), 'the wall is in the way', 'after a reload too')
        editor.answer_dialog(WORDS['send'])
        self.assertEqual(site.posts[-1]['note'], 'the wall is in the way')
        send.click()
        self.assertEqual(note.input_value(), '', 'sent: the next one starts empty')
        editor.answer_dialog(WORDS['cancel'])   # possible without the words a fix needs

    def test_an_answer_that_did_not_come(self):
        site = Website()
        site.add('published', tunnel(name='N'))
        site.down = True
        editor = self.editor(site, start=False)
        editor.open()
        failed = editor.page.locator('.tele-failed')
        failed.wait_for()
        self.assertIn(WORDS['load_failed'], failed.text_content())
        self.assertTrue(editor.page.locator('[data-tele-add=tunnel]').is_disabled(), 'nothing is drawn over objects that are not there')
        self.assertTrue(editor.button(SAVE).is_disabled())
        failed.get_by_role('button', name=WORDS['retry']).click()
        editor.ready()
        self.assertEqual((editor.names(), failed.count()), (['N'], 0))
        editor.close()
        editor.leave_copy()
        site.down = True
        editor.open()
        failed.wait_for()
        editor.close()
        editor.open()
        editor.ready()
        self.assertEqual(editor.names(), ['K'], 'closed before it read the work left in the browser: that stays')

    def test_an_editor_that_does_not_open(self):
        editor = self.editor(start=False)
        editor.page.route('**/tele-editor.js', lambda route: route.fulfill(status=404, body=''))
        editor.open()
        note = editor.page.locator('.click-note')
        note.wait_for()
        self.assertEqual(note.text_content(), WORDS['open_failed'])
        self.assertTrue(editor.page.locator('[data-tele-edit]').is_enabled())

    def test_a_publication_over_another_one(self):
        for off in (False, True):
            with self.subTest(off=off):
                site = Website()
                site.add('published', tunnel(name='N'))
                first, second = self.editor(site), self.editor(site)
                second.add('pad')
                if off:
                    first.button(WORDS['switch_off']).click()
                    first.answer_dialog(WORDS['switch_off'])
                else:
                    first.add('tunnel')
                    first.button(PUBLISH).click()
                    first.answer_dialog(WORDS['pub_go'])
                now = site.published()
                second.button(PUBLISH).click()
                second.answer_dialog(WORDS['pub_go'])
                self.assertEqual(second.said(), WORDS['tl_conflict_off'] if off else WORDS['tl_conflict'] % now)
                self.assertEqual(second.names(), ['N', 'P1'], 'the work stays')
                second.button(PUBLISH).click()
                differences = second.page.locator('.tele-dialog ul').text_content()
                self.assertEqual(differences, WORDS['pub_added'] % 'N, P1' if off else WORDS['pub_added'] % 'P1' + WORDS['pub_removed'] % 'A')
                second.answer_dialog(WORDS['pub_go'])
                self.assertEqual((site.posts[-1]['based_on'], second.said()), (str(now), 'published'))

    # ---------------- the map under it, the tools ----------------
    def test_the_replay_stays_quiet(self):
        editor = self.editor(runs=True, start=False)
        editor.page.wait_for_function('() => { const v = document.querySelector(".replay").zsViewer; return v && v.bar && v.tracks.length; }')
        place = editor.page.locator('.rp-ov').bounding_box()
        middle = (place['x'] + place['width'] / 2, place['y'] + place['height'] / 3)
        editor.page.mouse.click(*middle)
        self.assertEqual(editor.viewer('v.playing'), True)
        editor.open()
        editor.ready()
        self.assertEqual(editor.viewer('v.playing'), False, 'the editor stops it')
        self.assertEqual(editor.page.locator('.rp-play-button').get_attribute('aria-label'), 'Play', 'as its button does: the icon and the music stop too')
        views = editor.site.views
        for click in (editor.page.mouse.click, editor.page.mouse.dblclick):
            click(*middle)
            self.assertEqual(editor.viewer('[v.playing, v.follow]'), [False, False])
        self.assertEqual(editor.site.views, views, 'nor does it count as a view')
        editor.close()
        editor.page.mouse.click(*middle)
        self.assertEqual(editor.viewer('v.playing'), True, 'closed: a click plays again')

    def test_new_objects_find_a_place(self):
        editor = self.editor()
        for kind in ('pad', 'pad', 'pad', 'tunnel', 'boost'):
            editor.add(kind)
        duplicate = editor.page.get_by_role('button', name=WORDS['duplicate'], exact=True)
        duplicate.click()
        editor.page.locator('.tele-item').first.click()
        duplicate.click()
        self.assertEqual(editor.names(), ['A', 'B', 'P1', 'P2', 'P3', 'P4', 'P5'])
        self.assertEqual(editor.page.locator('.tele-checks').text_content(), '', 'no two of them touch')
        self.assertTrue(editor.button(SAVE).is_enabled())

    def test_an_exit_in_another_object(self):
        """An object somebody lands in does not work at once, the one of the key as little as the others: a warning, no error."""
        for trigger in ('auto', 'key'):
            with self.subTest(trigger=trigger):
                site = Website()
                site.add('draft', tunnel(100, 'A'), dict(tunnel(300, 'B'), trigger=trigger))
                editor = self.editor(site)
                editor.load(1)
                self.assertIn(WORDS['w_loop'] % ('A', 'B'), editor.page.locator('.tele-checks').text_content())
                self.assertTrue(editor.button(SAVE).is_enabled())

    def test_the_keys_go_on_working(self):
        """A key held down is one step of undo and the focus stays in the list, also when its button went; an exit inside another
        object is dragged while its tunnel is chosen; a step back that takes the other end of a tunnel away leaves no error."""
        site = Website()
        site.add('draft', tunnel(100, 'A'), tunnel(300, 'B'))
        editor = self.editor(site)
        editor.load(1)
        where = 'v.teleEditor.set.tunnels.map(t => [t.in.x, t.out.x])'
        focused = '() => document.activeElement.closest(".tele-item, .tele-panel").className.split(" ")[0]'
        editor.page.locator('.tele-item').first.click()
        editor.viewer('v.canvas.focus()')
        for _ in range(6):
            editor.page.keyboard.press('ArrowRight')
        self.assertEqual(editor.viewer(where), [[106, 300], [300, 500]])
        editor.page.locator('.tele-item').first.focus()
        editor.page.keyboard.press('Control+z')
        self.assertEqual(editor.viewer(where), [[100, 300], [300, 500]], 'one step for all six')
        self.assertEqual(editor.page.evaluate(focused), 'tele-item')
        editor.drag((300, 0), (340, 60))
        (a, out), b = editor.viewer(where)
        self.assertEqual((a, b), (100, [300, 500]))
        self.assertAlmostEqual(out, 340, delta=2)
        editor.undo()
        before = len(editor.names())
        editor.add('pad')
        editor.page.locator('.tele-item').last.focus()
        editor.page.keyboard.press('Control+z')
        self.assertEqual(len(editor.names()), before)
        self.assertIn(editor.page.evaluate(focused), ('tele-item', 'card'), 'not lost with the button')

    def test_a_corner_near_an_edge_of_the_map(self):
        """The magnet puts a dragged corner on the corner or the edge it came near; Alt and the button leave it under the pointer."""
        editor = self.editor()
        editor.page.locator('[data-shape=poly]').click()
        editor.add('pad')
        zoom = editor.viewer('v.cam.z')

        def drag(*end, key=None):
            editor.drag(editor.corners()[0], end, key)
            return editor.corners()[0]

        self.assertEqual(drag(900, 340, -6, 4), [900, 340], 'the corner of the map')
        x, y = drag(100, 340, 0, -5)
        self.assertEqual(y, 340, 'its edge')
        self.assertAlmostEqual(x, 100, delta=2 / zoom)
        beside = 340 - 5 / zoom
        self.assertAlmostEqual(drag(100, 340, 0, -5, key='Alt')[1], beside, delta=1.5 / zoom)
        editor.page.locator('[data-tele-magnet]').click()
        x, y = drag(120, 340, 0, -5)
        self.assertAlmostEqual(y, beside, delta=1.5 / zoom)
        self.assertEqual([x, y], [round(x), round(y)], 'the grid of 1 px')
        editor.page.keyboard.press('Control+ArrowRight')
        editor.page.keyboard.press('Shift+ArrowUp')
        self.assertEqual(editor.corners()[0], [round(x + 0.1, 1), y - 10])
        editor.reload()
        self.assertEqual(editor.page.locator('[data-tele-magnet]').get_attribute('aria-pressed'), 'false', 'as it was left')

    def test_a_turned_rectangle(self):
        """The round handle turns a rectangle about its middle; its sides move in its own directions while the other corner stays."""
        editor = self.editor()
        editor.page.locator('[data-shape=rect]').click()
        editor.add('boost')
        flat, zoom = editor.shape(), editor.viewer('v.cam.z')
        x, y = flat['x'] + flat['w'] / 2, flat['y'] + flat['h'] / 2
        far = flat['h'] / 2 + 26 / zoom

        def turn(start, end, key=None):
            """The handle from one angle to another, counter-clockwise from above."""
            at = lambda a, r: (x - r * math.sin(math.radians(a)), y - r * math.cos(math.radians(a)))
            editor.drag(at(start, far), at(end, 2 * far), key)
            return editor.shape().get('a')

        self.assertEqual(turn(0, 30), 30)
        self.assertEqual(turn(30, 47, 'Shift'), 45)
        self.assertEqual({k: v for k, v in editor.shape().items() if k != 'a'}, flat, 'nothing else changes')
        angle = editor.page.locator('.tele-fields').get_by_label(WORDS['turn'], exact=True)
        self.assertEqual(angle.input_value(), '45')
        angle.fill('-30')
        angle.press('Tab')
        self.assertEqual(editor.shape()['a'], 330)
        before = editor.corners()
        editor.drag((x, y), (900 - before[1][0] + x, 340 - before[1][1] + y, -5, 4))
        self.assertLess(math.dist(editor.corners()[1], (900, 340)), 0.2, 'the corner of a shape that is moved holds to the map')
        editor.undo()
        self.assertEqual(editor.corners(), before)
        editor.drag(before[2], (before[2][0] + 60, before[2][1] + 30))
        now, shape = editor.corners(), editor.shape()
        for place, wanted in ((now[0], before[0]), (now[2], [before[2][0] + 60, before[2][1] + 30])):
            self.assertLess(math.dist(place, wanted), 1.5, (place, wanted))
        self.assertEqual([shape['w'], shape['h']], [round(shape['w']), round(shape['h'])])
        editor.undo()
        self.assertEqual(editor.corners(), before)
        editor.page.locator('.tele-fields .tele-shape select').select_option('poly')
        self.assertEqual(editor.shape(), {'type': 'poly', 'pts': before}, 'a polygon begins with its corners')
        middle = [sum(p[k] for p in before) / 4 for k in (0, 1)]
        top = min(p[1] for p in before)
        editor.drag((middle[0], top - 26 / zoom), (middle[0] - 200, middle[1]))
        for old, new in zip(before, editor.corners()):
            self.assertLess(math.dist(new, (middle[0] + old[1] - middle[1], middle[1] - old[0] + middle[0])), 0.2, 'a quarter of a turn')
        self.assertEqual(editor.viewer("ZsTele.pts({type: 'rect', x: 100, y: 100, w: 40, h: 20, a: 30})"),
                         [[97.7, 111.3], [132.3, 91.3], [142.3, 108.7], [107.7, 128.7]], 'as the website tells the game (tele_sets.php)')

    def test_the_slider_of_an_angle(self):
        editor = self.editor()
        editor.add('pad')
        dial = editor.page.locator('.tele-fields input[type=range]')
        place = dial.bounding_box()
        editor.page.mouse.move(place['x'] + place['width'] / 4, place['y'] + place['height'] / 2)
        editor.page.mouse.down()
        for part in (0.4, 0.5, 0.6, 0.75):
            editor.page.mouse.move(place['x'] + place['width'] * part, place['y'] + place['height'] / 2)
        number = editor.page.locator('.tele-fields .tele-angle input[type=number]')
        self.assertGreater(int(number.input_value()), 200, 'the number follows the drag')
        editor.page.mouse.up()
        self.assertGreater(int(number.input_value()), 200)
        editor.undo()
        self.assertEqual(editor.names(), ['P1'], 'one step back is the whole drag')
        self.assertEqual(number.input_value(), '90')

    def test_what_a_button_waits_for(self):
        editor = self.editor()
        why = editor.page.locator('#tele-why')
        self.assertEqual(why.text_content(), WORDS['why_empty'])
        self.assertIn(WORDS['none'], editor.page.locator('.tele-list').text_content())
        editor.add('tunnel')
        self.assertEqual(why.count(), 0)
        entry = editor.page.locator('.tele-fields fieldset').first.get_by_label(WORDS['x'], exact=True)
        entry.fill('100000')
        entry.press('Tab')
        self.assertEqual(why.text_content(), WORDS['why_errors'])
        self.assertEqual(editor.button(SAVE).get_attribute('aria-describedby'), 'tele-why')

    def test_the_buttons_stay_in_sight(self):
        editor = self.editor()
        editor.add('tunnel')
        panel = editor.page.locator('.tele-panel').bounding_box()
        self.assertLessEqual(editor.page.locator('.tele-top').bounding_box()['y'], panel['y'] + 2, 'the head of the panel lies over no line of it')
        for name in (SAVE, PUBLISH):
            place = editor.button(name).bounding_box()
            self.assertLessEqual(place['y'] + place['height'], min(900, panel['y'] + panel['height']), name + ' on a screen of 1440 by 900')


if __name__ == '__main__':
    unittest.main()
