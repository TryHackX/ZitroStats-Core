#!/usr/bin/env python3
"""Watches a Soldat + ZitroStats server and mails root when something is wrong (and when it is right again).

Checks: the free space of the file systems (alarm at --disk percent used, 90 by default), the systemd units
that must run, every running game saving its statistics (while the library saves nothing it says why in not-saved.txt in
its log folder), the port of every game that sends its maps (TCP, the port of the game + 10) while the game runs and
Allow_Download is on, the website answering, the archive server of the website answering while its unit runs, and the
game data reaching the database (zs_server.updated_at of every server not older than --stale minutes while its
game runs), and - while the website's AntiFake worker (zitrostats-antifake) runs - its index moving
(afx_state.beat not older than --af-stale minutes: while it stands the archive of visits copies nothing either) and
the archive of visits not paused (a key pause_* of afa_state), and - while the fight log of the library
holds fights or is on - the file of its table (zs_fights.ibd) not above --fight-share (1.5) times the sum of the
servers' [FightLog] MaxSizeMB (zs_fight_state.limit_mb). One mail per alarm at most every --repeat hours,
and one when it was right in two runs in a row; the mail goes to root through sendmail (/etc/aliases says where root's
mail goes). A check that fails itself or that a slow machine leaves no time for is an alarm too, and never keeps the mail
about the others. The program ends with 1 when a mail could not be sent or its state could not be kept in its place.
A unit named in --units must be installed and running. Without --units the default set and the units of --games are
checked, and one of them that is not installed is skipped. A unit that goes away while its alarm stands keeps the alarm
until it runs again (or another PHP of the set does, for php*-fpm), and so do the data and archive alarms of a game or
archive server that stopped or went away: what cannot be checked is never reported as cleared. --forget KEY drops one
alarm by hand, e.g. unit:php8.5-fpm after that PHP was removed.

--games names the units of the games with the ServerID of their statistics ([MySQL] ServerID), e.g. for one server
--games soldatserver=1. An empty --database leaves out the checks of the statistics and of the fight log (statistics kept
in files), an empty --af-database the one of AntiFake. The database is read with its command line client as the user of
this program (root through the socket), so no password is kept here.

  python3 server_monitor.py [--units u1,u2] [--games unit=ServerID,...] [--site URL] [--database soldat_stats]
                            [--af-database soldat_antifake] [--dry-run]
  python3 server_monitor.py --forget KEY
"""
import argparse
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import time
import urllib.request
from pathlib import Path

DEFAULT_UNITS = ('apache2,mariadb,php8.5-fpm,php8.6-fpm,soldatserver,soldat-climb,zitrostats-rotation-climb,'
                 'zitrostats-rotation-rscs,zitrostats-pack,zitrostats-mail,zitrostats-antifake')
PACK_UNIT = 'zitrostats-pack'  # the archive server of the website (tools/pack_server.py), where it is installed
AF_UNIT = 'zitrostats-antifake'  # the website's AntiFake worker: its index and the archive of visits
GAMES = 'soldatserver=2,soldat-climb=1'
FILE_PORT = 10  # a game sends the maps a player lacks on TCP, the number of its own port + 10
RETRY_WAIT = 10  # seconds before what failed is asked once more
PROGRAM_TIMEOUT = 15
TIME_FOR_CHECKS = 150  # seconds after which no check is started any more, so that the mail goes out before systemd stops us
SPARE_STATE = Path('/run/zitrostats-monitor/state.json')  # when the place of --state cannot be written


class Trouble(Exception):
    """A check cannot be made; its text is what the mail says."""


def last_line(text):
    # the clients of the database print warnings before the error
    lines = [line.strip() for line in (text or '').splitlines() if line.strip()]
    return lines[-1][:160] if lines else ''


def program(command):
    try:
        return subprocess.run(command, capture_output=True, text=True, timeout=PROGRAM_TIMEOUT)
    except subprocess.TimeoutExpired:
        raise Trouble('%s did not answer in %d s' % (command[0], PROGRAM_TIMEOUT))
    except FileNotFoundError:
        raise Trouble('there is no program %s' % command[0])


