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
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
sys.path.append(str(Path(__file__).resolve().parent / 'website'))
import install
from site_without_database import Site


def cli(*args, passwords=()):
    with patch.object(sys, 'argv', ['install.py', *map(str, args)]), \
            patch.object(install.getpass, 'getpass', side_effect=passwords):
        install.main()


def setUpModule():
    """A checkout has at most the library of its own system: a stand-in for the other one."""
    for name in install.GAME_FILES:
        path = install.ROOT / name
        if not path.exists():
            path.write_bytes(b'stand-in')
            unittest.addModuleCleanup(path.unlink)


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
            (target / 'settings.example.ini').write_bytes(b'old template')
            (target / 'data').mkdir()
            (target / 'data/game.journal').write_bytes(b'private')
            cli('upgrade-game', root)
            backup, = (root / 'zitrostats-backups').iterdir()
            for name in install.GAME_FILES:
                self.assertEqual((backup / name).read_bytes(), b'old')
                self.assertEqual((target / name).read_bytes(), (install.ROOT / name).read_bytes())
            self.assertEqual((backup / 'settings.example.ini').read_bytes(), b'old template')
            self.assertEqual((target / 'settings.example.ini').read_bytes(), (install.ROOT / 'settings.example.ini').read_bytes())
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

    def test_a_locked_template_stops_nothing(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'server.ini').touch()
            target = root / 'scripts/ZitroStats-Core'
            target.mkdir(parents=True)
            for name in (*install.GAME_FILES, 'settings.example.ini'):
                (target / name).write_bytes(b'original')
            replace = os.replace
            def fault(src, dst):
                if dst.name == 'settings.example.ini':
                    raise PermissionError(13, 'locked file')
                return replace(src, dst)
            said = io.StringIO()
            with patch.object(install.os, 'replace', side_effect=fault), redirect_stdout(said):
                cli('upgrade-game', root)
            for name in install.GAME_FILES:
                self.assertEqual((target / name).read_bytes(), (install.ROOT / name).read_bytes())
            self.assertEqual((target / 'settings.example.ini').read_bytes(), b'original')
            self.assertIn('Program files upgraded', said.getvalue())
            self.assertIn('settings.example.ini could not be renewed (locked file)', said.getvalue())


class GameFilesTest(unittest.TestCase):
    """The game directory without a database."""
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve() / 'soldat server'
        self.root.mkdir()
        (self.root / 'server.ini').touch()
        self.target = self.root / 'scripts/ZitroStats-Core'

    def install(self, *options, passwords=(), euid=0, owner=(1001, 1002), chown=None):
        """Installs as the account euid into a directory of owner; what it prints and the calls of chown."""
        given = []
        def note(path, uid, gid, follow_symlinks=True):
            self.assertFalse(follow_symlinks)
            given.append((Path(path).relative_to(self.root).as_posix(), uid, gid))
        said = io.StringIO()
        with patch.object(install.os, 'geteuid', return_value=euid, create=True), \
                patch.object(install.os, 'chown', side_effect=chown or note, create=True), \
                patch.object(install, 'folder_owner', return_value=owner), redirect_stdout(said):
            cli('game', self.root, '--mode', 'ctf', '--server-id', 1, *options, passwords=passwords)
        return said.getvalue(), given

    def test_root_gives_the_files_to_the_owner_of_the_server(self):
        said, given = self.install()
        self.assertIn('the owner of the server directory', said)
        self.assertEqual({(uid, gid) for _, uid, gid in given}, {(1001, 1002)})
        names = {re.sub(r'^scripts/\.zitrostats-[^/]+/install', 'NEW', path) for path, _, _ in given}
        self.assertEqual(names, {'scripts', 'NEW', *('NEW/' + p.name for p in self.target.iterdir())})
        self.assertIn('NEW/settings.ini', names)

    def test_a_scripts_directory_that_was_there_stays_as_it_is(self):
        (self.root / 'scripts').mkdir()
        self.assertNotIn('scripts', [path for path, _, _ in self.install()[1]])

    def test_before_the_database(self):
        order = []
        def refuse(path, uid, gid, follow_symlinks=True):
            raise PermissionError('not permitted')
        with patch.object(install, 'prepare_database', side_effect=lambda *a: order.append('database')):
            with self.assertRaises(PermissionError):
                self.install('--mirror', '--db-setup', 'create', passwords=['game'], chown=refuse)
            self.assertEqual((order, self.target.exists()), ([], False))
            self.install('--mirror', '--db-setup', 'create', passwords=['game'],
                         chown=lambda *a, **kw: order.append('chown'))
        self.assertEqual((order[0], order[-1], order.count('database')), ('chown', 'database', 1))

    def test_a_server_directory_of_root(self):
        said, given = self.install(owner=(0, 0))
        self.assertEqual(given, [])
        self.assertIn("sudo chown -R <game account>: '%s'" % self.target, said)

    def test_an_ordinary_account(self):
        said, given = self.install(euid=1000)
        self.assertEqual(given, [])
        self.assertNotIn('chown', said)
        self.assertNotIn('belong', said)

    def test_template_and_team_balance(self):
        for mode in ('ctf', 'tw', 'rscs', 'climb', 'mixed'):
            with self.subTest(mode=mode):
                said = self.install('--mode', mode)[0]
                self.assertEqual((self.target / 'settings.example.ini').read_bytes(),
                                 (install.ROOT / 'settings.example.ini').read_bytes())
                settings = (self.target / 'settings.ini').read_text('utf-8')
                self.assertEqual('\n[Balance]\nEnabled = 1\n' in settings, mode not in ('climb', 'mixed'))
                self.assertIn('settings.example.ini beside settings.ini', said)
                self.assertIn('ConfirmPassword under [Admin]', said)
                shutil.rmtree(self.target)

    def test_refused_before_a_password_is_asked(self):
        with self.assertRaisesRegex(ValueError, '--live requires'):
            self.install('--mirror', '--live')
        self.target.mkdir(parents=True)
        with self.assertRaisesRegex(ValueError, 'there already.*upgrade-game'):
            self.install('--mirror')


