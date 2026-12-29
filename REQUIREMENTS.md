# Requirements

What each part of ZitroStats needs to run. Only the game server part is required; the database, the website, the e-mails and the tools are optional, and each section says what turns it on. The commands under [Checking a machine](#checking-a-machine) show what a machine already has.

## Contents

1. [Game server (required)](#game-server-required)
2. [Database (optional)](#database-optional)
3. [Website (optional)](#website-optional)
4. [E-mail (optional)](#e-mail-optional)
5. [AntiFake (optional)](#antifake-optional)
6. [Tools (optional)](#tools-optional)
7. [Building from source (optional)](#building-from-source-optional)
8. [Tests (developers)](#tests-developers)
9. [Checking a machine](#checking-a-machine)

## Game server (required)

| Need | Version | Notes |
| --- | --- | --- |
| Soldat Dedicated Server | 2.8.2 (Soldat 1.7.1) | ScriptCore 3 on: `[NETWORK] Scripting=1` and `[ScriptCore3] AllowDlls=1` in `server.ini`. |
| Windows | x86 or x64 Windows that runs the 32-bit server | `zitrostats_dll.dll` (32-bit) comes with the release and needs no runtime. |
| Linux | i386 support with 32-bit glibc 2.34 or newer | `zitrostats_dll.so` (i386) comes with the release. Debian/Ubuntu: `dpkg --add-architecture i386 && apt-get update && apt-get install libc6:i386`. An older glibc needs a build from source against it. |
| Disk | a few hundred MB per server | The data folder (statistics, journal, daily backups for `[Database] BackupDays` days) and the demos of Climb runs. |

Nothing else is needed for statistics kept in files (`[MySQL] Engine = local`, the default).

## Database (optional)

Needed for the website and for statistics in SQL (`[MySQL] Engine = mirror`, `mysql` or `mysql-primary`).

| Need | Version | Notes |
| --- | --- | --- |
| MariaDB | 10.6 or newer (tested with 11.4 and the MariaDB of Debian 13) | `utf8mb4`, InnoDB, JSON and window functions. |
| or MySQL | 8.0.21 or newer (tested with 8.4) | |

- The game speaks the MySQL protocol itself: no `libmysql.dll` or `libmysqlclient.so`. Login methods: `caching_sha2_password`, `mysql_native_password`, `sha256_password`. MariaDB's `ed25519`, PAM and LDAP are not supported.
- The game connects without TLS: keep the database on the same machine, or reach it through a LAN, a VPN or an SSH tunnel. A user with `REQUIRE SSL` or a server with `require_secure_transport = ON` refuses the game's login.
- One database for the game servers and the website, with an account for the game (all rights on its database) and one for the website (`install.py grants` prints its rights).

## Website (optional)

| Need | Version | Notes |
| --- | --- | --- |
| PHP | 8.1 or newer (tested with 8.4 and 8.5) | PHP-FPM or mod_php. |
| PHP extensions | `pdo_mysql`, `mbstring`, `iconv`, `zlib`, `openssl`, `ctype`, `json`, `session` | Required. |
| | `zip` (ZipArchive) | The download of one map, the pictures of a map package that waits and its first check. The archives of many maps need no extension. |
| | `gd` (with PNG; WebP when available) | Map thumbnails and previews. |
| | `apcu` | Recommended: the limits per network, the slowing of accounts with many wrong passwords and several caches. Without it those limits are off. |
| | `opcache` | Recommended for speed. |
| | `posix` | Optional (Linux): the command-line tools refuse to run as root with it. |
| Web server | Apache 2.4 (`mod_rewrite`, `mod_headers`; `mod_proxy` + `mod_proxy_http` for the archive server) or nginx with the same rules | The site's `.htaccess` holds the Apache rules. |
| HTTPS | a certificate (for example Let's Encrypt) | Needed for Steam sign-in, the players' passwords and public reports. |
| PHP settings | `allow_url_fopen = On` with the `https` wrapper | Steam sign-in checks its answer over HTTPS. |
| | `upload_max_filesize` / `post_max_size` | At least the sizes the panel allows for uploads of maps, music and sounds. |

The database above is required for the website. The game servers must write the website's tables: `[MySQL] Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`, the default.

## E-mail (optional)

With `[Mail]` on, a game password without a confirmed address goes after 30 days (`[Accounts] PasswordWithoutEmailDays`): turn it on once a test e-mail arrives.

E-mails carry the codes of `/setemail` and `/forgotpass`, the security notices of game accounts (a password changed, reset or removed, a recovery address changed), and the notifications members choose in Player account → Notifications and e-mail.

**Through the website (`[Mail] Method = website`, the default since 7.7.0).** The game puts each e-mail into the website's outbox (the table `zs_web_mail`) and the website's mail worker sends it in the member's or the site's language (HTML and plain text). Needed:

- the database and the website above, with `tools/mail.sql` applied (`install.py web` does it) and the game on `Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`;
- the mail worker: `php tools/mail-worker.php --loop` as a service of the website's user (`tools/zitrostats-mail.service`, systemd), or `php tools/mail-worker.php --once` every minute from a scheduled task (Windows, shared hosting);
- a way out for the e-mails, chosen in Admin → Mail:
  - an SMTP server: the mail server of the same machine (Postfix, Exim) at `127.0.0.1`, port 25, without encryption, or another one with STARTTLS (587) or TLS (465), `AUTH PLAIN` or `LOGIN`; its password goes into `config.php` only (`'mail' => ['smtp_pass' => '...']`). A login without TLS is refused except to the same machine;
  - or PHP's `mail()`: a mail server on the machine with a `sendmail` program. Only with `--once` from cron: the service has too few rights for it;
- a sender address of your own domain with SPF, DKIM (for example OpenDKIM) and DMARC, or the e-mails end in spam;
- optional, for the button of the `/setemail` e-mail that confirms the address on the website (without it the player types the code in the game): the website's address in Admin → Mail, the map rotation exchange of the server (`rotation_dirs` and `tools/map_rotation.py`), which takes the code to the game, and the library of 7.8.0 or newer.

**Straight from the game (`Method = curl`, `sendmail` or `command`).** No website needed:

- `curl`: the `curl` program (7.68 or newer) and an SMTP server with its login in `[Mail]`;
- `sendmail`: a local mail server with a `sendmail` program (Postfix, Exim);
- `command`: any program that reads the message on its standard input.

## AntiFake (optional)

For the group **AntiFake** of the admin panel ([INSTALL.md](INSTALL.md#antifake-in-the-admin-panel)). Needs the database and the website above.

| Need | Version | Notes |
| --- | --- | --- |
| AntiFake Extended | 2.1.1 or newer with `[MySQL] Engine = mysql` | The game servers share one database of AntiFake; the panel reads it. 2.2.0 or newer also marks the server of each visit and is needed for the settings and the decisions of the panel (7.11.0), with `[Website] WebSettings = 1` and `WebVerdicts = 1` in `settings.ini`. |
| MariaDB | as above, the same server as the website | The collation `utf8mb4_nopad_bin` (MariaDB 10.6 or newer; MySQL lacks it). |
| PHP | 64-bit | The decoder reads 64-bit numbers of AntiFake's records. It has its own code pages and does not use `iconv`. `apcu` is recommended (the counter of the menu, the public list). |
| Background worker | PHP CLI; systemd, or a scheduled task on Windows | `tools/antifake-worker.php` as a system user of its own; its unit starts after the clock is synchronised (`time-sync.target`). |
| Time | the same time zone for the database and the game servers | The archive counts the days of the games by the database's clock. |
| AntiFake settings | `VisitCooldownMinutes` from 1 to 60 | Above 60 the days of activity are distorted. 0 is one visit a day for an address since AntiFake 2.4.0; before it no time limit, which distorts them too. |

## Tools (optional)

| Tool | Needs |
| --- | --- |
| `install.py` (installer) | Python 3.9 or newer, standard library; `install.py web` also the PHP command line (`--php` with its full path where `php` is not in `PATH`, as usual on Windows). |
| `install.py --db-setup` / `install.py database` | PyMySQL (`python3-pymysql`, or `py -3 -m pip install PyMySQL`) and an administrator login of MariaDB. |
| Map rotation worker (`tools/map_rotation.py`, `map_assets.py`, `map_share.py`) | Python 3.9 or newer with Pillow (`python3-pil`, or `py -3 -m pip install Pillow`). |
| Archive server (`website/tools/pack_server.py`) | Python 3.9 or newer, standard library; Apache `mod_rewrite` and `mod_proxy_http`, or nginx. |
| Climb record webhook (`tools/climb_wr_webhook.py`), server monitor (`tools/server_monitor.py`) | Python 3.9 or newer, standard library. |
| Services | systemd on Linux (example units in `tools/` and `website/tools/`); Task Scheduler on Windows. |

## Building from source (optional)

| Need | Notes |
| --- | --- |
| Free Pascal 3.2.2 for i386 | Windows: the i386-win32 compiler (`source_dll/build.bat`). Linux: the official `fpc-3.2.2.i386-linux.tar` with every package the library uses (the i386 packages of Debian and Ubuntu lack some), `binutils` and `libc6-dev-i386` (`source_dll/build.sh`). |

## Tests (developers)

`python tests/run_all.py` without a group runs them all, `sql` only with `--mariadb`; its head says more.

| Tests | Run | Need |
| --- | --- | --- |
| Library (`source_dll/tests`) | `python tests/run_all.py pascal`; on Windows also `source_dll\run_tests.bat` after `build.bat` | Free Pascal 3.2.2 i386. `test_demo` and `test_demo_run` also need a demo recorded by the server: by hand, their heads say how. |
| Library with a database (`test_mysql`, `test_sqldb`, `test_climb_mysql`, `test_climb_shared`, `test_maplists_mysql`, `test_webops_mysql`, `test_fightlog_mysql`, `test_account_directory`, `test_mail_outbox`, a part of `test_inbox` and `test_identity`, `tests/primary_store.py` with `test_primary` and `test_primary_import`) and the database cases of `tests/installer_database.py` | `python tests/run_all.py sql --mariadb FOLDER` | The same, and the programs of a MariaDB in FOLDER: the runner starts a database of its own with them and removes it at the end. PHP for a part of the installer's cases; run by hand, `test_mysql` takes a PHP executable as its last argument. |
| Website (`tests/website/*.php`) | `python tests/run_all.py php` | PHP CLI with the extensions above (SQLite PDO for a few tests). |
| Replay viewer and page scripts (`tests/website/*.cjs`) | `python tests/run_all.py node` | Node.js 18 or newer. |
| Installer, tools and workers (`tests/*.py`, a part of `tests/website/*.py`) | `python tests/run_all.py python` | Python 3.9 or newer with Pillow. |
| Browser tests (the other `tests/website/*.py`) | by hand, the head of each says how | Python with Playwright and a running copy of the site. |

## Checking a machine

Linux:

```sh
# the game: 32-bit glibc (2.34 or newer)
/lib/i386-linux-gnu/libc.so.6 | head -n 1
# the database
mariadb --version
# the website: PHP and its extensions
php -v | head -n 1
php -m | grep -Ei '^(pdo_mysql|mbstring|iconv|zlib|openssl|ctype|json|session|zip|gd|apcu|zend opcache|posix)$'
# AntiFake in the panel: 64-bit PHP and the collation of MariaDB
php -r 'echo PHP_INT_SIZE * 8, " bit\n";'
mariadb -N -e "SHOW COLLATION LIKE 'utf8mb4_nopad_bin'"
# e-mail: a local mail server for mail() or Method = sendmail
command -v sendmail && postconf -h myhostname
# the tools
python3 --version
python3 -c "import pymysql; print('PyMySQL', pymysql.__version__)"
python3 -c "import PIL; print('Pillow', PIL.__version__)"
```

Windows (PowerShell):

```powershell
php -v
php -m
py -3 --version
py -3 -c "import pymysql, PIL; print('PyMySQL and Pillow present')"
```
