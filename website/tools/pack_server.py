#!/usr/bin/env python3
"""ZitroStats archive server: sends the archives of the page Map archive (one stored ZIP of every map file of a
server, with or without its textures and sceneries) and of the whole map rotation in place of PHP, so that no
PHP worker is held for the hours a download of gigabytes can take.

The website prepares each archive (lib/allmaps.php pack_build(): data_dir/<kind>-pack-<sid>.json and
<kind>-pack-<sid>-<variant>.json, the files with their CRC-32) and signs, for a visitor who may download it,
a link to /transfer/pack that is valid for a day from his network. Apache forwards that path here (the site's
.htaccess, mod_proxy_http). This server checks the signature and the admin's settings (data_dir/allmaps.json:
the archives offered, the downloads at once, the daily limit; the rotation has the limits of its own page,
map-downloads-<sid>.json), then sends the archive with its length known, or the Range a broken download asks
for. The data of the files goes out by sendfile: it never passes through Python. The daily counts are kept in
data_dir as the website keeps them.

    python3 pack_server.py --data /var/lib/zitrostats --listen 127.0.0.1:8093

Only the standard library (Python 3.9+). Run it as the user of the website's PHP: it reads data_dir and the
map folders and writes the daily count. tools/zitrostats-pack.service is an example unit.
"""
import argparse
import bisect
import hashlib
import hmac
import ipaddress
import json
import os
import re
import shutil
import socket
import struct
import sys
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qsl, urlsplit

try:
    import fcntl
except ImportError:  # Windows (tests)
    fcntl = None
    import msvcrt

# the archives the admin may offer (allmaps.json "pack") and the file names of all
PACKS = {'maps': ('maps',), 'full': ('full',), 'both': ('maps', 'full')}
ROTATION = 'rotation'
NAMES = {'maps': 'soldat-maps-%d.zip', 'full': 'soldat-maps-full-%d.zip', ROTATION: 'soldat-rotation-%d.zip'}
WHO = ('all', 'members', 'admins')
# one request sends for at most this long (the browser goes on with a range), as PHP's ALLMAPS_PACK_SECONDS
SECONDS = 10800
# a client that takes less than MIN_RATE bytes a second over WINDOW seconds, or nothing for WINDOW seconds,
# is let go: its slot is free again (as PHP's ALLMAPS_PACK_MIN_RATE)
MIN_RATE = 32768
WINDOW = 60
CHUNK = 262144
# requests handled at once (the slots of the archives are far fewer); more are refused at once
MAX_REQUESTS = 64
# the places of the page Map rotation (lib/rotation.php download_slot)
PLACES = 4
TEXT = {
    'bad': 'Bad request. / Nieprawidłowe żądanie.',
    'gone': 'Not found. / Nie znaleziono.',
    'link': 'This link has expired or belongs to another network: open the download on the website again. / '
            'Ten link wygasł albo należy do innej sieci: otwórz pobieranie na stronie jeszcze raz.',
    'wait': 'The archive is being prepared. Come back in a while. / Archiwum jest w przygotowaniu. Wróć za chwilę.',
    'day': 'The daily download limit resets at 00:00 UTC. / Dzienny limit pobrań odnawia się o 00:00 UTC.',
    'network': 'Another download from your network is still running. / Inne pobieranie z Twojej sieci jeszcze trwa.',
    'busy': 'All download slots are busy. Try again shortly. / Wszystkie miejsca pobierania są zajęte. Spróbuj ponownie za chwilę.',
    'full': 'The server is busy. Try again shortly. / Serwer jest zajęty. Spróbuj ponownie za chwilę.',
}


def log(line):
    sys.stderr.write(time.strftime('%Y-%m-%d %H:%M:%S ') + line + '\n')
    sys.stderr.flush()


def today():
    return time.strftime('%Y-%m-%d', time.gmtime())


def read_json(path, limit):
    try:
        with open(path, 'rb') as f:
            data = f.read(limit + 1)
    except OSError:
        return None
    if len(data) > limit:
        return None
    try:
        return json.loads(data)
    except ValueError:
        return None