class ScriptTest(unittest.TestCase):
    """A run of a script: the passwords from --answers, the settings from files and --set, and no question at the console."""

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        (self.root / 'server.ini').touch()
        self.file = self.root / 'answers.json'

    def answers(self, text):
        self.file.write_text(text if isinstance(text, str) else json.dumps(text), 'utf-8')
        self.file.chmod(0o600)
        return '--answers', self.file

    def silent(self, *args):
        out = io.StringIO()
        with patch('builtins.input', side_effect=AssertionError('a question')), redirect_stdout(out):
            cli(*args)      # and getpass has nothing to give
        return out.getvalue()

    def game(self, *options):
        said = self.silent('game', self.root, '--server-id', 4, *options)
        return (self.root / 'scripts/ZitroStats-Core/settings.ini').read_bytes(), said

    def test_the_settings_of_another_server(self):
        theirs = self.root / 'theirs.ini'
        theirs.write_bytes(b'; my server\r\n[MySQL]\r\nServerID = 1\r\nEngine = mirror\r\nHost = old\r\nPassword = old\r\nServerKey=k\r\n'
                           b'WebsiteTables = 0\r\n\r\n[climb]\r\nenabled=0\r\nTeam = 3 ; red\r\nCountCombatStats = 1\r\n\r\n[HUD] ; the panel\r\n'
                           b';DefaultOn = 1\r\nDefaultOn = 0\r\n[Messages]\r\nWelcome = Witaj na mapie \xbf\xf3\xb3w\r\n[Admin]\r\nConfirmPassword = x\r\n')
        got, said = self.game('--mode', 'climb', '--mysql-primary', '--host', '10.0.0.5', '--settings', theirs, '--set', 'HUD.RefreshSeconds=5',
                              '--set', 'Messages.WebsiteUrl=https://a.example/?x=1', '--set', 'Rights.Admins=', *self.answers({'game_database_password': "new'Ł"}))
        self.assertEqual(got.replace(b'\r\n', b'\n'),
                         b'; my server\n[MySQL]\nServerID = 4\nEngine = mysql-primary\nHost = 10.0.0.5\nPassword = new\'\xc5\x81\nServerKey=k\nWebsiteTables = 0\n'
                         b'Port = 3306\nDatabase = soldat_stats\nUser = zitrostats\nFullJson = 1\n\n[climb]\nEnabled = 1\nTeam = 3 ; red\nCountCombatStats = 0\n'
                         b'MySQLTables = 1\nReplaysToMySQL = 1\nWebLiveMotion = 0\nBoostGrenadeKits = 1\n\n[HUD] ; the panel\n;DefaultOn = 1\nDefaultOn = 0\n'
                         b'RefreshSeconds = 5\n[Messages]\nWelcome = Witaj na mapie \xbf\xf3\xb3w\nWebsiteUrl = https://a.example/?x=1\n[Admin]\nConfirmPassword = x\n'
                         b'\n[Mail]\nEnabled = 1\nMethod = website\n\n[Rights]\nAdmins = \n')
        self.assertNotIn('Add ConfirmPassword', said)
        self.assertNotIn('new', said)

    def test_what_a_script_gets_wrong(self):
        self.answers('{}')
        for options, words in ((['--set', 'HUD=1'], 'Section.Key=Value, not HUD'), (['--set', 'mysql.PASSWORD=x'], r'\[mysql\] PASSWORD has an option of its own'),
                               (['--settings', self.file], 'no \\[section\\]')):
            with self.subTest(options=options), self.assertRaisesRegex(ValueError, words):
                self.game('--mode', 'dm', *options)
        for text, words in (('{"game_database_password": "secret"', 'needs a JSON object'), ('["secret"]', 'needs a JSON object'), ('{"panel_admin": 1}', 'needs a JSON object'),
                            ('{"game_password": "secret"}', 'nothing asks for game_password'), ('{}', 'nothing about game_database_password'),
                            ('{"game_database_password": ""}', 'Give game_database_password a non-empty')):
            with self.subTest(text=text), self.assertRaisesRegex(ValueError, words) as failure:
                self.game('--mode', 'dm', '--mirror', *self.answers(text))
            self.assertNotIn('secret', str(failure.exception))
        self.assertFalse((self.root / 'scripts').exists())

    @unittest.skipUnless(os.name == 'posix', 'the modes of files are for Linux')
    def test_a_file_others_may_read(self):
        options = self.answers({'game_database_password': 'x'})
        self.file.chmod(0o640)
        with self.assertRaisesRegex(ValueError, 'chmod 600'):
            self.game('--mode', 'dm', '--mirror', *options)

    def test_a_website_like_another_one(self):
        old, state, setups = self.root / 'old', self.root / 'state', []
        for name in ('community.json', 'mail.json', 'rating-key.php', 'webchat-1.json', 'map-uploads-1.json', 'music/a.mp3'):
            (old / name).parent.mkdir(parents=True, exist_ok=True)
            (old / name).write_text('old ' + name)
        state.mkdir()
        (state / 'mail.json').write_text('mine')
        def setup(command, **kw):
            setups.append(json.loads(kw['input']))
            return subprocess.CompletedProcess(command, 0)
        given = {'website_database_password': 'w', 'panel_admin': 'Szef', 'panel_password': 'long enough', 'game_database_password': 'for another command'}
        with patch.object(install.subprocess, 'run', side_effect=setup), patch.object(install.shutil, 'which', return_value='/usr/bin/php'), \
                patch.object(sys, 'stdin', io.StringIO(json.dumps(given))):
            said = self.silent('web', self.root / 'site', '--server-id', 1, '--server-name', 'Test', '--mode', 'climb', '--data-dir', state,
                               '--panel-settings', old, '--answers', '-')
        self.assertEqual((setups[0]['config']['db']['pass'], setups[0]['admin'], setups[0]['password']), ('w', 'Szef', 'long enough'))
        self.assertEqual({str(p.relative_to(state)).replace(os.sep, '/'): p.read_text() for p in state.rglob('*') if p.is_file()},
                         {'community.json': 'old community.json', 'mail.json': 'mine', 'map-uploads-1.json': 'old map-uploads-1.json', 'music/a.mp3': 'old music/a.mp3'})
        self.assertIn('3 files with the settings of the panel', said)

    def test_every_file_of_the_panel_is_known(self):
        """A new file of the private folder is a setting (PANEL_SETTINGS) or stands here: what belongs to the database or is made again."""
        other = ('mail-worker', 'map-files', 'merges-done', 'rating-key', 'map-packages-shelf-', 'chat-hidden-', 'webchat-')
        names = set()
        for path in (install.ROOT / 'website').rglob('*.php'):
            names |= set(re.findall(r"write_site_file\('([a-z-]+)", path.read_text('utf-8')))
        self.assertGreater(len(names), 20)
        self.assertEqual(sorted(n for n in names if n not in other and not any(re.split(r'[.*]', p)[0] == n for p in install.PANEL_SETTINGS)), [])


class MySqlTest(unittest.TestCase):
    """The automatic setup is for MariaDB: on MySQL it changes nothing and says what to do."""

    def refused(self, *args, passwords):
        asked = []
        class Session:
            def __init__(self, **kw):
                pass
            def __enter__(self):
                return self
            def __exit__(self, *failure):
                return False
            def cursor(self):
                return self
            def execute(self, sql, values=None):
                asked.append(sql)
            def fetchone(self):
                return '8.4.7', 'root@localhost'
        driver = (install.argparse.Namespace(MySQLError=ConnectionError), install.argparse.Namespace(MULTI_STATEMENTS=0),
                  Session, {})
        with patch.object(install, 'setup_driver', return_value=driver), self.assertRaises(ValueError) as refusal:
            cli(*args, '--database', 'soldat_one', '--user', 'zs_game', passwords=passwords)
        self.assertEqual(asked, ['SELECT VERSION(), CURRENT_USER()'])
        return str(refusal.exception)

    def test_commands_for_the_account_of_the_game(self):
        user = ("  CREATE USER 'zs_game'@'localhost' IDENTIFIED BY '...';\n"
                "  GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX ON `soldat\\_one`.* TO 'zs_game'@'localhost';\n")
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / 'server.ini').touch()
            said = self.refused('game', tmp, '--mode', 'ctf', '--server-id', 2, '--mirror', '--db-setup', 'create',
                                passwords=['the secret', ''])
            self.assertIn('  CREATE DATABASE `soldat_one` CHARACTER SET utf8mb4;\n' + user, said)
            self.assertIn('Nothing is installed yet: then run the same install.py game without --db-setup.', said)
            self.assertNotIn('the secret', said)
            self.assertFalse((Path(tmp) / 'scripts/ZitroStats-Core').exists())
        said = self.refused('database', '--role', 'game', '--db-setup', 'existing', passwords=['the secret', ''])
        self.assertIn(user, said)
        self.assertNotIn('CREATE DATABASE', said)

    def test_the_account_of_the_website(self):
        said = self.refused('database', '--role', 'web', '--db-setup', 'existing', passwords=['the secret', ''])
        self.assertIn('install.py grants', said)
        self.assertNotIn('CREATE USER', said)


