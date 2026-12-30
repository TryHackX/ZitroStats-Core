#!/usr/bin/env python3
"""Install or upgrade ZitroStats and optionally prepare its MariaDB database."""
import argparse
from functools import partial
import getpass
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import secrets
import shlex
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
                 # the verified recovery addresses, for the e-mails the members choose (website/lib/mail.php)
                 'zs_mail_contacts '
                 # the fight log (website/lib/fightlog.php): read only; the game's account writes and trims it
                 'zs_fights zs_fight_state zs_fight_accounts').split()
# the library's tables the website also writes to: its requests (resets, seasons, backups, settings)
WEB_REQUEST_TABLES = ('zs_climb_decisions', 'zs_settings_requests')
GAME_FILES = ('config.ini', 'main.pas', 'zitrostats_dll.dll', 'zitrostats_dll.so')
# every setting with its explanation, for people: the game does not read it
SETTINGS_TEMPLATE = 'settings.example.ini'
GAME_RIGHTS = 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX'
WEB_RIGHTS = {
    'zs_web_login_limits':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_login_events':'SELECT,INSERT,DELETE',
    'zs_web_ratings':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_run_plays':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_run_totals':'SELECT,INSERT,UPDATE', 'zs_web_report_senders':'SELECT,INSERT,UPDATE',
    'zs_web_run_reports':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_map_reports':'SELECT,INSERT,UPDATE,DELETE',
    # the reports of lost accounts (the game writes the row, the website the details and the decision) and the networks of the accounts
    'zs_web_account_reports':'SELECT,UPDATE', 'zs_account_places':'SELECT',
    'zs_web_members':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_favorites':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_ratings':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_member_events':'SELECT,INSERT,DELETE',
    'zs_web_moderation_log':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_staff':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_requests':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_request_votes':'SELECT,INSERT,DELETE',
    'zs_web_notifications':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_privacy':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_uploads':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_lists':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_list_items':'SELECT,INSERT,DELETE', 'zs_web_list_pins':'SELECT,INSERT,DELETE',
    'zs_web_follows':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_follow_marks':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_list_hits':'SELECT,INSERT,DELETE', 'zs_web_rotation_stats':'SELECT,INSERT,UPDATE', 'zs_web_tier_votes':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_tier_reviews':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_upload_maps':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_profile_links':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_chat_lines':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_comments':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_comment_votes':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_threads':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_messages':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_pm_typing':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_friends':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_blocks':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_content_reports':'SELECT,INSERT,UPDATE,DELETE',
    'zs_web_member_profiles':'SELECT,INSERT,UPDATE,DELETE',
    # the e-mails (website/tools/mail.sql): the queue the mail worker sends, the members' choices
    'zs_web_mail':'SELECT,INSERT,UPDATE,DELETE', 'zs_web_mail_prefs':'SELECT,INSERT,UPDATE,DELETE',
    # the tele sets of the maps (website/tools/tele.sql)
    'zs_web_tele_sets':'SELECT,INSERT,UPDATE,DELETE',
    # the public set of AntiFake (website/tools/antifake-site.sql); the AntiFake worker writes it
    'zs_afpub_accounts':'SELECT', 'zs_afpub_visits':'SELECT', 'zs_afpub_profiles':'SELECT', 'zs_afpub_state':'SELECT',
    # "My AntiFake data" (off by default): the page inserts an ask and reads the worker's answer - the only
    # right beyond SELECT on the public set
    'zs_afpub_own_asks':'SELECT,INSERT', 'zs_afpub_own':'SELECT'
}
# AntiFake. Its shared database (soldat_antifake) holds what the games exchange (af_db_*, and
# af_web_* of AntiFake 2.2.0, made at its first start) and the website's index (afx_*) and archive of visits (afa_*);
# the website's database holds the public set (zs_afpub_*). The public account has no right in AntiFake's database.
# Three accounts of their own: the panel's, and the worker's two - its reader alone reads af_db_* and writes nothing,
# its writer has no right on af_db_* and af_web_*, so no query that writes can hold a lock of the games' exchange.
AF_SOURCE_TABLES = ('af_db_profiles', 'af_db_geo', 'af_db_verdicts', 'af_db_meta')
AF_WEB_TABLES = ('af_web_servers', 'af_web_shared', 'af_web_requests')
AF_PANEL_RIGHTS = {'afx_*': 'SELECT', 'afa_*': 'SELECT', 'af_web_servers': 'SELECT', 'af_web_shared': 'SELECT',
                   'af_web_requests': 'SELECT,INSERT', 'afx_audit': 'SELECT,INSERT', 'afx_jobs': 'SELECT,INSERT'}
AF_WORKER_RIGHTS = {'afx_*': 'SELECT,INSERT,UPDATE,DELETE', 'afa_*': 'SELECT,INSERT,UPDATE,DELETE',
                    'afx_audit': 'SELECT,INSERT,DELETE'}
# the worker in the website's database: the public set, the columns of zs_players the links to profiles need, and which
# profile without Steam belongs to which computer (hashes in the tables of the accounts the games share, Engine =
# mysql-primary). The website's public account reads none of these three
AF_PLAYER_COLUMNS = ('server_id', 'profile_id', 'name', 'site_steam', 'steam_id')
AF_ACCOUNT_RIGHTS = {'zs_account_members': 'SELECT (server_id,profile_id,born,account_id)',
                     'zs_account_aliases': 'SELECT (alias_key,account_id)', 'zs_account_computers': 'SELECT (computer,account_id)'}
AF_WORKER_SITE_RIGHTS = {'zs_afpub_*': 'SELECT,INSERT,UPDATE,DELETE', 'zs_players': f"SELECT ({','.join(AF_PLAYER_COLUMNS)})",
                         **AF_ACCOUNT_RIGHTS}
# the tables a game makes at its start, so a database may lack them: rights on them only where they are
AF_LATER_TABLES = (*AF_WEB_TABLES, *AF_ACCOUNT_RIGHTS)
AF_READER_RIGHTS = {table: 'SELECT' for table in (*AF_SOURCE_TABLES, 'af_web_servers')}
# the time limit of one query in the definition of the account, in seconds (the reader's limits of locks and idle
# transactions are set by the worker on its connection: an account cannot hold them)
AF_STATEMENT_SECONDS = {'panel': 10, 'reader': 30}
AF_WORKER_ON_WINDOWS = ('On Windows let the Task Scheduler start "php tools/antifake-worker.php --loop --quiet --max-seconds=3600" '
                        'every hour as a user of its own, with ZS_AF_WORKER_CONFIG naming its settings '
                        '(tools/zitrostats-antifake.service).')


# what a file of --answers may hold: everything the commands ask for, so that a script runs them with nobody at the console
ANSWERS = ('database_admin_password', 'game_database_password', 'website_database_password', 'panel_admin', 'panel_password',
           'antifake_panel_password', 'antifake_worker_password', 'antifake_reader_password')
answers = None
# what the panel saves in the private data folder, as install.py web --panel-settings takes it over from another website. The rest
# there belongs to the database (the key of the votes, what was merged) or is made again
PANEL_SETTINGS = ('theme.txt', 'icon-pack.json', 'icon-*.woff2', 'menu.json', 'times.json', 'community.json', 'webchat.json', 'antifake.json',
                  'mail.json', 'login-policy.json', 'captcha.json', 'reports.txt', 'reviews.json', 'allmaps.json', 'map-uploads-*.json',
                  'map-downloads-*.json', 'music-limits.json', 'music.json', 'music/*', 'sounds.json', 'sounds/*')


