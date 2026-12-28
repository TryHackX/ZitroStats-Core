#!/usr/bin/env python3
"""Posts new Climb records to a webhook (Discord or any service that takes {"content": "..."}).

A record is an approved run with the record flag (zs_climb_runs.flag_bits & 1). The records are read with the command
line client of the database (mariadb, else mysql) as the user that runs this script (root through the socket on a Debian
server), so no password is stored here. The ids already announced are kept in a state file, written before every message
(when it cannot be written, nothing is sent) and again after every message the webhook took (a run stopped in the middle
of several records does not announce the sent ones again); the first run only remembers the records that exist (no flood
of old ones), and so does the run after the file was damaged. A run approved later than newer runs is still announced
once. Without a URL the script does nothing, so its timer can stay installed but switched off until a URL is set.

Config (JSON, --config, default /etc/soldat-dual/wr-webhook.json):
  {"url": "https://discord.com/api/webhooks/...", "database": "soldat_stats", "servers": [1],
   "site": "https://soldat.example.org", "names": {"1": "Climb"}}
With "idempotency": true every message also carries the header Idempotency-Key: zitrostats-wr-<run>@<server>, for a
service that drops a repeated key (Discord does not use it).

  python3 climb_wr_webhook.py [--config FILE] [--state FILE] [--dry-run]
"""
import argparse
import email.utils
import json
import os
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

RECENT_DAYS = 14          # records approved in this window are compared with the announced ones
KEEP_SECONDS = 60 * 86400  # how long an announced id is remembered


def unescape(value):
    # mysql --batch writes \t, \n, \\ and \0 escaped
    out, i = [], 0
    while i < len(value):
        c = value[i]
        if c == '\\' and i + 1 < len(value):
            n = value[i + 1]
            out.append({'t': '\t', 'n': '\n', '\\': '\\', '0': '\0'}.get(n, n))
            i += 2
        else:
            out.append(c)
            i += 1
    return ''.join(out)


def records(database, servers):
    ids = ','.join(str(int(s)) for s in servers) or '0'
    sql = ("SELECT run_id, server_id, map_name, climb_mode, player_name, ms, ticks, prev_ticks "
           "FROM zs_climb_runs WHERE server_id IN (%s) AND status = 'approved' AND (flag_bits & 1) <> 0 "
           "AND COALESCE(decided_at, run_date) >= NOW() - INTERVAL %d DAY ORDER BY COALESCE(decided_at, run_date), run_id"
           % (ids, RECENT_DAYS))
    client = 'mariadb' if shutil.which('mariadb') else 'mysql'
    done = subprocess.run([client, '--batch', '--skip-column-names', '-e', sql, database],
                          capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=60)
    if done.returncode != 0:
        # the clients print warnings before the error
        said = [line.strip() for line in done.stderr.splitlines() if line.strip()]
        raise SystemExit('the records cannot be read: %s' % (said[-1] if said else '%s exit %d' % (client, done.returncode)))
    rows = []
    for line in done.stdout.splitlines():
        f = [unescape(v) for v in line.split('\t')]
        if len(f) != 8:
            continue
        rows.append({'run': int(f[0]), 'server': int(f[1]), 'map': f[2], 'mode': f[3], 'player': f[4],
                     'ms': int(f[5] or 0), 'ticks': int(f[6] or 0), 'prev': int(f[7] or 0) if f[7] != 'NULL' else 0})
    return rows