def write_atomic(path, text):
    fd, tmp = tempfile.mkstemp(prefix='zs-', dir=str(path.parent))
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as f:
            f.write(text)
        os.replace(tmp, path)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)


def lock(f, wait=True):
    """Locks a file as PHP's flock() does; without $wait an OSError when another holds it."""
    if fcntl:
        fcntl.flock(f.fileno(), fcntl.LOCK_EX | (0 if wait else fcntl.LOCK_NB))
    else:
        f.seek(0)
        msvcrt.locking(f.fileno(), msvcrt.LK_LOCK if wait else msvcrt.LK_NBLCK, 1)


def unlock(f):
    if fcntl:
        fcntl.flock(f.fileno(), fcntl.LOCK_UN)
    else:
        f.seek(0)
        msvcrt.locking(f.fileno(), msvcrt.LK_UNLCK, 1)


def release(f):
    try:
        unlock(f)
    finally:
        f.close()


def is_int(v):
    return isinstance(v, int) and not isinstance(v, bool)


def inside_folder(path):
    """7.7.0 (audit WWW-04): a file of the archive is read only from its own folder; a link that leads out of it
    is no file of the collection (as lib/zipstream.php zip_file_inside and lib/assets.php asset_find)."""
    try:
        real = os.path.realpath(path)
        return os.path.isfile(real) and os.path.dirname(real) == os.path.realpath(os.path.dirname(path))
    except (OSError, ValueError):
        return False


def settings(data, sid, variant):
    """The admin's settings of an archive of $sid: who may have it, the downloads at once and a day. None when it
    is not offered. The rotation is everybody's (map-downloads-<sid>.json, as lib/rotation.php
    rotation_download_policy() reads it); the others are the tab's (allmaps.json, as lib/allmaps.php)."""
    if variant == ROTATION:
        s = read_json(data / ('map-downloads-%d.json' % sid), 1 << 16)
        s = s if isinstance(s, dict) else {}
        parallel, daily = s.get('parallel'), s.get('daily')
        return {'who': 'all', 'parallel': max(1, min(PLACES, parallel)) if is_int(parallel) else PLACES,
                'daily': max(0, daily) if is_int(daily) else 0}
    s = read_json(data / 'allmaps.json', 1 << 20)
    if not isinstance(s, dict) or not isinstance(s.get('servers'), dict) or s['servers'].get(str(sid)) is not True:
        return None
    if variant not in PACKS.get(s.get('pack'), ()):
        return None
    parallel, daily = s.get('pack_parallel'), s.get('pack_daily')
    return {'who': s.get('who') if s.get('who') in WHO else 'all',
            'parallel': max(1, min(4, parallel)) if is_int(parallel) else 1,
            'daily': max(0, min(1000, daily)) if is_int(daily) else 20}


