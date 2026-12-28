#!/usr/bin/env python3
"""Watches a Soldat + ZitroStats server and mails root when something is wrong (and when it is right again).

Checks: the free space of the file systems (alarm at --disk percent used, 90 by default), the systemd units
that must run, the port of every game that sends its maps (TCP, the port of the game + 10) while the game runs and
Allow_Download is on, the website answering, the archive server of the website answering while its unit runs, and the
game data reaching the database (zs_server.updated_at of every server not older than --stale minutes while its
game runs), and - while the website's AntiFake worker (zitrostats-antifake, 7.10.0) runs - its index moving
(afx_state.beat not older than --af-stale minutes: while it stands the archive of visits copies nothing either) and
the archive of visits not paused (a key pause_* of afa_state), and - while the fight log of the library (7.12.0)
holds fights or is on - the file of its table (zs_fights.ibd) not above --fight-share (1.5) times the sum of the
servers' [FightLog] MaxSizeMB (zs_fight_state.limit_mb). One mail per alarm at most every --repeat hours,
and one when it clears; the mail goes to root through sendmail (/etc/aliases says where root's mail goes).
A unit named in --units must be installed and running. Without --units the default set is checked, and a unit of it
that is not installed is skipped. A unit that goes away while its alarm stands keeps the alarm until it runs again,
and so do the data and archive alarms of a game or archive server that stopped or went away: what cannot be checked
is never reported as cleared.

  python3 server_monitor.py [--units u1,u2] [--site URL] [--database soldat_stats] [--af-database soldat_antifake] [--dry-run]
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
AF_UNIT = 'zitrostats-antifake'  # the website's AntiFake worker (7.10.0): its index and the archive of visits
GAMES = {'soldatserver': 2, 'soldat-climb': 1}  # unit -> ServerID of its statistics
FILE_PORT = 10  # a game sends the maps a player lacks on TCP, the number of its own port + 10
RESTART_WAIT = 10


def active(unit):
    for wait in (RESTART_WAIT, 0):
        r = subprocess.run(['systemctl', 'is-active', unit], capture_output=True, text=True)
        if r.returncode == 0 or r.stdout.strip() not in ('activating', 'deactivating'):
            return r.returncode == 0
        time.sleep(wait)
    return False


def exists(unit):
    out = subprocess.run(['systemctl', 'list-unit-files', unit + '.service'], capture_output=True, text=True).stdout
    return (unit + '.service') in out


def disks(limit):
    found, seen = {}, set()
    with open('/proc/mounts', encoding='utf-8') as f:
        for line in f:
            dev, mount, kind = line.split()[:3]
            # a device mounted twice (bind mounts) is counted once
            if not dev.startswith('/dev/') or kind in ('squashfs', 'iso9660') or dev in seen:
                continue
            seen.add(dev)
            u = shutil.disk_usage(mount)
            used = 100.0 * (u.total - u.free) / u.total if u.total else 0
            if used >= limit:
                found['disk:' + mount] = '%s is %.0f%% full (%.1f GB free)' % (mount, used, u.free / 1e9)
    return found


def file_port(unit):
    """(address, port) where the game of a unit sends its maps, None where it sends none or that cannot be read: Port,
    Allow_Download and the options -p and -b of the running server (they win over soldat.ini)."""
    r = subprocess.run(['systemctl', 'show', '-p', 'MainPID', '-p', 'WorkingDirectory', unit], capture_output=True, text=True)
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


def files_down(standing=()):
    """A player who lacks a map gets it from the game itself, on its file port: does it answer? Asked from this machine, so a
    firewall in front of the server is not seen."""
    found = {}
    for unit in GAMES:
        key = 'files:' + unit
        if not exists(unit) or not active(unit):
            if key in standing:
                found[key] = 'the file port of %s is not checked: its game is not running' % unit
            continue
        where = file_port(unit)
        for wait in (RESTART_WAIT, 0) if where else ():
            try:
                socket.create_connection(where, timeout=5).close()
                break
            except OSError as e:
                why = str(e)[:80]
                time.sleep(wait)
        else:
            if where:
                found[key] = ('%s does not send maps: TCP port %d does not answer (%s); a player who lacks a map cannot '
                              'join' % (unit, where[1], why))
    return found


def stale(database, minutes, standing=()):
    found = {}
    for unit, sid in GAMES.items():
        if not exists(unit) or not active(unit):
            # not measured while the game is down or gone: an alarm that stands is not over until fresh data comes
            if 'data:%d' % sid in standing:
                found['data:%d' % sid] = 'the statistics of server %d (%s) are not checked: its game is not running' % (
                    sid, unit)
            continue
        sql = 'SELECT TIMESTAMPDIFF(MINUTE, updated_at, NOW()) FROM zs_server WHERE server_id = %d' % sid
        r = subprocess.run(['mysql', '--batch', '--skip-column-names', '-e', sql, database], capture_output=True, text=True)
        age = r.stdout.strip()
        if r.returncode != 0:
            found['data:%d' % sid] = 'the statistics of server %d (%s) cannot be read: %s' % (
                sid, unit, (r.stderr.strip() or 'mysql exit %d' % r.returncode)[:120])
        elif not age.lstrip('-').isdigit():
            found['data:%d' % sid] = 'the statistics of server %d (%s) never reached the database' % (sid, unit)
        elif int(age) > minutes:
            found['data:%d' % sid] = 'the statistics of server %d (%s) last reached the database %s min ago' % (
                sid, unit, age)
    return found


def antifake(database, minutes, standing=()):
    """The AntiFake worker's index moves (every pass writes afx_state.beat) and the archive of visits is not paused.
    Measured only while the worker's unit is installed and runs; an alarm that stands stays until it can be checked."""
    found = {}
    if not exists(AF_UNIT) or not active(AF_UNIT):
        for key in ('antifake:index', 'antifake:archive'):
            if key in standing:
                found[key] = 'the AntiFake index and archive are not checked: %s is not running' % AF_UNIT
        return found
    sql = ("SELECT IFNULL((SELECT UNIX_TIMESTAMP() - value FROM afx_state WHERE name = 'beat'), -1), "
           "IFNULL((SELECT GROUP_CONCAT(name ORDER BY name) FROM afa_state WHERE name LIKE 'pause!_%' ESCAPE '!' AND value = 1), '')")
    r = subprocess.run(['mysql', '--batch', '--skip-column-names', '-e', sql, database], capture_output=True, text=True)
    row = r.stdout.rstrip('\r\n').split('\t')
    if r.returncode != 0 or len(row) != 2 or not row[0].lstrip('-').isdigit():
        found['antifake:index'] = 'the AntiFake index cannot be read: %s' % (
            r.stderr.strip() or 'mysql exit %d' % r.returncode)[:120]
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
    """The file of the fight log's table (7.12.0) against share x the sum of the servers' MaxSizeMB. The library keeps
    its own count of the log under 70% of the limit and InnoDB reuses the space of the fights it deletes, so a file
    above 1.5 x the limit means the trimming does not work, or the free space of the file needs OPTIMIZE TABLE. The
    file itself (root reads the data directory), else the database's own count of the table. Nothing is measured
    while no server has the log on or any fight in it (no zs_fight_state, or every row Enabled 0 and no fights)."""
    def ask(sql):
        r = subprocess.run(['mysql', '--batch', '--skip-column-names', '-e', sql, database], capture_output=True, text=True)
        row = r.stdout.rstrip('\r\n').split('\t')
        return row if r.returncode == 0 else (r.stderr.strip() or 'mysql exit %d' % r.returncode)[:120]
    first = ask("SELECT @@datadir, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() "
                "AND table_name = 'zs_fight_state'), IFNULL((SELECT data_length + index_length + data_free FROM "
                "information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'zs_fights'), -1)")
    if isinstance(first, str) or len(first) != 3 or not first[1].isdigit() or not first[2].lstrip('-').isdigit():
        return {'fightlog:size': 'the size of the fight log cannot be read: %s' % (first if isinstance(first, str) else 'no answer')}
    if first[1] == '0' or first[2] == '-1':
        return {}  # no fight log in this database
    limit = ask('SELECT IFNULL(SUM(limit_mb), 0) FROM zs_fight_state WHERE enabled = 1 OR fights > 0')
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
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'ZitroStats-Monitor/7.0'})
        with urllib.request.urlopen(req, timeout=15) as resp:
            if resp.status == 200:
                return {}
            return {'site': '%s answered %d' % (url, resp.status)}
    except Exception as e:  # any failure is the alarm itself
        return {'site': '%s does not answer: %s' % (url, e)}


