#!/usr/bin/env python3
"""Install or upgrade ZitroStats and optionally prepare its MariaDB database."""
import argparse
import getpass
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit
import uuid

ROOT = Path(__file__).resolve().parent
# the kind of the server, as the website's registry knows it (website/lib/servers.php SERVER_MODE_GROUPS)
MODES = ('climb', 'mixed', 'dm', 'pm', 'tm', 'ctf', 'rm', 'inf', 'htf', 'tw', 'ttw', 'rscs')
PUBLIC_TABLES = ('zs_players zs_maps zs_server zs_server_live zs_player_map_stats '
                 'zs_climb_maps zs_climb_times zs_climb_runs zs_climb_run_members '
                 'zs_climb_replays zs_climb_mapgeo zs_climb_demos zs_climb_decisions zs_settings_requests '
                 # 7.7.0: the verified recovery addresses, for the e-mails the members choose (website/lib/mail.php)
                 'zs_mail_contacts').split()
# the library's tables the website also writes to: its requests (resets, seasons, backups, settings)
WEB_REQUEST_TABLES = ('zs_climb_decisions', 'zs_settings_requests')
GAME_FILES = ('config.ini', 'main.pas', 'zitrostats_dll.dll', 'zitrostats_dll.so')
GAME_RIGHTS = 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX'
WEB_RIGHTS = {
    'zs_web_login_limits':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_login_events':'SELECT,INSERT,DELETE',
    'zs_web_ratings':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_run_plays':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_run_totals':'SELECT,INSERT,UPDATE', 'zs_web_report_senders':'SELECT,INSERT,UPDATE',
    'zs_web_run_reports':'SELECT,INSERT,UPDATE', 'zs_web_map_reports':'SELECT,INSERT,UPDATE',
    'zs_web_members':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_favorites':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_ratings':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_member_events':'SELECT,INSERT,DELETE',
    'zs_web_moderation_log':'SELECT,INSERT,DELETE',
    'zs_web_requests':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_request_votes':'SELECT,INSERT,DELETE',
    'zs_web_notifications':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_privacy':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_uploads':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_lists':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_list_items':'SELECT,INSERT,DELETE', 'zs_web_list_pins':'SELECT,INSERT,DELETE',
    'zs_web_follows':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_follow_marks':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_list_hits':'SELECT,INSERT,DELETE', 'zs_web_tier_votes':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_tier_reviews':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_upload_maps':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_profile_links':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_chat_lines':'SELECT,INSERT,DELETE', 'zs_web_comments':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_comment_votes':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_threads':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_messages':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_typing':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_friends':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_blocks':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_content_reports':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_profiles':'SELECT,INSERT,UPDATE,DELETE',
    # 7.7.0: the e-mails (website/tools/mail.sql): the queue the mail worker sends, the members' choices
    'zs_web_mail':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_mail_prefs':'SELECT,INSERT,UPDATE,DELETE'
}


def secret(prompt):
    value = getpass.getpass(prompt)
    if not value or any(ord(c) < 32 for c in value):
        raise ValueError('Enter a non-empty password without control characters.')
    return value


def write_private(path, data):
    with path.open('x', encoding='utf-8', newline='\n') as f:
        os.chmod(path, 0o640)
        f.write(data)


def install_into(target, populate):
    if target.exists():
        raise ValueError(f'Choose a new directory. Already exists: {target}')
    target.parent.mkdir(exist_ok=True, parents=True)
    with tempfile.TemporaryDirectory(prefix='.zitrostats-', dir=target.parent) as temp:
        stage = Path(temp) / 'install'
        stage.mkdir()
        populate(stage)
        stage.rename(target)
    print(f'Installed in {target}')