def build_layout(rows, wide=0xFFFFFFFF, many=0xFFFF):
    """The stored ZIP of rows [name, file, size, mtime, crc, dos], or [name, None, ..., text] for a text made on the
    spot, byte for byte as lib/zipstream.php lays it out (zip_stored_layout): {'entries': [(offset, local header,
    file or the bytes of the text, size, mtime)], 'starts', 'tail', 'size'}; None for a row that is not one.
    ($wide, $many: the limits of the 32-bit fields and of the entries.)"""
    entries, central, offset = [], [], 0
    for row in rows:
        if not isinstance(row, list) or len(row) != (7 if len(row) > 1 and row[1] is None else 6):
            return None
        name, path, size, mtime, crc, dos = row[:6]
        if path is None and isinstance(row[6], str):
            path = row[6].encode('utf-8')
        if not (isinstance(name, str) and isinstance(path, (str, bytes)) and all(is_int(v) for v in (size, mtime, crc, dos))):
            return None
        if not (0 <= size <= 0xFFFFFFFF and 0 <= crc <= 0xFFFFFFFF and 0 <= dos <= 0xFFFFFFFF):
            return None
        if isinstance(path, bytes) and len(path) != size:
            return None
        raw = name.encode('utf-8')
        dt, dd = dos & 0xFFFF, dos >> 16
        big = offset >= wide
        # beyond 4 GiB the offset of the local header lives in the ZIP64 extra field (0x0001)
        extra = struct.pack('<HHQ', 1, 8, offset) if big else b''
        central.append(b'PK\x01\x02' + struct.pack('<HHHHHHIIIHHHHHII', 45 if big else 20, 45 if big else 20, 0x0800, 0, dt, dd,
                                                   crc, size, size, len(raw), len(extra), 0, 0, 0, 0,
                                                   0xFFFFFFFF if big else offset) + raw + extra)
        header = b'PK\x03\x04' + struct.pack('<HHHHHIIIHH', 20, 0x0800, 0, dt, dd, crc, size, size, len(raw), 0) + raw
        entries.append((offset, header, path, size, mtime))
        offset += len(header) + size
    count = len(entries)
    tail = b''.join(central)
    csize = len(tail)
    if count >= many or offset >= wide or csize >= wide:
        # the ZIP64 end of the central directory and its locator
        tail += (b'PK\x06\x06' + struct.pack('<QHHIIQQQQ', 44, 45, 45, 0, 0, count, count, csize, offset)
                 + b'PK\x06\x07' + struct.pack('<IQI', 0, offset + csize, 1))
    n = 0xFFFF if count >= many else count
    tail += b'PK\x05\x06' + struct.pack('<HHHHIIH', 0, 0, n, n, 0xFFFFFFFF if csize >= wide else csize,
                                        0xFFFFFFFF if offset >= wide else offset, 0)
    return {'entries': entries, 'starts': [e[0] for e in entries], 'tail': tail, 'size': offset + len(tail)}


def wanted(header, if_range, size, etag):
    """The bytes asked for as lib/util.php download_range() takes them: (first, last), the whole archive without
    a usable Range (or with an If-Range of another archive), None for a range outside it."""
    rng, ifr = (header or '').strip(), (if_range or '').strip()
    m = re.fullmatch(r'bytes=(\d*)-(\d*)', rng)
    if rng == '' or (ifr != '' and ifr != etag) or not m or (m[1] == '' and m[2] == ''):
        return 0, size - 1
    if m[1] == '':
        first, last = max(0, size - int(m[2])), size - 1
    else:
        first = int(m[1])
        last = size - 1 if m[2] == '' else min(int(m[2]), size - 1)
    return (first, last) if first <= last and first < size else None


def network_of(addr):
    """A visitor's network as lib/allmaps.php allmaps_pack_network() signs it: an IPv4 address, or the /64 of an
    IPv6 one, in hex."""
    try:
        ip = ipaddress.ip_address(addr.strip().split('%', 1)[0])
    except ValueError:
        return ''
    if ip.version == 6 and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    raw = ip.packed
    return (raw[:8] if len(raw) == 16 else raw).hex()


def signature(key, sid, variant, who, expires, network):
    return hmac.new(key, '|'.join(('pack', str(sid), variant, who, str(expires), network)).encode(), hashlib.sha256).hexdigest()


