"""Browser regression for a local site pointing at a disposable zs_qa_* database.

Usage: python live_chat.py BASE_URL DATABASE
Set ZS_TEST_PORT, ZS_TEST_USER and ZS_TEST_PASSWORD to the fixture writer.
"""
import json
import re
import subprocess
import sys
import time
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright

HELPER = r'''$p = new PDO("mysql:host=127.0.0.1;port=" . ((int) getenv('ZS_TEST_PORT') ?: 3307)
    . ";dbname=" . $argv[1] . ";charset=utf8mb4", getenv('ZS_TEST_USER') ?: 'root', getenv('ZS_TEST_PASSWORD') ?: '');
if ($argv[2] === 'save') {
    echo json_encode($p->query('SELECT * FROM zs_server_live WHERE server_id=1')->fetch(PDO::FETCH_ASSOC) ?: null);
} elseif ($argv[2] === 'put') {
    $p->prepare('REPLACE INTO zs_server_live (server_id,sampled_at,ttl_seconds,data) VALUES (1,UTC_TIMESTAMP(),120,?)')
        ->execute([stream_get_contents(STDIN)]);
} else {
    $row = json_decode(stream_get_contents(STDIN), true);
    if ($row) $p->prepare('REPLACE INTO zs_server_live (server_id,sampled_at,ttl_seconds,data) VALUES (1,?,?,?)')
        ->execute([$row['sampled_at'], $row['ttl_seconds'], $row['data']]);
    else $p->exec('DELETE FROM zs_server_live WHERE server_id=1');
}'''

# where the map, the handle between it and the chat (7.5.1) and the chat are, and what of them is shown
GEOMETRY = '''() => {
    const layout = document.querySelector('.motion-layout');
    const box = el => {
        const r = el.getBoundingClientRect();
        return {left: r.left, right: r.right, top: r.top, bottom: r.bottom, shown: getComputedStyle(el).display !== 'none' && r.width > 0};
    };
    return {map: box(layout.querySelector(':scope > .replay') || layout.firstElementChild),
            grip: box(layout.querySelector(':scope > .live-chat-resizer')), chat: box(layout.querySelector(':scope > [data-live-chat]')),
            lines: box(layout.querySelector('[data-live-chat] .live-chat-lines')).shown, folded: layout.classList.contains('chat-folded')};
}'''


def beside(g):
    """The map, the handle and the chat from the left to the right, on the same rows."""
    return (g['grip']['shown'] and g['lines'] and not g['folded'] and g['map']['right'] <= g['grip']['left'] + 1
            and g['grip']['right'] <= g['chat']['left'] + 1 and g['chat']['top'] < g['map']['bottom'] and g['map']['top'] < g['chat']['bottom'])