def game(args):
    root = args.target.resolve()
    if not (root / 'server.ini').is_file():
        raise ValueError('Pass the Soldat server directory containing server.ini.')
    # 7.7.0 (audit WWW-41): mixed is Climb with the fights - the runs are timed and the fights counted
    climb = args.mode in ('climb', 'mixed')
    engine = 'mysql-primary' if args.mysql_primary else ('mirror' if args.mirror else 'local')
    sql = engine != 'local'
    if args.db_setup and not sql:
        raise ValueError('--db-setup requires --mysql-primary or --mirror.')
    settings = ['[MySQL]', f'ServerID = {args.server_id}', f'Engine = {engine}']
    if sql:
        password = secret('Game database password: ')
        for key, value in [('Host', args.host), ('Port', args.port), ('Database', args.database),
                           ('User', args.user), ('Password', password)]:
            value = str(value)
            if value != value.strip() or re.search(r'[\r\n\x00]', value):
                raise ValueError('INI fields must be a single line without surrounding whitespace.')
            settings.append(f'{key} = {value}')
        settings += ['WebsiteTables = 1', 'FullJson = 1']
    settings += ['', '[Climb]', f'Enabled = {int(climb)}', 'Team = 0', f'MySQLTables = {int(climb and sql)}',
                 f'ReplaysToMySQL = {int(climb and sql)}', f'WebLiveMotion = {int(climb and args.live)}']
    if args.mode == 'mixed':
        settings.append('CountCombatStats = 1')
    if climb:
        settings.extend(['BoostGrenadeKits = 1', '', '[HUD]', 'DefaultOn = 1'])
    if sql:
        # 7.7.0: the website sends the e-mails of the game (website/tools/mail-worker.php; Admin -> Mail)
        settings += ['', '[Mail]', 'Enabled = 1', 'Method = website']
    if args.live and not (climb and sql):
        raise ValueError('--live requires --mode climb or mixed and either --mysql-primary or --mirror.')
    # 7.7.0 (audit I-02): this installation's mark; --db-setup reserves the ServerID for it (zs_server_ids)
    args.install_id = uuid.uuid4().hex
    args.install_path = root / 'scripts' / 'ZitroStats-Core'
    def populate(stage):
        for name in GAME_FILES:
            shutil.copyfile(ROOT / name, stage / name)
        write_private(stage / 'settings.ini', '\n'.join(settings) + '\n')
        (stage / 'install-id').write_text(args.install_id + '\n', encoding='ascii')
        if args.db_setup:
            prepare_database(args, 'game', password)
    install_into(root / 'scripts' / 'ZitroStats-Core', populate)
    if sql and not args.db_setup:
        print(f'Without --db-setup the ServerID {args.server_id} is not reserved: make sure no other server of the database uses it.')
    if sql:
        print('E-mails ([Mail] Method = website): the website sends them. Run its mail worker (install.py web --mail-worker, '
              'or tools/mail-worker.php) and set the sender in Admin -> Mail; without a website set [Mail] Enabled = 0.')
    print('Enable [NETWORK] Scripting=1 and [ScriptCore3] AllowDlls=1 in server.ini. Restart Soldat.')


def validate_sql_names(args):
    for value in (args.database, args.user):
        if not re.fullmatch(r'[A-Za-z0-9_]{1,64}', value):
            raise ValueError('For generated grants use a database and user containing letters, digits or underscores.')
    if not re.fullmatch(r'[A-Za-z0-9_.:%-]{1,255}', args.account_host):
        raise ValueError('Invalid SQL account host.')


def website_grants(args, mariadb=False):
    validate_sql_names(args)
    yield f'USE `{args.database}`;'
    for name in ('security.sql', 'player-auth.sql', 'shared-accounts.sql', 'community.sql', 'mail.sql'):
        source = (ROOT / 'website/tools' / name).read_text(encoding='utf-8')
        if mariadb and name in ('player-auth.sql', 'shared-accounts.sql'):
            tables, procedure = source.split('DROP PROCEDURE IF EXISTS zs_web_check_player;', 1)
            # Install the final verifier once. OR REPLACE preserves the grants of other sites.
            source = tables
            if name == 'shared-accounts.sql':
                source += procedure.replace('CREATE PROCEDURE ', 'CREATE OR REPLACE PROCEDURE ', 1)
        yield source
    user = f"'{args.user}'@'{args.account_host}'"
    yield f'GRANT SELECT ON `{args.database}`.zs_web_login_directory TO {user};'
    yield f'GRANT SELECT (server_id,profile_id,account_stamp,salt,iterations,codepage) ON `{args.database}`.zs_player_credentials TO {user};'
    yield f'GRANT EXECUTE ON PROCEDURE `{args.database}`.zs_web_check_player TO {user};'
    for table in PUBLIC_TABLES:
        rights = 'SELECT,INSERT' if table in WEB_REQUEST_TABLES else 'SELECT'
        grant = f'GRANT {rights} ON \x60{args.database}\x60.{table} TO {user}'.replace("'", "''")
        yield (f"SET @zgrant=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() "
               f"AND table_name='{table}'),'{grant}','DO 0');")
        yield 'PREPARE zstmt FROM @zgrant; EXECUTE zstmt; DEALLOCATE PREPARE zstmt;'
    for table, rights in WEB_RIGHTS.items():
        yield f'GRANT {rights} ON `{args.database}`.{table} TO {user};'


def grants(args):
    print('\n'.join(website_grants(args)))