class WebFilesTest(unittest.TestCase):
    """The website's files and the optional archive server, without a database (setup.php is not run)."""

    def web(self, root, *options, more=(), php='/usr/bin/php'):
        """php: where the PHP of this machine is found (None: nowhere)."""
        site, state = root / 'site', root / 'state'
        setups, out = [], io.StringIO()
        def setup(command, **kw):
            self.assertEqual(command[0], php)
            setups.append(json.loads(kw['input']))
            return subprocess.CompletedProcess(command, 0)
        with patch.object(install.subprocess, 'run', side_effect=setup), \
                patch.object(install.shutil, 'which', return_value=php), \
                patch('builtins.input', return_value='admin'), redirect_stdout(out):
            cli('web', site, '--server-id', 7, '--server-name', 'Test', '--mode', 'climb', '--data-dir', state,
                *options, passwords=['database secret', 'panel secret', 'panel secret', *more])
        self.assertEqual(len(setups), 1)
        return site, state, setups[0]['config'], out.getvalue()

    def test_php_is_looked_for_before_the_passwords(self):
        with tempfile.TemporaryDirectory() as tmp:
            with patch.object(install, 'secret', side_effect=AssertionError('a password was asked for')), \
                    self.assertRaisesRegex(ValueError, r'PHP CLI was not found \(php\).*--php'):
                self.web(Path(tmp), php=None)
            self.assertEqual(list(Path(tmp).iterdir()), [])
            self.assertIn('run "/opt/php/bin/php ', self.web(Path(tmp), php='/opt/php/bin/php')[3])

    def test_archive_server_off(self):
        with tempfile.TemporaryDirectory() as tmp:
            site, state, config, out = self.web(Path(tmp))
            for name in ('.htaccess', 'robots.txt', 'tools/pack_server.py', 'tools/zitrostats-pack.service'):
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
            self.assertIn('a2enmod rewrite headers proxy proxy_http ' if os.name == 'posix' else 'mod_rewrite, mod_proxy ', out)

    def test_upgrade_in_place(self):
        """upgrade-web: the program is replaced, what is not of a release stays, the old files wait beside the website."""
        with tempfile.TemporaryDirectory() as tmp:
            site = self.web(Path(tmp), '--pack-server', '--pack-port', 8199, '--pack-user', 'soldatstats')[0]
            own = {'config.php': "<?php return ['own' => 1];", 'admins.php': '<?php return [];', 'data/private.json': '{}',
                   'assets/replay-sprites/own.png': 'picture'}
            old = {'lib/bootstrap.php': "<?php define('ZS_WEB_VERSION', '7.0.0');", 'pages/gone.php': '<?php // no page of this release',
                   'pages/map.php': '<?php // the old page'}
            for name, text in (own | old).items():
                (site / name).parent.mkdir(parents=True, exist_ok=True)
                (site / name).write_text(text, 'utf-8')
            out = io.StringIO()
            with redirect_stdout(out):
                cli('upgrade-web', site)
            for name, text in own.items():
                self.assertEqual((site / name).read_text('utf-8'), text, name)
            for name in ('lib/bootstrap.php', 'pages/map.php', 'index.php', 'assets/app.js', 'tools/pack_server.py'):
                self.assertEqual((site / name).read_bytes(), (install.ROOT / 'website' / name).read_bytes(), name)
            self.assertFalse((site / 'pages/gone.php').exists())
            self.assertIn('http://127.0.0.1:8199/pack', (site / '.htaccess').read_text('utf-8'))
            kept = [p for p in Path(tmp).iterdir() if p.name.startswith('site-7.0.0-')]
            self.assertEqual(len(kept), 1)
            for name, text in old.items():
                self.assertEqual((kept[0] / name).read_text('utf-8'), text, name)
            self.assertFalse((kept[0] / 'config.php').exists())
            self.assertIn(f'from 7.0.0 to {install.web_version(site)}', out.getvalue())
            # a folder without a website, and the website of the release itself
            for wrong in (Path(tmp) / 'state', install.ROOT / 'website'):
                with self.subTest(wrong=wrong), self.assertRaises(ValueError):
                    cli('upgrade-web', wrong)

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
            site, state, config, out = self.web(root / 'worker', '--mail-worker', '--php-user', 'soldatstats',
                                                php='/usr/bin/php8.4')
            unit = (site / 'tools/zitrostats-mail.service').read_text('utf-8')
            self.assertIn('\nUser=soldatstats\n', unit)
            self.assertIn(f'\nExecStart=/usr/bin/php8.4 {site.as_posix()}/tools/mail-worker.php --loop', unit)
            self.assertIn(f'\nReadWritePaths={state.as_posix()}\n', unit)
            self.assertNotIn('www-data', unit)
            self.assertIn('enable --now zitrostats-mail', out)
            # the sandbox of the unit keeps sendmail from the queue: the way out is the SMTP server
            self.assertIn('NoNewPrivileges=true', unit)
            self.assertIn('127.0.0.1, port 25', out)
            with self.assertRaises(ValueError):
                self.web(root / 'relative', '--mail-worker', php='php')

    def test_antifake_files(self):
        """7.10.0 (INS-01, INS-02): the AntiFake files are copied as they are; --antifake-file writes the panel's
        connection file only when it is missing (JSON, a random audit key) and points config.php at it; the files
        stay outside the site; --antifake-worker fills in its unit (Linux) or is refused."""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            site, state, config, out = self.web(root / 'plain')
            for name in ('antifake.sample.php', 'lib/antifake.php', 'lib/antifake_codec.php', 'lib/antifake_index.php',
                         'lib/antifake_check.php', 'lib/antifake_archive.php', 'lib/antifake_similarity.php', 'lib/lang_antifake.php',
                         'tools/antifake.sql', 'tools/antifake-site.sql', 'tools/antifake-worker.php',
                         'tools/zitrostats-antifake.service'):
                self.assertEqual((site / name).read_bytes(), (install.ROOT / 'website' / name).read_bytes(), name)
            self.assertNotIn('antifake_file', config)
            self.assertNotIn('AntiFake', out)
            panel = root / 'etc' / 'web-af.json'
            site, state, config, out = self.web(root / 'one', '--antifake-file', panel, more=['af panel secret'])
            self.assertEqual(config['antifake_file'], str(panel.resolve()))
            written = json.loads(panel.read_text('utf-8'))
            self.assertEqual(written['db'], {'host': '127.0.0.1', 'port': 3306, 'name': 'soldat_antifake',
                                             'user': 'zs_www_af', 'pass': 'af panel secret'})
            self.assertEqual((written['servers'], written['codepage']), ({'7': 7}, 1250))
            self.assertRegex(written['audit_key'], r'^[0-9a-f]{64}$')
            self.assertIn('install.py antifake --db-setup existing', out)
            # an existing file is kept as it is, and nothing is asked for it
            before = panel.read_bytes()
            site, state, config, out = self.web(root / 'two', '--antifake-file', panel)
            self.assertEqual((panel.read_bytes(), config['antifake_file']), (before, str(panel.resolve())))
            for where, options in ((root / 'in', ('--antifake-file', root / 'in' / 'site' / 'af.json')),
                                   (root / 'data', ('--antifake-file', root / 'data' / 'state' / 'af.json')),
                                   (root / 'names', ('--antifake-file', panel, '--panel-user', 'root')),
                                   (root / 'same', ('--antifake-file', panel, '--reader-user', 'zs_af_worker')),
                                   (root / 'db', ('--antifake-file', panel, '--af-database', 'soldat_stats'))):
                with self.subTest(options=options), self.assertRaises(ValueError):
                    self.web(where, *options, more=['af panel secret'])
                self.assertFalse((where / 'site').exists())
            if os.name != 'posix':
                with self.assertRaises(ValueError):
                    self.web(root / 'worker', '--antifake-worker', '--antifake-worker-config', root / 'etc' / 'af-worker.json')
                self.assertFalse((root / 'worker').exists())
                self.assertFalse((root / 'etc' / 'af-worker.json').exists())
                return
            worker = root / 'etc' / 'af-worker.json'
            site, state, config, out = self.web(root / 'worker', '--antifake-worker', '--antifake-worker-config', worker,
                                                more=['reader secret', 'worker secret'], php='/usr/bin/php8.5')
            with self.assertRaises(ValueError):
                self.web(root / 'pool', '--antifake-worker', '--antifake-user', 'www-data')
            unit = (site / 'tools/zitrostats-antifake.service').read_text('utf-8')
            self.assertIn('\nUser=soldataf\n', unit)
            self.assertIn(f'\nEnvironment=ZS_AF_WORKER_CONFIG={worker.resolve().as_posix()}\n', unit)
            self.assertIn(f'\nExecStart=/usr/bin/php8.5 {site.as_posix()}/tools/antifake-worker.php --loop', unit)
            self.assertEqual(worker.stat().st_mode & 0o777, 0o600)
            self.assertIn('enable --now zitrostats-antifake', out)

    def test_antifake_files_of_a_running_website(self):
        """install.py antifake writes the files that install.py web would, without the numbers of the servers, and prints
        what is left: the line of config.php, the rights, the three lines of the unit as the release has them."""
        for option in ('--antifake-file', '--antifake-worker-config'):
            with self.subTest(option=option), self.assertRaisesRegex(ValueError, 'outside the website'):
                cli('antifake', '--db-setup', 'existing', option, install.ROOT / 'website/data/af.json')
        with tempfile.TemporaryDirectory() as tmp:
            panel, worker = Path(tmp) / 'etc/antifake.json', Path(tmp) / 'etc/af-worker.json'
            args = install.argparse.Namespace(host='127.0.0.1', port=3307, af_database='soldat_antifake', database='soldat_stats',
                                              panel_user='zs_www_af', worker_user='zs_af_worker', reader_user='zs_af_reader')
            def write(passwords):
                out = io.StringIO()
                with patch.object(install.os, 'name', 'posix'), redirect_stdout(out):
                    install.antifake_site_files(args, panel, worker, passwords)
                return out.getvalue()
            out = write({'panel': 'p secret', 'worker': 'w secret', 'reader': 'r secret'})
            self.assertEqual(out.count(': written.\n'), 2)
            self.assertNotIn(' secret', out)
            files = [json.loads(path.read_text('utf-8')) for path in (panel, worker)]
            self.assertEqual([files[0]['db']['pass'], files[1]['reader']['pass'], files[1]['writer']['pass']], ['p secret', 'r secret', 'w secret'])
            self.assertEqual([f['servers'] for f in files], [{}, {}])
            self.assertIn(f"\n  'antifake_file' => '{panel.as_posix()}',\n", out)
            self.assertIn(f'\n  Environment=ZS_AF_WORKER_CONFIG={worker}\n', out)
            unit = (install.ROOT / 'website/tools/zitrostats-antifake.service').read_text('utf-8')
            for line in ('User=', 'ExecStart='):
                self.assertIn('\n' + re.search(rf'\n  ({line}.*\n)', out)[1], unit)
            for command in ('chgrp www-data', 'useradd --system', 'chown soldataf:', 'enable --now zitrostats-antifake'):
                self.assertIn(command, out)
            if os.name == 'posix':
                self.assertEqual([path.stat().st_mode & 0o777 for path in (panel, worker)], [0o640, 0o600])
            before = [path.read_bytes() for path in (panel, worker)]
            self.assertEqual(write({'panel': 'other', 'worker': 'other', 'reader': 'other'}).count('left as it is.\n'), 2)
            self.assertEqual([path.read_bytes() for path in (panel, worker)], before)

    def test_antifake_worker_settings(self):
        """7.10.0 (INS-02): the worker's settings - both accounts, the periods of the archive (365 and 400 days), the
        switches of the site - written once (0600) and never over an existing file; its unit filled in."""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            args = install.argparse.Namespace(host='127.0.0.1', port=3307, af_database='soldat_antifake', database='soldat_stats',
                                              panel_user='zs_www_af', worker_user='zs_af_worker', reader_user='zs_af_reader',
                                              server_id=2)
            worker = root / 'etc' / 'af-worker.json'
            install.antifake_files(args, None, worker, {'reader': 'r secret', 'worker': 'w secret'})
            data = json.loads(worker.read_text('utf-8'))
            self.assertEqual(data['reader'], {'host': '127.0.0.1', 'port': 3307, 'name': 'soldat_antifake', 'user': 'zs_af_reader', 'pass': 'r secret'})
            self.assertEqual(data['writer']['user'], 'zs_af_worker')
            self.assertEqual((data['archive_visit_days'], data['archive_day_days'], data['stats_db'], data['servers']),
                             (365, 400, 'soldat_stats', {'2': 2}))
            # E2, decision 0: the worker gets the panel's switches through the database, no path of the website
            self.assertEqual(set(data), {'reader', 'writer', 'stats_db', 'codepage', 'servers', 'archive_visit_days', 'archive_day_days'})
            with self.assertRaises(FileExistsError):
                install.antifake_files(args, None, worker, {'reader': 'x', 'worker': 'y'})
            self.assertEqual(json.loads(worker.read_text('utf-8'))['writer']['pass'], 'w secret')
            stage = root / 'stage'
            (stage / 'tools').mkdir(parents=True)
            (stage / 'tools/zitrostats-antifake.service').write_bytes(
                (install.ROOT / 'website/tools/zitrostats-antifake.service').read_bytes())
            install.antifake_setup(stage, 'afworker', Path('/srv/site'), '/usr/bin/php8.5', Path('/etc/zs/af.json'))
            unit = (stage / 'tools/zitrostats-antifake.service').read_text('utf-8')
            for line in ('User=afworker', 'Environment=ZS_AF_WORKER_CONFIG=/etc/zs/af.json',
                         'ExecStart=/usr/bin/php8.5 /srv/site/tools/antifake-worker.php --loop --quiet --max-seconds=3600'):
                self.assertIn('\n' + line + '\n', unit)
            self.assertNotIn('\nUser=soldataf\n', unit)
            # no group of the website for the worker (it never reads data_dir), in the unit and in the hints
            self.assertNotIn('Group=', unit)
            self.assertNotIn('usermod', (install.ROOT / 'install.py').read_text('utf-8'))