def clock(ms):
    ms = max(0, int(ms))
    return '%d:%02d.%03d' % (ms // 60000, ms // 1000 % 60, ms % 1000)


def message(r, cfg):
    name = (cfg.get('names') or {}).get(str(r['server']), '')
    text = 'New record on %s (%s%s): %s by %s' % (r['map'], r['mode'].upper(), ', ' + name if name else '',
                                                   clock(r['ms']), r['player'])
    if r['prev'] > r['ticks'] > 0:
        text += ', %s faster than the record before' % clock((r['prev'] - r['ticks']) * 1000 // 60)
    site = str(cfg.get('site', '')).rstrip('/')
    if site.startswith('https://') or site.startswith('http://'):
        text += '\n%s/index.php?s=%d&p=run&run=%d' % (site, r['server'], r['run'])
    # Discord treats @ and links in names specially: a player name never pings anyone
    return {'content': text, 'allowed_mentions': {'parse': []}}


def retry_after(value):
    """The wait a 429 asks for, 0..10 s: Retry-After as seconds or as an HTTP date; anything else waits 2 s."""
    value = (value or '').strip()
    try:
        wait = float(value)
    except ValueError:
        try:
            when = email.utils.parsedate_to_datetime(value)
            wait = when.timestamp() - time.time()
        except (TypeError, ValueError, IndexError, OverflowError):
            wait = 2.0
    if wait != wait:  # NaN
        wait = 2.0
    return max(0.0, min(10.0, wait))


def post(url, payload, key=None):
    headers = {'Content-Type': 'application/json', 'User-Agent': 'ZitroStats-WR-Webhook/7.0'}
    if key:
        headers['Idempotency-Key'] = key
    req = urllib.request.Request(url, data=json.dumps(payload).encode('utf-8'), method='POST', headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            return 200 <= resp.status < 300
    except urllib.error.HTTPError as e:
        if e.code == 429:
            time.sleep(retry_after(e.headers.get('Retry-After')))
        print('webhook answered %d' % e.code, file=sys.stderr)
        return False
    except OSError as e:
        print('webhook unreachable: %s' % e, file=sys.stderr)
        return False


def load(state_file, dry_run):
    """The state, None before the first run. A damaged file is kept aside as <name>.broken-<time> and counts as none."""
    if not state_file.is_file():
        return None
    try:
        state = json.loads(state_file.read_text(encoding='utf-8'))
        if not isinstance(state, dict) or not isinstance(state.get('announced', {}), dict):
            raise ValueError('not a list of announced records')
        return state
    except ValueError as e:
        kept = state_file.with_name('%s.broken-%d' % (state_file.name, int(time.time())))
        if not dry_run:
            state_file.replace(kept)
        print('%s is damaged (%s), kept as %s: the records of now count as announced' % (state_file, e, kept.name), file=sys.stderr)
        return None


def save(state_file, state, now):
    """Puts the state in place at once (a new file renamed over the old one); ids older than KEEP_SECONDS are left out."""
    kept = dict(state, announced={k: t for k, t in state.get('announced', {}).items() if now - t < KEEP_SECONDS})
    state_file.parent.mkdir(parents=True, exist_ok=True)
    tmp = state_file.with_suffix('.tmp')
    with open(tmp, 'w', encoding='utf-8') as f:
        f.write(json.dumps(kept))
        # on the disk before the rename: else a power cut can leave the name with an empty file
        f.flush()
        os.fsync(f.fileno())
    tmp.replace(state_file)


def main():
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument('--config', default='/etc/soldat-dual/wr-webhook.json')
    ap.add_argument('--state', default='/var/lib/zitrostats-webhook/announced.json')
    ap.add_argument('--dry-run', action='store_true', help='print the messages, send and remember nothing')
    a = ap.parse_args()
    cfg = json.loads(Path(a.config).read_text(encoding='utf-8')) if Path(a.config).is_file() else {}
    url = str(cfg.get('url', ''))
    if not url.startswith('https://') and not a.dry_run:
        print('no webhook URL in %s: nothing to do' % a.config)
        return 0
    state_file = Path(a.state)
    state = load(state_file, a.dry_run)
    now = int(time.time())
    rows = records(cfg.get('database', 'soldat_stats'), cfg.get('servers', [1]))
    if state is None:
        # the first run: what exists now is not news
        state = {'announced': {str(r['run']) + '@' + str(r['server']): now for r in rows}}
        if a.dry_run:
            print('first run: %d records would be remembered and none sent (dry run, nothing saved)' % len(rows))
            if rows:
                print('a message looks like this:\n' + message(rows[-1], cfg)['content'])
        else:
            print('first run: %d records remembered, none sent' % len(rows))
    else:
        seen = state.setdefault('announced', {})
        for r in rows:
            key = str(r['run']) + '@' + str(r['server'])
            if key in seen:
                continue
            payload = message(r, cfg)
            if a.dry_run:
                print(payload['content'])
                continue
            try:
                save(state_file, state, now)
            except OSError as e:
                # it could not be remembered either: the same message would go out at every run
                print('nothing sent, the state cannot be written: %s' % e, file=sys.stderr)
                return 1
            if not post(url, payload, 'zitrostats-wr-' + key if cfg.get('idempotency') else None):
                break  # tried again at the next run
            seen[key] = now
            # kept at once: a run stopped later in this batch (a timeout, a restart) does not send this record again
            save(state_file, state, now)
            print('sent:', payload['content'].splitlines()[0])
            time.sleep(1)
    if a.dry_run:
        return 0
    save(state_file, state, now)
    return 0


if __name__ == '__main__':
    sys.exit(main())
