# ZitroStats 6.0.3 installation and upgrade guide

The release ZIP contains the Script Core script, the 32-bit Windows DLL, the Linux i386 shared library, the website, the installer and the optional map rotation worker. Extract the ZIP into a staging directory. Keep the staging directory and the game installation outside the website document root.

## Upgrade an existing server (including 5.7.1)

1. Stop the game service. Back up the entire ZitroStats data directory, including its snapshots and journals, the private settings.ini and the SQL database if used. Back up the private website state directory, config.php and admins.php. Record account counts, map counts and a few representative scores.
2. Replace main.pas, config.ini and the native library together in scripts/ZitroStats-Core. Use zitrostats_dll.dll on Windows and zitrostats_dll.so on Linux. Remove the compiled main.psb cache from the stopped instance if present, so the game compiles the new script. Keep your settings.ini and data files. Compare settings.example.ini for new options. Start the server with its existing storage engine first. Verify the version in the console, the counts and the example scores. Back up again before changing the storage engine.
3. For classic rankings affected by balance points awarded before 5.8, run **/zs_fixpoints** in the game server's administrative console. This previews the affected accounts and point adjustments. Review the preview before running **/zs_fixpoints apply**. Applying the correction creates a before-fix-points backup and a CSV in logs/zitrostats. Run the preview again to verify completion. For a legacy shared mysql installation run the repair once for that shared database.
4. To migrate a local or mirror installation, stop the game and set **[MySQL] Engine = mysql-primary**. Supply the database host, port, name, writer account and a distinct ServerID. At first startup the library imports the instance's local snapshot and journals **only when its primary SQL store is empty**. An existing primary store takes precedence. Very old legacy files must first be imported using the local engine. For an old shared Engine=mysql installation, establish which snapshot owns the full statistics before migrating each server. The website tables alone cannot reconstruct the game database.
5. The game writer creates and updates game tables and needs schema-change permissions. Apply the website grants below as a database owner. Replace the website application files and keep its private configuration and state, including rating-key.php. Check login, an existing replay and the player list on each server. To roll back a storage migration restore matching pre-upgrade binaries **and** the corresponding database backup.

In mysql-primary mode each instance keeps its statistics under its own ServerID. During a database outage its durable local queue holds pending changes for delivery when connectivity returns. A writer must never share a ServerID with another running instance.

## Fresh installation

Requirements: a Soldat 2.8.2 server with Script Core 3 and 32-bit library support, Python 3.9+ for the installer, MariaDB or MySQL for SQL-backed statistics, and PHP 8.1+ with PDO MySQL, mbstring, iconv, zlib, ZIP (ZipArchive) and GD for the website. Use HTTPS for player sign-in and public reporting. On Windows substitute **py -3** for **python3**.

From the extracted release:

~~~sh
python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live
python3 install.py game /srv/soldat/rscs --mode rscs --server-id 2 --mysql-primary
python3 install.py grants --database soldat_stats --user zitroweb > website-grants.sql
mariadb -u root -p soldat_stats < website-grants.sql
python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --database soldat_stats --user zitroweb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --rotation-dir /var/lib/soldat-rotations/1
~~~

Create the database and separate game-writer and website accounts first. Use the same credentials when prompted by the installer. Specify --host, --port, --database and --user on the game command for non-default game database settings. Set [NETWORK] Scripting=1 and [ScriptCore3] AllowDlls=1 in server.ini. Start the game before generating the website grants so all game tables exist. Reapply the grants when enabling a feature that creates additional tables. The installer refuses to overwrite an existing installation. Use the upgrade procedure above for an existing site or game.

Point the HTTPS virtual host at the installed website. On Linux give the PHP worker read access to config.php and admins.php and write access to the private web state directory. On Windows grant equivalent ACLs to the web service identity. Apache must honor the supplied .htaccess. With nginx expose only index.php and assets/. Do not expose game or exchange directories over HTTP. Add additional ServerIDs under **Admin → Servers** and configure server_asset_dirs per instance when they use different map revisions. The admin login is at index.php?p=login.

## Map rotation and map packages

Players can open **Map rotation** in the public navigation to search each rotation and download a single map ZIP, the full ZIP or the ordered TXT file. In game, use **!maplist** (also **!maps**), **!maplist 2** for the next page, or **!maplist <map>** to find its position. Both names follow the MapsCommand setting. **!searchmap <text>** also searches the installed maps folder.

Run one worker per game installation, under its game account. Install Python 3.9+ and Pillow (Debian: python3-pil). Keep **both** tools/map_rotation.py and tools/map_assets.py together in a read-only program directory. The worker reads the installation's mapslist.txt, maps/, scenery-gfx/, textures/ and textures/edges/. A pass creates the searchable catalogue, thumbnail images and a ZIP64-capable archive. Large archives are built on disk and streamed to the browser. The missing-assets.txt entry lists any unavailable references. The download names its rotation mapslist_rotation.txt to preserve the recipient's own configuration.