def read_answers(source):
    """The JSON object of --answers, one file for all the commands; '-' is standard input."""
    path = Path(source)
    if source != '-' and os.name == 'posix' and path.stat().st_mode & 0o077:
        raise ValueError(f'Others may read the passwords in {path}. Run chmod 600 on it first.')
    try:
        found = json.loads(sys.stdin.read() if source == '-' else path.read_text(encoding='utf-8'))
    except ValueError:
        found = None
    # no word of what stands there: it may be a password
    if not isinstance(found, dict) or not all(isinstance(value, str) for value in found.values()):
        raise ValueError('--answers needs a JSON object in UTF-8: {"name": "text", ...}.')
    unknown = sorted(set(found) - set(ANSWERS))
    if unknown:
        raise ValueError(f'--answers: nothing asks for {", ".join(unknown)}. It may hold: {", ".join(ANSWERS)}.')
    return found


def answer(name, ask, default=None):
    """What --answers says about it; without that option the person at the console says it."""
    if answers is None:
        return ask()
    value = answers.get(name, default)
    if value is None:
        raise ValueError(f'--answers says nothing about {name}.')
    return value


def secret(name, prompt):
    value = answer(name, lambda: getpass.getpass(prompt))
    if not value or any(ord(c) < 32 for c in value):
        raise ValueError(('Enter' if answers is None else f'Give {name}') + ' a non-empty password without control characters.')
    return value


def administrator_password():
    return answer('database_admin_password',
                  lambda: getpass.getpass('Database administrator password (Enter for socket/passwordless login): '), '')


def write_private(path, data):
    # a settings.ini may hold letters of another code page (--settings): they stay as they are
    with path.open('x', encoding='utf-8', errors='surrogateescape', newline='\n') as f:
        os.chmod(path, 0o640)
        f.write(data)


def ini_with(text, values):
    """The text of a settings.ini with the values [(section, key, value, always)]. A key the text has gets the new value
    only with 'always'; one it does not have goes to the end of its section. Of two lines with one key the last counts, as
    in the game."""
    lines = text.splitlines()
    for section, key, value, always in values:
        new, inside, line_of_key, end = f'{key} = {value}', False, None, None
        for i, line in enumerate(map(str.strip, lines)):
            if line.startswith('['):
                inside = line[1:].split(']')[0].strip().casefold() == section.casefold()
                end = i + 1 if inside else end
            elif inside and line and line[0] not in ';#':
                end = i + 1
                if line.split('=')[0].strip().casefold() == key.casefold():
                    line_of_key = i
        if end is None:
            lines += [*([''] if lines else []), f'[{section}]', new]
        elif line_of_key is None:
            lines.insert(end, new)
        elif always:
            lines[line_of_key] = new
    return '\n'.join(lines) + '\n'


def ini_values(words, own):
    """--set Section.Key=Value, as often as needed. own: the keys that have options of their own."""
    out = []
    for word in words:
        match = re.fullmatch(r'(\w+)\.(\w+)=([^\r\n\0]*)', word)
        if not match:
            raise ValueError(f'--set wants Section.Key=Value, not {word.split("=")[0]}.')
        section, key, value = match[1], match[2], match[3].strip()
        if (section.casefold(), key.casefold()) in own:
            raise ValueError(f'[{section}] {key} has an option of its own; --set cannot change it.')
        out.append((section, key, value, True))
    return out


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


def folder_owner(path):
    about = path.stat()
    return about.st_uid, about.st_gid


def hand_over(stage, root, made):
    """Root installs, but the game runs as the owner of the server directory: it has to read settings.ini, and to write in
    this directory when a setting is changed on the website. made: the directories this run made around it. Returns what
    the administrator has to do, if anything."""
    if not hasattr(os, 'geteuid') or os.geteuid() != 0:
        return ''
    uid, gid = folder_owner(root)
    if uid == 0:
        target = shlex.quote(str(root / 'scripts' / 'ZitroStats-Core'))
        return ('The server directory belongs to root. If the game runs under an account of its own, give it the files:\n'
                f'  sudo chown -R <game account>: {target}')
    for path in (*made, stage, *stage.rglob('*')):
        os.chown(path, uid, gid, follow_symlinks=False)
    try:
        name = root.owner()
    except (KeyError, NotImplementedError):
        name = uid
    return f'The files belong to {name}, the owner of the server directory: the game has to run under this account.'


def game(args):
    root = args.target.resolve()
    if not (root / 'server.ini').is_file():
        raise ValueError('Pass the Soldat server directory containing server.ini.')
    # mixed is Climb with the fights - the runs are timed and the fights counted
    climb = args.mode in ('climb', 'mixed')
    engine = 'mysql-primary' if args.mysql_primary else ('mirror' if args.mirror else 'local')
    sql = engine != 'local'
    if args.db_setup and not sql:
        raise ValueError('--db-setup requires --mysql-primary or --mirror.')
    if args.live and not (climb and sql):
        raise ValueError('--live requires --mode climb or mixed and either --mysql-primary or --mirror.')
    args.install_path = root / 'scripts' / 'ZitroStats-Core'
    if args.install_path.exists():
        raise ValueError(f'ZitroStats is there already: {args.install_path}. Use install.py upgrade-game to update it.')
    # --settings: the settings.ini of another server, or some lines of one. What this command names stands above it (True below), the rest
    # of the installer's values only where that file is silent
    text = args.settings.read_text(encoding='utf-8-sig', errors='surrogateescape') if args.settings else ''
    if args.settings and not re.search(r'^\s*\[\w+\]', text, re.M):
        raise ValueError(f'{args.settings} has no [section] of a settings.ini in it.')
    more = ini_values(args.set, {('mysql', key) for key in ('serverid', 'engine', 'host', 'port', 'database', 'user', 'password')} |
                      {('climb', 'enabled')})
    settings = [('MySQL', 'ServerID', args.server_id, True), ('MySQL', 'Engine', engine, True)]
    if sql:
        password = secret('game_database_password', 'Game database password: ')
        for key, value in [('Host', args.host), ('Port', args.port), ('Database', args.database),
                           ('User', args.user), ('Password', password)]:
            value = str(value)
            if value != value.strip() or re.search(r'[\r\n\x00]', value):
                raise ValueError('INI fields must be a single line without surrounding whitespace.')
            settings.append(('MySQL', key, value, True))
        settings += [('MySQL', 'WebsiteTables', 1, False), ('MySQL', 'FullJson', 1, False)]
    settings += [('Climb', 'Enabled', int(climb), True), ('Climb', 'Team', 0, False),
                 # without a database none of them, whatever the file says
                 ('Climb', 'MySQLTables', int(climb and sql), not sql), ('Climb', 'ReplaysToMySQL', int(climb and sql), not sql),
                 ('Climb', 'WebLiveMotion', int(climb and args.live), args.live or not sql)]
    if args.mode == 'mixed' or climb and args.settings:
        settings.append(('Climb', 'CountCombatStats', int(args.mode == 'mixed'), True))
    if climb:
        settings += [('Climb', 'BoostGrenadeKits', 1, False), ('HUD', 'DefaultOn', 1, False)]
    else:
        # as in the template; in a mode without teams it does nothing
        settings.append(('Balance', 'Enabled', 1, False))
    if sql:
        # the website sends the e-mails of the game (website/tools/mail-worker.php; Admin -> Mail)
        settings += [('Mail', 'Enabled', 1, False), ('Mail', 'Method', 'website', False)]
    text = ini_with(text, settings + more)
    # this installation's mark; --db-setup reserves the ServerID for it (zs_server_ids)
    args.install_id = uuid.uuid4().hex
    made = [] if args.install_path.parent.exists() else [args.install_path.parent]
    owner = []
    def populate(stage):
        for name in (*GAME_FILES, SETTINGS_TEMPLATE):
            shutil.copyfile(ROOT / name, stage / name)
        write_private(stage / 'settings.ini', text)
        # before the database: when this fails, nothing is left there
        owner.append(hand_over(stage, root, made))
        if args.db_setup:
            prepare_database(args, 'game', password)
    install_into(args.install_path, populate)
    if owner[0]:
        print(owner[0])
    if sql and not args.db_setup:
        print(f'Without --db-setup the ServerID {args.server_id} is not reserved: make sure no other server of the database uses it.')
    if sql:
        print('E-mails ([Mail] Method = website): the website sends them. Run its mail worker (install.py web --mail-worker, '
              'or tools/mail-worker.php) and set the sender in Admin -> Mail; without a website set [Mail] Enabled = 0.')
    print(f'{SETTINGS_TEMPLATE} beside settings.ini explains every setting.' +
          ('' if re.search(r'^\s*ConfirmPassword\s*=\s*\S', text, re.I | re.M) else ' Add ConfirmPassword under [Admin] to '
           'settings.ini: resets, restores and merges are refused without it.'))
    print('Enable [NETWORK] Scripting=1 and [ScriptCore3] AllowDlls=1 in server.ini. Restart Soldat.')


