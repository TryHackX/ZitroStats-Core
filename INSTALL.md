# ZitroStats 7.20.0 installation and upgrade guide

The release ZIP contains the Script Core script, the 32-bit Windows DLL, the Linux i386 shared library, the website, the installer and the optional map rotation worker. Extract the ZIP into a staging directory. Keep the staging directory and the game installation outside the website document root.

[Polska instrukcja](INSTALL-PL.md)

## Upgrade from 7.19.0 to 7.20.0

The website, the map rotation worker and the archive server change. The library, `main.pas` and the settings of the game are those of 7.19.0, so the game servers keep running. From 7.18.0 or older, follow the earlier sections first.

1. As the database owner apply the website's SQL again (`install.py database --db-setup existing --role web`, or `tools/community.sql` by hand): it adds `zs_web_lists.official`, the mark of a list of the server. Without it the website works, only the mark is missing.
2. Replace the website files as in [Updating just the website](#updating-just-the-website). Restart the mail worker (`zitrostats-mail`), the AntiFake worker (`zitrostats-antifake`) and the archive server (`zitrostats-pack`), as far as you use them: the archive server of an older release refuses the archive of the rotation. Reload PHP-FPM.
3. Only then replace `tools/map_rotation.py` and `tools/map_assets.py` and restart the map rotation workers. Where the website sees the game folder (`asset_dirs`, `server_asset_dirs`), add `--no-archive` to the command of the worker ([example](#map-rotation-and-map-packages)): it then removes `rotation.zip`, which can take hundreds of megabytes and is written again at every start of the game, and the website makes the archive while it is sent.
4. Open **Map rotation** once. The website reads the files of the maps for the first time in the background and says how far it is; after that the ZIP is ready.
5. Only when your game servers run AntiFake and the website has no AntiFake panel: set `'privacy_antifake' => true` in `config.php`, so that the page **Privacy policy** goes on telling what AntiFake keeps.

**The menu.** It is short now: **Home**, **Maps**, **Runs**, **Rankings** and **Server**, each with its pages in a list. **Admin → Site features → Menu of the website** brings the full menu back; the choice counts for everybody, for the panel, the phone and the account too. Some pages have a new name or a new place:

| Before | Now |
|---|---|
| All maps | **Maps → Map archive** |
| Climbers, Players, Weapons, Seasons | **Rankings** |
| Demos | **Server → Demo player** |
| Start here, Last fights, Last visitors (links on other pages) | **Server** |
| Panel: Settings | **Admin → Site features** (group Website) |
| Panel: Maps, History | **Admin → Climb maps**, **Admin → Decision history** (group Game) |
| Panel, group AntiFake: Settings, System | **Admin → AntiFake settings**, **Admin → AntiFake system** |
| Moderation (icon in the header) | for an admin **Admin → Moderation** (group To do); a moderator keeps the icon |
| Player account, page Privacy: the choice of notifications and e-mails | **Player account → Notifications and e-mail** |
| Privacy (footer) | **Privacy policy** |

**What changes for players.** The card **Now on the server** shows the map, the players and the chat side by side; a click on the picture opens a quick look at the map. A list of maps can be made by pasting the names or from a text file, and every server shows its current map list, always up to date, as ZIP and TXT. "Your time was beaten" comes only for runs made after your own, many at once as one message.

**What changes for admins.** Map packages can be approved one right after another, and the page shows the answer of the game by itself. The reason of a decision always reaches the author. **System status** links every queue to the page where the things wait. A public list can be made one of the server's (**Make it the server's list** on its page), and a line of the game chat can be taken off the website.

## Upgrade from 7.18.0 to 7.19.0

The game library, `main.pas`, the website and two of the server's tools change (the console shows `[ZitroStats] 7.19.0 started`). The script API stays 30, there are no new tables or columns, and an old `settings.ini` works as it is. From 7.17.2 or older, follow the earlier sections first.

1. Stop the game server. Replace `main.pas` and the library (`zitrostats_dll.dll` on Windows, `zitrostats_dll.so` on Linux) from the same release, delete `main.psb` if there is one, start the server and check the line `[ZitroStats] 7.19.0 started` (a `WARNING: the library` line means the two come from different releases).
2. Replace the website files as in [Updating just the website](#updating-just-the-website). Restart the mail worker (`zitrostats-mail`) and the AntiFake worker (`zitrostats-antifake`), which load the website's code, and reload PHP-FPM. Signing in lasts a day now: set `session.gc_maxlifetime = 86400` in `php.ini` too, or give the website a `session.save_path` of its own, because Debian empties the default folder by the value in `php.ini`.
3. If you use them, replace `tools/server_monitor.py` and `tools/climb_wr_webhook.py`; the unit of the monitor needs `TimeoutStartSec=240`.
4. With `Engine = mysql-primary` make a new backup (`/zs_backup`): the ones made by older releases may lack what changed while they were written.
5. If you like, add `ReplayKeepDays` to `[Climb]` (0-3650 days, 0 = always, the default): once a day the replays and the cut demos of older runs go, except the best times, the records of a map, runs that wait for a check and rejected runs.

**What changes for players.** The replay of every finished Climb run is kept, so when a better run is rejected the one before it is there again. Who is on the server reads what became of their run, with the reason and the time that counts now, and after a slower finish the place they keep. When the account is still held by a lost connection, the statistics start by themselves a few seconds after it is gone. In survival rounds without teams the last one standing wins also when the others left. The live chat of the website keeps its last lines over map changes and restarts, for seven days at most.

**What changes for admins.** `/climb_delrun <run>` and `/climb_cp clear` show first what would go and act with `yes` at the end. `/climb_type`, `/climb_tier`, `/climb_ranked` and `/climb_mintime` take the whole name of a map only. `/climb_ghost` says what the ghost waits for. The daily report names a group of accounts once and not every day; the first report after the update lists the groups it had left out until now. **Admin → Server data → Merge accounts** shows both accounts before anything is merged. The files of `Example-configs/` hold only what a kind of server needs: write their lines into your `settings.ini` instead of replacing it.

## Upgrade from 7.17.2 to 7.18.0

The game library, `main.pas`, the website and the map rotation worker change (the console shows `[ZitroStats] 7.18.0 started`). The script API stays 30, the website gets one new column, and an old `settings.ini` works as it is. From 7.17.0 and 7.17.1 the steps are the same; from 7.16.1 or older, follow the earlier sections first.

1. Stop the game server. Replace `main.pas` and the library (`zitrostats_dll.dll` on Windows, `zitrostats_dll.so` on Linux) from the same release, delete `main.psb` if there is one, start the server and check the line `[ZitroStats] 7.18.0 started` (a `WARNING: the library` line means the two come from different releases).
2. As the database owner apply the website's SQL again (`install.py database --db-setup existing --role web`, or `tools/community.sql` by hand): it adds `zs_web_uploads.hidden`, so that members can take refused map packages off their own list.
3. Replace the website files as in [Updating just the website](#updating-just-the-website); `robots.txt`, `assets/icon.svg` and `pages/start.php` are new. Reload PHP-FPM.
4. Replace `tools/map_rotation.py` and `tools/map_assets.py` of each rotation worker, add `LimitAS=640M`, `MemoryMax=768M` and `MemorySwapMax=0` to the `[Service]` part of its unit ([example](#map-rotation-and-map-packages)), run `systemctl daemon-reload` and restart the workers.
5. Go through [First settings in the panel](#first-settings-in-the-panel): the address for the players, the easy maps of the page **Start here**, the language, and the robots of a website in a subfolder.
6. If you like, add the new keys to `settings.ini`. All of them may stay out:

| Section | Key | Default | What it does |
| :--- | :--- | :--- | :--- |
| `[Climb]` | `WelcomeMaps` | empty (off) | easy maps, separated by commas or spaces: while nobody plays, the server waits on one of them |
| `[Climb]` | `WelcomeAfterMinutes` | `5` | after so many minutes without a player in a team (0 = off) |
| `[Messages]` | `StarterMapsUrl` | empty | an address with a ZIP of maps to begin with, shown to a player whose game dropped out to fetch a map |
| `[General]` | `ShortVisitDays` | `0` (off) | `short-visits.log` keeps a line for every visit shorter than 3 minutes for so many days |
| `[Webhook]` | `Events` with `players` | off | a message when somebody plays on a server on which nobody was before; with `PlayersAfterSeconds`, `PlayersPauseMinutes`, `PlayersIgnore`, `PlayersNames` and `ServerAddress` |

**What changes for players.** A Climb run starts with the first key: standing at the start costs no time, the fall from the start still counts, and old records stay as they are. The first run after a map change and after joining starts at the right place and is timed. New climbers keep their account when they leave after a few attempts. `!topdayby`, `!topweekby`, `!topmonthby` and `!topseasonby` rank a period by chosen metrics. `!zitro` shows topics, `!zitro map` finds the commands about maps, `!zitro all` goes through all of them page by page. The only player on a map can stay after a finish: R before the map changes. The website opens in the language of the browser and has a page for people who are new.

**What changes for admins.** `!mode` alone no longer ends a run or removes saves. `!climbtop` takes a mode, a page and a player. A map package that is packed in an unusual way is refused at once with the reason, and one that stops the check twice is refused for good. On Linux a database that goes away in the middle of a step no longer stops the game server.

## Upgrade from 7.17.1 to 7.17.2

The website and the map rotation worker change; the game library and `main.pas` stay 7.17.0 (the console keeps showing `[ZitroStats] 7.17.0 started`), no SQL, the database and `settings.ini` stay as they are. From 7.17.0, follow the next section first.

1. Replace `tools/map_rotation.py` of each rotation worker (`tools/map_assets.py` and `tools/map_share.py` are the same as in 7.17.1) and restart the workers.
2. Replace the website files as in [Updating just the website](#updating-just-the-website); `website/lib/lang_7172.php` and `tests/website/map_check_7172.php` are new. Reload PHP-FPM.

**What changes.** A map whose package lacks a file the map uses (a texture, an edge or a scenery image the server does not have either) no longer gets the package refused: the package waits for a decision, the map's card lists the missing files, and a moderator can choose the map for the rotation or its files only and confirm **Install the chosen maps without their missing files**; the map goes in without them, also on the other servers ticked for the package (a file that conflicts with an installed one still keeps a map out). The preview of a map under review draws the default texture of the game (`textures/default.bmp` and `textures/edges/default.bmp` of the server) in place of a missing texture or edge. The list of the Climb maps has a column **Last finish**: the date and time of the newest run of the map by anyone (PURE, SAVE and coop; every run of a logged-in player except rejected ones), sortable. A package a 7.17.1 worker refused for missing files lost its ZIP with the refusal: it has to be sent again.

## Upgrade from 7.17.0 to 7.17.1

The website and the map rotation worker change; the game library and `main.pas` stay 7.17.0 (the console keeps showing `[ZitroStats] 7.17.0 started`), no SQL, the database and `settings.ini` stay as they are.

1. Replace `tools/map_rotation.py` and `tools/map_assets.py` of each rotation worker (with `tools/map_share.py`, unchanged) and restart the workers.
2. Replace the website files as in [Updating just the website](#updating-just-the-website); `tests/website/map_check_7171.php` is new. Reload PHP-FPM.

**What changes.** A map package made by Map Packer (`Soldat_MapPack.zip`) or zipped with its own folder goes through: folders count in any letter case and inside a folder of the pack (`Soldat_MapPack/Maps/X.PMS` goes to `maps/X.pms`), a map's extension becomes `.pms`, and files that are no map and no game image (README, the packer's lists, a `missing/` report) are left out and listed instead of refusing the package. Bytes after a map's waypoints, which the game never reads, no longer refuse it: they are cut when the map is installed. A package the check refuses names the file the reason comes from (in Polish on a Polish page), carries the names of the maps it holds and can be removed with **Remove from the list**; it leaves the list by itself after a week. Every package keeps its own number, so many packages named `Soldat_MapPack.zip` never mix.

## Upgrade from 7.16.1 to 7.17.0

The game library, `main.pas` and the website change (the console shows `[ZitroStats] 7.17.0 started`); the script API stays 30, no SQL, the database and `settings.ini` stay as they are. From 7.15.1 or 7.16.0 the steps are the same; from 7.15.0 or older, follow the earlier sections first.

1. Stop the game server, replace `main.pas` and the library (`zitrostats_dll.dll` on Windows, `zitrostats_dll.so` on Linux) from the same release, start it and check the line `[ZitroStats] 7.17.0 started` (a `WARNING: the library` line means the two come from different releases).
2. Replace the website files as in [Updating just the website](#updating-just-the-website); `tests/website/tele_boost_7170.php` is new. Reload PHP-FPM.

Upgrade the game first: a library older than 7.17.0 refuses a whole set that has a boost zone with a way, so give boost zones a way only once every Climb server runs 7.17.0.

**What changes.** Each part of a boost zone may work one way only: across **both ways**, **left only** or **right only**, up and down **both ways**, **up only** or **down only**. A part set to one way is multiplied only when the player goes that way (0.5 px/tick or more); otherwise it stays as it is, so a zone with **up only** strengthens a jump without pushing a fall down. Nothing happens when no part changes. `!tplist` and `/showtele` add `<`, `>`, `^` or `v` to the `B`; the editor's card and the map viewer show an arrow.

## Upgrade from 7.16.0 to 7.16.1

Only the game library and `main.pas` change (the console shows `[ZitroStats] 7.16.1 started`); the website stays 7.16.0, the script API stays 30, no SQL. Stop the game server, replace `main.pas` and the library from the same release, start it.

**What changes.** A boost zone confirms its event along the way of the speed it gave (7.16.0 took the angle of a launch pad, 0 degrees, to the right): a boost the player's lag swallowed is sent again like a launch pad's, also to the left and upwards, and a slow boost upwards is not sent again because the gravity slows it down.

## Upgrade from 7.15.1 to 7.16.0

The game library, `main.pas` and the website change (the console shows `[ZitroStats] 7.16.0 started`); the script API stays 30, the database and `settings.ini` stay as they are. The map rotation workers stay as in 7.13.0 and AntiFake stays 2.3.0. From 7.15.0, follow **Upgrade from 7.15.0 to 7.15.1** first (its SQL); from 7.13.0 or 7.14.0, the upgrade to 7.15.0 before that.

1. Stop the game server, replace `main.pas` and the library (`zitrostats_dll.dll` on Windows, `zitrostats_dll.so` on Linux) from the same release, start it and check the line `[ZitroStats] 7.16.0 started` (a `WARNING: the library` line means the two come from different releases).
2. Replace the website files as in [Updating just the website](#updating-just-the-website); `tests/website/tele_boost_7160.php` is new. Reload PHP-FPM.

Upgrade the game first: a library older than 7.16.0 refuses a whole set that has a boost zone, so publish boost zones only once every Climb server runs 7.16.0.

**What changes.** Boost zones on Climb maps. The teleport editor has **+ Boost**: a pad of the mode **boost** that multiplies the whole speed of a player who enters it, whichever way they fly - across by one multiplier and up and down by another (x0.0-x4.0 each; x1.0 keeps that part, below x1.0 slows it down) - once on entry or with the tele key, with the flag rule and the protection of every pad and held to 11 px/tick on an axis like them. A player who hardly moves (under 0.5 px/tick) gets nothing. `!tplist` lists a boost zone with `B` in place of the angle (`x1.5/1.2` when its multipliers differ), `/showtele` and the map's viewer mark it `boost`, and its event in a run counts as an official jump like a pad's.

## Upgrade from 7.15.0 to 7.15.1

Only the website changes (`ZS_WEB_VERSION` in `lib/bootstrap.php` is `7.15.1`); the game library, `main.pas` and the map rotation workers stay as in 7.15.0.

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `tests/website/comments_links_7151.php` is new.
2. As the database owner apply the website's SQL again (`install.py database --db-setup existing --role web`, or `tools/community.sql` by hand): it adds `zs_web_comments.link_check`. Until then the website shows nothing of the new check.
3. Restart the mail worker (`zitrostats-mail`) and the AntiFake worker (`zitrostats-antifake`), which load the website's code, and reload PHP-FPM.

**What changes.** The moderation icon of the menu counts every queue that waits for a decision: the ratings the detection held (Suspicious), the requests, the reports of comments and messages, the runs while the moderators decide them (`mod_runs`) and the comments with links to other sites; a click opens the first queue with something in it. A comment with a link to another site (what the editor draws as a link, not one to the site's own address) shows at once and waits for a look: **Moderation → Comments → With links** lists such comments, the waiting ones first, each with **Link is fine**; approving or removing the comment counts as a look too. An author's edit that adds an address waits again; the comments of a moderator need no look. Admin → Community → Comments turns the check off (`cmt_link_check`). The comments held by the pre-moderation stay counted in the moderation's menu only.

## Upgrade from 7.13.0 or 7.14.0 to 7.15.0

The library, `main.pas` and the website change (the console shows `[ZitroStats] 7.15.0 started`); the script API stays 30. From 7.13.0 this includes the changes of 7.14.0 (below), which needed no change of the database. The map rotation workers and the archive server stay as in 7.13.0; AntiFake 2.3.0 is a release of its own and works with 7.14.0 and 7.15.0 alike.

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `lib/lang_7150.php` is new. A run's page shows its progress against the best it beat (by checkpoints, or by five parts of the way on a map without them), the own times of a map and a player's runs show the typical time (the median of the last 10 approved finishes), the heat of a map uses one scale with its busiest squares numbered, a map with the fight log shows the distances and the zones of the last hit of its fights, the AntiFake activity shows the returns of new accounts and whether more or longer visits made the time, the overview groups small countries, My data of AntiFake starts with My week, and Admin → System status has a preview of the limits.
2. As the database owner apply the website's SQL again (`install.py database --db-setup existing --role web`, or `tools/community.sql` by hand): it adds `zs_web_members.af_week`, the choice of My week in Privacy. Until then My week shows the last 7 days and Privacy has no choice of it.
3. From 7.13.0 only: restart the AntiFake index worker (`systemctl restart zitrostats-antifake`), as for 7.14.0.
4. Stop the game server, replace `zitrostats_dll.dll` or `zitrostats_dll.so` and `main.pas` together, and start it. With `[MySQL]` on, the first copy to the website adds four columns to `zs_climb_runs` (`prev_run`, `prev_best`, `prev_splits`, `auto_splits`) the way earlier versions added theirs. A run keeps its progress from the next personal best on; runs saved before have none. New commands: `!mytimes recent [save|coop]`, `/zs_mirror`, `/zs_matrixpreview [days] [map days]`.

## Upgrade from 7.13.0 to 7.14.0

The library, `main.pas` and the website change (the console shows `[ZitroStats] 7.14.0 started`); the database does not (no new tables or columns) and the script API stays 30. The map rotation workers, the archive server and AntiFake stay as in 7.13.0.

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `lib/lang_7140.php` and `pages/system.php` are new. Admin → System status shows on one page the fight log, AntiFake (servers and archive), the decisions the game took, the queues, the replays and demos of the runs, the mail and the shared map files. Admin → Climb maps lists the difficulty the game suggests (players and attempts as thresholds) with "Apply selected"; the record history of a map says how long each record stood.
2. Restart the AntiFake index worker (`systemctl restart zitrostats-antifake`): after a change of the link rules the panel says the pairs are being worked out again until the worker has done it.
3. Stop the game server, replace `zitrostats_dll.dll` or `zitrostats_dll.so` and `main.pas` together, and start it. New commands: `!mapinfo attempts`, `!routeinfo`, `!coopme <run> <run>`, `!session rate`, `/climb_pending age`, `/zs_perf delta`, `/zs_backups plan` and `/zs_fightbudget`. On the first day of a month the new season starts before the daily balance, and the balance never takes the points of a season below 0; a rejected or deleted run takes "Record Breaker" back when the player has no other approved record.

## Upgrade from 7.12.4 to 7.13.0

The library, `main.pas`, the website and the installer change (the console shows `[ZitroStats] 7.13.0 started`); the website's database gets the table `zs_web_tele_sets` and the website's account a grant on it. The map rotation workers and the archive server stay as in 7.12.3.

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `lib/tele.php`, `lib/lang_7130.php`, `pages/tele.php`, `assets/tele-editor.js` and `tools/tele.sql` are new. Until steps 2 and 3 are done the website shows nothing of the teleports.
2. As the database owner apply the website's SQL and grants again (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). `tools/tele.sql` creates `zs_web_tele_sets` (the versions of the objects of each map), adds `payload` to `zs_climb_decisions` when it is missing and the kinds `tele` and `telefix` to `zs_web_requests.kind` (an `ALTER TABLE`, which needs the owner); the website's account gets `SELECT`, `INSERT`, `UPDATE` and `DELETE` on `zs_web_tele_sets`. The file may run again.
3. Stop every game of the site - Climb and the others - while it has no players, run `upgrade-game` (by hand: replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the library and `main.pas` only work together (script API 30). The first start of a Climb server adds, with the game's account, `tele_set` and `tele_state` to `zs_climb_maps`, `teles`, `pads`, `tele_set` and `tele_events` to `zs_climb_runs` and `payload` to `zs_climb_decisions` when step 2 did not.
4. Restart the mail worker (`zitrostats-mail`) and the AntiFake worker (`zitrostats-antifake`), which load the website's code, and reload PHP-FPM.
5. The new keys of `[Climb]` may stay out of `settings.ini`: the defaults below apply (`settings.example.ini` describes them). The teleports need `[Bridges] MemoryReads = 1`, the default.

| Key | Default | Range | What it does |
|---|---|---|---|
| `Tele` | `1` | `0`-`1` | the teleports and launch pads of the maps |
| `TeleKey` | `changeweapon` | `throw`, `changeweapon`, `flagthrow` | the key of the objects set off by a key; not the same as `SaveKey` |
| `TeleWindowTicks` | `30` | 5-120 | the least wait for the confirmation of a move |
| `TeleRetryTicks` | `8` | 2-40 | the ticks (and the player's ping) after which a player still at the source gets the move again |
| `TeleRetries` | `2` | 0-2 | how many times at most |
| `TeleConfirmTicks` | `3` | 1-20 | the ticks near the exit that confirm a move |
| `TeleTolerance` | `16` | 4-64 | the pixels that still count as there |
| `TeleTextLayer` | `40` | 1-254 | the first WorldText layer of `!showtele` |
| `TeleTextLayers` | `156` | 2-156 | how many layers it uses, two a point - its dot and its words (40-195 by default: 78 points at once, the nearest ones when a map has more); other scripts may use layers too |
| `TeleCmdSeconds` | `5` | 0-60 | the wait between two `!showtele` or `!tplist` of a player |

**What changes.** Teleports and launch pads on Climb maps. An admin draws them on the map's page (**Edit teleports**): a tunnel goes from its entry (a circle, a square, a rectangle or a polygon) to its exit, one way or both ways (`A1`/`A2`), keeping the speed or multiplying it (0-4); a launch pad sets a speed along its angle (0.5-11 pixels a tick) or multiplies it (0-4). Each object works on entering or with `TeleKey`, for every player, the flagger only or only without the flag, and has its **protection after leaving** (0-5 s, 1 s by default): it works again for a player once he left its shape and that many seconds passed; landing in the other end of a two-way tunnel counts as being in it. Members of the website propose a set or a fix (**Propose teleports**, **Propose a fix**; one daily limit for both, set in **Admin → Community**); the admin opens the request in the editor and publishes it - with a reset of the map's records and a new minimum time if wanted - or rejects it with a reason. The game gets a published version as the decision `tele_set` (the objects in `payload`; `tele_off` switches them off), keeps it in `climb-teles.txt` of `DataPath` and carries the moves out in `main.pas` with `Move` and `SetVelocity`: it waits for the confirmation as long as the player's ping needs and repeats a move that did not arrive; a confirmed move is no jump for `MaxStepPixels`. `!showtele` shows a player the objects for 30 s and `!tplist` their places; `/tele_off`, `/tele_on` and `/tele_reload` are for admins. The website draws the objects in the map's view, the replays and the live map (with their settings in a hint), marks the moves on a replay's time line, marks the maps with objects (the filter **Tele** of the lists) and the runs made with another version, and counts the moves of each game in **Admin → Server data**.

## Upgrade from 7.12.3 to 7.12.4

Only the website changes. The library, `main.pas`, the map rotation workers, the database and its grants and the settings of the game stay as in 7.12.3 (the console still shows `[ZitroStats] 7.12.3 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `lib/lang_7124.php` is new. There is no SQL to run and there are no new grants to apply.
2. Restart the AntiFake worker (`zitrostats-antifake`), which runs the new job of the archive, and reload PHP-FPM. The game servers need no restart.

**What changes.** The switch **Times in seconds** sits in the title row of a page, at the right of the title (under it on a phone), with its stopwatch and its words at every width; the buttons beside the titles of the other pages (run management, rotation history, the registry, moderation, fights, the AntiFake panel) share that row. In **Admin → Mail** the test address and its button are one row of one height, with an example address. The map list uses the search of the other lists, and the cards of the Climb players start at the left like the other card lists. On a map's page every row of the PURE and SAVE board has a button that opens all the runs of that player on the map in a window: the board's mode by default or every mode (with the COOP runs of the teams the player was in), every state by default (rejected runs with their badge), the fastest, the newest or by number, 25 a page, the player's PB and the gap to it, a link to the replay. The address gets `&runs=<account>`: Back closes the window, Forward opens it again, a shared address opens the page with the window, and without JavaScript the link shows the list in the board. In the AntiFake panel the warning about accounts whose history was cut before the archive began has the button **Accept the known gaps** (it asks the admin's password again); the warning stays away until a new gap is found, and **AntiFake system → Index** shows who accepted them and when, with **Undo**.

## Upgrade from 7.12.2 to 7.12.3

The library, `main.pas`, the website and the tools change (the console shows `[ZitroStats] 7.12.3 started`). The database and its grants stay as in 7.12.0.

1. Stop each game while it has no players (or at a restart), run `upgrade-game` (by hand: replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the library and `main.pas` only work together.
2. Replace the website files as in [Updating just the website](#updating-just-the-website); `lib/lang_7123.php` is new. There is no SQL to run and there are no new grants to apply.
3. Restart the AntiFake worker (`zitrostats-antifake`), the mail worker (`zitrostats-mail`), the map rotation workers and the archive server (`zitrostats-pack`), and reload PHP-FPM.

**What changes.** The fixes of an audit of the whole code. A retention limit that is wrong, empty or out of its range (`[FightLog] KeepDays` and `MaxSizeMB`, an unknown key of `[FightLog]`, `BackupKeep`, `BackupDays`, `MatrixPruneDays`, `MatrixMapPruneDays`, `[Climb] DemoKeepDays`) no longer falls back to a bound: nothing is trimmed until it is fixed, the console names the key and `/zs_status` shows the pause. `/zs_reload` keeps the previous valid limits and refuses a change of `[MySQL] ServerID`, `Host`, `Port` or `Database`, which needs a restart (the user and the password may change). AntiFake 2.2.1 is recommended; its new `antifake.pas` needs its new library, so replace the two together.

## Upgrade from 7.12.1 to 7.12.2

Only the website changes. The library, `main.pas`, the map rotation worker, the AntiFake worker and its settings, the database and the settings of the game stay as in 7.12.0 (the console still shows `[ZitroStats] 7.12.0 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website); `pages/my-requests.php` and `lib/lang_7122.php` are new. There is no SQL to run and there are no new grants to apply; the map rotation worker and the AntiFake worker (`zitrostats-antifake`) need no restart.

**What changes.** The column **Last record** of the Climb maps goes by the record an admin chooses in **Admin → Site features → Times**: PURE, or SAVE when the map has no PURE record (the default); PURE only; SAVE only; SAVE, or PURE when the map has no SAVE record; the newer of the two (as in 7.12.1); or the better time of the two, PURE on equal times - the only choice that compares the times. The date has PURE or SAVE beside it, the default order follows the choice, and maps without that record stay last. A member's requests of maps leave the page of notifications for their own page, **My requests**, beside Notifications in the account's menu: every request the account sent or supports, the newest first, in every state, 20 a page, with a filter of the state; an open one can be withdrawn, a decided one stays as history (the 7.12.1 buttons **Remove** and **Remove the decided ones** are gone). The notification of a decision leads there and can be deleted like any other. The marks those buttons wrote (rows of `zs_web_notifications` of the kind `req_hide`) are left out of the notifications at once and removed by the website's hourly clean-up. In the AntiFake panel the lists of **Multikonta** sit in a card like the other lists, a tinted row keeps 8 px between its tint and its text, and the dates of the lists no longer break inside.

## Upgrade from 7.12.0 to 7.12.1

Only the website changes. The library, `main.pas`, the map rotation worker, the AntiFake worker and its settings, the database and the settings of the game stay as in 7.12.0 (the console still shows `[ZitroStats] 7.12.0 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website). There is no SQL to run and there are no new grants to apply; the map rotation worker and the AntiFake worker (`zitrostats-antifake`) need no restart.

**What changes.** Map packages of servers with shared map files (**Admin → Servers → Map files**): the page of every shared server and the view of all servers take a package. It goes for review to the lead of the shared servers (the lowest ID, which holds every file), and the lead's upload policy decides who may send one; a view of several servers whose packages go to different servers asks where to send it. When the lead approves a package, the other shared servers are ticked already and get its maps as hard links to the lead's files. The upload policy and the map submissions of another shared server say so and link to the lead's. The list of Climb maps shows when each map's last record was set (the newer of PURE and SAVE) and lists the newest first by default; every other order stays. Each notification can be deleted on its own, and a decided request (approved, rejected or failed) can be removed from **Your requests**, one or all of them; the support it counted stays. **My AntiFake data** says when the answer was made and until when it is kept, can be asked for again within the 3 requests an hour (it says how many are left, or when the next one is possible), and shows the names and the visits of an account in pages. In the AntiFake panel the search of **Settings** keeps its distance from the card below it; **Multi-accounts → Worth a look** names the three numbers of **Days** (both · A · B), says that the date under them is the first day of the pair's window (not of the archive), and shows the last plays of A and B as days with the time in a tooltip; **AntiFake system → Journal** shows the switches of the site and the players' requests for their own data in words.

## Upgrade from 7.11.0 to 7.12.0

The library, `main.pas`, the website and the installer change; the settings of the game get the section `[FightLog]` (off by default). The map rotation worker stays as in 7.11.0.

1. Replace the website files as in [Updating just the website](#updating-just-the-website). The website shows the fight log only where a game made its tables and its own account may read them, so it can go first.
2. Stop each game, run `upgrade-game` (by hand: replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.12.0 started`. Nothing else changes until the fight log is switched on.
3. To keep the fights of a server for the website, add `[FightLog]` to its `settings.ini` as in `settings.example.ini`: `Enabled = 1`, `KeepDays` (1-365, default 90), `MaxSizeMB` (64-16384, default 256), `TeamKills` and `OnlyCounted`, and restart that game. It needs the copy to SQL (`[MySQL] Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`); on a `[Climb]` server with `CountCombatStats = 0` it stays off and the console says why. The first pass of the copy creates `zs_fights`, `zs_fight_state` and `zs_fight_accounts` with the game's account, which has the rights for it already (`CREATE`, `ALTER`, `INDEX`, `DELETE`).
4. Plan the disk: the log stays under `MaxSizeMB`, its indexes and the free space of the table included (the oldest fights go when the size it counts reaches 70% of it). A smaller `MaxSizeMB` or `KeepDays` deletes the oldest fights for good at the next pass, so make a fresh dump of the website's database before lowering them. The file of the table does not shrink by itself: the space of deleted fights is used by the next ones (`OPTIMIZE TABLE zs_fights`, by hand, gives it back and needs as much free disk as the table takes).
5. After the first pass with the log on, apply the website grants again as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`): the website's account gets `SELECT` on `zs_fights`, `zs_fight_state` and `zs_fight_accounts` and nothing else on them. The grants cover only the tables that exist, so a run before that pass gives nothing, and until then the website shows no fight log.
6. Backups: a dump of the website's database may leave out the rows of `zs_fights` (`mariadb-dump --ignore-table=<database>.zs_fights <database>`, then `mariadb-dump --no-data <database> zs_fights` into the same file for its empty table); `zs_fight_state` and `zs_fight_accounts` are small and go whole. Restored from such a dump, the log starts again from zero: the library sees the empty table and counts it anew, and the numbers of the fights go on. A restore of a backup of the statistics (`/zs_restore`) does not undo what the log already did to its fights: the fights deleted by a reset of all players or of the server stay deleted, and merged or reset accounts keep what they got.

**What changes.** With `[FightLog] Enabled = 1` every death of a player by a player - by an enemy, by a teammate (`TeamKills = 1`) or by a killer who left, when the hit tells who he was - goes to the website's database with what `!lastfight` shows of it: the hits both ways with their zone, distance, flight and dodge estimate, the kills and notes, the assists, the bots that took part and the points; deaths by a bot, by the world or by the player himself are not logged. A record is written when it closes (after `[LastFight] AfterSeconds`, at the respawn, when the player leaves, when the server's tick counter starts again, at the stop); the game thread never waits for the database: the copy to SQL writes up to 200 fights a pass and, while the database is away, keeps up to 2000 waiting (past that the oldest is counted as lost). With `Engine = mysql` a fight waits up to 10 minutes for a new account's number from the shared database. Merges of accounts and resets of a player, of all players or of the server reach the fights already written, in portions, also across a restart. `/zs_status` shows the fights of the log, its size, the oldest and the lost ones. `!lastfight` and the lines after a death are as before; with `[LastFight] Enabled = 0` the deaths are still recorded for the log. `!fixflag` and `!fixflags` are two more names of `!resflag`: the same vote, the same switch (`[MapVote] FlagResetCommand`) and rules; `!zitro` lists them beside it on Capture the Flag and Infiltration maps.

**On the website.** Where a server keeps its fights, its page has the card **Last fights** and the list of them (`?p=fights`): newest first, 30 a page, without the team kills unless asked, filtered by weapon. The page of a fight (`?p=fight&id=N`) shows what `!lastfight` shows in the game: the victim, the killer, the weapon, the zone, the distance, the flight of the bullet and the dodge, the points, the assists and the life, then the hits second by second both ways with their zones, damage, health, distance, flight, speed and dodge, the kills and the notes of the HUD, and who hit the victim and whom the victim hit. A player's profile has the card **Fights** (his deaths and his kills, by opponent and weapon). A player who hides his statistics or his activity in his privacy is a hidden player in every fight, for everybody, admins included; the page **Privacy policy** says what the log keeps and for how long. **Admin → Server data** shows what the log holds (the fights, the size it counts against `MaxSizeMB`, the oldest, the lost ones), and **Admin → Game settings** has the section `[FightLog]` and warns before a smaller `KeepDays` or `MaxSizeMB` (the oldest fights go for good) and before the log is switched off. The pages send `noindex` and answer an address at most 120 times a minute.

## Upgrade from 7.10.1 to 7.11.0

The website and the installer change. The library, `main.pas`, the map rotation worker and the settings of the game stay as in 7.10.1 (the console still shows `[ZitroStats] 7.9.0 started`).

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). `tools/antifake-site.sql` adds the two tables of **My AntiFake data** to the website's database (`zs_afpub_own_asks`, `zs_afpub_own`); the website's account may insert an ask and read the answers, nothing more; running it again changes nothing.
2. Where AntiFake is connected, apply its grants once more (`install.py antifake`, or the SQL of `install.py antifake-grants`): the worker's account gets its rights on the two new tables. The rights of the panel's account stay as they are.
3. Replace the website files as in [Updating just the website](#updating-just-the-website) and restart the AntiFake worker (`systemctl restart zitrostats-antifake`; with the hourly task of Windows the next run takes the new files).
4. The settings and the decisions of the panel need AntiFake Extended 2.2.0 on the games with `[Website] WebSettings = 1` (settings) and `WebVerdicts = 1` (decisions) in their `settings.ini`, read when the game server starts; without them the panel says why its buttons are off. From 7.11.0 on, the limits of keeping (AntiFake's `Retention`, `Visits` and `Geo` days and counts) are changed in **Admin → AntiFake settings**: before the first shortening make a fresh dump of AntiFake's database.

**What changes.** **Admin → AntiFake settings** changes the settings of AntiFake from the panel through the requests of AntiFake 2.2.0: the seven limits of keeping shared by every server of the database (one value each, which every game server writes into its `settings.ini` at its next exchange; open only while every game server runs 2.2.0, answers and has `WebSettings = 1` in use; a value that keeps less needs "I understand" and says what the archive of the website keeps), the settings of one server or of every server at once, a review step, the password again, a history with each answer of the game server in the language of the page and Undo, the settings the panel does not change (secrets only as set or not), and the retirement of a server that is gone. Every change is a request the game server checks against its own list, ranges and floor; it keeps the old file as a copy and answers. **Multi-accounts** gets the buttons of a decision (same person, family, ignore, clear; no password, journaled, at most 120 an admin an hour), seen in every game server and in the index, and the tab **Groups** (accounts joined by the pairs worth a look). **Activity → Days** can show the chart of one server. **AntiFake system → For players** turns on **My AntiFake data** (off by default): a signed-in player asks, and the background worker prepares for 10 minutes what the game lets the player see about his own accounts linked by Steam, the addresses masked. The public list of last visitors names its servers by the mapping of the panel, the background service's own words in **AntiFake system → Index** are shown in the language of the page, a shorter archive asks its second consent with a reason of its own (what the first clean-up removes), and a checkbox beside a label of two lines keeps its size.

## Upgrade from 7.10.0 to 7.10.1

Only the website changes. The library, `main.pas`, the map rotation worker, the AntiFake worker and its settings, the database and the settings of the game stay as in 7.10.0 (the console still shows `[ZitroStats] 7.9.0 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website). There is no SQL to run and there are no new grants to apply; the AntiFake worker (`zitrostats-antifake`) needs no restart.

**What changes.** The AntiFake pages of the panel. The box of warnings (Overview, System) keeps the same space below it as every other box instead of touching the block under it. Why a server holds the trimming of data is said in the language of the page: AntiFake publishes the reason in English, **AntiFake system → Connection** also shows AntiFake's own words, and a reason the panel does not know is named as such. **Players** gets the column **Computer** beside **Steam**: both masked unless the full view is on, each a button that lists the accounts that used the same Steam account or computer (by POST and a token of the session, never the value in an address; the filters of the list stay; written to the journal like a search by address), and a search of "everything" that finds a computer is journaled as a search by computer. The visits and the last visitors show the computer of each visit, and the list of Players in the full view is written to the journal (**players with full data**). A two-letter country code shows the name of the country in a tooltip, in Polish or English, and the lists of countries in the filters name them.

## Upgrade from 7.9.0 to 7.10.0

The website, the installer and the server monitor change. The library, `main.pas`, the map rotation worker and the settings of the game stay as in 7.9.0 (the console still shows `[ZitroStats] 7.9.0 started`).

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). `tools/antifake-site.sql` creates the public set of AntiFake in the website's database (`zs_afpub_*`, empty until the AntiFake worker fills it) and the website's account gets `SELECT` on it; running it again changes nothing.
2. Replace the website files as in [Updating just the website](#updating-just-the-website). Without AntiFake nothing else changes: the group **AntiFake** of the panel says that AntiFake is not connected.
3. To connect AntiFake Extended (its games on `[MySQL] Engine = mysql`, one shared database), follow [AntiFake in the admin panel](#antifake-in-the-admin-panel): the tables and the three accounts (`install.py antifake`), the panel's file and `antifake_file` in `config.php`, the worker's file and its service. Install 7.10.0 before AntiFake 2.2.0: the panel reads 2.1.1 and 2.2.0 alike, and once AntiFake 2.2.0 has started on the games, run `install.py antifake` (or the SQL of `install.py antifake-grants`) once more, so that the accounts get their rights on the tables 2.2.0 adds (`af_web_*`).
4. `tools/server_monitor.py`, where it runs, also warns when the AntiFake index has not moved for 10 minutes and when the archive of visits is paused; replace the file, its unit stays.

**What changes.** The admin panel gets the group **AntiFake**: an overview; the players, with a search by name, former name, similar name, Steam, computer, address or account number; the card of an account (its names, Steam accounts, computers and addresses with their dates, its visits, a calendar of the days played and the accounts linked to it); the multi-accounts (pairs that share a computer, a Steam account or an address, how their play times and days fit together, candidates by place); the activity (last visits, visitors, days, places) and the system (connection, index, archive, switches, journal). An account has the number the game shows (`/statusa`). Addresses, computers and Steam accounts are masked until an admin asks for the full view with the password again, and every such look, every search by a value and every change of a switch goes to a journal the panel cannot change. The background worker keeps the index of AntiFake's data, a copy of every visit for 12 months (AntiFake keeps the newest 200) and the days of activity for 400 days. The public page **Privacy policy** (`?p=privacy`, linked in the footer) tells the players what is kept, why, for how long and whom to ask; the list **Last visitors** stays off until an admin turns it on in **AntiFake system → For players**, and leaves out the players who hide their activity. Changing the settings of AntiFake and deciding pairs from the panel come in a later version.

## Upgrade from 7.8.1 to 7.9.0

The library, `main.pas` and the website change. The map rotation worker, the database and the settings of the game stay as in 7.8.1.

1. Replace the website files as in [Updating just the website](#updating-just-the-website). There are no new grants to apply.
2. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.9.0 started`. A game with the library of 7.8.1 keeps working with the new website.

**What changes.** On a Climb server that does not count fights (`[Climb] CountCombatStats = 0`) the commands of the points ranking show the climb ranking: `!toppoints`, `!topp`, `!topi`, `!topid`, `!topme`, `!topo` and `!zs_search` the PURE points and places of `!climbtop`; `!rank`, `!status` and the welcome line always the PURE place, with the place in the mode of the map next to it when it has one; `!topday`, `!topweek` and `!topmonth` the climbers of the day, week and month. The commands of fights and of the skill ranking say that the server counts climbing, `/bal`, `/mix` and `/swap` move nobody there and `/move` takes a player only to the spectators or to the climbers' team. Equal climb points are ordered as on the website everywhere (more PURE records first, then the older account, with the places 1, 2, 3), and the list of climbers on the website orders them the same way. `!activity` counts the play time of a Climb server too, and the `!climb` card counts the maps, records and top 3 places as the profile on the website. Answers are clearer on every server: `!topseason` with the number of the running season shows it, a page below 1 is the first page, `!matchup` and `!matrix` show the duels of a weapon against itself, `?` and `~` after a time have a legend, `!topmapsby pure desc` works like `puredesc`, and `!race` and `!trail` without a replay of the record answer in one line. On the website a time shows its seconds in a tooltip after a moment (5:00.322 is 300.322 s; **Admin → Site features → Times** switches it off), the profile of a player lists the ten names played the most with every name on a page of its own (sortable, 25 a page), and the profile on a Climb server shows the play time, the first and the last visit, the names and the achievements as on a server without Climb.

## Upgrade from 7.8.0 to 7.8.1

The library, `main.pas` and the website change. The map rotation worker, the database and the settings of the game stay as in 7.8.0.

1. Replace the website files as in [Updating just the website](#updating-just-the-website). There are no new grants to apply.
2. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.8.1 started`. A game with the library of 7.8.0 keeps working with the new website, but the demo of a Climb run reaches the website only with the hourly whole pass of the SQL mirror.

**What changes.** The demo of a Climb run, cut out of the server's demo once the map changes, reaches the website as soon as it is written (within seconds), not with the next hourly whole pass of the SQL mirror. The review of a waiting run (the page of the run in **Admin**, and the card of a moderator of runs) warns while the server demo has not reached the website (until then the replay shows no grenades, kits, grenade boxes or flag movement) and when the server was not recording; the warning goes away by itself once the player has loaded the demo.

## Upgrade from 7.7.0 to 7.8.0

The library, `main.pas`, the website and the map rotation worker change; the settings of the game work as they are.

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). `tools/community.sql` gives the lines of the website's chat a mark for those that stay on the website and room for three lines of the game (`zs_web_chat_lines`), and the members their choice of notifications and room for a sound of each kind (`zs_web_members`); running it again changes nothing.
2. Replace the website files as in [Updating just the website](#updating-just-the-website) and `tools/map_rotation.py` of each rotation worker, then restart the workers.
3. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.8.0 started`. A game with the library of 7.7.0 keeps working with the new website: it says a message of the website as one line, does not answer the button of the verification e-mail (the page says the game server did not answer and names `/verifyemail`) and does not export the counters behind the averages of the network.

**What changes.** Under the live chat of **Server** a member chooses for each message whether it also goes to the game or stays on the website; a message takes up to three lines in the game, wrapped at its words while it is written and again by the website, the limits against flooding count its lines, and the page says when the game has said it. **Moderation → Chat** removes a line that stayed on the website. When the site's address is set in **Admin → Mail** and the server has a rotation exchange, the e-mail of `/setemail` has a button that confirms the address on the website (one more click there; five wrong codes lock the button, never the code). The members also hear of the ratings of their maps, runs, lists and play (never who rated), of their maps and lists among someone's favourites, of their maps on public lists, of their map packages removed as duplicates or after a failed check, of the maps of their packages that entered or left the rotation and, when they ask for it, of every new map in the rotation. **Player account → Notifications and e-mail** chooses which notifications come (those of the moderation always do), **Player account → Sounds** gives every kind its own sound (**Admin → Sounds** sets the defaults), and the e-mail notifications have the kind **Ratings and favourites of your things** (a site that saved its kinds in **Admin → Mail** turns it on there). The cards of the game profiles in **Account** have one height (the Climb card also shows the finishes and attempts). With them come the open points of the audit: the delivery of a website message, the averages of the network weighted by the game's own counters, the header's search field between 992 and 1056 px and browsers without `:has()`.

## Upgrade from 7.6.1 to 7.7.0

The library, `main.pas`, the website, the installer and the tools change, the map rotation worker too (it logs a chat line of the website it drops; restart it with the new file). The settings of the game work as they are.

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). They create the tables of the e-mails (`tools/mail.sql`: the outbox `zs_web_mail`, the members' choices `zs_web_mail_prefs` and the verified addresses of the game accounts `zs_mail_contacts`) and give the website its rights on them; running them again changes nothing.
2. Replace the website files as in [Updating just the website](#updating-just-the-website).
3. Start the mail worker as the user of the website's PHP. On Linux copy `tools/zitrostats-mail.service` to `/etc/systemd/system/`, set its user and paths (`install.py web --mail-worker` fills them in for a new site), then `systemctl daemon-reload && systemctl enable --now zitrostats-mail`; without systemd run `php tools/mail-worker.php --once` every minute (Task Scheduler, cron). In **Admin → Mail** set the sender (an address of your domain with SPF, DKIM and DMARC), the way out (PHP's `mail()` through the machine's mail server, or an SMTP server whose password goes into `config.php` only: `'mail' => ['smtp_pass' => '...']`) and send a test e-mail.
4. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.7.0 started`, and a library older than `main.pas` is named there.
5. To let the website send the e-mails of a game, set `Method = website` in its `[Mail]` (`Enabled = 1`); `FromAddress` and the SMTP lines are not used then. A `[Mail]` without the line `Method` now means `website`, unless it names its own `SmtpUrl` or an `SmtpUser` (an older curl setup keeps curl). `Method = website` needs the website's database for the game (`[MySQL] Engine = mirror`, or `mysql` with `WebsiteTables = 1`); without it the console says so at the start and e-mail stays off.

**What changes.** The e-mails of the game come from the website, in its language, as HTML with a plain text part: the codes of `/setemail` and `/forgotpass` (never sent once they expired while waiting), and security notices to the verified address of a game account when its password is changed, reset, set by an admin or removed, or when its address is changed (`[Mail] SecurityNotices`, on by default; the old address hears of the new one, hidden). Members choose in **Player account → Notifications and e-mail** which notifications also come by e-mail (nothing until they do), each such e-mail has a one-click way out, and **Admin → Mail** sets the sender, the way out, the kinds on offer and the limits, sends a test e-mail and shows the log with hidden addresses. The game profiles in **Account** show the rating (Glicko, MMR), K/D, accuracy and play time on servers of fights, and the maps and records apart on Climb. The live map of a server shows only the chat at a click (the map hidden). In **Admin → Server data → Resets** the card of one player shows the accounts, the active ones and the players seen last before a search, and the card of the maps what its reset clears. The note of the moderation about bursts of equal ratings links an admin to their thresholds in **Admin → Community**. The installer copies the sounds of the notifications, reserves a ServerID in the database for one installation (a second installation with the same ServerID is refused), installs a `mixed` server as Climb with the fights counted, writes `[Mail] Method = website` for a game with a database and fills in the mail worker's unit (`--mail-worker`). With them come the fixes of an external audit: resets and merges, the queue of events under load, limits and privacy of the website, damaged demos in the replay viewer, the server monitor and the record webhook.

## Upgrade from 7.6.0 to 7.6.1

Only the website changes. The library, `main.pas`, the rotation worker, the database and the settings of the game stay as in 7.6.0 (the console still shows `[ZitroStats] 7.6.0 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website). There are no new grants to apply.

**What changes.** The tabs of the moderation are a side menu in groups, as in the admin panel. **Admin → Sounds** shows its library as small tiles that play their sound, takes a file dropped on the upload field (an upload left without a name takes the file's), and sets the limits of an upload: the largest file, the longest sound, the number of sounds of your own and their size together (512 KB, 15 s, 40 and 20 MB by default; PHP's `upload_max_filesize` and `post_max_size` cap a file too). The wake-up before a sound is silence only; a member who chose the quiet hum of 7.6.0 gets silence. The cards of all players and of the server's statistics in **Admin → Server data → Resets** show what a reset clears and the last such operation. The lists of favourite and rated maps of a profile sort by a click on their heads (also by everyone's average), and so do the podium, the comparison of Climb maps and the other tables of a profile.

## Upgrade from 7.5.4 to 7.6.0

The website, the library and `main.pas` change. The map rotation worker stays as in 7.5.4.

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). They create the tables of the comments and their votes, of the conversations, their messages and their "typing" marks, of the friends, of the blocks and of the reports of comments and messages, and the game profiles of each member (the game reads them to tell a player of new messages), and add to `zs_web_members` the choices of a member (who may write to it and invite it, which comments it hears of, whether the game tells it of new messages, its sounds), the mutes of its comments and messages and the day of its first action (`tools/community.sql`; running it again changes nothing).
2. Replace the website files as in [Updating just the website](#updating-just-the-website), the new folders `assets/emoji` and `assets/sounds` included.
3. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.6.0 started`.
4. Give each game the address of the website: `WebsiteUrl` in `[Messages]` of `settings.ini` (or **Admin → Game settings**), for example `https://stats.example.com`, at most 80 characters. Without it the welcome line of the website is not shown and the notices of messages name no address.
5. Look through the new groups of **Admin → Community** (Editor, Comments, Messages, Friends, Content reports) and **Admin → Sounds**. Everything is on from the start; a player may get messages from friends only unless it chooses otherwise, and hears sounds only once it turns them on.

**What changes.** In the game a player hears of new messages on the website, who sent them and where to read them, after the welcome and when one comes (`[Messages] MessageNotices`; each player may turn it off in **Privacy** on the website), and `!checkmessages` (`!newmessages`) asks at any time; a new line greets a joining player with the address of the website (`[Messages] SiteWelcome`, `SiteWelcomeText`). Each member picks the sounds of its messages and notifications in **Player account → Sounds**, and **Admin → Sounds** uploads more and picks the defaults. The music under a replay has a button that mutes it. Signed-in players comment on runs and maps in threads with replies, votes and mentions; write private messages (**Player account → Messages**, the envelope in the header counts the unread ones); invite friends and block players (**Player account → Friends**, and the buttons beside the name on a player's profile); and report comments and messages. Comments and messages take BBCode or Markdown, with a preview and emoji, and no attachments. The moderation gets the tabs **Content reports** and **Comments**, and a player sees its blocks, mutes and warnings in **Player account → Account standing**. When two accounts of one person join, their comments, friends, blocks, conversations and reports follow the new account. [website/README.md](website/README.md#comments-messages-friends-and-reports) describes it all.

## Upgrade from 7.5.3 to 7.5.4

The library, `main.pas`, the website and the map rotation worker change. The database and the settings of the game stay as in 7.5.3.

1. Replace the website files as in [Updating just the website](#updating-just-the-website).
2. Copy `tools/map_rotation.py`, `tools/map_assets.py` and `tools/map_share.py` together into the program directory of the workers, then restart each worker (for example `systemctl restart zitrostats-rotation-climb`).
3. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.5.4 started`.

**What changes.** `!resflag` puts back every flag nobody carries, also one still in its base that a blast or a fall moved a little, and the new flag keeps the object slot of the old one, as the game's own return of a flag does it (7.5.3 refused a flag in its base, and one with a free object slot below it). In the lists of runs the mark **Record** stays on the record of now; a run that set the record and was beaten since shows **Former record**. The viewer of runs and demos, the map page and the live map show the weather of a map that has one (rain, sandstorm or snow) as the game draws it, over the whole view at every move of the camera; the button **Weather** of the viewer switches it off and the browser keeps the choice.

**Shared map files.** The lead server (the lowest ID) now holds every map file of the shared servers: a file that only another shared server has comes into the lead's folders as a hard link (no second copy on the disk), so a copy of the lead's `maps`, `textures` (with `textures/edges`) and `scenery-gfx` folders is a copy of all of them. The linking runs by itself, within a minute of a file coming to or leaving a shared server, and when a server becomes shared: its files that the lead has with the same contents become links, and the lead takes in the rest.

- A file deleted on another server stays on the lead. A file deleted on the lead comes back while another shared server still has it: to delete a map everywhere, delete it on the other servers first and on the lead last.
- A file of the same name with other contents stays on each server as it is; the card counts it. A name the lead has in other letters (`Map.pms` beside `map.pms`) is left out.
- The lead takes in a file once it has not changed for two minutes (an upload going on waits).
- **Stop** in the card pauses the automatic linking until **Link the files** is pressed again.

## Upgrade from 7.5.2 to 7.5.3

The library, `main.pas` and the website change; the map rotation worker stays as in 7.5.2. The settings of the game keep working: the new key `[MapVote] FlagResetCommand` has its default (1), described in `settings.example.ini`.

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). They add the columns of the chat mutes to `zs_web_members` and create `zs_web_chat_lines`, the lines written from the website that the moderation sees (`tools/community.sql`).
2. Replace the website files as in [Updating just the website](#updating-just-the-website).
3. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.5.3 started`.

**What changes.** `!resflag` starts a vote of the chat that puts the flags nobody carries back in their bases (Capture the Flag and Infiltration), with the rules of the map vote. With `ShuffleMapList = 1` the maps list is shuffled again after a change of the rotation from the website. **Admin → Server data** merges two accounts of a server (as `/zs_merge`), and on the account's page a player signed in through Steam moves the account of a computer into the Steam profile with its password from the game; both need the library of 7.5.3 (an older one refuses them). The moderation mutes accounts in the chat of the website, and the admin panel has its own **Log out**.

## Upgrade from 7.5.1 to 7.5.2

The website and the map rotation worker change. The library, `main.pas`, the database and the settings of the game stay as in 7.5.0 (the console still shows `[ZitroStats] 7.5.0 started`).

1. Replace the website files as in [Updating just the website](#updating-just-the-website).
2. Copy `tools/map_rotation.py`, `tools/map_assets.py` and the new `tools/map_share.py` together into the program directory of the workers, then restart each worker (for example `systemctl restart zitrostats-rotation-climb`).

**Shared map files.** Servers of one machine often install the same maps. In **Admin → Servers** the column **Map files** makes the files of a server *Own* or *Shared*; it offers the choice once the server's worker runs 7.5.2. The shared servers keep each identical file once: a file of the same path and the same contents becomes a hard link to the file of the lead server (the lowest ID). In the card under the list, **Check** counts the identical files and the space they would free and changes nothing; **Link the files** links them. Each worker replaces only files of its own game. A map that a shared server installs later from a package becomes a link at once when another shared server already has the same file.

- Requirements: the games on one file system, the workers under one user and without `ReadWritePaths`, `ProtectHome` or `BindPaths` in their units (those make separate mounts, which hard links cannot cross), and exchange directories named by the ServerID as in [Map rotation and map packages](#map-rotation-and-map-packages). A check reads every map file once.
- A linked file is one file. Never overwrite a map file in place in these folders (for example `cp` onto an existing file): upload under a new name and rename it. The panel, the worker and the packages always write a new file and rename it, so a map changed or removed on one server stays as it is on the other.
- After the linking each linked server rebuilds its rotation download and its archive of **Map archive** once.

## Upgrade from 7.5.0 to 7.5.1

Only the website changes. The library, `main.pas`, the rotation worker and the settings of the game stay as in 7.5.0 (the console still shows `[ZitroStats] 7.5.0 started`).

1. Apply the website grants as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). They create `zs_web_profile_links`, the accounts of the game that members link to their accounts of the website (`tools/community.sql`).
2. Replace the website files as in [Updating just the website](#updating-just-the-website).

A member signed in with Steam sees the profiles that play with that Steam. A profile played without Steam belongs to the account of the game of its computer: in **Player account → Profile → Move an account without Steam here** the member gives the name of one of its profiles and the password set in the game with `/register`, and every profile of that account joins the member's account (statistics, following, ratings, privacy). That password alone then no longer signs in; **Unlink** gives it back. **Admin → Servers** sets who may upload maps to each server that has a folder of its rotation; the limits stay in **Admin → Map rotation**.

## Upgrade from 7.4.0 to 7.5.0

The website and the library change; `main.pas` only names the new release in its start line (API 29 as before), the rotation worker stays as it is, and the settings of the game keep working: every new key has a default, described in `settings.example.ini`.

1. Apply the website grants first, as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`). They create the tables of the map lists, of the parts of a profile a member hides, of the packages a member sent, of the followed players, of the ratings of lists and players, of the votes on the difficulty and of who sent a map, let the players ask for a map to leave the rotation (`tools/community.sql`; running it again changes nothing) and give the website account its rights on them.
2. Replace the website files as in [Updating just the website](#updating-just-the-website).
3. Read once who sent the maps of the packages approved so far: in the website's folder run `php tools/upload-credits.php` as the website's user (for example `sudo -u www-data php tools/upload-credits.php`), never as root. It prints how many maps it credited; the website does the same about once an hour by itself, so this only shows the names at once.
4. Stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.5.0 started`. The first start creates `zs_settings_requests` and the columns `backups` and `settings` of `zs_server`. Apply the website grants once more after that start, so the website may send changes of the settings (until then **Admin → Game settings** says that the table is missing).
5. The game reads the public map lists of the website (`!lists`, `!list <number>`, `!randomlist <number>`). A game account made by the installer may read the whole database; with grants of your own give it `SELECT` on `zs_web_lists`, `zs_web_list_items` and `zs_web_members` (check with `SHOW GRANTS`).

A game server with the library of 7.4.0 keeps working with the new website. It refuses the new operations of **Admin → Server data** at its next copy (the page says that the server runs an older ZitroStats) and resets the statistics of one map or of all maps as before - also a reset sent while it was off: the page shows such a request expired after an hour, but the library of 7.4.0 does not let requests expire. **Admin → Game settings** stays empty until the server sends its settings.

**Backups expire.** The backups made with `/zs_backup`, before admin operations and from the website, the copies of `settings.ini` kept before a change from the website and the replays an operation removed are deleted once they are `[Database] BackupDays` days old (30 by default, 0 = never); the 5 newest backups always stay, and the automatic ones still follow `AutoBackupDays` and `BackupKeep`. The first start of 7.5.0 already deletes the older ones: set `BackupDays = 0` before the upgrade, or copy them elsewhere, if they must stay.

**Server data and game settings.** **Admin → Server data** resets one player (also from the player's page), all maps, all players or the sums of the server, removes inactive accounts, removes the archives of seasons or numbers them again from 1 (the empty ones left by a cleaning go), ends the current season, and makes or restores backups. **Admin → Game settings** changes the settings of `settings.ini` a website may change, after a review of the changes; the game server keeps the old file and loads the new one as `/zs_reload` does. Both ask for the admin's password again, as [website/README.md](website/README.md) describes.

**Climb.** `[Climb] RankedMaps = all` (the default) gives points on every map except the broken ones; `marked` gives them only on the maps an admin marks (**Admin → Climb maps**, the map's page, `/climb_ranked`), and `!rankedmaps` and `!randomranked` list them and vote for one. A run counts as an attempt by `AttemptMinSeconds`, `AttemptMinDistance` and `AttemptsPerMinute`, so pressing R again and again no longer makes a map look hard; the counters from before 7.5.0 stay as they were until the statistics of the map (or the player) are reset, and a reset of a map also removes the records of players with attempts only there (no time, no saved run).

**Map lists and profiles.** Signed-in players make lists of maps, public or private, add the lists of others to their favourites and download a list as a ZIP; **Admin → Community → Map lists** sets them up. A member chooses in the account's privacy which parts of the public profile the others see (everything by default), and the profile shows the map packages the member sent.

**Community.** Signed-in players follow other players and hear of their records, new maps and progress, rate the play of the players who allow it and rate public lists; on Climb servers they vote on the difficulty of maps, and on servers with a rotation they ask for a map to leave it. The pages of runs say who decided a run, and the maps of approved packages who sent them. **Admin → Community** sets them up, as [website/README.md](website/README.md#following-ratings-and-difficulty) describes.

## Upgrade from 7.3.0 to 7.4.0

The website, the map rotation worker and the library change; `main.pas` only names the new release in its start line (API 29 as before), and the settings of the game stay as they are. Apply the website grants first, as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`): they create the table of map reports in `tools/security.sql` and give the website account its rights on it. Until then the map pages show no report form. Replace the website files as in [Updating just the website](#updating-just-the-website), replace `tools/map_rotation.py` and `tools/map_assets.py` of each rotation worker together, and restart the workers. Then stop each game, run `upgrade-game` as below (by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again; the console shows `[ZitroStats] 7.4.0 started`. The new library takes the resets of map statistics the website sends, on every server, with the climb module or without it. On a network that had no Climb server, its first start creates `zs_climb_decisions`; apply the website grants once more after that start, so the website may send the resets (until then it shows no reset buttons). A game server with the library of 7.3.0 keeps working with the new website; a reset sent to it waits, and the website says so after ten minutes.

**Map reports.** Every map page has a report form: a category (a duplicate, a broken map, forbidden content and others) and a description in the reporter's own words, which is required. Who may report is one setting for runs and maps, at the top of **Admin → Reports**. Reports from visitors who are not signed in need a CAPTCHA provider in **Admin → Login security**; the site's own picture code, a hidden field, limits per account and network and the sender bans of **Admin → Reports** stop floods. The reports wait under the tab **Maps** of **Admin → Reports**, which sits among the maps on servers without the climb module.

**Map packages.** The review of an uploaded package gives each map its own decision: into the map list, onto the server without the map list, or rejected, and the same approval can install the chosen maps on other servers with a rotation exchange. Before a map is written, the worker removes the scenery entries no prop of its PMS uses (the other props keep theirs), and files of the package that no chosen map uses are left out.

**Statistics of maps.** An admin resets the statistics of one map with **Reset statistics** in the header of its page, and of all maps of a server in **Admin → Server data → Resets** after typing `RESET`. The game server saves a backup of its database first (`/zs_backups` and `/zs_restore` load it in the game) and then clears what `/resetmapstats` and `/resetallmapsstats` clear: the counters, records and heat of the maps and the statistics of the players on them. The players' totals, the climb times and runs and the ratings stay. The statistics of a map follow its name: a map replaced by a new version under the same name continues its numbers and its Climb ranking, while each run keeps the route it was made on (`route_id`: the geometry and the checkpoints of the map) and its page compares it with the record of that route. Reset the map when its new version should start from zero.

## Upgrade from 7.2.0 to 7.3.0

The website, the map rotation worker and the library change; `main.pas` only names the new release in its start line (API 29 as before), and the settings of the game and the database stay as they are. Replace the website files as in [Updating just the website](#updating-just-the-website) and `tools/map_rotation.py` of each rotation worker, then restart the workers. The new library only matters for the chat from the website: stop the game, run `upgrade-game` as below (it replaces the library and `main.pas`; by hand, replace `zitrostats_dll.dll` / `zitrostats_dll.so` and `main.pas` and delete `main.psb`) and start it again. The console then shows `[ZitroStats] 7.3.0 started`. A game server with the library of 7.2.0 keeps working with the new website; it only never shows the lines written on the website.

**Admin → Site features → Website chat** lets signed-in players write into the game's chat from the page **Server** (off by default). It works on the servers that publish their live chat (`[MySQL] WebLiveChat = 1`) and have a rotation exchange (`rotation_dirs` in `config.php` and a running `tools/map_rotation.py`); the card lists them and sets the limits against flooding and the width of a line in the game (a message takes up to three lines; a member may also write to the website only). The server registry of **Admin → Servers** and `install.py --mode` know every game type of Soldat (`dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`), the mods `tw`, `ttw` and `rscs`, `climb` and `mixed`; existing entries need no change.

## Upgrade from 7.1.0 to 7.2.0

Only the website and the map rotation worker change; the game servers keep running. Apply the website grants first, as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`): they create the tables of player requests and notifications in `tools/community.sql` and give the website account its rights on them. Until then the website works as 7.1.0, without requests and notifications. Replace the website files as in [Updating just the website](#updating-just-the-website), then `tools/map_rotation.py` of each rotation worker (`map_assets.py` has not changed), and restart the workers: an add or a due removal now waits while the game loads the previous change, so maps approved one after another all reach the rotation.

**Admin → Site features** gives the page Map archive its downloads, both off until you turn them on: one map as a ZIP with its textures and sceneries, and the whole collection as one uncompressed ZIP (the maps only, or with the textures and sceneries), with how many downloads of the archive may run at once and how many whole archives may go out a day. The daily limit counts the data sent, so a resumed download takes only the part it adds; one network may take a quarter of it (at least 3 archives) and runs one download of the archive at a time, and a client that reads slower than 32 KiB/s for a minute is let go (it can resume). Prepare the archive with the button there, or ahead of time with `php tools/thumbs.php --pack` run as the user of the website's PHP (`nice -n 19 ionice -c3`): the first run reads every file for its CRC-32, later runs only the new and changed files. Visitors see the archive once it was prepared; when the folders change, the pages refresh it in the background (PHP-FPM). A download of the archive may take hours, so let the archive server send it instead of PHP. `tools/pack_server.py` (Python 3.9+, the standard library only) runs as a service of the website's user; `tools/zitrostats-pack.service` is an example (set the user, the website's path and `data_dir`, then `systemctl enable --now zitrostats-pack`). Put `'pack_server' => 'http://127.0.0.1:8093'` into `config.php`; the site's `.htaccess` forwards `/transfer/pack` to that port when Apache has `mod_proxy` and `mod_proxy_http` (`a2enmod proxy proxy_http`); its rewrite rule needs `Options FollowSymLinks` or `SymLinksIfOwnerMatch` for the site's directory, Apache's default (without either Apache refuses every page of the site once `mod_proxy_http` is on). PHP then only checks the visitor and signs a link that is valid for a day from his network, and no PHP-FPM or Apache setting has to change. Without the archive server PHP sends the archives itself and holds a PHP-FPM worker for every download: keep `pm.max_children` well above the archive slots and `request_terminate_timeout` at 0 or at least three hours. Player requests (a map for the rotation, the coop mark of a Climb map), what moderators may decide and the notifications are set up in **Admin → Community**: moderators add maps to the rotation and decide its requests unless you turn that off there, and the coop mark is yours unless you allow it to them.

## Upgrade from 7.0.0 to 7.1.0

Only the website and the map rotation worker change. The library, `main.pas` and the settings of the game are those of 7.0.0, so the game servers keep running. Apply the website grants first, as the database owner (`install.py grants` as in [Prepare SQL manually](#prepare-sql-manually), or `install.py database --db-setup existing --role web`): they create the tables of `tools/community.sql` (favourites, the ratings of signed-in players, moderation) and give the website account its rights on them. Until then the website runs as before, without favourites, and ratings are counted as in 7.0.0. Then replace the website files as in [Updating just the website](#updating-just-the-website), replace `map_rotation.py` and `map_assets.py` of each rotation worker and restart the workers. The page Map archive stays off until an admin turns it on in **Admin → Site features**; to draw its pictures ahead of the visitors run `php tools/thumbs.php` as the user of the website's PHP, at a low priority (`nice -n 19 ionice -c3`). Favourites, ratings and moderators are set up in **Admin → Community**.

## Upgrade from 6.2.0 to 7.0.0

Stop the game, run `upgrade-game` as below and update the website in the same step: `main.pas` and the library of 7.0.0 speak API 29 and only start together. At its first start the library adds the new indexes to `zs_climb_runs`, `zs_maps` and `zs_players` of an existing database (a few seconds on a large one). Install APCu for PHP (`php-apcu`, then reload PHP-FPM) so the new limits of the website work. Settings files need no change.

## Upgrade from 5.7.1 to 6.2.0 (or 7.0.0)

You can upgrade directly. Keep each server on its current storage engine for the first start. Extract the release ZIP into a separate directory and run the installer there. Replace the paths below with the root of your existing Soldat installation.

| Platform | Command for the stopped server |
| --- | --- |
| Linux i386 | `python3 install.py upgrade-game /srv/soldat/ctf` |
| Windows x86 (PowerShell) | `py -3 install.py upgrade-game "C:\Soldat Server"` |

Use the backup and verification steps below before letting players rejoin. The installer stores the replaced program files under `zitrostats-backups/program-*` in the server directory. Back up the data and SQL separately. If your 5.7.1 native library was customized, keep its matching script and binary with the backup and test the upgrade on a copy first. A private layout change in a customized database can require its own conversion.

The packaged Linux i386 library requires 32-bit glibc 2.34 or newer. On an older distribution, including Debian 8, check this before replacing a working library. Use a compatible runtime or build the 6.2.0 source with `sh build.sh` in `source_dll/` against the target runtime, and test that build on a copy of your server.

Include each `climb-review-<ServerID>.cfg` from the game data directory in backups when using a panel-managed approval policy. The game loads this file at startup even if SQL is unavailable.

1. Stop the game service. Back up the entire ZitroStats data directory, including its snapshots and journals, the private settings.ini and the SQL database if used. Back up the private website state directory, config.php and admins.php. Record account counts, map counts and a few representative scores.
2. From the extracted update, run `python3 install.py upgrade-game /srv/soldat/climb` while the game is stopped. Use the existing Soldat server directory. The installer updates the program files and retains the private settings, data, storage engine and ServerID. For a manual upgrade replace main.pas, config.ini and the native library together in scripts/ZitroStats-Core and remove the compiled main.psb cache if present. Compare settings.example.ini for new options. Start the server with its existing storage engine first. Verify the 6.2.0 startup banner and wait for the data-loaded message. Compare the account and map counts and the example scores. Run `/zs_perf` after a join and a few minutes of play to check queued and dropped events. Back up again before changing the storage engine.
3. For classic rankings affected by balance points awarded before 5.8, run **/zs_fixpoints** in the game server's administrative console. This previews the affected accounts and point adjustments. Review the preview before running **/zs_fixpoints apply**. Applying the correction creates a before-fix-points backup and a CSV in logs/zitrostats. The repair runs once: afterwards the preview only says when it was applied. For a legacy shared mysql installation run the repair once for that shared database.
4. To migrate a local or mirror installation, stop the game and set **[MySQL] Engine = mysql-primary**. Supply the database host, port, name, writer account and a distinct ServerID. At first startup the library imports the instance's local snapshot and journals **only when its primary SQL store is empty**. An existing primary store takes precedence. Very old legacy files must first be imported using the local engine. For an old shared Engine=mysql installation, establish which snapshot owns the full statistics before migrating each server. The website tables alone cannot reconstruct the game database.
5. The game writer creates and updates game tables and needs schema-change permissions. Apply the website grants below as a database owner. Replace the website application files and keep its private configuration and state, including rating-key.php. Check login, an existing replay and the player list on each server. To roll back a storage migration restore matching pre-upgrade binaries **and** the corresponding database backup.

**Manually created website tables.** The writer creates new tables with `utf8mb4`. An existing `latin1` name column keeps its encoding during a schema upgrade and can cause the statistics update to fail when a player uses a name such as `Łukasz`. In the old database, run `SHOW FULL COLUMNS FROM zs_players LIKE 'name';` and check its collation. Before conversion, record a few known names containing accents with their `server_id`, `profile_id` and `HEX(name)`, then restore the backup into a test database.

For a table whose text is correctly encoded as declared, test `ALTER TABLE zs_players CONVERT TO CHARACTER SET utf8mb4;` on that copy. Using an `utf8mb4` client connection, compare the decoded names with the original game profiles. If the restored names already look corrupted, identify their actual byte encoding from the backup before converting. Apply the verified conversion during maintenance and check that a fresh statistics update publishes the original spelling on the player page.

In mysql-primary mode each instance keeps its statistics under its own ServerID. During a database outage its durable local queue holds pending changes for delivery when connectivity returns. A writer must never share a ServerID with another running instance.

## Fresh installation

### Updating just the website

Back up the active document root and the private state directory. Extract the website package to a staging directory. Copy its `website/` application files into a copy of the active site, including the hidden Apache file `.htaccess`. Preserve your existing `config.php`, `admins.php`, private state, and locally installed replay artwork. Switch the virtual host to the prepared directory, or use your deployment tool to replace the application files together. Keep the previous directory for rollback. The `web` installer creates a **new** document root and refuses to overwrite an existing one.

Open the public player list, follow a personal-best timestamp and play its replay. Sign in to the panel over HTTPS and check the map rotation for each registered server. For TLS termination at a reverse proxy, configure the trusted web server to pass the verified HTTPS state to PHP. New panel passwords accept 10 to 72 UTF-8 bytes. The website-only package includes the `web` and `grants` installation inputs. Use the complete game release for a game server installation.

Requirements ([REQUIREMENTS.md](REQUIREMENTS.md) lists them all, with commands that check a machine): a Soldat 2.8.2 server with Script Core 3 and 32-bit library support, Python 3.9+ for the installer, MariaDB or MySQL for SQL-backed statistics, and PHP 8.1+ with PDO MySQL, mbstring, iconv, zlib, ZIP (ZipArchive) and GD for the website. APCu (`php-apcu`) is recommended: the limits per network, the slowing of accounts with many wrong passwords and several caches need it. Use HTTPS for player sign-in and public reporting. On Windows substitute **py -3** for **python3**.

### Ports, and maps for new players

A player who does not have the map gets it from the game server itself: with `Allow_Download=1` in the `[NETWORK]` section of `soldat.ini`, over TCP, on the port of the game + 10. A server on UDP 23073 sends its maps on TCP 23083. Open both in the firewall of the machine and at the hosting company; with only the UDP port open the server is listed and answers, but whoever lacks a map cannot join. Check it from another network: `nc -vz <address> 23083` has to connect. Every map of the rotation needs its textures and scenery on the server, or the file a player gets is not complete; the map rotation worker checks that for the maps it adds. `tools/server_monitor.py` connects to that port at every run and sends a mail when it does not answer; it asks from the server itself, so a firewall in front of it stays unseen.

### Let the installer prepare MariaDB

The optional database setup needs an existing MariaDB service, its administrator login and the PyMySQL driver for the Python running the installer (`python3-pymysql` on Debian or `py -3 -m pip install PyMySQL` on Windows). Local-only installations do not need MariaDB or this driver.

1. **New database.** Install the game using `--db-setup create`. Pick the database name and a dedicated game account. On a second server sharing this database, use `--db-setup existing` and a different ServerID.

~~~sh
python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live --db-setup create --database soldat_stats --user zitrostats
~~~

2. **Existing statistics.** Back up the database and game data. For an existing installation use the upgrade steps above and preserve the current database name, ServerID and storage engine. If the application's SQL permissions also need updating, use the standalone command with the actual game account name. Selecting `existing` requires the named database to exist.

~~~sh
python3 install.py database --db-setup existing --role game --database soldat_stats --user zitrostats
~~~

3. **Website.** Start the game so the native writer creates or upgrades the tables for the selected mode. Then install the website with its own account. For an existing website use the standalone `database --db-setup existing --role web` command with the current website user to apply the grants, and update the application files as described above.

~~~sh
python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --db-setup existing --database soldat_stats --user zitroweb
~~~

Enter passwords at the prompts. If an application account already exists, use its current password. If that account has administrative privileges, choose a dedicated account for the component. Use `--account-host` for the host part of the MariaDB account and run provisioning from the application host. Apply the website grants again when you first enable a game mode that creates additional tables.

On Debian, a socket-authenticated database administrator can connect locally with `--db-admin root --db-socket /run/mysqld/mysqld.sock` under the corresponding OS account. Remote provisioning uses verified TLS and accepts a custom CA via `--db-ca`. These options cover the installer connection. The native Soldat writer uses TCP and requires a trusted local connection, private network or tunnel as described in [MySQL / MariaDB](README.md#mysql--mariadb).

### Prepare SQL manually

For SQL storage with accounts managed by your database administrator, create the database in the MariaDB or MySQL client:

~~~sql
CREATE DATABASE IF NOT EXISTS soldat_stats CHARACTER SET utf8mb4;
~~~

Create separate game-writer and website accounts, then use their respective credentials when prompted. The game writer needs schema-change permissions on this database. Use the extracted release to install the game files:

~~~sh
python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live
python3 install.py game /srv/soldat/rscs --mode rscs --server-id 2 --mysql-primary
~~~

`--mode` names what the server plays: `climb` (the Climb module on, fights not counted), `mixed` (Climb with the kills, deaths and weapons counted as well: `[Climb] Enabled = 1` and `CountCombatStats = 1`), or a game mode - `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`, `tw`, `ttw` or `rscs` - for statistics and rankings without Climb. With `--mysql-primary` or `--mirror` the installer also writes `[Mail] Enabled = 1` and `Method = website` (the website sends the e-mails); with `--db-setup` it reserves the ServerID for this installation, so a second installation with the same ServerID is refused.

Set `[NETWORK] Scripting=1` and `[ScriptCore3] AllowDlls=1` in server.ini and start each game server. On first connection its native library creates or upgrades the game tables. Once these tables exist, generate the website SQL and apply it as the database owner:

~~~sh
python3 install.py grants --database soldat_stats --user zitroweb > website-grants.sql
mariadb -u root -p soldat_stats < website-grants.sql
python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --database soldat_stats --user zitroweb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --rotation-dir /var/lib/soldat-rotations/1
~~~

Specify `--host`, `--port`, `--database` and `--user` on the game command for non-default game database settings. Reapply the grants when enabling a feature that creates additional tables. Use the upgrade procedure above for an existing site or game.

Point the HTTPS virtual host at the installed website. On Linux give the PHP worker read access to config.php and admins.php and write access to the private web state directory. On Windows grant equivalent ACLs to the web service identity. Apache must honor the supplied .htaccess. With nginx expose only index.php and assets/. Do not expose game or exchange directories over HTTP. Add additional ServerIDs under **Admin → Servers** and configure server_asset_dirs per instance when they use different map revisions. The admin login is at index.php?p=login.

The website keeps the file of a session for a day (`session.gc_maxlifetime`), so a player stays signed in as long. Debian empties PHP's default session folder by the value in `php.ini` (its task `sessionclean`): set `session.gc_maxlifetime = 86400` there too, or give the website a `session.save_path` of its own.

**Archive server.** Add `--pack-server` to either `install.py web` command to let `tools/pack_server.py` send the archives of the page Map archive and of the rotations instead of PHP (see [Upgrade from 7.1.0 to 7.2.0](#upgrade-from-710-to-720)). The installer then sets `pack_server` in `config.php`, points the site's `.htaccess` at its port (`--pack-port`, 8093 by default), writes `tools/zitrostats-pack.service` for this site with `--pack-user` (the user of the website's PHP, `www-data` by default) and prints the commands that enable it. Without the option PHP sends the archives and nothing else changes.

**Mail worker.** Add `--mail-worker` to `install.py web` on Linux to fill in `tools/zitrostats-mail.service` for this site: the user of the website's PHP (`--php-user`, else `--pack-user`), the full path of PHP (`--php /usr/bin/php`), the site and its private data directory; the installer prints the commands that enable it. The worker sends the e-mails of the game servers (`[Mail] Method = website`, which `install.py game` writes for a game with a database) and the members' notification e-mails. Without the option run `php tools/mail-worker.php --once` every minute as the website's user. Set the sender in **Admin → Mail** either way.

### First settings in the panel

- **Address for the players** (**Admin → Servers**, `host:port`, for example `203.0.113.5:23073`). The website shows it with a button that copies it: on the start page, the page of the server and the pages of maps and runs. Leave it empty for a server with a password.
- **Start here.** The page `index.php?p=start` tells somebody who is new to Climb where to get the game, how to join and how to reach the flag. Under that it shows the first twelve maps of a public list. Make the list as a member (**Maps → Lists of maps**), then choose it in **Admin → Community → Lists of maps**. That list then counts as one of the server's: it bears the server's name, and every admin can change it. Without a list only the text shows.
- **Language.** The website opens in the language of the browser, Polish or English. `language` in `config.php` counts for visitors whose browser names none and for the e-mails; **Admin → Mail** can set another language for the e-mails of the game.
- **Robots.** `robots.txt` counts only in the root folder of a domain. For a website in a subfolder copy it there and put the subfolder in front of its paths.

## Map rotation and map packages

Players can open **Map rotation** in the public navigation to search each rotation and download a single map ZIP, the full ZIP or the ordered TXT file. In game, use **!maplist** (also **!maps**), **!maplist 2** for the next page, or **!maplist <map>** to find its position. Both names follow the MapsCommand setting. **!searchmap <text>** also searches the installed maps folder.

Run one worker per game installation, under its game account. Install Python 3.9+ and Pillow (Debian: python3-pil). Keep tools/map_rotation.py, tools/map_assets.py and tools/map_share.py (7.5.2) together in a read-only program directory. The worker reads the installation's mapslist.txt, maps/, scenery-gfx/, textures/ and textures/edges/. A pass creates the searchable catalogue and the thumbnail images. For a website that does not see the game folder it also writes the whole rotation into `rotation.zip` (ZIP64) in the exchange folder. Where the website sees it (`asset_dirs`, `server_asset_dirs` in `config.php`), add `--no-archive` to the command: the website then makes the archive while it is sent, always up to date, and no space is used. The missing-assets.txt entry lists any unavailable references. The download names its rotation mapslist_rotation.txt to preserve the recipient's own configuration.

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
LimitAS=640M
MemoryMax=768M
MemorySwapMax=0
[Install]
WantedBy=multi-user.target
~~~

End the `ExecStart` line with ` --no-archive` when the website sees the game folder. The lines `LimitAS`, `MemoryMax` and `MemorySwapMax` limit the memory a package of maps may take. Keep `LimitAS` below `MemoryMax`: then a package that takes too much is refused with a reason; without that the system ends the worker.

Save as /etc/systemd/system/zitrostats-rotation-climb.service, run systemctl daemon-reload and systemctl enable --now zitrostats-rotation-climb. For RSCS use a second unit with its own paths. On Windows install Pillow with **py -3 -m pip install Pillow** and run the same worker command with Windows paths as a startup task under the game account. Give the web service read access to catalogue, thumbnails, archive, reviews and job results and write access only to inbox/ plus its separate private web state. The game account needs write access to the rotation, game asset directories and scripts/ZitroStats-Core/ for reload acknowledgement. For separate game and web hosts, mount the exchange securely with these same permissions. Keep a single worker per exchange.

In the private website config.php, map each numeric game ServerID to its exchange directory:

~~~php
'rotation_dirs' => [
    1 => '/var/lib/soldat-rotations/1',
    2 => '/var/lib/soldat-rotations/2',
],
~~~

Open **Maps → Map rotation** to browse or download. The combined view groups archives by game server, including when map names match. In **Admin → Map rotation** edit the ordered list or add/remove a map. Changes target mapslist.txt and load that list into the running game. The panel reports confirmation only when the game returns the matching sequence. Removing a map from rotation keeps its files and historical statistics. An in-game shuffle can subsequently change the active order.

In **Admin → Map rotation → Download limits**, each game server has its own pool of up to four concurrent downloads. Set the daily count to zero for unlimited downloads or enter a limit shared by all visitors. Each accepted ZIP or TXT download counts once, including interrupted transfers. HEAD requests and thumbnail previews are free. The daily count resets at midnight UTC. The PHP workers serving the same rotation must share the website data directory and support file locking.

Uploads start disabled. Choose a group (administrators, signed-in players or everyone), packages per window, window in minutes/hours/days, maximum compressed size and daily per-sender allowance. Configure PHP upload_max_filesize, post_max_size and the reverse proxy request-body limit to cover the selected size. Configure a CAPTCHA provider in login protection or enable PHP GD for the single-use image challenge. The effective limit is the lowest applicable limit. There is also a per-server cap of 512 MiB of staged ZIPs and 1 GiB of accepted upload traffic per rolling day.

A submission is an ordinary ZIP file (its entries stored or deflated, no password). It can contain `maps/*.pms` plus referenced images in `scenery-gfx/`, `textures/` and `textures/edges/`. Since 7.17.1 these folders count in any letter case and inside a folder of the pack (a pack of Map Packer goes as it is), any PMS file is a map and gets the extension `.pms`, other files are left out and listed, and bytes after a map's waypoints are cut at installation. Each upload accepts up to 16 maps, 768 entries, 64 MiB compressed, 128 MiB expanded and 16 MiB per file. The game host checks map structure, image contents, dependencies and installed files. Repackaging a map from the server with identical contents reports that it is already installed. An upload with the same pending changes reports that a submission is already under review. Conflicts with shared images block installation; since 7.17.2 a map with missing dependencies waits for a moderator, who can install it without them after a confirmation.

Open **Admin → Map rotation** to review the maps, preview and file manifest. You can approve a package, add its maps to rotation, or reject it. Replacing an existing PMS requires explicit confirmation. Check whether older replays still need the old geometry before replacing a map. To keep both versions playable, give the revised map a new filename. Before replacement, the worker verifies the installed version again and saves its original bytes in the private exchange under `cache/map-backups/<previous SHA-256>.pms`. The review record's `previous` field identifies the backup for each replaced map. For a manual rollback, restore that file under its original map name during maintenance. The installer publishes referenced assets before their maps and can resume an interrupted approval.

When upgrading an existing rotation worker, update `tools/map_rotation.py`, `tools/map_assets.py` and `tools/map_share.py` together, then restart the worker with its existing game and exchange paths. It rechecks older pending packages and keeps their moderation history. Administrators can select **Remove duplicate** for a duplicate or an older pending upload identified as a duplicate, and **Remove from the list** for a package the check refused (7.17.1; such a package also leaves the list by itself after a week). The worker clears its staged files and review entry and preserves the installed map and rotation.

## Record review and route flags

With [Climb] Review = wr the first result and each time faster than the approved record of the same map and mode wait for an administrator. A pending result can appear provisionally with a question mark. It never advances the approved reference. ReviewImprovePercent controls the separate “too fast” warning. For example, with a record of 57.567 s and a 10% margin, a finish at 56 s waits, and one at 51 s also gets the warning. A slower or tied clean run can be accepted automatically. Manual minimums, replay gaps, teleports and detected wall or speed anomalies have their own checks. Other Review modes are configurable.

The in-game lists !top, !topruns, !topmeall and !recent show available route warnings. Open a historical run under Admin to recalculate wall and velocity flags from its stored replay and matching map. This explicit action replaces those two classifications and keeps the existing moderation decision. Use the same map revision that was played.

## AntiFake in the admin panel

The group **AntiFake** of the panel reads the shared database of AntiFake Extended (2.1.1 or newer with `[MySQL] Engine = mysql` on every game; `soldat_antifake` below) on the MariaDB of the website ([REQUIREMENTS.md](REQUIREMENTS.md#antifake-optional)). A background worker (`tools/antifake-worker.php`) keeps the website's index of it, the archive of visits and the days of activity; the panel and the public pages read only what the worker wrote. It takes three database accounts of their own:

| Account | What it may do |
| --- | --- |
| `zs_www_af` (the panel) | read the index and the archive (`afx_*`, `afa_*`), `af_web_servers` and `af_web_shared`; add requests, journal entries and jobs; nothing on AntiFake's own tables (`af_db_*`); a query ends after 10 s |
| `zs_af_worker` (the worker) | write the index, the archive and the public set (`afx_*`, `afa_*`, `zs_afpub_*`) and read five columns of `zs_players`; nothing on `af_db_*` and `af_web_*` |
| `zs_af_reader` (the worker's reader) | only read `af_db_*` and `af_web_servers`; a query ends after 30 s |

1. **Tables, accounts and rights.** As the database owner run `python3 install.py antifake --db-setup existing --af-database soldat_antifake --database soldat_stats` (`--panel-user`, `--worker-user` and `--reader-user` choose other names). It asks for the password of each account - a new account gets it, an existing one must already have it - and for the administrator's, creates `afx_*` and `afa_*` in AntiFake's database and `zs_afpub_*` in the website's, and grants the rights table by table. By hand: create the three accounts (`CREATE USER 'zs_www_af'@'localhost' IDENTIFIED BY '...';` and the same for the other two), then apply the SQL of `python3 install.py antifake-grants --af-database soldat_antifake --database soldat_stats > antifake-grants.sql` as the database owner. Once AntiFake 2.2.0 has started on the games, run it again: its tables `af_web_*` get their rights then.
2. **The panel's file.** `install.py web ... --antifake-file /etc/zitrostats/antifake.php` writes it (when it is missing) with the panel's account and a random key of the journal; or copy `antifake.sample.php` outside the web root and fill it in (a JSON file with the same keys works too). Only the website's PHP reads it (mode 0640, the group of its pool). Point `config.php` at it: `'antifake_file' => '/etc/zitrostats/antifake.php'`.
3. **The worker.** It runs as a system user of its own, in no group of the website, and never reads the website's files: the switches of the panel reach it through the database. `install.py web ... --antifake-worker` writes its file (`--antifake-worker-config`, `/etc/zitrostats/af-worker.json` by default: both accounts of the worker, the website's database, the mapping of the servers and the periods of the archive) and fills in `tools/zitrostats-antifake.service` (`--antifake-user`, `soldataf` by default); it prints the commands that create the user, give it the file (mode 0600) and enable the service. The first pass builds the index and fills the archive with what AntiFake still keeps. Without systemd (Windows) let the Task Scheduler start `php tools/antifake-worker.php --loop --quiet --max-seconds=3600` every hour as a user of its own, with `ZS_AF_WORKER_CONFIG` naming its file; a second copy waits for the first. A pass started every minute with `--once` would never clean the archive up, because the clean-up waits out the first 10 minutes of a process.
4. **Check.** **Admin → AntiFake system** shows the database, every table with its rights, the servers and their mapping, the index and the worker. As the worker's user (`ZS_AF_WORKER_CONFIG` or `--config` naming its file): `php tools/antifake-worker.php --status` shows the state of the source, the index and the archive; `--verify` compares the index and the archive with AntiFake's tables and changes nothing; `--rebuild` builds the index anew (never the archive); `--check-source` reads and checks every record of AntiFake.

**Admin → AntiFake settings** (7.11.0, AntiFake 2.2.0 with `[Website] WebSettings = 1`) changes the settings of the game servers and the limits of keeping shared by all of them; the decisions about pairs need `WebVerdicts = 1`. Each is a request the game server checks and answers; the history of the page shows the answers. From 7.11.0 on, the limits of keeping are changed there, not in the files: before the first shortening make a fresh dump of `soldat_antifake`.

**AntiFake system → For players** turns the public list **Last visitors** on (it is off by default), and **My AntiFake data** (7.11.0, off by default) for signed-in players, and **AntiFake system → Privacy** sets the mask, the length of the full view, the period of the journal and the contact the page **Privacy policy** gives.

### The archive of visits

AntiFake keeps at most the newest 200 visits of an account (`VisitKeepCount`). The worker copies every visit into `afa_visits` and counts the days of activity into `afa_days`, so the panel shows a year of play after AntiFake trimmed its list. The periods are in the worker's file:

| Key | Default | Range |
| --- | --- | --- |
| `archive_visit_days` | 365 | 0 (no archive) or 30-1095 |
| `archive_day_days` | 400 | 90-1825, not less than the visits |

A longer period applies when the worker reads its file again (the service starts anew every hour); a shorter one waits for a consent (below), because the clean-up would remove data at once. Older rows go once a day, at the boundary of a day; never in the first 10 minutes of the worker and never while the clocks of the worker, the database and the games are more than a day apart. `archive_visit_days = 0` stops new copies: what was collected stays, is still shown (with a note) and ages out by the last periods applied; `--archive-reset` empties it at once.

**Paused.** The archive writes or removes nothing, and the panel says why, when the data of AntiFake look restored, replaced or rewound (`pause_source`: AntiFake's counters went back or a game joined the database anew), when visits vanish from the middle of the lists of 3 or more accounts within 24 hours (`pause_holes`), when more than 2 % of the accounts (at least 10) would lose their archive within 24 hours (`pause_accounts`), when a period in the file is shorter than the one applied (`pause_retention`) and when the clocks disagree (`pause_clock`). To go on, run this as the worker's user - the panel shows it with the paths of your site:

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

For a player who asks for their data to be removed. The README of AntiFake holds the steps for AntiFake's own database; this list puts them in order with the fights and the statistics of the website. The games stop once, for steps 4 to 6.

1. **Find the account.** `N` is its number **in the database**: **Admin → Players** shows that one. In the game `/statusa <name>` shows `Account #...`, and next to it `(database #N)` when the database has another number: take that one. At `(not in the database yet)` wait for the next exchange. AntiFake older than 2.2.1 does not show the second number: take the one of the panel. In the SQL below `:id` is `N + 1`. Make sure the worker runs and the archive is not paused by `pause_source` or `pause_holes` (**Admin → AntiFake system**), and that the owner of the account asks (for example in a message from the website account linked to it through Steam).
2. **Note the profiles of the statistics** when a game keeps a fight log or the request covers the statistics: for each server where the player has a profile, its ServerID (`:sid`) and the number of the profile (`:pid`), as **Admin → Server data** shows them.
3. **Dump the databases** of AntiFake and of the website.
4. **Stop every game of this database** at 0 players, the usual way and with the database running: a game sends its last changes as it stops.
5. **Empty the account**: steps 4 and 5 of [Forgetting an account](https://github.com/TryHackX/AntiFake-Extended#forgetting-an-account) in the README of AntiFake, with the tool `afforget` or by hand. Both look at the account first and change it only at the version they showed, so a mistyped number does not empty the account of somebody else. Read them in the repository: the copies that came with AntiFake 2.1.1 and 2.2.0 still hold older steps without that look.
6. **Remove the fights** where a game keeps a fight log (`[FightLog]`, 7.12.0), **before** the reset of step 8, for each server of step 2, while the games are stopped, as the database owner in the website's database:

~~~sql
DELETE FROM zs_fights WHERE server_id = :sid AND victim_id IN (:pid, -:pid);
UPDATE zs_fights SET killer_id = 0, killer_name = '' WHERE server_id = :sid AND killer_id IN (:pid, -:pid);
INSERT INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, done, at_time)
  SELECT server_id, :pid, :pid, newest_id, 0, 1, 1, NOW() FROM zs_fight_state WHERE server_id = :sid
  ON DUPLICATE KEY UPDATE new_id = 0, hide_name = 1, done = 1;
UPDATE zs_fight_state SET fights = (SELECT COUNT(*) FROM zs_fights WHERE server_id = :sid),
       bytes = (SELECT COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = :sid) WHERE server_id = :sid;
~~~

   His deaths go; in the fights he won the killer becomes a removed player, and the row of `zs_fight_accounts` (`hide_name = 1`) makes the website show him so inside the other fights too, whose records keep his name until they expire (`KeepDays`); that row wins over an earlier reset of the account. Fights after the newest one of that moment are not covered. A reset keeps the account's number in its fights as a negative number (hence `-:pid`); a reset made by the library 7.12.0-7.12.2 left 0 there, so the query does not find those fights, and the lists of fights show the stored name in them until they expire (`KeepDays`). A dump made without the rows of `zs_fights` holds no fights; one made with them keeps his until it expires (step 9).
7. **Start the games and check.** `/statusa #N` shows an empty account, and `SELECT a, b, verdict, decided_by FROM af_db_verdicts WHERE a = :id OR b = :id` shows `verdict = 0` and `decided_by = 'forget'` everywhere. The worker removes the archive of an empty account by itself: after one pass (**AntiFake system → Index** up to date) `SELECT COUNT(*) FROM afa_visits WHERE account_id = :id` and the same for `afa_days` give 0, and the journal of the panel shows the removal. If they do not, a game wrote the account back (it had stopped with changes it had not sent): stop the games again and repeat step 5.
8. **The statistics**, if the request covers them: reset or remove the player in **Admin → Server data** (only after step 6).
9. **What is left**: step 7 of the same chapter in AntiFake's README names every place that still holds something on the servers - the copies, the files set aside, the logs - and what to do with each. The dumps and the copies of the whole server keep the data until they expire: write down the date after which none holds it. A restore of an older copy brings it back (see [Backups and restores](#the-archive-of-visits)).
10. Write the date and the account number - nothing else - into your register of requests (the list to repeat after every restore), and answer the player: what was removed and when the copies expire.

It does not remove the places of the addresses (`af_db_geo`: no person in them; AntiFake drops them by its `GeoKeepDays`), the journal of the panel (account numbers and masked values) and the totals of the periods (`afa_totals`: numbers without accounts).

## Checks after upgrading

- Open a known map, a run, the run list and the admin review queue. Click a pending time and its comparison record. The two links identify different runs when a previous approved record exists.
- Play a replay and check the view counter. Web playback is deduplicated for 30 minutes per viewer and run. Offline playback of a downloaded demo cannot be counted. Run reports are managed in **Admin → Reports**.
- On Linux, restart the game server when the clocks change to summer or winter time (in Europe the last Sunday of March and of October, the next time in the night of 27 to 28 March 2027): the library reads the difference to UTC at its start. A weekly restart on Sunday morning does it by itself.
- Test the rotation with a small copy first. Check the ZIP manifest, confirm a known map loads and verify that the panel reports the edit as loaded. Preserve game files, configuration, SQL data, private web state and pending submissions in backups.
- With two player accounts, write a comment under a run and answer it from the other account (the first one gets a notification), send a message to the other account and report it: the report waits in **Moderation → Content reports**.
- With AntiFake connected: **Admin → AntiFake system** shows the database, every table with its rights and the worker running; the card of a known account has the number and the names `/statusa` shows in the game; the archive is not paused.