class Layouts:
    """The layouts of the archives, read again when the website prepares them anew."""

    def __init__(self, data):
        self.data = data
        self.lock = threading.Lock()
        self.cache = {}

    @staticmethod
    def kind(variant):
        """The archives whose state is one file (lib/allmaps.php pack_state)."""
        return ROTATION if variant == ROTATION else 'allmaps'

    def get(self, sid, variant):
        state = read_json(self.data / ('%s-pack-%d.json' % (self.kind(variant), sid)), 1 << 20)
        if not isinstance(state, dict) or state.get('status') != 'ready' or state.get('format') != 2:
            return None
        v = (state.get('variants') or {}).get(variant)
        if not isinstance(v, dict) or not isinstance(v.get('etag'), str):
            return None
        path = self.data / ('%s-pack-%d-%s.json' % (self.kind(variant), sid, variant))
        try:
            st = path.stat()
        except OSError:
            return None
        stamp = (st.st_mtime_ns, st.st_size, v['etag'])
        with self.lock:
            hit = self.cache.get((sid, variant))
            if hit and hit[0] == stamp:
                return hit[1]
        doc = read_json(path, 1 << 30)
        if not isinstance(doc, dict) or doc.get('etag') != v['etag'] or not isinstance(doc.get('files'), list):
            return None
        layout = build_layout(doc['files'])
        if layout is None:
            return None
        layout['etag'] = doc['etag']
        with self.lock:
            self.cache[(sid, variant)] = (stamp, layout)
        return layout

    def forget(self, sid, variant):
        """A file changed since the layout: the website prepares the archives of the kind again (as PHP does)."""
        kind = self.kind(variant)
        with self.lock:
            for key in [k for k in self.cache if k[0] == sid and self.kind(k[1]) == kind]:
                del self.cache[key]
        try:
            (self.data / ('%s-pack-%d.json' % (kind, sid))).unlink()
        except OSError:
            pass


class Day:
    """The daily limit, counted in archives sent (a download takes the share of its archive it sent): all
    networks in data_dir/pack-transfer-<sid>-count.json (shared with the website), each network here."""

    def __init__(self, data):
        self.data = data
        self.lock = threading.Lock()
        self.mine = {}

    @staticmethod
    def usage(row, day):
        """The count of the day in a file of counts: (used, broken). Another day or no file: (0.0, False); a value
        that is not a finite number of 0 or more (a file restored or cut short): (0.0, True)."""
        if not isinstance(row, dict) or row.get('day') != day:
            return 0.0, False
        value = row.get('used', 0)
        if isinstance(value, bool) or not isinstance(value, (int, float)):
            return 0.0, True
        value = float(value)
        if value != value or value < 0 or value == float('inf'):
            return 0.0, True
        return value, False

    def used(self, sid):
        row = read_json(self.data / ('pack-transfer-%d-count.json' % sid), 4096)
        return self.usage(row, today())[0]

    def network(self, sid, net):
        with self.lock:
            return self.mine.get((today(), sid, net), 0.0)

    def charge(self, sid, net, share):
        day = today()
        with self.lock:
            for key in [k for k in self.mine if k[0] != day]:
                del self.mine[key]
            self.mine[(day, sid, net)] = self.mine.get((day, sid, net), 0.0) + share
        path = self.data / ('pack-transfer-%d-count.json' % sid)
        with open(self.data / ('pack-transfer-%d.lock' % sid), 'a+b') as gate:
            lock(gate)
            try:
                row = read_json(path, 4096)
                used, broken = self.usage(row, day)
                if broken:
                    # kept for a look, then counted from 0 again
                    try:
                        shutil.copyfile(path, path.with_name(path.name + '.broken'))
                    except OSError:
                        pass
                    log('server %d: the count of archive downloads of today could not be read; it starts again '
                        '(the file is kept as %s.broken)' % (sid, path.name))
                write_atomic(path, json.dumps({'day': day, 'used': round(used + share, 6)}))
            finally:
                unlock(gate)


class Gate:
    """The downloads running now: at most the admin's number for a server, one at a time from a network."""

    def __init__(self):
        self.lock = threading.Lock()
        self.active = {}
        self.networks = set()

    def enter(self, sid, net, parallel):
        with self.lock:
            if (sid, net) in self.networks:
                return 'network'
            if self.active.get(sid, 0) >= parallel:
                return 'busy'
            self.networks.add((sid, net))
            self.active[sid] = self.active.get(sid, 0) + 1
            return ''

    def leave(self, sid, net):
        with self.lock:
            self.networks.discard((sid, net))
            self.active[sid] = max(0, self.active.get(sid, 0) - 1)