def validate_sql_names(args):
    for value in (args.database, args.user):
        if not re.fullmatch(r'[A-Za-z0-9_]{1,64}', value):
            raise ValueError('For generated grants use a database and user containing letters, digits or underscores.')
    if not re.fullmatch(r'[A-Za-z0-9_.:%-]{1,255}', args.account_host):
        raise ValueError('Invalid SQL account host.')


def website_grants(args, mariadb=False):
    validate_sql_names(args)
    user = f"'{args.user}'@'{args.account_host}'"
    yield f'USE `{args.database}`;'
    for name in ('security.sql', 'player-auth.sql', 'shared-accounts.sql', 'community.sql', 'mail.sql', 'antifake-site.sql', 'tele.sql'):
        source = (ROOT / 'website/tools' / name).read_text(encoding='utf-8')
        if name == 'player-auth.sql' or mariadb and name == 'shared-accounts.sql':
            tables, procedure = source.split('DROP PROCEDURE IF EXISTS zs_web_check_player;', 1)
            # The verifier is installed once, the one of shared-accounts.sql. OR REPLACE preserves the grants of other
            # sites; MySQL knows only DROP and CREATE.
            source = tables
            if name == 'shared-accounts.sql':
                source += procedure.replace('CREATE PROCEDURE ', 'CREATE OR REPLACE PROCEDURE ', 1)
        yield source
        if name == 'shared-accounts.sql':
            # At once: DROP PROCEDURE took the right away, and an error in a later file would leave the players without
            # the login with the password of the game.
            yield f'GRANT EXECUTE ON PROCEDURE `{args.database}`.zs_web_check_player TO {user};'
    yield f'GRANT SELECT ON `{args.database}`.zs_web_login_directory TO {user};'
    yield f'GRANT SELECT (server_id,profile_id,account_stamp,salt,iterations,codepage) ON `{args.database}`.zs_player_credentials TO {user};'
    for table in PUBLIC_TABLES:
        rights = 'SELECT,INSERT' if table in WEB_REQUEST_TABLES else 'SELECT'
        grant = f'GRANT {rights} ON \x60{args.database}\x60.{table} TO {user}'.replace("'", "''")
        yield (f"SET @zgrant=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() "
               f"AND table_name='{table}'),'{grant}','DO 0');")
        yield 'PREPARE zstmt FROM @zgrant; EXECUTE zstmt; DEALLOCATE PREPARE zstmt;'
    for table, rights in WEB_RIGHTS.items():
        yield f'GRANT {rights} ON `{args.database}`.{table} TO {user};'


def write_sql(lines, args):
    """The SQL on the screen, or in the file of --output: UTF-8 with LF, which '>' of PowerShell does not keep."""
    text = '\n'.join(lines)
    if args.output is None:
        print(text)
        return
    args.output.write_bytes((text + '\n').encode('utf-8'))
    print(f'Written: {args.output}. Apply it as the owner of the database:\n'
          f'  mariadb -u root -p -e "source {args.output.as_posix()}"\n'
          'With MySQL the command is mysql. When it prints an ERROR, correct what it names and run it again.')


