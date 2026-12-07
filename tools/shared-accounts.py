#!/usr/bin/env python3
"""Network-owner administration using the local MariaDB client and its OS credentials."""
import argparse
import getpass
import hashlib
import re
import secrets
import subprocess
import sys


def sql(database, statement):
    result = subprocess.run(['mariadb', '--protocol=socket', '--batch', '--skip-column-names',
                             '--database=' + database], input=statement, capture_output=True, text=True)
    if result.returncode:
        sys.exit('MariaDB refused the operation. Check the selected database and owner privileges.')
    return result.stdout.strip()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--database', default='soldat_stats')
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('policy').add_argument('mode', nargs='?', choices=['server', 'network'])
    for name in ('set-password', 'unregister'):
        sub = commands.add_parser(name)
        sub.add_argument('server_id', type=int)
        sub.add_argument('profile_id', type=int)
    args = parser.parse_args()
    if not re.fullmatch('[a-zA-Z0-9_]+', args.database):
        parser.error('Invalid database name')
    if args.command == 'policy':
        if args.mode:
            sql(args.database, 'UPDATE zs_account_policy SET server_admin_reset='
                + ('1' if args.mode == 'server' else '0') + ' WHERE id=1;')
        value = sql(args.database, 'SELECT server_admin_reset FROM zs_account_policy WHERE id=1;')
        if value not in ('0', '1'):
            sys.exit('Policy row missing')
        print('server' if value == '1' else 'network')
        return
    if min(args.server_id, args.profile_id) < 1:
        parser.error('Server and profile IDs must be positive')
    match = sql(args.database, f'SELECT DISTINCT a.id,a.revision,a.codepage,a.iterations FROM zs_accounts a '
                f'JOIN zs_account_members m ON m.account_id=a.id WHERE m.server_id={args.server_id} AND m.profile_id={args.profile_id};')
    if not re.fullmatch(r'\d+\t\d+\t\d+\t\d+', match):
        sys.exit('Profile is missing or ambiguous. No changes made.')
    account, revision, cp, iterations = map(int, match.split())
    if args.command == 'unregister':
        if input(f'Remove password and recovery email of shared account {account}? Type {account}: ') != str(account):
            sys.exit('Cancelled')
        changes = "hash_value='',salt='',iterations=0,email=''"
    else:
        secret = getpass.getpass('New password: ')
        if len(secret) < 10 or secret != getpass.getpass('Repeat: '):
            sys.exit('Enter a matching password with at least ten characters.')
        try:
            secret = secret.encode({65001:'utf-8',1250:'cp1250',1252:'cp1252',0:'latin-1'}[cp])
        except (UnicodeError, KeyError):
            sys.exit('Password encoding is incompatible with this game profile.')
        if len(secret)>20 or any(c<33 or c>126 for c in secret):
            sys.exit('The game accepts up to 20 printable ASCII characters without spaces.')
        salt = secrets.token_bytes(16)
        iterations = max(100000,min(iterations,2000000))
        proof = hashlib.pbkdf2_hmac('sha256', secret, salt, iterations).hex()
        changes = f"salt='{salt.hex()}',hash_value='{proof}',iterations={iterations}"
    changed = sql(args.database, f'UPDATE zs_accounts SET {changes},revision=revision+1 '
                  f'WHERE id={account} AND revision={revision}; SELECT ROW_COUNT();')
    if changed != '1':
        sys.exit('Account was changed concurrently. Retry with the current account.')
    print(f'Updated shared account {account}.')


if __name__ == '__main__':
    main()