def pack_down(url, standing=()):
    """The archive server answers its health check (only while its unit runs: a stopped one is a unit alarm)."""
    if not exists(PACK_UNIT) or not active(PACK_UNIT):
        # an alarm from before the unit stopped or went away stays until the archive server answers again
        if 'pack' in standing:
            return {'pack': 'the archive server (%s) is not checked: %s is not running' % (url, PACK_UNIT)}
        return {}
    try:
        with urllib.request.urlopen(url, timeout=10) as resp:
            if resp.status == 200 and resp.read(8) == b'ok\n':
                return {}
            return {'pack': 'the archive server (%s) answered %d' % (url, resp.status)}
    except Exception as e:  # any failure is the alarm itself
        return {'pack': 'the archive server (%s) does not answer: %s' % (url, e)}


def mail(subject, body, dry):
    text = 'To: root\nSubject: %s\nContent-Type: text/plain; charset=utf-8\n\n%s\n' % (subject, body)
    if dry:
        print(text)
        return True
    r = subprocess.run(['/usr/sbin/sendmail', '-t', '-oi'], input=text, text=True)
    return r.returncode == 0


def read_state(path, dry_run):
    """The alarms that stand ({key: time of the last mail}) and '' - or {} and why the file could not be used. A file
    that is not whole (a restore cut short) or not of that shape is kept aside as <name>.broken-<time>."""
    if not path.is_file():
        return {}, ''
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


