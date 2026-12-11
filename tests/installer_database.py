"""Installer regressions. For SQL tests, point ZITRO_TEST_MYSQL_PORT at a disposable
loopback MariaDB with root access; ZITRO_TEST_MYSQL_PASSWORD defaults to empty.
Set ZITRO_TEST_PHP to the PHP CLI and ZITRO_TEST_GAME_DRIVER to a 32-bit executable
compiled from tests/db_smoke.pas to additionally exercise the installed PHP site and native library.
"""
from contextlib import redirect_stdout
import io
import json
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


class WebFilesTest(unittest.TestCase):
    """The website's files and the optional archive server, without a database (setup.php is not run)."""

    def web(self, root, *options):
        site, state = root / 'site', root / 'state'
        setups, out = [], io.StringIO()
        def setup(command, **kw):
            setups.append(json.loads(kw['input']))
            return subprocess.CompletedProcess(command, 0)
        with patch.object(install.subprocess, 'run', side_effect=setup), \
                patch('builtins.input', return_value='admin'), redirect_stdout(out):
            cli('web', site, '--server-id', 7, '--server-name', 'Test', '--mode', 'climb', '--data-dir', state,
                *options, passwords=['database secret', 'panel secret', 'panel secret'])
        self.assertEqual(len(setups), 1)
        return site, state, setups[0]['config'], out.getvalue()

    def test_archive_server_off(self):
        with tempfile.TemporaryDirectory() as tmp:
            site, state, config, out = self.web(Path(tmp))
            for name in ('.htaccess', 'tools/pack_server.py', 'tools/zitrostats-pack.service'):
                self.assertEqual((site / name).read_bytes(), (install.ROOT / 'website' / name).read_bytes(), name)
            self.assertEqual(config['pack_server'], '')
            self.assertIn('PHP sends the archives', out)

    def test_archive_server_on(self):
        with tempfile.TemporaryDirectory() as tmp:
            site, state, config, out = self.web(Path(tmp), '--pack-server', '--pack-port', 8199,
                                                '--pack-user', 'soldatstats')
            self.assertEqual(config['pack_server'], 'http://127.0.0.1:8199')
            access = (site / '.htaccess').read_text('utf-8')
            self.assertIn('RewriteRule ^transfer/pack$ http://127.0.0.1:8199/pack [P,L,E=no-gzip:1]', access)
            self.assertNotIn(':8093', access)
            unit = (site / 'tools/zitrostats-pack.service').read_text('utf-8')
            self.assertIn('\nUser=soldatstats\n', unit)
            self.assertIn(f'\nExecStart=/usr/bin/python3 {site.as_posix()}/tools/pack_server.py '
                          f'--data {state.as_posix()} --listen 127.0.0.1:8199\n', unit)
            self.assertIn(f'\nReadWritePaths={state.as_posix()}\n', unit)
            self.assertNotIn('www-data', unit)
            self.assertEqual((site / 'tools/pack_server.py').read_bytes(),
                             (install.ROOT / 'website/tools/pack_server.py').read_bytes())
            self.assertIn('enable --now zitrostats-pack' if os.name == 'posix' else 'pack_server.py', out)

    def test_archive_server_checks(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for options in (('--pack-port', 80), ('--pack-user', 'bad user'), ('--pack-user', 'x\nGroup=root')):
                with self.subTest(options=options), self.assertRaises(ValueError):
                    self.web(root, '--pack-server', *options)
            with self.assertRaises(ValueError):
                self.web(root / 'with space', '--pack-server')
            self.assertFalse((root / 'site').exists())
            self.assertFalse((root / 'state').exists())
            # without the archive server any path is fine
            site, state, config, out = self.web(root / 'with space')
            self.assertEqual(config['pack_server'], '')

    def test_mail_worker(self):
        """7.7.0: the mail files are copied as they are; --mail-worker fills in the unit (Linux) or is refused."""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            site, state, config, out = self.web(root / 'plain')
            for name in ('tools/mail-worker.php', 'tools/mail.sql', 'tools/zitrostats-mail.service'):
                self.assertEqual((site / name).read_bytes(), (install.ROOT / 'website' / name).read_bytes(), name)
            self.assertTrue((site / 'assets/sounds').is_dir())
            if os.name != 'posix':
                with self.assertRaises(ValueError):
                    self.web(root / 'worker', '--mail-worker')
                self.assertFalse((root / 'worker').exists())
                return
            with patch.object(install.shutil, 'which', return_value='/usr/bin/php8.4'):
                site, state, config, out = self.web(root / 'worker', '--mail-worker', '--php-user', 'soldatstats')
            unit = (site / 'tools/zitrostats-mail.service').read_text('utf-8')
            self.assertIn('\nUser=soldatstats\n', unit)
            self.assertIn(f'\nExecStart=/usr/bin/php8.4 {site.as_posix()}/tools/mail-worker.php --loop', unit)
            self.assertIn(f'\nReadWritePaths={state.as_posix()}\n', unit)
            self.assertNotIn('www-data', unit)
            self.assertIn('enable --now zitrostats-mail', out)
            with patch.object(install.shutil, 'which', return_value='php'), self.assertRaises(ValueError):
                self.web(root / 'relative', '--mail-worker')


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
            for table in ('zs_maps','zs_server','zs_climb_decisions','zs_settings_requests'):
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
            cur.execute('INSERT INTO zs_settings_requests VALUES (7)')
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

    def test_server_id_reserved(self):
        """7.7.0 (audit I-02): a ServerID belongs to one installation, even before that one wrote anything; a retry of
        an installation whose folder was never made takes its reservation over."""
        with tempfile.TemporaryDirectory() as tmp:
            first, second, retry = Path(tmp) / 'first', Path(tmp) / 'second', Path(tmp) / 'retry'
            for root in (first, second, retry):
                root.mkdir()
                (root / 'server.ini').touch()
            self.setup_db('game', 'create', target=first)
            mark = (first / 'scripts/ZitroStats-Core/install-id').read_text('ascii').strip()
            self.assertRegex(mark, r'^[0-9a-f]{32}$')
            with self.assertRaisesRegex(ValueError, 'reserved by another installation'):
                self.setup_db('game', 'existing', target=second)
            self.assertFalse((second / 'scripts/ZitroStats-Core').exists())
            # a refused installation makes no SQL account (the check comes before CREATE USER)
            extra = self.id + 'x'
            with self.assertRaisesRegex(ValueError, 'reserved by another installation'):
                self.setup_db('game', 'existing', target=second, user=extra)
            with self.db.cursor() as cur:
                cur.execute('SELECT COUNT(*) FROM mysql.user WHERE User = %s', (extra,))
                left = cur.fetchone()[0]
                cur.execute("DROP USER IF EXISTS %s@'localhost'", (extra,))
            self.assertEqual(left, 0)
            with self.db.cursor() as cur:
                cur.execute(f'SELECT install_id FROM `{self.id}`.zs_server_ids WHERE server_id = 7')
                self.assertEqual(cur.fetchone()[0], mark)
                # an installation into retry/ that stopped after the reservation, before its folder was made
                cur.execute(f'UPDATE `{self.id}`.zs_server_ids SET path = %s, install_id = %s WHERE server_id = 7',
                            (str(retry / 'scripts' / 'ZitroStats-Core'), 'f' * 32))
            self.setup_db('game', 'existing', target=retry)
            mark = (retry / 'scripts/ZitroStats-Core/install-id').read_text('ascii').strip()
            with self.db.cursor() as cur:
                cur.execute(f'SELECT install_id FROM `{self.id}`.zs_server_ids WHERE server_id = 7')
                self.assertEqual(cur.fetchone()[0], mark)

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
