# ZitroStats website

For a fresh install or a website-only upgrade, follow the [English installation guide](../INSTALL.md). Once the game has published its tables, the installer can apply the website privileges to the selected database using `--db-setup existing`. For manually administered databases, generate and apply `install.py grants`. Both paths cover the login-attempt log, IP penalties and the available game modes.

A website for a ZitroStats server: the climb maps with their pictures and times, every run with its replay drawn on the map, the climbers by points, the last runs, the players with every figure of the script, a search of the whole site, and an admin panel that approves, rejects and deletes runs and sets the difficulty, the kind and the minimum time of the maps. The website runs on PHP 8.1+ with PDO MySQL, mbstring, iconv and zlib. Enable GD for map thumbnails and APCu for the limits per network, the slowing of accounts with many wrong passwords and the caches. The interface supports English and Polish.

The home and server pages show the current map and connected players when `zs_server_live` contains a recent sample. Bots and pending kicks are excluded. The DLL publishes the public snapshot at the mirror interval. The sample expires after two intervals plus five seconds, up to two minutes. A stale sample shows its last update in UTC and hides the roster. Open pages check for a new sample every seven seconds while visible.

**Live chat.** With `[MySQL] WebLiveChat = 1` on the game server the live sample also carries the last `WebLiveChatLines` (20) lines of the public chat: the server card shows the last ten, the live map a scrolling panel beside the map (below it on a narrow screen). Team chat (`^`) and every line that starts with `!` or `/` (a command may carry a password) never leave the server; the server clears the in-memory list on map changes. MariaDB holds only the latest live sample, which is overwritten by the next publication. The page only ever inserts them as text. The live sample is published every quarter second while chat or motion is on, and an unchanged one every four seconds. The DLL widens an older `zs_server_live.data` column (`TEXT`) to `MEDIUMTEXT`; the network payload stays below 60,000 bytes for compatibility. A crowded sample first drops the shots and then keeps the latest twelve motion and weapon frames per player. If needed, it also trims older chat lines.

**Chat from the website.** **Admin → Settings → Website chat** (off until you turn it on) lets signed-in players write into the game's chat from the page **Server**, under the live chat. A line reaches the game as `[WWW] Nick: text`, with the name of the player's own game profile (no name can be typed), and the live chat shows it with a WWW badge. It needs the live chat of that server (`[MySQL] WebLiveChat = 1`), its map rotation exchange (`rotation_dirs` and `tools/map_rotation.py`) and the library of 7.3.0, which reads at most five lines a second. Against flooding the website keeps a pause between two lines of one player, a limit per player and minute and one per server and minute (all three set in the same card), refuses a line repeated within two minutes and limits the posts of one network; a line older than a minute is dropped by the worker. A line starting with `/`, `!` or `^` loses that character, so nobody runs a command or writes to a team from the website.

**Map reports.** Every map page has a report form below the page: a category (a duplicate, a broken map, forbidden content and others) and a required description. The setting at the top of **Admin → Reports** decides who may report runs and maps (nobody, signed-in players, or everyone with a CAPTCHA for visitors); the site's own picture code, a hidden field, limits per account and network and the sender bans stop floods. The reports wait under the tab **Maps** of **Admin → Reports**: mark them handled, dismiss them, or block their sender's account or network.