def check_application_grants(rows, args, role):
    """Reject an administrator, role holder, or writer accidentally chosen as the website user."""
    for (line,) in rows:
        match = re.match(r'^GRANT (.+?) ON (.+?) TO ', line)
        if not match or ' WITH GRANT OPTION' in line:
            break
        if role == 'game' and re.search(r'\bREQUIRE (SSL|X509|CIPHER|ISSUER|SUBJECT)\b', line):
            raise ValueError('This account requires database TLS. The game writer uses TCP without native TLS. '
                             'Set up a protected local connection before choosing a compatible game account.')
        rights, obj = match.groups()
        obj = obj.replace('`', '')
        if obj == '*.*' and rights == 'USAGE':
            continue
        if role == 'game' and obj == args.database.replace('_', r'\_') + '.*':
            if {r.strip() for r in rights.split(',')} <= set(GAME_RIGHTS.split(', ')):
                continue
            break
        if obj == f'PROCEDURE {args.database}.zs_web_check_player' and rights == 'EXECUTE':
            if role == 'web':
                continue
            break
        if not obj.startswith(args.database + '.'):
            break
        table = obj.split('.', 1)[1]
        if role == 'game':
            break
        if table == 'zs_player_credentials':
            columns = re.fullmatch(r'SELECT\s*\(([^)]+)\)', rights.replace('`', ''))
            allowed = {'server_id', 'profile_id', 'account_stamp', 'salt', 'iterations', 'codepage'}
            if columns and {x.strip() for x in columns[1].split(',')} <= allowed:
                continue
            break
        allowed = WEB_RIGHTS.get(table, '')
        if table in PUBLIC_TABLES or table == 'zs_web_login_directory':
            allowed = 'SELECT,INSERT' if table in WEB_REQUEST_TABLES else 'SELECT'
        if allowed and {x.strip() for x in rights.split(',')} <= set(allowed.split(',')):
            continue
        break
    else:
        return
    raise ValueError(f'The existing SQL account has privileges outside the {role} role on this database. '
                     'Use a separate application account. Its current privileges were left intact.')


def check_fresh_server_id(cur, args, tables):
    schema = f'`{args.database}`'
    if 'zs_db_meta' in tables:
        cur.execute(f'SELECT 1 FROM {schema}.zs_db_meta WHERE name IN (%s,%s) LIMIT 1',
                    (f'joined_{args.server_id}', f'push_{args.server_id}'))
        if cur.fetchone():
            raise ValueError('This ServerID was used by the shared Engine=mysql. Use upgrade-game on the '
                             'original installation and retain its storage engine; see the migration guide.')
    elif 'zs_db_accounts' in tables:
        cur.execute(f'SELECT 1 FROM {schema}.zs_db_accounts LIMIT 1')
        if cur.fetchone():
            raise ValueError('Found a populated legacy shared database without ServerID metadata. '
                             'Use upgrade-game with the original settings and follow the migration guide.')
    scoped = PUBLIC_TABLES + ['zs_game_stores', 'zs_game_records', 'zs_player_credentials',
                              'zs_account_members', 'zs_account_imports', 'zs_db_recovery', 'zs_web_ratings',
                              'zs_web_run_totals', 'zs_web_run_plays', 'zs_web_run_reports', 'zs_web_map_reports',
                              'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_requests', 'zs_web_notifications',
                              'zs_web_uploads', 'zs_web_lists', 'zs_web_follows', 'zs_web_follow_marks',
                              'zs_web_tier_votes', 'zs_web_tier_reviews', 'zs_web_upload_maps', 'zs_web_profile_links',
                              'zs_web_chat_lines', 'zs_web_comments', 'zs_web_content_reports', 'zs_web_member_profiles']
    for table in sorted(tables.intersection(scoped)):
        cur.execute(f'SELECT 1 FROM {schema}.`{table}` WHERE server_id=%s LIMIT 1', (args.server_id,))
        if cur.fetchone():
            raise ValueError('This ServerID already has data. Upgrade the existing installation with '
                             'upgrade-game (preserving settings and local state), or choose a new ServerID.')


def server_id_owner(cur, args, lock=False):
    """The reservation of args.server_id (install_id, host, path) or None; ValueError when another installation holds
    it. A retry of an installation that stopped before its folder was made (the same machine and folder, no folder
    yet) may take it over."""
    schema = f'`{args.database}`'
    cur.execute(f'SELECT install_id, host, path FROM {schema}.zs_server_ids WHERE server_id=%s' + (' FOR UPDATE' if lock else ''),
                (args.server_id,))
    row = cur.fetchone()
    here = (socket.gethostname()[:255], str(args.install_path)[:1024])
    if row is not None and row[0] != args.install_id and ((row[1], row[2]) != here or Path(row[2]).exists()):
        raise ValueError(f'ServerID {args.server_id} is reserved by another installation ({row[1]}: {row[2]}). '
                         'Choose another ServerID, or upgrade that installation with upgrade-game.')
    return row


