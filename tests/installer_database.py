"""Installer regressions. For SQL tests, point ZITRO_TEST_MYSQL_PORT at a disposable
loopback MariaDB with root access; ZITRO_TEST_MYSQL_PASSWORD defaults to empty.
Set ZITRO_TEST_PHP to the PHP CLI and ZITRO_TEST_GAME_DRIVER to a 32-bit executable
compiled from tests/db_smoke.pas to additionally exercise the installed PHP site and native library.
"""
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import install


def cli(*args, passwords=()):
    with patch.object(sys, 'argv', ['install.py', *map(str, args)]), \
            patch.object(install.getpass, 'getpass', side_effect=passwords):
        install.main()


class UpgradeTest(unittest.TestCase):
    def test_program_files_only(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'server.ini').touch()
            target = root / 'scripts/ZitroStats-Core'
            target.mkdir(parents=True)
            for name in (*install.GAME_FILES, 'main.psb'):
                (target / name).write_bytes(b'old')
            settings = b'[MySQL]\r\nEngine=mysql\r\nServerID=912\r\n'
            (target / 'settings.ini').write_bytes(settings)
            (target / 'data').mkdir()
            (target / 'data/game.journal').write_bytes(b'private')
            cli('upgrade-game', root)
            backup, = (root / 'zitrostats-backups').iterdir()
            for name in install.GAME_FILES:
                self.assertEqual((backup / name).read_bytes(), b'old')
                self.assertEqual((target / name).read_bytes(), (install.ROOT / name).read_bytes())
            self.assertFalse((target / 'main.psb').exists())
            self.assertEqual((backup / 'main.psb').read_bytes(), b'old')
            self.assertEqual((target / 'settings.ini').read_bytes(), settings)
            self.assertEqual((target / 'data/game.journal').read_bytes(), b'private')

    def test_locked_binary_restores_original_program(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'server.ini').touch()
            target = root / 'scripts/ZitroStats-Core'
            target.mkdir(parents=True)
            for name in (*install.GAME_FILES, 'main.psb'):
                (target / name).write_bytes(b'original')
            replace = os.replace
            def fault(src, dst):
                if dst.name == 'zitrostats_dll.dll':
                    raise PermissionError('locked file')
                return replace(src, dst)
            with patch.object(install.os, 'replace', side_effect=fault), self.assertRaises(PermissionError):
                cli('upgrade-game', root)
            for name in (*install.GAME_FILES, 'main.psb'):
                self.assertEqual((target / name).read_bytes(), b'original')