def ask(database, sql):
    """The columns of the first row, or a text: why there is no answer."""
    client = 'mariadb' if shutil.which('mariadb') else 'mysql'
    r = program([client, '--batch', '--skip-column-names', '-e', sql, database])
    if r.returncode != 0:
        return last_line(r.stderr) or '%s exit %d' % (client, r.returncode)
    return r.stdout.rstrip('\r\n').split('\t')


def twice(wrong, things):
    """{thing: what is wrong} of those that are wrong two times, RETRY_WAIT apart; one wait for all of them."""
    found = {t: why for t, why in ((t, wrong(t)) for t in things) if why}
    if found:
        time.sleep(RETRY_WAIT)
        found = {t: why for t, why in ((t, wrong(t)) for t in found) if why}
    return found


def unit_states(units):
    """{unit: it runs} of the installed units. One between two runs (a restart) is asked once more."""
    def look(names):
        r = program(['systemctl', 'show', '--property=LoadState,ActiveState', *names])
        blocks = [dict(line.split('=', 1) for line in block.splitlines() if '=' in line) for block in r.stdout.strip().split('\n\n')]
        if r.returncode != 0 or len(blocks) != len(names):
            raise Trouble(last_line(r.stderr) or 'systemctl answered for %d of %d units' % (len(blocks), len(names)))
        return dict(zip(names, blocks))
    if not units:
        return {}
    states = look(units)
    between = [u for u, s in states.items() if s.get('ActiveState') in ('activating', 'deactivating')]
    if between:
        time.sleep(RETRY_WAIT)
        states.update(look(between))
    # the states that count as active for "systemctl is-active"
    return {u: s.get('ActiveState') in ('active', 'reloading', 'refreshing') for u, s in states.items() if s.get('LoadState') != 'not-found'}


def services(units, required, running, standing=()):
    """The units that must run ($running: what unit_states says of them)."""
    found = {}
    php = [u for u in units if re.fullmatch(r'php[0-9.]+-fpm', u)]
    for unit in units:
        key = 'unit:' + unit
        if unit in running:
            if not running[unit]:
                found[key] = '%s is not running' % unit
        elif required:
            found[key] = '%s is not installed' % unit
        elif key in standing and not (unit in php and any(running.get(u) for u in php)):
            # down before it went away: the alarm stays until the unit runs again
            found[key] = '%s is not installed (removed on purpose? python3 %s --forget %s)' % (unit, os.path.abspath(sys.argv[0]), key)
    return found


def disks(limit, standing=()):
    found, seen = {}, set()
    with open('/proc/mounts', encoding='utf-8') as f:
        for line in f:
            dev, mount, kind = line.split()[:3]
            # a device mounted twice (bind mounts) is counted once
            if not dev.startswith('/dev/') or kind in ('squashfs', 'iso9660') or dev in seen:
                continue
            seen.add(dev)
            # a space is written \040 there
            mount = re.sub(r'\\([0-7]{3})', lambda m: chr(int(m.group(1), 8)), mount)
            try:
                u = shutil.disk_usage(mount)
            except OSError as e:
                print('%s is not checked: %s' % (mount, e), file=sys.stderr)
                if 'disk:' + mount in standing:
                    found['disk:' + mount] = '%s is not checked: %s' % (mount, e)
                continue
            used = 100.0 * (u.total - u.free) / u.total if u.total else 0
            if used >= limit:
                found['disk:' + mount] = '%s is %.0f%% full (%.1f GB free)' % (mount, used, u.free / 1e9)
    return found


def file_port(unit):
    """(address, port) where the game of a unit sends its maps, None where it sends none or that cannot be read: Port,
    Allow_Download and the options -p and -b of the running server (they win over soldat.ini)."""
    r = program(['systemctl', 'show', '-p', 'MainPID', '-p', 'WorkingDirectory', unit])
    about = dict(line.split('=', 1) for line in r.stdout.splitlines() if '=' in line)
    try:
        ini = Path(about['WorkingDirectory'], 'soldat.ini').read_text(encoding='latin-1')
        args = Path('/proc', about.get('MainPID', '0'), 'cmdline').read_bytes().decode('latin-1').split('\0')
    except (KeyError, OSError):
        return None

    def value(key):
        m = re.search(r'(?im)^[ \t]*%s[ \t]*=[ \t]*([^\r\n;]*)' % key, ini)
        return m.group(1).strip() if m else ''
    option = {a: b for a, b in zip(args, args[1:]) if a in ('-p', '-b')}
    port = option.get('-p') or value('Port')
    if value('Allow_Download') == '0' or not port.isdigit():
        return None
    return option.get('-b') or '127.0.0.1', int(port) + FILE_PORT


