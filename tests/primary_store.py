"""Engine = mysql-primary against a real database: a change a game called durable survives a killed game, a database
that is away and a stop in the middle of the sending, and the files of a server that changes to it arrive whole.

    python tests/run_all.py sql --only primary_store --mariadb DIR     builds the programs, runs this on a throwaway MariaDB

It logs in as root (ZITRO_TEST_MYSQL_PASSWORD) at 127.0.0.1 port ZITRO_TEST_MYSQL_PORT and drops the databases
zs_primary_fixture and zs_check_import first: never give it a server with data that matters. ZS_TEST_PROGRAMS is the
folder of test_primary and test_primary_import; the client mariadb (or mysql) is taken from the PATH."""
import os
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

PORT = int(os.environ.get('ZITRO_TEST_MYSQL_PORT') or 0)
PASSWORD = os.environ.get('ZITRO_TEST_MYSQL_PASSWORD', '')
PROGRAMS = Path(os.environ.get('ZS_TEST_PROGRAMS') or '.')
CLIENT = shutil.which('mariadb') or shutil.which('mysql')
SUFFIX = '.exe' if os.name == 'nt' else ''


def sql(text):
    command = [CLIENT, '--no-defaults', '--protocol=tcp', '-h127.0.0.1', '-P%d' % PORT, '-uroot', '-NBe', text]
    done = subprocess.run(command, env=dict(os.environ, MYSQL_PWD=PASSWORD), stdin=subprocess.DEVNULL,
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, encoding='utf-8')
    if done.returncode:
        raise AssertionError(done.stderr)
    return done.stdout.strip()


def until(condition, seconds=20):
    end = time.monotonic() + seconds
    while not condition():
        if time.monotonic() > end:
            raise AssertionError('it did not happen in %d seconds' % seconds)
        time.sleep(0.05)


class Line:
    """The way of the games to the database: the test cuts it, or makes every answer slower."""

    def __init__(self):
        self.up, self.delay, self.ends = True, 0.0, []
        self.deaf, self.refuse = [], 0
        self.door = socket.socket()
        self.door.bind(('127.0.0.1', 0))
        self.door.listen(8)
        self.port = self.door.getsockname()[1]
        threading.Thread(target=self.serve, daemon=True).start()

    def serve(self):
        while True:
            game = self.door.accept()[0]
            if not self.up:
                game.close()
                continue
            base = socket.create_connection(('127.0.0.1', PORT))
            self.ends += [game, base]
            threading.Thread(target=self.carry, args=(game, base), daemon=True).start()
            threading.Thread(target=self.carry, args=(base, game, True), daemon=True).start()

    def carry(self, source, target, answers=False):
        try:
            while True:
                data = source.recv(65536)
                if not data:
                    break
                if answers and self.delay:
                    time.sleep(self.delay)
                if not answers and self.refuse and data[4:5] == b'\3':
                    self.refuse -= 1
                    break
                target.sendall(data)
        except OSError:
            pass
        self.close(*[end for end in (source, target) if end not in self.deaf])

    def cut(self):
        self.up = False
        self.close(*self.ends)
        self.ends = []

    def lose(self, refuse):
        """the games lose their connections without the database hearing of it, and the next ones (refuse) after the login"""
        self.refuse = refuse
        self.deaf += self.ends[1::2]
        self.close(*self.ends[::2])
        self.ends = []

    @staticmethod
    def close(*ends):
        for end in ends:
            try:
                end.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass
            end.close()


class Game:
    """test_primary: a game server that keeps one name under its ServerID"""

    def __init__(self, line, folder, sid, stop_after=()):
        # the session of the last game of this ServerID is over
        until(lambda: sql("SELECT IS_FREE_LOCK(CONCAT('zs:',LEFT(SHA2('zs_primary_fixture',256),32),':%d'))" % sid) == '1')
        folder.mkdir(exist_ok=True)
        self.queue = folder / ('sql-queue-%d' % sid)
        env = dict(os.environ, ZS_TEST_DIR=str(folder), ZS_TEST_DB='zs_primary_fixture', ZS_TEST_PORT=str(line.port),
                   ZS_TEST_PASSWORD=PASSWORD)
        self.process = subprocess.Popen([str(PROGRAMS / ('test_primary' + SUFFIX)), str(sid)] + [str(n) for n in stop_after],
                                        env=env, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                        encoding='latin-1')
        self.guard = threading.Timer(60, self.process.kill)
        self.guard.daemon = True
        self.guard.start()
        self.said = []
        while not self.said or self.said[-1] not in ('ready', 'stopped', ''):
            self.said.append(self.process.stdout.readline().strip())

    def keep(self, name):
        self.process.stdin.write(name + '\n')
        self.process.stdin.flush()
        answer = self.process.stdout.readline().strip()
        if answer != 'durable':
            raise AssertionError('%s: %s' % (name, answer))

    def waiting(self):
        return sorted(self.queue.glob('*.wal'))

    def end(self, kill=False):
        """the seconds it took to end"""
        begun = time.monotonic()
        if kill:
            self.process.kill()
        self.process.communicate('quit\n' if not kill else None)
        self.guard.cancel()
        return time.monotonic() - begun