class WebsiteGrantsTest(unittest.TestCase):
    def test_password_login_right_comes_first(self):
        """DROP PROCEDURE takes the website's right to check a password: it comes back at once, before the files that
        could stop the import (the login with the password of the game would be gone until the next one)."""
        args = install.argparse.Namespace(database='soldat_stats', user='zs_www', account_host='localhost')
        for mariadb in (False, True):
            with self.subTest(mariadb=mariadb):
                sql = '\n'.join(install.website_grants(args, mariadb))
                self.assertEqual(len(re.findall(r'^CREATE (?:OR REPLACE )?PROCEDURE ', sql, re.M)), 1)
                self.assertEqual(sql.count('DROP PROCEDURE'), 0 if mariadb else 1)
                right = sql.index('GRANT EXECUTE ON PROCEDURE `soldat_stats`.zs_web_check_player')
                self.assertLess(sql.index('PROCEDURE zs_web_check_player('), right)
                self.assertLess(right, sql.index('CREATE TABLE IF NOT EXISTS zs_web_members'))


class SqlFileTest(unittest.TestCase):
    def test_the_file_says_what_the_screen_says(self):
        """--output: the same text, UTF-8 without a mark at the beginning and with LF, and the command that applies it"""
        for command in ('grants', 'antifake-grants'):
            with self.subTest(command=command), tempfile.TemporaryDirectory() as temp:
                shown, said = io.StringIO(), io.StringIO()
                file = Path(temp) / 'rights of the site.sql'
                with redirect_stdout(shown):
                    cli(command)
                with redirect_stdout(said):
                    cli(command, '--output', file)
                data = file.read_bytes()
                self.assertEqual(data.decode('utf-8'), shown.getvalue())
                self.assertTrue(data.startswith(b'USE `'))
                self.assertNotIn(b'\r', data)
                self.assertIn(f'-e "source {file.as_posix()}"', said.getvalue())
                self.assertNotIn('GRANT', said.getvalue())