def files_down(games, running, standing=()):
    """A player who lacks a map gets it from the game itself, on its file port: does it answer? Asked from this machine, so a
    firewall in front of the server is not seen."""
    found, ports = {}, {}
    for unit in games:
        key = 'files:' + unit
        if running.get(unit):
            where = file_port(unit)
            if where:
                ports[unit] = where
        elif key in standing:
            found[key] = 'the file port of %s is not checked: its game is not running' % unit

    def silent(unit):
        try:
            socket.create_connection(ports[unit], timeout=5).close()
        except OSError as e:
            return str(e)[:80] or type(e).__name__
    for unit, why in twice(silent, ports).items():
        found['files:' + unit] = ('%s does not send maps: TCP port %d does not answer (%s); a player who lacks a map cannot '
                                  'join' % (unit, ports[unit][1], why))
    return found


def unsaved(unit):
    """Why the library of a game saves nothing, '' = it saves: not-saved.txt in the log folder ([General] LogPath)."""
    r = program(['systemctl', 'show', '-p', 'WorkingDirectory', unit])
    folder = r.stdout.partition('=')[2].strip()
    if not folder:
        return ''
    places = ['logs/zitrostats']
    for ini in sorted(Path(folder).glob('scripts/*/settings.ini')):
        try:
            places += re.findall(r'(?im)^[ \t]*LogPath[ \t]*=[ \t]*([^\r\n]*[^\s])', ini.read_text(encoding='latin-1'))
        except OSError:
            pass
    for place in places:
        note = Path(folder, place.replace('\\', '/'), 'not-saved.txt')
        try:
            # a link of the game's account is not followed: this program reads as root
            if note.is_file() and not note.is_symlink():
                return note.read_text(encoding='ascii', errors='replace').replace('\ufffd', '?').strip()[:160] or 'no reason given'
        except OSError:
            pass
    return ''


def not_saving(games, running, standing=()):
    """An alarm at once, with the reason: "last reached the database" comes later and does not know it."""
    found = {}
    for unit in games:
        key = 'saves:' + unit
        if running.get(unit):
            why = unsaved(unit)
            if why:
                found[key] = '%s saves nothing: %s' % (unit, why)
        elif key in standing:
            found[key] = 'whether %s saves is not checked: its game is not running' % unit
    return found


def stale(database, minutes, games, running, standing=()):
    found = {}
    for unit, sid in games.items():
        key = 'data:%d' % sid
        if not running.get(unit):
            # not measured while the game is down or gone: an alarm that stands is not over until fresh data comes
            if key in standing:
                found[key] = 'the statistics of server %d (%s) are not checked: its game is not running' % (sid, unit)
            continue
        age = ask(database, 'SELECT TIMESTAMPDIFF(MINUTE, updated_at, NOW()) FROM zs_server WHERE server_id = %d' % sid)
        if isinstance(age, str):
            found[key] = 'the statistics of server %d (%s) cannot be read: %s' % (sid, unit, age)
        elif not age[0].strip().lstrip('-').isdigit():
            found[key] = 'the statistics of server %d (%s) never reached the database' % (sid, unit)
        elif int(age[0]) > minutes:
            found[key] = 'the statistics of server %d (%s) last reached the database %s min ago' % (sid, unit, age[0].strip())
    return found