class PrimaryStoreTest(unittest.TestCase):
    def setUp(self):
        sql('DROP DATABASE IF EXISTS zs_primary_fixture; CREATE DATABASE zs_primary_fixture')
        self.folder = Path(tempfile.mkdtemp(prefix='zs-primary-'))
        self.addCleanup(shutil.rmtree, self.folder, True)
        self.line, self.games = Line(), []
        self.addCleanup(lambda: [g.end(kill=True) for g in self.games if g.process.poll() is None])

    def game(self, sid, *stop_after):
        self.games.append(Game(self.line, self.folder / str(sid), sid, stop_after))
        return self.games[-1]

    @staticmethod
    def arrived(sid):
        return int(sql('SELECT last_batch FROM zs_primary_fixture.zs_game_stores WHERE server_id=%d' % sid))

    def test_durable_is_durable(self):
        a, b = self.game(1), self.game(2)
        self.assertEqual((a.said, b.said), (['ready'], ['ready']))
        a.keep('Before')
        b.keep('Another server')
        until(lambda: self.arrived(1) == 1 and self.arrived(2) == 1)
        self.line.cut()
        a.keep('First without the database')
        a.keep('Last without the database')
        self.assertEqual(len(a.waiting()), 2)
        last = a.waiting()[-1]
        batch = last.read_bytes()
        a.end(kill=True)
        self.line.up = True
        a = self.game(1)
        self.assertEqual((a.said, self.arrived(1), a.waiting()), (['profile 7 Last without the database', 'ready'], 3, []))
        a.end()
        # killed between the answer of the database and the removal of the file: the batch comes a second time
        last.write_bytes(batch)
        a = self.game(1)
        self.assertEqual((a.said, self.arrived(1), a.waiting()), (['profile 7 Last without the database', 'ready'], 3, []))
        a.end()
        b.end()
        self.assertEqual((self.game(2).said, self.arrived(2)), (['profile 7 Another server', 'ready'], 1))

    def test_a_stop_in_the_middle_of_the_sending(self):
        game = self.game(3)
        self.line.cut()
        for n in range(200):
            game.keep('Name %d' % n)
        self.line.delay = 0.01
        self.line.up = True
        # the file of a batch goes a moment after the database has it
        until(lambda: len(game.waiting()) < 200)
        self.assertLess(game.end(), 3, 'the stop waited for the queue')
        left = len(game.waiting())
        self.assertTrue(0 < left < 200, left)
        begun = time.monotonic()
        game = self.game(3, 1000)
        self.assertEqual(game.said, ['stopped'])
        self.assertLess(time.monotonic() - begun, 4, 'the stop waited for the start')
        game.end()
        self.assertTrue(0 < len(game.waiting()) < left, len(game.waiting()))
        self.line.delay = 0
        game = self.game(3)
        self.assertEqual((game.said, self.arrived(3), game.waiting()), (['profile 7 Name 199', 'ready'], 200, []))

    def test_the_session_that_holds_the_server_id(self):
        game = self.game(4)
        game.keep('Before')
        until(lambda: self.arrived(4) == 1)
        # the database holds the lost session, and with it the ServerID; the first try to come back fails after its login
        self.line.lose(refuse=1)
        self.addCleanup(lambda: Line.close(*self.line.deaf))
        game.keep('After')
        until(lambda: self.arrived(4) == 2)
        # a quiet game whose session ended takes the ServerID again
        lock = "CONCAT('zs:',LEFT(SHA2('zs_primary_fixture',256),32),':4')"
        first = sql('SELECT IS_USED_LOCK(%s)' % lock)
        sql('KILL %s' % first)
        until(lambda: sql('SELECT IFNULL(IS_USED_LOCK(%s),0)' % lock) not in ('0', first), 45)
        game.end()

    def test_the_files_of_a_server_arrive_whole(self):
        name, password = 'zs_check_import', secrets.token_hex(12)
        sql('DROP DATABASE IF EXISTS %s; CREATE DATABASE %s' % (name, name))
        for host in ('localhost', '127.0.0.1', '%'):
            sql("DROP USER IF EXISTS %s@'%s'; CREATE USER %s@'%s' IDENTIFIED BY '%s'; GRANT ALL ON %s.* TO %s@'%s'"
                % (name, host, name, host, password, name, name, host))
        (self.folder / 'settings.ini').write_text(
            '[General]\nDataPath = ./\nLogPath = logs/\n[Database]\nBackupPath = backup/\n[MySQL]\nEngine = mysql-primary\n'
            'Host = 127.0.0.1\nPort = %d\nDatabase = %s\nUser = %s\nPassword = %s\nServerID = 31\n' % (PORT, name, name, password))
        env = dict(os.environ, ZS_TEST_DIR=str(self.folder), ZS_TEST_DB=name, ZS_TEST_USER=name, ZS_TEST_PORT=str(PORT),
                   ZS_TEST_PASSWORD=password)
        for argument in ('make', '31'):
            done = subprocess.run([str(PROGRAMS / ('test_primary_import' + SUFFIX)), argument], env=env, timeout=120,
                                  stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, encoding='latin-1')
            self.assertEqual(done.returncode, 0, done.stdout)
        self.assertIn('PASS ServerID 31: identical 69 records; 59 profiles, 5 maps, 1 runs.', done.stdout)
        self.assertIn('PASS game worker startup and shutdown', done.stdout)


if __name__ == '__main__':
    if not PORT or not CLIENT:
        print('needs a database: run_all.py sql')
        sys.exit(2)
    unittest.main()