def main(base, database):
    if urlparse(base).hostname not in ('127.0.0.1', 'localhost', '::1') or not re.fullmatch(r'zs_qa_[a-z0-9_]+', database):
        raise SystemExit('A loopback URL and a disposable zs_qa_* database are required.')

    def sql(op, data=''):
        return subprocess.run(['php', '-r', HELPER, '--', database, op], input=data, capture_output=True,
                              text=True, check=True).stdout
    saved = sql('save')
    failures = []
    sample = {'map': 'ctf_Ash', 'motion': 1, 'objects': [], 'players': [{'id': 1, 'name': 'Alice', 'status': 'pure'}],
              'chat': [{'n': 1, 't': int(time.time()) - 60, 'name': 'Alice', 'text': 'gg <b>wp</b>'},
                       {'n': 2, 't': int(time.time()) - 50, 'name': 'Bob', 'text': 'nice run', 'spec': 1}]}
    try:
        sql('put', json.dumps(sample))
        with sync_playwright() as pw:
            browser = pw.chromium.launch()
            page = browser.new_page(viewport={'width': 1440, 'height': 900})
            errors = []
            page.on('pageerror', lambda e: errors.append(str(e)))
            page.goto(base.rstrip('/') + '/index.php', wait_until='load')
            card = page.locator('.server-live .live-chat-lines li')
            if card.count() != 2:
                failures.append(f'server card: {card.count()} chat lines instead of 2')
            elif '<b>' not in card.first.inner_text() or page.locator('.server-live .live-chat-lines b').count():
                failures.append('server card: the HTML of a chat line was not kept as text')
            page.goto(base.rstrip('/') + '/index.php?p=live', wait_until='load')
            page.wait_for_selector('[data-live-chat]:not([hidden]) li', timeout=8000)
            lines = page.locator('[data-live-chat] li')
            texts = [lines.nth(i).inner_text() for i in range(lines.count())]
            if len(texts) != 2 or 'gg <b>wp</b>' not in texts[0] or 'nice run' not in texts[1]:
                failures.append(f'live panel lines: {texts}')
            if page.locator('[data-live-chat] b').count():
                failures.append('live panel: a chat line was inserted as HTML')
            # the chat beside the map with the handle between them (its own grid track since 7.5.1: three columns)
            wide = page.evaluate(GEOMETRY)
            if not beside(wide):
                failures.append(f'live panel: the map, the handle and the chat are not side by side at 1440 px: {wide}')
            # folded to a strip beside the map and opened again
            fold = page.locator('[data-live-chat] .live-chat-fold')
            fold.click()
            folded = page.evaluate(GEOMETRY)
            if (fold.get_attribute('aria-expanded') != 'false' or not folded['folded'] or folded['lines'] or folded['grip']['shown']
                    or folded['chat']['left'] < folded['map']['right']):
                failures.append(f'live panel: the folded chat: {folded}')
            fold.click()
            if fold.get_attribute('aria-expanded') != 'true' or not beside(page.evaluate(GEOMETRY)):
                failures.append(f'live panel: the chat opened again: {page.evaluate(GEOMETRY)}')
            api = base.rstrip('/') + '/index.php?p=api&f=motion&s=1'
            fresh = page.request.get(api).json()
            assert fresh.get('revision')
            same = page.request.get(api, params={'since': fresh['revision']}).json()
            assert same.get('unchanged') and 'players' not in same
            page.set_viewport_size({'width': 375, 'height': 820})
            assert page.evaluate('document.documentElement.scrollWidth <= document.documentElement.clientWidth')
            assert page.locator('[data-live-chat]').is_visible()
            narrow = page.evaluate(GEOMETRY)
            if narrow['grip']['shown'] or not narrow['lines'] or narrow['chat']['top'] < narrow['map']['bottom'] - 1:
                failures.append(f'live panel: the chat is not under the map at 375 px: {narrow}')
            # a new line arrives once, the old ones are not repeated
            sample['chat'].append({'n': 3, 't': int(time.time()), 'name': 'Carl', 'text': 'third'})
            sql('put', json.dumps(sample))
            page.locator('[data-live-chat] li').nth(2).filter(has_text='third').wait_for(timeout=8000)
            sample['chat'] = [{'n': 1, 't': int(time.time()), 'name': 'Alice', 'text': 'after restart'}]
            sql('put', json.dumps(sample))
            lines.filter(has_text='after restart').wait_for(timeout=8000)
            assert lines.count() == 1
            # without chat in the sample the panel goes away
            del sample['chat']
            sql('put', json.dumps(sample))
            page.wait_for_selector('[data-live-chat][hidden]', state='attached', timeout=8000)
            sample['motion'] = 0
            sql('put', json.dumps(sample))
            page.locator('.motion-view.live-waiting').wait_for(timeout=8000)
            assert not page.locator('.motion-layout').is_visible()
            sample['motion'] = 1
            sql('put', json.dumps(sample))
            page.locator('.motion-layout').wait_for(timeout=8000)
            assert page.locator('[data-map-name]').inner_text() == sample['map']
            if errors:
                failures.append(f'page errors: {errors}')
            browser.close()
    finally:
        sql('restore', saved)
    for f in failures:
        print('[FAIL]', f)
    print('live chat:', 'ok' if not failures else f'{len(failures)} failures')
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main(*sys.argv[1:]))