def grants(args):
    write_sql(website_grants(args), args)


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
                             'original installation and keep its storage engine; see INSTALL.md, Upgrade from any version.')
    elif 'zs_db_accounts' in tables:
        cur.execute(f'SELECT 1 FROM {schema}.zs_db_accounts LIMIT 1')
        if cur.fetchone():
            raise ValueError('Found a populated legacy shared database without ServerID metadata. '
                             'Use upgrade-game with the original settings; see INSTALL.md, Upgrade from any version.')
    scoped = PUBLIC_TABLES + ['zs_game_stores', 'zs_game_records', 'zs_player_credentials',
                              'zs_account_members', 'zs_account_imports', 'zs_db_recovery', 'zs_web_ratings',
                              'zs_web_run_totals', 'zs_web_run_plays', 'zs_web_run_reports', 'zs_web_map_reports',
                              'zs_web_account_reports', 'zs_account_places',
                              'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_requests', 'zs_web_notifications',
                              'zs_web_uploads', 'zs_web_lists', 'zs_web_rotation_stats', 'zs_web_follows', 'zs_web_follow_marks',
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
    """A ServerID belongs to one installation (zs_server_ids, under the installer's lock). A second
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


def setup_driver(args):
    """PyMySQL for a database setup: the module, its CLIENT flags, a connection class that refuses a server without
    the TLS asked for, and the settings of the connection by --host, --db-socket and --db-ca."""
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
    return pymysql, CLIENT, SetupConnection, connection


def game_sql(args):
    """What prepare_database does for the game's account, for the administrator of a MySQL server."""
    account = f"'{args.user}'@'{args.account_host}'"
    scope = args.database.replace('_', r'\_')
    lines = [f"CREATE USER {account} IDENTIFIED BY '...';", f'GRANT {GAME_RIGHTS} ON `{scope}`.* TO {account};']
    if args.db_setup == 'create':
        lines.insert(0, f'CREATE DATABASE `{args.database}` CHARACTER SET utf8mb4;')
    then = ('Nothing is installed yet: then run the same install.py game without --db-setup.' if args.command == 'game'
            else 'Nothing was changed.')
    return ("On MySQL run these commands as its administrator, with the game's password in place of the dots:\n  " +
            '\n  '.join(lines) + '\n' + then)


def check_admin_session(cur, connection, manual):
    """The administrator's session: verified TLS where it was asked for, and MariaDB (manual: what to do without it);
    its CURRENT_USER()."""
    if connection.get('ssl'):
        cur.execute("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
        cipher = cur.fetchone()
        if not cipher or not cipher[1]:
            raise ValueError('The remote database connection must use verified TLS.')
    cur.execute('SELECT VERSION(), CURRENT_USER()')
    version, administrator = cur.fetchone()
    if 'mariadb' not in version.lower():
        raise ValueError(f'Automatic database setup requires MariaDB. {manual}')
    return administrator


def setup_lock(cur, database):
    """One setup of a database at a time; MariaDB gives the lock back when the connection ends."""
    cur.execute('SELECT GET_LOCK(%s,10)', ('zitrostats.install.' + sha256(database.casefold().encode()).hexdigest()[:40],))
    if cur.fetchone()[0] != 1:
        raise ValueError('Another database setup is running. Retry after it completes.')


def find_schema(cur, name):
    """A database as the server spells it; None when there is none of the name."""
    cur.execute('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME=BINARY %s '
                'OR (@@lower_case_table_names<>0 AND BINARY LOWER(SCHEMA_NAME)=BINARY LOWER(%s))', (name, name))
    found = cur.fetchone()
    return found[0] if found else None


def schema_tables(cur, name):
    cur.execute('SELECT TABLE_NAME FROM information_schema.TABLES WHERE BINARY TABLE_SCHEMA=BINARY %s', (name,))
    return {r[0] for r in cur.fetchall()}


def account_grants(cur, account):
    """The rights of an account that exists, line by line; None when it does not."""
    cur.execute('SELECT 1 FROM mysql.user WHERE User=%s AND Host=%s', account)
    if not cur.fetchone():
        return None
    cur.execute('SHOW GRANTS FOR %s@%s', account)
    return cur.fetchall()


def check_login(connect, account, password):
    """Sign in with the password and see that the server took this account, not one of another host."""
    with connect(user=account[0], password=password.encode('utf-8')) as app, app.cursor() as check:
        check.execute('SELECT CURRENT_USER()')
        if check.fetchone()[0] != '@'.join(account):
            raise ValueError('Credentials matched a different SQL account host. Check --account-host '
                             'and run setup from the application host.')


def run_sql(cur, statements):
    for statement in statements:
        cur.execute(statement)
        while cur.nextset():
            pass


def setup_error(exc, step, more=''):
    """A database error in words of ours: some of the server's own hold a part of the SQL, with a password in it."""
    number = exc.args[0] if exc.args and isinstance(exc.args[0], int) else 'connection'
    return ValueError(f'MariaDB error {number} while {step}. Check credentials, host, TLS and '
                      f'administrator privileges. Existing application passwords are never reset.{more}')


def prepare_database(args, role, app_password):
    validate_sql_names(args)
    if args.database.lower() in {'mysql', 'sys', 'performance_schema', 'information_schema', 'test'}:
        raise ValueError('Choose a dedicated ZitroStats database.')
    if args.user.casefold() in {'root', 'mysql', 'mariadb.sys', args.db_admin.casefold()}:
        raise ValueError('Choose a dedicated application user distinct from the database administrator.')
    if role == 'web' and args.db_setup == 'create':
        raise ValueError('First prepare and start the game writer, then install the web role with --db-setup existing.')
    pymysql, CLIENT, SetupConnection, connection = setup_driver(args)
    admin_password = administrator_password()
    step = 'connecting as database administrator'
    try:
        # Multi-statements are used solely for the release's bundled SQL migrations.
        with SetupConnection(**connection, user=args.db_admin, password=admin_password.encode('utf-8'),
                             client_flag=CLIENT.MULTI_STATEMENTS) as db, db.cursor() as cur:
            administrator = check_admin_session(cur, connection, game_sql(args) if role == 'game' else
                                                'Use install.py grants for MySQL.')
            if administrator.split('@', 1)[0].casefold() == args.user.casefold():
                raise ValueError('The application account must differ from the database administrator.')
            setup_lock(cur, args.database)
            step = 'checking the selected schema'
            schema = find_schema(cur, args.database)
            if args.db_setup == 'existing' and not schema:
                raise ValueError('The selected database does not exist. Check --database or choose --db-setup create.')
            if args.db_setup == 'create' and schema:
                raise ValueError('The selected database already exists. To use it explicitly choose --db-setup existing.')
            tables = set()
            if schema:
                args.database = schema
                tables = schema_tables(cur, schema)
                if tables and not tables.intersection(PUBLIC_TABLES + ['zs_db_accounts', 'zs_game_stores', 'zs_server_ids']):
                    raise ValueError('The selected nonempty database has no recognized ZitroStats tables.')
                if role == 'game' and any(not name.startswith('zs_') for name in tables):
                    raise ValueError('This database also contains unrelated tables. Automatic game-writer grants '
                                     'require a dedicated database. Keep the existing account or grant access manually.')
            if role == 'web' and not {'zs_players', 'zs_maps', 'zs_server'} <= tables:
                raise ValueError('Start the game with website tables enabled before applying the web grants.')
            if args.command == 'game' and schema:
                check_fresh_server_id(cur, args, tables)
                # a ServerID another installation holds is refused before any SQL account is made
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
            rights = account_grants(cur, account)
            if rights is not None:
                check_application_grants(rights, args, role)
            else:
                step = 'creating the application account'
                cur.execute('CREATE USER %s@%s IDENTIFIED BY %s', (*account, app_password))
            step = 'verifying the application password and matching account host'
            app_connection = connection.copy()
            if role == 'game':
                app_connection.pop('unix_socket', None)
            check_login(partial(SetupConnection, **app_connection), account, app_password)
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
                run_sql(cur, website_grants(args, mariadb=True))
        print(f'MariaDB {role} setup completed for {args.database} and {args.user}@{args.account_host}.')
    except pymysql.MySQLError as exc:
        raise setup_error(exc, step, ' If a new database was created, retry with --db-setup existing.') from None


def database(args):
    password = secret('game_database_password' if args.role == 'game' else 'website_database_password',
                      'Application database password (existing or chosen new password): ')
    prepare_database(args, args.role, password)


def sql_tables(name):
    """The tables a bundled SQL file makes, in its order."""
    return re.findall(r'CREATE TABLE IF NOT EXISTS (\w+)', (ROOT / 'website/tools' / name).read_text(encoding='utf-8'))


def af_spread(rights, tables):
    """{table: rights}: a pattern (afx_*) for each table it covers, a table by its name over the pattern."""
    out = {t: r for p, r in rights.items() if p.endswith('*') for t in tables if t.startswith(p[:-1])}
    out.update((t, r) for t, r in rights.items() if not t.endswith('*'))
    return out


def af_roles(args):
    """role => (account, {(database, table): rights}) of the AntiFake branch."""
    index, public = sql_tables('antifake.sql'), sql_tables('antifake-site.sql')
    def on(database, rights, tables):
        return {(database, t): r for t, r in af_spread(rights, tables).items()}
    return {'panel': (args.panel_user, on(args.af_database, AF_PANEL_RIGHTS, index)),
            'worker': (args.worker_user, {**on(args.af_database, AF_WORKER_RIGHTS, index),
                                          **on(args.database, AF_WORKER_SITE_RIGHTS, public)}),
            'reader': (args.reader_user, on(args.af_database, AF_READER_RIGHTS, ()))}


def validate_af_names(args):
    names = (args.af_database, args.database, args.panel_user, args.worker_user, args.reader_user)
    if not all(re.fullmatch(r'[A-Za-z0-9_]{1,64}', value) for value in names):
        raise ValueError('For the AntiFake grants use databases and users containing letters, digits or underscores.')
    if not re.fullmatch(r'[A-Za-z0-9_.:%-]{1,255}', args.account_host):
        raise ValueError('Invalid SQL account host.')
    if args.af_database.casefold() == args.database.casefold():
        raise ValueError("AntiFake's database and the website's are two databases (--af-database, --database).")
    users = {u.casefold() for u in names[2:]}
    if len(users) != 3:
        raise ValueError('The panel, the worker and its reader need three separate accounts.')
    if users & {'root', 'mysql', 'mariadb.sys', 'af_writer', getattr(args, 'db_admin', 'root').casefold()}:
        raise ValueError("Choose AntiFake accounts of their own, apart from the administrator and the games' af_writer.")


def antifake_grants(args):
    """The SQL of the AntiFake branch: the tables of the index and the archive (antifake.sql), the public set
    (antifake-site.sql), the rights of the three accounts table by table and the time limit of the queries of the
    panel and the reader. Rights on af_web_* and on the accounts the games share only where the table is: the games make
    them at their first start, so this runs again then."""
    validate_af_names(args)
    yield f'USE `{args.af_database}`;'
    yield (ROOT / 'website/tools/antifake.sql').read_text(encoding='utf-8')
    yield f'USE `{args.database}`;'
    yield (ROOT / 'website/tools/antifake-site.sql').read_text(encoding='utf-8')
    for role, (name, rights) in af_roles(args).items():
        user = f"'{name}'@'{args.account_host}'"
        for (database, table), right in rights.items():
            grant = f'GRANT {right} ON `{database}`.`{table}` TO {user}'
            if table not in AF_LATER_TABLES:
                yield grant + ';'
                continue
            grant = grant.replace("'", "''")
            yield (f"SET @zgrant=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY "
                   f"'{database}' AND table_name='{table}'),'{grant}','DO 0');")
            yield 'PREPARE zstmt FROM @zgrant; EXECUTE zstmt; DEALLOCATE PREPARE zstmt;'
        if role in AF_STATEMENT_SECONDS:
            yield f'ALTER USER {user} WITH MAX_STATEMENT_TIME {AF_STATEMENT_SECONDS[role]};'


def print_antifake_grants(args):
    write_sql(antifake_grants(args), args)


def af_privileges(text):
    """The rights of a GRANT line: (right, None) on the table, (right, frozenset of columns) on columns; in capitals."""
    return {(m[1], None if m[2] is None else frozenset(c.strip() for c in m[2].split(',')))
            for m in re.finditer(r'([A-Z]+(?: [A-Z]+)*)(?:\s*\(([^)]*)\))?', text.replace('`', '').upper())}


def check_antifake_grants(rows, args, role):
    """Refuse an existing account with any right beyond its AntiFake role: an administrator, the games'
    af_writer, the website's public account as the panel, a reader that may write."""
    allowed = {(d.casefold(), t.casefold()): r for (d, t), r in af_roles(args)[role][1].items()}
    for (line,) in rows:
        match = re.match(r'^GRANT (.+?) ON (.+?) TO ', line)
        if not match or ' WITH GRANT OPTION' in line:
            break
        rights, obj = match.groups()
        obj = obj.replace('`', '')
        if obj == '*.*' and rights == 'USAGE':
            continue
        database, _, table = obj.partition('.')
        want = af_privileges(allowed.get((database.casefold(), table.casefold()), ''))
        tables = {name for name, columns in want if columns is None}
        columns = {name: cols for name, cols in want if cols is not None}
        if not all(name in tables or (cols is not None and cols <= columns.get(name, frozenset()))
                   for name, cols in af_privileges(rights)):
            break
    else:
        return
    raise ValueError(f'The existing SQL account has privileges outside the AntiFake {role} role. '
                     'Use a separate account. Its current privileges were left intact.')


def antifake(args):
    """The AntiFake branch on AntiFake's existing database (known by af_db_meta) and the website's: the tables of the
    index, the archive and the public set, the three accounts and their rights; for a website that runs already also
    the files of the panel and of the worker (--antifake-file, --antifake-worker-config)."""
    validate_af_names(args)
    panel, worker = (path and path.resolve() for path in (args.antifake_file, args.antifake_worker_config))
    if any((folder / 'lib/antifake.php').is_file() for path in (panel, worker) if path for folder in path.parents):
        raise ValueError('Keep the AntiFake files outside the website.')
    if worker and os.name == 'posix':
        unit_path(worker)
    accounts = (('panel', args.panel_user), ('worker', args.worker_user), ('reader', args.reader_user))
    passwords = {role: secret(f'antifake_{role}_password', f'Password of the AntiFake {role} account {user} (existing or chosen new password): ')
                 for role, user in accounts}
    pymysql, CLIENT, SetupConnection, connection = setup_driver(args)
    admin_password = administrator_password()
    step = 'connecting as database administrator'
    try:
        with SetupConnection(**connection, user=args.db_admin, password=admin_password.encode('utf-8'),
                             client_flag=CLIENT.MULTI_STATEMENTS) as db, db.cursor() as cur:
            administrator = check_admin_session(cur, connection, 'Use install.py antifake-grants for MySQL.')
            if administrator.split('@', 1)[0].casefold() in {user.casefold() for _, user in accounts}:
                raise ValueError('The AntiFake accounts must differ from the database administrator.')
            setup_lock(cur, args.af_database)
            step = 'checking the databases'
            for attr in ('af_database', 'database'):
                schema = find_schema(cur, getattr(args, attr))
                if not schema:
                    raise ValueError(f'The database {getattr(args, attr)} does not exist. Check --af-database and --database.')
                setattr(args, attr, schema)
            missing = set(AF_SOURCE_TABLES) - schema_tables(cur, args.af_database)
            if missing:
                raise ValueError(f'This is no database of AntiFake ({", ".join(sorted(missing))} missing). '
                                 'Start a game with AntiFake [MySQL] Engine = mysql on it first.')
            cur.execute('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE BINARY TABLE_SCHEMA=BINARY %s '
                        "AND TABLE_NAME='zs_players'", (args.database,))
            if not set(AF_PLAYER_COLUMNS) <= {r[0] for r in cur.fetchall()}:
                raise ValueError('Start the game with website tables enabled before connecting AntiFake.')
            for role, user in accounts:
                step = f'checking the AntiFake {role} account'
                account = (user, args.account_host)
                rights = account_grants(cur, account)
                if rights is not None:
                    check_antifake_grants(rights, args, role)
                else:
                    step = f'creating the AntiFake {role} account'
                    cur.execute('CREATE USER %s@%s IDENTIFIED BY %s', (*account, passwords[role]))
            for role, user in accounts:
                step = f'verifying the password of the AntiFake {role} account and its account host'
                check_login(partial(SetupConnection, **connection), (user, args.account_host), passwords[role])
            step = 'applying the AntiFake tables and privileges'
            run_sql(cur, antifake_grants(args))
        print(f'MariaDB AntiFake setup completed for {args.af_database} and {args.database}: '
              f'{args.panel_user}, {args.worker_user} and {args.reader_user} @{args.account_host}.')
        print('After the first start of AntiFake 2.2.0 run it again: its af_web_* tables get their rights then.')
        if panel or worker:
            antifake_site_files(args, panel, worker, passwords)
    except pymysql.MySQLError as exc:
        raise setup_error(exc, step) from None


def antifake_files(args, panel, worker, passwords):
    """The panel's connection file (0640, for the group of the website's PHP) and the worker's settings (0600,
    for its own user), each only when it is not there yet: an existing one is never overwritten. The worker needs no
    path of the website: the switches of the panel reach it as jobs in the database."""
    db = {'host': args.host, 'port': args.port, 'name': args.af_database}
    # a server that is not named has the same number in ZitroStats and in AntiFake
    servers = {str(args.server_id): args.server_id} if 'server_id' in args else {}
    if panel and 'panel' in passwords:
        panel.parent.mkdir(parents=True, exist_ok=True)
        write_private(panel, json.dumps({'db': {**db, 'user': args.panel_user, 'pass': passwords['panel']},
                                         'servers': servers, 'codepage': 1250, 'audit_key': secrets.token_hex(32)},
                                        indent=2) + '\n')
    if worker and 'worker' in passwords:
        worker.parent.mkdir(parents=True, exist_ok=True)
        data = {'reader': {**db, 'user': args.reader_user, 'pass': passwords['reader']},
                'writer': {**db, 'user': args.worker_user, 'pass': passwords['worker']},
                'stats_db': args.database, 'codepage': 1250,
                'servers': servers, 'archive_visit_days': 365, 'archive_day_days': 400}
        with worker.open('x', encoding='utf-8', newline='\n') as f:
            os.chmod(worker, 0o600)
            f.write(json.dumps(data, indent=2) + '\n')


def antifake_worker_steps(worker, user, unit):
    """The commands that give the worker its system user, its file and its service."""
    print(f'  sudo useradd --system --no-create-home --shell /usr/sbin/nologin {user}')
    print(f'  sudo chown {user}: {worker}')
    print(f'  sudo cp {unit} /etc/systemd/system/')
    print('  sudo systemctl daemon-reload && sudo systemctl enable --now zitrostats-antifake')


def antifake_site_files(args, panel, worker, passwords):
    """The missing files of the panel and of the worker of a website that runs already, and what is left to do by hand."""
    there = [path for path in (panel, worker) if path and path.exists()]
    antifake_files(args, None if panel in there else panel, None if worker in there else worker, passwords)
    for path in filter(None, (panel, worker)):
        print(f'{path}: ' + ('was there already, left as it is.' if path in there else 'written.'))
    if panel:
        print("The panel reads its file by this line in the website's config.php:")
        print(f"  'antifake_file' => '{panel.as_posix()}',")
        if os.name == 'posix':
            print("The group of the website's PHP may read it (www-data on Debian):")
            print(f'  sudo chgrp www-data {panel}')
    if worker and os.name == 'posix':
        print('The worker runs as a system user of its own, in no group of the website. In tools/zitrostats-antifake.service '
              'of the website set these three lines, with the paths of your PHP and of your website:')
        print('  User=soldataf')
        print(f'  Environment=ZS_AF_WORKER_CONFIG={worker}')
        print('  ExecStart=/usr/bin/php /var/www/zitrostats/tools/antifake-worker.php --loop --quiet --max-seconds=3600')
        print('Then, in the folder of the website:')
        antifake_worker_steps(worker, 'soldataf', 'tools/zitrostats-antifake.service')
    elif worker:
        print(AF_WORKER_ON_WINDOWS)


def replace_once(path, name, pairs):
    """Put the values of this site into a staged file of the release (name: what an error calls it); every old text stands
    there exactly once."""
    text = path.read_bytes().decode('utf-8')
    for old, new in pairs:
        if text.count(old) != 1:
            raise ValueError(f'Unexpected {name} in this release: {old}')
        text = text.replace(old, new)
    path.write_bytes(text.encode('utf-8'))


def antifake_setup(stage, user, target, php, worker):
    """Point the staged unit of the AntiFake worker (tools/antifake-worker.php) at this site and its settings."""
    name = 'tools/zitrostats-antifake.service'
    replace_once(stage / name, name, [
        ('User=soldataf', 'User=' + user),
        ('Environment=ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json', 'Environment=ZS_AF_WORKER_CONFIG=' + unit_path(worker)),
        ('ExecStart=/usr/bin/php /var/www/zitrostats/tools/antifake-worker.php',
         f'ExecStart={unit_path(Path(php))} {unit_path(target)}/tools/antifake-worker.php')])


def web_version(folder):
    match = re.search(r"define\('ZS_WEB_VERSION', '([0-9A-Za-z.\-]{1,20})'\)",
                      (folder / 'lib/bootstrap.php').read_text(encoding='utf-8', errors='replace'))
    return match[1] if match else 'old'


def upgrade_web(args):
    """Replace the program of a website in its own folder. What is not of a release stays as it is: config.php, admins.php,
    data/, pictures of its own. The files that were replaced, and the pages of the old version this one has no more, are
    kept in a folder beside the website."""
    target, src = args.target.resolve(), ROOT / 'website'
    if not all((target / name).is_file() for name in ('index.php', 'lib/bootstrap.php', 'config.php')):
        raise ValueError('Pass the folder of an installed website, the one with index.php, lib and config.php.')
    if target == src.resolve():
        raise ValueError('Extract the new release separately from the active website before upgrading.')
    names = website_files(src)
    gone = [name for folder in ('lib', 'pages') for name in (p.relative_to(target) for p in sorted((target / folder).glob('*.php')))
            if name not in names]
    before, after = web_version(target), web_version(src)
    about = (target / 'index.php').stat()
    root = hasattr(os, 'geteuid') and os.geteuid() == 0

    def like_the_old(path, mode):
        """Root replaces the files, the web server reads them: the owner and the rights index.php has now."""
        if os.name == 'posix':
            path.chmod(mode)
        if root:
            os.chown(path, about.st_uid, about.st_gid)

    def folder_of(name, base):
        for part in reversed(list(name.parents)[:-1]):
            if not (base / part).is_dir():
                (base / part).mkdir()
                like_the_old(base / part, 0o755)

    with tempfile.TemporaryDirectory(prefix='.zitrostats-web-', dir=target.parent) as temp:
        stage = Path(temp)
        for name in names:
            (stage / name).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(src / name, stage / name)
            like_the_old(stage / name, about.st_mode & 0o777)
        # the archive server on a port of its own (web --pack-port)
        rules = target / '.htaccess'
        port = re.search(r'http://127\.0\.0\.1:(\d{1,5})/pack', rules.read_text(encoding='utf-8', errors='replace')) if rules.is_file() else None
        if port and port[1] != '8093':
            replace_once(stage / '.htaccess', '.htaccess', [('http://127.0.0.1:8093/pack', port[0])])
        backup = Path(tempfile.mkdtemp(prefix=f'{target.name}-{before}-', dir=target.parent))
        for name in (*names, *gone):
            if (target / name).is_file():
                (backup / name).parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(target / name, backup / name)
        touched = []
        try:
            for name in names:
                folder_of(name, target)
                touched.append(name)
                os.replace(stage / name, target / name)
            for name in gone:
                touched.append(name)
                (target / name).unlink()
        except OSError:
            for name in touched:
                if (backup / name).is_file():
                    if not (target / name).is_file() or (target / name).read_bytes() != (backup / name).read_bytes():
                        shutil.copyfile(backup / name, target / name)
                        like_the_old(target / name, about.st_mode & 0o777)
                else:
                    (target / name).unlink(missing_ok=True)
            raise
    print(f'Website upgraded from {before} to {after}. The files it replaced: {backup}')
    print('To go back, copy that folder over the website. Lines of your own in .htaccess or robots.txt are there too.')
    if gone:
        print(f'{len(gone)} files of the old version are only there now.')
    units = []
    if os.name == 'posix':
        for unit in sorted(Path('/etc/systemd/system').glob('zitrostats-*.service')):
            if unit.is_file() and f'{target}/' in unit.read_text(encoding='utf-8', errors='replace'):
                units.append(unit.stem)
    print('Reload PHP (PHP-FPM keeps the old program in its cache)' +
          (f' and restart the services that run code of the website:\n  sudo systemctl restart {" ".join(units)}' if units else '.'))
    print('New tables and rights come with "install.py database --db-setup existing --role web" (INSTALL.md, Upgrade, step 4): '
          'run it as well when you have not yet.')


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
        try:
            if (target / SETTINGS_TEMPLATE).exists():
                shutil.copy2(target / SETTINGS_TEMPLATE, backup / SETTINGS_TEMPLATE)
            shutil.copy2(ROOT / SETTINGS_TEMPLATE, stage / SETTINGS_TEMPLATE)
            os.replace(stage / SETTINGS_TEMPLATE, target / SETTINGS_TEMPLATE)
            template = f'{SETTINGS_TEMPLATE} beside settings.ini explains every setting, the new ones too.'
        except OSError as exc:
            template = (f'{SETTINGS_TEMPLATE} could not be renewed ({exc.strerror or exc}). The game does not need it: '
                        'the extracted release has it.')
    print(f'Program files upgraded. Previous binaries and script: {backup}')
    print(template)
    print('Start Soldat with the existing settings.ini. The native writer updates its game tables on startup. '
          'Check existing players and scores before changing storage engines.')


def unit_path(path):
    """A path as a systemd unit can take it without quoting or escaping."""
    text = path.as_posix()
    if any(c.isspace() or c in '%$\\"\';' or ord(c) < 32 or ord(c) == 127 for c in text):
        raise ValueError('The service needs paths without spaces, quotes, %, $, ; or backslashes.')
    return text


def pack_setup(stage, port, user, target, state):
    """Point the staged .htaccess and unit of the archive server (tools/pack_server.py) at this site."""
    replace_once(stage / '.htaccess', '.htaccess', [('http://127.0.0.1:8093/pack', f'http://127.0.0.1:{port}/pack')])
    name = 'tools/zitrostats-pack.service'
    replace_once(stage / name, name, [
        ('User=www-data', 'User=' + user),
        ('/var/www/zitrostats/tools/pack_server.py --data /var/lib/zitrostats --listen 127.0.0.1:8093',
         f'{unit_path(target)}/tools/pack_server.py --data {unit_path(state)} --listen 127.0.0.1:{port}'),
        ('ReadWritePaths=/var/lib/zitrostats', 'ReadWritePaths=' + unit_path(state))])


def mail_setup(stage, user, target, state, php):
    """Point the staged unit of the mail worker (tools/mail-worker.php) at this site."""
    name = 'tools/zitrostats-mail.service'
    replace_once(stage / name, name, [
        ('User=www-data', 'User=' + user),
        ('/usr/bin/php /var/www/zitrostats/tools/mail-worker.php', f'{unit_path(Path(php))} {unit_path(target)}/tools/mail-worker.php'),
        ('ReadWritePaths=/var/lib/zitrostats', 'ReadWritePaths=' + unit_path(state))])


def website_files(src):
    """The files of the website in a release, below its folder: what a new website gets and an upgrade replaces."""
    files = [src / name for name in ('index.php', '.htaccess', 'robots.txt', 'config.sample.php', 'antifake.sample.php')]
    for pattern in ('lib/*.php', 'pages/*.php', 'tools/*.php', 'assets/*.js', 'assets/*.css'):
        files += sorted(src.glob(pattern))
    files += [src / 'tools' / name for name in ('security.sql', 'player-auth.sql', 'shared-accounts.sql', 'community.sql', 'mail.sql',
              'tele.sql', 'antifake.sql', 'antifake-site.sql', 'pack_server.py', 'zitrostats-pack.service', 'zitrostats-mail.service',
              'zitrostats-antifake.service')]
    files += [src / 'assets' / name for name in ('icon.svg', 'fa-solid-900.woff2', 'fontawesome-LICENSE.txt', 'fflate-LICENSE.txt')]
    # the pictures of the replays, the names of the emoji and the sounds of the notifications, each with its licence
    for folder in ('replay-sprites', 'emoji', 'sounds'):
        files += sorted(path for path in (src / 'assets' / folder).rglob('*') if path.is_file())
    return [path.relative_to(src) for path in files]


def take_panel_settings(source, state):
    """What the panel of another website saved: the files the new private folder does not have yet."""
    taken = 0
    for pattern in PANEL_SETTINGS:
        for path in sorted(source.glob(pattern)):
            to = state / path.relative_to(source)
            if path.is_file() and not to.exists():
                to.parent.mkdir(mode=0o770, exist_ok=True)
                shutil.copyfile(path, to)
                # the password of the mail server may stand in one
                to.chmod(0o660)
                taken += 1
    return taken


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
    # the user of the website's PHP for the services (--pack-user is its older name)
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
    # AntiFake in the panel - the panel's connection file and the worker's settings, outside the site
    af_panel = args.antifake_file.resolve() if args.antifake_file else None
    af_worker = args.antifake_worker_config.resolve() if args.antifake_worker else None
    for path in filter(None, (af_panel, af_worker)):
        if path in (target, state) or target in path.parents or state in path.parents:
            raise ValueError('Keep the AntiFake files outside the website and its private data directory.')
    if af_panel or af_worker:
        validate_af_names(args)
    if af_worker:
        if os.name != 'posix':
            raise ValueError('--antifake-worker writes a systemd service (Linux). ' + AF_WORKER_ON_WINDOWS)
        if not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_.-]{0,31}', args.antifake_user) or args.antifake_user == args.php_user:
            raise ValueError("Give --antifake-user a system user of the AntiFake worker's own, not the website's PHP.")
        php = php or shutil.which(args.php) or ''
        if not php.startswith('/'):
            raise ValueError('--antifake-worker needs PHP by its full path on this machine (--php /usr/bin/php).')
        for path in (target, Path(php), af_worker):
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
    if args.panel_settings and not (args.panel_settings / 'community.json').is_file():
        raise ValueError(f'{args.panel_settings} is no private data folder of a website: it has no community.json.')
    php = php or shutil.which(args.php)
    if not php:
        raise ValueError(f'PHP CLI was not found ({args.php}). Give its full path with --php, for example '
                         r'--php C:\wamp64\bin\php\php8.4.15\php.exe.')
    dbpass = secret('website_database_password', 'Website database password: ')
    admin = answer('panel_admin', lambda: input('Choose the first panel admin name: ')).strip()
    password = secret('panel_password', 'Choose a panel password (10 to 72 UTF-8 bytes): ')
    if not admin or len(admin.encode()) > 64 or any(ord(c)<32 for c in admin):
        raise ValueError('Enter an admin name of 1 to 64 bytes.')
    if not 10 <= len(password.encode('utf-8')) <= 72 or '\0' in password or password != secret('panel_password', 'Confirm panel password: '):
        raise ValueError('Panel passwords must match and contain 10 to 72 UTF-8 bytes.')
    af_passwords = {}
    if af_panel and not af_panel.exists():
        af_passwords['panel'] = secret('antifake_panel_password', f'Password of the AntiFake panel account {args.panel_user}: ')
    if af_worker and not af_worker.exists():
        af_passwords['reader'] = secret('antifake_reader_password', f'Password of the AntiFake reader account {args.reader_user}: ')
        af_passwords['worker'] = secret('antifake_worker_password', f'Password of the AntiFake worker account {args.worker_user}: ')
    conf = {'db': {'host':args.host, 'port':args.port, 'name':args.database, 'user':args.user, 'pass':dbpass},
            'servers':{args.server_id:args.server_name}, 'server_modes':{args.server_id:args.mode},
            'language':args.language, 'timezone':args.timezone, 'data_dir':str(state), 'public_base_url':public_url,
            'asset_dirs':list(map(str,assets)), 'pack_server':pack, 'admins':{}}
    if af_panel:
        conf['antifake_file'] = str(af_panel)
    state.mkdir(mode=0o770,exist_ok=True,parents=True)
    def populate(stage):
        src = ROOT / 'website'
        for name in website_files(src):
            (stage / name).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(src / name, stage / name)
        if pack:
            pack_setup(stage, args.pack_port, args.pack_user, target, state)
        if args.rotation_dir:
            rotation=args.rotation_dir.resolve()
            if rotation==target or target in rotation.parents:
                raise ValueError('The rotation directory must be outside the web root.')
            conf['rotation_dirs']={args.server_id:str(rotation)}
        data = {'config':conf,'admin':admin,'password':password}
        if args.mail_worker:
            mail_setup(stage, args.php_user, target, state, php)
        if af_worker:
            antifake_setup(stage, args.antifake_user, target, php, af_worker)
        if args.db_setup:
            prepare_database(args, 'web', dbpass)
        antifake_files(args, af_panel, af_worker, af_passwords)
        subprocess.run([php,str(stage/'tools/setup.php')],input=json.dumps(data).encode(),check=True)
    install_into(target,populate)
    if args.panel_settings:
        print(f'{take_panel_settings(args.panel_settings, state)} files with the settings of the panel come from {args.panel_settings}.')
    print('Point the vhost at this directory. Give the PHP worker read access to config.php/admins.php and write access to the private data directory.')
    print('Apache closes the other folders only when it reads .htaccess (AllowOverride All): the address /lib/ of the website must answer 403 or 404.')
    print('Sign in at index.php?p=login. Additional servers can be registered in the Servers tab.')
    # the mail worker sends the e-mails of the game ([Mail] Method = website) and of the website
    if args.mail_worker and os.name == 'posix':
        print(f'The mail worker runs as {args.php_user}. Enable it:')
        print(f'  sudo cp {target}/tools/zitrostats-mail.service /etc/systemd/system/')
        print('  sudo systemctl daemon-reload && sudo systemctl enable --now zitrostats-mail')
        print('Then choose the SMTP server in Admin -> Mail (the mail server of this machine: 127.0.0.1, port 25, no encryption; '
              'PHP mail() does not work from this service), set the sender address and send a test e-mail.')
    else:
        print(f'E-mails: run "{php} {target / "tools" / "mail-worker.php"} --once" every minute as the user of the website '
              '(or install.py web --mail-worker on Linux), then set the sender in Admin -> Mail.')
    # AntiFake in the panel and its worker
    if af_panel:
        print(f"The panel reads AntiFake with {af_panel}: give it to the group of the website's PHP (chgrp, mode 0640). "
              'Its database accounts and rights: install.py antifake --db-setup existing (or antifake-grants).')
    if af_worker:
        print(f'The AntiFake worker runs as {args.antifake_user}, a system user of its own in no group of the website: '
              f"it alone reads {af_worker}, never the website's data directory (the panel's switches reach it through "
              'the database). Enable it:')
        antifake_worker_steps(af_worker, args.antifake_user, f'{target}/tools/zitrostats-antifake.service')
    if not pack:
        print('PHP sends the archives of the page Map archive. tools/pack_server.py can send them instead (INSTALL.md).')
    elif os.name == 'posix':
        print(f"The archive server of the page Map archive ({pack}) runs as {args.pack_user}, the user of the website's PHP. Enable it:")
        print(f'  sudo cp {target}/tools/zitrostats-pack.service /etc/systemd/system/')
        print('  sudo systemctl daemon-reload && sudo systemctl enable --now zitrostats-pack')
        print('  sudo a2enmod rewrite headers proxy proxy_http && sudo systemctl restart apache2')
        print(f'  curl -s {pack}/health')
    else:
        print(f'Run "{target / "tools" / "pack_server.py"}" --data "{state}" --listen 127.0.0.1:{args.pack_port} '
              f"with Python 3.9+ as a service of {args.pack_user}, the account of the website's PHP; "
              'Apache needs mod_rewrite, mod_proxy and mod_proxy_http.')


def af_arguments(p):
    """The databases and accounts of the AntiFake branch."""
    p.add_argument('--af-database', default='soldat_antifake', help="AntiFake's shared database (its [MySQL])")
    p.add_argument('--panel-user', default='zs_www_af', help="the panel's account in it")
    p.add_argument('--worker-user', default='zs_af_worker', help="the worker's account that writes the website's tables")
    p.add_argument('--reader-user', default='zs_af_reader', help="the worker's account that only reads the games' tables")


def answers_argument(p):
    p.add_argument('--answers', metavar='FILE', help="for a script: take the passwords and the first panel admin from this JSON "
                   "file ('-': standard input) and ask nothing. INSTALL.md, \"Installing from a script\"")


def main():
    global answers
    cli=argparse.ArgumentParser(description=__doc__)
    sub=cli.add_subparsers(dest='command',required=True)
    upgrade = sub.add_parser('upgrade-game', help='upgrade program files on a stopped, backed-up game server, preserving its settings and data')
    upgrade.add_argument('target', type=Path)
    upgrade = sub.add_parser('upgrade-web', help='upgrade the program of an installed website in its folder, preserving its configuration and data')
    upgrade.add_argument('target', type=Path)
    for name,desc in [('game','install the Script Core 3 game script'),('web','install the PHP website'),
                      ('grants','print the SQL for the website account'),('database','prepare MariaDB without installing files')]:
        p=sub.add_parser(name,help=desc)
        p.add_argument('--database',default='soldat_stats')
        p.add_argument('--user', default=None if name=='database' else ('zitrostats' if name=='game' else 'zitroweb'))
        p.add_argument('--account-host',default='localhost',help='host part of the MariaDB application account')
        if name=='grants':
            p.add_argument('--output', type=Path, help='write the SQL into this file (UTF-8) instead of printing it')
            continue
        p.add_argument('--host',default='127.0.0.1')
        p.add_argument('--port',type=int,default=3306)
        p.add_argument('--db-setup', choices=('create','existing'), required=name=='database',
                       help='provision a new MariaDB database or use an existing database; prompts for administrator credentials')
        p.add_argument('--db-admin', default='root', help='database administrator for optional provisioning')
        transport = p.add_mutually_exclusive_group()
        transport.add_argument('--db-socket', type=Path, help='local MariaDB Unix socket for installer authentication')
        transport.add_argument('--db-ca', type=Path, help='CA bundle for a verified TLS connection')
        answers_argument(p)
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
            p.add_argument('--settings',type=Path,help='start with this settings.ini, whole or some lines of it (of another server, for '
                           'example); what this command names stands above it')
            p.add_argument('--set',action='append',default=[],metavar='SECTION.KEY=VALUE',help='one value for settings.ini; may be repeated')
        else:
            p.add_argument('--server-name',required=True)
            p.add_argument('--data-dir',type=Path,required=True)
            p.add_argument('--panel-settings',type=Path,metavar='FOLDER',help='start with the settings of the panel of another website: '
                           'its private data folder, or a copy of it')
            p.add_argument('--rotation-dir',type=Path,help='private exchange directory for the map rotation worker')
            p.add_argument('--assets',action='append',default=[],type=Path)
            p.add_argument('--php',default='php')
            p.add_argument('--language',choices=('pl','en'),default='en')
            p.add_argument('--timezone',default='UTC')
            p.add_argument('--public-url',default='',help='public HTTPS site URL for Steam sign-in and shared links')
            p.add_argument('--pack-server',action='store_true',
                           help='let tools/pack_server.py send the archives of the page Map archive instead of PHP (Apache mod_proxy_http)')
            p.add_argument('--pack-port',type=int,default=8093,help='its port on 127.0.0.1 (default 8093)')
            p.add_argument('--pack-user',default='www-data',help="the system user of the website's PHP, for its service")
            p.add_argument('--mail-worker',action='store_true',
                           help='fill in tools/zitrostats-mail.service, the service that sends the e-mails (systemd)')
            p.add_argument('--php-user',default=None,help="the system user of the website's PHP for the services (default: --pack-user)")
            # AntiFake in the panel and its worker
            p.add_argument('--antifake-file', type=Path,
                           help="the panel's connection file of AntiFake, outside the site (written when missing, JSON)")
            p.add_argument('--antifake-worker', action='store_true',
                           help="fill in tools/zitrostats-antifake.service and write the worker's settings when missing (systemd)")
            p.add_argument('--antifake-worker-config', type=Path, default=Path('/etc/zitrostats/af-worker.json'),
                           help="the worker's settings, readable by its user alone (default /etc/zitrostats/af-worker.json)")
            p.add_argument('--antifake-user', default='soldataf', help='the system user of the AntiFake worker (default soldataf)')
            af_arguments(p)
    for name, desc in [('antifake-grants', 'print the SQL of the AntiFake accounts: panel, worker and its reader'),
                       ('antifake', "prepare AntiFake's existing database and the accounts of the panel and the worker")]:
        p = sub.add_parser(name, help=desc)
        p.add_argument('--database', default='soldat_stats', help="the website's database")
        p.add_argument('--account-host', default='localhost', help='host part of the MariaDB accounts')
        af_arguments(p)
        if name == 'antifake-grants':
            p.add_argument('--output', type=Path, help='write the SQL into this file (UTF-8) instead of printing it')
        else:
            p.add_argument('--host', default='127.0.0.1')
            p.add_argument('--port', type=int, default=3306)
            p.add_argument('--db-setup', choices=('existing',), required=True,
                           help="AntiFake's database must be there already (a game with [MySQL] Engine = mysql made it)")
            p.add_argument('--db-admin', default='root', help='database administrator for the provisioning')
            transport = p.add_mutually_exclusive_group()
            transport.add_argument('--db-socket', type=Path, help='local MariaDB Unix socket for installer authentication')
            transport.add_argument('--db-ca', type=Path, help='CA bundle for a verified TLS connection')
            answers_argument(p)
            p.add_argument('--antifake-file', type=Path,
                           help="also write the panel's connection file, when missing: outside the website, e.g. /etc/zitrostats/antifake.json")
            p.add_argument('--antifake-worker-config', type=Path,
                           help="also write the worker's settings, when missing: outside the website, e.g. /etc/zitrostats/af-worker.json")
    args=cli.parse_args()
    if args.command=='database' and args.user is None:
        args.user = 'zitrostats' if args.role=='game' else 'zitroweb'
    if not (1<=getattr(args,'server_id',1)<=65535 and 1<=getattr(args,'port',3306)<=65535):
        cli.error('Server ID and database port must be between 1 and 65535.')
    answers = read_answers(args.answers) if getattr(args, 'answers', None) else None
    {'game':game,'web':website,'grants':grants,'database':database,'upgrade-game':upgrade_game,'upgrade-web':upgrade_web,
     'antifake-grants':print_antifake_grants,'antifake':antifake}[args.command](args)


if __name__ == '__main__':
    try:
        main()
    except (ValueError,OSError,subprocess.CalledProcessError) as exc:
        sys.exit(str(exc))