class Places:
    """The downloads of the page Map rotation as lib/rotation.php download_slot() keeps them for the single maps, which
    PHP sends: PLACES files map-transfer-<sid>-<n>.lock, each held for as long as a download lasts, and the downloads
    of the day in map-transfer-<sid>-count.json. So the admin's limits hold for both senders together. One at a time
    from a network, and a quarter of the day's limit (at least 3) for it, are counted here."""

    def __init__(self, data):
        self.data = data
        self.lock = threading.Lock()
        self.networks = {}
        self.mine = {}

    def enter(self, sid, net, parallel, daily):
        """'' for a download that may begin (counted, its place held until leave()), else why not."""
        day = today()
        with self.lock:
            if (sid, net) in self.networks:
                return 'network'
            self.networks[(sid, net)] = None
            for key in [k for k in self.mine if k[0] != day]:
                del self.mine[key]
        why, place = 'busy', None
        try:
            with open(self.data / ('map-transfer-%d.lock' % sid), 'a+b') as gate:
                lock(gate)
                try:
                    why, place = self.take(sid, net, parallel, daily, day)
                finally:
                    unlock(gate)
        finally:
            with self.lock:
                if place:
                    self.networks[(sid, net)] = place
                else:
                    del self.networks[(sid, net)]
        return why

    def take(self, sid, net, parallel, daily, day):
        place, active = None, 0
        for n in range(PLACES):
            f = open(self.data / ('map-transfer-%d-%d.lock' % (sid, n)), 'a+b')
            try:
                lock(f, False)
            except OSError:
                active += 1
                f.close()
                continue
            if place:
                release(f)
            else:
                place = f
        why = 'busy' if not place or active >= parallel else ''
        path = self.data / ('map-transfer-%d-count.json' % sid)
        row = read_json(path, 4096)
        count = row.get('count') if isinstance(row, dict) and row.get('day') == day else 0
        count = count if is_int(count) and count > 0 else 0
        with self.lock:
            mine = self.mine.get((day, sid, net), 0)
            if not why and daily > 0 and (count >= daily or mine >= max(3, daily // 4)):
                why = 'day'
            if not why:
                self.mine[(day, sid, net)] = mine + 1
        if why:
            if place:
                release(place)
            return why, None
        write_atomic(path, json.dumps({'day': day, 'count': count + 1}))
        return '', place

    def leave(self, sid, net):
        with self.lock:
            place = self.networks.pop((sid, net), None)
        if place:
            release(place)


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    server_version = 'ZitroStats-pack'
    sys_version = ''
    # a client that sends no request in this time is let go
    timeout = 30

    def log_message(self, fmt, *args):
        pass

    def do_GET(self):
        self.serve(False)

    def do_HEAD(self):
        self.serve(True)

    def client(self):
        """The visitor: the address Apache adds last to X-Forwarded-For when it forwards the request (only a
        request from this machine is believed), else the peer."""
        peer = self.client_address[0]
        try:
            local = ipaddress.ip_address(peer).is_loopback
        except ValueError:
            local = False
        forwarded = self.headers.get('X-Forwarded-For', '')
        return forwarded.split(',')[-1].strip() if local and forwarded.strip() else peer

    def plain(self, code, key, head, retry=None, extra=()):
        body = (TEXT[key] + '\n').encode('utf-8') if key else b''
        self.send_response(code)
        self.send_header('Content-Type', 'text/plain; charset=utf-8')
        self.send_header('Cache-Control', 'private, no-store')
        self.send_header('X-Robots-Tag', 'noindex, nofollow')
        if retry is not None:
            self.send_header('Retry-After', str(retry))
        for name, value in extra:
            self.send_header(name, value)
        self.send_header('Content-Length', str(len(body)))
        self.send_header('Connection', 'close')
        self.end_headers()
        if not head and body:
            self.wfile.write(body)

    def serve(self, head):
        self.close_connection = True
        url = urlsplit(self.path)
        if url.path in ('/health', '/transfer/health'):
            self.send_response(200)
            self.send_header('Content-Type', 'text/plain')
            self.send_header('Content-Length', '3')
            self.send_header('Connection', 'close')
            self.end_headers()
            if not head:
                self.wfile.write(b'ok\n')
            return
        if url.path not in ('/pack', '/transfer/pack'):
            return self.plain(404, 'gone', head)
        q = dict(parse_qsl(url.query, keep_blank_values=True))
        sid, variant, who, expires, mac = (q.get(k, '') for k in ('s', 'v', 'w', 'e', 't'))
        if not (re.fullmatch(r'[1-9][0-9]{0,8}', sid) and variant in NAMES and who in WHO
                and re.fullmatch(r'[1-9][0-9]{0,11}', expires) and re.fullmatch(r'[0-9a-f]{64}', mac)):
            return self.plain(400, 'bad', head)
        sid = int(sid)
        net = network_of(self.client())
        key = self.server.key()
        if not key or not net or int(expires) < time.time() or not hmac.compare_digest(signature(key, sid, variant, who, expires, net), mac):
            return self.plain(403, 'link', head)
        s = settings(self.server.data, sid, variant)
        if s is None:
            return self.plain(404, 'gone', head)
        # the tab's audience changed since the link was signed: the website decides again
        if s['who'] != who:
            return self.plain(403, 'link', head)
        layout = self.server.layouts.get(sid, variant)
        if layout is None:
            return self.plain(503, 'wait', head, 120)
        size = layout['size']
        etag = '"%s"' % layout['etag']
        part = wanted(self.headers.get('Range'), self.headers.get('If-Range'), size, etag)
        if part is None:
            return self.plain(416, '', head, extra=(('Content-Range', 'bytes */%d' % size),))
        gate = self.server.places if variant == ROTATION else self.server.gate
        if not head:
            if variant == ROTATION:
                why = gate.enter(sid, net, s['parallel'], s['daily'])
            elif s['daily'] > 0 and (self.server.day.used(sid) >= s['daily']
                                     or self.server.day.network(sid, net) >= max(3, s['daily'] // 4)):
                why = 'day'
            else:
                why = gate.enter(sid, net, s['parallel'])
            if why:
                return self.plain(429, why, head, 86400 - int(time.time()) % 86400 if why == 'day' else 30 if why == 'network' else 5)
        first, last = part
        sent = [0]
        result = 'head'
        began = time.monotonic()
        try:
            try:
                self.send_response(206 if (first, last) != (0, size - 1) else 200)
                self.send_header('Content-Type', 'application/zip')
                self.send_header('Content-Disposition', 'attachment; filename="%s"' % (NAMES[variant] % sid))
                self.send_header('Accept-Ranges', 'bytes')
                self.send_header('ETag', etag)
                self.send_header('Cache-Control', 'private, no-store')
                self.send_header('X-Robots-Tag', 'noindex, nofollow')
                if (first, last) != (0, size - 1):
                    self.send_header('Content-Range', 'bytes %d-%d/%d' % (first, last, size))
                self.send_header('Content-Length', str(last - first + 1))
                self.send_header('Connection', 'close')
                self.end_headers()
                if head:
                    return
                result = self.send_archive(layout, first, last, sent)
            except OSError:
                # the client left (or stopped reading for a whole window)
                result = 'stopped'
            if result == 'changed':
                # a file changed after the archive was laid out: the website lays it out again (a new ETag)
                self.server.layouts.forget(sid, variant)
                log('server %d: a file of the archive "%s" changed during a download; it is prepared again' % (sid, variant))
        finally:
            if not head:
                # counted first (the rotation at its start), then the slot is free - whatever the count does
                try:
                    if sent[0] > 0 and variant != ROTATION:
                        self.server.day.charge(sid, net, min(1.0, sent[0] / size))
                except Exception as exc:
                    log('server %d: the count of archive downloads: %s' % (sid, exc))
                finally:
                    gate.leave(sid, net)
                log('server %d: archive "%s" bytes %d-%d of %d: %d sent in %.0f s, %s'
                    % (sid, variant, first, last, size, sent[0], time.monotonic() - began, result))

    def send_archive(self, layout, first, last, sent):
        """The bytes first..last of the archive: the headers and the end from memory, the data of the files by
        sendfile. 'ok', 'changed' (a file is not what the layout says: its CRC would not match) or 'stopped'."""
        conn = self.connection
        server = self.server
        conn.settimeout(server.window)
        until = time.monotonic() + server.seconds
        mark = [time.monotonic(), 0]

        def going():
            now = time.monotonic()
            if now >= until:
                return False
            if server.min_rate > 0 and now - mark[0] >= server.window:
                if sent[0] - mark[1] < server.min_rate * (now - mark[0]):
                    return False
                mark[0], mark[1] = now, sent[0]
            return True

        def piece(data, at):
            end = at + len(data) - 1
            if end < first or at > last:
                return
            out = data[max(0, first - at):min(end, last) - at + 1]
            conn.sendall(out)
            sent[0] += len(out)

        entries = layout['entries']
        for offset, header, path, size, mtime in entries[max(0, bisect.bisect_right(layout['starts'], first) - 1):]:
            if offset > last:
                return 'ok'
            if not going():
                return 'stopped'
            piece(header, offset)
            at = offset + len(header)
            end = at + size - 1
            if size == 0 or end < first or at > last:
                continue
            if isinstance(path, bytes):
                piece(path, at)
                continue
            if not inside_folder(path):
                return 'changed'
            try:
                f = open(path, 'rb')
            except OSError:
                return 'changed'
            with f:
                st = os.fstat(f.fileno())
                if st.st_size != size or st.st_mtime_ns // 1000000000 != mtime:
                    return 'changed'
                pos = max(first, at) - at
                left = min(end, last) - max(first, at) + 1
                while left > 0:
                    if not going():
                        return 'stopped'
                    n = conn.sendfile(f, pos, min(CHUNK, left))
                    if n <= 0:
                        return 'changed'
                    sent[0] += n
                    pos += n
                    left -= n
        piece(layout['tail'], layout['size'] - len(layout['tail']))
        return 'ok'


class Server(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self, address, data, min_rate=MIN_RATE, window=WINDOW, seconds=SECONDS):
        self.address_family = socket.AF_INET6 if ':' in address[0] else socket.AF_INET
        super().__init__(address, Handler)
        self.data = Path(data)
        self.min_rate, self.window, self.seconds = min_rate, window, seconds
        self.layouts = Layouts(self.data)
        self.day = Day(self.data)
        self.gate = Gate()
        self.places = Places(self.data)
        self.busy = threading.BoundedSemaphore(MAX_REQUESTS)

    def key(self):
        """The secret the website signs the links with (data_dir/pack-transfer.key, made by the website)."""
        try:
            text = (self.data / 'pack-transfer.key').read_text('ascii').strip()
        except (OSError, UnicodeDecodeError):
            return b''
        return text.encode('ascii') if re.fullmatch(r'[0-9a-f]{64}', text) else b''

    def process_request(self, request, client_address):
        if not self.busy.acquire(blocking=False):
            try:
                body = (TEXT['full'] + '\n').encode('utf-8')
                request.sendall(b'HTTP/1.1 503 Service Unavailable\r\nContent-Type: text/plain; charset=utf-8\r\n'
                                b'Retry-After: 5\r\nContent-Length: %d\r\nConnection: close\r\n\r\n' % len(body) + body)
            except OSError:
                pass
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except BaseException:
            self.busy.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.busy.release()


def main(argv=None):
    parser = argparse.ArgumentParser(description='Sends the archives of the page Map archive and of the map rotation of the ZitroStats website.')
    parser.add_argument('--data', required=True, type=Path, help="the website's data_dir (config.php)")
    parser.add_argument('--listen', default='127.0.0.1:8093', help='address:port, only this machine (default %(default)s)')
    args = parser.parse_args(argv)
    if not args.data.is_dir():
        parser.error('no such folder: %s' % args.data)
    host, _, port = args.listen.rpartition(':')
    if not host or not port.isdigit():
        parser.error('--listen takes address:port')
    server = Server((host.strip('[]'), int(port)), args.data)
    log('ZitroStats archive server on %s, data %s' % (args.listen, args.data))
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == '__main__':
    main()