def reserve_server_id(cur, args):
    """7.7.0 (audit I-02): a ServerID belongs to one installation (zs_server_ids, under the installer's lock). A second
    installation is refused even before the first one wrote anything (server_id_owner checks it before an SQL account
    is made, this after the grants)."""
    schema = f'`{args.database}`'
    cur.execute(f'CREATE TABLE IF NOT EXISTS {schema}.zs_server_ids (server_id INT NOT NULL PRIMARY KEY, '
                'install_id CHAR(32) NOT NULL, host VARCHAR(255) NOT NULL, path VARCHAR(1024) NOT NULL, '
                'created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')
    row = server_id_owner(cur, args, lock=True)
    here = (socket.gethostname()[:255], str(args.install_path)[:1024])
    if row is None:
        cur.execute(f'INSERT INTO {schema}.zs_server_ids (server_id, install_id, host, path) VALUES (%s,%s,%s,%s)',
                    (args.server_id, args.install_id, *here))
    elif row[0] != args.install_id:
        cur.execute(f'UPDATE {schema}.zs_server_ids SET install_id=%s, created=NOW() WHERE server_id=%s',
                    (args.install_id, args.server_id))


def prepare_database(args, role, app_password):
    validate_sql_names(args)
    if args.database.lower() in {'mysql', 'sys', 'performance_schema', 'information_schema', 'test'}:
        raise ValueError('Choose a dedicated ZitroStats database.')
    if args.user.casefold() in {'root', 'mysql', 'mariadb.sys', args.db_admin.casefold()}:
        raise ValueError('Choose a dedicated application user distinct from the database administrator.')
    if role == 'web' and args.db_setup == 'create':
        raise ValueError('First prepare and start the game writer, then install the web role with --db-setup existing.')
    try:
        import pymysql
        from pymysql.constants import CLIENT
    except ImportError:
        raise ValueError('Database setup needs PyMySQL. Install python3-pymysql or run python -m pip install PyMySQL.') from None
    class SetupConnection(pymysql.connections.Connection):
        def _request_authentication(self):
            # PyMySQL otherwise silently continues without TLS when the server omits this capability.
            if self.ssl and not self.server_capabilities & CLIENT.SSL:
                raise ValueError('The remote database does not offer TLS.')
            super()._request_authentication()

    connection = dict(host=args.host, port=args.port, charset='utf8mb4', connect_timeout=10, autocommit=True)
    if args.db_socket:
        if args.host.lower() not in {'localhost', '127.0.0.1', '::1'}:
            raise ValueError('Use --db-socket only for a local MariaDB host.')
        connection['unix_socket'] = str(args.db_socket)
        connection['ssl_disabled'] = True
    elif args.db_ca or args.host.lower() not in {'localhost', '127.0.0.1', '::1'}:
        connection['ssl'] = ssl.create_default_context(cafile=args.db_ca)
    else:
        connection['ssl_disabled'] = True
    admin_password = getpass.getpass('Database administrator password (Enter for socket/passwordless login): ')
    step = 'connecting as database administrator'
    try:
        # Multi-statements are used solely for the release's bundled SQL migrations.
        with SetupConnection(**connection, user=args.db_admin, password=admin_password.encode('utf-8'),
                             client_flag=CLIENT.MULTI_STATEMENTS) as db, db.cursor() as cur:
            if connection.get('ssl'):
                cur.execute("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
                cipher = cur.fetchone()
                if not cipher or not cipher[1]:
                    raise ValueError('The remote database connection must use verified TLS.')
            cur.execute('SELECT VERSION(), CURRENT_USER()')
            version, administrator = cur.fetchone()
            if 'mariadb' not in version.lower():
                raise ValueError('Automatic database setup requires MariaDB. Use install.py grants for MySQL.')
            if administrator.split('@', 1)[0].casefold() == args.user.casefold():
                raise ValueError('The application account must differ from the database administrator.')
            # Serialize setup in this schema; MariaDB releases the lock on disconnect.
            lock = 'zitrostats.install.' + sha256(args.database.casefold().encode()).hexdigest()[:40]
            cur.execute('SELECT GET_LOCK(%s,10)', (lock,))
            if cur.fetchone()[0] != 1:
                raise ValueError('Another database setup is running. Retry after it completes.')
            step = 'checking the selected schema'
            cur.execute('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME=BINARY %s '
                        'OR (@@lower_case_table_names<>0 AND BINARY LOWER(SCHEMA_NAME)=BINARY LOWER(%s))',
                        (args.database, args.database))
            schema = cur.fetchone()
            if args.db_setup == 'existing' and not schema:
                raise ValueError('The selected database does not exist. Check --database or choose --db-setup create.')
            if args.db_setup == 'create' and schema:
                raise ValueError('The selected database already exists. To use it explicitly choose --db-setup existing.')
            tables = set()
            if schema:
                args.database = schema[0]
                cur.execute('SELECT TABLE_NAME FROM information_schema.TABLES WHERE BINARY TABLE_SCHEMA=BINARY %s', (args.database,))
                tables = {r[0] for r in cur.fetchall()}
                if tables and not tables.intersection(PUBLIC_TABLES + ['zs_db_accounts', 'zs_game_stores', 'zs_server_ids']):
                    raise ValueError('The selected nonempty database has no recognized ZitroStats tables.')
                if role == 'game' and any(not name.startswith('zs_') for name in tables):
                    raise ValueError('This database also contains unrelated tables. Automatic game-writer grants '
                                     'require a dedicated database. Keep the existing account or grant access manually.')
            if role == 'web' and not {'zs_players', 'zs_maps', 'zs_server'} <= tables:
                raise ValueError('Start the game with website tables enabled before applying the web grants.')
            if args.command == 'game' and schema:
                check_fresh_server_id(cur, args, tables)
                # 7.7.0: a ServerID another installation holds is refused before any SQL account is made
                if 'zs_server_ids' in tables:
                    server_id_owner(cur, args)
            step = 'checking the application account'
            account = (args.user, args.account_host)
            if role == 'game':
                cur.execute("SHOW GLOBAL VARIABLES LIKE 'require_secure_transport'")
                setting = cur.fetchone()
                if setting and setting[1].upper() == 'ON':
                    raise ValueError('This MariaDB requires secure transport. The game writer uses TCP without '
                                     'native TLS. Configure a TLS-terminating local proxy for the game before '
                                     'using the manual setup.')
            cur.execute('SELECT 1 FROM mysql.user WHERE User=%s AND Host=%s', account)
            exists = bool(cur.fetchone())
            if exists:
                cur.execute('SHOW GRANTS FOR %s@%s', account)
                check_application_grants(cur.fetchall(), args, role)
            else:
                step = 'creating the application account'
                cur.execute('CREATE USER %s@%s IDENTIFIED BY %s', (*account, app_password))
            step = 'verifying the application password and matching account host'
            app_connection = connection.copy()
            if role == 'game':
                app_connection.pop('unix_socket', None)
            with SetupConnection(**app_connection, user=args.user, password=app_password.encode('utf-8')) as app, app.cursor() as check:
                check.execute('SELECT CURRENT_USER()')
                if check.fetchone()[0] != '@'.join(account):
                    raise ValueError('Credentials matched a different SQL account host. Check --account-host '
                                     'and run setup from the application host.')
            if not schema:
                step = 'creating the selected schema'
                cur.execute(f'CREATE DATABASE `{args.database}` CHARACTER SET utf8mb4')
            step = f'applying {role} privileges and schema'
            if role == 'game':
                scope = args.database.replace('_', r'\_')
                cur.execute(f'GRANT {GAME_RIGHTS} ON `{scope}`.* TO %s@%s', account)
                if args.command == 'game':
                    step = 'reserving the ServerID'
                    reserve_server_id(cur, args)
            else:
                for statement in website_grants(args, mariadb=True):
                    cur.execute(statement)
                    while cur.nextset():
                        pass
        print(f'MariaDB {role} setup completed for {args.database} and {args.user}@{args.account_host}.')
    except pymysql.MySQLError as exc:
        # Some server diagnostics include part of the SQL; never print passwords or verifier hashes.
        number = exc.args[0] if exc.args and isinstance(exc.args[0], int) else 'connection'
        raise ValueError(f'MariaDB error {number} while {step}. Check credentials, host, TLS and '
                         'administrator privileges. Existing application passwords are never reset. '
                         'If a new database was created, retry with --db-setup existing.') from None


def database(args):
    password = secret('Application database password (existing or chosen new password): ')
    prepare_database(args, args.role, password)


def upgrade_game(args):
    root = args.target.resolve()
    target = root / 'scripts' / 'ZitroStats-Core'
    if not (root / 'server.ini').is_file() or not (target / 'main.pas').is_file():
        raise ValueError('Pass the existing Soldat server directory containing the installed script.')
    if target.resolve() == ROOT:
        raise ValueError('Extract the new release separately from the active game before upgrading.')
    backup_root = root / 'zitrostats-backups'
    backup_root.mkdir(mode=0o700, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='.zitrostats-upgrade-', dir=target.parent) as temp:
        stage = Path(temp)
        for name in GAME_FILES:
            shutil.copy2(ROOT / name, stage / name)
        backup = Path(tempfile.mkdtemp(prefix='program-', dir=backup_root))
        names = (*GAME_FILES, 'main.psb')
        for name in names:
            path = target / name
            if path.exists():
                shutil.copy2(path, backup / name)
        replaced = []
        try:
            for name in GAME_FILES:
                os.replace(stage / name, target / name)
                replaced.append(name)
            (target / 'main.psb').unlink(missing_ok=True)
        except OSError:
            for name in reversed(replaced):
                if (backup / name).is_file():
                    shutil.copy2(backup / name, stage / name)
                    os.replace(stage / name, target / name)
                else:
                    (target / name).unlink()
            raise
    print(f'Program files upgraded. Previous binaries and script: {backup}')
    print('Start Soldat with the existing settings.ini. The native writer updates its game tables on startup. '
          'Check existing players and scores before changing storage engines.')


def unit_path(path):
    """A path as a systemd unit can take it without quoting or escaping."""
    text = path.as_posix()
    if any(c.isspace() or c in '%$\\"\';' or ord(c) < 32 or ord(c) == 127 for c in text):
        raise ValueError('The archive server needs website and data paths without spaces, quotes, %, $, ; or backslashes.')
    return text


def pack_setup(stage, port, user, target, state):
    """Point the staged .htaccess and unit of the archive server (tools/pack_server.py) at this site."""
    edits = {'.htaccess': [('http://127.0.0.1:8093/pack', f'http://127.0.0.1:{port}/pack')],
             'tools/zitrostats-pack.service': [
                 ('User=www-data', 'User=' + user),
                 ('/var/www/zitrostats/tools/pack_server.py --data /var/lib/zitrostats --listen 127.0.0.1:8093',
                  f'{unit_path(target)}/tools/pack_server.py --data {unit_path(state)} --listen 127.0.0.1:{port}'),
                 ('ReadWritePaths=/var/lib/zitrostats', 'ReadWritePaths=' + unit_path(state))]}
    for name, pairs in edits.items():
        path = stage / name
        text = path.read_bytes().decode('utf-8')
        for old, new in pairs:
            if text.count(old) != 1:
                raise ValueError(f'Unexpected {name} in this release: {old}')
            text = text.replace(old, new)
        path.write_bytes(text.encode('utf-8'))


def mail_setup(stage, user, target, state, php):
    """7.7.0: point the staged unit of the mail worker (tools/mail-worker.php) at this site."""
    path = stage / 'tools/zitrostats-mail.service'
    text = path.read_bytes().decode('utf-8')
    for old, new in [('User=www-data', 'User=' + user),
                     ('/usr/bin/php /var/www/zitrostats/tools/mail-worker.php', f'{unit_path(Path(php))} {unit_path(target)}/tools/mail-worker.php'),
                     ('ReadWritePaths=/var/lib/zitrostats', 'ReadWritePaths=' + unit_path(state))]:
        if text.count(old) != 1:
            raise ValueError(f'Unexpected tools/zitrostats-mail.service in this release: {old}')
        text = text.replace(old, new)
    path.write_bytes(text.encode('utf-8'))


def website(args):
    target, state = args.target.resolve(), args.data_dir.resolve()
    public_url = args.public_url.rstrip('/')
    if public_url:
        address = urlsplit(public_url)
        if (address.scheme != 'https' or not address.hostname or address.username is not None or
                address.password is not None or any(c in public_url for c in '\\?#') or
                any(ord(c) <= 32 or ord(c) == 127 for c in public_url) or address.port == 0):
            raise ValueError('Use the public HTTPS URL of the website, optionally with its installation path.')
    if state == target or target in state.parents or state in target.parents:
        raise ValueError('Choose separate paths for the website and private state.')
    pack = f'http://127.0.0.1:{args.pack_port}' if args.pack_server else ''
    # 7.7.0: the user of the website's PHP for the services (--pack-user is its older name)
    args.php_user = args.php_user or args.pack_user
    php = ''
    if args.mail_worker:
        if os.name != 'posix':
            raise ValueError('--mail-worker writes a systemd service (Linux). On Windows run '
                             '"php tools/mail-worker.php --once" every minute from the Task Scheduler as the user of the website.')
        if not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_.-]{0,31}', args.php_user):
            raise ValueError("Give --php-user the system user of the website's PHP.")
        php = shutil.which(args.php) or ''
        if not php.startswith('/'):
            raise ValueError('--mail-worker needs PHP by its full path on this machine (--php /usr/bin/php).')
        for path in (target, state, Path(php)):
            unit_path(path)
    if pack:
        if not 1024 <= args.pack_port <= 65535:
            raise ValueError('Give the archive server a port from 1024 to 65535.')
        if not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_.-]{0,31}', args.pack_user):
            raise ValueError("Give --pack-user the system user of the website's PHP.")
        for path in (target, state):
            unit_path(path)
    if target.exists():
        raise ValueError(f'Website directory already exists: {target}')
    assets = [p.resolve(strict=True) for p in args.assets]
    if any(not p.is_dir() for p in assets):
        raise ValueError('Asset roots must be directories.')
    dbpass = secret('Website database password: ')
    admin = input('Choose the first panel admin name: ').strip()
    password = secret('Choose a panel password (10 to 72 UTF-8 bytes): ')
    if not admin or len(admin.encode()) > 64 or any(ord(c)<32 for c in admin):
        raise ValueError('Enter an admin name of 1 to 64 bytes.')
    if not 10 <= len(password.encode('utf-8')) <= 72 or '\0' in password or password != secret('Confirm panel password: '):
        raise ValueError('Panel passwords must match and contain 10 to 72 UTF-8 bytes.')
    conf = {'db': {'host':args.host, 'port':args.port, 'name':args.database, 'user':args.user, 'pass':dbpass},
            'servers':{args.server_id:args.server_name}, 'server_modes':{args.server_id:args.mode},
            'language':args.language, 'timezone':args.timezone, 'data_dir':str(state), 'public_base_url':public_url,
            'asset_dirs':list(map(str,assets)), 'pack_server':pack, 'admins':{}}
    state.mkdir(mode=0o770,exist_ok=True,parents=True)
    def populate(stage):
        src = ROOT / 'website'
        for path in [src / n for n in ('index.php','.htaccess','config.sample.php')]+sorted(src.glob('lib/*.php'))+sorted(src.glob('pages/*.php'))+sorted(src.glob('tools/*.php'))+[src/'tools/security.sql', src/'tools/player-auth.sql', src/'tools/shared-accounts.sql', src/'tools/community.sql', src/'tools/mail.sql', src/'tools/pack_server.py', src/'tools/zitrostats-pack.service', src/'tools/zitrostats-mail.service']+sorted(src.glob('assets/*.js'))+sorted(src.glob('assets/*.css'))+[src/'assets'/n for n in ('fa-solid-900.woff2','fontawesome-LICENSE.txt','fflate-LICENSE.txt')]:
            dest = stage / path.relative_to(src)
            dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(path,dest)
        if pack:
            pack_setup(stage, args.pack_port, args.pack_user, target, state)
        if args.rotation_dir:
            rotation=args.rotation_dir.resolve()
            if rotation==target or target in rotation.parents:
                raise ValueError('The rotation directory must be outside the web root.')
            conf['rotation_dirs']={args.server_id:str(rotation)}
        data = {'config':conf,'admin':admin,'password':password}
        sprites=src/'assets'/'replay-sprites'
        if sprites.is_dir():
            shutil.copytree(sprites,stage/'assets'/'replay-sprites')
        # 7.6.0: the names of the emoji of the editor, English and Polish (with their licence)
        emoji=src/'assets'/'emoji'
        if emoji.is_dir():
            shutil.copytree(emoji,stage/'assets'/'emoji')
        # 7.7.0 (audit I-01): the sounds of the notifications that come with the site (and where they come from)
        sounds=src/'assets'/'sounds'
        if sounds.is_dir():
            shutil.copytree(sounds,stage/'assets'/'sounds')
        if args.mail_worker:
            mail_setup(stage, args.php_user, target, state, php)
        if args.db_setup:
            prepare_database(args, 'web', dbpass)
        subprocess.run([args.php,str(stage/'tools/setup.php')],input=json.dumps(data).encode(),check=True)
    install_into(target,populate)
    print('Point the vhost at this directory. Give the PHP worker read access to config.php/admins.php and write access to the private data directory.')
    print('Sign in at index.php?p=login. Additional servers can be registered in the Servers tab.')
    # 7.7.0: the mail worker sends the e-mails of the game ([Mail] Method = website) and of the website
    if args.mail_worker and os.name == 'posix':
        print(f'The mail worker runs as {args.php_user}. Enable it:')
        print(f'  sudo cp {target}/tools/zitrostats-mail.service /etc/systemd/system/')
        print('  sudo systemctl daemon-reload && sudo systemctl enable --now zitrostats-mail')
        print('Then set the sender address in Admin -> Mail and send a test e-mail.')
    else:
        print(f'E-mails: run "{args.php} {target / "tools" / "mail-worker.php"} --once" every minute as the user of the website '
              '(or install.py web --mail-worker on Linux), then set the sender in Admin -> Mail.')
    if not pack:
        print('PHP sends the archives of All maps. tools/pack_server.py can send them instead (INSTALL.md).')
    elif os.name == 'posix':
        print(f"The archive server of All maps ({pack}) runs as {args.pack_user}, the user of the website's PHP. Enable it:")
        print(f'  sudo cp {target}/tools/zitrostats-pack.service /etc/systemd/system/')
        print('  sudo systemctl daemon-reload && sudo systemctl enable --now zitrostats-pack')
        print('  sudo a2enmod proxy proxy_http && sudo systemctl restart apache2')
        print(f'  curl -s {pack}/health')
    else:
        print(f'Run "{target / "tools" / "pack_server.py"}" --data "{state}" --listen 127.0.0.1:{args.pack_port} '
              f"with Python 3.9+ as a service of {args.pack_user}, the account of the website's PHP; "
              'Apache needs mod_proxy and mod_proxy_http.')


