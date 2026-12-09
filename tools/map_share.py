"""Shared map files (7.5.2): the servers of one machine whose map files the admin made "Shared" (Admin -> Servers) keep
each identical map file once on the disk. A worker changes only the files of its own game: a file that the lead server
(the lowest ID of the shared ones) has at the same path with the same contents becomes a hard link to the lead's file.
A map installed here from a package is linked to an identical file of another shared server instead of copied
(Worker.apply).

7.5.4: the folders of the lead hold every file of the shared servers. A file another shared server has and the lead
has not at that path, in any letters (a map of a package approved there, a file copied there), comes into the lead's
folder as a link to it, so a copy of the lead's folders is a copy of all of them. It works by itself: while nothing
runs, a shared server looks every minute whether files came or went in its folders or in those of the shared servers
it links with since its last task began, and then starts a linking (a member links its identical files, the lead
takes in the files it lacks); a server whose setting changed does it at the next look. A file deleted on a member
stays deleted there; one deleted on the lead while a member still has it comes back to the lead. A stop from the panel
pauses this until the next linking from the panel.

The website asks with jobs of the action 'share': op 'set' (which servers share, by their IDs), 'check' (counts what is
identical, changes nothing), 'link' and 'stop'. A check or a linking runs a little at every pass of the worker's loop;
its progress and result are in share.json of the exchange directory, which the website reads. worker.json beside it
says which game this worker serves: the other workers check it before they link to that game."""
import bisect
import copy
import errno
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import stat
import tempfile
import time
import zlib

from map_assets import FOLDERS, FORMATS, component, file_hash

VERSION = '7.5.4'
SID = re.compile('[1-9][0-9]{0,8}')
# 7.5.4: while nothing runs, a shared server looks this often whether files came or went in the folders of the shared
# servers; a change starts a linking by itself
AUTO_EVERY = 60
# the names a pass of the lead's taking in looks at, at most (it reads no file: lstat and, for a missing one, a link)
ADOPT_NAMES = 4000
# the lead takes in a file only once it has not changed for this many seconds (an upload going on waits for a later run)
FRESH = 120
# a pass of the worker's loop gives a running task about this much time and reads at most this much (the disk is the
# database's too): the chat of the website and the edits of the rotation wait a pass, not the whole linking
STEP = 1.2
READ_BUDGET = 64 * 1024 * 1024
SAVE_EVERY = 10
# a check or a linking that asks right after the end of another waits in the inbox for this many seconds
COOLDOWN = 30
# while nothing runs, the other shared servers are checked again this often (a worker started after the setting)
PEERS_EVERY = 60
REASONS = 20
CHUNK = 1 << 20
PREFIX = '.zs-link-'
# errors after which no other file can be linked either: the task stops
FATAL = {errno.EXDEV, errno.EROFS, errno.ENOSPC} | ({errno.EDQUOT} if hasattr(errno, 'EDQUOT') else set())


class Later(Exception):
    """The job stays in the inbox for a later pass of the worker (map_rotation.Worker.jobs)."""


def require(ok, message):
    if not ok:
        raise ValueError(message)


def own_uid():
    """The user of this worker; None where the files have no owner to compare (Windows)."""
    return os.geteuid() if hasattr(os, 'geteuid') else None


