#!/usr/bin/env python3
"""Install a fresh ZitroStats game script or website from the public release."""
import argparse
import getpass
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parent
MODES = ('climb', 'ctf', 'rscs', 'mixed')
PUBLIC_TABLES = ('zs_players zs_maps zs_server zs_server_live zs_player_map_stats '
                 'zs_climb_maps zs_climb_times zs_climb_runs zs_climb_run_members '
                 'zs_climb_replays zs_climb_mapgeo zs_climb_demos zs_climb_decisions').split()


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
    climb = args.mode == 'climb'
    engine = 'mysql-primary' if args.mysql_primary else ('mirror' if args.mirror else 'local')
    sql = engine != 'local'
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
    if climb:
        settings.extend(['BoostGrenadeKits = 1', '', '[HUD]', 'DefaultOn = 1'])
    if args.live and not (climb and sql):
        raise ValueError('--live requires --mode climb and either --mysql-primary or --mirror.')
    def populate(stage):
        for name in ('config.ini', 'main.pas', 'zitrostats_dll.dll', 'zitrostats_dll.so'):
            shutil.copyfile(ROOT / name, stage / name)
        write_private(stage / 'settings.ini', '\n'.join(settings) + '\n')
    install_into(root / 'scripts' / 'ZitroStats-Core', populate)
    print('Enable [NETWORK] Scripting=1 and [ScriptCore3] AllowDlls=1 in server.ini. Restart Soldat.')


def grants(args):
    for value in (args.database, args.user):
        if not re.fullmatch(r'[A-Za-z0-9_]+', value):
            raise ValueError('For generated grants use a database and user containing letters, digits or underscores.')
    if not re.fullmatch(r'[A-Za-z0-9_.:%-]+', args.account_host):
        raise ValueError('Invalid SQL account host.')
    print(f'USE \x60{args.database}\x60;')
    print((ROOT / 'website/tools/security.sql').read_text(encoding='utf-8'))
    print((ROOT / 'website/tools/player-auth.sql').read_text(encoding='utf-8'))
    print((ROOT / 'website/tools/shared-accounts.sql').read_text(encoding='utf-8'))
    user = f"'{args.user}'@'{args.account_host}'"
    print(f'GRANT SELECT ON `{args.database}`.zs_web_login_directory TO {user};')
    print(f'GRANT SELECT (server_id,profile_id,account_stamp,salt,iterations,codepage) ON `{args.database}`.zs_player_credentials TO {user};')
    print(f'GRANT EXECUTE ON PROCEDURE `{args.database}`.zs_web_check_player TO {user};')
    for table in PUBLIC_TABLES:
        rights = 'SELECT,INSERT' if table == 'zs_climb_decisions' else 'SELECT'
        grant = f'GRANT {rights} ON \x60{args.database}\x60.{table} TO {user}'.replace("'", "''")
        print(f"SET @zgrant=IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() "
              f"AND table_name='{table}'),'{grant}','DO 0');")
        print('PREPARE zstmt FROM @zgrant; EXECUTE zstmt; DEALLOCATE PREPARE zstmt;')
    for table, rights in [('zs_web_login_limits','SELECT,INSERT,UPDATE,DELETE'), ('zs_web_login_events','SELECT,INSERT,DELETE'),
                          ('zs_web_ratings','SELECT,INSERT,UPDATE,DELETE'), ('zs_web_run_plays','SELECT,INSERT,UPDATE,DELETE'),
                          ('zs_web_run_totals','SELECT,INSERT,UPDATE'),
                          ('zs_web_report_senders','SELECT,INSERT,UPDATE'), ('zs_web_run_reports','SELECT,INSERT,UPDATE')]:
        print(f'GRANT {rights} ON \x60{args.database}\x60.{table} TO {user};')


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
            'asset_dirs':list(map(str,assets)), 'admins':{}}
    state.mkdir(mode=0o770,exist_ok=True,parents=True)
    def populate(stage):
        src = ROOT / 'website'
        for path in [src / n for n in ('index.php','.htaccess','config.sample.php')]+sorted(src.glob('lib/*.php'))+sorted(src.glob('pages/*.php'))+sorted(src.glob('tools/*.php'))+[src/'tools/security.sql', src/'tools/player-auth.sql', src/'tools/shared-accounts.sql']+sorted(src.glob('assets/*.js'))+sorted(src.glob('assets/*.css'))+[src/'assets'/n for n in ('fa-solid-900.woff2','fontawesome-LICENSE.txt','fflate-LICENSE.txt')]:
            dest = stage / path.relative_to(src)
            dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(path,dest)
        if args.rotation_dir:
            rotation=args.rotation_dir.resolve()
            if rotation==target or target in rotation.parents:
                raise ValueError('The rotation directory must be outside the web root.')
            conf['rotation_dirs']={args.server_id:str(rotation)}
        data = {'config':conf,'admin':admin,'password':password}
        sprites=src/'assets'/'replay-sprites'
        if sprites.is_dir():
            shutil.copytree(sprites,stage/'assets'/'replay-sprites')
        subprocess.run([args.php,str(stage/'tools/setup.php')],input=json.dumps(data).encode(),check=True)
    install_into(target,populate)
    print('Point the vhost at this directory. Give the PHP worker read access to config.php/admins.php and write access to the private data directory.')
    print('Sign in at index.php?p=login. Additional servers can be registered in the Servers tab.')


def main():
    cli=argparse.ArgumentParser(description=__doc__)
    sub=cli.add_subparsers(dest='command',required=True)
    for name,desc in [('game','install the Script Core 3 game script'),('web','install the PHP website'),('grants','print the SQL for the website account')]:
        p=sub.add_parser(name,help=desc)
        p.add_argument('--database',default='soldat_stats')
        p.add_argument('--user',default='zitrostats' if name=='game' else 'zitroweb')
        if name=='grants':
            p.add_argument('--account-host',default='localhost')
            continue
        p.add_argument('target',type=Path)
        p.add_argument('--mode',choices=MODES,required=True)
        p.add_argument('--server-id',type=int,required=True)
        p.add_argument('--host',default='127.0.0.1')
        p.add_argument('--port',type=int,default=3306)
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
    args=cli.parse_args()
    if args.command!='grants' and not (1<=args.server_id<=65535 and 1<=args.port<=65535):
        cli.error('Server ID and database port must be between 1 and 65535.')
    {'game':game,'web':website,'grants':grants}[args.command](args)


if __name__ == '__main__':
    try:
        main()
    except (ValueError,OSError,subprocess.CalledProcessError) as exc:
        sys.exit(str(exc))