**Statistics of maps.** An admin resets the statistics of one map with **Reset statistics** in the header of its page and of all maps of a server in **Admin → Settings** after typing `RESET`. The request is a row of `zs_climb_decisions` (`mapreset` with the map's name, or `mapsreset`); the library (7.4.0) takes it at its next copy to the database, saves a backup first and clears what `/resetmapstats` and `/resetallmapsstats` clear. The copy after that brings the cleared numbers to the website and removes the map's rows of `zs_player_map_stats`. The page shows the request as queued until the server answers, then the answer for a day (a refusal for a week); the history of the decisions lists them too.

**Saved runs.** The run list (`?p=recent`) sorts by time with **Fastest first**, the list `!topruns` gives in the game. A player signed in with a player account sees **My times on this map** on a climb map's page, as `!topmeall` shows them in the game.

Player histories use `zs_climb_run_members` to look up both finishers and COOP partners by server and account. The DLL builds the index from historical runs on its first full copy and updates it when a squad changes or a run is deleted. Each server switches to the index when its `zs_server.run_members_at` matches the committed `updated_at`. Earlier mirrors still supply the history through the stored squad or finisher. This lets the website and individual game servers be upgraded in either order.

The website never changes the records itself. The library on the game server writes the tables (`[MySQL] Engine = mirror`, or `Engine = mysql` - the shared database of every server - with `WebsiteTables = 1`, the default; `FullJson = 1` for every figure of a player; `[Climb] MySQLTables = 1`); the website reads them and puts the admin's decisions into `zs_climb_decisions`. The server applies a decision within a pass of its copy (`[MySQL] MirrorIntervalSeconds`, 60 s by default) as the admin command in the game would (journal, `audit.log`, the admins on the server told) and writes its answer into the row, which the panel shows in its history.

For separate game statistics and shared player logins, install each game instance with `--mysql-primary` and a unique server ID. Sign in to the panel at `index.php?p=login`. Login protection supports Turnstile, hCaptcha and reCAPTCHA v2 for the admin and player forms. Run details let an admin review movement flags and recheck spawn corrections.

## What it shows

On a Climb server, **Admin > Run approval** displays the active rule and any change awaiting game-server acknowledgement. Select **Manual** to review every finish, or **TOP 1** / **TOP 3** to enter a protection time in seconds. An existing installation uses its `settings.ini` rules until changed. An older game library or a game-only review source is identified in the panel. The page follows the browser's light or dark preference. **Admin > Appearance** selects the accent colour.

| Page | |
|---|---|
| Home | the server in figures, the best players by points and by kills, the maps played most with their pictures; on a climb server also the climb: maps, climbers, finishes, runs, the latest records, the best climbers |
| Search | the box in the header: the players (their name now or a name they ran with), the climb maps and the runs with the text in their names; a number is also a run (`#123`) |
| Weapons | the weapons of the server (kills, accuracy, head hits, damage a minute, hits per kill, distances, times to kill, picks), the best players with each weapon, the duels of the weapons (the killer's weapon against the victim's, a table of heat) |
| Server | accounts, the most players online and when, matches, the season; the hours of the day (a chart), the week by the hour (a table of heat), the last 60 days, the records of the server (most kills, best streak, longest kill and headshot, fastest cap, best K/D and accuracy...), the seasons with their best ten, how well the team balance foretells the winner |
| Maps | every map with something on it (a match, a kill, a capture, play time, a climb) with its picture: matches, kills, caps, the time, the last match; sorting, a search, pages; a map's page with its counters, the map drawn as the game draws it, its whole record (FullJson of the library 5.8: the matches and the teams, the rounds, the flags, the players coming and going with a chart of how many were on along a match, the hits, the weapons on the map and their duels, the heat of its kills and deaths drawn over its picture) and the players on it ([Matrix]: matches, wins, kills, K/D, caps, points, time; sortable, a search; only since [Matrix] was switched on). The climb maps in a tab of their own, each once it has a capture the server's demo confirms (a run approved or waiting for a check that names the server's demo, [Climb] LinkServerDemos); before, a climb map somebody climbed on is only in the list of all the maps |
| Climb maps | every climb map with its picture: kind, difficulty (`*` = suggested by the server), the PURE and SAVE records, finishers, runs, the first finish; sorting, a filter by kind, a search by name, pages |
| A map | interactive map with fullscreen and a public statistics summary. Regular maps show match activity in ten intervals and a searchable player ranking. Climb maps include the record replay, PURE, SAVE and COOP times, finishes, points and links to runs. |
| A run | its time, previous best, gap to the record, longest step, marks (record, teleport, too fast, no replay, paused, check), its splits against the approved record, the coop squad and the public runner replay; the admin review also includes the decision notes and full server demo |
| Climbers | the players by climb points in PURE, SAVE and COOP: maps, records, top 3, finishes; a search of a player (the places stay those of the whole list) |
| Runs | the last runs that set a personal best, by status, mode or records only, a search by player, map or run number; the runs of one player or one map |
| Players | the server (accounts, the most players online, matches, kills, caps, time) and the figures of the script in tabs - general, combat, aim, feats, matches & flags, activity, ranking - every column sorts the list (a figure made of others, as K/D or the accuracy, puts the players with too little of it behind); a search, pages; with several servers in one database also all of them added up (a player by his SteamID) |
| A player | his whole record (FullJson of the library 5.8): every figure in cards (combat, aim, feats, matches & flags, activity, season, climb; a figure the record never counted is left out), the kills in a row, the streaks by their length (a chart), the rating systems, today, this week and month, the shots by stance, the teams, friendly fire, the players he killed most and who killed him most, the weapons and the special weapons, the game modes, the names he played under (a click on a column's head sorts the tables), the kits, Rambo and Hold the Flag, the achievements and the badges of the seasons; the climb points, every climb time (sortable) and the paginated run history |
| Admin | the runs that wait (with the record's time, the longest step and the marks; pages), a run to decide with its replay against the record, the maps (a search, pages), the history with the server's answers |

The columns of `zs_players` hold the main figures; with `[MySQL] FullJson = 1` the server also puts a player's whole record (as in `players.json`) into its `data` column, and the lists and a player's page show the rest of it (accuracy by body part, flags, streaks, distances, the weapons, the achievements...).

The profile overview shows up to four figures per topic. Each topic and the full statistics board can be linked directly, including in an offline copy. Climb personal bests are paginated and sort across every result. To check a rendered FullJson profile, run `python tests/website/profile_layout.py <profile-file-or-URL> --channel chrome` from the repository root with Playwright installed.

The public profile includes paginated map results from `zs_player_map_stats`, weapon reloads, damage taken and flight times where the export supplies them. COOP history includes squad members. COOP map boards paginate whole squads and show both partners when searching for one. On the profile, **Explore climb maps** lists catalogue maps without an approved personal best for a mode. Enter another player ID to compare approved times on shared maps, including the sample size and signed gap. Map history shows changes in the approved record and the distribution of current approved solo PBs. A run link ending in `#tick=30` opens that instant, and `compare` selects another run on the same map in the same mode. Set `climb_maps_require_demo` to `false` in `config.php` to list active Climb maps before a server demo is available.

**The replay viewer** draws the walls of the map (the solid ones, the ones a player falls through, ice, deadly, bouncy, team-only), the flags, the checkpoints and the way of every run, and plays the runs side by side from their starts: play and pause (also a click on the map, or space), the timeline, 0.25x to 4x, zoom (+ and -, Ctrl + wheel, or the wheel after a click on the map), dragging, the camera following the runner (a double click brings it back), the keys pressed (a keyboard at the bottom left: the arrows, the jets, fire, the grenade, lying down, reloading, changing the weapon), full screen. The way is smoothed as the library smooths it for the race marker and the ghost (the server's corrections of a player's position are taken out); **Raw** shows the places the server had, for a check.

With the game's files (`asset_dirs` in `config.php`: the server's folder and/or the game's folder) the viewer draws the map as the game does, from `maps/<map>.pms` with WebGL: its texture and vertex colours, the background gradient, the smooth edges (`textures/edges/`), and the runner as the game's soldier: the body parts of `gostek-gfx/` on the skeleton of the game's animations (`anims/*.poa`), the legs and the body chosen from the keys of every tick as the game chooses them (Control.pas: rolls, back flips with the jet key, jumps, crouching with the body aiming, lying down and getting up, the jets' fuel of the map), the arms and the head toward the aim, behind the front polygons; the burning jets show the feet with flames and throw smoke and sparks as the game does (`sparks-gfx/`). The sceneries are drawn on their three levels (`scenery-gfx/`): behind the soldiers, before them, before the polygons. **Types** colours the polygons that do something (ice aqua, deadly red, bouncy pink, team-only in the team's colour, ...), **Edges** draws the sides of every polygon, **Scenery** hides or shows the sceneries. Without the files (or without WebGL) the walls the server sent to the database are drawn flat, as before. The files are read only from those folders' `maps`, `textures`, `textures/edges`, `scenery-gfx`, `gostek-gfx`, `anims`, `sparks-gfx` (`?p=api&f=asset&kind=...&name=...`, a plain file name only).

**Demos** (`?p=demo`): a Soldat 1.7.1 demo (`.sdm`, the server records one per map with `AutoRecord=1` in `server.ini` [GAME], the game with F8) played as the game plays it. `assets/sdm.js` reads it (records of network messages, a tick per record of size 1, zlib, the 16-bit djb2 check of every message), `assets/physics.js` moves every soldier with the game's own physics between the server's messages (a port of Parts.pas, Control.pas, Sprites.pas and NetworkClientSprite.pas: the moves and their forces, the collisions with the polygons, the client's snapshots), and the viewer draws them with the map, the climb's clock of the demo (its big texts) and the soldiers. A visitor opens a file (it stays in the browser); an admin also sees the demos of the folders' `demos/` (served to admins only). The soldiers hold their weapons as the game draws them (the one in the hands from `weapons-gfx` of the game's folder, its clip, the flash of a shot, the other one on the back) and the shots fly (bullets as tracers, grenades, the M79's shells, the LAW's rockets, arrows, thrown knives and the flames, each until a wall stops it); with all the players a click on a name in the corner has the camera follow that one, the whole way is drawn for that one only and the others show their last second; the way of a life starts again at every respawn (also one the demo has no death for, a capture of the climb). A player can be followed alone and **⤓ .sdm** downloads a demo with only that player (the others taken out of the player list and their messages dropped): it plays in the game (Demos menu, or `soldat.exe -demo <name>`).

**The pictures of the maps** (`lib/thumb.php`): every map is drawn small from its file with GD as the game draws it - the background's gradient, the polygons in their vertex colours times the texture (taken at the size each part is drawn at), the sceneries on their levels - framed on the polygons one plays on (not a deadly frame around the map or a big background), drawn bigger and made smaller for smooth sides. A picture is made once for a map, a width (160, 320 or 640) and the map file, and kept in `data_dir/thumbs` of `config.php` (else `data/thumbs` beside the pages, closed to the browser, else the system's temporary folder); `?p=api&f=thumb&map=<name>&w=<width>` serves it (WebP, else PNG), the browser keeps it for good. The first view of a list draws its pictures (a fraction of a second to about two seconds a map).

**The demos of the runs**: with `LinkServerDemos = 1` (and the server's `AutoRecord=1`) the script cuts every run that set a personal best out of the server's demo of its map once the map changed (the server keeps the demo of the map that runs to itself), finds the runner by the run's replay (the same server ticks), writes `RunDemoPath/<run>.sdm` and, with `ReplaysToMySQL`, puts it into `zs_climb_demos`. A run's page then plays its demo with the game's physics (the record's demo beside it, both starting 30 ticks before the first move) and offers it to download (`?p=api&f=demo&run=<n>&dl=1`): it plays in the game. Runs without a demo keep their replay as before.

### Finish times on a Climb map

Open the map history and select PURE, SAVE or COOP. The personal-best chart uses the approved PB of each player. The finish-time chart includes repeat finishes, timed finishes by guests and results subsequently rejected. A COOP capture counts once for the squad. The first measurement date and the selected route appear with the sample. If the DLL cannot identify the PMS file, the times are grouped by that map session.

The run page shows each recorded split. It calculates gaps against the WR when the two runs have matching route IDs. New run records store checkpoint positions so a replay can show the original checkpoints after a map edit. A manually selected pair that includes a legacy recording can still play side by side with a notice about the missing route version.

On the map history page, the chart links through its accompanying list to the selected page of approved record improvements of a route (20 per page). Equal times keep the earlier record. Unversioned runs and runs with a mid-run route change have their own lists. On a run page, signed bars show the lead or deficit at each recorded checkpoint and at the finish against the fastest approved run on that version. A missing checkpoint retains its original number.

Set `public_base_url` to the site's public HTTPS directory (including any subdirectory). It is the trusted return address for Steam sign-in. PHP needs HTTPS streams, trusted CA certificates and outbound access to Steam. Players sign in with Steam or enter their in-game name or profile number and password. The website looks for matching profiles across connected servers. Instances using mysql-primary and the shared account directory can use the same registration and password. Run `install.py grants` as documented in `INSTALL.md` when updating. Players can change their rating on the same account and visitors can see the average. Back up `rating-key.php` with the database.

A shared run link includes its time and, when the server's PMS is available, the map thumbnail. Run `php tests/website/translations.php` from the project directory to check the English and Polish keys and formatting arguments.

### Map packages

Open the map list for the server that should receive the package. Drop one ZIP into the upload area or choose it from disk. Put the PMS files under `maps/` and include the maps' required images under `scenery-gfx/`, `textures/` or `textures/edges/` as appropriate. The percentage measures the transfer to the website. After the transfer finishes, the receipt shows the rotation worker's validation result.

The worker checks the package against the selected server. Files already installed can satisfy dependencies. If all submitted files are already installed, or the same changes are pending, the receipt identifies the duplicate. Missing assets or conflicting images must be resolved before installation. In the admin queue, open the thumbnail to inspect the submitted map and expand the file groups for details. An update to an existing PMS requires explicit confirmation and keeps a backup of the map it replaces. The moderator can also add the map to the rotation.

Choose **Remove duplicate** in the admin map list to clear a duplicate submission, including an older pending upload that matches installed files. The rotation worker removes the staged archive, its review manifest and previews no other submission needs. The installed map, rotation order and upload quotas are preserved.

Configure submission access and quotas in the admin map list. Uploads use the CAPTCHA provider and keys configured under login protection. With no provider keys, the form uses a local image challenge generated by PHP GD.

The DLL adds `finish_histogram` to `zs_climb_maps` during its normal schema check and publishes the distribution with the map. The same data is in `climb.json` under each map. Older installations can still show PBs and record history.

### All maps

**Admin → Settings** turns the tab on for each server and says who sees it. It lists every map file of the server's map folders with its picture; a search, the kind, the rotation and the statistics filter it, and the pages have a field for the page number. A map opens in a preview with its heart, its stars, the ZIP of the map and, for an admin or a moderator allowed to, **Add to rotation**. At the bottom of the preview and of the map's page, **Technical details** list the file (size, date, format), its look (texture, background, weather, steps), the polygons by kind, the spawn points, the colliders and the sceneries with their files. A map nobody played yet has a page of its own with the same tiles.

**Downloads.** One map comes as a ZIP with the textures and sceneries it uses. The whole collection is one ZIP without compression, the maps only or with the textures and sceneries; its length is known, so the browser shows the progress and continues a broken download (`Range`, `If-Range`). Beyond 4 GiB or 65 535 files the archive carries the ZIP64 records. The CRC-32 of every file is kept in `data_dir` by its path, size and time, so the archive is prepared once (the button in **Admin → Settings**, or `php tools/thumbs.php --pack`) and later only the changed files are read again. Both downloads stay off until the admin turns them on. The admin sets how many downloads of the archive run at once and how many whole archives go out a day: the limit counts the data sent, so a continued download takes only the part it adds. One network takes at most a quarter of the day (at least 3 archives) and runs one download of the archive at a time, and a client that reads slower than 32 KiB/s for a minute is let go (it can continue). Visitors see the archive once the admin prepared it; when the folders change, the pages read the changed files again in the background (PHP-FPM).

**The archive server.** A download of gigabytes can take hours, which would hold a PHP worker all that time. `tools/pack_server.py` sends the archives instead: a small server of the standard library of Python 3.9+, listening on `127.0.0.1:8093` only, run as a service of the website's user (`tools/zitrostats-pack.service` is an example unit, hardened, with only `data_dir` writable). With `'pack_server' => 'http://127.0.0.1:8093'` in `config.php`, a click on the archive reaches PHP, which checks who may download and the day's limit, then sends the browser to `/transfer/pack` with a link signed for that visitor's network and valid for a day. Apache forwards that path to the archive server (the site's `.htaccess`, `mod_proxy_http`), which checks the signature and the admin's settings, keeps the slots, the daily count and the one download at a time of a network, and sends the files by `sendfile` with `Range` support; a broken download goes on with the same link. The archive server writes the same bytes as PHP would (the website keeps each file's time in the archive's list). Without it PHP sends the archives itself. `install.py web --pack-server` sets it up with a new site.

### Requests and notifications

A signed-in player asks for a map in the rotation (All maps, a map's page, the preview) or for a Climb map to be marked as coop; asking for a map another player asked for supports that request. A moderator decides in **Moderation → Requests** (the coop mark only when the admin allows it), an admin there too or at once from All maps; adding, asking and approving ask for a confirmation first. An approved map goes to the rotation worker as an add, which waits until the game has loaded a previous change; a coop mark goes to the game as a decision of the panel. A rejected map cannot be asked for again for 7 days, and the players see the reason. A request the game could not carry out, or that got no result in 14 days, is marked failed: its players hear of it, and the moderation sees why. Moderators add maps to the rotation and decide its requests unless the admin turns that off; **Admin → Community** has those switches and the limits of a day and of open requests. A map file nobody played yet is known only to those who see All maps.

The players get notifications of the decisions, of their ratings a moderator hid or approved, and of blocks: the menu counts the unread ones, and **Notifications** lists them, deletes them all and lets a player withdraw a request still open. With the notifications turned off the page keeps the player's requests. Without these tables of `tools/community.sql` the website runs without requests and notifications.

## Setting it up

### Several servers on one site

In the admin panel open **Servers**. Enter a positive **ServerID**, the public name and the kind of server: Climb, Mixed (Climb with fights), a game type of Soldat (DM, PM, TM, CTF, RM, INF, HTF) or a mod (TW, TTW, RSCS). Climb and Mixed open the Climb pages; every other kind is a server of fights. The kind names the server on the website; the game server reports the game type of each map itself. You can create the entry before the game server starts. To rename it or change its mode, save the same ID again. The panel stores these entries in `data/servers.json`. Give the web service write access to this directory, or set `server_registry_file` in config.php to a private writable path. For unattended installation, set matching IDs in `servers` and `server_modes` in config.php.

Each game installation publishes to the same MariaDB database using its own unique `[MySQL] ServerID`. For example, reserve 1 for Climb, 2 for RSCS and 3 for CTF. On a remote VPS, use the reachable database host or a private tunnel. Use the game writer credentials on each game server and the website reader credentials on the web host. For independent scores with SQL as the primary store, use `Engine = mysql-primary` and a distinct ServerID for each instance. Use `Engine = mirror` for installations that keep local game data and publish a SQL copy. Several instances using `Engine = mysql` share one set of game statistics, so publishing those same totals for multiple IDs would count them more than once. For Climb enable `[Climb] MySQLTables = 1`, and `ReplaysToMySQL = 1` for web replays.

Visitors select **All servers** for combined statistics or a named server to see its own results. The current DLL publishes a Steam identity for matching profiles even when game-side sharing is disabled. Accounts without a Steam identity stay separate. Places in the profile’s Top 3 section use the same ranking as the game, including shared COOP places and the review status of a provisional time.

For an additional server with its own PMS map versions or full-match recordings, set `server_asset_dirs[ID]` in config.php to a local copy or mount of that installation. Run demos published to SQL already carry their server ID.

1. **The game server** (`scripts/ZitroStats-Core/settings.ini`), then restart the server or `/zs_reload`:

   ```ini
   [MySQL]
   Engine = mirror
   Host = 127.0.0.1
   Port = 3306
   Database = soldat_stats
   User = zitrostats
   Password = ...
   ServerID = 1

   [Climb]
   MySQLTables = 1
   ReplaysToMySQL = 1
   ReviewSource = both     ; web = only the website decides, game = the website cannot decide
   ```

   `Example-configs/website-mirror.ini` sets up the copy (`[MySQL]`); the `[Climb]` keys above come on top. The server makes the tables on its first pass; the walls of every climb map played so far (`nickreg/climb/maps`, `[Climb] JsonExport = 1`) go into `zs_climb_mapgeo` in the first whole pass, the walls of a map played later when it loads. Several game servers can share one database, each with its own `ServerID`.

2. **A database user for the website** with as little as it needs - it reads the tables and inserts decisions, nothing more:

   ```sql
   CREATE USER 'zitroweb'@'localhost' IDENTIFIED BY 'a long password';
   GRANT SELECT ON soldat_stats.zs_players TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_maps TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_times TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_runs TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_replays TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_mapgeo TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_climb_demos TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_player_map_stats TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_maps TO 'zitroweb'@'localhost';
   GRANT SELECT ON soldat_stats.zs_server TO 'zitroweb'@'localhost';
   GRANT SELECT, INSERT ON soldat_stats.zs_climb_decisions TO 'zitroweb'@'localhost';
   ```

   (The tables must exist before a `GRANT` on them: run the game server with the copy on once first.)

3. **The files**: copy this `website` folder to the web server and `config.sample.php` to `config.php`; fill in the database, the servers (`ServerID => name`) and the language. Only `index.php` and `assets/` are for the browser: `.htaccess` closes the rest on Apache, where the site's `<Directory>` must allow it (`AllowOverride All`, or at least `AllowOverride FileInfo Indexes Options`: Debian's default `None` ignores the file and leaves `lib/`, `tools/` and `data/` open); on nginx:

   ```nginx
   location ~ ^/(lib|pages|tools|data)/ { return 404; }
   location ~ ^/(config|config\.sample|admins)\.php$ { return 404; }
   location = /README.md { return 404; }
   # stylesheets and scripts carry their version in the address (?v=): a year; the font and sprites: a week
   location ~ ^/assets/.*\.(css|js)$ { add_header Cache-Control "public, max-age=31536000, immutable"; gzip on;
     gzip_types text/css application/javascript; }
   location ~ ^/assets/.*\.(woff2|png|webp|svg)$ { add_header Cache-Control "public, max-age=604800"; }
   ```

   Best of all, keep `config.php`, `admins.php` and `data_dir` outside the web root, so a forgotten rule
   cannot expose them.

   `config.php` may also live outside the web root: set the environment variable `ZS_WEB_CONFIG` to its path (e.g. `SetEnv ZS_WEB_CONFIG /etc/zitroweb/config.php` on Apache, `fastcgi_param ZS_WEB_CONFIG ...` on nginx).

4. **The admins**: `php tools/set-admin.php` asks for a name and a password (10 characters at least, not shown while typed) and keeps its hash in `admins.php` next to `config.php` (`--remove <name>` takes an admin out); `php tools/hash-password.php` prints a line for `'admins'` in `config.php` instead. The login is at the bottom of every page.

Demo links of the runs: set `demo_url` to the address the server's `demos` folder is published at (`[Climb] LinkServerDemos`).

## Security

- Every query is a prepared statement; every text on the page is escaped; no inline script (a Content-Security-Policy forbids any).
- The admin's session cookie is `HttpOnly` and `SameSite=Lax` (and `Secure` over HTTPS); every form of the panel carries a token; the password is checked with `password_verify` against the hash of `config.php`; 5 failed logins of one address within 15 minutes lock it for the rest of them. Use HTTPS for the panel.
- An admin session ends after 2 hours without a page and 12 hours after the login; a new password (`tools/set-admin.php`) ends every session of the old one. An unknown admin name or player account takes as long to refuse as a wrong password, so the answer time does not tell which names exist.
- Over HTTPS the site sends `Strict-Transport-Security`; every page also sends `Cross-Origin-Opener-Policy` and a `Permissions-Policy` without camera, microphone or location.
- The website's database user cannot change a record: a decision is a request the game server checks and answers (`refused: ...` when it cannot be done - a run that is no longer waiting, a map that is not there, `ReviewSource = game`).

## Files

| | |
|---|---|
| `index.php` | the one entry: `?p=` names the page |
| `config.sample.php` | the settings (copy to `config.php`) |
| `lib/` | the database, the words of the page (`lang.php`), the admins, the replay decoder (`zrep.php`: the `.zrep` format of the library and its smoothing), the game's files (`assets.php`), the pictures of the maps (`thumb.php`), the figures of the players (`stats.php`), the frame of the page |
| `pages/` | the public pages, the search, the admin panel, the data of the viewer and the pictures (`?p=api&f=replay&run=<n>`, `?p=api&f=geo&map=<name>`, `?p=api&f=asset&kind=<kind>&name=<file>`, `?p=api&f=demo&run=<n>`, `?p=api&f=thumb&map=<name>&w=<width>`) |
| `assets/` | the style, the small script of every page, the replay viewer |
| `tools/hash-password.php` | the password hash of an admin (command line only) |


### Odtworzenia i zgłoszenia runów

Licznik na stronie runa i w tabeli sumuje uruchomienia bota `!replay` oraz odtworzenia w przeglądarce. Pauza, automatyczna pętla bota i sam podgląd strony nie zwiększają licznika. WWW liczy ponowne odtworzenie tego samego runa po 30 minutach. Odtworzenia offline pobranego pliku SDM nie trafiają do serwera. Statystyka rozpoczyna się po aktualizacji.

W panelu **Zgłoszenia** wybierz, czy zgłaszać mogą zalogowani gracze (domyślnie), wszyscy, lub wyłącz funkcję. Formularz znajduje się na stronie pojedynczego runa. Jedno konto lub adres może wysłać trzy zgłoszenia w ciągu pięciu minut. Weryfikacja korzysta z kluczy CAPTCHA ustawionych w ochronie logowania lub lokalnego obrazka PHP GD. Administrator może oddalić, rozpatrzyć i ponownie otworzyć zgłoszenie oraz blokować i odblokowywać zgłaszanie dla konta lub adresu. Blokada dotyczy wyłącznie formularza zgłoszeń.

W panelu **Wygląd** administrator wybiera wspólny kolor akcentu. W **Mapach** pole progu ręcznego pozostaje niezależne od aktualnego zatwierdzonego rekordu i konfiguracji `ReviewImprovePercent`.