@unittest.skipUnless(os.environ.get('ZITRO_TEST_MYSQL_PORT'), 'requires an isolated MariaDB instance')
class DatabaseTest(unittest.TestCase):
    def setUp(self):
        import pymysql
        self.driver = pymysql
        self.port = int(os.environ['ZITRO_TEST_MYSQL_PORT'])
        self.owner = os.environ.get('ZITRO_TEST_MYSQL_PASSWORD', '')
        self.id = 'zsi_' + secrets.token_hex(4)
        self.writer, self.web = self.id + 'g', self.id + 'w'
        self.pw = secrets.token_urlsafe(15) + "'\\$Ł"
        self.db = self.connect('root', self.owner)

    def connect(self, user, password):
        return self.driver.connect(host='127.0.0.1', port=self.port, user=user, password=password.encode(),
                                   autocommit=True, charset='utf8mb4', ssl_disabled=True)

    def tearDown(self):
        with self.db.cursor() as cur:
            for user in (self.writer, self.web):
                cur.execute('DROP USER IF EXISTS %s@\'localhost\'', (user,))
            for name in (self.id, self.id.replace('_', 'x')):
                cur.execute(f'DROP DATABASE IF EXISTS `{name}`')
        self.db.close()

    def setup_db(self, role, mode, password=None, user=None, target=None):
        args = ('--port', self.port, '--database', self.id, '--user', user or (self.writer if role=='game' else self.web),
                '--db-setup', mode)
        prompt = [password or self.pw, self.owner]
        if target:
            cli('game', target, '--mode', 'climb', '--server-id', 7, '--mysql-primary', *args, passwords=prompt)
        else:
            cli('database', '--role', role, *args, passwords=prompt)

    def test_create_upgrade_and_web_permissions(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'server.ini').touch()
            self.setup_db('game', 'create', target=root)
            self.assertIn('ServerID = 7', (root / 'scripts/ZitroStats-Core/settings.ini').read_text(encoding='utf-8'))
        with self.connect(self.writer, self.pw) as writer, writer.cursor() as cur:
            cur.execute(f'USE `{self.id}`')
            cur.execute('CREATE TABLE zs_players (server_id INT,profile_id INT,points INT)')
            cur.execute('INSERT INTO zs_players VALUES (7,34,878)')
            cur.execute('ALTER TABLE zs_players ADD COLUMN kills INT DEFAULT 0')
            for table in ('zs_maps','zs_server','zs_climb_decisions'):
                cur.execute(f'CREATE TABLE {table} (server_id INT)')
        with self.assertRaisesRegex(ValueError, 'already exists'):
            self.setup_db('game', 'create')
        with self.assertRaisesRegex(ValueError, 'verifying the application password'):
            self.setup_db('game', 'existing', password='wrong')
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / 'server.ini').touch()
            with self.assertRaisesRegex(ValueError, 'ServerID already has data'):
                self.setup_db('game', 'existing', target=Path(tmp))
            self.assertFalse((Path(tmp) / 'scripts/ZitroStats-Core').exists())
        self.setup_db('game', 'existing')
        with self.db.cursor() as cur:
            similar = self.id.replace('_', 'x')
            cur.execute(f'CREATE DATABASE `{similar}`')
            cur.execute(f'CREATE TABLE `{similar}`.unrelated (id INT)')
        with self.connect(self.writer, self.pw) as writer, writer.cursor() as cur:
            with self.assertRaises(self.driver.MySQLError):
                cur.execute(f'SELECT id FROM `{similar}`.unrelated LIMIT 0')
        self.setup_db('web', 'existing')
        self.setup_db('web', 'existing')
        if os.environ.get('ZITRO_TEST_PHP'):
            with tempfile.TemporaryDirectory() as tmp, patch('builtins.input', return_value='paneladmin'):
                panel = secrets.token_urlsafe(24)
                site = Path(tmp) / 'web'
                cli('web', site, '--server-id', 7, '--server-name', 'Test', '--mode', 'climb',
                    '--data-dir', Path(tmp) / 'private', '--port', self.port, '--database', self.id,
                    '--user', self.web, '--db-setup', 'existing', '--php', os.environ['ZITRO_TEST_PHP'],
                    passwords=(self.pw, panel, panel, self.owner))
                self.assertTrue((site / 'config.php').is_file())
                self.assertTrue((site / 'admins.php').is_file())
        with self.connect(self.web, self.pw) as web, web.cursor() as cur:
            cur.execute(f'USE `{self.id}`')
            cur.execute('SELECT profile_id,points,kills FROM zs_players')
            self.assertEqual(cur.fetchall(), ((34,878,0),))
            cur.execute('INSERT INTO zs_climb_decisions VALUES (7)')
            cur.execute('CALL zs_web_check_player(7,34,%s,%s)', ('a','b'))
            self.assertEqual(cur.fetchone()[0], 0)
            cur.execute('SELECT salt FROM zs_player_credentials LIMIT 0')
            for statement in ('SELECT verifier FROM zs_player_credentials LIMIT 0',
                              'SELECT hash_value FROM zs_accounts LIMIT 0',
                              'UPDATE zs_players SET points=0 WHERE 1=0'):
                with self.assertRaises(self.driver.MySQLError):
                    cur.execute(statement)
        with self.assertRaisesRegex(ValueError, 'outside the web role'):
            self.setup_db('web', 'existing', user=self.writer)
        with self.assertRaisesRegex(ValueError, 'outside the game role'):
            self.setup_db('game', 'existing', user=self.web)
        with self.assertRaisesRegex(ValueError, 'dedicated application user'):
            self.setup_db('game', 'existing', user='root')
        with self.db.cursor() as cur:
            scope = self.id.replace('_', r'\_')
            cur.execute(f"GRANT DROP ON `{scope}`.* TO %s@'localhost'", (self.writer,))
        with self.assertRaisesRegex(ValueError, 'outside the game role'):
            self.setup_db('game', 'existing')

    def test_legacy_shared_game_id(self):
        with self.db.cursor() as cur:
            cur.execute(f'CREATE DATABASE `{self.id}`')
            cur.execute(f'USE `{self.id}`')
            cur.execute('CREATE TABLE zs_db_accounts (id INT, points INT)')
            cur.execute('INSERT INTO zs_db_accounts VALUES (9,1031)')
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / 'server.ini').touch()
            with self.assertRaisesRegex(ValueError, 'legacy shared database'):
                self.setup_db('game', 'existing', target=Path(tmp))
            with self.db.cursor() as cur:
                cur.execute('CREATE TABLE zs_db_meta (name VARCHAR(40) PRIMARY KEY,value BIGINT)')
                cur.execute("INSERT INTO zs_db_meta VALUES ('joined_7',11)")
            with self.assertRaisesRegex(ValueError, 'used by the shared Engine=mysql'):
                self.setup_db('game', 'existing', target=Path(tmp))
        self.setup_db('game', 'existing')
        with self.db.cursor() as cur:
            cur.execute('SELECT points FROM zs_db_accounts WHERE id=9')
            self.assertEqual(cur.fetchone()[0],1031)

    def test_missing_or_unrelated_database(self):
        with self.assertRaisesRegex(ValueError, 'does not exist'):
            self.setup_db('game', 'existing')
        with self.db.cursor() as cur:
            cur.execute(f'CREATE DATABASE `{self.id}`')
            cur.execute(f'CREATE TABLE `{self.id}`.unrelated (id INT)')
        with self.assertRaisesRegex(ValueError, 'no recognized ZitroStats tables'):
            self.setup_db('game', 'existing')
        with self.db.cursor() as cur:
            cur.execute(f'CREATE TABLE `{self.id}`.zs_players (server_id INT)')
        with self.assertRaisesRegex(ValueError, 'also contains unrelated'):
            self.setup_db('game', 'existing')

    @unittest.skipUnless(os.environ.get('ZITRO_TEST_GAME_DRIVER'), 'optional native DLL host')
    def test_native_migration_and_restart(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'server.ini').touch()
            target = root / 'scripts/ZitroStats-Core'
            self.setup_db('game','create',target=root)
            path = target / 'settings.ini'
            settings = path.read_text(encoding='utf-8').replace('[MySQL]', '[MySQL]\nMirrorIntervalSeconds = 5')
            path.write_text(settings, encoding='utf-8')
            with self.db.cursor() as cur:
                cur.execute(f'USE `{self.id}`')
                cur.execute('CREATE TABLE zs_players (server_id INT NOT NULL, profile_id INT NOT NULL, '
                            'name VARCHAR(64) NOT NULL, points INT NOT NULL, updated_at DATETIME NOT NULL, '
                            'PRIMARY KEY(server_id,profile_id)) ENGINE=InnoDB')
                cur.execute("INSERT INTO zs_players VALUES (99,34,'Previous',878,'2020-01-01 00:00:00')")
            def run():
                subprocess.run([os.environ['ZITRO_TEST_GAME_DRIVER'],target],cwd=root,check=True,timeout=60)
                with self.db.cursor() as cur:
                    cur.execute('SELECT profile_id,points,kills FROM zs_players WHERE server_id=99')
                    self.assertEqual(cur.fetchall(), ((34,878,0),))
                    cur.execute('SELECT profile_id,name,points FROM zs_players WHERE server_id=7')
                    rows = cur.fetchall()
                    self.assertTrue(any(row[1]=='InstallerTest' for row in rows))
                    return rows
            before = run()
            cli('upgrade-game',root)
            self.assertEqual(run(),before)


if __name__ == '__main__':
    unittest.main()