def save(path, obj):
    data = json.dumps(obj, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
    fd, name = tempfile.mkstemp(dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.chmod(name, 0o640)
        os.replace(name, path)
    finally:
        Path(name).unlink(missing_ok=True)


def version_ok(value):
    try:
        return tuple(int(x) for x in str(value).split('.')[:3]) >= (7, 5, 2)
    except ValueError:
        return False


def wanted(folder, name):
    """A file the rotation keeps in that folder (the filters of map_assets.files_at)."""
    if name.startswith(PREFIX) or not component(name):
        return False
    ext = os.path.splitext(name)[1].lower()
    return ext == '.pms' if folder == 'maps' else ext in FORMATS


def real_dir(path):
    """A folder reached without a symbolic link anywhere on the way (map_assets.files_at keeps only those): a link to
    another folder would make a task change files outside the game."""
    try:
        return path.is_dir() and not path.is_symlink() and path.resolve() == path
    except OSError:
        return False


def folder_stamps(root):
    """7.5.4: the folders of a game as they are now, by the names of the files the rotation keeps there (a file that came
    or went); the times of a folder would change with every temporary file of an installation."""
    out = []
    for folder in FOLDERS:
        base = root / folder
        try:
            st = os.lstat(base)
            names = sorted(n for n in os.listdir(base) if wanted(folder, n)) if stat.S_ISDIR(st.st_mode) else []
        except OSError:
            out.append(None)
            continue
        out.append([st.st_ino, len(names), zlib.crc32('\0'.join(names).encode('utf-8', 'surrogateescape'))])
    return out


def stamp_of(job, key):
    """A time the website put in a job (milliseconds), or None."""
    value = job.get(key)
    return value if isinstance(value, int) and not isinstance(value, bool) and value >= 0 else None


def blocks(st):
    """The space a file takes on the disk."""
    n = getattr(st, 'st_blocks', None)
    return st.st_size if n is None else n * 512


def same_file(a, b):
    return (a.st_dev, a.st_ino) == (b.st_dev, b.st_ino)


def reason(exc):
    code = errno.errorcode.get(exc.errno, '') if isinstance(exc, OSError) and exc.errno else ''
    text = exc.strerror if isinstance(exc, OSError) and exc.strerror else str(exc)
    return (text + (' (' + code + ')' if code else ''))[:200]


def drop(fd):
    """The file read for a comparison leaves the page cache (the database keeps its memory)."""
    if hasattr(os, 'posix_fadvise'):
        try:
            os.posix_fadvise(fd, 0, 0, os.POSIX_FADV_DONTNEED)
        except OSError:
            pass


def write_identity(worker):
    """worker.json of the exchange directory, written once the worker holds its lock (a second worker started by mistake
    with another game fails on the lock before it writes): the other workers check it before they link to this game,
    and the website before it offers the setting."""
    name = worker.state.name
    save(worker.state / 'worker.json', dict(game=str(worker.root), sid=int(name) if SID.fullmatch(name) else None,
         version=VERSION, actions=['share'], uid=own_uid(), dev=os.stat(worker.root).st_dev, started=int(time.time())))


class Share:
    def __init__(self, worker):
        self.worker = worker
        self.path = worker.state / 'share.json'
        try:
            data = json.loads(self.path.read_text(encoding='utf-8'))
        except (OSError, ValueError):
            data = None
        self.data = data if isinstance(data, dict) else {}
        self.names = None      # (folder index, its sorted names) of the folder the task is in
        self.equal = {}        # the stamps of pairs found identical: a linking after a check does not read them again
        self.saved = 0.0
        self.rebuild = False   # the worker rebuilds its catalog once, when a linking ends
        self.dirty = False     # share.json could not be saved (a full disk): the next pass tries again
        self.peers_at = 0.0
        # 7.5.4: when this worker looks next whether the folders changed (the folders when the last task began are in
        # share.json as 'seen'), and the names the lead's task looks at: ((server, folder), their names, that game, the
        # names of this folder here by their casefold)
        self.auto_due = time.monotonic() + AUTO_EVERY
        self.lead_names = None

    # -- the state

    def task(self):
        t = self.data.get('task')
        return t if isinstance(t, dict) else None

    def running(self):
        t = self.task()
        return bool(t and t.get('status') == 'running')

    def linking(self):
        t = self.task()
        return bool(t and t.get('status') == 'running' and t.get('op') == 'link')

    def take_rebuild(self):
        rebuild, self.rebuild = self.rebuild, False
        return rebuild

    def store(self):
        self.data['updated'] = int(time.time())
        save(self.path, self.data)
        self.saved = time.monotonic()
        self.dirty = False

    def flush(self):
        """store() for a state already in force: an error of the disk (full, quota) does not stop the worker, the next
        pass saves it."""
        try:
            self.store()
            return True
        except OSError:
            self.dirty = True
            return False

    def own_sid(self):
        name = self.worker.state.name
        require(SID.fullmatch(name) is not None, 'The exchange directory of this server is not named by its server ID')
        return int(name)

    def owner_ok(self, st):
        uid = own_uid()
        return uid is None or st.st_uid == uid

    def peer(self, sid):
        """The game of another shared server, once its exchange directory, its worker.json and its game passed the checks;
        ValueError says why not. The website names servers only by their IDs: the paths come from the workers."""
        require(isinstance(sid, int) and not isinstance(sid, bool) and SID.fullmatch(str(sid)) is not None, 'Invalid server ID')
        require(sid != self.own_sid(), 'Server %d is this server' % sid)
        folder = self.worker.state.parent / str(sid)
        try:
            st = os.lstat(folder)
        except FileNotFoundError:
            raise ValueError('Server %d has no exchange directory beside this one' % sid) from None
        require(stat.S_ISDIR(st.st_mode) and self.owner_ok(st), 'The exchange directory of server %d is not a directory of this user' % sid)
        info_path = folder / 'worker.json'
        try:
            ist = os.lstat(info_path)
        except FileNotFoundError:
            raise ValueError('The rotation worker of server %d has not started yet (no worker.json)' % sid) from None
        require(stat.S_ISREG(ist.st_mode) and ist.st_size <= 65536 and self.owner_ok(ist), 'worker.json of server %d is not a file of this user' % sid)
        try:
            info = json.loads(info_path.read_text(encoding='utf-8'))
        except ValueError:
            info = None
        require(isinstance(info, dict) and version_ok(info.get('version')), 'The rotation worker of server %d needs version 7.5.2' % sid)
        require(info.get('sid') == sid, 'worker.json of server %d names another server' % sid)
        game = Path(str(info.get('game', '')))
        require(game.is_absolute() and (game / 'scripts' / 'ZitroStats-Core').is_dir(), 'The game of server %d was not found' % sid)
        gst, own = os.stat(game), os.stat(self.worker.root)
        require(not same_file(gst, own), 'Server %d has the game of this server' % sid)
        require(gst.st_dev == own.st_dev, 'The game of server %d is on another file system' % sid)
        require(self.owner_ok(gst), 'The game of server %d belongs to another user' % sid)
        return game

    # -- the jobs of the website

    def job(self, job):
        op = job.get('op')
        if op == 'set':
            return self.set(job)
        if op in ('check', 'link'):
            return self.start(op, job)
        if op == 'stop':
            return self.stop('Stopped from the panel', job)
        raise ValueError('Invalid share operation')

    def check_peers(self, shared, own):
        """The checks of the other shared servers: ({ID: ok and its game, or the problem}, the problems)."""
        peers, problems = {}, []
        for sid in shared:
            if sid == own:
                continue
            try:
                peers[str(sid)] = dict(ok=True, game=str(self.peer(sid)))
            except (ValueError, OSError) as exc:
                peers[str(sid)] = dict(ok=False, problem=reason(exc))
                problems.append(reason(exc))
        return peers, problems

    def set(self, job):
        shared, lead, rev = job.get('shared'), job.get('lead'), stamp_of(job, 'rev')
        require(isinstance(shared, list) and len(shared) <= 64
                and all(isinstance(s, int) and not isinstance(s, bool) and SID.fullmatch(str(s)) for s in shared), 'Invalid list of servers')
        require(job.get('rev') is None or rev is not None, 'Invalid revision of the setting')
        # the website numbers its settings: one that reaches this worker after a newer one (two admins saving at once)
        # is left out
        if rev is not None and rev < (stamp_of(self.data, 'rev') or 0):
            return dict(message='An older setting than the one in force: left out')
        shared = sorted(set(shared))
        own = self.own_sid()
        if own not in shared or len(shared) < 2:
            shared, lead, role = [], None, 'own'
        else:
            require(lead == shared[0], 'The lead is the shared server with the lowest ID')
            role = 'lead' if lead == own else 'member'
        peers, problems = self.check_peers(shared, own)
        before = copy.deepcopy(self.data)
        # a member's task goes on while its lead stays; the lead's task ends with any change of the shared servers
        if self.running() and (role != self.task().get('role', 'member') or lead != self.data.get('lead')
                               or (role == 'lead' and shared != self.data.get('shared'))):
            self.end('stopped', 'The setting changed')
        changed = (role, lead, shared) != (self.data.get('role'), self.data.get('lead'), self.data.get('shared'))
        self.data.update(version=VERSION, sid=own, shared=shared, lead=lead, role=role, peers=peers, problems=problems,
                         set_at=int(time.time()), rev=rev if rev is not None else self.data.get('rev'))
        if changed:
            # 7.5.4: a new setting links at the next look, whatever the folders did
            self.data['seen'] = None
        try:
            self.store()
        except OSError:
            # not in force: the website shows the error and the admin saves again
            self.data = before
            self.names = None
            raise
        self.peers_at = time.monotonic()
        if role == 'own':
            return dict(message='Own map files')
        note = 'The lead of the shared map files' if role == 'lead' else 'Shared map files, linked to the files of server %d' % lead
        return dict(message=note + ''.join('; ' + p for p in problems))

    def games(self):
        """The games a task of this server works with, as [(server ID, game)]: the lead's for a member (ValueError when
        it cannot be read), for the lead those of the other shared servers that can be read now."""
        own, lead = self.own_sid(), self.data.get('lead')
        if self.data.get('role') == 'member':
            return [(lead, self.peer(lead))]
        games = []
        for sid in sorted(s for s in (self.data.get('shared') or []) if s != own):
            try:
                games.append((sid, self.peer(sid)))
            except (ValueError, OSError):
                pass
        return games

    def stamps_of(self, games):
        """The folders of this game and of those games, as folder_stamps sees them."""
        seen = {'own': folder_stamps(self.worker.root)}
        for sid, game in games:
            seen[str(sid)] = folder_stamps(game)
        return seen

    def start(self, op, job=None, auto=False):
        """A check or a linking (7.5.4: on the lead too, which takes in the files it lacks); auto: started by itself."""
        job = job or {}
        role = self.data.get('role')
        require(role in ('lead', 'member'), 'The map files of this server are not shared')
        # a check or a linking the admin queued before pressing Stop does not start after it (it may have waited in the
        # inbox for the pause while the stop was answered)
        queued, stopped = stamp_of(job, 'queued_ms'), stamp_of(self.data, 'stopped_ms')
        if queued is not None and stopped is not None and queued <= stopped:
            return dict(message='Stopped from the panel before it started')
        # the website names the lead it shows: a worker with an older setting does not act on it
        if job.get('lead') is not None:
            require(job.get('lead') == self.data.get('lead'),
                    'This worker has another lead server than the website shows: save the setting of the map files again')
        require(not self.running(), 'A check or a linking of the map files runs already')
        t = self.task()
        if t and isinstance(t.get('finished'), int) and time.time() - t['finished'] < COOLDOWN:
            raise Later('Waiting for the pause between two tasks')
        games = self.games()
        require(games, 'No other shared server can be read yet')
        # the folders as they are before the task: a file that comes or goes while it runs starts another one
        seen = self.stamps_of(games)
        task = dict(op=op, status='running', role=role, lead=self.data['lead'], peers=[sid for sid, _ in games], peer=0,
                    auto=auto, started=int(time.time()), finished=None, folder=0, after='', done=0, total=0, same=0,
                    same_bytes=0, linked_before=0, linked=0, freed=0, conflicts=0, only=0, adopted=0, missing=0, have=0, case=0,
                    fresh=0, skipped=0, names=0, errors=0, reasons=[], message='',
                    free_before=shutil.disk_usage(self.worker.root).free, free_after=None)
        before = copy.deepcopy(self.data)
        self.data['task'] = task
        self.data['seen'] = seen
        if op == 'link' and not auto:
            self.data.pop('auto_paused', None)
        self.names = self.lead_names = None
        failure = None
        try:
            self.clean()
            try:
                for _, game in games:
                    self.probe(game)
            except OSError as exc:
                failure = 'Files cannot be linked here: ' + reason(exc)
            if failure is None and role == 'lead':
                task['total'] = sum(len(self.listing_at(game / folder, folder)[0]) for _, game in games for folder in FOLDERS)
            elif failure is None:
                task['total'] = sum(len(self.listing(i)[0]) for i in range(len(FOLDERS)))
        except OSError as exc:
            failure = reason(exc)
        if failure is not None:
            self.end('failed', failure)
            self.flush()
            return dict(message=task['message'])
        try:
            self.store()
        except OSError:
            # a task the website cannot see does not run: the admin starts it again
            self.data = before
            self.names = self.lead_names = None
            raise
        what = 'Checking' if op == 'check' else 'Linking'
        if role == 'lead':
            return dict(message='%s the files of the other shared servers: %d files' % (what, task['total']))
        return dict(message='%s the map files: %d files' % (what, task['total']))

    def stop(self, message, job=None):
        """A stop from the panel; 7.5.4: it pauses the automatic linking too, until the next linking from the panel."""
        at = stamp_of(job or {}, 'queued_ms')
        if at is not None:
            self.data['stopped_ms'] = max(at, stamp_of(self.data, 'stopped_ms') or 0)
        self.data['auto_paused'] = True
        if not self.running():
            self.flush()
            return dict(message='Nothing runs')
        self.end('stopped', message)
        self.flush()
        return dict(message='Stopped')

    def end(self, status, message=''):
        t = self.task()
        if not t:
            return
        t.update(status=status, message=message[:240], finished=int(time.time()))
        try:
            t['free_after'] = shutil.disk_usage(self.worker.root).free
        except OSError:
            pass
        # 7.5.4: only a linking that changed files here rebuilds the catalog (one started by itself often finds nothing)
        if t.get('op') == 'link' and (t.get('linked') or t.get('adopted')):
            self.rebuild = True
        if t.get('fresh'):
            # files too new to take in: the next look runs again
            self.data['seen'] = None
        self.names = self.lead_names = None

    # -- the task

    def listing(self, index):
        """The sorted names of a folder of this game that the task looks at, and how many names were left out as not
        UTF-8 (the website could not name them)."""
        return self.listing_at(self.worker.root / FOLDERS[index], FOLDERS[index])

    @staticmethod
    def listing_at(base, folder):
        """listing() of the folder base of any game (7.5.4: the lead lists the folders of the other shared servers)."""
        if not real_dir(base):
            return [], 0
        names, bad = [], 0
        for name in os.listdir(base):
            try:
                name.encode('utf-8')
            except UnicodeEncodeError:
                bad += 1
                continue
            if wanted(folder, name):
                names.append(name)
        names.sort()
        return names, bad

    def clean(self):
        """Temporary links left by a worker that stopped in the middle (only this worker writes them in its game)."""
        for folder in FOLDERS:
            base = self.worker.root / folder
            if not real_dir(base):
                continue
            for name in os.listdir(base):
                if name.startswith(PREFIX):
                    try:
                        if not stat.S_ISDIR(os.lstat(base / name).st_mode):
                            os.unlink(base / name)
                    except OSError:
                        pass

    def probe(self, game):
        """A link of one file of the other game (the lead's for a member, 7.5.4: each other shared server's for the lead)
        into each folder of this game, removed at once: the same file system and the rights to link (a check says so
        before anyone counts on its numbers). The sample is a file of this user, as the task links only those: Linux
        (fs.protected_hardlinks) refuses a link to a file of another user, which the task leaves alone anyway."""
        for folder in FOLDERS:
            base, other = self.worker.root / folder, game / folder
            if not real_dir(base) or not real_dir(other):
                continue
            sample = None
            with os.scandir(other) as entries:
                for entry in entries:
                    if not wanted(folder, entry.name) or not entry.is_file(follow_symlinks=False):
                        continue
                    try:
                        est = os.lstat(entry.path)
                    except OSError:
                        continue
                    if est.st_size > 0 and self.owner_ok(est):
                        sample = Path(entry.path)
                        break
            if sample is None:
                continue
            tmp = base / (PREFIX + 'probe-' + secrets.token_hex(6))
            os.link(sample, tmp)
            os.unlink(tmp)

    def step(self, seconds=STEP):
        """A part of the running check or linking, at a pass of the worker's loop; False when none runs. An error of one
        file is counted; an error after which nothing can be linked, or anything unexpected, ends the task and the worker
        goes on (a task that failed does not start again by itself)."""
        if self.dirty:
            self.flush()
        if not self.running():
            self.refresh_peers()
            self.auto()
            return False
        t = self.task()
        try:
            if self.data.get('role') != t.get('role', 'member') or t.get('lead') != self.data.get('lead'):
                self.end('stopped', 'The setting changed')
            elif t.get('role') == 'lead':
                self.adopt(t, seconds)
            else:
                lead = self.peer(t['lead'])
                deadline = time.monotonic() + seconds
                budget = READ_BUDGET
                while time.monotonic() < deadline and budget > 0:
                    if t['folder'] >= len(FOLDERS):
                        self.end('done')
                        break
                    if self.names is None or self.names[0] != t['folder']:
                        names, bad = self.listing(t['folder'])
                        if t['after'] == '':
                            t['names'] += bad
                        other = lead / FOLDERS[t['folder']]
                        if os.path.lexists(other) and not real_dir(other):
                            # the lead's folder is reached through a symbolic link: none of its files is linked to
                            rest = len(names) - bisect.bisect_right(names, t['after'])
                            t['done'] += rest
                            t['skipped'] += rest
                            t['folder'] += 1
                            t['after'] = ''
                            self.names = None
                            continue
                        self.names = (t['folder'], names)
                    names = self.names[1]
                    i = bisect.bisect_right(names, t['after'])
                    if i >= len(names):
                        t['folder'] += 1
                        t['after'] = ''
                        self.names = None
                        continue
                    t['after'] = names[i]
                    t['done'] += 1
                    budget -= self.one(FOLDERS[t['folder']], names[i], lead, t)
        except Exception as exc:
            self.end('failed', reason(exc))
        if not self.running() or time.monotonic() - self.saved >= SAVE_EVERY:
            self.flush()
        return True

    def refresh_peers(self):
        """While nothing runs, the other shared servers are checked again now and then (a worker that started after the
        setting, or stopped since): the card shows what holds now."""
        if self.data.get('role') not in ('lead', 'member') or time.monotonic() - self.peers_at < PEERS_EVERY:
            return
        self.peers_at = time.monotonic()
        try:
            peers, problems = self.check_peers(self.data.get('shared') or [], self.own_sid())
        except (ValueError, OSError):
            return
        if peers != self.data.get('peers') or problems != self.data.get('problems'):
            self.data.update(peers=peers, problems=problems)
            self.flush()

    def auto(self):
        """7.5.4: a linking that starts by itself, while nothing runs. Every AUTO_EVERY seconds this worker looks whether
        files came or went in its folders or in those of the shared servers it links with since its last task began, or
        whether its setting changed since. A stop from the panel pauses it until the next linking from the panel; a task
        that failed waits for such a change."""
        if self.data.get('role') not in ('lead', 'member') or time.monotonic() < self.auto_due:
            return
        self.auto_due = time.monotonic() + AUTO_EVERY
        t = self.task()
        if self.data.get('auto_paused') or (t and isinstance(t.get('finished'), int) and time.time() - t['finished'] < COOLDOWN):
            return
        try:
            games = self.games()
            if games and self.stamps_of(games) != self.data.get('seen'):
                self.start('link', auto=True)
        except (ValueError, OSError, Later):
            pass

    def one(self, folder, name, lead, t):
        """Compares one file of this game with the lead's file of the same path, and links it when the task links;
        returns the bytes read. Only the exact path counts (a name in other letters is another file)."""
        own, other = self.worker.root / folder / name, lead / folder / name
        try:
            ost = os.lstat(own)
            if not stat.S_ISREG(ost.st_mode) or ost.st_size == 0 or not self.owner_ok(ost):
                t['skipped'] += 1
                return 0
            try:
                lst = os.lstat(other)
            except FileNotFoundError:
                t['only'] += 1
                return 0
            if not stat.S_ISREG(lst.st_mode) or not self.owner_ok(lst) or lst.st_dev != ost.st_dev:
                t['skipped'] += 1
                return 0
            if same_file(lst, ost):
                t['linked_before'] += 1
                return 0
            if lst.st_size != ost.st_size:
                t['conflicts'] += 1
                return 0
            read, equal, lfst = self.compare(own, ost, other, lst)
            if equal is None:
                t['skipped'] += 1
            elif not equal:
                t['conflicts'] += 1
            elif t['op'] == 'check':
                t['same'] += 1
                if ost.st_nlink == 1:
                    t['same_bytes'] += blocks(ost)
            else:
                freed = self.link(own, ost, other, lfst)
                if freed is None:
                    t['skipped'] += 1
                else:
                    t['linked'] += 1
                    t['freed'] += freed
            return read
        except OSError as exc:
            if exc.errno in FATAL:
                raise
            t['errors'] += 1
            if len(t['reasons']) < REASONS:
                t['reasons'].append((folder + '/' + name + ': ' + reason(exc))[:200])
            return 0

    def compare(self, own, ost, other, lst):
        """(bytes read, True or False: the same contents, None: a file changed since its stat, the lead's fstat). Both
        files are read from descriptors opened on what was looked at."""
        flags = os.O_RDONLY | getattr(os, 'O_BINARY', 0) | getattr(os, 'O_NOFOLLOW', 0)
        lfd = os.open(other, flags)
        try:
            lfst = os.fstat(lfd)
            if not same_file(lfst, lst) or lfst.st_size != lst.st_size or lfst.st_mtime_ns != lst.st_mtime_ns:
                return 0, None, lfst
            key = (ost.st_dev, ost.st_ino, ost.st_size, ost.st_mtime_ns, ost.st_ctime_ns, lfst.st_dev, lfst.st_ino, lfst.st_mtime_ns,
                   lfst.st_ctime_ns)
            if key in self.equal:
                return 0, True, lfst
            ofd = os.open(own, flags)
            try:
                ofst = os.fstat(ofd)
                if not same_file(ofst, ost) or ofst.st_size != ost.st_size or ofst.st_mtime_ns != ost.st_mtime_ns:
                    return 0, None, lfst
                read, equal = 0, True
                with os.fdopen(ofd, 'rb', closefd=False) as a, os.fdopen(lfd, 'rb', closefd=False) as b:
                    while True:
                        x, y = a.read(CHUNK), b.read(CHUNK)
                        read += len(x) + len(y)
                        if x != y:
                            equal = False
                            break
                        if not x:
                            break
                drop(ofd)
                drop(lfd)
            finally:
                # closed before a linking replaces it (Windows refuses to replace an open file)
                os.close(ofd)
        finally:
            os.close(lfd)
        if equal:
            if len(self.equal) >= 200000:
                self.equal.clear()
            self.equal[key] = True
        return read, equal, lfst

    def link(self, own, ost, other, lfst):
        """Replaces own (as it was at ost) with a hard link to other (as it was compared, lfst): the bytes freed, or None
        when one of the two changed meanwhile (nothing is replaced then)."""
        tmp = None
        for _ in range(4):
            candidate = own.parent / (PREFIX + secrets.token_hex(8))
            try:
                os.link(other, candidate)
            except FileExistsError:
                continue
            tmp = candidate
            break
        if tmp is None:
            raise OSError(errno.EEXIST, 'No free temporary name')
        try:
            st = os.lstat(tmp)
            if not same_file(st, lfst) or st.st_size != lfst.st_size or st.st_mtime_ns != lfst.st_mtime_ns:
                return None
            now = os.lstat(own)
            if (now.st_dev, now.st_ino, now.st_size, now.st_mtime_ns, now.st_ctime_ns) != (ost.st_dev, ost.st_ino, ost.st_size, ost.st_mtime_ns, ost.st_ctime_ns):
                return None
            # a file anybody of the group may write would change on every server at once: only its owner writes it now
            mode = stat.S_IMODE(st.st_mode)
            if os.name != 'nt' and mode & 0o022:
                os.chmod(tmp, mode & ~0o022)
            freed = blocks(now) if now.st_nlink == 1 else 0
            os.replace(tmp, own)
            tmp = None
            return freed
        finally:
            if tmp is not None:
                try:
                    os.unlink(tmp)
                except FileNotFoundError:
                    pass

    # -- the lead's task (7.5.4)

    @staticmethod
    def note(t, text):
        t['errors'] += 1
        if len(t['reasons']) < REASONS:
            t['reasons'].append(text[:200])

    def adopt(self, t, seconds):
        """A part of the lead's check or linking: the files of the other shared servers (t['peers'], in their order)
        that this game lacks at their paths, in any letters, come in as hard links to them (take). A file this game has
        at that path stays as it is, whatever its contents (the other server's own task counts it)."""
        deadline = time.monotonic() + seconds
        left = ADOPT_NAMES
        while time.monotonic() < deadline and left > 0:
            if t['peer'] >= len(t['peers']):
                self.end('done')
                return
            if t['folder'] >= len(FOLDERS):
                t['peer'] += 1
                t['folder'] = 0
                t['after'] = ''
                self.lead_names = None
                continue
            key = (t['peer'], t['folder'])
            if self.lead_names is None or self.lead_names[0] != key:
                sid, folder = t['peers'][t['peer']], FOLDERS[t['folder']]
                try:
                    game = self.peer(sid)
                except (ValueError, OSError) as exc:
                    # a server that cannot be read any more (its worker went, its setting changed): the rest of its files
                    # waits for the next run
                    self.note(t, '#%d: %s' % (sid, reason(exc)))
                    t['peer'] += 1
                    t['folder'] = 0
                    t['after'] = ''
                    self.lead_names = None
                    continue
                names, bad = self.listing_at(game / folder, folder)
                if t['after'] == '':
                    t['names'] += bad
                own = self.worker.root / folder
                if not real_dir(own):
                    # this game has no such folder, or reaches it through a symbolic link: nothing comes in there
                    rest = len(names) - bisect.bisect_right(names, t['after'])
                    t['done'] += rest
                    t['skipped'] += rest
                    t['folder'] += 1
                    t['after'] = ''
                    self.lead_names = None
                    continue
                self.lead_names = (key, names, game, {n.casefold(): n for n in os.listdir(own)})
            _, names, game, here = self.lead_names
            i = bisect.bisect_right(names, t['after'])
            if i >= len(names):
                t['folder'] += 1
                t['after'] = ''
                self.lead_names = None
                continue
            t['after'] = names[i]
            t['done'] += 1
            left -= 1
            self.take(FOLDERS[t['folder']], names[i], game, here, t)

    def take(self, folder, name, game, here, t):
        """One file of another shared server for the lead's task: here already ('have'), here in other letters ('case',
        it stays out: Soldat would find either of the two), too new ('fresh'), or missing: a check counts it, a linking
        takes it in. Only a regular file of this user that is not empty comes in."""
        known = here.get(name.casefold())
        if known is not None:
            t['have' if known == name else 'case'] += 1
            return
        src, dst = game / folder / name, self.worker.root / folder / name
        try:
            st = os.lstat(src)
            if not stat.S_ISREG(st.st_mode) or st.st_size == 0 or not self.owner_ok(st):
                t['skipped'] += 1
                return
            if 0 <= time.time() - st.st_mtime < FRESH:
                t['fresh'] += 1
                return
            if t['op'] == 'check':
                t['missing'] += 1
                return
            made = self.adopt_file(src, st, dst)
            if made is None:
                t['skipped'] += 1
            elif made:
                t['adopted'] += 1
                here[name.casefold()] = name
            else:
                t['have'] += 1
        except FileNotFoundError:
            # deleted there meanwhile
            t['skipped'] += 1
        except OSError as exc:
            if exc.errno in FATAL:
                raise
            self.note(t, folder + '/' + name + ': ' + reason(exc))

    def adopt_file(self, src, st, dst):
        """A hard link at dst, a path this game does not have, to src as it was at st: True when made, False when a file
        came to dst meanwhile (it stays as it is), None when src changed meanwhile (nothing is made)."""
        tmp = None
        for _ in range(4):
            candidate = dst.parent / (PREFIX + secrets.token_hex(8))
            try:
                os.link(src, candidate)
            except FileExistsError:
                continue
            tmp = candidate
            break
        if tmp is None:
            raise OSError(errno.EEXIST, 'No free temporary name')
        try:
            now = os.lstat(tmp)
            if not same_file(now, st) or now.st_size != st.st_size or now.st_mtime_ns != st.st_mtime_ns:
                return None
            # a file anybody of the group may write would change on every server at once: only its owner writes it now
            mode = stat.S_IMODE(now.st_mode)
            if os.name != 'nt' and mode & 0o022:
                os.chmod(tmp, mode & ~0o022)
            try:
                os.link(tmp, dst)
            except FileExistsError:
                return False
            return True
        finally:
            try:
                os.unlink(tmp)
            except FileNotFoundError:
                pass

    # -- the installation of a package

    def twin_temp(self, rel, expected, folder):
        """A temporary hard link in folder to the file rel of another shared server when that file has the sha256 expected
        (a map installed here that a shared server has already, the lead first): the installation puts it in place of a
        copy. None: no such file, or it cannot be linked (the installation writes a copy)."""
        if self.data.get('role') not in ('lead', 'member'):
            return None
        # every other shared server, checked now (peer): one whose worker started after the setting counts too
        own, lead = self.data.get('sid'), self.data.get('lead')
        shared = [s for s in (self.data.get('shared') or []) if isinstance(s, int) and not isinstance(s, bool) and s != own]
        for sid in sorted(shared, key=lambda s: (s != lead, s)):
            tmp = None
            try:
                path = self.peer(sid).joinpath(*rel.split('/'))
                if not real_dir(path.parent):
                    continue
                st = os.lstat(path)
                if not stat.S_ISREG(st.st_mode) or st.st_size == 0 or not self.owner_ok(st) or st.st_dev != os.stat(folder).st_dev:
                    continue
                if file_hash(path) != expected:
                    continue
                tmp = folder / (PREFIX + secrets.token_hex(8))
                os.link(path, tmp)
                now = os.lstat(tmp)
                if same_file(now, st) and now.st_size == st.st_size and now.st_mtime_ns == st.st_mtime_ns:
                    return str(tmp)
            except (OSError, ValueError):
                pass
            if tmp is not None:
                try:
                    os.unlink(tmp)
                except OSError:
                    pass
        return None