def main():
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument('--disk', type=float, default=90)
    ap.add_argument('--units', default=None, help='the units that must run (default: those of %s that are installed)'
                    % DEFAULT_UNITS)
    ap.add_argument('--site', default='')
    ap.add_argument('--pack-url', default='http://127.0.0.1:8093/health')
    ap.add_argument('--database', default='soldat_stats')
    ap.add_argument('--stale', type=int, default=15)
    ap.add_argument('--af-database', default='soldat_antifake')
    ap.add_argument('--af-stale', type=int, default=10)
    ap.add_argument('--fight-share', type=float, default=1.5)
    ap.add_argument('--repeat', type=float, default=12)
    ap.add_argument('--state', default='/var/lib/zitrostats-monitor/state.json')
    ap.add_argument('--dry-run', action='store_true')
    a = ap.parse_args()
    host = os.uname().nodename
    state_file = Path(a.state)
    state, broken = read_state(state_file, a.dry_run)
    problems = disks(a.disk)
    if broken:
        # the alarms that stood are not known: none is said to be over, the checks still run and the file is kept
        problems['monitor:state'] = broken
    required = a.units is not None
    for unit in [u.strip() for u in (a.units if required else DEFAULT_UNITS).split(',') if u.strip()]:
        key = 'unit:' + unit
        if exists(unit):
            if not active(unit):
                problems[key] = '%s is not running' % unit
        elif required or key in state:
            # named in --units, or down before it went away: the alarm stays until the unit runs again
            problems[key] = '%s is not installed' % unit
    if a.site:
        problems.update(site_down(a.site))
    problems.update(pack_down(a.pack_url, state))
    problems.update(files_down(state))
    problems.update(stale(a.database, a.stale, state))
    problems.update(antifake(a.af_database, a.af_stale, state))
    problems.update(fightlog(a.database, a.fight_share))
    now = int(time.time())
    due = {k: v for k, v in problems.items() if now - state.get(k, 0) >= a.repeat * 3600}
    cleared = [k for k in state if k not in problems]
    if due and mail('[%s] alarm: %s' % (host, '; '.join(due.values())[:180]),
                    'Problems now:\n' + '\n'.join('- ' + v for v in problems.values()), a.dry_run):
        for k in due:
            state[k] = now
    if cleared and mail('[%s] cleared: %s' % (host, ', '.join(cleared)[:180]),
                        'These alarms are over: ' + ', '.join(cleared) + (
                            '\nStill wrong:\n' + '\n'.join('- ' + v for v in problems.values()) if problems else ''), a.dry_run):
        for k in cleared:
            state.pop(k, None)
    print('ok' if not problems else 'problems: ' + '; '.join(problems.values()))
    if not a.dry_run:
        state_file.parent.mkdir(parents=True, exist_ok=True)
        tmp = state_file.with_suffix('.tmp')
        tmp.write_text(json.dumps(state), encoding='utf-8')
        tmp.replace(state_file)
    return 0


if __name__ == '__main__':
    sys.exit(main())