class AntiFakeGrantsTest(unittest.TestCase):
    """7.10.0 (INS-02, SEC-01): the grants of the AntiFake branch and the check of an existing account's rights."""

    def args(self, **kw):
        values = dict(af_database='soldat_antifake', database='soldat_stats', panel_user='zs_www_af',
                      worker_user='zs_af_worker', reader_user='zs_af_reader', account_host='localhost')
        values.update(kw)
        return install.argparse.Namespace(**values)

    def test_every_table_of_the_website_has_rights(self):
        """A new table in the SQL of the website without a line in WEB_RIGHTS would stay closed to the website."""
        for name in ('security.sql', 'community.sql', 'mail.sql', 'tele.sql'):
            tables = install.sql_tables(name)
            self.assertTrue(tables, name)
            self.assertEqual([t for t in tables if t not in install.PUBLIC_TABLES and 'SELECT' not in install.WEB_RIGHTS.get(t, '')], [], name)

    def test_printed_grants(self):
        out = io.StringIO()
        with redirect_stdout(out):
            cli('antifake-grants')
        sql = out.getvalue()
        self.assertIn('CREATE TABLE IF NOT EXISTS afa_visits', sql)
        self.assertIn('CREATE TABLE IF NOT EXISTS zs_afpub_accounts', sql)
        for table in install.AF_SOURCE_TABLES:
            self.assertIn(f"GRANT SELECT ON `soldat_antifake`.`{table}` TO 'zs_af_reader'@'localhost';", sql)
        self.assertIn("GRANT SELECT,INSERT,DELETE ON `soldat_antifake`.`afx_audit` TO 'zs_af_worker'@'localhost';", sql)
        self.assertIn("GRANT SELECT,INSERT ON `soldat_antifake`.`afx_audit` TO 'zs_www_af'@'localhost';", sql)
        self.assertIn("GRANT SELECT ON `soldat_antifake`.`afa_visits` TO 'zs_www_af'@'localhost';", sql)
        self.assertIn("GRANT SELECT (server_id,profile_id,name,site_steam,steam_id) ON `soldat_stats`.`zs_players` "
                      "TO 'zs_af_worker'@'localhost';", sql)
        self.assertIn("ALTER USER 'zs_www_af'@'localhost' WITH MAX_STATEMENT_TIME 10;", sql)
        self.assertIn("ALTER USER 'zs_af_reader'@'localhost' WITH MAX_STATEMENT_TIME 30;", sql)
        for line in sql.splitlines():
            if "'zs_www_af'@" in line or "'zs_af_worker'@" in line:
                self.assertNotIn('af_db_', line)
            if "'zs_af_reader'@" in line and line.startswith('GRANT'):
                self.assertTrue(line.startswith('GRANT SELECT ON `soldat_antifake`.`af_'), line)
            if line.startswith('GRANT') and ('af_web_' in line or 'zs_account_' in line):
                self.fail('af_web_* and the shared accounts only where the table is: ' + line)
        self.assertEqual(sql.count("table_name='af_web_requests'"), 1)
        # the computers of the accounts: as hashes, for the worker alone
        for table, columns in (('zs_account_aliases', 'alias_key,account_id'), ('zs_account_computers', 'computer,account_id'),
                               ('zs_account_members', 'server_id,profile_id,born,account_id')):
            self.assertIn(f"GRANT SELECT ({columns}) ON `soldat_stats`.`{table}` TO ''zs_af_worker''@''localhost''", sql)
            self.assertEqual(sql.count(f'`{table}`'), 1)
            self.assertNotIn(table, install.WEB_RIGHTS)
            self.assertNotIn(table, install.PUBLIC_TABLES)
        for bad in (dict(panel_user='zs_af_worker'), dict(af_database='soldat_stats'), dict(reader_user='root'),
                    dict(worker_user='x;DROP'), dict(account_host="local'host")):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                list(install.antifake_grants(self.args(**bad)))

    def test_existing_account_rights(self):
        args = self.args()
        usage = ("GRANT USAGE ON *.* TO `u`@`localhost` IDENTIFIED BY PASSWORD '*0' WITH MAX_STATEMENT_TIME 10.000000",)
        good = {
            'worker': [usage, ('GRANT SELECT, INSERT, UPDATE, DELETE ON `soldat_antifake`.`afx_accounts` TO `u`@`localhost`',),
                       ('GRANT SELECT, INSERT, DELETE ON `soldat_antifake`.`afx_audit` TO `u`@`localhost`',),
                       ('GRANT SELECT (`server_id`, `profile_id`, `name`, `site_steam`, `steam_id`) ON `soldat_stats`.`zs_players` '
                        'TO `u`@`localhost`',),
                       ('GRANT SELECT (`alias_key`, `account_id`) ON `soldat_stats`.`zs_account_aliases` TO `u`@`localhost`',),
                       ('GRANT SELECT, INSERT, UPDATE, DELETE ON `soldat_stats`.`zs_afpub_state` TO `u`@`localhost`',)],
            'panel': [usage, ('GRANT SELECT ON `soldat_antifake`.`afa_days` TO `u`@`localhost`',),
                      ('GRANT SELECT, INSERT ON `soldat_antifake`.`af_web_requests` TO `u`@`localhost`',)],
            'reader': [usage, ('GRANT SELECT ON `soldat_antifake`.`af_db_profiles` TO `u`@`localhost`',)]}
        for role, rows in good.items():
            install.check_antifake_grants(rows, args, role)
        bad = {
            'worker': ['GRANT SELECT (`points`) ON `soldat_stats`.`zs_players` TO `u`@`localhost`',
                       'GRANT SELECT ON `soldat_stats`.`zs_players` TO `u`@`localhost`',
                       'GRANT SELECT (`net`) ON `soldat_stats`.`zs_account_computers` TO `u`@`localhost`',
                       'GRANT UPDATE ON `soldat_antifake`.`afx_audit` TO `u`@`localhost`',
                       'GRANT SELECT ON `soldat_antifake`.`af_db_meta` TO `u`@`localhost`',
                       'GRANT SELECT ON `soldat_antifake`.`af_web_servers` TO `u`@`localhost`'],
            'panel': ['GRANT SELECT ON `soldat\\_antifake`.* TO `u`@`localhost`',
                      'GRANT UPDATE ON `soldat_antifake`.`afx_jobs` TO `u`@`localhost`',
                      'GRANT INSERT ON `soldat_antifake`.`afa_state` TO `u`@`localhost`',
                      'GRANT SELECT ON `soldat_antifake`.`af_db_profiles` TO `u`@`localhost`',
                      'GRANT SELECT ON `soldat_stats`.`zs_afpub_accounts` TO `u`@`localhost`',
                      'GRANT SELECT ON `soldat_antifake`.`afx_accounts` TO `u`@`localhost` WITH GRANT OPTION',
                      'GRANT `af_role` TO `u`@`localhost`'],
            'reader': ['GRANT SELECT, INSERT ON `soldat_antifake`.`af_db_meta` TO `u`@`localhost`',
                       'GRANT SELECT ON `soldat_antifake`.`afx_state` TO `u`@`localhost`',
                       'GRANT SELECT ON `soldat_antifake`.`af_web_shared` TO `u`@`localhost`']}
        for role, lines in bad.items():
            for line in lines:
                with self.subTest(role=role, line=line), self.assertRaisesRegex(ValueError, f'outside the AntiFake {role} role'):
                    install.check_antifake_grants([usage, (line,)], args, role)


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
            # 7.12.0: the fight log, made by the game's account (the library's first pass with [FightLog] Enabled = 1)
            cur.execute('CREATE TABLE zs_fights (server_id INT, fight_id BIGINT, detail VARBINARY(4096))')
            cur.execute('CREATE TABLE zs_fight_state (server_id INT, fights BIGINT)')
            cur.execute('CREATE TABLE zs_fight_accounts (server_id INT, first_id INT)')
            cur.execute('INSERT INTO zs_fights VALUES (7, 1, 0x0102)')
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
        if os.environ.get('ZITRO_TEST_PHP'):
            self.assertIn('Website setup failed at: tables and grants. ', self.failed_setup(self.writer, self.pw))
            self.assertIn('Website setup failed at: database connection. ', self.failed_setup(self.writer, 'wrong'))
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
                self.check_start_page(site, Path(tmp))
        with self.connect(self.web, self.pw) as web, web.cursor() as cur:
            cur.execute(f'USE `{self.id}`')
            cur.execute('SELECT profile_id,points,kills FROM zs_players')
            self.assertEqual(cur.fetchall(), ((34,878,0),))
            # with the names: the website's SQL adds columns to the game's tables (tele.sql: payload)
            cur.execute('INSERT INTO zs_climb_decisions (server_id) VALUES (7)')
            cur.execute('INSERT INTO zs_settings_requests (server_id) VALUES (7)')
            cur.execute('CALL zs_web_check_player(7,34,%s,%s)', ('a','b'))
            self.assertEqual(cur.fetchone()[0], 0)
            cur.execute('SELECT salt FROM zs_player_credentials LIMIT 0')
            for statement in ('SELECT verifier FROM zs_player_credentials LIMIT 0',
                              'SELECT hash_value FROM zs_accounts LIMIT 0',
                              'UPDATE zs_players SET points=0 WHERE 1=0'):
                with self.assertRaises(self.driver.MySQLError):
                    cur.execute(statement)
            # the fight log: the website reads it and changes nothing of it
            cur.execute('SELECT server_id, fight_id, detail FROM zs_fights')
            self.assertEqual(cur.fetchall(), ((7, 1, b'\x01\x02'),))
            cur.execute('SELECT fights FROM zs_fight_state LIMIT 0')
            cur.execute('SELECT first_id FROM zs_fight_accounts LIMIT 0')
            for statement in ('DELETE FROM zs_fights WHERE 1=0', 'UPDATE zs_fight_state SET fights=0 WHERE 1=0',
                              'INSERT INTO zs_fight_accounts VALUES (7, 1)'):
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

    def failed_setup(self, user, password):
        """The website is installed over a database that is not ready for it: what its setup says."""
        run, said = subprocess.run, []
        def setup(command, **kw):
            done = run(command, input=kw['input'], capture_output=True)
            said.append(done.stderr.decode())
            done.check_returncode()
        with tempfile.TemporaryDirectory() as tmp, patch('builtins.input', return_value='paneladmin'), \
                patch.object(install.subprocess, 'run', side_effect=setup), self.assertRaises(subprocess.CalledProcessError):
            cli('web', Path(tmp) / 'web', '--server-id', 7, '--server-name', 'Test', '--mode', 'climb',
                '--data-dir', Path(tmp) / 'private', '--port', self.port, '--database', self.id, '--user', user,
                '--php', os.environ['ZITRO_TEST_PHP'], passwords=(password, 'panel secret', 'panel secret'))
        return said[0]

    def check_start_page(self, site, private):
        """The installed website opens for a guest: a page with its preview and its icon, without a session."""
        server = Site(os.environ['ZITRO_TEST_PHP'], site, private)
        try:
            status, headers, page = server.ask('/index.php', Accept_Language='en')
            self.assertEqual((status, headers.get('set-cookie'), headers['cache-control']), (200, None, 'private, max-age=60'))
            self.assertIn('<meta property="og:title" content="ZitroStats"><meta property="og:description" content="Soldat game server: Test. ', page)
            icon = re.search(r'<link rel="icon" href="([^"]+)"', page)
            self.assertEqual(server.ask(icon[1])[0], 200)
            self.assertEqual(server.ask('/robots.txt')[0], 200)
        finally:
            server.close()

    def web_tables(self, cur):
        """{table: (its definition, its rows)} of the website's tables."""
        cur.execute("SELECT table_name FROM information_schema.tables WHERE table_schema=%s AND table_type='BASE TABLE' "
                    "AND table_name LIKE 'zs\\_web\\_%%'", (self.id,))
        out = {}
        for (table,) in cur.fetchall():
            cur.execute(f'SHOW CREATE TABLE {table}')
            made = re.sub(r' AUTO_INCREMENT=\d+', '', cur.fetchone()[1])
            cur.execute(f'SELECT * FROM {table}')
            out[table] = made, sorted(cur.fetchall(), key=repr)
        return out

    def fill_lists(self, cur):
        """One row for every value of every list (ENUM) of the website's tables: their number."""
        cur.execute("SELECT table_name, column_name, data_type, column_type, is_nullable='NO' AND column_default IS NULL, extra, "
                    "character_maximum_length FROM information_schema.columns WHERE table_schema=%s AND table_name LIKE 'zs\\_web\\_%%'", (self.id,))
        tables, n = {}, 0
        for table, *column in cur.fetchall():
            tables.setdefault(table, []).append(column)
        for table, columns in tables.items():
            for name, kind, choices, *_ in columns:
                for value in re.findall(r"'([^']*)'", choices) if kind == 'enum' else ():
                    n += 1
                    row = {name: value}
                    for other, data, options, needed, extra, length in columns:
                        if other == name or 'auto_increment' in extra:
                            continue
                        if data == 'enum':
                            if needed:
                                row[other] = re.findall(r"'([^']*)'", options)[0]
                        elif data.endswith('int'):
                            row[other] = 1 if data == 'tinyint' else n
                        elif needed:
                            row[other] = '2026-12-01 10:00:00' if data == 'datetime' else str(n).zfill(length if data in ('binary', 'char') else 1)
                    cur.execute(f"INSERT INTO {table} ({','.join(row)}) VALUES ({','.join(['%s'] * len(row))})", list(row.values()))
        return n

    def test_website_sql_again(self):
        """An upgrade applies the website's SQL to a database in use: with a row of every value of every list nothing
        changes, in strict mode (a list cut back is an error) and without it (the row loses its value). The shorter
        lists of an earlier version grow to the same ones."""
        with self.db.cursor() as cur:
            cur.execute(f'CREATE DATABASE `{self.id}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            cur.execute(f'USE `{self.id}`')
            for table in ('zs_players', 'zs_maps', 'zs_server', 'zs_climb_decisions'):
                cur.execute(f'CREATE TABLE {table} (server_id INT)')
            self.setup_db('web', 'existing')
            self.assertGreater(self.fill_lists(cur), 80)
            before = self.web_tables(cur)
            self.assertIn('telefix', {row[2] for row in before['zs_web_requests'][1]})
            cur.execute('SELECT @@GLOBAL.sql_mode')
            usual = cur.fetchone()[0]
            try:
                for mode in ('STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', 'NO_ENGINE_SUBSTITUTION'):
                    with self.subTest(sql_mode=mode):
                        cur.execute('SET GLOBAL sql_mode=%s', (mode,))
                        self.setup_db('web', 'existing')
                        self.assertEqual(self.web_tables(cur), before)
            finally:
                cur.execute('SET GLOBAL sql_mode=%s', (usual,))
            for table, column, values in (('zs_web_requests', 'kind', "'rotation','coop'"), ('zs_web_member_ratings', 'kind', "'map','run'"),
                                          ('zs_web_member_events', 'action', "'rate','fav'")):
                cur.execute(f'DELETE FROM {table} WHERE {column} NOT IN ({values})')
                cur.execute(f'ALTER TABLE {table} MODIFY {column} ENUM({values}) NOT NULL')
            self.setup_db('web', 'existing')
            self.assertEqual({t: made for t, (made, _) in self.web_tables(cur).items()}, {t: made for t, (made, _) in before.items()})

    def test_sql_from_a_file(self):
        """The file of --output, applied with the command the guide names: the rights the installer gives by itself"""
        client = shutil.which('mariadb') or shutil.which('mysql')
        if not client:
            self.skipTest('no command line client of the database in PATH')

        def rights(cur):
            cur.execute("SHOW GRANTS FOR %s@'localhost'", (self.web,))
            return sorted(re.sub(r" IDENTIFIED BY PASSWORD '[^']*'", '', line) for (line,) in cur.fetchall())
        with self.db.cursor() as cur, tempfile.TemporaryDirectory() as temp:
            cur.execute(f'CREATE DATABASE `{self.id}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            cur.execute(f'USE `{self.id}`')
            for table in ('zs_players', 'zs_maps', 'zs_server', 'zs_climb_decisions'):
                cur.execute(f'CREATE TABLE {table} (server_id INT)')
            self.setup_db('web', 'existing')
            by_installer = rights(cur)
            self.assertGreater(len(by_installer), 40)
            cur.execute("DROP USER %s@'localhost'", (self.web,))
            cur.execute("CREATE USER %s@'localhost' IDENTIFIED BY %s", (self.web, self.pw))
            self.assertEqual(len(rights(cur)), 1)
            file = Path(temp) / 'website-grants.sql'
            cli('grants', '--database', self.id, '--user', self.web, '--output', file)
            done = subprocess.run([client, '--no-defaults', '-h', '127.0.0.1', '-P', str(self.port), '-u', 'root', '--skip-ssl',
                                   '-e', f'source {file.as_posix()}'], capture_output=True, text=True,
                                  env=dict(os.environ, MYSQL_PWD=self.owner))
            self.assertEqual((done.returncode, 'ERROR' in done.stderr), (0, False), done.stderr)
            self.assertEqual(rights(cur), by_installer)

    def test_server_id_reserved(self):
        """7.7.0 (audit I-02): a ServerID belongs to one installation, even before that one wrote anything; a retry of
        an installation whose folder was never made takes its reservation over."""
        def reserved():
            with self.db.cursor() as cur:
                cur.execute(f'SELECT install_id, path FROM `{self.id}`.zs_server_ids WHERE server_id = 7')
                return cur.fetchone()

        with tempfile.TemporaryDirectory() as tmp:
            first, second, retry = Path(tmp) / 'first', Path(tmp) / 'second', Path(tmp) / 'retry'
            for root in (first, second, retry):
                root.mkdir()
                (root / 'server.ini').touch()
            self.setup_db('game', 'create', target=first)
            mark, path = reserved()
            self.assertRegex(mark, r'^[0-9a-f]{32}$')
            self.assertEqual(Path(path), (first / 'scripts' / 'ZitroStats-Core').resolve())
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
            self.assertEqual(reserved(), (mark, path))
            # an installation into retry/ that stopped after the reservation, before its folder was made
            with self.db.cursor() as cur:
                cur.execute(f'UPDATE `{self.id}`.zs_server_ids SET path = %s, install_id = %s WHERE server_id = 7',
                            (str(retry / 'scripts' / 'ZitroStats-Core'), 'f' * 32))
            self.setup_db('game', 'existing', target=retry)
            again, path = reserved()
            self.assertRegex(again, r'^[0-9a-f]{32}$')
            self.assertNotIn(again, (mark, 'f' * 32))
            self.assertEqual(Path(path), (retry / 'scripts' / 'ZitroStats-Core').resolve())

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

    def test_antifake_accounts(self):
        """7.10.0 (INS-02, INS-03, SEC-01, SEC-03): the AntiFake branch on AntiFake's database. The panel reads the index
        and the archive, adds requests, journal entries and jobs, and nothing else; the reader reads af_db_* and writes
        nothing; the writer writes afx_*, afa_* and zs_afpub_* and has no right on af_db_* (a query that mixes them is
        refused); the public account has none in AntiFake's database and is refused as the panel; an account with a
        right too many is refused; af_web_* get their rights once AntiFake 2.2.0 has made them."""
        af = self.id + '_af'
        panel, worker, reader = self.id + 'p', self.id + 'k', self.id + 'r'
        secret = {panel: self.pw + 'p', worker: self.pw + 'k', reader: self.pw + 'r', self.web: self.pw}
        def drop():
            # after tearDown, which closes self.db
            with self.connect('root', self.owner) as db, db.cursor() as cur:
                for user in (panel, worker, reader):
                    cur.execute("DROP USER IF EXISTS %s@'localhost'", (user,))
                cur.execute(f'DROP DATABASE IF EXISTS `{af}`')
        self.addCleanup(drop)
        with self.db.cursor() as cur:
            cur.execute(f'CREATE DATABASE `{self.id}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            cur.execute(f'CREATE TABLE `{self.id}`.zs_players (server_id INT NOT NULL, profile_id INT NOT NULL, '
                        'name VARCHAR(64) NOT NULL, points INT NOT NULL DEFAULT 0, steam_id VARCHAR(40) NULL, '
                        'site_steam VARCHAR(40) NULL, PRIMARY KEY (server_id, profile_id))')
            cur.execute(f"INSERT INTO `{self.id}`.zs_players VALUES (1, 34, 'Player', 878, 'H:0a', '76561190000000001')")
            for table in ('zs_maps', 'zs_server'):
                cur.execute(f'CREATE TABLE `{self.id}`.{table} (server_id INT)')
            cur.execute(f'CREATE DATABASE `{af}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
        self.setup_db('web', 'existing')
        def setup(panel_user=panel, reader_user=reader):
            cli('antifake', '--port', self.port, '--database', self.id, '--af-database', af, '--panel-user', panel_user,
                '--worker-user', worker, '--reader-user', reader_user, '--db-setup', 'existing',
                passwords=[secret[panel_user], secret[worker], secret[reader_user], self.owner])
        with self.assertRaisesRegex(ValueError, 'no database of AntiFake'):
            setup()
        with self.db.cursor() as cur:
            cur.execute('SELECT COUNT(*) FROM mysql.user WHERE User IN (%s, %s, %s)', (panel, worker, reader))
            self.assertEqual(cur.fetchone()[0], 0)
            # AntiFake 2.1.1: the four tables of its exchange, no af_web_* yet
            cur.execute(f'USE `{af}`')
            cur.execute('CREATE TABLE af_db_profiles (id INT NOT NULL PRIMARY KEY, name VARCHAR(64) NOT NULL, '
                        'data MEDIUMBLOB NULL, seq BIGINT NOT NULL DEFAULT 0)')
            cur.execute('CREATE TABLE af_db_geo (address VARCHAR(64) NOT NULL PRIMARY KEY, data BLOB NULL)')
            cur.execute('CREATE TABLE af_db_verdicts (a INT NOT NULL, b INT NOT NULL, verdict INT NOT NULL, PRIMARY KEY (a, b))')
            cur.execute('CREATE TABLE af_db_meta (name VARCHAR(40) NOT NULL PRIMARY KEY, value BIGINT NOT NULL)')
            cur.execute("INSERT INTO af_db_meta VALUES ('seq', 5)")
            cur.execute("INSERT INTO af_db_profiles VALUES (1, 'Player', NULL, 5)")
        setup()
        setup()
        def may(user, *statements):
            with self.connect(user, secret[user]) as conn, conn.cursor() as cur:
                for statement in statements:
                    with self.subTest(user=user, may=statement):
                        cur.execute(statement)
        def may_not(user, *statements):
            with self.connect(user, secret[user]) as conn, conn.cursor() as cur:
                for statement in statements:
                    with self.subTest(user=user, may_not=statement), self.assertRaises(self.driver.MySQLError):
                        cur.execute(statement)
        a, s = f'`{af}`', f'`{self.id}`'
        may(panel, f'SELECT COUNT(*) FROM {a}.afx_accounts', f'SELECT COUNT(*) FROM {a}.afa_visits',
            f'SELECT COUNT(*) FROM {a}.afa_state',
            f"INSERT INTO {a}.afx_audit (at_time, actor_type, actor_name, action) VALUES (1, 'admin', 'a', 'look')",
            f"INSERT INTO {a}.afx_jobs (kind, admin, created_at) VALUES ('verify', 'a', NOW())")
        may_not(panel, f'SELECT COUNT(*) FROM {a}.af_db_profiles', f'SELECT value FROM {a}.af_db_meta',
                f"UPDATE {a}.afx_audit SET detail = 'x'", f'DELETE FROM {a}.afx_audit', f'DELETE FROM {a}.afx_jobs',
                f"UPDATE {a}.afx_state SET value = 0", f"INSERT INTO {a}.afa_state (name, value) VALUES ('x', 1)",
                f'UPDATE {a}.afa_visits SET seconds = 0', f'DELETE FROM {a}.afa_days', f'CREATE TABLE {a}.x (id INT)',
                f'SELECT COUNT(*) FROM {s}.zs_players', f'SELECT COUNT(*) FROM {s}.zs_afpub_accounts')
        may(reader, *(f'SELECT COUNT(*) FROM {a}.{t}' for t in install.AF_SOURCE_TABLES))
        may_not(reader, f"INSERT INTO {a}.af_db_meta VALUES ('x', 1)", f'UPDATE {a}.af_db_profiles SET seq = 6',
                f'DELETE FROM {a}.af_db_geo', f'SELECT COUNT(*) FROM {a}.afx_accounts', f'SELECT COUNT(*) FROM {a}.afa_visits',
                f'SELECT COUNT(*) FROM {s}.zs_players', f'CREATE TABLE {a}.x (id INT)')
        may(worker, f"INSERT INTO {a}.afx_state (name, value) VALUES ('t', 1)", f'UPDATE {a}.afx_state SET value = 2',
            f'DELETE FROM {a}.afx_state', f"INSERT INTO {a}.afa_state (name, value) VALUES ('t', 1)",
            f'UPDATE {a}.afa_state SET value = 2', f'DELETE FROM {a}.afa_state',
            f"INSERT INTO {a}.afx_audit (at_time, actor_type, actor_name, action) VALUES (2, 'worker', 'w', 'archive_remove')",
            f'DELETE FROM {a}.afx_audit WHERE at_time = 2',
            f"INSERT INTO {s}.zs_afpub_state (name, value) VALUES ('t', 1)", f'UPDATE {s}.zs_afpub_state SET value = 2',
            f'DELETE FROM {s}.zs_afpub_state', f'SELECT server_id, profile_id, name, site_steam, steam_id FROM {s}.zs_players')
        may_not(worker, f'SELECT COUNT(*) FROM {a}.af_db_profiles', f'SELECT value FROM {a}.af_db_meta',
                f"INSERT INTO {a}.afx_state (name, value) SELECT name, value FROM {a}.af_db_meta",
                f"UPDATE {a}.afx_audit SET detail = 'x'", f'SELECT points FROM {s}.zs_players',
                f"INSERT INTO {a}.af_db_meta VALUES ('x', 1)", f'CREATE TABLE {a}.x (id INT)')
        may(self.web, f'SELECT COUNT(*) FROM {s}.zs_afpub_accounts', f'SELECT COUNT(*) FROM {s}.zs_afpub_state')
        may_not(self.web, f"INSERT INTO {s}.zs_afpub_state (name, value) VALUES ('t', 1)",
                f'SELECT COUNT(*) FROM {a}.afx_accounts', f'SELECT COUNT(*) FROM {a}.afa_visits', f'SELECT value FROM {a}.af_db_meta')
        with self.db.cursor() as cur:
            cur.execute('SELECT User, max_statement_time FROM mysql.user WHERE User IN (%s, %s, %s)', (panel, worker, reader))
            self.assertEqual({u: float(t) for u, t in cur.fetchall()}, {panel: 10.0, worker: 0.0, reader: 30.0})
            # AntiFake 2.2.0 started: its af_web_* are there, and a second run of the branch gives them their rights
            cur.execute(f'USE `{af}`')
            cur.execute('CREATE TABLE af_web_servers (server_id INT NOT NULL PRIMARY KEY, settings MEDIUMTEXT NULL)')
            cur.execute('CREATE TABLE af_web_shared (name VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL)')
            cur.execute('CREATE TABLE af_web_requests (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(16) NOT NULL)')
        may_not(panel, f'SELECT COUNT(*) FROM {a}.af_web_servers')
        setup()
        may(panel, f'SELECT COUNT(*) FROM {a}.af_web_servers', f'SELECT COUNT(*) FROM {a}.af_web_shared',
            f"INSERT INTO {a}.af_web_requests (kind) VALUES ('settings')")
        may_not(panel, f"UPDATE {a}.af_web_requests SET kind = 'x'", f'DELETE FROM {a}.af_web_requests',
                f"INSERT INTO {a}.af_web_shared VALUES ('x', '1')")
        may(reader, f'SELECT COUNT(*) FROM {a}.af_web_servers')
        may_not(reader, f'SELECT COUNT(*) FROM {a}.af_web_shared', f'SELECT COUNT(*) FROM {a}.af_web_requests')
        may_not(worker, f'SELECT COUNT(*) FROM {a}.af_web_servers', f'SELECT COUNT(*) FROM {a}.af_web_requests')
        # refusals: the public account as the panel, a right too many, one account for two roles
        with self.assertRaisesRegex(ValueError, 'outside the AntiFake panel role'):
            setup(panel_user=self.web)
        with self.db.cursor() as cur:
            cur.execute(f"GRANT INSERT ON {a}.af_db_meta TO %s@'localhost'", (reader,))
        with self.assertRaisesRegex(ValueError, 'outside the AntiFake reader role'):
            setup()
        with self.assertRaisesRegex(ValueError, 'three separate accounts'):
            setup(reader_user=panel)

    @unittest.skipUnless(os.environ.get('ZITRO_TEST_PHP'), 'requires PHP with pdo_mysql')
    def test_antifake_worker(self):
        """The background service on a real server. Its table without a column of this version: it stops, names the file to
        apply and marks no account as failed; the AntiFake branch run again adds the column. A reading connection the
        server closed is opened again, and the service does not end for it."""
        af = self.id + '_af'
        panel, worker, reader = self.id + 'p', self.id + 'k', self.id + 'r'
        def drop():
            with self.connect('root', self.owner) as db, db.cursor() as cur:
                for user in (panel, worker, reader):
                    cur.execute("DROP USER IF EXISTS %s@'localhost'", (user,))
                cur.execute(f'DROP DATABASE IF EXISTS `{af}`')
        self.addCleanup(drop)
        with self.db.cursor() as cur, tempfile.TemporaryDirectory() as temp:
            cur.execute(f'CREATE DATABASE `{self.id}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            cur.execute(f'CREATE TABLE `{self.id}`.zs_players (server_id INT NOT NULL, profile_id INT NOT NULL, '
                        'name VARCHAR(64) NOT NULL, steam_id VARCHAR(40) NULL, site_steam VARCHAR(40) NULL, PRIMARY KEY (server_id, profile_id))')
            for table in ('zs_maps', 'zs_server'):
                cur.execute(f'CREATE TABLE `{self.id}`.{table} (server_id INT)')
            cur.execute(f'CREATE DATABASE `{af}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
            cur.execute(f'USE `{af}`')
            cur.execute('CREATE TABLE af_db_profiles (id INT NOT NULL PRIMARY KEY, name VARCHAR(64) NOT NULL, steam VARCHAR(32) NULL, '
                        'computer VARCHAR(32) NULL, address VARCHAR(46) NULL, last_played DATETIME NULL, time_played BIGINT NOT NULL DEFAULT 0, '
                        'data MEDIUMBLOB NULL, version BIGINT NOT NULL DEFAULT 0, seq BIGINT NOT NULL DEFAULT 0, updated_by INT NOT NULL DEFAULT 0, '
                        'updated_at DATETIME NULL)')
            cur.execute('CREATE TABLE af_db_geo (address VARCHAR(46) NOT NULL PRIMARY KEY, data BLOB NULL, looked_up DOUBLE NOT NULL DEFAULT 0, '
                        'seq BIGINT NOT NULL DEFAULT 0)')
            cur.execute('CREATE TABLE af_db_verdicts (a INT NOT NULL, b INT NOT NULL, verdict INT NOT NULL, decided DOUBLE NOT NULL DEFAULT 0, '
                        'decided_by VARCHAR(32) NULL, seq BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (a, b))')
            cur.execute('CREATE TABLE af_db_meta (name VARCHAR(40) NOT NULL PRIMARY KEY, value BIGINT NOT NULL)')
            cur.execute("INSERT INTO af_db_meta VALUES ('seq', 5), ('next_profile', 2), ('format', 6), ('joined_1', 1000)")
            # an account of the library's own fixtures
            cur.execute("INSERT INTO af_db_profiles (id, name, data, seq, updated_by, updated_at) VALUES (1, 'Player', %s, 5, 1, NOW())",
                        ((install.ROOT / 'tests/website/fixtures/antifake/profile-full.bin').read_bytes(),))
            settings = Path(temp) / 'etc' / 'af-worker.json'
            def setup():
                cli('antifake', '--port', self.port, '--database', self.id, '--af-database', af, '--panel-user', panel,
                    '--worker-user', worker, '--reader-user', reader, '--db-setup', 'existing', '--antifake-worker-config', settings,
                    passwords=['panel secret', 'worker secret', 'reader secret', self.owner])
            setup()
            command = [os.environ['ZITRO_TEST_PHP'], str(install.ROOT / 'website/tools/antifake-worker.php'), f'--config={settings}']
            cur.execute('ALTER TABLE afx_accounts DROP COLUMN bans_unsure')
            done = subprocess.run([*command, '--once'], capture_output=True, text=True, timeout=60)
            self.assertEqual((done.returncode, 'tools/antifake.sql' in done.stderr), (1, True), done.stderr)
            setup()
            done = subprocess.run([*command, '--once'], capture_output=True, text=True, timeout=60)
            self.assertEqual(done.returncode, 0, done.stderr)
            cur.execute('SELECT id, state, bans_unsure FROM afx_accounts')
            self.assertEqual(cur.fetchall(), ((1, 0, 0),))

            def state():
                cur.execute("SELECT name, value FROM afx_state WHERE name IN ('beat', 'src_ok')")
                return dict(cur.fetchall())

            def readers():
                cur.execute('SELECT id FROM information_schema.processlist WHERE user = %s', (reader,))
                return {r[0] for r in cur.fetchall()}

            def wait(what, ready):
                until = time.monotonic() + 30
                while not ready():
                    self.assertIsNone(service.poll(), 'the service ended')
                    self.assertLess(time.monotonic(), until, what)
                    time.sleep(0.2)
            service = subprocess.Popen([*command, '--loop', '--quiet', '--max-seconds=60'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                wait('no reading connection', readers)
                closed = readers()
                for number in closed:
                    cur.execute(f'KILL {int(number)}')
                wait('no new connection', lambda: readers() - closed)
                cur.execute('SELECT UNIX_TIMESTAMP()')
                now = cur.fetchone()[0]
                wait('no pass after it', lambda: state()['beat'] > now and state()['src_ok'] == 1)
            finally:
                service.kill()
                service.wait()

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