On Linux with game user soldat and PHP group www-data, prepare a separate exchange directory per instance:

~~~sh
sudo install -d -o root -g root -m 0755 /var/lib/soldat-rotations
sudo install -d -o soldat -g www-data -m 2750 /var/lib/soldat-rotations/1
sudo install -d -o soldat -g www-data -m 2770 /var/lib/soldat-rotations/1/inbox
sudo -u soldat python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1 --once
~~~

Keep the worker running for review and reloads. Example systemd unit:

~~~ini
[Unit]
Description=ZitroStats Climb map rotation
After=local-fs.target
[Service]
User=soldat
Group=www-data
UMask=0027
ExecStart=/usr/bin/python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1
Restart=on-failure
RestartSec=10
NoNewPrivileges=true
[Install]
WantedBy=multi-user.target
~~~

Save as /etc/systemd/system/zitrostats-rotation-climb.service, run systemctl daemon-reload and systemctl enable --now zitrostats-rotation-climb. For RSCS use a second unit with its own paths. On Windows install Pillow with **py -3 -m pip install Pillow** and run the same worker command with Windows paths as a startup task under the game account. Give the web service read access to catalogue, thumbnails, archive, reviews and job results and write access only to inbox/ plus its separate private web state. The game account needs write access to the rotation, game asset directories and scripts/ZitroStats-Core/ for reload acknowledgement. For separate game and web hosts, mount the exchange securely with these same permissions. Keep a single worker per exchange.

In the private website config.php, map each numeric game ServerID to its exchange directory:

~~~php
'rotation_dirs' => [
    1 => '/var/lib/soldat-rotations/1',
    2 => '/var/lib/soldat-rotations/2',
],
~~~

Open **Server → Map rotation** to browse or download. The combined view groups archives by game server, including when map names match. In **Admin → Map rotation** edit the ordered list or add/remove a map. Changes target mapslist.txt and load that list into the running game. The panel reports confirmation only when the game returns the matching sequence. Removing a map from rotation keeps its files and historical statistics. An in-game shuffle can subsequently change the active order.

Uploads start disabled. Choose a group (administrators, signed-in players or everyone), packages per window, window in minutes/hours/days, maximum compressed size and daily per-sender allowance. Configure PHP upload_max_filesize, post_max_size and the reverse proxy request-body limit to cover the selected size. Configure a CAPTCHA provider in login protection or enable PHP GD for the single-use image challenge. The effective limit is the lowest applicable limit. There is also a per-server cap of 512 MiB of staged ZIPs and 1 GiB of accepted upload traffic per rolling day.

A submission ZIP can contain maps/*.pms plus their referenced images in scenery-gfx/, textures/ and textures/edges/. Each upload accepts up to 16 maps, 768 entries, 64 MiB compressed, 128 MiB expanded and 16 MiB per file; the administrator can set a lower compressed limit. The worker checks map structure, image formats and dimensions, duplicate paths, conflicting installed files and unresolved dependencies. Review the file manifest, technical details and preview, then approve, optionally add the maps to rotation, or reject. Installation publishes dependencies before the map file. A differing existing asset requires a separate maintenance decision.

## Record review and route flags

With [Climb] Review = wr the first result and each time faster than the approved record of the same map and mode wait for an administrator. A pending result can appear provisionally with a question mark. It never advances the approved reference. ReviewImprovePercent controls the separate “too fast” warning. For example, with a record of 57.567 s and a 10% margin, a finish at 56 s waits, and one at 51 s also gets the warning. A slower or tied clean run can be accepted automatically. Manual minimums, replay gaps, teleports and detected wall or speed anomalies have their own checks. Other Review modes are configurable.

The in-game lists !top, !topruns, !topmeall and !recent show available route warnings. Open a historical run under Admin to recalculate wall and velocity flags from its stored replay and matching map. This explicit action replaces those two classifications and keeps the existing moderation decision. Use the same map revision that was played.

## Checks after upgrading

- Open a known map, a run, the run list and the admin review queue. Click a pending time and its comparison record. The two links identify different runs when a previous approved record exists.
- Play a replay and check the view counter. Web playback is deduplicated for 30 minutes per viewer and run. Offline playback of a downloaded demo cannot be counted. Run reports are managed in **Admin → Reports**.
- Test the rotation with a small copy first. Check the ZIP manifest, confirm a known map loads and verify that the panel reports the edit as loaded. Preserve game files, configuration, SQL data, private web state and pending submissions in backups.
