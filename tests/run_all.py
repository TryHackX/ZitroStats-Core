"""Every test of ZitroStats with one command.

    python tests/run_all.py                       everything that needs no database
    python tests/run_all.py php node              only these groups: php, node, python, pascal, sql
    python tests/run_all.py --only climb,upload   only the tests whose name holds one of these words
    python tests/run_all.py sql --mariadb DIR     the SQL tests on a throwaway MariaDB (DIR = the folder of mariadbd)

A test ends as ok, FAILED or skipped with the reason; the exit code is 1 when one failed. Everything is built and run in
a copy of the repository (--work FOLDER keeps it, and the compiled units with it, for the next run; without it a
temporary folder is used), so the checkout stays as it is and a running server keeps its library. The copy never takes
the private files of a website or a server (config.php, admins.php, data, settings.ini).

Needed: PHP 8 with pdo_sqlite and gd (--php), Node (--node), Python with Pillow, Free Pascal 3.2.2 for the 32-bit library
(--fpc). A group whose program is missing is skipped as a whole. Tests that drive a browser need a running website: they
are skipped here, and the head of each says how to start it."""
import argparse
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
WINDOWS = os.name == 'nt'
GROUPS = ('php', 'node', 'python', 'pascal', 'sql')
SKIP_DIRS = {'.git', '.claude', '__pycache__', 'build', 'node_modules', 'logs', 'nickreg'}
PRIVATE = {'website/config.php', 'website/admins.php', 'website/data', 'data', 'settings.ini', 'install-id'}
BUILT = {'.o', '.ppu', '.exe', '.a', '.psb', '.pyc'}
PASSWORD = 'zstest'
# the Pascal tests that need a database, and the database each of them works in
SQL_TESTS = {
    'test_mysql': 'zs_test_mysql', 'test_sqldb': 'zs_test_sqldb', 'test_climb_mysql': 'zs_test_climb',
    'test_climb_shared': 'zs_test_shared', 'test_maplists_mysql': 'zs_test_lists', 'test_webops_mysql': 'zs_webops_test',
    'test_fightlog_mysql': 'zs_test_fights', 'test_mail_outbox': 'zs_test_mail_all', 'test_inbox': 'zs_test_inbox',
    'test_account_directory': 'zs_directory_fixture', 'test_identity': 'zs_directory_fixture2',
}
# tests of the library that something else has to drive
DRIVEN = {
    'test_demo': 'needs a demo of the server (its head says how)',
    'test_demo_run': 'needs a demo of the server (its head says how)',
    'test_primary': 'driven by primary_store (sql)',
    'test_primary_import': 'driven by primary_store (sql)',
}
ALSO_WITHOUT_SQL = {'test_inbox', 'test_identity'}


def copy_repository(target):
    """The working copy: only what differs is copied, so the compiled units of an earlier run stay valid."""
    wanted = set()
    for folder, dirs, files in os.walk(ROOT):
        relative = Path(folder).relative_to(ROOT)
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS and (relative / d).as_posix() not in PRIVATE]
        for name in files:
            path = relative / name
            if path.as_posix() in PRIVATE or path.suffix.lower() in BUILT or name.endswith('.log'):
                continue
            wanted.add(path.as_posix())
            source, copy = ROOT / path, target / path
            info = source.stat()
            if copy.exists():
                there = copy.stat()
                if there.st_size == info.st_size and there.st_mtime_ns == info.st_mtime_ns:
                    continue
            copy.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(source, copy)
    for folder, dirs, files in os.walk(target):
        relative = Path(folder).relative_to(target)
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS]
        for name in files:
            path = (relative / name).as_posix()
            if path not in wanted and path not in ('settings.ini', 'zitrostats_dll.dll', 'zitrostats_dll.so'):
                (target / path).unlink()
    shutil.copy2(target / 'settings.example.ini', target / 'settings.ini')


def linux_options():
    """What a 32-bit test program needs on Linux: the packages of the compiler (FPCUNITS, as build.sh takes them) and, from
    glibc 2.34 on, the two functions its start code names and the C library no longer has."""
    options = ['-Pi386', '-Tlinux']
    if os.environ.get('FPCUNITS'):
        options.append('-Fu%s/*' % os.environ['FPCUNITS'])
    glibc = os.confstr('CS_GNU_LIBC_VERSION') if 'CS_GNU_LIBC_VERSION' in getattr(os, 'confstr_names', {}) else ''
    if glibc and tuple(int(n) for n in glibc.split()[-1].split('.')[:2]) >= (2, 34):
        options += ['-k--defsym=__libc_csu_init=0', '-k--defsym=__libc_csu_fini=0']
    return options


