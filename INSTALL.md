# ZitroStats 7.32.2 installation and upgrade guide

[Polska instrukcja](INSTALL-PL.md)

The release ZIP holds the script, the library for Windows and Linux, the website, the tools and the installer (`install.py`). Extract it into a folder of its own, outside the folder of the game server and outside the folder of the website.

What changed in each version is on the [releases page](https://github.com/TryHackX/ZitroStats-Core/releases) of GitHub. This guide says how to install and how to upgrade:

- [What you need](#what-you-need)
- [Where the statistics are kept](#where-the-statistics-are-kept)
- [First installation](#first-installation): [the game server](#the-game-server), [the website](#the-website), [first settings in the panel](#first-settings-in-the-panel), [SQL by hand](#prepare-sql-manually)
- [Map rotation and map packages](#map-rotation-and-map-packages)
- [Services beside the website](#services-beside-the-website)
- [Upgrade from any version](#upgrade-from-any-version), [only the website](#updating-just-the-website), [going back, moving and removing](#going-back-moving-and-removing)
- [AntiFake in the admin panel](#antifake-in-the-admin-panel)
- [Checks](#checks)

## What you need

- **The game:** a Soldat 2.8.2 server with Script Core 3 that may load 32-bit libraries. On Linux a 32-bit glibc 2.34 or newer (Debian 12, Ubuntu 22.04). On an older system build the library yourself: `sh build.sh` in `source_dll/`.
- **The installer:** Python 3.9 or newer. The commands below are for Linux. On Windows write `py -3` in place of `python3`, and Windows paths.
- **The database** (only for a website or for several servers with common statistics): MariaDB or MySQL. When the installer is to prepare it, also PyMySQL (`python3-pymysql` on Debian, `py -3 -m pip install PyMySQL` on Windows).
- **The website** (optional): PHP 8.1 or newer with PDO MySQL, mbstring, iconv, zlib, ZIP and GD (Debian: `php-mysql php-mbstring php-zip php-gd`; Windows: `extension=zip` and the others in `php.ini`), Apache or nginx, HTTPS. Sign-in with Steam needs OpenSSL, `allow_url_fopen` and the certificates of the system. APCu (`php-apcu`) is recommended: without it the limits per network and the slowing of accounts with many wrong passwords are off.

[REQUIREMENTS.md](REQUIREMENTS.md) lists everything, with commands that check a machine.

## Where the statistics are kept

Choose before the first start. `[MySQL] Engine` in `settings.ini` holds the choice.

| What you want | `Engine` | Option of `install.py game` |
| --- | --- | --- |
| One server without a website | `local`: files beside the game, no database | none |
| One server with a website, or several servers, each with its own rankings; one password of a player works on all of them | `mysql-primary`: the database holds the statistics; changes wait on the disk while it is away | `--mysql-primary` |
| A website, but the statistics stay in the files of the game | `mirror`: the files count, the database gets a copy | `--mirror` |
| Several servers with the same points and accounts everywhere | `mysql` | `--mysql-primary`, and before the first start change `Engine` to `mysql` in `settings.ini` |

Not sure? With a website take `mysql-primary`, without one `local`. [MySQL / MariaDB](README.md#mysql--mariadb) in the README describes all four.

Every server of one database has a number of its own, the `ServerID`. Two running servers never share one.

## First installation

### The game server

1. Stop the server. If it is in use already, copy its folder first.
2. Run the installer with the folder that holds `server.ini`. It makes `scripts/ZitroStats-Core` there.

   Without a database:

   ~~~sh
   python3 install.py game /srv/soldat/ctf --mode ctf --server-id 1
   ~~~

   With a database that the installer prepares (MariaDB on this machine). It asks for the password of the administrator of the database and for a new password of the game's account:

   ~~~sh
   python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live --db-setup create --database soldat_stats --user zitrostats
   ~~~

   A second server on the same database takes `--db-setup existing` and another number:

   ~~~sh
   python3 install.py game /srv/soldat/ctf --mode ctf --server-id 2 --mysql-primary --db-setup existing --database soldat_stats --user zitrostats
   ~~~

   With MySQL, or when somebody else looks after the database, do [Prepare SQL manually](#prepare-sql-manually) first and leave `--db-setup` out.
3. In `server.ini` set `Scripting=1` in `[NETWORK]` and `AllowDlls=1` in `[ScriptCore3]`.
4. In `scripts/ZitroStats-Core/settings.ini` add:

   ~~~ini
   [Admin]
   ConfirmPassword = CHANGE_ME

   [Messages]
   WebsiteUrl = https://stats.example.org
   ~~~

   Resets, restores and merges ask for `ConfirmPassword` and are refused without it. `WebsiteUrl` (only with a website) is the address players read in the game. The installer writes only what differs from the defaults: `settings.example.ini` in the same folder explains every setting, and `Example-configs/` of the release shows what typical servers change.
5. Start the server and look at its console. It shows `[ZitroStats] <version> started`. It must not show `WARNING: the library` (the script and the library come from different releases) or `NOT saved` (people can play, but nothing is kept; the line says why).

**What the options mean**

- `--mode` is what the server plays: `climb`; `mixed` (Climb, with kills, deaths and weapons counted too); or `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`, `tw`, `ttw`, `rscs`. The map list, `GameStyle` and the other rules of the game stay yours.
- `--live` lets the website show the players of a Climb server on the map while they run.
- `--host`, `--port`, `--database` and `--user` name the database when it is not the usual one. `--db-setup` also keeps the number for this server: a second installation with the same `ServerID` is refused.
- On Debian the administrator of MariaDB signs in through the socket: run the installer as root with `--db-admin root --db-socket /run/mysqld/mysqld.sock`. For a database on another machine the installer wants TLS (`--db-ca` for a certificate authority of your own). The game itself connects without TLS: use a private network or a tunnel.
- When an account of the database exists already, give its password. An account with more rights than its role needs is refused: take one of its own for the game and one for the website.

**Whose files they are.** `scripts/ZitroStats-Core` and its files belong to the account the game runs under: it reads `settings.ini`, and writes it when a setting is changed on the website. As root the installer gives them to the owner of the server's folder and says so.

**Several servers with `mysql-primary`.** Points, rankings and history belong to each server. The password of `/register` and the confirmed e-mail address count on all of them, so an admin of any server can change a player's password for all (`/zs_setpass`, `/zs_unregister`). The owner of the database can keep that for himself (Linux, as root; `--database` before the command for another name):

~~~sh
sudo python3 tools/shared-accounts.py policy
sudo python3 tools/shared-accounts.py policy network
sudo python3 tools/shared-accounts.py set-password 1 42
sudo python3 tools/shared-accounts.py policy server
~~~

The first line shows the rule, `network` leaves such resets to the owner, `set-password 1 42` asks for a new password of profile 42 on server 1, and `server` gives the right back to the admins. Players change their own password either way.

### Ports, and maps for new players

A player who does not have the map gets it from the game server itself: with `Allow_Download=1` in the `[NETWORK]` section of `soldat.ini`, over TCP, on the port of the game + 10. A server on UDP 23073 sends its maps on TCP 23083. Open both in the firewall of the machine and at the hosting company; with only the UDP port open the server is listed and answers, but whoever lacks a map cannot join. Check it from another network: `nc -vz <address> 23083` has to connect. Every map of the rotation needs its textures and scenery on the server, or the file a player gets is not complete; the map rotation worker checks that for the maps it adds.

### The website

Start the game server once before this, so that it makes its tables.

1. Install the website into a new folder. Its private data go into a second folder, outside the website:

   ~~~sh
   python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --db-setup existing --database soldat_stats --user zitroweb
   ~~~

   It asks for the password of the administrator of the database, for a new password of the website's account, and for the name and password of the first admin of the panel. After [Prepare SQL manually](#prepare-sql-manually) leave `--db-setup existing` out.

   | Option | What it is |
   | --- | --- |
   | `--assets` | a folder with the files of the game (`maps`, `textures`, `scenery-gfx`, also `anims`, `objects`, `gostek-gfx`); may be given more than once, for example the folder of the server and the one of a client |
   | `--public-url` | the address of the website, with HTTPS; sign-in with Steam and the links in e-mails need it |
   | `--language pl`, `--timezone Europe/Warsaw` | the language of the e-mails (visitors read the website in the language of their browser) and the time zone |
   | `--rotation-dir /var/lib/soldat-rotations/1` | the exchange folder of the [map rotation](#map-rotation-and-map-packages) |
   | `--pack-server`, `--mail-worker`, `--antifake-worker` | fill in the units of the [services](#services-beside-the-website) |
   | `--php C:\wamp64\bin\php\php8.4.15\php.exe` | PHP with its full path when `php` alone is not found, as usual on Windows |

2. Point a virtual host with HTTPS at the folder. Only `index.php` and `assets/` are for browsers: the `.htaccess` that comes with the website closes the rest, when Apache reads it. That takes `sudo a2enmod rewrite headers` and in the virtual host:

   ~~~apache
   <Directory /var/www/soldatstats>
       AllowOverride All
       Options FollowSymLinks
       Require all granted
   </Directory>
   ~~~

   Try it: the address of the website with `/lib/` behind it must answer 403 or 404. The rules for nginx are in [website/README.md](website/README.md#setting-it-up). Never publish the folder of the game or an exchange folder.
3. Give PHP its rights. On Linux: `config.php` and `admins.php` belong to the group of PHP with mode 640, the private folder to the same group with mode 2770. On Windows give the account of the web server the same rights.
4. Set `session.gc_maxlifetime = 86400` in `php.ini`. A player stays signed in for a day, but Debian empties PHP's default folder of sessions by the value in `php.ini`. A `session.save_path` of its own for the website does the same.
5. Sign in at `index.php?p=login` and go through the [first settings](#first-settings-in-the-panel). Register the other servers in **Admin → Servers**, with the `ServerID` of their `settings.ini`. A server with other versions of its maps needs `server_asset_dirs` in `config.php`.

**The private data folder** holds what the panel saves: the switches, the look (accent colour, icons), the limits of sign-in, uploads, and `rating-key.php`, without which the votes of the players cannot be told apart. Copy it together with the database.

**Protection of the sign-in.** **Admin → Login security** sets how many wrong passwords in which time lead to a pause, keeps a list of failed sign-ins, and bans or frees an address. The address is the one PHP sees (`REMOTE_ADDR`). Behind a reverse proxy let the web server put the real address back, and only from a proxy you trust; pass on in the same way that the connection was HTTPS.

### First settings in the panel

- **Address for the players** (**Admin → Servers**, `host:port`, for example `203.0.113.5:23073`). The website shows it with a button that copies it: on the start page, the page of the server and the pages of maps and runs. Leave it empty for a server with a password.
- **Start here.** The page `index.php?p=start` tells somebody who is new to Climb where to get the game, how to join and how to reach the flag. Under that it shows the first twelve maps of a public list. Make the list as a member (**Maps → Lists of maps**), then choose it in **Admin → Community → Lists of maps**. That list then counts as one of the server's: it bears the server's name, and every admin can change it. Without a list only the text shows.
- **Language.** The website opens in the language of the browser, Polish or English. `language` in `config.php` counts for visitors whose browser names none and for the e-mails; **Admin → Mail** can set another language for the e-mails of the game.
- **E-mails.** Set the sender in **Admin → Mail** and send a test. [E-mails](website/README.md#e-mails) says what your domain needs, so that they do not end in spam.
- **Menu.** The menu of the website is short. **Admin → Site features → Menu of the website** brings the full one back.
- **Robots.** `robots.txt` counts only in the root folder of a domain. For a website in a subfolder copy it there and put the subfolder in front of its paths.

### Installing from a script

A script of your own can run the installers without a question. It sets up a server the way you choose, or like another server you have.

1. **The passwords** come from a JSON file, one for all the commands: `--answers /root/zitrostats.json`. On Linux only the user who runs the installer may read it (`chmod 600`). `--answers -` takes the same text from standard input.

   ~~~json
   {
     "game_database_password": "CHANGE_ME",
     "website_database_password": "CHANGE_ME",
     "panel_admin": "Admin",
     "panel_password": "CHANGE_ME"
   }
   ~~~

   Add `database_admin_password` when the administrator of the database signs in with a password, and `antifake_panel_password`, `antifake_worker_password` and `antifake_reader_password` for [AntiFake in the panel](#antifake-in-the-admin-panel). When an answer is missing, the command stops and names it.
2. **The settings of the game:** `install.py game --settings <file>` starts with a `settings.ini` of yours, the whole file of another server or a few lines of one. `--set <Section.Key>=<value>` gives one value and can be repeated; keep passwords out of it, because the list of processes shows them. The number of the server, its mode and the database always come from the options of the command. The `install.py` of AntiFake Extended knows `--settings` and `--set` from version 2.8.0 on.
3. **The settings of the panel:** `install.py web --panel-settings <folder>` takes over what the panel of another website saved: the look, the switches, the rights of moderators and admins, the mail server, the music and the sounds. Give it the private data folder of that website, or a copy of it.

An example for Debian, as root, with MariaDB on the same machine. The releases are extracted in `/root/zitrostats` and `/root/antifake`, the files of the old server stand in `/root/old`. The website needs the tables the game makes at its first start, so the script tries it again for two minutes:

~~~sh
#!/bin/sh
set -e
server=/srv/soldat/climb
base="--database soldat_stats --db-socket /run/mysqld/mysqld.sock --answers /root/zitrostats.json"

python3 /root/antifake/install.py $server --settings /root/old/antifake.ini
python3 /root/zitrostats/install.py game $server --mode climb --server-id 1 --mysql-primary --live \
    --db-setup create --settings /root/old/zitrostats.ini --set Messages.WebsiteUrl=https://stats.example.org $base
sed -i 's/^Scripting=.*/Scripting=1/; s/^AllowDlls=.*/AllowDlls=1/' $server/server.ini
systemctl start soldat-climb

tries=0
until python3 /root/zitrostats/install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb \
    --data-dir /var/lib/zitrostats/web --assets $server --public-url https://stats.example.org \
    --panel-settings /root/old/panel --db-setup existing $base
do
    tries=$((tries + 1)); [ $tries -lt 12 ] || exit 1
    sleep 10
done
chgrp -R www-data /var/lib/zitrostats/web /var/www/soldatstats/config.php /var/www/soldatstats/admins.php
chmod 2770 /var/lib/zitrostats/web
~~~

A command ends with 0 only when its work is done. What stays for your script: the service of the game, the virtual host, the [services beside the website](#services-beside-the-website) and the [map rotation](#map-rotation-and-map-packages).

### Prepare SQL manually

For MySQL, and when the database is looked after by hand.

1. As the administrator make the database and an account for each of the two parts. The underscore in the name of the database has a backslash in the grant: alone it stands for any character.

   ~~~sql
   CREATE DATABASE IF NOT EXISTS soldat_stats CHARACTER SET utf8mb4;
   CREATE USER 'zitrostats'@'localhost' IDENTIFIED BY '...';
   CREATE USER 'zitroweb'@'localhost' IDENTIFIED BY '...';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX ON `soldat\_stats`.* TO 'zitrostats'@'localhost';
   ~~~

2. Install [the game server](#the-game-server) without `--db-setup` and start it. It makes its tables.
3. Let the installer write the tables and rights of the website into a file, and apply it as the owner of the database:

   ~~~sh
   python3 install.py grants --database soldat_stats --user zitroweb --output website-grants.sql
   mariadb -u root -p soldat_stats -e "source website-grants.sql"
   ~~~

   With MySQL the second command is `mysql`. It must not print an `ERROR`. The file may be applied again at any time and changes nothing that is there already.
4. Install [the website](#the-website) without `--db-setup`.

## Map rotation and map packages

With the rotation worker the website shows the map list of a server with pictures and downloads, an admin changes it in the panel, and members may send maps. In the game **!maplist** (also **!maps**; both follow `MapsCommand`) shows the list, **!maplist 2** its next page, **!maplist <map>** the place of a map, and **!searchmap <text>** searches the maps folder.

### The worker

Run one worker for each game server, under the account of the game. It needs Python 3.9 or newer with Pillow (Debian: `python3-pil`, Windows: `py -3 -m pip install Pillow`). Keep `tools/map_rotation.py`, `tools/map_assets.py` and `tools/map_share.py` together in a folder nobody writes to. The worker reads `mapslist.txt`, `maps/`, `scenery-gfx/`, `textures/` and `textures/edges/` of the server and talks with the website through an exchange folder. On Linux, with the game under `soldat` and PHP in the group `www-data`:

~~~sh
sudo install -d -o root -g root -m 0755 /var/lib/soldat-rotations
sudo install -d -o soldat -g www-data -m 2750 /var/lib/soldat-rotations/1
sudo install -d -o soldat -g www-data -m 2770 /var/lib/soldat-rotations/1/inbox
sudo -u soldat python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1 --no-archive --once
~~~

An example of its service, `/etc/systemd/system/zitrostats-rotation-climb.service`:

~~~ini
[Unit]
Description=ZitroStats Climb map rotation
After=local-fs.target
[Service]
User=soldat
Group=www-data
UMask=0027
ExecStart=/usr/bin/python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1 --no-archive
Restart=on-failure
RestartSec=10
NoNewPrivileges=true
LimitAS=640M
MemoryMax=768M
MemorySwapMax=0
[Install]
WantedBy=multi-user.target
~~~

~~~sh
sudo systemctl daemon-reload
sudo systemctl enable --now zitrostats-rotation-climb
~~~

- `--no-archive` is right where the website sees the folder of the game (`asset_dirs`, `server_asset_dirs` in `config.php`): it makes the ZIP of the rotation itself while it sends it. Where it does not, leave the option out: the worker then writes `rotation.zip` into the exchange folder.
- `LimitAS`, `MemoryMax` and `MemorySwapMax` limit the memory a package of maps may take. Keep `LimitAS` below `MemoryMax`: then a package that takes too much is refused with a reason; otherwise the system ends the worker.
- Every other server gets a unit and an exchange folder of its own, named by its `ServerID`. One folder never has two workers.
- On Windows run the same command with Windows paths as a task of the Task Scheduler at the start, under the account of the game.
- The website reads the exchange folder and writes only into `inbox/`. The account of the game writes the map list, the folders of the maps and `scripts/ZitroStats-Core/`.

Name the exchange folders in `config.php` of the website:

~~~php
'rotation_dirs' => [
    1 => '/var/lib/soldat-rotations/1',
    2 => '/var/lib/soldat-rotations/2',
],
~~~

### The rotation on the website

**Maps → Map rotation** lists the maps of each server, with one map, the whole rotation or the list as a download (`mapslist_rotation.txt`, so that it does not overwrite a list of your own; `missing-assets.txt` in the ZIP names files the server lacks). **Admin → Map rotation** changes the order, adds and removes maps: the change goes into `mapslist.txt` and is loaded into the running game, and the panel says "loaded" only when the game confirmed it. A removed map keeps its files and statistics.

**Admin → Map rotation → Download limits** sets for each server how many downloads may run at once and how many a day; 0 is no limit. A broken download counts too; pictures and the list of the maps (TXT) do not. The day changes at midnight UTC.

### Maps sent by players

Uploads are off at first. **Admin → Map rotation** sets who may send maps, how many packages in which time and how large. PHP (`upload_max_filesize`, `post_max_size`) and a proxy in front of it have to allow that size too. A person proves not to be a robot with the CAPTCHA of **Admin → Login security**, or with the picture code of the website (needs GD). A server keeps at most 512 MiB of waiting packages and takes at most 1 GiB in 24 hours.

A package is an ordinary ZIP without a password: maps (`.pms`) and their pictures in `scenery-gfx/`, `textures/` and `textures/edges/`. The case of the letters and a folder around them do not matter, so a pack made by Map Packer goes as it is; other files are left out and listed. One package holds at most 16 maps, 768 files, 64 MiB packed, 128 MiB unpacked and 16 MiB a file. The worker checks the maps, the pictures and what is on the server already, and says so when a map is there with the same contents.

An admin opens the package in **Admin → Map submissions**, looks at the maps and decides for each one: into the rotation, onto the server only, or rejected.

- A picture that differs from one of the same name on the server keeps its map out. A map with missing files can go in without them, after a confirmation.
- A map that replaces another version asks for a confirmation of its own. Replays of the old version need the old map: give the new one a new name if both should stay. The worker keeps the old file under `cache/map-backups/` in the exchange folder.
- **Remove duplicate** clears a package whose maps are there already, **Remove from the list** one that was refused; a refused package goes by itself after a week.
- A package that was accepted can be removed later, under **All packages**. **Take off the list** only tidies the list: the maps stay, and the tab **Off the list** can put the package back. **Remove the map** and **Remove with its maps** ask for the password of the admin and take one map, or all of them, off the server and off the servers that got a copy of the package. The worker first loads the list without them, then deletes their files, but no picture that another map uses, and puts back the earlier version of a map the package replaced. A map that is being played stays until the map changes. Statistics and records stay; the replays of a removed map do not play any more. What was deleted is kept for 30 days as a ZIP, for a download on the same page (`removed/` in the exchange folder); sent as a new package, it brings the maps back.

### Shared map files

Servers of one machine often have the same maps. In **Admin → Servers** the column **Map files** makes the files of a server *Own* or *Shared*. Shared servers keep each identical file once, as a hard link to the file of the server with the lowest number (the lead). **Check** says how much space that would free and changes nothing, **Link the files** does it, **Stop** pauses it. After that it goes on by itself, and the lead gets every map file of the other shared servers too.

- The games lie on one file system, their workers run under one account and their units have no `ReadWritePaths`, `ProtectHome` or `BindPaths`: hard links cannot cross such mounts.
- A linked file is one file. Never write over a map in these folders (`cp` onto an existing file does that): put the new file there under another name and rename it. The panel and the packages always do it so.
- A file deleted on the lead comes back while another shared server has it. To delete a map everywhere, delete it on the lead last.
- Files of the same name with other contents stay as they are; the card counts them.

## Services beside the website

None of them is needed for the statistics. On Linux `install.py web` fills in the units and prints the commands that start them; for a website that is there already copy the unit from `website/tools/` and set its user and paths. All of them run as the user of the website's PHP, except the map rotation (the account of the game), the AntiFake worker (an account of its own) and the monitor and the record webhook (root).

**Mail worker** (`--mail-worker`, `tools/zitrostats-mail.service`). Sends the e-mails of the games and the notifications of the members. The game hands its e-mails over with `Enabled = 1` and `Method = website` in `[Mail]`, as the installer writes it. Set the sender in **Admin → Mail**, and as the way out an SMTP server: the mail server of this machine is `127.0.0.1`, port 25, without encryption. PHP's `mail()` does not work from the service, whose rights are too small for it. Whoever wants `mail()`, or has no systemd, runs `php tools/mail-worker.php --once` every minute as the website's user instead of the service. The password of an SMTP server goes only into `config.php` (`'mail' => ['smtp_pass' => '...']`). More: [E-mails](website/README.md#e-mails).

**Archive server** (`--pack-server`, `tools/zitrostats-pack.service`). Sends the ZIP archives of the rotation and of the page **Map archive**, so that a long download does not hold a process of PHP. It listens on `127.0.0.1:8093` (`--pack-port` changes it). It takes three things: the service, `'pack_server' => 'http://127.0.0.1:8093'` in `config.php`, and Apache with `a2enmod rewrite headers proxy proxy_http`. With another port change it in `.htaccess` too, after every update of the website. Without the archive server PHP sends the archives: then keep `pm.max_children` well above the number of downloads at once and `request_terminate_timeout` at 0 or at least three hours. More: [Map archive](website/README.md#map-archive).

**Monitor** (`tools/server_monitor.py` with `tools/zitrostats-monitor.service` and `tools/zitrostats-monitor.timer`). Looks every ten minutes whether a game, a service, the disk, the website or the statistics need somebody, sends a mail then, and another when all is well again. The mail goes through `sendmail` to root of this machine (`/etc/aliases` says who reads it), so it takes a mail server here. Set in the unit the path of the program, the games with their ServerID (`--games soldatserver=1`) and the address of the website (`--site`). The beginning of the program describes the other options; `python3 tools/server_monitor.py --dry-run` shows what it would send. A unit of your own needs `TimeoutStartSec=240`.

**Climb records on Discord** (`tools/climb_wr_webhook.py` with `tools/zitrostats-wr-webhook.service` and `tools/zitrostats-wr-webhook.timer`). Tells a channel about new records, every two minutes. The address of the webhook, the database and the servers are in `/etc/zitrostats/wr-webhook.json` (mode 0600: whoever has the address can write to the channel); the beginning of the unit shows the file. The first run only remembers the records that are there.

The units and the timers of these two go to `/etc/systemd/system`; then `sudo systemctl daemon-reload` and `sudo systemctl enable --now zitrostats-monitor.timer zitrostats-wr-webhook.timer`.

## Upgrade from any version

The steps are the same for every older version, also when many lie between. Read the [table below](#when-your-version-is-older-than) first: some versions need one thing more. Your settings and statistics stay. Servers of one website may be upgraded one after another: until then a page only shows less for the older ones. Servers with `Engine = mysql` on one database are the exception: stop them all and give them the same version.

1. **Make copies.** Stop the game. Copy `scripts/ZitroStats-Core` and the data folder of the server as a whole (`[Database] DataPath`, `nickreg/` by default: it also holds what waits for the database), dump the database, and copy the folder of the website and its private data folder. On Linux only the account of the game can read the files of the statistics: copy as that account or as root.
2. **The game.** Extract the release into a folder of its own and run the installer from there while the game is stopped:

   ~~~sh
   python3 install.py upgrade-game /srv/soldat/ctf
   ~~~

   It replaces the program, keeps the old one in `zitrostats-backups/program-*` of the server and does not touch `settings.ini`. By hand: put `main.pas`, `config.ini` and the library (`zitrostats_dll.dll` or `zitrostats_dll.so`) of one release into `scripts/ZitroStats-Core` and delete `main.psb`.
3. **Start the game** and look at the console: `[ZitroStats] <version> started` with the version of this release, no `WARNING: the library` and no `NOT saved`.
4. **The database** (with a website). Wait for the first copy, about two minutes after the start: it brings the new tables. Then give the website its rights, as the owner of the database. The installer asks for the password the account has now (it is in `config.php`):

   ~~~sh
   python3 install.py database --db-setup existing --role web --database soldat_stats --user zitroweb
   ~~~

   With MySQL: step 3 of [Prepare SQL manually](#prepare-sql-manually). With [AntiFake in the panel](#antifake-in-the-admin-panel) run `install.py antifake` as well. All of them may run again and change nothing that is right already.
5. **The website:** [replace its files](#updating-just-the-website).
6. **The map rotation:** replace `map_rotation.py`, `map_assets.py` and `map_share.py` together, compare your unit with the [example](#the-worker), then `systemctl daemon-reload` and restart the workers.
7. **The monitor and the record webhook:** replace `server_monitor.py` and `climb_wr_webhook.py` where they run, and compare your units with `tools/zitrostats-monitor.service` and `tools/zitrostats-wr-webhook.service`.
8. Go through the [checks](#checks).

### When your version is older than

Go through every row that names a version newer than the one you have now.

| Older than | One thing more |
| --- | --- |
| 5.0 | The data of ZitroStats 4.x are taken over at the first start: [Installation](README.md#installation) in the README. Start with `Engine = local` first. |
| 5.8 | Points once paid for team balance spoil old rankings: `/zs_fixpoints` in the console shows what it would correct, `/zs_fixpoints apply` does it. Once for a server; with a common `mysql` database once for all. |
| 6.2.0 | On Linux the library needs a 32-bit glibc 2.34 or newer. A table with names made by hand in `latin1` refuses names such as `Łukasz`: see [below](#names-in-latin1). |
| 7.0.0 | Install APCu for PHP (`php-apcu`). |
| 7.5.0 | The first start deletes backups older than 30 days, except the 5 newest. Set `[Database] BackupDays = 0` before it if they must stay. A game account with rights of your own needs `SELECT` on `zs_web_lists`, `zs_web_list_items` and `zs_web_members`. |
| 7.6.0 | Set `[Messages] WebsiteUrl` in `settings.ini`. |
| 7.7.0 | The website sends the e-mails of the game: start the [mail worker](#services-beside-the-website) and set the sender in **Admin → Mail**. A `[Mail]` without the line `Method` means `website` now, unless it names an SMTP server of its own. |
| 7.17.0 | Upgrade every Climb server before you give a boost zone a way of its own: an older library refuses the whole set of the map. |
| 7.18.0 | Add the three memory limits of the [example](#the-worker) to the units of the map rotation, and go through the [first settings](#first-settings-in-the-panel). |
| 7.19.0 | Set `session.gc_maxlifetime = 86400` in `php.ini`. The unit of the monitor needs `TimeoutStartSec=240`. With `mysql-primary` make a new `/zs_backup`: older ones may lack what changed while they were written. |
| 7.20.0 | Add `--no-archive` to the units of the map rotation when the website sees the folder of the game. The menu is shorter and some pages have new names: the notes of 7.20.0 on the releases page list them. With AntiFake on the games but no AntiFake panel put `'privacy_antifake' => true` into `config.php`. |
| 7.21.0 | On Linux only the account of the game reads the files of the statistics: check that your backup program runs under it or as root. Two running servers with one `ServerID` are refused with `mysql` too. With AntiFake in the panel run `install.py antifake` before you replace the files of the website: without the new column the worker stops and says so. Its first pass reads every account again (about 20 seconds for 5000), and logins and averages in the panel change with it. |
| 7.23.0 | The maps list is shuffled by default now: a server whose maps must keep the order of `mapslist.txt` needs the line `ShuffleMapList = off`. The empty server no longer changes to a map of its own: delete the lines `WelcomeMaps` and `WelcomeAfterMinutes` when your `settings.ini` has them. |
| 7.24.0 | A new random order comes at every start of the server and every 24 hours (`ShuffleMapList = hours`, `ShuffleHours = 24`). For another one after every round of the list, as in 7.23.0, set `ShuffleMapList = round`. The old values `0` and `1` read as `off` and `hours`. The website needs two rights more: do step 4 before step 5. |
| 7.24.1 | The website alone: from 7.24.0 do steps 4 and 5, the games go on. The step 4 lets the website delete answered reports of runs and maps a year after the answer; without it they stay and the log of the website says so once an hour. |
| 7.25.0 | With `[Mail] Enabled = 1` a password without a confirmed e-mail address goes 30 days after the upgrade, or after `/register`; its player is told again and again (`[Accounts] PasswordWithoutEmailDays`, 0 = never, and `EmailReminderMinutes`). `/login` takes the password alone and opens only an account of the player's computer: an account goes to another computer with the code of `/forgotpass`. With `mysql-primary` a game account with rights of your own needs `SELECT, INSERT, UPDATE, DELETE` on the new table `zs_account_mail`. |
| 7.26.0 | Whoever is on an account with a password and has not logged in is a spectator at once (`[Accounts] UnauthenticatedAction = spectator`, `LoginGraceSeconds = 0`). A `settings.ini` that already has these two lines keeps its values: change them there to get this. By e-mail an account goes to a new computer at most once in `NewComputerDays` (7). `/stolen` asks the admins for a lost account, and the reports stand in **Admin → Lost accounts** of the website: do steps 4 and 5. With rights of your own the game account needs `SELECT, INSERT, UPDATE, DELETE` on `zs_account_places`, `zs_web_account_reports` and, with `mysql-primary`, `zs_account_computers`; the website's account `SELECT, UPDATE` on `zs_web_account_reports` and `SELECT` on `zs_account_places`. |
| 7.27.0 | A Steam account opens only when Steam confirms its player; until then an account apart stands in for it, and everything on it goes to the Steam account later. The wait for Steam is 3 seconds now: a `settings.ini` that has the line `SteamAuthWaitSeconds = 8` keeps it, change it to 3 there. Players without a password read a hint about a password or the free Steam version every 30 minutes, those with one on every 10th visit (`[Accounts] AccountHintMinutes`, `SteamHintVisits`; 0 turns it off). `/logout` makes a computer ask for the password again. `/forgotpass` and `/stolen` take no name any more: on a new computer `/forgotpass <e-mail>`, and the lost account is chosen on the website. So update the website together with the game (step 5): an older one does not know a report without an account. With `mysql-primary` and rights of your own the game account needs `SELECT, INSERT, UPDATE, DELETE` on `zs_account_logouts`. |
| 7.28.0 | A player Steam has not confirmed yet watches as a spectator; only after `[Identity] SteamSpectatorSeconds` (60, a new line) without an answer they may play on an account apart, which neither wins nor loses points. After `/login` or Steam's answer a player goes silently into the team they tried to join. The e-mail of `/forgotpass` has a button for a page that sets the new password, and the account on the website changes it too: update the website, the game and the worker of the map rotation together (steps 5 and 6). The move of an account without Steam into the Steam profile is confirmed with an e-mail now: without **Admin → Mail** or a confirmed address an admin joins the two. Of the points of joined accounts the better result counts, not the sum. |
| 7.29.0 | Update the website, the game and the worker of the map rotation together (steps 5 and 6), and run `tools/community.sql` and `tools/tele.sql` again: the first adds the counters of the map list of a server, the second the requests for nade maps. The worker sends the random order of the game now. The chat of a server stands on the website only with `[MySQL] WebLiveChat = 1` in its `settings.ini`. Servers with shared map files have one upload rule from now on, the one of the server with the lowest ID: check it in **Admin → Servers**. |
| 7.30.0 | Update the website, the game and the worker of the map rotation together (steps 5 and 6), and run `tools/community.sql` again: it adds the place for the answers of the commands typed in the chat. The players can type the commands of the game in the chat of the website from now on; `[MySQL] WebCommands` in `settings.ini` says which: `1` those of the players (also without the line), `2` those of the admins too, `0` none. The worker makes the folder `commands` in the exchange by itself. AntiFake Extended answers there from 2.7.0 on (`[Website] WebCommands`); update it after ZitroStats. |
| 7.31.0 | Update the website, the game and the worker of the map rotation together (steps 5 and 6): the words Tab suggests in the chat of the website and the choice of a page come from the library, and an older worker does not pass the page on. For the commands of AntiFake Extended both need its version 2.7.1. |
| 7.32.0 | Update the website, the game and the worker of the map rotation together (steps 5 and 6), and run `tools/community.sql` with the website's rights again: it adds the table of the moderators and admins by SteamID. Moderators who sign in with Steam keep their role and have the commands of the card **Commands of the admins** in the game too, so look at its switches (as installed all of them are off for moderators). Without a website, `[Rights]` in `settings.ini` names the people and their commands. With [AntiFake in the panel](#antifake-in-the-admin-panel) run `install.py antifake` again: the list of the last visitors finds the profile of a player without Steam by the computer from now on, and its worker needs the right to compare them. The commands of AntiFake Extended follow the rights from its version 2.8.0 on. |
| 7.32.1 | The website and the installer alone: from 7.32.0 do step 5 for the website, the games go on. A script can run the installer without questions now ([Installing from a script](#installing-from-a-script)). |
| 7.32.2 | The website alone: from 7.32.0 or 7.32.1 do step 5 for the website, the games go on. |

New settings all have a default, so an old `settings.ini` works as it is. `settings.example.ini` describes them; the installer renews that file.

### Updating just the website

The installer replaces the files in place. On Linux, in the folder of the release:

~~~sh
sudo python3 install.py upgrade-web /var/www/soldatstats
~~~

`config.php`, `admins.php`, `data/`, pictures of your own and the port of the archive server stay. The old files go to a folder beside the website, whose name it prints: that is the way back. At the end it names the services to restart. On Windows: `py -3 install.py upgrade-web "C:\wamp64\www\soldatstats"`.

By hand, the new files go into a new folder, yours are added, then the folders change places:

~~~sh
sudo cp -r website /var/www/soldatstats-new
sudo cp -a /var/www/soldatstats/config.php /var/www/soldatstats/admins.php /var/www/soldatstats-new/
sudo mv /var/www/soldatstats /var/www/soldatstats-old
sudo mv /var/www/soldatstats-new /var/www/soldatstats
~~~

- Take along whatever else of yours lies in the folder: `data/` when the private data are inside, and pictures of your own such as `assets/replay-sprites`.
- The hidden `.htaccess` belongs to the release. When the archive server uses another port than 8093, change it there again.
- `config.php` and `admins.php` keep mode 640 and the group of PHP.
- Restart the services that run code of the website (`zitrostats-mail`, `zitrostats-antifake`, `zitrostats-pack`) and reload PHP-FPM.
- The bottom of every page shows the version. The old folder is the way back: delete it when all is well.

`install.py web` is only for a new website: it refuses a folder that exists.

A release without changes in the game says so in its notes; then these steps and step 4 of the upgrade are enough.

### Changing where the statistics are kept

After an upgrade that works, not together with it. To `mysql-primary`, from `local` or `mirror`:

1. Stop the server and copy its data folder and the database.
2. In `[MySQL]` of `settings.ini` set `Engine = mysql-primary`, the database (`Host`, `Port`, `Database`, `User`, `Password`) and a `ServerID` no other server has.
3. Start it. The first start takes over the files of this server, but only while the database holds nothing under this number. Compare the numbers of accounts and maps with those before.

From `mysql` it is a decision, not only a setting: the files of every server hold the common statistics of all of them, and each server that changes takes all of them as its own. The tables of the website alone never bring statistics back.

### Names in latin1

`SHOW FULL COLUMNS FROM zs_players LIKE 'name';` shows the character set of the names. When it is `latin1`, work on a copy of the database first: note a few names with accents together with `HEX(name)`, run `ALTER TABLE zs_players CONVERT TO CHARACTER SET utf8mb4;` and compare the names with those in the game. Only when they are right do the same with the real table while the game is stopped.

## Going back, moving and removing

**Going back.** Stop the game, copy the files of the newest `zitrostats-backups/program-*` back into `scripts/ZitroStats-Core`, delete `main.psb` and start the game. For the website let the folders change places again. Leave the data and the database as they are: an older version reads them, and only what the newer one added may be missing. When it cannot read them, the console says so: `was written by a newer ZitroStats`, or with `mysql-primary` `Waiting for authoritative SQL: unsupported SQL store`. Nothing is saved then, so there is no harm in waiting for this line. Only then stop the game again and put back the data folder and the database, both from the copies of step 1. A copy put back without need throws away everything played since the upgrade.

**Moving to another machine.** Stop the game and copy the whole folder of the server. Correct `Host` in `settings.ini` when the database is somewhere else now. For a newer version run `install.py upgrade-game` there, never `install.py game`, which starts a new installation. The old server must not run any more: two servers with one `ServerID` spoil each other's statistics.

**A number that is free again.** The installer remembers which installation a `ServerID` belongs to. When a server is gone for good, `DELETE FROM zs_server_ids WHERE server_id = 3;` lets a new one take its number, as long as no statistics are stored under it.

**Removing.** Stop the game and delete `scripts/ZitroStats-Core`, then what you do not want to keep: the data and the logs (`DataPath` and `LogPath`: `nickreg/` and `logs/zitrostats/`, unless another script uses them), the services (`systemctl disable --now` and their units), the folder of the website, its private folder and the exchange folders, and at last the accounts and the database (`DROP USER`, `DROP DATABASE`).

## AntiFake in the admin panel
The group **AntiFake** of the panel reads the shared database of AntiFake Extended (2.1.1 or newer, with `[MySQL] Engine = mysql` on every game; its database is `soldat_antifake` below) on the MariaDB of the website ([REQUIREMENTS.md](REQUIREMENTS.md#antifake-optional)). A background worker (`tools/antifake-worker.php`) keeps the website's index of it, the archive of visits and the days of activity; the panel and the public pages read only what the worker wrote. It takes three database accounts of their own:

| Account | What it may do |
| --- | --- |
| `zs_www_af` (the panel) | read the index and the archive (`afx_*`, `afa_*`), `af_web_servers` and `af_web_shared`; add requests, journal entries and jobs; nothing on AntiFake's own tables (`af_db_*`); a query ends after 10 s |
| `zs_af_worker` (the worker) | write the index, the archive and the public set (`afx_*`, `afa_*`, `zs_afpub_*`) and read five columns of `zs_players`; nothing on `af_db_*` and `af_web_*` |
| `zs_af_reader` (the worker's reader) | only read `af_db_*` and `af_web_servers`; a query ends after 30 s |

1. **Tables, accounts and rights.** As the database owner run `python3 install.py antifake --db-setup existing --af-database soldat_antifake --database soldat_stats` (`--panel-user`, `--worker-user` and `--reader-user` choose other names). It asks for the password of each account - a new account gets it, an existing one must already have it - and for the administrator's, creates `afx_*` and `afa_*` in AntiFake's database and `zs_afpub_*` in the website's, and grants the rights table by table. By hand: create the three accounts (`CREATE USER 'zs_www_af'@'localhost' IDENTIFIED BY '...';` and the same for the other two), then write the SQL into a file with `python3 install.py antifake-grants --af-database soldat_antifake --database soldat_stats --output antifake-grants.sql` and apply it as the database owner (`mariadb -u root -p -e "source antifake-grants.sql"`). When the games have started with AntiFake for the first time, run it again: the tables `af_web_*` get their rights then.
2. **The panel's file** holds the panel's account and a random key of the journal. For a website that runs already add `--antifake-file /etc/zitrostats/antifake.json --antifake-worker-config /etc/zitrostats/af-worker.json` to the command of step 1: it writes this file and the worker's, leaves one that is there already as it is, and prints what is left to do. A new website gets both from `install.py web ... --antifake-file /etc/zitrostats/antifake.json --antifake-worker`. By hand copy `antifake.sample.php` outside the web root and fill it in. Only the website's PHP reads the file (mode 0640, the group of its pool). Point `config.php` at it: `'antifake_file' => '/etc/zitrostats/antifake.json'`.
3. **The worker.** It runs as a system user of its own, in no group of the website, and never reads the website's files: the switches of the panel reach it through the database. Its file from step 2, `/etc/zitrostats/af-worker.json`, holds both accounts of the worker, the website's database, the mapping of the servers and the periods of the archive. `install.py web` also fills in `tools/zitrostats-antifake.service` (`--antifake-user`, `soldataf` by default); `install.py antifake` names the three lines to set in it (`User`, `Environment` and `ExecStart`). Both print the commands that create the user, give it the file (mode 0600) and enable the service. The first pass builds the index and fills the archive with what AntiFake still keeps. Without systemd (Windows) let the Task Scheduler start `php tools/antifake-worker.php --loop --quiet --max-seconds=3600` every hour as a user of its own, with `ZS_AF_WORKER_CONFIG` naming its file; a second copy waits for the first. A pass started every minute with `--once` would never clean the archive up, because the clean-up waits out the first 10 minutes of a process.

   The worker's file written by hand. `servers` stays empty when every game has the same number in ZitroStats and in AntiFake, else it holds the first number and the second (`{"1": 3}`):

   ~~~json
   {
     "reader": {"host": "127.0.0.1", "port": 3306, "name": "soldat_antifake", "user": "zs_af_reader", "pass": "..."},
     "writer": {"host": "127.0.0.1", "port": 3306, "name": "soldat_antifake", "user": "zs_af_worker", "pass": "..."},
     "stats_db": "soldat_stats", "codepage": 1250, "servers": {},
     "archive_visit_days": 365, "archive_day_days": 400
   }
   ~~~
4. **Check.** **Admin → AntiFake system** shows the database, every table with its rights, the servers and their mapping, the index and the worker. As the worker's user (`ZS_AF_WORKER_CONFIG` or `--config` naming its file): `php tools/antifake-worker.php --status` shows the state of the source, the index and the archive; `--verify` compares the index and the archive with AntiFake's tables and changes nothing; `--rebuild` builds the index anew (never the archive); `--check-source` reads and checks every record of AntiFake.

**Admin → AntiFake settings** changes the settings of the game servers and the limits of keeping shared by all of them. AntiFake allows it with `[Website] WebSettings = 1` in its `settings.ini`, and the decisions about pairs with `WebVerdicts = 1` (AntiFake 2.2.0 or newer). Each is a request the game server checks and answers; the history of the page shows the answers. The limits of keeping are changed there, not in the files. Before you shorten one, make a fresh dump of `soldat_antifake`.

**AntiFake system → For players** turns the public list **Last visitors** on (it is off by default), and **My AntiFake data** (off by default) for signed-in players, and **AntiFake system → Privacy** sets the mask, the length of the full view, the period of the journal and the contact the page **Privacy policy** gives.

### The archive of visits

AntiFake keeps at most the newest 200 visits of an account (`VisitKeepCount`). The worker copies every visit into `afa_visits` and counts the days of activity into `afa_days`, so the panel shows a year of play after AntiFake trimmed its list. The periods are in the worker's file:

| Key | Default | Range |
| --- | --- | --- |
| `archive_visit_days` | 365 | 0 (no archive) or 30-1095 |
| `archive_day_days` | 400 | 90-1825, not less than the visits |

A longer period applies when the worker reads its file again (the service starts anew every hour); a shorter one waits for a consent (below), because the clean-up would remove data at once. Older rows go once a day, at the boundary of a day; never in the first 10 minutes of the worker and never while the clocks of the worker, the database and the games are more than a day apart. `archive_visit_days = 0` stops new copies: what was collected stays, is still shown (with a note) and ages out by the last periods applied; `--archive-reset` empties it at once.

**Paused.** The archive writes or removes nothing, and the panel says why, when the data of AntiFake look restored, replaced or rewound (`pause_source`: AntiFake's counters went back or a game joined the database anew), when visits vanish from the middle of the lists of 3 or more accounts within 24 hours (`pause_holes`), when more than 2 % of the accounts (at least 10) would lose their archive within 24 hours (`pause_accounts`), when a period in the file is shorter than the one applied (`pause_retention`, and once more when the clean-up after it would remove very much: `pause_shorten`), when the clean-up of a day would remove much more than usual (`pause_rows`) and when the clocks disagree (`pause_clock`). To go on, run this as the worker's user - the panel shows it with the paths of your site:

~~~sh
sudo -u soldataf env ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json php /var/www/zitrostats/tools/antifake-worker.php --archive-accept
~~~

It prints the reasons, the accounts and rows that would go and a token; the same command with `--token=<token>` stores the consent, and the running service carries it out at its next pass. `--archive-reset` (with its own token the same way) empties the archive - after AntiFake's database was made anew, or to give up the archive; the totals of the periods stay. `--archive-import=old.json` adds the visits of an older copy of AntiFake's database loaded into a throwaway MariaDB (`old.json`: host, port, name, user and pass of that copy); stop the service first.

**Backups and restores.** The archive cannot be rebuilt from AntiFake: a dump of AntiFake's database must keep `afa_*` with their data. The index tables (`afx_*` but `afx_audit`, `afx_state` and `afx_jobs`) may be dumped as their schema only: `--rebuild` makes them again. Dump `afx_audit` (the journal of looks), `afx_state` (the switches the worker applied: "Last visitors", "My data", the mapping of the servers) and `afx_jobs` (the queue of the panel) with their data: `--rebuild` does not make them, and without them both public functions stay off until the settings are sent again, and the jobs that waited are lost.

A restore, step by step:

1. Before it: stop the worker (`systemctl stop zitrostats-antifake`), so it takes no job; note in **Admin → AntiFake system** the switches, the mapping of the servers and the jobs that wait (the switches the panel wants are kept in `antifake.json` in the data folder of the website, outside the database).
2. Restore the database (below), then apply the AntiFake grants again (`install.py antifake`).
3. Run `--rebuild` with the worker stopped, then start it.
4. When the panel shows the settings as not applied, press **Send again**; then check the mapping of the servers and whether "Last visitors" and "My data" are on as before.
5. The jobs that waited before the restore: compare them with the list of jobs by what they do and by their result, and order again only those whose effect is missing - never repeat a job blindly (a check or a removal that was done stays done).

There are two ways to restore:

- **After a failure** (nothing to save): restore everything from the dump, `afa_*` included. The archive goes back with AntiFake and does not pause; the visits between the dump and the failure are lost.
- **To roll back AntiFake's data while the archive is sound:** first dump the six tables `afa_visits`, `afa_days`, `afa_totals`, `afa_accounts`, `afa_gaps` and `afa_state` on their own, restore the database, load those six back and start the worker: the archive keeps the visits from before the rollback, pauses (`pause_source`) and checks the numbers of the accounts before it asks for `--archive-accept`.

After any restore repeat [Forgetting an account](#forgetting-an-account) for every account of your register of requests: an older copy brings their data back.

### Forgetting an account

For a player who asks for their data to be removed. Since AntiFake 2.5.0 the account goes by one command while the games run; only a game that keeps a fight log stops for a moment (step 4).

1. **Find the account.** `/statusa <name>` in the game or in its console shows `Account #N`. Names repeat: check the Steam account and the last game, and that the owner of the account is the one who asks (for example in a message from the website account linked to it through Steam). When the database has another number, `/statusa` shows it as `(database #N)`, and so does **Admin → Players**; in the SQL below `:id` is that number + 1.
2. **Note the profiles of the statistics** when a game keeps a fight log or the request covers the statistics: for each server where the player has a profile, its ServerID (`:sid`) and the number of the profile (`:pid`), as **Admin → Server data** shows them.
3. **Remove the account from AntiFake.** `/af_forget #N` shows the account and a code, `/af_forget #N <code>` removes it: from the database, from its copies on this server and from the shared database, which the other servers follow by themselves. You hear when it is done and what still holds it. With an older AntiFake stop every game of the database at 0 players and use its tool: [Forgetting an account](https://github.com/TryHackX/AntiFake-Extended#forgetting-an-account) in the README of AntiFake has the steps.

   The website follows with the next pass of its worker, the archive of visits too: `SELECT COUNT(*) FROM afa_visits WHERE account_id = :id` and the same for `afa_days` give 0, and the journal of the panel shows the removal. While the archive is paused it waits: **Admin → AntiFake system** names such accounts and the command of the consent.
4. **Remove the fights** where a game keeps a fight log (`[FightLog]`), **before** step 5. Make a dump of the website's database, stop those games at 0 players, and run for each server of step 2, as the database owner:

   ~~~sql
   DELETE FROM zs_fights WHERE server_id = :sid AND victim_id IN (:pid, -:pid);
   UPDATE zs_fights SET killer_id = 0, killer_name = '' WHERE server_id = :sid AND killer_id IN (:pid, -:pid);
   INSERT INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, done, at_time)
     SELECT server_id, :pid, :pid, newest_id, 0, 1, 1, NOW() FROM zs_fight_state WHERE server_id = :sid
     ON DUPLICATE KEY UPDATE new_id = 0, hide_name = 1, done = 1;
   UPDATE zs_fight_state SET fights = (SELECT COUNT(*) FROM zs_fights WHERE server_id = :sid),
          bytes = (SELECT COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = :sid) WHERE server_id = :sid;
   ~~~

   The deaths of the player go. In the fights the player won the killer becomes "a removed player", also inside the records of the others, which keep the name until they expire (`KeepDays`). Fights after that moment are not covered. An earlier reset of the account left its number as a negative one (hence `-:pid`); a reset made by the library 7.12.0-7.12.2 left 0, and those fights show the name until they expire. Start the games again.
5. **The statistics**, if the request covers them: reset or remove the player in **Admin → Server data**.
6. **What is left**: step 7 of the chapter in AntiFake's README names every place on the servers that still holds something - the copies of the other servers, files set aside, logs. The dumps of the databases and the copies of the whole server keep the data until they expire: write down the date after which none holds it. A restore of an older copy brings it back (see [Backups and restores](#the-archive-of-visits)).
7. Write the date and the account number - nothing else - into your register of requests (the list to repeat after every restore), and answer the player: what was removed and when the copies expire.

What stays names nobody: the journal of the panel (account numbers and masked values), the totals of the periods (`afa_totals`) and, after the tool of an older AntiFake, the places of the addresses (`af_db_geo`, until `GeoKeepDays`).

## Checks

After an installation and after every upgrade:

- **The game.** `/zs_status` says that everything is saved, and with `mysql-primary` that the database answers. The numbers of accounts and maps are the ones from before.
- **The website.** The bottom of a page shows the version. Open a map, a run and its replay, and the list of players. Play for a minute: the page of the server shows you, and a little later your profile the new numbers. **Admin → System status** marks what needs somebody.
- **Runs that wait** (Climb): the panel lists them, and the page of a run plays it beside the record.
- **Map rotation.** Add a small map: the panel says that the game loaded it. A package from the website shows its maps and its missing files.
- **E-mails.** **Admin → Mail** says that the worker runs, and a test e-mail comes.
- **Comments and messages.** With two accounts write a comment, answer it and send a message: the other one gets a notification. A report waits in **Moderation → Content reports**.
- **AntiFake.** **Admin → AntiFake system** shows the database, every table with its rights and the worker running. The card of a known account has the number and the names `/statusa` shows in the game, and the archive is not paused.
- **Summer and winter time.** On Linux the library reads the difference to UTC at its start: restart the game when the clocks change (in Europe the last Sunday of March and of October). A restart every Sunday morning does it by itself.