def antifake(database, minutes, running, standing=()):
    """The AntiFake worker's index moves (every pass writes afx_state.beat) and the archive of visits is not paused.
    Measured only while the worker's unit is installed and runs; an alarm that stands stays until it can be checked."""
    found = {}
    if not running.get(AF_UNIT):
        for key in ('antifake:index', 'antifake:archive'):
            if key in standing:
                found[key] = 'the AntiFake index and archive are not checked: %s is not running' % AF_UNIT
        return found
    row = ask(database, "SELECT IFNULL((SELECT UNIX_TIMESTAMP() - value FROM afx_state WHERE name = 'beat'), -1), "
              "IFNULL((SELECT GROUP_CONCAT(name ORDER BY name) FROM afa_state WHERE name LIKE 'pause!_%' ESCAPE '!' AND value = 1), '')")
    if isinstance(row, str) or len(row) != 2 or not row[0].lstrip('-').isdigit():
        found['antifake:index'] = 'the AntiFake index cannot be read: %s' % (row if isinstance(row, str) else 'no answer')
        # a paused archive is not known to be over until it is read: its alarm stays, never a false "cleared"
        if 'antifake:archive' in standing:
            found['antifake:archive'] = 'the archive of visits is not checked: the AntiFake index cannot be read'
        return found
    age = int(row[0])
    if age < 0:
        found['antifake:index'] = 'the AntiFake index was never built (no pass of %s yet)' % AF_UNIT
    elif age > minutes * 60:
        found['antifake:index'] = ('the AntiFake index has not moved for %d min: the archive of visits copies nothing '
                                   'either' % (age // 60))
    if row[1]:
        found['antifake:archive'] = ('the archive of visits is paused (%s): AntiFake -> System says why; '
                                     'antifake-worker.php --archive-accept as its user lets it go on' % row[1])
    return found


def fightlog(database, share):
    """The file of the fight log's table against share x the sum of the servers' MaxSizeMB. The library keeps
    its own count of the log under 70% of the limit and InnoDB reuses the space of the fights it deletes, so a file
    above 1.5 x the limit means the trimming does not work, or the free space of the file needs OPTIMIZE TABLE. The
    file itself (root reads the data directory), else the database's own count of the table. Nothing is measured
    while no server has the log on or any fight in it (no zs_fight_state, or every row Enabled 0 and no fights)."""
    first = ask(database, "SELECT @@datadir, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() "
                "AND table_name = 'zs_fight_state'), IFNULL((SELECT data_length + index_length + data_free FROM "
                "information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'zs_fights'), -1)")
    if isinstance(first, str) or len(first) != 3 or not first[1].isdigit() or not first[2].lstrip('-').isdigit():
        return {'fightlog:size': 'the size of the fight log cannot be read: %s' % (first if isinstance(first, str) else 'no answer')}
    if first[1] == '0' or first[2] == '-1':
        return {}  # no fight log in this database
    limit = ask(database, 'SELECT IFNULL(SUM(limit_mb), 0) FROM zs_fight_state WHERE enabled = 1 OR fights > 0')
    if isinstance(limit, str) or len(limit) != 1 or not limit[0].isdigit():
        return {'fightlog:size': 'the limit of the fight log cannot be read: %s' % (limit if isinstance(limit, str) else 'no answer')}
    if limit[0] == '0':
        return {}  # off on every server and empty
    try:
        size, how = os.stat(os.path.join(first[0], database, 'zs_fights.ibd')).st_size, 'its file'
    except OSError:
        size, how = int(first[2]), 'the count of the database'
    if size > share * int(limit[0]) * 1048576:
        return {'fightlog:size': ('the fight log takes %d MB (%s), more than %g x its limit of %s MB (MaxSizeMB): '
                                  'is the trimming working (/zs_status)? OPTIMIZE TABLE zs_fights gives the free space '
                                  'back and needs as much free disk as the table' % (size // 1048576, how, share, limit[0]))}
    return {}


def site_down(url):
    def silent(url):
        try:
            req = urllib.request.Request(url, headers={'User-Agent': 'ZitroStats-Monitor/7.0'})
            with urllib.request.urlopen(req, timeout=15) as resp:
                return '' if resp.status == 200 else 'answered %d' % resp.status
        except Exception as e:  # any failure is the alarm itself
            return 'does not answer: %s' % e
    return {'site': '%s %s' % (url, why) for why in twice(silent, [url]).values()}


def pack_down(url, running, standing=()):
    """The archive server answers its health check (only while its unit runs: a stopped one is a unit alarm)."""
    if not running.get(PACK_UNIT):
        # an alarm from before the unit stopped or went away stays until the archive server answers again
        if 'pack' in standing:
            return {'pack': 'the archive server (%s) is not checked: %s is not running' % (url, PACK_UNIT)}
        return {}

    def silent(url):
        try:
            with urllib.request.urlopen(url, timeout=10) as resp:
                return '' if resp.status == 200 and resp.read(8) == b'ok\n' else 'answered %d' % resp.status
        except Exception as e:  # any failure is the alarm itself
            return 'does not answer: %s' % e
    return {'pack': 'the archive server (%s) %s' % (url, why) for why in twice(silent, [url]).values()}


def mail(subject, body, dry):
    text = 'To: root\nSubject: %s\nContent-Type: text/plain; charset=utf-8\n\n%s\n' % (' '.join(subject.split()), body)
    if dry:
        print(text)
        return True
    try:
        r = subprocess.run(['/usr/sbin/sendmail', '-t', '-oi'], input=text, text=True, timeout=PROGRAM_TIMEOUT)
    except (OSError, subprocess.TimeoutExpired) as e:
        print('no mail: %s' % e, file=sys.stderr)
        return False
    return r.returncode == 0


def read_state(path, dry_run):
    """The alarms that stand ({key: time of the last mail}, "ok:" + key: when it was right for the first time since) and
    '' - or {} and why the file could not be used. A file that is not whole (a restore cut short) or not of that shape is
    kept aside as <name>.broken-<time>."""
    files = [p for p in (path, SPARE_STATE) if p.is_file()]
    if not files:
        return {}, ''
    path = max(files, key=lambda p: p.stat().st_mtime)
    try:
        data = json.loads(path.read_text(encoding='utf-8'))
        if not isinstance(data, dict) or not all(isinstance(k, str) and isinstance(v, int) for k, v in data.items()):
            raise ValueError('not a map of alarms to times')
        return data, ''
    except (OSError, ValueError) as e:
        kept = path.with_name('%s.broken-%d' % (path.name, int(time.time())))
        if not dry_run:
            try:
                path.replace(kept)
            except OSError:
                kept = path
        return {}, ('the state of the monitor (%s) could not be read (%s): the alarms that stood are not known, '
                    'the file is kept as %s' % (path, str(e)[:80], kept.name))


def write_state(path, state):
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix('.tmp')
    try:
        tmp.write_text(json.dumps(state), encoding='utf-8')
        tmp.replace(path)
    except OSError:
        try:
            tmp.unlink()
        except OSError:
            pass
        raise


def keep_state(path, state):
    """In its place; a full disk must not send the same mail every ten minutes, so else where it lasts until the next boot."""
    try:
        write_state(path, state)
    except OSError as e:
        print('the state could not be written to %s: %s' % (path, e), file=sys.stderr)
        try:
            write_state(SPARE_STATE, state)
        except OSError as e2:
            print('nor to %s: %s' % (SPARE_STATE, e2), file=sys.stderr)
        return False
    if SPARE_STATE != path and SPARE_STATE.is_file():
        SPARE_STATE.unlink()
    return True


def games_of(text):
    games = {}
    for pair in filter(None, (p.strip() for p in text.split(','))):
        unit, _, sid = pair.partition('=')
        if not unit.strip() or not sid.strip().isdigit():
            raise argparse.ArgumentTypeError('%r is not unit=ServerID' % pair)
        games[unit.strip()] = int(sid)
    return games


def main():
    begun = time.monotonic()
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument('--disk', type=float, default=90)
    ap.add_argument('--units', default=None, help='the units that must run (default: those of %s and of --games that are installed)'
                    % DEFAULT_UNITS)
    ap.add_argument('--games', type=games_of, default=GAMES, metavar='UNIT=ServerID,...', help='the games and the ServerID of their '
                    'statistics (default: %s)' % GAMES)
    ap.add_argument('--site', default='')
    ap.add_argument('--pack-url', default='http://127.0.0.1:8093/health')
    ap.add_argument('--database', default='soldat_stats', help='empty: the statistics and the fight log are not checked')
    ap.add_argument('--stale', type=int, default=15)
    ap.add_argument('--af-database', default='soldat_antifake', help='empty: AntiFake is not checked')
    ap.add_argument('--af-stale', type=int, default=10)
    ap.add_argument('--fight-share', type=float, default=1.5)
    ap.add_argument('--repeat', type=float, default=12)
    ap.add_argument('--state', default='/var/lib/zitrostats-monitor/state.json')
    ap.add_argument('--forget', metavar='KEY', help='drop this alarm (e.g. unit:php8.5-fpm) and do nothing else')
    ap.add_argument('--dry-run', action='store_true')
    a = ap.parse_args()
    host = os.uname().nodename
    state_file = Path(a.state)
    state, broken = read_state(state_file, a.dry_run)
    standing = [k for k in state if not k.startswith('ok:')]
    if a.forget is not None:
        if a.forget not in standing:
            print('no such alarm; standing now: ' + (', '.join(standing) or 'none'))
            return 1
        state.pop(a.forget)
        state.pop('ok:' + a.forget, None)
        print('forgotten: ' + a.forget)
        return 0 if a.dry_run or keep_state(state_file, state) else 1
    required = a.units is not None
    units = list(dict.fromkeys([u.strip() for u in (a.units if required else DEFAULT_UNITS).split(',') if u.strip()]
                               + ([] if required else list(a.games))))
    running = {}

    def look_at_services():
        running.update(unit_states(list(dict.fromkeys([*units, *a.games, PACK_UNIT, AF_UNIT]))))
        return services(units, required, running, standing)
    # name, the first letters of its alarms, the check; the ones that may wait long for an answer come last
    checks = [('disks', 'disk:', lambda: disks(a.disk, standing)),
              ('services', 'unit:', look_at_services),
              ('saving', 'saves:', lambda: not_saving(a.games, running, standing))]
    if a.database:
        checks += [('statistics', 'data:', lambda: stale(a.database, a.stale, a.games, running, standing)),
                   ('fight log', 'fightlog:', lambda: fightlog(a.database, a.fight_share))]
    if a.af_database:
        checks.append(('AntiFake index', 'antifake:', lambda: antifake(a.af_database, a.af_stale, running, standing)))
    if a.site:
        checks.append(('website', 'site', lambda: site_down(a.site)))
    checks += [('archive server', 'pack', lambda: pack_down(a.pack_url, running, standing)),
               ('file ports', 'files:', lambda: files_down(a.games, running, standing))]
    problems = {}
    for name, keys, check in checks:
        try:
            if time.monotonic() - begun > TIME_FOR_CHECKS:
                raise Trouble('there was no time left for it')
            problems.update(check())
        except Exception as e:  # no check may keep the mail about the others
            problems['check:' + name] = 'the check of the %s does not work: %s' % (name, str(e) or type(e).__name__)
            problems.update({k: '%s is not checked now' % k for k in standing if k.startswith(keys)})
    if broken:
        # the alarms that stood are not known: none is said to be over, the checks still run and the file is kept
        problems['monitor:state'] = broken
    now = int(time.time())
    sent = True
    due = {k: v for k, v in problems.items() if now - state.get(k, 0) >= a.repeat * 3600}
    cleared = []
    for k in standing:
        # over only when it is right for the second time: what comes and goes would send two mails every time
        if k in problems:
            state.pop('ok:' + k, None)
        elif 'ok:' + k in state:
            cleared.append(k)
        else:
            state['ok:' + k] = now
    if due:
        if mail('[%s] alarm: %s' % (host, '; '.join(due.values())[:180]),
                'Problems now:\n' + '\n'.join('- ' + v for v in problems.values()), a.dry_run):
            for k in due:
                state[k] = now
        else:
            sent = False
    if cleared:
        if mail('[%s] cleared: %s' % (host, ', '.join(cleared)[:180]),
                'These alarms are over: ' + ', '.join(cleared) + (
                    '\nStill wrong:\n' + '\n'.join('- ' + v for v in problems.values()) if problems else ''), a.dry_run):
            for k in cleared:
                state.pop(k, None)
                state.pop('ok:' + k, None)
        else:
            sent = False
    print('ok' if not problems else 'problems: ' + '; '.join(problems.values()))
    if not sent:
        print('the mail could not be sent', file=sys.stderr)
    kept = a.dry_run or keep_state(state_file, state)
    return 0 if sent and kept else 1


if __name__ == '__main__':
    sys.exit(main())