def run(command, cwd, log, timeout, env=None):
    """The exit code (or 'timeout'); everything the program said goes to the log."""
    with open(log, 'wb') as out:
        try:
            return subprocess.run([str(c) for c in command], cwd=cwd, stdin=subprocess.DEVNULL, stdout=out,
                                  stderr=subprocess.STDOUT, timeout=timeout, env=env).returncode
        except subprocess.TimeoutExpired:
            return 'timeout'
        except OSError as exc:
            out.write(str(exc).encode())
            return 'not started'


class Database:
    """A MariaDB of its own on a free port of 127.0.0.1, gone with the run."""

    def __init__(self, folder, work):
        self.bin = Path(folder)
        self.data = work / 'mariadb'
        self.process = None

    def program(self, *names):
        for name in names:
            path = self.bin / (name + '.exe' if WINDOWS else name)
            if path.exists():
                return path
        raise SystemExit('Not found in %s: %s' % (self.bin, names[0]))

    def start(self):
        shutil.rmtree(self.data, ignore_errors=True)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            self.port = probe.getsockname()[1]
        install = self.program('mariadb-install-db', 'mysql_install_db')
        if WINDOWS:
            command = [install, '--datadir=%s' % self.data, '--port=%d' % self.port, '--password=' + PASSWORD]
        else:
            command = [install, '--no-defaults', '--datadir=%s' % self.data, '--auth-root-authentication-method=normal']
        subprocess.run([str(c) for c in command], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        server = [self.program('mariadbd', 'mysqld')]
        server.append('--defaults-file=%s' % (self.data / 'my.ini') if WINDOWS else '--no-defaults')
        server += ['--datadir=%s' % self.data, '--port=%d' % self.port, '--bind-address=127.0.0.1',
                   '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci',
                   '--innodb-flush-log-at-trx-commit=2']
        if not WINDOWS:
            server.append('--socket=%s' % (self.data / 'test.sock'))
        self.log = open(self.data.parent / 'mariadb.log', 'wb')
        self.process = subprocess.Popen([str(c) for c in server], stdin=subprocess.DEVNULL, stdout=self.log,
                                        stderr=subprocess.STDOUT)
        for _ in range(120):
            if self.sql('SELECT 1', password=PASSWORD if WINDOWS else ''):
                break
            time.sleep(0.25)
        else:
            self.stop()
            raise SystemExit('The test database did not start: see %s' % (self.data.parent / 'mariadb.log'))
        if not WINDOWS:
            self.sql("ALTER USER root@localhost IDENTIFIED BY '%s'" % PASSWORD, password='')
        for name in sorted(set(SQL_TESTS.values())):
            if not self.sql('CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' % name):
                raise SystemExit('The test database %s could not be made' % name)

    def sql(self, text, password=PASSWORD):
        client = self.program('mariadb', 'mysql')
        command = [client, '--no-defaults', '-h127.0.0.1', '-P%d' % self.port, '-uroot', '-e', text]
        return subprocess.run([str(c) for c in command], env=dict(os.environ, MYSQL_PWD=password),
                              stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0

    def stop(self):
        if self.process is None:
            return
        self.sql('SHUTDOWN')
        try:
            self.process.wait(30)
        except subprocess.TimeoutExpired:
            self.process.kill()
            self.process.wait()
        self.process = None
        self.log.close()
        shutil.rmtree(self.data, ignore_errors=True)


class Runner:
    def __init__(self, args, work):
        self.args = args
        self.tree = work / 'zs'
        self.logs = work / 'logs'
        self.logs.mkdir(parents=True, exist_ok=True)
        self.results = []

    def chosen(self, name):
        return not self.args.only or any(word in name for word in self.args.only)

    def add(self, group, name, state, note='', seconds=0.0):
        self.results.append((group, name, state, note, seconds))

    def test(self, group, name, command, cwd, env=None):
        """One test: exit code 0 is ok, 2 says that the test found nothing to run on."""
        log = self.logs / ('%s-%s.log' % (group, name))
        begun = time.monotonic()
        code = run(command, cwd, log, self.args.timeout, env)
        # the Pascal tests end with the number of their failed checks, which may be 2 as well
        if code == 2 and 'FAIL' in log.read_text(encoding='utf-8', errors='replace'):
            code = 'two failed checks'
        return group, name, code, log, time.monotonic() - begun, command, cwd, env

    def judge(self, outcome):
        group, name, code, log, seconds, command, cwd, env = outcome
        note = ''
        if code not in (0, 2):
            # tests side by side can get in each other's way (a shared folder, a slow moment): alone it decides
            again = self.test(group, name, command, cwd, env)
            if again[2] == 0:
                note = 'only alone, side by side: %s' % code
            code, seconds = again[2], seconds + again[4]
        lines = [l for l in log.read_text(encoding='utf-8', errors='replace').strip().splitlines()
                 if not l.startswith('Failed loading')]
        if code == 0:
            left_out = [l for l in lines if 'skipped' in l.lower() and 'OK ]' not in l and not l.endswith('skipped 0')]
            self.add(group, name, 'ok', '; '.join([n for n in [note] + left_out[-1:] if n])[:160], seconds)
        elif code == 2:
            self.add(group, name, 'skipped', (lines[-1] if lines else 'it says nothing')[:160], seconds)
        elif group == 'php' and any('could not find driver' in l for l in lines):
            self.add(group, name, 'skipped', 'this PHP has no pdo_sqlite', seconds)
        else:
            self.add(group, name, 'FAILED', '%s, %s' % (code if isinstance(code, str) else 'exit %d' % code, log), seconds)
            print('--- %s %s (%s)' % (group, name, code))
            wrong = [l for l in lines if 'FAIL' in l or 'rror' in l or 'xception' in l]
            for line in (wrong[:8] or lines[-8:]):
                print('    ' + line[:220])

    def side_by_side(self, jobs):
        with ThreadPoolExecutor(self.args.jobs) as pool:
            outcomes = list(pool.map(lambda job: self.test(*job), jobs))
        for outcome in outcomes:
            self.judge(outcome)

    def php(self):
        php = shutil.which(self.args.php)
        if not php:
            return self.add('php', '(all)', 'skipped', 'no PHP: %s' % self.args.php)
        folder = self.tree / 'tests' / 'website'
        self.side_by_side([('php', t.stem, [php, '-d', 'xdebug.mode=off', t], self.tree)
                           for t in sorted(folder.glob('*.php')) if self.chosen(t.stem)])

    def node(self):
        node = shutil.which(self.args.node)
        if not node:
            return self.add('node', '(all)', 'skipped', 'no Node: %s' % self.args.node)
        folder = self.tree / 'tests' / 'website'
        self.side_by_side([('node', t.stem, [node, t], self.tree)
                           for t in sorted(folder.glob('*.cjs')) if self.chosen(t.stem)])

    def python(self):
        env = dict(os.environ, PYTHONDONTWRITEBYTECODE='1', PYTHONUTF8='1', ZS_PHP=shutil.which(self.args.php) or '')
        jobs = []
        for test in sorted((self.tree / 'tests').glob('*.py')) + sorted((self.tree / 'tests' / 'website').glob('*.py')):
            if test.name in ('run_all.py', 'installer_database.py') or not self.chosen(test.stem):
                continue
            text = test.read_text(encoding='utf-8', errors='replace')
            if 'unittest' not in text and ('playwright' in text or 'page.' in text):
                self.add('python', test.stem, 'skipped', 'drives a browser: needs a running website')
                continue
            jobs.append(('python', test.stem, [sys.executable, '-B', test], self.tree, env))
        if self.chosen('installer_database'):
            jobs.append(('python', 'installer_database', [sys.executable, '-B', self.tree / 'tests' / 'installer_database.py'],
                         self.tree, env))
        self.side_by_side(jobs)

    def compile(self, name, options, source):
        log = self.logs / ('build-%s.log' % name)
        code = run([self.fpc, '-Mobjfpc', '-Sh', '-Fu.', '-Fi.'] + options + [source], self.source, log, 600)
        if code != 0:
            text = log.read_text(encoding='latin-1')
            print('--- build %s\n    %s' % (name, '\n    '.join(l[:200] for l in text.splitlines()
                                                                 if 'rror' in l or 'atal' in l)[:2000]))
        return code == 0, log

    def prepare(self):
        """The library and every unit the tests use, once: after it the tests compile side by side. None = no compiler."""
        if hasattr(self, 'ready'):
            return self.ready
        self.source = self.tree / 'source_dll'
        self.fpc = shutil.which(self.args.fpc) or ''
        if not self.fpc:
            self.ready = None
            return None
        (self.source / 'build' / 'library').mkdir(parents=True, exist_ok=True)
        (self.source / 'build' / 'test').mkdir(parents=True, exist_ok=True)
        if WINDOWS:
            library = 'zitrostats_dll.dll'
            built, log = self.compile('library', ['-O2', '-Xs', '-XX', '-CX', '-FUbuild/library', '-FEbuild/library',
                                                  '-o' + library] + self.args.fpc_options, 'zs_main.pas')
            if built:
                shutil.copy2(self.source / 'build' / 'library' / library, self.tree / library)
        else:
            log = self.logs / 'build-library.log'
            built = run(['sh', 'build.sh'], self.source, log, 900, dict(os.environ, FPC=self.fpc)) == 0
            if not built:
                print('--- build.sh\n    ' + '\n    '.join(log.read_text(encoding='latin-1').splitlines()[-8:]))
        for line in [l for l in log.read_text(encoding='latin-1').splitlines() if 'Warning:' in l][:10]:
            print('    ' + line[:200])
        units = sorted(u.stem for u in self.source.glob('*.pas') if u.stem != 'zs_main')
        units += sorted(u.stem for u in (self.source / 'tests').glob('zs_*.pas'))
        listing = self.source / 'build' / 'test' / 'all_units.pas'
        text = 'program all_units;\n{$mode objfpc}{$H+}\nuses {$IFDEF UNIX}cthreads,{$ENDIF} %s;\nbegin\nend.\n' % ', '.join(units)
        if not listing.exists() or listing.read_text() != text:
            listing.write_text(text)
        done, _ = self.compile('units', ['-O1', '-Futests', '-FUbuild/test', '-FEbuild/test'] + self.args.fpc_options,
                               'build/test/all_units.pas')
        self.ready = built and done
        self.add('pascal', '(the library)', 'ok' if self.ready else 'FAILED')
        return self.ready

    def programs(self, names):
        """Compiles the named tests side by side: the names that were built."""
        def build(name):
            return name, self.compile(name, ['-O1', '-FUbuild/test', '-FEbuild/test'] + self.args.fpc_options,
                                      'tests/%s.pas' % name)[0]
        with ThreadPoolExecutor(self.args.jobs) as pool:
            results = list(pool.map(build, names))
        for name, ok in results:
            if not ok:
                self.add('pascal', name, 'FAILED', 'it does not compile')
        return [name for name, ok in results if ok]

    def exe(self, name):
        return self.source / 'build' / 'test' / (name + ('.exe' if WINDOWS else ''))

    def pascal(self):
        ready = self.prepare()
        if ready is None:
            return self.add('pascal', '(all)', 'skipped', 'no Free Pascal: %s' % self.args.fpc)
        if not ready:
            return None
        names = []
        for test in sorted((self.source / 'tests').glob('test_*.pas')):
            name = test.stem
            if not self.chosen(name):
                continue
            if name in DRIVEN:
                self.add('pascal', name, 'skipped', DRIVEN[name])
            elif name == 'test_crash' and not WINDOWS:
                self.add('pascal', name, 'skipped', 'the crash log is there on Windows only')
            elif name not in SQL_TESTS or name in ALSO_WITHOUT_SQL:
                names.append(name)
        library = self.tree / ('zitrostats_dll.dll' if WINDOWS else 'zitrostats_dll.so')
        self.side_by_side([('pascal', name, [self.exe(name)] + ([library] if name == 'test_dll' else []), self.source)
                           for name in self.programs(names)])
        return None

    def sql(self):
        if not self.args.mariadb:
            return self.add('sql', '(all)', 'skipped', 'no database: --mariadb FOLDER')
        ready = self.prepare()
        base = Database(self.args.mariadb, self.logs.parent)
        base.start()
        try:
            jobs = []
            if ready:
                wanted = [n for n in SQL_TESTS if self.chosen(n) and (self.source / 'tests' / (n + '.pas')).exists()]
                for name in self.programs(wanted):
                    env = dict(os.environ)
                    arguments = ['127.0.0.1', base.port, SQL_TESTS[name], 'root', PASSWORD]
                    if name in ('test_account_directory', 'test_identity'):
                        env.update(ZS_TEST_DB='zs_directory_fixture', ZS_TEST_PORT=str(base.port), ZS_TEST_PASSWORD=PASSWORD)
                        arguments = []
                    jobs.append(('sql', name, [self.exe(name)] + arguments, self.source, env))
            # both work in the one database the tests name themselves: one after the other
            shared = [j for j in jobs if j[1] == 'test_identity']
            self.side_by_side([j for j in jobs if j not in shared])
            for job in shared:
                base.sql('DROP DATABASE zs_directory_fixture')
                base.sql('CREATE DATABASE zs_directory_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
                self.judge(self.test(*job))
            env = dict(os.environ, PYTHONDONTWRITEBYTECODE='1', PYTHONUTF8='1', ZITRO_TEST_MYSQL_PORT=str(base.port),
                       ZITRO_TEST_MYSQL_PASSWORD=PASSWORD, ZITRO_TEST_PHP=shutil.which(self.args.php) or '',
                       PATH=str(base.bin) + os.pathsep + os.environ.get('PATH', ''))
            if ready and self.chosen('primary_store') and len(self.programs(['test_primary', 'test_primary_import'])) == 2:
                self.judge(self.test('sql', 'primary_store', [sys.executable, '-B', self.tree / 'tests' / 'primary_store.py'],
                                     self.tree, dict(env, ZS_TEST_PROGRAMS=str(self.source / 'build' / 'test'))))
            if self.chosen('installer_database'):
                if ready and self.compile('db_smoke', ['-O1', '-FUbuild/test', '-FEbuild/test'] + self.args.fpc_options,
                                          '../tests/db_smoke.pas')[0]:
                    env['ZITRO_TEST_GAME_DRIVER'] = str(self.exe('db_smoke'))
                self.judge(self.test('sql', 'installer_database',
                                     [sys.executable, '-B', self.tree / 'tests' / 'installer_database.py'], self.tree, env))
        finally:
            base.stop()
        return None

    def summary(self):
        failed = [r for r in self.results if r[2] == 'FAILED']
        skipped = [r for r in self.results if r[2] == 'skipped']
        slow = sorted((r for r in self.results if r[4] >= 20), key=lambda r: -r[4])[:5]
        for group, name, state, note, seconds in self.results:
            if self.args.verbose or state != 'ok' or note:
                print('%-8s %-7s %s%s' % (state, group, name, ' - ' + note if note else ''))
        if slow:
            print('slowest: ' + ', '.join('%s %d s' % (r[1], r[4]) for r in slow))
        print('%d ok, %d failed, %d skipped' % (len(self.results) - len(failed) - len(skipped), len(failed), len(skipped)))
        return 1 if failed else 0


def main():
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('groups', nargs='*', choices=[[], *GROUPS], help='php, node, python, pascal, sql (all but sql)')
    parser.add_argument('--only', type=lambda t: [w for w in t.split(',') if w], default=[], help='words of test names')
    parser.add_argument('--work', type=Path, help='keep the working copy here')
    parser.add_argument('--jobs', type=int, default=max(2, min(8, (os.cpu_count() or 2) // 2)))
    parser.add_argument('--timeout', type=int, default=300, help='seconds for one test')
    parser.add_argument('--php', default='php')
    parser.add_argument('--node', default='node')
    parser.add_argument('--fpc', default='C:/FPC/3.2.2/bin/i386-win32/fpc.exe' if WINDOWS else 'fpc')
    parser.add_argument('--fpc-options', type=str.split, default=['-Pi386', '-Twin32'] if WINDOWS else linux_options(),
                        help='options of the compiler for a 32-bit program')
    parser.add_argument('--mariadb', help='the folder of mariadbd and mariadb-install-db, for the group sql')
    parser.add_argument('-v', '--verbose', action='store_true', help='name every test')
    args = parser.parse_args()
    groups = args.groups or [g for g in GROUPS if g != 'sql' or args.mariadb]
    work = args.work.resolve() if args.work else Path(tempfile.mkdtemp(prefix='zs-tests-'))
    work.mkdir(parents=True, exist_ok=True)
    try:
        (work / 'zs').mkdir(exist_ok=True)
        copy_repository(work / 'zs')
        runner = Runner(args, work)
        for group in groups:
            getattr(runner, group)()
        code = runner.summary()
        if not args.work and code:
            print('kept for a look: %s' % work)
        return code
    finally:
        if not args.work and not sys.exc_info()[0] and not locals().get('code'):
            shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    sys.exit(main())