def main():
    cli=argparse.ArgumentParser(description=__doc__)
    sub=cli.add_subparsers(dest='command',required=True)
    upgrade = sub.add_parser('upgrade-game', help='upgrade program files on a stopped, backed-up game server, preserving its settings and data')
    upgrade.add_argument('target', type=Path)
    for name,desc in [('game','install the Script Core 3 game script'),('web','install the PHP website'),
                      ('grants','print the SQL for the website account'),('database','prepare MariaDB without installing files')]:
        p=sub.add_parser(name,help=desc)
        p.add_argument('--database',default='soldat_stats')
        p.add_argument('--user', default=None if name=='database' else ('zitrostats' if name=='game' else 'zitroweb'))
        p.add_argument('--account-host',default='localhost',help='host part of the MariaDB application account')
        if name=='grants':
            continue
        p.add_argument('--host',default='127.0.0.1')
        p.add_argument('--port',type=int,default=3306)
        p.add_argument('--db-setup', choices=('create','existing'), required=name=='database',
                       help='provision a new MariaDB database or use an existing database; prompts for administrator credentials')
        p.add_argument('--db-admin', default='root', help='database administrator for optional provisioning')
        transport = p.add_mutually_exclusive_group()
        transport.add_argument('--db-socket', type=Path, help='local MariaDB Unix socket for installer authentication')
        transport.add_argument('--db-ca', type=Path, help='CA bundle for a verified TLS connection')
        if name=='database':
            p.add_argument('--role', choices=('game','web'), required=True)
            continue
        p.add_argument('target',type=Path)
        p.add_argument('--mode',choices=MODES,required=True)
        p.add_argument('--server-id',type=int,required=True)
        if name=='game':
            storage=p.add_mutually_exclusive_group()
            storage.add_argument('--mirror',action='store_true',help='local game files with SQL tables for the website')
            storage.add_argument('--mysql-primary',action='store_true',help='authoritative SQL per server with a durable queue')
            p.add_argument('--live',action='store_true')
        else:
            p.add_argument('--server-name',required=True)
            p.add_argument('--data-dir',type=Path,required=True)
            p.add_argument('--rotation-dir',type=Path,help='private exchange directory for the map rotation worker')
            p.add_argument('--assets',action='append',default=[],type=Path)
            p.add_argument('--php',default='php')
            p.add_argument('--language',choices=('pl','en'),default='en')
            p.add_argument('--timezone',default='UTC')
            p.add_argument('--public-url',default='',help='public HTTPS site URL for Steam sign-in and shared links')
            p.add_argument('--pack-server',action='store_true',
                           help='let tools/pack_server.py send the archives of All maps instead of PHP (Apache mod_proxy_http)')
            p.add_argument('--pack-port',type=int,default=8093,help='its port on 127.0.0.1 (default 8093)')
            p.add_argument('--pack-user',default='www-data',help="the system user of the website's PHP, for its service")
            p.add_argument('--mail-worker',action='store_true',
                           help='fill in tools/zitrostats-mail.service, the service that sends the e-mails (systemd)')
            p.add_argument('--php-user',default=None,help="the system user of the website's PHP for the services (default: --pack-user)")
    args=cli.parse_args()
    if args.command=='database' and args.user is None:
        args.user = 'zitrostats' if args.role=='game' else 'zitroweb'
    if not (1<=getattr(args,'server_id',1)<=65535 and 1<=getattr(args,'port',3306)<=65535):
        cli.error('Server ID and database port must be between 1 and 65535.')
    {'game':game,'web':website,'grants':grants,'database':database,'upgrade-game':upgrade_game}[args.command](args)


if __name__ == '__main__':
    try:
        main()
    except (ValueError,OSError,subprocess.CalledProcessError) as exc:
        sys.exit(str(exc))
