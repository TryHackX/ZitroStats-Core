# ZitroStats

Statistics, rankings, team balance, Climb timing and a statistics website for **Soldat Dedicated Server 2.8.2 (Soldat 1.7.1)**.

ZitroStats is a native library for Windows (x86) and Linux (i386), driven by the ScriptCore 3 script `main.pas`. It records what happens on the server - kills, weapons, hits, damage, objectives, movement and maps - keeps it in files on disk or in MariaDB/MySQL, ranks the players with several rating systems, balances the teams, runs map votes and times Climb runs. The PHP website that comes with it shows the statistics, the replays and the live game, and lets players sign in, keep favourite maps and rate them, comment on runs and maps, write to each other and keep friends.

**[Download the latest release](https://github.com/TryHackX/ZitroStats-Core/releases/latest)** · [Installation guide](INSTALL.md) · [Instrukcja po polsku](INSTALL-PL.md) · [Every statistic](STATISTICS.md) · [Developer API](DEVELOPER_API.md)

---

## Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Quick start](#quick-start)
4. [Documentation](#documentation)
5. [How it works](#how-it-works)
6. [Installation](#installation)
7. [Commands](#commands)
8. [Points](#points)
9. [Ranking systems: ELO, MMR, Glicko-2, OpenSkill](#ranking-systems-elo-mmr-glicko-2-openskill)
10. [Team balance](#team-balance)
11. [Map vote](#map-vote)
12. [Climb](#climb)
13. [Score guard](#score-guard)
14. [Server bridges](#server-bridges)
15. [Inactive accounts: protection or decay](#inactive-accounts-protection-or-decay)
16. [Accounts and identity](#accounts-and-identity)
17. [Seasons, achievements and the HUD](#seasons-achievements-and-the-hud)
18. [Exports, webhook and MySQL](#exports-webhook-and-mysql)
19. [Statistics website](#statistics-website)
20. [Fight log](#fight-log)
21. [AntiFake on the website](#antifake-on-the-website)
22. [Files, backups and admin safety](#files-backups-and-admin-safety)
23. [Colours](#colours)
24. [Building from source](#building-from-source)
25. [Troubleshooting](#troubleshooting)
26. [License](#license)

---

## Features

**Statistics**

- Every account: kills and deaths, points, accuracy and hit zones, damage and healing, kill distances and times to kill, objectives, movement, feats and multi-kill medals, rivals and weapon matchups, and every weapon in detail with its reloads.
- Every map: its own counters, the places of the kills and deaths, and what each player did on it.
- Sessions, last fights, kill streaks and server totals; `!zitro` shows the commands of the server by topic and finds one by a word.

**Rankings**

- The points ranking, plus ELO, MMR, Glicko-2 and OpenSkill ratings kept per mode family and combined in a Rating index with leagues.
- Seasons, achievements, badges and an optional HUD line.
- Inactive accounts keep their points (protection) or lose them slowly (decay).

**Match control**

- Team balance by rating and by form on the current map, with volunteers (`!switch`) and a log of every move.
- A map vote of its own, including Climb votes for random maps with filters and a map of the day.
- A score guard that takes back the team points the server hands out for things that are no play.

**Climb**

- Runs timed in server ticks from the first move to the capture, PURE and SAVE modes, coop maps and checkpoints with splits.
- Records with review by admins in the game or on the website, replays, a race marker, a trail and a ghost of the record.
- Climb points by map difficulty, and achievements of their own.
- Teleports, launch pads and boost zones an admin draws on a map on the website ([website/README.md](website/README.md#teleports-and-launch-pads)); `!showtele` shows them in the game.

**Accounts and data**

- Automatic identity by SteamID or hardware ID, optional passwords, e-mail codes and trusted computers.
- A journal and snapshots on disk, automatic backups, and a confirmation password for every destructive admin operation.
- JSON exports, a webhook, and MariaDB/MySQL: a copy for a website, or one live database for several servers.
- Server bridges that read the players and bullets straight from the server and spare the game thread.

**Website** (PHP, in `website/`)

- Players, profiles with each player's standing among the players of the server, rankings and seasons; servers with their current map, players and live chat; weapons; maps with previews, heat maps and statistics.
- Climb boards, run history and replays drawn in the browser (with the weather of the map), with server demos and background music; each climber's finished maps by difficulty; a live map of the running game.
- Sign-in with the game account or Steam, favourite maps and ratings with privacy choices, moderators and limits against flooding; players ask for a map in the rotation or for a coop mark, moderators decide, and the players get notifications (each kind with its own switch and sound); reports of runs and maps, with a CAPTCHA for visitors who are not signed in.
- Community: following players (each follower picks what to hear of: records, first finishes, personal bests, ranks, achievements, approved maps), lists of maps with stars, favourites and counts of visits and downloads, ratings of players on chosen servers, votes on the difficulty of Climb maps, requests to take a map out of the rotation, and the names of who decided a run and of who sent a map.
- Comments and messages: threads of comments under runs and maps with replies, votes and mentions; private messages with an inbox, archive and trash, live refresh, "typing" and read marks; an editor of BBCode and Markdown with a preview and emoji (no attachments); friends with invitations, blocks, and reports of comments and messages that the moderation decides, with answers to the reporters, warnings and mutes; sounds for messages and notifications that each member picks (the admin uploads more). In the game a player hears of new messages on the website, from whom and where to read them (also `!checkmessages`), and a joining player is greeted with the address of the website.
- An admin panel for Climb runs, map uploads (each map of a package into the rotation, onto the server only or rejected, without the sceneries it does not use, and onto other servers too), the map rotation (with a 30-second undo and its history), resets of map statistics after a backup, music, appearance, servers (with map files shared between the servers of one machine as hard links: the server with the lowest ID holds every file of them, and new files are linked by themselves) and security, and an optional tab with every map file of a server: previews with technical details, ratings, favourites, and downloads of one map or of the whole collection as one ZIP that resumes.
- English and Polish.

## Requirements

- Soldat Dedicated Server 2.8.2 (Soldat 1.7.1) with ScriptCore 3 and 32-bit library support: Windows x86, or Linux i386 with 32-bit glibc 2.34 or newer.
- Python 3.9 or newer for the installer, the optional map rotation worker and the optional archive server of the page Map archive.
- Optional: MariaDB or MySQL (InnoDB) for SQL-backed statistics, several servers on one database and the website.
- For the website: PHP 8.1 or newer with PDO MySQL, mbstring, iconv, zlib, ZIP and GD; APCu recommended; Apache or nginx; HTTPS for sign-in.
- For e-mails (codes of `/setemail` and `/forgotpass`, security notices, members' notifications): the website's mail worker with PHP's `mail()` (a local mail server such as Postfix) or an SMTP server; or, without the website, curl or sendmail on the game server.

[REQUIREMENTS.md](REQUIREMENTS.md) lists everything each part needs - the PHP extensions, the database versions, e-mail, the tools, building and the tests - with commands that check a machine.

## Quick start

1. Download `ZitroStats-Core-v<version>.zip` from the [latest release](https://github.com/TryHackX/ZitroStats-Core/releases/latest) and extract it into a staging directory outside the website's document root.
2. Stop the game server and install the game part with its kind (`climb`, `mixed` for Climb with fights, a game type `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`, or a mod `tw`, `ttw`, `rscs`) and a unique server number:

   ~~~sh
   python3 install.py game /srv/soldat/ctf --mode ctf --server-id 1
   ~~~

   On Windows run `py -3 install.py game "C:\Soldat Server" --mode ctf --server-id 1`.
3. Set `[NETWORK] Scripting=1` and `[ScriptCore3] AllowDlls=1` in `server.ini` and `[Admin] ConfirmPassword` in `settings.ini`, then start the server.
4. Optional: let the installer prepare MariaDB (`--db-setup create`) and install the website with `install.py web` (`--pack-server` adds the server that sends the ZIP archives of the page Map archive).

[INSTALL.md](INSTALL.md) ([po polsku](INSTALL-PL.md)) covers every option, the database, the website, the map rotation and upgrades from earlier releases. [Installation](#installation) below describes the files and a manual installation.

## Documentation

| Document | Contents |
| :--- | :--- |
| [INSTALL.md](INSTALL.md), [INSTALL-PL.md](INSTALL-PL.md) | Installation, database, website, map rotation and upgrades |
| [REQUIREMENTS.md](REQUIREMENTS.md) | Everything each part needs (game, database, website, e-mail, tools, building, tests) and how to check a machine |
| [settings.example.ini](settings.example.ini) | Every setting: what it does, its limits and its default |
| [STATISTICS.md](STATISTICS.md) | Every statistic, where it is shown and in which game modes |
| [DEVELOPER_API.md](DEVELOPER_API.md) | Reading ZitroStats data from other scripts |
| [website/README.md](website/README.md) | The website: what it shows, setup, several servers, security |
| [Example-configs/README.txt](Example-configs/README.txt) | Short examples for typical servers: the settings that differ from the defaults, and why |
| This file | How it works, commands, settings and troubleshooting |

---

## How it works

```text
Soldat game thread                        zitrostats_dll
------------------                        --------------
main.pas event handlers  --queue-->  engine thread: statistics, rules, commands
main.pas clock tick     <--queue--   output (console lines, HUD, broadcasts)
                                     IO thread: journal, snapshots, backups, logs, exports
                                     service thread: password hashing, e-mail, webhooks
                                     [optional] MySQL thread: the mirror, or the database of every server
```

How the exported functions behave:

- The event functions (`ZS_Ev_*`) and `ZS_Command` only put data into a queue and return. The engine applies them in order.
- `main.pas` opens every game tick with `ZS_Action_Begin` and prints what the library hands out: at most 4 lines or big texts per player, 24 of them in all, 2 team moves or kicks, 2 broadcasts, 4 server console lines and 8 line-of-sight questions (`Map.RayCast`) a tick, and nothing in the ticks Soldat runs back to back to catch up after a stall. A long answer such as a page of `!zitro all` arrives within a few ticks, well under a second.
- `ZS_Frame` comes first in every tick: with the [server bridges](#server-bridges) the library reads the players and the bullets of the server itself, and `main.pas` asks the properties only of the players it cannot read.
- `ZS_Init` reads `settings.ini` when the script starts.
- `ZS_Shutdown` applies the events still in the queue after startup completes, adds the time on the names of the players still on the server, writes the journal and waits for it; the next start replays it after the last snapshot, so a `/recompile` does not wait for a whole snapshot.
- The input queue retains every published event while the worker is busy. The text a player is sent waits in a queue of his own (see [Commands](#commands)); kicks, team moves and map changes are never held back by text.
- The developer API functions try a short lock once and never wait: when the engine holds it, they answer with the value they read last.

---

## Installation

The server folder after installation:

```text
soldatserver/
|-- nickreg/                         created on the first start
|   |-- zitrostats.zsdb              statistics snapshot (+ .prev = previous snapshot)
|   |-- zitrostats.<n>.journal       changes since the snapshot
|   |-- zitrostats.lock              prevents two servers from saving the same data
|   |-- accounts.bin, maps.bin       4.x data, if any: read for the import, never changed
|   |-- stats.json                   website export
|   `-- backup/                      zitrostats-YYYYMMDD-HHMMSS-<reason>.zsdb
|-- logs/zitrostats/                 balance.log, audit.log, suspicious.log, errors.log,
|                                    teambalance.log, teambalance-history.log, integrity.log,
|                                    crash.log, short-visits.log, not-saved.txt
`-- scripts/
    `-- ZitroStats-Core/
        |-- main.pas                 ScriptCore 3 bridge
        |-- config.ini               script settings for the server
        |-- settings.ini             private configuration generated by install.py
        |-- settings.example.ini     every setting with its explanation; the game does not read it
        |-- zitrostats_dll.dll       Windows library
        `-- zitrostats_dll.so        prebuilt Linux i386 library
```

The rest stays in the extracted release: `Example-configs/` (short example settings for typical servers), the documents, the website, the tools and `source_dll/`.

1. Run the game installer as described in [INSTALL.md](INSTALL.md). For manual installation copy `main.pas`, `config.ini` and the matching library to `scripts/ZitroStats-Core/`, then copy `settings.example.ini` there as `settings.ini`.
2. Make sure the script may load libraries:
   - `config.ini` of the script: `Sandboxed = 0` and `AllowDlls = 1` (already set)
   - `server.ini` of the server, section `[ScriptCore3]`: `AllowDlls=1`
3. Fit it to the game mode: `Example-configs/` holds a short file for each kind of server (deathmatch, survival realistic deathmatch, CTF, survival realistic CTF, teammatch, infiltration, hold the flag, pointmatch, rambomatch, several servers on one MySQL database, a website copy) with only the settings it changes; its `README.txt` has them in a table. Write the lines of the one that fits into your `settings.ini`, each into the section of the same name in place of the line with the same key. Do not copy the file over a `settings.ini` that is in use: the database, the password and the mode set there would be gone.
4. Set `[Admin] ConfirmPassword` in `settings.ini`. Resets, restores, merges and the other operations confirmed with `/yes` are refused until it is set.
5. Start the server. The console shows the library file with its SHA-256 and `[ZitroStats] <version> started, loading data in the background.`, then what the [server bridges](#server-bridges) found (`[ZitroStats] bridges: hooks: CreateBullet in place, HealthHit in place; memory: on, ...`), and one of:
   - `imported N accounts from ...` after a 4.x import (and lines for the maps and server records);
   - `N accounts, M maps loaded ...` with existing data;
   - nothing more on a fresh installation.

   After a 4.x import or on a fresh installation the first automatic backup follows at once: `backup saved: ...-auto.zsdb`.

   A `/recompile` (and a change of the game mode, which reloads every script) stops the library and starts it again. The game thread waits for shutdown. The worker drains the queued events and finishes the operation in progress, the time on the names of the players online is added and the journal is written (with `Engine = mysql` also the last exchange, subject to database and disk response times); then the data is read again from the snapshot and the journal, and admins in the game and the console hear `ZitroStats <version>: script compiled and running, loaded N accounts, M maps in X ms` once it is ready (nothing is said with nobody online). A `/recompile` in the middle of a map goes on with the match: the score so far is not counted again (no rounds, Hold the Flag points or a second `FIRST BLOOD!` out of it), and it is no new load of the map (`Loads` of `!mapstats`). What lives only in memory starts anew: the kill streaks and `!session` of the players online, `!lastfight`, the form of the players on the map and the locks of the team balance, an operation waiting for `/yes`. A `/recompile` while the data is still loading (the first seconds after the start) stops the load: nothing of it is written, and the next start reads the files again.

`main.pas` loads the library from `scripts/ZitroStats-Core/`. If you rename the folder, replace that path in the `external` declarations at the top of `main.pas`; the path must not contain spaces. Copies of `zitrostats_dll.dll` / `.so` left in the server root by version 4.x are not used and can be deleted; ZitroStats names them in the console at start.

Coming from 4.x: the old data is imported on the first start, when `DataPath` holds no ZitroStats 5 data yet (no `zitrostats.zsdb`, no `.prev`, no journal with changes). ZitroStats reads `nickreg/accounts.bin` (or `accounts.db` of the ScriptCore-only 4.x script when there is no `.bin`), `maps.bin` (or `maps.db`) and `server_records.ini`. The paths are in `[Database]`; the old files are only read, never changed. While importing:

- kill distances become meters (pixels / 14, as in the kill console);
- the weapon matchups that 4.x counted twice are removed (the console says how many);
- duplicate or invalid account numbers get new ones above the highest one;
- former SteamIDs, HWIDs and IPs are left out; the names are kept;
- damage dealt and taken are raised to at least the sum of the player's weapons, and the longest Barrett kill becomes the record of the Barrett.

The last check also runs on every load and on accounts from a shared MySQL database, so an account imported with lower totals is repaired once and saved; right totals stay as they are. If `accounts.bin` or `accounts.db` cannot be read, the console says `ERROR: import of ... failed` and nothing is saved: fix or remove the file and restart.

When you update, replace `main.pas` and the library together (use the prebuilt Linux i386 library or rebuild with `source_dll/build.sh`) and delete `main.psb` in the script folder if there is one: that is the compiled script of the old version, and the server may run it instead of compiling the new `main.pas`. On Linux `build.sh` writes the new library beside the old one and renames it over it: a running server keeps the library it loaded (it is pinned) and uses the new one after its next start. Never copy a `.so` over the one a running server loaded (`cp`): the server crashes. An older `settings.ini` works as it is: a section or key it lacks (such as `[Matrix]` or `[LastFight]`) takes its default.

---

## Commands

Commands work with `!` in the chat and with `/` as a command.

- **Passwords:** password commands only work with `/`; never type passwords in the chat.
- **Logging:** the server does not write `/` commands handled by ZitroStats to its console log. Even when the library does not start (`ERROR: zitrostats_dll could not be started`), `main.pas` still takes `/register`, `/login`, `/changepass`, `/setemail`, `/verifyemail`, `/forgotpass`, `/resetpass`, `/account`, `/removemypass` and `/zs_setpass`, so no password reaches the console log; the player hears `[ZitroStats] The statistics are off on this server now: the account commands do not work.`
- **Answers and limits:** a player may send `[Commands] CommandsPerSecond` (2) commands a second. Every player's answers wait in a queue of their own: while 300 or more of his lines still wait, a new command is answered only with `Wait a moment - your last answers are still being sent.` Lists that go through every account (`!topby`, `!topday`, `!topdayby`, `!zs_search`, `!server`, `!serverweapons` ...) come once per `HeavyCooldownSeconds` (5) per player and three a second on the whole server; a page of such a list (`/zs_next` ...) and a name looked for in every account (a player not on the server, by a part of his name) wait `SearchCooldownSeconds` (2) per player (`Please wait N s before the next search or page.`). Admins have no per-player wait, and the admins on the server have one list a second that no player can take.
- **`p` (player commands):** nothing for yourself, a name or part of it, or `#id` (account number). One letter is enough. The players on the server are searched first, the accounts only when none of them matches (`!stats al` shows `Alice`, who plays now, not an account called `Al`). The closest name wins: the whole name, then a name that begins with the text, then one with a word that begins with it, then any other; between two of the same kind the shorter name (`!rank u` finds `up`, not `hardkorowy koksu`), and between two accounts the one seen last. Name lists (`!zs_search`) are sorted the same way.
- **`pos`:** a position in the ranking. Every command whose name ends in `i` takes a position instead of a name (`!statsi 3`, `!wepi ak 3`, `!achi 3`), so a player whose nick is a number can still be looked up. The position is a place of the ranking `!toppoints` and `!topi` show: on a climb server that does not count combat (`[Climb] CountCombatStats = 0`) the PURE ranking of `!climbtop`, otherwise the ranking of the points.
- **Big numbers** are shortened the same way in every answer, signed point changes included, never wider than five characters: in full below 10 000, then `12.3k`, `123k`, `4.5M`, `456M`, `1.2B` (the HUD and the welcome line show the points in full).

### Player

| Command | Description |
| :--- | :--- |
| `!zitro`, `!help` | The commands by topic on one screen, the most useful of each first, and how to go on. Only what this server has (the game mode, the switches of `settings.ini`) and what you may use: an admin also sees the admin topics, a player without Steam the password commands. A climb server puts the topics of the run first. |
| `!zitro <word> [page]` | The commands for a word, one per line with a sentence on what each does, the best matches first: the topic (`top`, `stats`, `map`, `vote`, `weapon`, `rival`, `team`, `server`, `account`, `page`; on Climb also `run` and `time`), then the names, then the sentences. `map` and `maps` give the same, and Polish words work too (`mapa`, `ranking`, `bronie`, `konto`, `sezon` ...). A word nothing fits gets the topics and up to three commands with a name close to it |
| `!zitro <command>` | One command: how it is typed, what it does, an example, its other names and what the letters mean (`!zitro topby`). With `!` or `/` it is always the command, also when its name is a topic: `!zitro !map` |
| `!zitro all [page]`, `!zitro <page>` | Every command by topic, in pages |
| `!stats [p]`, `!statsi <pos>` | On Climb, points, maps, records and finishes. In combat modes, rank, tier, points, rating, K/D, accuracy, distances, matches and season. On Climb the position is a place of the PURE `!climbtop` list where the server does not count combat, of the points ranking where it does (as for every `i` command). |
| `!otherstats [p]`, `!otherstatsi <pos>` | Detailed combat statistics include damage, healing, kits, rivals, movement, feats and objectives. On Climb with combat recording off, opens the climb profile. |
| `!status [p]`, `!statusi <pos>` | Play time, protection days, account status and, for any player on the server, the statistics since joining; about a player who is not here it says so. On a climb server that does not count combat the time climbed in place of the play time and the protection |
| `!session rate` | 7.14.0: the balance of this visit per hour of it (points, kills, deaths, rounds won; the time counts from joining, spectating too). Not on a climb server |
| `!session [p]`, `!sessioni <pos>` | Statistics for the current visit. Climb shows timed attempts and finishes since joining with the current profile, time online, map and mode. Combat modes show kills, headshots, points, caps, wins and rounds. |
| `!lastfight [1-3]` | Your own last deaths since you joined, 1 = the last of the 3 kept: who killed you with what, a timeline of the hits you took and dealt - the same cells both ways: zone, the distance from where the shot was fired, the flight time of the bullet, the speed of the one who was hit and a dodge estimate -, who hurt you, what you dealt and whether it killed - also after your death -, points and assists. See **The last fight** below |
| `!rank [p]`, `!ranki <pos>` | Ranking position. On Climb the place and the points of PURE - the ranking of `!climbtop` and of the website - and next to them the place of the mode the player climbs in (SAVE, or COOP on a coop map) when it has points; the welcome line says the same |
| `!top [page]`, `!topp <page>` | Points ranking. On Climb with `TopCommand = map`, `!top` lists the best time per player on the map. |
| `!top <name>`, `!topi <pos>`, `!topme [p]` | Points ranking around a player or position (`!topme` around you, or around `p`). On Climb with `TopCommand = map`, `!top <map>` shows the map leaderboard and `!topme` lists your saved runs on the current map. |
| `!top <metrics>`, `!topby <metrics> [page]` | Ranking by up to 5 metrics, for example `!topby kd;acc`; `!topby` alone lists the common ones, [STATISTICS.md](STATISTICS.md) all of them. A share or an average made of too few (fewer than 100 shots for `acc`, 10 matches for `winrate` ...; `[Commands] MinSamplePercent` scales them) is `-` and listed last, and so is a rating (`skill`, `mmr`, `glicko`, `openskill`) without a rated match. `!top <metrics>` takes a metric by its whole name (a weapon by a whole word of its names); a player on the server called exactly like a metric is that player, and a text that names a metric only roughly is a player name - `!topby` takes beginnings and typos. A number is a page: `0` or a negative number the first, one past the end the last (as `!topp`, `!topmaps` and the climb lists); the number of a weapon's name is none (`!topby ak 47`) |
| `!topo` | Players on the server; on a climb server that does not count combat by their climb points (PURE), with their place on `!climbtop` - there a list that goes through every account (`HeavyCooldownSeconds`) |
| `!topskill [page]` | Ranking by the value of `RankingSystem` (MMR, Glicko-2 or OpenSkill) in the current mode's family (FFA, Team, CTF); with `RankingSystem = elo` the MMR list; none on a climb server that does not count combat (`!climbtop`) |
| `!topday`, `!topweek`, `!topmonth` `[page]` | Best players of the day, week, month. On a climb server that does not count combat the climbers of the day, the week (from Monday) or the month: the points of their approved runs since then, counted as `!topseason` counts a season |
| `!topdayby`, `!topweekby`, `!topmonthby` `<metrics> [page]`; the same: `!topday <metrics> [page]` ... | The same lists sorted by up to 5 metrics of that day, week or month (`!topdayby kdr;kills`), ties by the next ones, then by the points: `points`, `kills`, `deaths`, `kdr`, `hs`, `caps`, `wins`, `time`, `pace` (kills an hour). On a climb server that does not count combat `points`, `maps` (each mode counts), `finishes` (approved), `records` (runs that set one) and `time` (of the runs). `kdr` of fewer than 20 kills and deaths and `pace` of less than 10 minutes are `-` and listed last (`[Commands] MinSamplePercent` scales them). Without a metric, or with `help`, the metrics of this server |
| `!topseason [season] [page]` | Current season (also by its number, `1*` in `!seasons`), or an archived one |
| `!topseasonby [#season] <metrics> [page]`; the same: `!topseason [season] <metrics> [page]` | The running season, or with `#3` (or `3`) in front the archived season 3, sorted by up to 5 metrics: those of `!topdayby` without `hs`, which a season does not keep. On every climb server the metrics of climbing; an archived climb season has only `points` and `maps` |
| `!seasons [page]` | Every season, newest first, with its number, dates and podium (1st, 2nd, 3rd); the running season shows the current standings |
| `!zs_search <text>` (`!zssearch`) | Find accounts by name: the closest kind of match first (the whole name, its beginning, a word, a part), and within it the one seen last; the last visit with its date and hour (AntiFake has its own `!af_search`). On a climb server that does not count combat the climb points and the place on `!climbtop` |
| `!mapstats [map]` | Climb shows attempts, finishes, completion rate, resets, climbing time and the PURE record. Combat modes show play time, match leaders, team and weapon statistics and survival rounds where applicable. |
| `!heatmap [map]`, `!heat` | Picture of where kills and deaths happen on the map, with the flag bases and the three busiest spots in words |
| `!topmaps [page\|map]`, `!topmapsi <pos>`, `!topmapsby <metrics>` | Climb ranks maps by finishes by default. Use `capsasc` or `capsdesc` for finishes, or add `asc` or `desc` to `pure`, `save` or `coop` for approved record times (`pure desc` is `puredesc`). `!topmaps <map>` and `!topmapsi <pos>` mark their row `<*>`, the map being played is `<actual>`. Combat maps support metrics such as `lastplayed` and `lastloaded`, newest first. |
| `!mapplayerstats [map] [p]`, `!mapplayerotherstats [map] [p]`, `!mapplayerweapstats [map] [p]` | One player on one map: the rows of `!stats` and the sections of `!otherstats` in their places, with everything a record of one map keeps (the rank, the ratings, the season and the achievements belong to the account), and the weapon table of `!allweapons` for the map; `!mapplayerotherstats` also names the rivals he won the most points from and lost the most to. See **Per-map data** below |
| `!mapplayerrivals [map] [flag] [page] [p]`, `!mapplayermatchup [map] [flag] [page] [p]`, `!playerheatmap [map] [p]` | The same player on that map: whom he fought (kills, deaths, the points won from and lost to each of them and their difference, the damage both ways, the last fight), his weapon against the weapon of the other player, and where he killed and died |
| `!playermaps [flag] [page] [p]` | Every map of a player, the one played longest first: time, kills, deaths, K/D, matches won and lost, points, the last game; the last row adds them up |
| `!rivals [flag] [page] [p]`, `!versus [flag] [page] <p> [p2]` | The rivals of a player over all his maps, the most fights first, with the points won from and lost to each (`!rivals lost`: who takes the most points from you, `!rivals delta`: on whom you gain the most); two players head to head (you when `p2` is left out): all maps together, then one line per map |
| `!playermatchup [weapon] [flag] [page] [p]` | A player's weapon against the weapon of the other player over all his maps, in the tables of `!matchup` (the order `[p] [weapon]` works too) |
| `!maprivals [map] [flag] [page]`, `!mapmatchup [map] [weapon] [flag] [page]` | One map with all its players: the pairs with the most fights, with the points won - lost of the first player; the weapon duels of the map |
| `!mapweapstats [map] [flag] [page]`, `!mapwep <weapon> [map]` | The weapons of a map in the table of `!serverweapons`: the kills and picks the map counted (all time) next to the shots, hits, accuracy, headshots, damage, players and time of the players' records of the map; one weapon on a map in the style of `!serverwep`, with the duels of the map and the players with the most kills with it there; both with how far the weapons' hits there flew |
| `!server` | Climb shows attempts, finishes, total climbing time and the number of active maps. Combat servers show visitors, activity, totals and the hall of fame. |
| `!activity` | The whole week hour by hour: when players are on the server, the three busiest hours and the busiest day (on a climb server too, from `MinHumansForStats` players) |
| `!allweapons [p]`, `!allweaponsi <pos>` | All weapons of a player |
| `!allweaponsby <metrics> [p]`, `!allweaponsbyi <metrics> <pos>` | The same table sorted by up to 5 weapon metrics of `!topweaponsby`, for example `!allweaponsby acc` or `!allweaponsby kd;acc Alice` (several metrics joined by `;` or `,`, the player after them): best first by the first metric, ties by the next ones, and a weapon for which a metric means nothing (`-`, like the accuracy of a knife) last. The metrics stand right after the weapon, followed by the other columns of `!allweapons` as far as they fit. The kill distances, times to kill, picks and vest kills of the whole server belong to `!serverweaponsby` (a player's own distances and times to kill are in `!wep`); `!allweaponsby` alone or `!allweaponsby help` lists the metrics |
| `!serverweapons` | The same table for the whole server: every account added up, with the share of all kills and each weapon's share of the picks of its group (primaries, or the secondaries Socom, knife, chainsaw and LAW) in place of the deaths; the totals, the most picked primary and secondary, and the knives, grenades and explosives of `!allweapons` |
| `!serverweaponsby <metrics>` | The weapon table of `!serverweapons` sorted by up to 5 weapon metrics, every metric of `!topweaponsby` included (`!serverweaponsby picks`, `!serverweaponsby acc;kills`); `!serverweaponsby help` lists them |
| `!serverwep <weapon>` | One weapon for the whole server, with the best player, the best accuracy, the reloads, and the kill distances, times to kill, duels and picks of the server |
| `!wep <weapon> [p]`, `!wepi <weapon> <pos>` | One weapon in detail: hits, zones, damage, the reloads (see below) and the player's own kill distances, times to kill and vest kills (the whole server's: `!serverwep`; `!wep help` lists the weapons). A beginning or a part of a name is enough (`barr`, `sni`, `mini`) and a small typo is forgiven; a text that fits more than one weapon gets the list of what it could be |
| `!matchup [weapon] [page]` | Weapon against weapon results with the 95% range of the win rate, most duels first, in pages; a weapon counts as favored only when the whole range is above 50%. A weapon against itself (`AK vs AK`) is a row of its own, without a winner |
| `!topweapons [page]`, `!topweapons <weapon> [page]`, `!topweaponsby <metrics>` | Weapon rankings, by up to 5 metrics, the reload metrics included (`!topweaponsby` alone lists them); a weapon name instead lists the players who used it most |
| `!spree [p]`, `!pm [p]` | Sprees and multi-kills; in Pointmatch also the PM bonus |
| `!rambo [p]` | Rambomatch: bow kills, Rambo kills, time with the bow |
| `!achievements [p]`, `!achievementsi <pos>` | Unlocked achievements, five per line, and season badges |
| `!achlist [p]`, `!achlisti <pos>` | All 50 achievements (57 on a climb server, its 7 climb ones where it does not count combat - with any other the player has) with what they take, two per line, `[x]` = unlocked (listed first) |
| `!bal`, `!teams`, or just `bal` | Team balance: players, average strength and chance of every team, what the balance is doing, and your own strength (team modes). A chat line that is only `bal` counts too. On a climb server one line says that it has no team balance, also with `[Climb] CountCombatStats = 1` |
| `!switch` | Volunteer for the weaker team; allowed when it does not make the teams uneven. Not with a flag, in survival only while dead, and once a minute (a switch the balance asked for always goes). While another team change is on its way, `!switch` and `!join` say so: try again a moment later |
| `!join` | Spectators: join the team that needs a player |
| `!hud` | Show or hide the on-screen rank line |
| `!contact` | Contact text of the server |
| `!checkmessages`, `!newmessages` | New private messages on the website: how many, from whom and the address where to read them. The game also says it by itself after the welcome and when a new one comes (`[Messages] MessageNotices`), unless the player turned that off in its privacy on the website. A profile the website does not know yet is asked to sign in there once. |

**Aliases:**

| Alias | Same as |
| :--- | :--- |
| `!reginfo` | Sign-in instructions for the current player. Steam players use `/account`. HWID players see registration or sign-in guidance and the recovery commands configured by the server. |
| `!info`, `!credits`, `!autor`, `!tworca` | Aliases for `!zitro`. `/info` is the game's server info. `!commands` and `!cmds` belong to other scripts. |
| `!ranknum` | `!ranki` |
| `!today` | `!session` |
| `!toponline` | `!topo` |
| `!toprating` | `!topskill` |
| `!topmapsp <page>` | `!topmaps <page>` |
| `!serverstats` | `!server` |
| `!weapons`, `!weaponsi` | `!allweapons`, `!allweaponsi` |
| `!weaponsby`, `!weaponsbyi` | `!allweaponsby`, `!allweaponsbyi` |
| `!serverweps`, `!serverweaps`, `!srvweapons`, `!srvweps`, `!srvweaps` | `!serverweapons` |
| `!serverwepsby`, `!serverweapsby`, `!srvweaponsby`, `!srvwepsby`, `!srvweapsby` | `!serverweaponsby` |
| `!serverweapon`, `!serverweap`, `!srvwep`, `!srvweap` | `!serverwep` |
| `!weapon`, `!weap` | `!wep` |
| `!matchups`, `!matrix` | `!matchup` |
| `!playermatrix`, `!playermatrixi`, `!mapplayermatrix`, `!mapplayermatrixi`, `!mapmatrix` | `!playermatchup`, `!playermatchupi`, `!mapplayermatchup`, `!mapplayermatchupi`, `!mapmatchup` |
| `!mapplayerwepstats`, `!mapplayerwepstatsi` | `!mapplayerweapstats`, `!mapplayerweapstatsi` |
| `!mapweapsstats`, `!mapwepstats`, `!mapwepsstats` | `!mapweapstats` |
| `!mapweapon`, `!mapweap` | `!mapwep` |
| `!topweps`, `!topweaps` | `!topweapons` |
| `!topwepsby`, `!topweapsby` | `!topweaponsby` |
| `!pointmatch`, `!pm` | `!spree` (`!pm` only in chat: `/pm` stays Soldat's private message for admins) |
| `!ach`, `!badges` | `!achievements` |
| `!achi`, `!badgesi` | `!achievementsi` |
| `!achievementslist`, `!achievementslisti` | `!achlist`, `!achlisti` |
| `!weaponi`, `!weapi` | `!wepi` |
| `!teams` | `!bal` |
| `!ranking`, `!topplayers`, `!topall` | `!toppoints` |
| `!topseasons`, `!topseazons` | `!topseason` |
| `!maplist` | `!maps` |

More forms of the same kind: `!spreei <pos>` and `!ramboi <pos>` show the sprees and the Rambomatch record of a ranking position, and `!topid <slot>` shows the ranking around the player in that server slot (`!topid #id` around that account). Every per-map command that shows a player has an `i` form with the ranking position in place of the player, as the last number: `!mapplayerstatsi [map] <pos>`, `!mapplayerotherstatsi [map] <pos>`, `!mapplayerweapstatsi [map] <pos>`, `!playerheatmapi [map] <pos>`, `!mapplayerrivalsi [map] [flag] [page] <pos>`, `!mapplayermatchupi [map] [flag] [page] <pos>`, `!playermapsi [flag] [page] <pos>`, `!rivalsi [flag] [page] <pos>`, `!playermatchupi [weapon] [flag] [page] <pos>` and `!versusi [flag] <pos> [pos2]` (you when `pos2` is left out; three numbers are page, pos and pos2). In the name of a weapon command `wep` and `weap` are the same (`!weap` = `!wep`, `!mapweap` = `!mapwep`, `!topweaps` = `!topweps`, the table above).

**Reloads.** Soldat tells scripts nothing about reloading, so ZitroStats reads it from the ammunition of the weapon in hand: a magazine at 0 is being reloaded and the jump back to a full one ends the reload (the Spas-12 loads shell by shell). `!wep` shows how many reloads a player started and how many of them with rounds still in the magazine (the reload key throws those rounds away, and they are not counted as shots), how many ran through or were broken off by a weapon change, a thrown gun or a shot of the Spas-12, how long a reload takes against the time of `weapons.ini`, and how often the player was killed in the middle of one and how far that reload had got. The times come from `weapons.ini`, from `weapons_realistic.ini` in Realistic mode (also when a script or `/realistic` switches it) and from the file `/loadwep` loads. [STATISTICS.md](STATISTICS.md) says how every number is counted.

**Per-map data.** With `[Matrix] Enabled = 1` (default) ZitroStats keeps what every player did on every map, a record per account and map from the first event counted there (humans, while the statistics count). A record counts on its map what the account's own statistics count, as far as it can belong to one map: time, matches, results and rounds, kills, deaths, points, flags, shots, hits by zone, damage, healing and kits, times to kill, movement, the feats, the multi-kill medals, melee and explosives, teamkills, the weapons used there, the rivals (who killed whom, the points won from and lost to each other, the damage both ways, the last fight), the weapon matchups and where the kills and deaths were. What belongs to the account as a whole has no map: the rank and the points ranking, the Rating, MMR, Glicko-2 and OpenSkill, the tier and the league, seasons, achievements and badges, protection days, the spectator time, the totals of each game mode, the balance moves, the streak levels, the Mercy and Cheater medals and the Pointmatch bonus of `!spree`, and of `!rambo` all but the bow kills, the Rambo kills and the time with a bow. With `Enabled = 0` the views say that nothing is recorded.

**Old per-map data** (`[Matrix] MatrixPruneDays`, 90; 0 = never). The daily work at `[Inactivity] BalanceHour` deletes the records of an account that has not been on the server for that many days, with everything they hold: its counters on every map, its weapons there, its rivals (player against player, with the points and the damage), its weapon matchups and its heat cells. The console and `balance.log` say how many went. What stays: the account's own statistics (`!stats`, `!otherstats`, `!allweapons` ...), the maps' own data (`!mapstats`, `!heatmap`, the weapon matchups of the maps) and the rival entries the other players keep about the account, which go on showing its name; an account deleted altogether (`/removeolderthan`) takes those entries along. The views say how far back the data reaches: `Per-map data: counted since 5.5 while the statistics count; deleted after 90 days without play.` `[Matrix] MatrixMapPruneDays` (0 = never, the default) prunes by the map and by the rival as well, also for accounts that still play: the record of a map the account has not played on for that many days goes, and of the records that stay, the rival entries of opponents not fought for that many days. `/zs_status` shows how many records `[Matrix]` holds and about how much memory they take.

- **The words of a per-map command, in this order:** the map, when the first word names a map of the statistics (its exact name, else the closest name as `!map` finds it) and is not a number, a sort flag of the command, the start of a weapon's name (the commands that take a weapon) or exactly the name of a player on the server; then the weapon; then the sort flags; then the page number; then the player - or in an `i` form the ranking position. `!mapplayerrivals ctf_ash 2 Alice` is page 2 of Alice on ctf_Ash, `!mapplayerrivals lost Alice` Alice on the map being played, who took the most points from her first; `!mapplayerstats ctf_ash Alice`, `!mapplayerstats ash` and `!mapplayerstats Alice` all work. Without a map it is the map being played, without a player yourself. The lists still take the page after the player as well (`!rivals Alice 2`); a player whose nick is a number or a sort flag is found by his `#id`.
- **Sort flags:** `<command> help` lists them (`!rivals help`, `!maprivals help`, `!playermaps help`, `!playermatchup help`, `!mapweapstats help`), the title of a list says the order, and `asc` turns it round. The rivals (`!rivals`, `!mapplayerrivals` and the maps of `!versus`): `fights` (default), `kills`, `deaths`, `kd`, `delta` (points won - lost), `won`, `lost` (who takes the most points from you), `dmg`, `dmgin`, `last`. The pairs of `!maprivals`: `fights` (default), `dmg`, `points` (won both ways), `delta` (the most one-sided first), `last`. The weapon duels (`!playermatchup`, `!mapplayermatchup`, `!mapmatchup`): `duels` (default), `wins`, `losses`, `rate`. `!playermaps`: `time` (default), `kills`, `deaths`, `kd`, `points`, `wins`, `last`. `!mapweapstats`: `kills` (default), `picks`, `shots`, `hits`, `acc`, `hs`, `dmg`, `time`, `players`, `hitdist`, `longesthit`, `hitair`, `killair`.
- **Points won and lost against a rival:** a kill adds to the killer's entry of the victim the points it paid him and to the victim's entry of the killer the points it cost him - as they really moved, after the inactive-victim rule of `[AntiFarm]` and `[Ranking] MinimumPoints` (a victim at the floor loses less than his killer wins). With `[Ranking] SelfkillMode = zerosum` a selfkill under an enemy's fire moves its points the same way, without a kill or a death. Penalties of teamkills and selfkills (they go to nobody), the capture pool of Capture the Flag (the enemy team pays the capping team) and the daily balance of `[Inactivity]` are no rival's points. `Pts Delta` is the points won less the points lost.
- **The weapons of a map** (`!mapweapstats`, `!mapwep`): the kills with each weapon, their share and the share of the picks come from the map's own counters (all time, with `SharedMaps` those of every server); the shots, hits, accuracy, headshots, damage, time and players come from the players' records of the map, for the last `MatrixPruneDays` days of play. Both commands go through every record of the map, so they count toward the list limits like `!maprivals`.

The lists page with `/zs_next` and the others, in the order they were opened with.

**The last fight.** For every human on the server ZitroStats keeps what happened from `[LastFight] BeforeSeconds` (10) before each of his last 3 deaths to `AfterSeconds` (4) after it, or to the respawn: the hits he took and dealt, his kills and the notes of his HUD (points, assists, feats). Nothing of it is saved, a leave clears it, and bots keep none (a bot that hit or killed a player is in that player's record). The server's own kills (the end of a survival round, a team change) are no deaths here either. What is measured and what is estimated:
- the damage is the server's number, at most the health that was left; with `[Bridges] ServerHook` (default) the zone is the part of the body the server's own hit test chose; without it the zone comes from the damage, or is a guess of the hit model (`~head`) for weapons whose zones do the same damage;
- the hits he took and the hits he dealt have the same cells: the distance, the flight time, the speed and the dodge estimate of a hit belong to the shot and to the one who was hit;
- the distance is measured from where the shot was fired to where it hit, like the kill distance - never from where the players stand. With `[Bridges] MemoryReads` (default) the bullet itself says where it was made: exact for every shot, a bot's too, without `~`. Without the reading, a shot `main.pas` saw (a human's ammunition went down, or a grenade or a knife left his hand, with his position) gives it exactly. A shot nobody saw (a bot's, the stationary gun's) is worked out from the bullet at the hit and marked `~`: its velocity then, the speed it left the gun with (the weapon's speed in `weapons.ini` plus its `InheritedVelocity` share of the shooter's velocity) and Soldat's physics of a bullet (gravity pulls it every tick and it keeps 99% of its speed) lead back to the gun. That is exact while the shooter kept his pace from the shot to the hit and a few meters off when he did not; a bullet slowed by a body or a wall reads as a longer shot. Nothing is worked out for the Spas-12 (too slow for its gravity), explosions, flames, blades and thrown knives;
- the flight time is the time since the bullet was made (a grenade: from the throw to the blast); without the reading it follows from that distance and the bullet speed of the weapon, with the drag of Soldat's bullets (or from the ticks the worked out bullet flew), and explosions and thrown knives have none; flames and blades never have one;
- the speed is that of the one who was hit - the player himself, or the one he hit -, from his velocity at the hit, which `main.pas` sends with the hit;
- `Dodge (est.)` reads the flight time: under 0.25 s `no` (nobody reacts that fast), up to 0.4 s `hard`, longer `maybe`, `(still)` when the one who was hit stood still (under 2 m/s); blades, explosions, flames and thrown knives get no estimate (`melee`, `blast`, `flame`, `thrown`);
- `(mate)` after a name marks a teammate, and `assist` marks who met the assist rule of `[Mechanics]` (`AssistSeconds`, `AssistMinDamagePercent`) at the death.

`DeathSummary = 1` sends a player two console lines a moment after each death (when the seconds after it are over, or at the respawn): the killer, the weapon, the distance and zone of the hit that killed, the killer's hits and damage by zone, who else hurt him and the points lost, then what he dealt; not to a player who went to the spectators. `Enabled = 0` records nothing and `!lastfight` says it is off.

### Pages

Lists remember what you opened:

| Command | Page |
| :--- | :--- |
| `/zs_next` (`/zsnext`) | Next |
| `/zs_prev` (`/zsprev`) | Previous |
| `/zs_page <n>` | Page n |
| `/zs_first` (`/zsfirst`) | First |
| `/zs_end` (`/zsend`) | Last |

The pages of `!zitro` are such a list too; `!zitro` alone and `!zitro <command>` have no pages and leave the list you opened before. `/zs_next` on the last page shows the first one again, and `/zs_prev` on the first page shows the last. The underscore may be left out (`/zsnext`, `/zspage 3` ...). The plain `/next`, `/prev`, `/page` and the like are left to other scripts: ZitroStats does not answer them.

### Account (optional)

| Command | Description |
| :--- | :--- |
| `/register <password> <password>` | Protect your account with a password |
| `/login <password>`, `/login <name\|#id> <password>` | Log in; the computer becomes trusted for `TrustedDeviceDays` |
| `/changepass <old> <new> <new>` | Change the password |
| `/setemail <address>`, `/verifyemail <code>` | Add an e-mail address for password recovery |
| `/forgotpass [name\|#id]`, `/resetpass <code> <new> <new>` | Reset a forgotten password with a code sent by e-mail |
| `/account`, `/account untrust`, `/account trust on\|off` | Account status; forget all trusted computers; let this account trust computers or not (only with `AllowTrustChoice = 1`) |
| `/removemypass <password>` | Take the password off your account (only with `AllowPasswordRemoval = 1`) |

These commands exist for players without Steam. A Steam account needs no password: it is found by its SteamID, and `/account` only says that it is a Steam account. Commands with a password work only with `/`, never in the chat.

### Admin

Admin commands that take an account accept `#id`, an account number or the exact name.

| Command | Description |
| :--- | :--- |
| `/zs_status` | Library status: accounts, maps, journal, whether anything is saved (and why not), with `mysql-primary` whether the database answers and how many changes wait, the records of `[Matrix]` and about how much memory they take |
| `/zs_status <p>`, `/zs_statusid <id>`, `/zs_statusi <pos>` | Account audit: SteamID, IP, HWID, number of stored aliases, password state, masked e-mail |
| `/zs_search <text>`, `/searcha <text>` | Also finds accounts by former name, `#id`, IP prefix, HWID or SteamID (as a `/` command only: `!searcha` in the chat is refused, since the server shows every chat line to all players) |
| `/resetplayerstats <p>`, `/resetmapstats [map]`, `/resetserverstats` | Resets |
| `/resetallplayersstats`, `/resetallmapsstats` | Full resets |
| `/removeolderthan <days>` | Delete the accounts without a password not seen for that many days (at least 30) - Steam accounts too, as they cannot have a password. Accounts with a password, accounts with protection days and players online are kept. The confirmation says how many go, how many of them are Steam accounts and how many as old stay; on a climb server also how many runs (with their replays) and records of maps go with them. With nothing to delete nothing is asked |
| `/zs_merge <#from> <#into>` | Merge two accounts (skipped if `#from` is online when confirmed). The result keeps the identity of `#into` - its SteamID, computer and password; a Steam account is never merged into one without Steam (use the other order); when only `#from` has a password, it goes to `#into` with its trusted computers (not with `Engine = mysql-primary`: set one with `/zs_setpass`). What `#from` has on the website (favourites, lists, friends, messages) stays behind: a merge in **Admin → Server data** takes it along. The confirmation says whose identity stays |
| `/zs_unregister <#id>` | Remove the password, e-mail, reset codes, lock and trusted computers of a registered account; a player waiting to log in on it plays on |
| `/zs_setpass <#id> <password>` | Set a password (only as a command, never in chat; needs `/yes`; not for Steam accounts; the password rules apply; ends a lock and removes all trusted computers) |
| `/zs_fixpoints`, `/zs_fixpoints apply` | The one-time repair of the points the daily balance and check points paid before 5.8 to accounts that only joined (see [Repairing the points paid before 5.8](#repairing-the-points-paid-before-58-zs_fixpoints)). Alone it only shows what would change: the accounts and points of each of the three rules and the 10 biggest changes. `apply` makes a `before-fix-points` backup, then lowers the points, lists every change in `logs/zitrostats/fixpoints-<date>.csv` and writes one line to `audit.log`. No `/yes`; it runs once: afterwards both forms only say when it ran (a second run would take back the check points paid out since) |
| `/yes <password>`, `/no` | Confirm or cancel a pending operation |
| `/zs_backup`, `/zs_backups`, `/zs_restore <file>` | Make a backup, list the 10 newest, restore one |
| `/zs_backups plan` | 7.14.0: when the next automatic backup is due and the rules that keep them (a plan, not a check of the files) |
| `/zs_fightbudget` | 7.14.0: the fight log against both limits - size (70% of `MaxSizeMB`) and age (`KeepDays`) -, which one trims first and whether trimming works |
| `/zs_save` (`/zs_sync`), `/zs_reload`, `/zs_export` | Write changes now, reload `settings.ini`, write the JSON export now |
| `/zs_suspects`, `/zs_perf` | Suspicious kill series; timing of the library |
| `/zs_mirror` | 7.15.0: the copy to the website - building or writing a batch, the last good one, failures in a row, the next try, the live sample; no error text, address or query (the website copy only, not the game's own store) |
| `/zs_matrixpreview [days] [map days]` | 7.15.0: what the pruning of the matrix would take today with these limits (`MatrixPruneDays` and `MatrixMapPruneDays` unless given): records, and the rivals of the records that stay. Counted only, once in 10 s |
| `/zs_perf delta` | 7.14.0: the last minute of the library - events, average time, dropped events, deferred polls |
| `/bal`, `/bal off`, `/bal on` | Team balance: the best change now (protected players only to even the numbers); pause or resume the automatic changes and the placing of joins |
| `/mix` | New teams: a random line-up evened out for the best chances, different every time (see [Team balance](#team-balance)) |
| `/swap <p> <p>`, `/move <p> <team>` | Swap two players, or move one to `alpha`, `bravo`, `charlie`, `delta` or `spec` (or `1`-`5`); `p` = slot number, `#id` or a part of the name (`/swap` takes one word per player, so a name with a space is given by its slot). A slot that does not exist or is empty, a name that fits nobody or several players, two players of the same team, a spectator - each is said in so many words |
| `/balinfo` | Balance details: settings, every player's strength and form, predictions and the last decisions |
| On a climb server | No team balance, whatever `[Climb] CountCombatStats` says: `/bal`, `/mix`, `/swap` and `/balinfo` say so in one line, as `!bal` does, and `/move` takes a player only to `spec` or to the climbers' team (`[Climb] Team`; with `Team = 0` the teams with starts on the map) |
| `/zs_mapvote [cancel]` | Map vote: the settings and the vote that runs; `cancel` ends it |
| `/zs_maps [rescan]` | The maps folder, its files Linux may not load and the maps of the list without a file; `rescan` reads the folder again. The folder is named from the server folder (`maps`), one elsewhere by its last folders (`...\soldat\maps`) |
| `/balexclude <p>` | The balance does not move this player until they leave; the same command again lifts it |

Resets, restores, merges, `/zs_unregister`, `/zs_setpass` and `/removeolderthan` need confirmation with `/yes <password>` (see [Files, backups and admin safety](#files-backups-and-admin-safety)). An admin of the website resets the statistics of one map (the button on its page) or of all maps of a server (**Admin → Server data → Resets**) without `/yes`: the library takes the request at its next copy to the database, writes the same backup first and tells the admins and `audit.log`, with `web:<name>` as the admin. Commands typed in the server console or sent with Soldat Admin work too, and their answers appear in the console. Admin rights a player gets or loses while he plays (`/adminlog`, Basic-Extended's `/steamadmin` or `/adm`) reach ZitroStats within a second: the notices to the admins follow them.

Whatever runs in the background says when it is done, to the admin who asked: `/zs_save` ("All changes are written"), `/zs_backup` (the file, its size and the number of accounts), `/zs_export` (every file written, with its size), `/zs_reload` (and every line of `settings.ini` it could not use), a restore, and every operation confirmed with `/yes`. A failure is said the same way.

---

## Points

- **Kill:** `MaxPointGive / (MinimumPointDivider + Divider ^ ((killer points - victim points) / PowerDivider))`, rounded and at least `MinPointGive`. Beating a stronger player gives more.
  - The victim loses the same amount, but never below `MinimumPoints`.
  - A victim already at that floor loses nothing, while the killer still gains.
- **Teamkill:** no points, no kill for the killer and no death for the victim (they count as a teamkill and a death by a teammate); `TeamkillPenalty` can take points from the killer.
- **Killed by the server:** in Survival the server kills players itself (a team change mid-round, the end of a round, the players still standing after a capture). That is no death and no selfkill, and the killing spree goes on in the next round. Only the server's own hit counts so: 4000 (1000 through a vest) on the player in the tick he asked to enter a team, or without a bullet at the end of a round. The same hit from a script (`Player.Damage(V, 4000)`: Basic-Extended's `/slay`, `/killall`, bleeding out, the team-kill punishment) is a real death and counts as a selfkill.
- **Selfkill:**
  - A selfkill is never a kill for anybody and never a death, only a selfkill.
  - `SelfkillMode = zerosum` (default): the human enemy who last hit the player within `AssistSeconds` earns what the player loses: `SelfkillAssistShare` % (default 50) of the points a kill would have paid, taken only down to `MinimumPoints`. Without such a hit (or when that enemy's account records no statistics) the penalty below applies.
  - `SelfkillMode = penalty`: `SelfkillPenalty` points are always lost.
  - Penalty points leave the pool; the daily Check Points pays the missing sum back to active accounts (at most 25 points per account per day).
- **Inactive victim:** a player who has not moved or fired for `InactiveVictimSeconds` is inactive.
  - Repeated kills of the same inactive player by the same killer give 100%, 50%, 25% and then 0% of the points (`InactiveVictimMultipliers`, applied after the minimum).
  - The count starts again once the victim is active.
  - `InactiveVictimSeconds = 0` switches the rule off.
- **CTF capture:**
  - Every human enemy with statistics pays `CapPoolPoints` into a pool, but only down to `MinimumPoints`.
  - The capper receives `CapWinnerSharePercent` of it and the human teammates share the rest; without teammates the capper gets everything.
  - If nobody paid (`CapPoolPoints = 0`, no human enemies, or all of them at `MinimumPoints`), and for captures in Infiltration, the capper gets `FlagScoreFallbackPoints`. Holding the flag in Hold the Flag pays no points.
- **Suspicious series:** many kills of the same victim on a nearly empty server are written to `suspicious.log` and shown to admins (`[AntiFarm]`, `/zs_suspects`). Points are not changed.
- **Match results:** wins, losses, draws and ratings count for players who played at least `MinParticipationSeconds` and `MinParticipationPercent` of the match (on all teams together) and are still connected at its end.
  - The win or loss goes to the team a player played for longest. The ratings count every team the player played for, by the share of the time spent there (a part under 5% is left out), so a player the balance moved half way is rated half for each side.
  - Only a match that reached the time or the score limit counts, unless `CountAbortedMatches = 1`.
  - In team modes, leaving a match the team lost can count as a loss (`LeaverCountsAsLoss`).
  - In FFA the player with the best score (ties: fewer deaths) wins and everybody else loses; it needs at least two players, and when nobody is ahead every player gets a draw.

Statistics (kills, points, damage, flags, play time, results and ratings) are only recorded while at least `MinHumansForStats` human players, not counting spectators, are in the game. Against farming on an almost empty server, `MinTeamPerSide` can also require that the two strongest teams are filled, and `MinFFAHumans` how many players a free-for-all needs (both 0 = off). Time alive and the longest life have their own limit, `MinHumansForSurvival`, and a last stand of a Survival round needs `[Mechanics] LastStandMinPlayers` (3) players in the round.

**/pause.** While the game is paused, no time played, alive, with a weapon or with a flag is counted, the match does not grow longer and the team balance waits; when it goes on, inactivity, camping and the windows of assists, multi kills and spawn kills skip the pause. The HUD and a map vote go on.

---

## Ranking systems: ELO, MMR, Glicko-2, OpenSkill

The points above are always kept and `!top` always ranks by points. ZitroStats also calculates an MMR, a Glicko-2 and an OpenSkill rating for every account after every counted match. Each rating is kept separately for three families - FFA (DM, PM, RM), Team (TM, INF, HTF) and CTF - so a CTF specialist is not judged by deathmatch results (`RankingFamily`).

`RankingSystem` selects which rating is used by:

- `!topskill` and the `skill` metric of `!topby`;
- the skill value in `!stats`;
- the JSON export (`rating_system`, `skill_ffa` / `skill_team` / `skill_ctf`).

Because all ratings are calculated all the time, switching later keeps their history.

### `elo` (default)

The classic ZitroStats points. They reward activity as well as skill: somebody who plays a lot gains points even with average results. Simple and familiar for players. `!topskill`, the `skill` metric and the `skill_*` export keys then use the MMR of the current mode's family, and `!topskill` says so.

### `mmr`

The match rating of `[MMR]`: every account starts at `Start` (1500) and a finished match moves it by `Step` times the difference between what the result was and what the ratings expected, using the **average rating of each side**, not single players. Beating a stronger team therefore pays more than beating a weaker one, and the first `PlacementMatches` games move 2.5 times faster, like the placement matches in Heroes of the Storm. In free-for-all modes every player is measured against the average of everyone else in the match.

### `glicko2`

After every match each player's rating is updated from the result:

- **Rating** - the estimated skill, starting at 1500.
- **Deviation (RD)** - how sure the system is. It starts at 350, shrinks with every rated match and grows again for every day without one, so a returning player's rating adapts faster.
- **Volatility** - how consistent the player is.

In FFA modes every pair of players in the match is compared by score. In team modes each player is compared with the average rating of each opposing team. The ranking uses the conservative value `rating - ConservativeFactor x RD`, so a new player is not placed high after a few lucky games. Glicko-2 measures skill, not play time: playing more does not raise the rating by itself.

### `openskill`

A Bayesian system based on the Plackett-Luce model, comparable to Microsoft TrueSkill. Every player has a skill estimate *mu* and an uncertainty *sigma*. After a match all players, or all teams, are ordered by result, and the estimates move according to how surprising the order was. The ranking uses `mu - 3 x sigma`. OpenSkill handles more than two teams and uneven team sizes.

Which one to choose:

| System | Choose it for |
| :--- | :--- |
| `elo` | The familiar points system; rewards activity |
| `mmr` | Match rating that follows the strength of the side you beat, in the style of Heroes of the Storm |
| `glicko2` | A well-known skill rating that separates skill from activity |
| `openskill` | Team play and several teams |

### The Rating index and leagues

`RatingMode` decides what the "Rating" in `!stats`, `!topby rating`, the tier limits and the exports mean:

- `skill` (default): only how somebody plays - accuracy, kill ratio, headshots, won matches and objective work - on a scale of roughly 0 to 100. An account with few kills and deaths is pulled toward the lower baseline, so one lucky evening does not read as mastery, and the points balance never moves the value.
- `gamemode`: the ZitroStats 4 index, weighted per game mode and multiplied by the points.
- `unified`: one formula for every mode, also multiplied by the points.

**Tiers** (Bronze, Silver, Gold ... Grand Master, the lines of `[Ranks]`) follow `[Ranking] TierBy`:

- `points` (default): the points decide, like the ranking itself, so a higher place in `!top` never has a lower tier than a place below it;
- `rating`: the Rating of the current game mode decides (`RatingMode` picks its formula) - a badge of how somebody plays, which can differ from the order of the points;
- `mmr`, `glicko2`, `openskill`: that rating of the family of the current game mode, against the columns `MinMMR`, `MinGlicko` and `MinOpenSkill` of the tier line;
- `both`: points and Rating;
- `all`: every limit the tier line gives.

A tier line is `Name, MinPoints, MinRating, Color, MinGlicko, MinOpenSkill, MinMMR`; a line without the limit the chosen measure needs is skipped, and the last line takes everybody who reaches no other.

**Leagues** are calculated at start and once a day, whether or not they are shown. Every account with at least `PlacementMatches` matches (with `Source = mmr` the MMR matches of the mode family it plays most, with `rating` all its won and lost matches) is ordered by `[Leagues] Source` - `mmr` (default, as in Heroes of the Storm: the MMR of the mode family the account plays most) or `rating` (the Rating index for that family's mode, so the map being played does not matter) - and cut into the tiers of `[Ranks]` by `Percents`, counted from the top: `2,8,20,...` puts the best 2 % into the first league, the rest up to 8 % into the second and so on, and the last league takes everybody left; each league is split into `Divisions` steps, 1 being the best. `!otherstats` always shows the league; with `Enabled = 1`, `!stats` and `!rank` show "Gold 3" in place of the plain tier, and an account that is still in placement says so.

---

## Team balance

`[Balance]` in `settings.ini` evens the teams of Teammatch, CTF, Infiltration and Hold the Flag. Deathmatch, Pointmatch and Rambomatch have no teams. The teams of Teammatch are `TeammatchTeams`: `auto` (Alpha, Bravo, and Charlie and Delta once two players play in them: one player alone in an empty team pulls nobody after him), 2, 3 or 4. For an ordinary two-team teammatch set `TeammatchTeams = 2`.

**How strong a player is.** The balance starts from the player's rating of the current mode family (`Skill = mmr` by default; `glicko2`, `openskill` or `points` work as well). A rating from few matches is pulled towards the median of the server (`UncertaintyGames`), and a player without an account yet counts as the median. On top of it comes the form on the current map: every kill between two teams is a small Elo duel (`FormStep`), captures and returns add to it, and the form counts more with every minute played (`FormFullMinutes`). `Method = global` uses the rating only, `Method = map` only the form, so every map starts even and the chances are not acted on in its first `MapWarmupMinutes` (uneven numbers are).

**How strong a team is.** Every `SkillPerDouble` (400) rating points above the median double a player's weight; a team's weight is the sum, and its chance to win is its weight raised to `SizeImpact` (1.5) against the other teams. The number of players counts by itself: five average players against four have 58%. The Alpha/Bravo record of the map is a factor as well (`UseMapBias`), a player who does not move counts with `AfkFactor`, and bots count with the rating of the `BotSkill` percentile of the server.

**Joins.** Before a player enters a team, `main.pas` asks the library (`OnBeforeJoin`). The player keeps the chosen team if it is at most `JoinTolerance` percent points worse than the best one and the numbers stay within `MaxCountDiff`; otherwise the player goes to the team that needs a player and is told why. A player in a team who wants to switch to the stronger one stays where they are. With fewer than `MinPlayers` humans in the teams no strength is judged and no lock holds: a player keeps the chosen team unless the numbers would end up more uneven than `MaxCountDiff` and than they are (then a new player goes to the smallest team, one who plays stays) - three players may play the strongest alone against the other two. A player who leaves a team the mode does not have (Charlie or Delta in CTF, INF and HTF, e.g. after an admin's `/setteam3` when another script moves him out) is placed in the team the balance prefers; he is never kept there. Two players joining in the same moment are placed one after the other. A new player whose account is not known yet is placed as the median; once the account is known (`JoinReviewSeconds`) the join is looked at again, and a clearly wrong one is corrected before the player has done anything. Soldat 2.8.2 puts a joining player at a spawn point of the team they clicked before it asks the scripts, so a player placed in another team is moved to a spawn point of that team on the next tick (not in survival, where the join kills the player and the round starts them at the right base).

**Corrections.** Every `CheckSeconds` the balance looks at the chances, once at least `MinPlayers` humans play in the teams (with fewer, joins and switches only keep the numbers even):

- A team above `Threshold` (60%) for `SustainSeconds` (45), or teams further apart than `MaxCountDiff` players for `LeaveGraceSeconds` (20, a new player often fills the gap), need a change.
- With `Volunteers = 1` the stronger team (with uneven numbers, the bigger one) is asked first, when one player's switch can even the match: `!switch` within `VolunteerSeconds` moves the first player whose switch helps, right away (in survival only the dead are asked, and they switch while dead). Uneven numbers get their own call, even when the chances had one a moment before. With equal numbers a single switch cannot help (three against three would become two against four), so the balance goes on to a swap at once.
- Otherwise the balance picks the move or swap that brings the chances closest to even, counting what it costs the players: a dead player costs less than a living one, a fresh player less than one who has played in the team for a long time. A change for the chances has to reach `Target` (55%) or gain `MinGain` points, and it may hand the advantage to the other team only within `Target`. A fix of uneven numbers only has to bring the numbers closer; of those moves it takes the one that leaves the chances closest to even.
- The chosen player changes team at the next death (`MoveOnDeath`), at the latest after `PendingMaxSeconds`. Once one half of a swap is done, the other half follows at once, so a swap never leaves three against one; when the map changes in between, the swap is finished on the new map. Any other planned change ends with the map, and its players are told. In survival a living player is never moved: the change waits for the death; a count fix or a swap under way waits for it as long as it takes, any other change is dropped after three minutes.
- Never moved: bots, excluded players (`Exclude`, `/balexclude`), a player whose move is already on its way, and a living flag carrier. A flag carrier's move waits for his death: taking a flag does not cancel a count fix or a swap under way, and when only a flag carrier can even the numbers, he changes team at his next death.
- Protected only while somebody else can go: the player with the best form of the team on this map (`ProtectTop`) and players moved in the last `ImmunityMinutes`. A change for the chances never moves them; uneven numbers do when no free player can even them, the cheapest protection first - the best form before a recent move, and a recent move whose way back is still locked (`LockMinutes`) last.
- A moved player cannot go back for `LockMinutes`. Leaving the server and coming back within `RejoinMemoryMinutes` keeps the lock, the form and the team, so leaving does not help anybody to change sides. A player who changes team in the middle of a match is rated for each team by the share of the time played there; the win or the loss goes to the team played longest.
- No changes in the last `MinTimeLeftSeconds` of a map, when the score is decided, after `MaxMovesPerMap` changes, or within `CooldownSeconds` of the last change (10 seconds when the numbers are uneven). A `!switch` counts here only when it evened the match; a switch that only turns the sides around uses up no change, starts no cooldown and does not restart the count of a lasting imbalance. A player may `!switch` once a minute, unless the balance asks his team for a volunteer.
- A planned change that is dropped - its player left or went to the spectators, an admin moved somebody, `/balexclude` - is told to the players who waited for it; when that leaves the numbers uneven, the balance looks for another change at once, without a new grace time. `!bal` shows who moves next and when, whether `!switch` would take you and where to, and why nobody can be moved when that is the case.

**Admin commands.** `/bal` makes one change now. A swap that is half done is finished; otherwise the players of a planned change count as free, and the plan is dropped only when `/bal` has found a change to replace it. With uneven numbers `/bal`, like the balance, moves a protected player when nobody free can go; when nobody can be moved at all it says who is protected and why, and a planned change stays. `/bal off` and `/bal on` pause and resume the automatic changes and the placing of joins; `/bal off` drops a planned change. `/mix` makes new teams of everybody except bots, excluded players, flag carriers and players whose move is on its way (see below). `/swap` exchanges two players and `/move` puts a player in a team (or with the spectators), both at once; a living flag carrier is not moved, and the admin is told so. In survival `/bal`, `/mix`, `/swap` and `/move` change a living player only at the next death, and the admin is told so, because the server kills a living player who changes team; `/move` to the spectators works at once. `/balexclude` keeps the balance away from a player until they leave (a change planned for them is dropped), and `/balinfo` shows the settings, every player's strength, the predictions and the last decisions.

**Map start.** `MapStartSeconds` (2) after a new map starts - by then the players whose game does not have the map have dropped out to download it (they come back as new players, placed where one is needed), and the players who are still loading stay in their teams and can be moved; a shorter wait moves players while they still pick their weapons at the spawn: `MapStart = fix` makes the fewest changes that even the teams, `shuffle` looks for the best split with a price on every change (both only when the teams are uneven), `mix` gives every map new teams, and `keep` does nothing. In survival the start is left alone, because the server kills a player who changes team.

**Mixing the teams.** `/mix` and `MapStart = mix` do the same: the players are dealt into the teams at random forty times, each line-up is evened out by moves and swaps, and one of the fairest is picked at random - within four points of imbalance of the best one found and never beyond `Target` (unless no line-up gets there). So a mix is always as fair as the balance itself would make it, and two mixes in a row give different teams. The same teams under the other names are no new teams: of the two ways to name them, the one that moves fewer players is used, so a mix never sends everybody across to play with the same mates. After the mix the balance goes on watching the match as usual. A mixed player may not change back for `LockMinutes`; a mix at the start of a map is nobody's own move, so it gives no immunity from the balance and does not count in `Balance Moves`.

**Tuning.** After every completed two-team match that one side won the balance compares its prediction with the result. `/balinfo` shows the Brier score (0.25 is a coin flip, lower is better), the result by predicted chance, and after 30 matches the `SizeImpact` and `SkillPerDouble` that would have predicted this server best; `AutoTune = 1` uses them after 50 matches. The last decisions are in `logs/zitrostats/teambalance.log`, the recorded matches in `teambalance-history.log`.

**Other balancers.** Turn off other balancing scripts such as cube: two balancers move players against each other, and ZitroStats warns about a `cube` script folder at start. The same goes for `[Teams] AutoBalance` of Basic-Extended: keep it at 0 while `[Balance] Enabled = 1` - ZitroStats may refuse a move it makes, and Basic-Extended announces the move anyway. The server's own `Balance_Teams` may stay on. An admin's `/setteam` is carried out as typed. A player in a team the balance does not count (Charlie or Delta in CTF, INF and HTF, or alone in an unused team of Teammatch) hears from `!switch` that the balance does not even his team: he changes it from the menu.

---

## Map vote

`[MapVote]` in `settings.ini` runs its own map vote inside the library - `!v`, `!nextmap`, `!lastmap`, `!randommap`, `!map`, `!votemap`, `/votemap`, `!maps`, `!allmaps` and `!searchmap` - so a vote fits the same account system, statistics and page browsing (`/zs_next` and the rest) as everything else, and a server needs no separate map-vote script. `Enabled = 0` leaves these commands to another script and lets Soldat's own map vote run as usual; `/map` and `/nextmap` always stay the server's own admin commands.

**The maps.** A vote asks for a map of the server's own maps list first, then, with `AllowAnyMap = 1` (default), a map of the maps folder as well (`MapsFolder`, empty = the server's own `maps` folder, two levels above the script folder). A text is matched to a name the same way everywhere: the whole name, then its beginning, then the beginning of a word (names split at `_`, `-` and spaces), then any part of it, and between matches of the same kind the shorter name, then the order of the list or the folder. The maps folder is read at the start, every `RescanMinutes` and on `/zs_maps rescan`, on a thread of its own; it catalogs every `*.pms` file whatever case the extension is written in, and flags one not spelled exactly `.pms` - on Linux, where file names are case sensitive, the server looks for exactly `<name>.pms` and such a file may not load. The maps list itself is followed as it changes: after `/addmap`, `/delmap` and `/loadlist`, and once a second for a change another script makes with `Game.LoadList` or `MapsList.AddMap`/`RemoveMap` directly.

**A random order.** `ShuffleMapList = 1` puts the maps list in a random order at every start of the script (the server's start, `/recompile`); an admin's `/randomizemaplist` (or `/shufflemaplist`) does it at any time, with the map vote on or off, and a change of the rotation from the website (which loads `mapslist.txt` again) is followed by a new shuffle. The map that runs keeps its place in the list - the server goes on from it, so the next map is a random one - and every other map goes to a random place. The list is written to `mapslist_random.txt` in the server's folder and loaded with `/loadlist` (`Game.LoadList` in `main.pas`): `mapslist.txt` stays as it is and is the list of the next start; `/addmap` and `/delmap` after a shuffle change `mapslist_random.txt`, the list loaded.

**The vote.** A player starts a vote with `!nextmap`, `!lastmap`, `!randommap` or `!map <part>` and votes yes with `!v` or F12; `/votemap <map>` (also what the vote menu and F12 send) starts or joins a vote the same way. The players on the teams count for a vote, and so do the spectators with `CountSpectators = 1` (default); with 0 a spectator counts only for a vote they start or vote for, as one of its voters and a yes. It needs `MinPlayers` players able to vote, none in the first `BlockAfterChangeSeconds` of a map or with less than `MinTimeLeftSeconds` left (only on a map with a time limit), and the player who started it waits `StarterCooldownSeconds` before starting another; after every vote of a map the next one waits `GapSeconds` (60), whoever starts it (a vote that a map change or a script reload ended leaves no pause) - players taking turns cannot keep a vote, and with it Soldat's vote dialog that blocks kick votes, on the screens all the time. A vote already running, or a kick vote a player started, is voted on or waited out instead of starting a new one. A kick vote another script starts with `Game.StartVoteKick` (Basic-Extended's `[AntiCheat] VoteKick`) is not seen by ZitroStats: a vote of the map replaces it on the screens, and while ZitroStats' vote runs (`Game.VotePercent` 200) such a kick vote cannot pass - keep `VoteKick` at 0, or let that script wait while `Game.VotePercent` is 200. It passes once `VotePercent` % of the players who may vote said yes - alone on the teams, at once, without ever showing on the clients' screens - and otherwise fails after `VoteSeconds`, or ends early once nobody eligible to vote is left. While it runs, `main.pas` shows it to the clients as Soldat's own vote: it sets `Game.VotePercent` to 200 so Soldat itself never lets it pass by itself, and puts back what it was before (or `RestoreVotePercent`, when the value from before is not known - a stuck 200% left by a stopped script or an old map vote is cleared the same way) once Soldat's own vote dialog is gone; that dialog always shows 20 seconds on the clients, whatever `VoteSeconds` says. A script reload (a `/recompile`, or a change of the game mode) ends a vote that is running. The map changes within a few seconds of passing; a vote for the next map of the list moves the list on (`Map.NextMap`), any other map is set directly (`Map.SetMap`). `VoteStarts`, `VotesPassed` and `VotedIn` of `!mapstats` count these votes directly - see [STATISTICS.md](STATISTICS.md) for exactly how.

| Command | Description |
| :--- | :--- |
| `!v`, `!vote` (or F12) | Vote yes for the map being voted |
| `!nextmap`, `!nm` | Vote for the next map of the maps list |
| `!lastmap`, `!votelast`, `!votelastmap` | Vote for the map played before this one |
| `!randommap` | Vote for a random other map (restricted to the mode's style with `FilterByGameStyle`) |
| `!map [map]` | Alone: the map being played, the next and the last map, and the vote running, if any. With a name or a part of it: vote for that map |
| `!votemap <map>`, `/votemap <map>` | Vote for that map (`/votemap` also what F12 and the vote menu send) |
| `!maps [page\|map]` | The maps list, the map being played marked; below it the next and the last map. With a map (its name or a part of it, found as `!map <part>` finds it): the page that has it, the map marked `>name<` |
| `!allmaps [page\|map]` | Every map of the maps folder, `*` for one not in the maps list. With a map: the page that has it, the map marked `>name<` |
| `!searchmap <part> [page]` | The maps of the maps list and of the maps folder whose name holds the text, in the order the vote searches: the maps list first, then the maps only the folder has, and in each the whole name, its beginning, the beginning of a word, any part, the shorter name first, then the order of the list or the folder - so the first one is the map `!map <part>` finds. `!searchmap ctf_` lists every ctf_ map; `[ ]` marks the map being played and `*` a map that is not in the maps list, as in `!allmaps`; a space may stand for the `_` of a name. `!searchmap` alone says how it is used |
| `!lists [text] [page]` | The public map lists players made on the website for this server, popular first: `#12 Title (34 maps, 3 pins) - Author`. With a text, the lists whose title or author holds it. Needs the website's tables (`[MySQL]`); the lists are read every 5 minutes |
| `!list <number> [page]`, `!maplistid <number> [page]` | The maps of a list in the grid of `!allmaps` (`*` = not in the maps list, `[ ]` = the map being played); maps without a file on this server are left out and counted |
| `!resflag`, `!resflags`, `!fixflag`, `!fixflags`, `!flagfix`, `!resetflags` | A vote to put the flags back at their spawn points (Capture the Flag and Infiltration), for a flag that lies where nobody can reach it or that a blast or a fall moved, even a little inside its base. It follows the rules of the map vote (`VotePercent`, `VoteSeconds`, `MinPlayers`, `GapSeconds`, `StarterCooldownSeconds`) but runs in the chat only, without Soldat's vote dialog: `!v` or `!resflag` (or `!fixflag`, `!fixflags`) again votes yes. A flag somebody carries stays with its carrier; every other flag goes back to a spawn point of its kind in the same object slot, as the server's own return of a flag does it. Needs `main.pas` 7.5.4 |
| `!randomlist <number>` | Vote for a random map of a list: one with a file, of the style played (`FilterByGameStyle`), not marked broken, not the map being played, and with `AllowAnyMap = 0` one of the maps list. Needs `RandomMapCommand` as well |
| `/zs_mapvote [cancel]` | Admin: the settings and the vote that runs; `cancel` ends it |
| `/zs_maps [rescan]` | Admin: the maps folder, its files Linux may not load and the maps of the list without a file; `rescan` reads the folder again. The folder is named from the server folder (`maps`), one elsewhere by its last folders (`...\soldat\maps`) |

Every player command above can be switched off on its own in `[MapVote]` (`VoteCommand`, `NextMapCommand`, `LastMapCommand`, `RandomMapCommand`, `MapCommand`, `VoteMapCommand`, `SlashVoteMap` for `/votemap`, `MapsCommand`, `AllMapsCommand`, `SearchMapCommand`, `ListCommands` for the three commands of the map lists, `FlagResetCommand` for `!resflag` and its other names `!fixflag` and `!fixflags`): switched off, it gets no answer at all, so another script may answer it instead. `/zs_mapvote` and `/zs_maps` are admin commands and always work, even with `[MapVote] Enabled = 0`.

**Troubleshooting.**

| Problem | Cause and fix |
| :--- | :--- |
| A vote passed but the map did not change | Check the map's file (`/zs_maps`): on Linux the server looks for exactly `<name>.pms`. |
| `!allmaps`, or a vote of a map outside the maps list, finds nothing there | The maps folder was not found: set `[MapVote] MapsFolder` in `settings.ini`, then `/zs_reload` (`/zs_maps` says so too). |

---

## Climb

Enable Climb in the `[Climb]` section of `settings.ini` to time runs on each map.

**Automatic approval.** In the Climb admin panel, select manual review to check every new finish. For automatic approval, select TOP 1 or TOP 3 and set the protection time in seconds. The reference is the manually approved personal best at the selected place on the same map and in the same category (PURE, SAVE or COOP). With a reference of 50 seconds and 3 seconds of protection, times of 45, 50, 52 and exactly 53 seconds all require review. A clean 55-second finish qualifies for automatic approval. If there are too few verified places for the selected rule, the finish goes to review. Automatic results cannot move the reference. Existing installations keep their configuration until an administrator selects a policy.

**A run.** It starts with the first move after a spawn - left, right, jump, jets or a grenade, or the soldier pushed more than 4 pixels off the place he stands (another player's blast, a slide off a ledge), read from the server's memory in the tick it happens ([Bridges] MemoryReads) - so standing at the start costs no time. Most start points hang above the ground, and that fall belongs to the run: without a key it does not start the clock, but the clock starts with its ticks (a fall of more than 100 pixels or 100 ticks runs the clock by itself). A run ends with the capture of the flag; the capture sends the player back to the start at once (`RespawnOnCapture = 1`, as R) - in `OnFlagScore` itself, before Soldat puts the flag back into its base, so nobody standing there takes it again (on a map whose two flags stand together that happened in the same tick). Soldat's own check of mass flag cheats (`server.ini` `AntiMassFlag=1`) starts a kick vote against a player who takes the flag in its base and captures within a second - every run of a short climb map; `main.pas` stops that vote on a climb server, the console says so at the start, and `AntiMassFlag=0` turns the check off altogether. The time is counted in ticks of the server (60 a second) and shown as `m:ss.mmm`; a `/pause` is not in it. The reload key **R** starts again at once: the library sees it in the same tick and `main.pas` respawns the player before the tick is over, without a death on the scoreboard (`ResetMethod = kill` kills instead, and the respawn time of the server follows). A respawn clears the keys and the client sends the R it still holds a moment later: that is no new press - R counts again only once it was let go (and a quarter of a second after the last reset at the earliest), so holding R never respawns a player again and again. `!r` starts over as well. A death ends the run, and so does a map change. With `FixedStart = 1` every respawn is at the first active spawn point of the player's team (Soldat 2.8.2 takes the place from `OnBeforeRespawn`), so maps with several spawn points start every run at the same place. After a map change and after joining the player's own game, or the server, may still pick another start: `main.pas` puts him back to the first one then (for 10 seconds after a map change, 3 after joining, three times at most; whoever walks off on his own is let go). A run that does not start near a spawn point of the climbers (`StartRadius`) is not timed.

**Two modes on one map.** Every player picks his mode with `!mode` (a change starts over; a new player has `DefaultMode`):

- **PURE** - no saves. The times go to `!top`, and a finish changes the map (below).
- **SAVE** - `!s` (or the `SaveKey`) saves where the player stands: alive, on the ground for `SaveMinGroundTicks`, slower than `SaveMaxSpeed`, without the flag - the library checks it on the soldier of the next tick. R and a death take him back to his last save at once (`main.pas` respawns him there through `OnBeforeRespawn`), `!prev` to the save before, and R held for `FullRestartHoldTicks` starts over. The run goes on through the loads, its time counts from the start, a player keeps `SaveSlots` saves, and they go with the run (a finish, a map change, a change of the mode). The times go to `!top save`, and a finish changes no map.

**Records.** The best time of every account on every map is kept, with the runs it started and finished there; the map counts its runs, finishes and resets, the seconds climbed and the first account that ever finished it (when that run is rejected or deleted, the oldest run that counts takes its place), and the account its own runs. A finish tells the player the time, the difference to his best and his place; who else hears it `AnnounceFinishes` says (all, records and first finishes, or none).

**Review with settings.ini.** Each saved finish has its own run number. In this mode, `Review = wr` (the default) sends new map records to an admin, `top3` sends the first three places and `all` sends every finish. With `off` the rank-based check is disabled; a run waits as well when it is `ReviewImprovePercent` better than the record, shorter than the time an admin set for the map (`/climb_mintime`), has a jump between two ticks longer than `MaxStepPixels` (a teleport), or is a record without a replay. A run with a `/pause` in it waits as well. A waiting time counts, marked `?`, until an admin decides: `/climb_approve <run>` (also a run rejected by mistake: its time comes back when it is better), `/climb_reject <run> [reason]` (the player goes back to his approved best before the run, and to the run of that best; a coop run: every member of the squad), `/climb_delrun <run> yes` (without `yes` it only shows the run: with it the replay and the demo go too). The admins on the server hear about every run that waits; `/climb_pending` lists them, `/climb_run <run>` shows one. `ReviewSource` says who decides: the game, the website (below) or both.

**Replays.** The game thread keeps a tape of every climber - place, speed, keys, aim and stance of every tick, from the server's memory. Every finished run is written as `<run>.zrep` into `ReplayPath` (`RecordReplays`, at most `ReplayMaxMinutes`; the format is described in `source_dll/zs_climb_replay.pas`; version 2 keeps the speed of every tick, the files of version 1 are still read). A replay stays as long as its run; with `ReplayKeepDays` (0 = always, the default) the replays and cut demos of older runs are deleted once a day, except those of a best or approved time, of the best of the season, of a record, of a run that waits and of a rejected one. With `LinkServerDemos = 1` every finished run also names the demo the server records (`AutoRecord=1` in `server.ini`, section `[GAME]`) and the second its run starts at; `DemoKeepDays` deletes the server's own demos no run names after that many days (0 = never).

**Replays in the game.** `!replay` starts a theatre session with `!watch`, `!replay pause`, `!replay restart` and `!replay stop`. Spectators select the cyan bot to follow it. `!ghost pb` and `!ghost wr` start a race against a recorded run. `[Climb] ReplayBots` limits the two tracks together and `ReplayIdleSeconds` controls the timeout. Both bots end half a second before the runner took the flag and go back to the start, so the flag stays for the players; the server's spawn protection, which they keep where the library reads the server's memory (`[Bridges] MemoryReads`), changes nothing about that. A script recompile on the same map resumes a living SOLO runner in PURE or SAVE, including the tape, checkpoint progress and saved positions. The handoff is local to the running DLL and only applies when the server rebinds the same player during startup.

**Points.** `!climbtop` ranks the players by the points of their times. A time on the board of a map is worth the base of the map's difficulty (`TierBase`, set by `/climb_tier`) x (0.5 + 0.5 x (record / time) ^ `TimeExponent`), so the record gets the whole base; the places 1, 2, 3 and 4-10 get `RankBonus` percent on top on maps at least `RankBonusMinFinishers` players finished. Only the best time of a player on a map counts, so finishing an easy map again and again adds nothing: the points are the state of the boards, worked out again whenever a board changes. SAVE times are worth `SavePointsPercent`. `!mapinfo` suggests a difficulty from the runs it takes to finish a map, once 5 players tried it (`AutoTier = 1` uses it for maps without one).

**Checkpoints.** `/climb_cp add [radius]` puts a checkpoint where the admin stands (`CheckpointRadius`), `/climb_cp del <n>`, `list`, `clear yes` (`clear` alone lists them); `audit.log` keeps the places of those taken away. A run counts only when it passed all of them in their order; the time to each one is told against the player's best and the record, and kept with the best runs (splits).

**Race marker, trail, ghost.** `!race wr` (or `pb`) shows a `WR` (`PB`) in the world, only to that player, above where the record (his best) was at this moment of his run - computed on the game thread from the replay of every tick and moved `RaceRefreshTicks` (10 times a second). `!trail` shows dots along the way of the record, one every `TrailSpacing` pixels: `TrailPoints` of them at once, a few behind the player and the rest ahead, moving on with him. `Ghost = 1` (`/climb_ghost on|off`) lets a dummy bot named after the record run it over and over: every tick the library writes the record's place, speed, keys and aim of that tick into the bot's soldier in the server's memory, before the server moves the soldiers - the server moves it one step and sends it to the clients like any bot, so it follows the way of the record to the pixel with the steps, jumps and jets of its keys, and no forced position is ever sent (checked on Soldat 2.8.2). The server sends the moves of a bot only when its keys change (every `T1_Delta` ticks of `soldat.ini` at most), and between two packets every game moves the bot by its keys alone - a human's way is no way of keys, so the ghost would jump back onto it at every packet (8 to 11 pixels in a demo of the game); the ghost therefore presses the flag-throw key, which does nothing without a flag, every other time the server may send, and goes out as often as a human player. The way it runs, like the way of the race marker and the trail, is smoothed: the server moves a human between the packets of his game and puts him where his game says when one comes, so a packet a tick early or late is a step of nothing or two steps in the server's memory - about one tick in five, measured against a demo of the player's own game; a triangle of 7 ticks takes them out (one tick in 300 left) and keeps the way within a pixel of the game's. The replay files keep the places the server had. Without the memory reading it falls back to playing the keys and putting the bot back on the way when it strays more than `GhostSnapPixels`. Its run ends before it comes `GhostFlagGuard` pixels near the flag it could take (in its base - from the flags' spawn points of the map until the bases are reported - or where a climber dropped it), and always half a second before the moment the record took the flag. A record of replay version 2 gives the ghost the very speed the runner had in each tick (the server steps it from there as it stepped him, and every game guesses its next places from it); an older record the move to its next place; should it take one all the same it dies at once. It takes a slot, and it is not used on nade maps nor on maps with kits it would take. A ghost that is gone (a flag lay at its start, somebody kicked its bot, no slot was free) joins again after 30 seconds, five times in a row at most; then the next map or `/climb_ghost on` brings it back.

**Playback source.** For a run with a cut Soldat demo in `RunDemoPath`, the library reads the runner selected by the demo camera. It takes position, velocity, movement keys and aim from the recorded updates at their original demo ticks. The live replay HUD identifies this source as `[SDM]`. Older runs with only a tape show `[ZREP]`. Removing or replacing a replay dummy uses SC3's silent kick. The website opens a multi-player F8 recording on its first recorded camera target when that player has a movement track. The .sdm download uses the currently followed player.

**Coop maps.** On a map an admin marked `coop` the flag makes the run of the team: from its grab at its base - the team's time starts with the run of the first carrier - every carrier, the way he took the flag (straight lines from grab to drop, upwards counts double), the time he held it, the passes (a throw another player catches within 5 seconds) and the capture. The capture gives the squad its time (every member gets the time on the coop board) and every member his part of the run, which `!coop` shows; a squad is one place in `!top coop`, and its points are shared by those parts (`!climbtop coop`). A flag that went back to its base starts a new chain. A coop map is never changed by a capture, so the next squad can go.

**The map.** A finished (timed) PURE run changes the map to the next one of the maps list after `AdvanceDelaySeconds` (as a capture did on the old climb servers) - the library changes it, while `main.pas` sets the score limit of the server high (`ScoreLimit`, 99), so a capture never ends a map by itself. The only player in a team reads `press R to stay` with the announcement: R before the change keeps the map. With `WelcomeMaps` (names separated by commas) an empty server waits on an easy map: when nobody has been in a team for `WelcomeAfterMinutes` (5) and nobody joined within the last minute, the map changes to one of these at random. A map a vote or an admin asked for on the empty server stays until somebody has played on it or its time is over, the maps list goes on where it was, and `!lastmap` is the last map somebody played on. With `[Climb] Team = 0`, Alpha and Bravo are available according to the active team spawns in the map. Players choose their side when both have starts. Each side has its own COOP flag chain and clock. Values 1 through 4 force a single team. Team balance is off, the score guard takes no capture without opponents back, and the kills, deaths and points of combat do not count (`CountCombatStats`: a fall is no selfkill). With `CountCombatStats = 0` the lists and places of the points are those of the climb points (PURE, `!climbtop`, as on the website: the points to a millionth, then the records, then the account number) - `!topo`, `!zs_search`, `!topday`, `!topweek`, `!topmonth` and the position of every `i` command -, `!topdayby` and the other lists by metrics take the metrics of climbing (`points`, `maps`, `runs`, `records`, `time`), and the commands of combat (`!rambo`, `!spree`, `!wep`, `!allweapons`, `!serverweapons`, `!matchup`, `!rivals`, `!heatmap`, the `!mapplayer...` views, `!bal` ...) answer that the server counts climbing. The HUD is two texts (`HudLayout = split`): the running time, big and on a layer of its own (`TimerLayer`, `TimerX`, `TimerY`, `TimerScale`), and a small line at `[HUD] X` and `Y` with the mode (with the saves), the personal best and the record of the map in that mode (on a coop map the time of the team's chain and the squad of the record; `[HUD] DefaultOn = 1` shows both to new players). `HudLayout = line` puts the time into the line. Big notes in the middle of the screen (`Notes`) tell a finish, a checkpoint, a save and the next map, and the first spawn of a visit says how a run goes (`SpawnHint`). `/climb_hud` names the places of all these texts, `/climb_hud preview` shows an admin a sample of each. The running time is `m:ss.mmm` (`HudTimer = ms`): the engine publishes the tick the run started, and the game thread counts the time from the server's own tick and sends the line every `HudTimerTicks` (3 = 20 times a second) - Soldat has no text that counts by itself on the client, so a running time is a text sent again and again (`tenths` and `seconds` send less). After the finish its exact time stays on the clock until the next run. `[LastFight]` is off on a climb server: a death is a fall.

**The website.** `JsonPath` (`nickreg/climb.json`, with every export) holds the players by points (`rank` is the place on `!climbtop`, 0 for an account with SAVE or coop points only), every climb map with its difficulty, checkpoints and best `JsonTop` times in each mode, the runs that wait and the last bests (with their splits, demos and coop squads). The walls of every climb map played go to `nickreg/climb/maps/<map>.json` (polygons, colliders, spawn points: enough to draw a replay). With `[MySQL]` on, `MySQLTables = 1` writes `zs_climb_maps`, `zs_climb_times`, `zs_climb_runs`, `zs_climb_mapgeo` and (`ReplaysToMySQL`) `zs_climb_replays` with the `.zrep` files. The walls of every climb map played before (`nickreg/climb/maps`) go into `zs_climb_mapgeo` with the first whole pass, so a website can draw every map, not only the ones that ran while the copy was on. A website decides runs by inserting a row into `zs_climb_decisions` - `server_id`, `run_id`, `action` (`approve`, `reject`, `delete`, or `recheck`: a run approved by itself waits again), `reason`, `admin` - and sets maps with `run_id` 0, `map_name` and `action` = `tier` (`value` 0-6), `kind` (`normal`, `nade`, `coop`, `broken`), `mintime` (seconds) or `ranked` (`value` 1 or 0), as `/climb_tier`, `/climb_type`, `/climb_mintime` and `/climb_ranked`, and marks many maps at once with `rankedbulk` (`value` `rotation`: every map of the maps list that is not broken, `tiered`: every map with a difficulty from an admin, `clear`: none); the library applies it within a pass of the copy (`MirrorIntervalSeconds`) as an admin's command in the game would be - journal, `audit.log`, the admins on the server told - and writes `applied_at` and `result` (`ok: ...` or `refused: ...`). `ReviewSource = game` leaves the table unread, `web` lets only the website decide (without `[MySQL]` and `MySQLTables` it falls back to `both`). Changes of `settings.ini` from the website come the same way through `zs_settings_requests`; the library stays the only writer of the records. The rights of the database user of `website/` come from `install.py` (`database --role web`, or the statements `grants` prints); a website of your own that only decides runs needs to read `zs_climb_*` and to insert into `zs_climb_decisions`. The folder `website/` is a website, ready to use (PHP with `pdo_mysql`): the climb maps, every run with its replay drawn on the map, the climbers, the players, and an admin panel for the runs that wait and the maps - its `README.md` says how to set it up.

| Command | Description |
| :--- | :--- |
| `!top [save\|coop] [map] [page]`, `!times` | The times of the map that runs, or of another map: place, player, time, the gap to the record, finishes and attempts, the date (coop: the squads). With `TopCommand = points` `!top` stays the points ranking |
| `!toppoints [page\|player]` | The ranking of the points. Where combat does not count (`CountCombatStats = 0`) it is the climb ranking, as `!climbtop`, and `!topp`, `!topi` and `!topid` (and `!top` and `!topme` with `TopCommand = points`) show its page or the place of a player, marked; with combat counted it is the ranking of combat (`!top` of other servers) |
| `!topruns [save\|coop] [map] [page]` | Every saved run of a map, the fastest first: each timed finish with an account has its own entry, including repeats slower than the personal best, with the gap to the fastest run, the run number and the date; `?` waits for a check, `~` was replaced while waiting, rejected runs never show |
| `!topmeall [save\|coop] [p] [page]`, `!mytimes` | The saved runs of a player (you without `p`) on the map that runs, the fastest first, below the best time, the place on the board and the gap to the record. `!topme` is this on a climb server with `TopCommand = map` (elsewhere it stays your place in the points ranking); `!mytimes` always |
| `!wr [map]` | The record of a map and the second best |
| `!mytimes recent [save\|coop]` | 7.15.0: your typical time on the map that runs: the median of your last 10 approved finishes on its route (a COOP run counts for its squad), the best of them, and once 20 are there how the 10 before compare. Only to you |
| `!pb [save\|coop] [p]` | A player's best time on the map that runs: place, gap to the record, finishes and attempts (COOP: a squad is one place) |
| `!mapinfo attempts [map]` | 7.14.0: what counts as an attempt (`AttemptMinSeconds`, `AttemptMinDistance`, `AttemptsPerMinute`), with the attempts, finishes and restarts of the map |
| `!routeinfo` | 7.14.0: the checkpoints and the tele set of the map now, and whether your best time (PURE, else SAVE) was made on them - whether the times compare |
| `!mapinfo [map]` | Kind and difficulty (and the suggested one), attempts, finishes, resets, the players who tried and finished it in PURE, the time climbed, the first finish, the checkpoints |
| `!climb [p]`, `!cstats [p]` | A player's climb: points and place, SAVE and coop points, the maps finished in any mode of those tried (each map once) and the records of every mode (with `RankedMaps = marked` of the maps that give points), the places 1-3 of every map and mode, attempts, resets, time climbed - the numbers of the profile on the website |
| `!climbtop [save\|coop] [page\|player]`, `!ctop` | The players by the points of their climb times; with a name the page with the place of that player, marked |
| `!cmaps [page]`, `!unbeaten [page]` | The climb maps played here with their record and your place; those nobody finished in PURE mode |
| `!rankedmaps [page]`, `!maprankedlist`, `!rankedlist` | The maps of the maps list that give points (`[Climb] RankedMaps`: with `all` every map but the broken ones, with `marked` the maps an admin marked), each with the difficulty its points use; `(n?)` = no difficulty from the admins yet (`!randomeasy` and `!randomhard` go by theirs) |
| `!recent [page]` | The last runs that set a personal best |
| `!randommapunplayed` (`!randomunplayed`), `!randomuncaped` (`!randomuncapped`), `!randomuncapedall` (`!randomuncappedall`), `!randomuncapedhere` (`!randomuncappedhere`), `!randomunfinished`, `!randomeasy`, `!randomhard`, `!randomrated`, `!randomchase`, `!randomranked` (`!maprandomranked`) | A vote for a random map of the list that fits: you have no attempt there; you never finished it; nobody finished it; nobody of the players here finished it; you tried and never finished; difficulty 1-2; difficulty 3-6; 4 stars or more on the website; your best within 10% of the record; it gives points (`!rankedmaps`). The chat says why it was picked. Broken and coop maps and the current map are left out |
| `!mapday [vote]`, `!daymap` | The map of the day and its board of today (PURE, the best time of every player); `vote` starts a vote for it |
| `!coop [run]` | On a coop map the chain of the flag now; else the parts of the last coop run, or of a run |
| `!coopme <run> <run>` | 7.14.0: your part of two approved COOP runs of one map side by side: share, time with the flag, passes, time |
| `!race [wr\|pb\|off]`, `!trail [wr\|pb\|off]` | The race marker; the dots along the way of the record (or your best). Without its replay on the map they say so and show once there is one |
| `!replay [wr\|pb\|#run\|p] [save]`, `!replay pause\|restart\|stop` | A bot shows you a run of the map that runs: the record (also without a word), your best, a run by its number or the best of a player, with `save` in SAVE mode |
| `!watch` | Go to the spectators and watch your replay |
| `!ghost [pb\|wr\|off]` | A bot runs your best (or the record) along with you: it starts with your first move and is back at the start when you are. `!replay` and `!ghost` share one bot, for one player at a time |
| `!showtele`, `!tplist` | The teleports, launch pads and boost zones of the map as text in the world for 30 seconds (again hides them); their places as a list. Both with `[Climb] Tele = 1` |
| `!topby climbpoints` (`climbmaps`, `climbrecords`, `climbruns` = attempts, `climbfinishes`, `climbtime`) | The climb metrics of `!topby` (on a climb server only): the climbers who have it, a tie by the records and then the account number, with the columns of `!climbtop`. A server that does not count combat lists `achievements`, `badges` and `spec` the same way and no metric of combat |
| `!r`, `!reset` | Start over (the saves go) |
| `!mode [pure\|save]` | The mode to climb in. A change starts over, so alone it switches to the other one only while there is little to lose: with saves, or on a run longer than 5 seconds (`AttemptMinSeconds` when that is more), it says so and which command switches |
| `!s`, `!save` | SAVE: save where you stand |
| `!l`, `!load` | SAVE: back to the last save (as R) |
| `!prev` | SAVE: the last save goes, back to the one before |
| `/climb_type <map> normal\|nade\|coop\|broken` | Admin: the kind of a map (a coop map is not changed by a capture; a broken map is left out of the random votes and gives no points). This command and the next three take the whole name of a map; a part of one changes nothing and lists the names it fits |
| `/climb_tier <map> <0-6>` | Admin: the difficulty of a map (0 = not rated, 1 Easy ... 6 Godlike); the points of the map follow at once |
| `/climb_ranked [<map> on\|off]` | Admin: whether a map gives points with `[Climb] RankedMaps = marked` (the website: **Admin → Climb maps**); every account is counted again at once. Alone: the setting and the number of marked maps |
| `/climb_mintime <map> <seconds>` | Admin: a faster run of the map waits for a check |
| `/climb_cp add [r]\|del <n>\|list\|clear yes` | Admin: the checkpoints of the map that runs |
| `/climb_pending [page]`, `/climb_run <run>` | Admin: the runs that wait; one run with its marks, replay, demo and decision |
| `/climb_pending age` | Admin, 7.14.0: how long the runs wait (up to 24 hours, older, the oldest) and how many have a replay |
| `/climb_approve <run>`, `/climb_reject <run> [reason]`, `/climb_delrun <run> [yes]` | Admin: decide a run (not with `ReviewSource = web`). A player on the server reads what happened to the run, with the reason you wrote |
| `/climb_ghost [on\|off]` | Admin: the ghost of the record; without a word: whether it runs, and what it waits for |
| `/tele_off`, `/tele_on`, `/tele_reload` | Admin: the teleports, pads and boost zones of the map that runs off, and on again (it stays so for this map); read their file (`climb-teles.txt` in `DataPath`) again - the answer names the first line it cannot read, and a file with such lines is kept as `climb-teles.txt.bad` before the game writes it again |
| `/climb_hud [preview]` | Admin: the layers, places and sizes of the texts of a climber; `preview` shows a sample of each on your screen |

The times and runs are records of their own in the snapshot and the journal (`REC_CLIMB_TIME`, `REC_CLIMB_RUN`): a library older than the climb module reads the files and skips them - and its next snapshot leaves them out, so make a `/zs_backup` before going back to an older library. The climb module needs `main.pas` and the library of the same release.

---

## Score guard

`[Integrity]` in `settings.ini`. Soldat hands out team points for things that are no play, and it leaves players lying dead after a map change. `main.pas` sets those scores back in the same moment, before anybody sees them, and the library never counts what was taken back. Every decision is written to `logs/zitrostats/integrity.log`.

| What the server does | What the guard does |
| :--- | :--- |
| **A join or a team change in survival.** The server kills a player who joins a team, so that nobody joins alive in the middle of a round. It reads that death like any other and gives the round to the only team that still has somebody alive. Only the server's own hit counts so: 4000 (1000 through a vest) on the player in the tick he asked to enter a team, or without a bullet at the end of a round. The same hit from a script (`Player.Damage(V, 4000)`: Basic-Extended's `/slay`, `/killall`, bleeding out, the team-kill punishment) is a real death: the round point stays and the death counts as a selfkill. | The point goes back in the same tick (`FixJoinScore`), unless somebody really died in it. The kill itself counts for nobody: no death, no selfkill and no lost points. |
| **A double capture.** A flag carrier still scores after the round was won (survival) or after the winning point, while the map is already changing. | The capture counts for nobody (`VoidDoubleCaptures`): the score goes back, and the player gets no capture in the statistics. A map change the point had started is stopped. |
| **Points without an opponent.** Captures and round points on a server where only one team has players. | They count for nobody while the other teams together have fewer than `MinOpponents` players (dead players count, spectators do not). |
| **A map change in survival.** Players who were dead when the map changed stay dead on the new map. | They are put back on their feet at once (`RespawnAfterMapChange`), without the damage or the death that would normally come with it. The server writes a "has joined" line for each of them. |
| **A pause while the map is changing.** `/pause` overwrites the counter that runs the map change: the map never changes and gets the full time again. | `/pause` is refused for those few seconds (`ProtectMapChange`), and a map change that was thrown away anyway is repeated. |

`Announce = 1` tells everybody in one line what was taken back; at most 2 such lines are written per tick, the rest wait for the next ticks. `/zs_status` counts the points and captures the guard took back.

**What players see.** Soldat's own game code counts captures and survival round points on the client as well, and the server sends the real score about once a second. A point the guard takes back can therefore stay on the scoreboard of the players for up to a second before the server's value replaces it - the same blink that Soldat itself produces when a client counted something the server did not.

**Other scripts.** The guard only sets scores back that the server itself gave. A script of your own that keeps the score (an older AutoScoreFix, a tournament script) does the same work twice: turn one of them off.

---

## Server bridges

`[Bridges]` in `settings.ini`. Instead of asking ScriptCore for every property - each read costs the game thread one to two microseconds, and `main.pas` used to make dozens per player and tick - the library reads the running server itself. Four switches, all on by default:

| Switch | What it does |
| :--- | :--- |
| `ServerHook` | Two hooks in the server's code. **CreateBullet** reports every bullet the server makes: each shot (every pellet of the Spas-12, both bullets of the Desert Eagles, the Minigun, the stationary gun, the saw), every grenade (frag and cluster told apart) and every thrown knife, with how the shooter stood when he fired. **HealthHit** notes the part of the body the server's own hit test chose for every hit, after its ping compensation: the head, chest and legs of the statistics are the server's, for every weapon. Bullets made by scripts (mines, rockets or extra shots of other scripts) do not pass the hook: they are no shots of the player, and their hits do not count for his accuracy (their damage does). |
| `MemoryReads` | The soldiers and the bullets are read from the server's memory. `ZS_Frame`, the first call of every tick, follows the ammunition, grenades and health of every human (reloads, kits) and samples their places; a hit or a kill sends only the ids (`ZS_Ev_Hit`, `ZS_Ev_Death`) and the library reads the rest - the bullet's place, speed and where and when it was made, the players' places, speeds, health, vest, stance and flag. Every kill is measured from where its bullet was made, like the server's own `You killed` message, and so is every hit on an enemy: the longest hit, the average distance of the hits and how long the bullets of the hits and of the kills flew, per account, per weapon and per map (`!otherstats`, `!wep`, `!serverwep`, `!mapstats`, `!topmapsby`, `!mapweapstats`; kept as sums and counts - two numbers, whatever the number of shots). The bots' lives are known, so survival rounds with bots end as they do in the game. This needs no hook: with `ServerHook = 0` the library still looks up once, patching nothing, where the server keeps its tick (the place of the CreateBullet hook), so hits and kills are measured from where their bullet was made. |
| `MapGeometry` | The library reads the map file (`maps/<map>.pms`, or `[MapVote] MapsFolder`) and casts the rays of Cover (live) - from the killer's eyes to the victim's head, chest and hips - and Cover (shot) itself, at once. |
| `TimerResolution` | Windows only. Windows 10 (2004 and later) and 11 give a process that does not ask for a timer steps of 15.6 ms, and the server never asks: its tick takes 31 ms (`Can't keep up, tick took 31ms` in the console) and it catches up with ticks back to back. The library asks for a 1 ms timer for the server's process while the script runs, also when the server's window is hidden or minimised. Measured on Windows 11 with the server hidden: 11-15 such warnings in 30 seconds with 0, none with 1. |

**Every switch has its way back.** Off, or on a server the library does not recognise (another build, another version), `main.pas` reads the properties and sends the full events itself; the statistics are the same, the game thread works harder. The hooks are placed only where a signature of 34 (CreateBullet) and 37 bytes (HealthHit) is found exactly once in the server's code, every address is checked before it is read, and once a second one player's properties are compared with the memory: a difference switches the reading off until the server restarts, and the console says `The server's memory is not read any more (/zs_perf tells why)`. The hooks are taken out when the script stops (`/recompile`) and when `/zs_reload` finds `ServerHook = 0`; the console says what runs whenever that changes (`[ZitroStats] bridges: hooks: CreateBullet in place, HealthHit in place; memory: on, ...`).

**With Basic-Extended.** Basic-Extended hooks the start of CreateBullet; ZitroStats hooks a place inside it, after the bullet is made, and the start of HealthHit, which Basic-Extended does not touch. Both run together and count every bullet, in any load order and after a `/recompile` of either script. Bullets Basic-Extended makes for its mines, classes, mortars or extra shots are scripts' bullets for ZitroStats (`hits of scripts' bullets` in `/zs_perf`). Two things the hooks do not cover:

- **The damage of a hit** is what reaches ZitroStats' `OnDamage` handler: Soldat hands every script the damage the script before it returned. At the start of the server and after a full `/recompile` ZitroStats comes after Basic-Extended and counts the damage Basic-Extended left (spawn protection, `/god`, `/dmgfix`, ...). `/recompile ZitroStats_Core` alone puts ZitroStats first, before Basic-Extended changes anything, until the next full `/recompile` or restart: after it, give `/recompile BasicExtended` as well (settings need no `/recompile`: `/zs_reload` reads them).
- **Shots in shock.** A soldier in shock (`[Bleeding]` of Basic-Extended) or downed still fires in his own game, and Basic-Extended removes those bullets right after the server made them. ZitroStats has counted them by then: they are shots without a chance to hit and lower his accuracy a little.

**What it costs and saves.** Measured on a scratch copy of the server with 8 bots counted as humans: the script's tick fell from 176 to 42 microseconds (an empty server: from 81 to 36), the library's own part is about 1 microsecond per player. `/zs_perf` shows what runs, why something does not, the hits and kills read from memory, the zones the server named and how often the damage named the same one, and the script's tick.

**Linux.** The release has the library for Linux ready (`zitrostats_dll.so`, i386, glibc 2.34 or newer; an older system builds its own with `build.sh`), and public servers run it with these bridges. On Linux a hardware fault inside the library (a bad memory read, an integer division by zero) is not caught by the library's own error handling as it is on Windows: a Free Pascal library hands the signals back to the server, so such a fault may stop the server instead of being written to `errors.log`, and `crash.log` is not written there.

**MySQL.** These statistics are fields of the accounts and the per-map records: all servers that share one database (`Engine = mysql`) must run the same release (see [MySQL / MariaDB](#mysql--mariadb)).

---

## Inactive accounts: protection or decay

An account is **inactive** when its player has not joined the server for `InactivityDays`. `[Inactivity] Mode` decides what happens to inactive accounts once a day at `BalanceHour`.

### `protection` (default, the classic behaviour)

- **Earning protection:** a day with at least `ProtectSessionSeconds` of play and `ProtectEventsPerDay` kills and deaths earns a protection day, up to `ProtectMaxDays`.
- **Paying:** an inactive account uses one protection day or pays points: ranking places 1-15 pay 220 down to 80, all other inactive accounts pay 35. An account at or below `BalanceFloorPoints` pays nothing and keeps its protection days; a day is used only when it actually spares points.
- **Who receives the points:**
  - Active accounts below `BalanceRecipientMaxPoints` that played a session that counts - `ProtectSessionSeconds` of play and `ProtectEventsPerDay` kills and deaths in one day - today or within the last `BalanceRecipientDays` (1) days, at most `BalanceMaxPayout` each. Points that older releases paid to accounts that only joined go back as the balance takes them from inactive accounts, or at once with [`/zs_fixpoints`](#repairing-the-points-paid-before-58-zs_fixpoints).
  - Points that cannot be paid out are removed.
  - No inactive account drops below `BalanceFloorPoints`.

### `decay`

- Each inactive account loses 2% of its points above `BalanceFloorPoints` (at least 1 point) per day.
- The points are paid to active accounts as in protection mode.
- Accounts whose player has not joined for `DecayHideAfterDays` are hidden from the ranking and come back as soon as they play.

### `none`

No daily balance.

Both balance modes run only when the server has at least `BalanceMinAccounts` accounts and `BalanceMinRecipients` active accounts below `BalanceRecipientMaxPoints` (of them only the ones that played lately get a share; what nobody gets is removed). The day of a session that counts is kept in every mode.

**Check points.** Independently of the mode (`none` included) and of `BalanceMinAccounts`, `CheckPointsEnabled` corrects slow inflation or deflation of the server's points once a day. The server should hold `accounts x StartingPoints` points in total:

- Missing points are paid to accounts active within `CheckPointsActiveDays` that played a session that counts within `BalanceRecipientDays`, at most 25 per account.
- Surplus points are taken from inactive accounts above `BalanceFloorPoints`, in proportion to what they have above it, at most 50 per account; what does not divide evenly comes a point at a time from the richest of them. In `protection` mode an account with protection days is spared here as well, the day it uses its last one included - protection means no losses at all.

**When every inactive account is protected** nothing is taken from anybody that day: the daily balance collects nothing and pays nothing, and a surplus waits. `balance.log` says how much is left over and for how long, and it is taken, a little each day, from the first inactive accounts whose protection runs out (at most `ProtectMaxDays`). A surplus that has waited `CheckPointsMaxWaitDays` (14) is taken anyway, from the accounts that have not played for the longest time, protection or not, at most 50 points each a day; `0` lets it wait for as long as it takes. A deficit is never held up this way: it is paid to active accounts whatever the protection days. Protection days are only used by inactive accounts, and only on days the balance runs (`BalanceMinAccounts`, `BalanceMinRecipients`); playing earns them. Kills and deaths against bots do not count for them.

The daily result is written to `logs/zitrostats/balance.log`.

### Repairing the points paid before 5.8 (`/zs_fixpoints`)

Before 5.8 the daily balance and check points paid every account that had joined, so an account that came once may still hold far more points than it ever won. 5.8 pays no such account any more but leaves those points as they are. `/zs_fixpoints` shows what a one-time repair would change and changes nothing; `/zs_fixpoints apply` does it. Only accounts above `StartingPoints` are taken, each by the first rule it meets, and points only go down:

1. **start** - the account never played a session that counts (`ProtectSessionSeconds` of play and `ProtectEventsPerDay` kills and deaths in one day) and has fewer than 20 kills and deaths together: back to `StartingPoints`.
2. **matrix** - `[Matrix]` saw the whole account (its kills, deaths, selfkills, teamkills and captures on the maps add up to the account's own): `StartingPoints` plus the points it won and lost on the maps, at least `MinimumPoints`, when that is less than it has.
3. **model** - any other account that played less than 5 hours in all: the points its kills, deaths and selfkills would have given by the kill formula of `[Ranking]`, starting at `StartingPoints`, against players of 1000 points, when that is less than it has. On the accounts `[Matrix]` saw whole the model is 48 points off on average. An account that played 5 hours or more is a player the balance paid by its design and keeps its points.

What an account loses comes off its points of the day, the week, the month and the season as well, each at most down to zero, as the payouts had added it there. The change goes to the journal, with `Engine = mysql` to the shared database, and to the website's tables (the ranks of the other accounts with the next whole pass, within the hour). `apply` saves the backup `zitrostats-<date>-before-fix-points.zsdb` first; the CSV (`id,name,rule,before,after,kills,deaths`) is the record to put an account back by hand. It needs no `/yes`: the rules take only what the payouts gave. With `Engine = mysql` run it on one server of the database only: the others get the new points at their next exchange, while two servers repairing at the same time would both take the points off.

A server whose check points kept the total at `accounts x StartingPoints` holds less than that afterwards, by exactly what the repair took. With `CheckPointsEnabled = 1` the daily check points then pay the difference out, as for any deficit: at most 25 points a day to each account that played a session that counts within `BalanceRecipientDays`, until it is paid. Rule 2 would take those payouts back from the accounts `[Matrix]` sees whole, so the repair runs once: the server remembers when `apply` ran, and later `/zs_fixpoints` only says so. A server repaired before 6.2, or by hand, does not have that date: do not run `apply` there again.

The model pays a selfkill forced on an opponent as the engine does: the one who forced it gets his share of the kill points, rounded.

---

## Accounts and identity

**Automatic identity.** A player is recognised by the SteamID or, without Steam, by the hardware ID.

- **Steam:** the SteamID alone decides. A Steam player always gets the account of that SteamID, whatever computer they play from, and a new one when the SteamID is new here.
- **Without Steam:** the hardware ID decides. The account of that computer is used, and a registered account of that computer only after `/login` or from a trusted computer. A computer that a registered account used before but does not trust gets an account of its own, and the player is told how to log in to the registered one (`/login #id <password>`).
- **One player per account.** When the account of the SteamID or of the computer is already played by somebody on the server, the player records no statistics until that player leaves, and starts a few seconds later. So does a player who comes back while the server still holds their lost connection. When the game sends no hardware ID, the player records no statistics for that session. Bots get no account.
- **The two are not joined automatically**, except after a late Steam login (below). A player with Steam and the same player without Steam are two accounts until they are merged: by an admin in the website's **Admin → Server data**, which takes along what the account has on the website, or with `/zs_merge #computer #steam`, which leaves that behind, or by the player, who moves the account of the computer into the Steam account on the website with its password from the game. The Steam account stays the account, and a later game without Steam on that computer starts a new, empty account (the 4.x keys `AutoMergeHwidIntoSteam` and `MatchByNameForUnregistered` are read and ignored).
- **Late Steam logins:** a player whose Steam answer is still missing has no account yet; after `SteamAuthWaitSeconds` (8) the account of the computer is used, and a confirmation that arrives later moves the session to the Steam account. An account made for the computer in between goes when nothing was played on it; climbing on it without a finish (the attempts and the time) is added to the Steam account; with a fight or a finished climb map on it, it stays an account of its own.
- **Several servers:** with `[MySQL] Engine = mysql` these rules hold for every server of the database at once - one account, one password, the same trusted computers everywhere. With `Engine = mirror` each server keeps its own accounts and passwords; only the statistics add up (see [MySQL / MariaDB](#mysql--mariadb)).

- **Two players of one computer, address or Steam account:** `DuplicateHWID`, `DuplicateIP` and `DuplicateSteam` in `[Identity]` let the second one play (`allow`, the default), tell the admins (`warn`) or kick the one who joined later (`kick`); [settings.example.ini](settings.example.ini) says more.

**Registration is optional.** An account without a password needs no command at all. `/register` protects the account of a computer with a password (Steam accounts have none):

- **Password storage:** stored as a salted PBKDF2-SHA256 hash (`PasswordIterations`), computed on a background thread.
- **Password rules:** `MinPasswordLength` to `MaxPasswordLength` characters (4-20), no spaces or accented letters, not the account's name, not one repeated character and not a well-known password such as `123456`. Password commands typed in the chat are refused with a warning, because everybody can read the chat.
- **Collecting statistics:** a registered account collects statistics only after `/login`, when its player joins with the account's SteamID, or from a trusted computer.
- **Trusted computers:**
  - A computer used for `/register` or `/login` stays trusted for `TrustedDeviceDays`. With `TrustDeviceSameIP`, it must also be on the same network (first three IP octets). Keep it on: the HWID comes from the player's game, which can be changed to send any HWID, so without the network check whoever learns the HWID of a trusted computer plays the account without its password.
  - `/account untrust` and `/zs_setpass` remove all trusted computers.
  - `/changepass` and `/resetpass` remove all except the current one; a computer trusted before the password was set or changed is not trusted any more, on every server.
  - An account keeps at most 8; a new one replaces the oldest.
  - `TrustedDevices = 0` turns them off: the password is needed on every join. With `AllowTrustChoice = 1` a player turns them off or on for their own account with `/account trust off` or `/account trust on`.
- **Impostors:** names are free, so another name is no problem. A player on the computer of a registered account who is not logged in (another network, a shared computer or a copied HWID) collects no statistics and is reminded every `LoginReminderSeconds`. After `LoginGraceSeconds` they can be moved to spectators or kicked (`UnauthenticatedAction`, default `none`); `LoginGraceSeconds = 0` does it the moment the account is known.
  - With `UnauthenticatedAction = spectator` the player stays a spectator: every try to join a team sends them back until the password is right.
  - After a successful `/login` they are put into the game again (`LoginReturnToGame`), into the team the balance wants, or the smaller team when the balance is off.
- **Giving up the password:** with `AllowPasswordRemoval = 1` a logged in player can take the password off their own account with `/removemypass <password>`. The account then works like an unregistered one and every player on that computer uses it, so it is off by default.
- **Lockout:** wrong passwords are counted for their source: the computer and the network (first three IP octets) they came from. After `LoginMaxAttempts` wrong passwords within `LoginLockMinutes` that computer or network cannot try this account for `LoginLockMinutes`; the owner on another computer or network is not affected, and a computer of the account itself (the one it was last played on, or a trusted one) counts only for itself on its network, so another player in the same network does not lock it either. After `LoginMaxAttemptsAccount` (20) wrong passwords from all sources together the account is locked for everybody for `LoginLockMinutes` (protection against guessing from many networks). A wrong password older than `LoginLockMinutes` does not add to the counts; wrong passwords in `/changepass` and `/removemypass` count too. A player who cannot log in because of somebody else's wrong passwords is not moved or kicked (`UnauthenticatedAction`): the countdown of `LoginGraceSeconds` starts when the lock ends. `/forgotpass` and `/resetpass` still work and end the lock. A player can send one password command every 2 seconds.

**E-mail recovery.** Turn on `[Mail]` (`Enabled = 1`). By default (`Method = website`, since 7.7.0) the game puts each e-mail into the website's outbox and the website's mail worker sends it in the site's language, with the sender, the SMTP server or `mail()` set in **Admin → Mail** ([Statistics website](#statistics-website)); it needs the website's database (`[MySQL] Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`), otherwise the console says so at the start and e-mail stays off. Without a website the server sends them itself: `Method = curl` (SMTP with curl), `sendmail` or `command` (your own program). An older `settings.ini` without the line `Method` that names its own `SmtpUrl` or an `SmtpUser` keeps curl. Then:

1. Use the private slash commands `/setemail` and `/verifyemail` on a logged-in account (with `Method = website` the e-mail also has a button that confirms the address on the website, see the website's README). The first notice confirms queueing. When the configured mail service accepts the message, the requesting player gets the verification instructions. Recovery mail from `/forgotpass` follows the same flow. The address is used after verification.
2. `/forgotpass` - for the account of this computer - or `/forgotpass <name|#id>` from another computer sends a reset code to the verified address. A name finds the registered account without Steam that played most recently under it.
3. `/resetpass` works in the session that asked for the code with `/forgotpass`, or on the computer of that account before logging in (`/login #id` does not choose the account for `/resetpass`).

Codes have 12 characters, expire after `CodeLifetimeMinutes`, and the fifth wrong code makes a code invalid - for a reset code counted on the account, whatever session or join the tries come from. A code is stored only as a hash keyed with the salt of the account's password; changing the password makes a pending code invalid. Each account gets at most one e-mail per `MinIntervalMinutes` and `MaxPerDay` a day; the server sends at most `MaxPerDayServer` (50) a day, and one computer or one network may ask for at most `MaxPerDaySource` (5) a day (accounts are easy to make). The e-mails name the account by its number only, never by a player name. When the server is too busy to take a mail, nothing is sent, nothing counts against these limits and the player is told to try later. A mail counts as delivered when the mail program ends without an error:

- **curl:** `SmtpUrl` with `smtps://` (port 465) or `smtp://` (port 587, STARTTLS required). `SmtpUser` and `SmtpPassword` go to curl on its standard input, never on the command line or into a file. The message itself waits in a temporary file only the server's user can read, deleted after the send (and, if the server stopped during one, at its next start).
- **sendmail:** `SendmailPath -t -i` with the message on its input.
- **command:** `CommandTemplate` is split into words first, then the placeholders are filled; the program runs without a shell.
- **website:** the e-mail counts as delivered when the website's outbox took it (the player hears "The website is sending the verification e-mail"); the worker writes it from its kind and values, never sends a code that expired while it waited, and keeps no code and only a hidden address of a sent e-mail. `TimeoutSeconds` is then the time the database may take.

A mail program still running `TimeoutSeconds` + 5 seconds after it started is stopped. Delivery errors are written to `audit.log`, and the player is told that sending failed.

**Security notices** (`[Mail] SecurityNotices = 1`, the default): the verified address of an account hears when its password is changed (`/changepass`), reset with a code (`/resetpass`), set by an admin (`/zs_setpass`) or removed (`/removemypass`, `/zs_unregister`), and the old address hears when the recovery address is changed to another one (the new one hidden). Each notice names the account by its number, the server, the time and the network it came from (the first part of the address), and tells how to get the account back (`/forgotpass #id`). They are counted apart from the codes, so they never use up the e-mails `/setemail` and `/forgotpass` need: at most 5 a day for one account and `MaxPerDayServer` a day on the server; a notice a limit stops is written to `audit.log`.

**Privacy.** Public commands never show IP addresses, HWIDs, SteamIDs or e-mail addresses, and exports never contain them. Admins see them in `/zs_status <p>` (the e-mail address masked) and can search by them with `/zs_search`. Passwords and e-mail codes are stored only as hashes; `audit.log` holds the IP address of logins, registrations and password changes. The website's AntiFake panel shows the addresses, computers and Steam accounts AntiFake keeps to admins alone, masked until an admin asks for the full view, through database accounts of its own ([AntiFake on the website](#antifake-on-the-website)). With the fight log on (`[FightLog]`, 7.12.0) the deaths of players by players stay in the website's database for `KeepDays` days (a log switched off still deletes them by the limits it last recorded with) and the website shows them publicly, the players who hide their statistics or activity as hidden players for everybody ([Fight log](#fight-log)).

---

## Seasons, achievements and the HUD

- **Seasons.**
  - A season lasts a calendar month, or `Days` days.
  - When it ends, the best `ArchiveTop` players (50; by points won in the season, then kills) with at least `MinSeasonMinutes` of play are archived, and the top three receive a badge shown in `!achievements` and `!otherstats`.
  - `!topseason` shows the running season and `!topseason <id>` an archived one; `!topseasonby kills` and `!topseasonby #<id> kills` sort them by other metrics.
  - `PointsReset` can change the points when a new season starts:
    - `hard` sets everybody back to `StartingPoints`.
    - `soft` sets `StartingPoints + (points - StartingPoints) x SoftResetFactor`.
    - The first season never changes points. The default is no change.
- **Achievements.** 50 goals (57 on a climb server, which adds seven climb goals; one that does not count combat lists its seven and those a player has anyway), announced when unlocked (`AchievementBroadcast`). `!achlist` shows all of them with what they take; [STATISTICS.md](STATISTICS.md) lists the exact conditions.

  | Group | Achievements |
  | :--- | :--- |
  | Kills | First Blood, Soldier, Veteran, Legend, Immortal, Centurion, Headhunter, Finisher |
  | Sprees and multi-kills | Rampage, Godlike, Spree Master, Masta Killa, Butcher, Survivor |
  | Precision and distance | Sharpshooter, Brain Surgeon, Long Shot, Far Sight, Sniper Elite, Wallbanger |
  | Movement | Sky Hunter, High Ground, Globetrotter |
  | Weapons | Blade Master, Grenadier, Demolition, Chainsaw Maniac, Bow Master, Arsenal, Weapon Master |
  | Objectives | Flag Runner, Flag Master, Defender, Flag Hunter, Speed Runner, Iron Wall (CTF, INF), Raider (CTF, INF), Holder (HTF) |
  | Team, rounds and matches | Team Player, Guardian, Winner, Clutch King, Comeback, Round Winner |
  | Modes | Point Hunter (Pointmatch), Rambo Slayer (Rambomatch) |
  | Activity and ranking | Marathon, Regular, Top 10 (needs at least 30 ranked players), Champion (win a season) |

- **Kill streaks.** `[Sprees]` sets the levels of a kill streak: up to 12 (`Level1` to `Level12` as `<kills>, <name>, <style>, <message>`; kills 1-50, name up to 20 characters, message up to 100 - everything after the third comma, so it may hold commas of its own; `style` is `off`, `chat`, `bigtext` or `both`, `both` if left out or not one of these; `%s` the player, `%d` the kills, `%%` a `%`), and `ShutDown` for the message an enemy gets for ending a streak that had reached the lowest level. The first `Level` line found in `settings.ini` replaces every built-in level, the levels are sorted by their kills, and a kills number given twice is ignored. `Enabled = 0` sends no chat line or big text, but the streaks are always counted by their length (`!spree`'s "Kill Streaks - times reached") and the short HUD note (`RAMPAGE!`, `GODLIKE!`, ...) still shows at each configured level. The achievements `Rampage` and `Godlike` are the levels of those names: a player who hears `RAMPAGE!` has reached the `Rampage` achievement too (at the kills of that level; 10 and 25 when no level has the name). The `Shut Downs` statistic and the achievement `Spree Master` (100 streaks of 5 kills) keep to fixed lengths, whatever `[Sprees]` says. Kill streaks are not multi-kills: a streak counts the kills of one life, however long it lasts, while a multi-kill (`!spree`'s "Multi-Kill Medals": Double, Triple, Multi, ...) counts kills that follow each other within `MultiKillWindowSeconds` (3.5). `BigTextSeconds`, `BigTextScale`, `BigTextY` and `Color` style the big text and the chat line.

- **HUD.** A line with rank and points plus short notes such as points won. Players switch it with `!hud`. `[HUD]` sets it up: `Enabled` (0 = no HUD on this server), `DefaultOn` (new accounts start with it on), `X` and `Y` (the position in the 640x480 space of the game), `Scale` (the size of the letters), `Color` (`$RRGGBB`), `Layer` (change it when another script draws on layer 12), `RefreshSeconds` and `EventSeconds` (how long each note after the points - points won or lost, `FIRST BLOOD!`, a multi-kill - stays on the line; 2 seconds).

---

## Exports, webhook and MySQL

Nothing is exported while the database is read-only (see below).

### Files

- **`nickreg/stats.json`** (`JSONExportEnabled`), written every `ExportIntervalMinutes` (the first time one interval after the start) or on `/zs_export`.
  - Contents: the best `JSONExportTopCount` players, every map, weapons, the last three seasons with their best three and server totals.
  - It keeps the 4.x player keys and marks the additions with `"format": 2`.
  - The `*_px` distance keys hold whole pixels (14 pixels = 1 meter), the `*_m` keys the same distance in meters with one decimal.
- **`nickreg/players.json`** (`FullExportEnabled`), started together with `stats.json` and built a part every timer run, so the engine does not stop for it (a few seconds for thousands of accounts); the parts go to `players.json.part`, and the finished file replaces `players.json` at once. Also with `"format": 2`. Every account with detailed statistics, weapons, modes, achievements and badges - the whole record of the account (see players.json in [STATISTICS.md](STATISTICS.md)) -, among them `league`, `mmr_ffa` / `mmr_team` / `mmr_ctf`, `through_cover_kills` (live), `through_cover_shot_kills`, `base_defense_kills`, `base_attack_kills`, `forced_suicides`, `suicides_under_fire`, `best_life_distance_m`, `balance_moves`, `balance_volunteers`, `healed_hp` (regen + kits), `regen_hp`, `heal_kits` (medical, berserker and predator kits that healed), `kits` (every kit picked up) and `kit_pickups` (the kits picked up by kind: `medical`, `grenade`, `cluster`, `vest`, `berserker`, `predator`, `flamer`), what the [server bridges](#server-bridges) tell (`collateral_kills`, `back_kills`, `back_deaths`, `longest_headshot_m`, `longest_bullet_flight_sec`, `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec`, `stance_shots` and `stance_hits` - standing, crouching, prone, in the air), and per weapon the reloads (`reloads`, `reloads_finished`, `killed_reloading`, `avg_reload_sec`) and the same four of the hits and kills.
- In `stats.json` the maps have `votes_started`, `votes_won`, `voted_in`, `stayed_pct`, `players_by_time` (the average number of players in each tenth of a match; `null` where there is no data) and `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec`, and the weapons `picks_alpha` ... `picks_delta` and `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec`.

Files are written through a temporary file and replaced in one step, so a website never reads half a file. Neither file contains IP addresses, hardware IDs, SteamIDs or e-mail addresses.

### Webhook

`[Webhook]` sends an HTTP POST with a JSON body, using curl from `[Mail] CurlPath`; the `Url` must start with `http://` or `https://`. A post fails on an HTTP error or after 15 seconds without an answer; failed posts are not repeated, and the server console says why one did not arrive. Events:

| Event | When it is sent |
| :--- | :--- |
| `export` | Top 10 of the points ranking on every export run, `/zs_export` included |
| `match` | Map, mode, length, team scores with the winner, and the 10 players with the most kills of every counted match |
| `season` | The top 10 of a season when it is archived |
| `record` | A new online peak, reported once it has not grown for five minutes |
| `players` | Somebody has been in a team for `PlayersAfterSeconds` (60) on a server on which nobody was before: the server (`Climb` or the mode), the map, how many play, the nicknames with `PlayersNames = 1`, and `ServerAddress`. One message until nobody plays any more, and at most every `PlayersPauseMinutes` (120); the accounts of `PlayersIgnore` count as nobody |

`Format = json` (default) sends the event as JSON. `Format = discord` sends the same event as a readable message for a Discord webhook URL (`https://discord.com/api/webhooks/...`): cut to 1900 characters (Discord takes 2000), markdown in player names shown as typed, and no `@everyone` pings from a player name.

### MySQL / MariaDB

`[MySQL] Engine` says where the statistics live:

| Engine | What it does |
| :--- | :--- |
| `local` (default) | The files alone. No database, nothing shared. |
| `mirror` | The files are the statistics; a copy goes into the tables `zs_players`, `zs_maps` and `zs_server` for a website (with `[Matrix] Enabled = 1` also `zs_player_map_stats`), and five switches let several servers of the database add up what they know. |
| `mysql` | One database for every server: the accounts, maps, server record and seasons of all servers are the same, and each server sees the games of the others within two exchanges (every `SyncSeconds`). |
| `mysql-primary` | The database is the statistics of this server alone, under its `ServerID`: profiles, rankings and history stay apart from the other servers of the database, while the registrations (`/register`, `/login`, `/changepass` on any of them) and the verified recovery address are shared. A durable local queue keeps the changes while the database is away and sends them when it answers; a player without Steam who joins meanwhile records no statistics until then (`/zs_status` and the console name the reason). The first start imports the server's files only into an empty store of its `ServerID`; an existing store wins. `install.py game --mysql-primary` writes it ([INSTALL.md](INSTALL.md)). |

Without `Engine`, the older `Enabled = 1` means `mirror`. Every server of one database needs its own `ServerID`, and two running servers must never share one. An `Engine` that is none of the four, or a `ServerID` that is no number from 1 to 65535, is not replaced by another one: people can play, and nothing is saved until the line is corrected and the server restarted. With `mirror` a wrong `ServerID` only stops the copy (the files hold the statistics); a `/zs_reload` with a wrong line keeps the running `[MySQL]` settings. Without a `Host`, `mirror` and `mysql` keep the statistics in the files (`Engine = local`) and the console says so; `mysql-primary` does not fall back to the files: it waits for a valid connection (`[MySQL] mysql-primary requires Host`) until `Host` is set and the server restarted. When the database is away, `mirror` and `mysql` go on from the files and `mysql-primary` from its local queue; restore a lost database from its own dump (see [Files, backups and admin safety](#files-backups-and-admin-safety)), never by switching the engine. The database itself has to exist; ZitroStats makes the tables in it, so the user needs the right to create and alter tables.

**Which engine?** One server without a website: `local`. With a website, one server or several with rankings of their own: `mysql-primary`. `mysql` only when several servers are to have the same points and accounts. `mirror` when the statistics stay in the files and a website shows a copy, or to add up the statistics of separate servers. [INSTALL.md](INSTALL.md#where-the-statistics-are-kept) has the same as a table, with the option of the installer.

#### Engine = mirror

The tables are made on the first run; a table that is already there gets the columns it lacks.

- **Updates:** every `MirrorIntervalSeconds` it sends the players on the server, the accounts that played recently and all maps, many rows per statement, in one transaction. Every account is sent in each run until one succeeds, and then once an hour. While the database cannot be reached, the pause between tries doubles up to 15 minutes.
- **Deleted accounts:** such a full run also deletes the rows it did not write again, so accounts removed or merged here disappear from the copy as well.
- **Everything of an account:** `FullJson = 1` adds the complete statistics of every account as JSON in the column `zs_players.data`. Handy for a website that wants every number; each full run then sends a few MB per 1000 accounts.
- **Several servers:** every row carries the `ServerID`, so more than one game server can share one database.
- **Statistics added up over several servers:** five switches, each off by default and each on its own, let the servers of one database add up what they know. A server with a switch on also writes what the others need - the record of its accounts (`zs_players.steam_id`, `shared_data`), of its maps (`zs_maps.shared_data`) and of the server with the sum of all its accounts (`zs_server.shared_data`, `shared_sum`) - and after every pass reads what the others wrote. The record of an account goes without its login data: no password hash or salt, e-mail, IP, HWID, SteamID, trusted computers, codes or login counters. The numbers of the others are at most about two `MirrorIntervalSeconds` old (the other server writes them with its pass, this one reads them after its own): the whole record of an account or a map goes out with the next pass after every change, also one without a game, such as the daily balance or a reset, and all of them once an hour. While the database cannot be reached, the server shows what it read last. A Steam account is the same account on every server; an account without Steam is the account of the same computer (HWID; `steam_id` then holds `H:` and an MD5 of the computer, for a registered account the computer it last played from; when one server has two accounts of one computer, only one carries that key - the one without a password, else the older one - and the other is not shared) - as on one server, where names are free and the same nick on another computer is somebody else. Passwords stay on each server: an account registered here is registered only here (with `Engine = mysql` it is registered everywhere).

  | Switch | What adds up |
  | :--- | :--- |
  | `SharedProfiles` | `!stats`, `!otherstats`, `!allweapons`, `!allweaponsby`, `!wep`, `!spree`, `!rambo`, `!achievements`: what the other servers hold for the same player - 2 kills on one server and 2 on another show 4 on a third, and the name says `[3 servers]` (this server included). Points, ratings, seasons, badges, rivals and the per-map data of `[Matrix]` stay this server's. The older name `SharedStats` works too. |
  | `SharedRankings` | `!top`, `!topby`, `!topday`, `!topweek`, `!topmonth` (also by metrics: `!topdayby` ...), `!topo` and the positions of the `i` commands: every server's players, ranked by the points won on all of them (above the starting points, so every server needs the same `StartingPoints`); players known only to the others are listed as well (`-` in the tier column). `!stats`, `!status`, `!rank`, `!session` and `!zs_search` show that place and those points; the titles say `of All Servers`. `!statsi <n>` shows the player at place n even when they never played here: their numbers of all servers (points, kills, deaths, K/D, time played) and a note. Tiers, `!topskill`, seasons and the HUD stay this server's, and `!zs_search` finds only this server's accounts. |
  | `SharedMaps` | `!topmaps`, `!topmapsby`, `!mapstats`, `!heatmap` and the map's own counters in `!mapmatchup`, `!mapweapstats` and `!mapwep`: the map of the same name on the other servers. A map played only on the others is listed too. |
  | `SharedWeapons` | `!serverweapons`, `!serverweaponsby`, `!serverwep`, `!topweapons`, `!topweaponsby` and `!matchup`. |
  | `SharedServer` | `!server`, `!activity`: the activity, the online peak, the matches, the combat numbers and the weapons. Visitors, returning players and the hall of fame stay this server's. |

The files stay the source of truth; the tables can be dropped at any time. `source_dll/tests/test_mysql.pas` runs the mirror against a database of your own and reads every table back (`test_mysql <host> <port> <database> <user> <password>`).

The DLL prepares player profiles, maps, Matrix rows and Climb history over successive engine turns. Each collection slice has a 2 ms target. `/zs_perf` shows the number of slices and the longest measured mirror preparation, including the final handoff. The SQL worker publishes the generation in one transaction. A failed write triggers a full retry after backoff. New or edited records and changes to an offline player's rank reach the next incremental copy. Both `zs_players.rank_pos` and the public JSON use the same ranking order.

#### Engine = mysql: one database for every server

- **Everything is shared.** Points, ratings, weapons, medals, achievements, rivals, maps, the server record (activity, online peak, hall of fame) and the seasons: `!stats` on any server shows the games of all of them, `!top` ranks every player of every server, and an account has the same number everywhere. The five switches of the mirror are not needed.
- **Nothing waits for the database.** Every server keeps all of it in memory, as with the files: commands, rankings and the HUD read memory. A thread of its own exchanges the changes every `SyncSeconds` (3); the engine hands a batch over and takes the answer on a later tick, and the game thread never waits for it. Only a stop of the server or of the script waits a few seconds at most for the last changes.
- **Nothing is overwritten.** What changed on a server goes in as a three-way merge: the thread locks the rows, reads what the others wrote, puts this server's changes since the last exchange on top and writes the result. Counters and points add up (kills made at the same moment on two servers too), a record keeps the better value, a name, a rating or a password takes the newest change (the hash, salt, rounds and date of a password always come together from the server that changed it), achievements and badges are joined, and the names used and the trusted computers are merged as sets: what one server removed (`/changepass`, `/resetpass`, `/account untrust`, a name over `NameHistoryLimit`) stays removed. The writers take turns on one row of `zs_db_meta`, so any number of servers can write at once.
- **One account on every server.** A player is recognised as on one server: by the SteamID, or without Steam by the computer (HWID) - names are free, so the same nick on another computer is another account. A password set with `/register` on one server works with `/login` on every server (after the next exchange of both servers), and so do the e-mail, `/forgotpass`, the trusted computers and the lock of the whole account after `LoginMaxAttemptsAccount` wrong passwords (the lock of one computer or network is kept by each server for itself, and so are the daily limits of `[Mail] MaxPerDayServer` and `MaxPerDaySource`).
- **Times.** The times of the account's security (locks after wrong passwords, e-mail codes, trusted computers, the date of the password, the last e-mail) are kept in UTC, so servers in different time zones read them alike.
- **New players.** A player new on two servers at once becomes one account: always with the same SteamID, and without Steam with the same computer unless the account already in the database has a password (a registered account is joined by logging in). New accounts take their numbers from the database, 200 at a time per server; an account numbered while the database does not answer can get a new number at the next exchange.
- **The first start of a server** brings its files along: an account with the same SteamID is added to the account that is there (Steam accounts have no password); without Steam, an account of the same computer is added unless both have a password (two owners stay two accounts; `/zs_merge` joins them); every other account gets a number of the database. The first server (it finds `zs_db_accounts` empty) keeps its numbers. Maps of the same name and the server records add up; of two running seasons only the one with the higher number goes on, and an archived season goes in when the database has none of that number. A server whose first start with `Engine = mysql` does not reach the database runs on its files and exchanges nothing until it is started again while the database answers; that start joins it. The console and `/zs_status` say so.
- **Jobs of the whole database** (the daily balance of inactive accounts, the change of a season) run on one server only: the first one that finds a job due takes it at its exchange (`zs_db_jobs`) and runs it with its own settings, so keep `StartingPoints`, `[Inactivity]` and `[Seasons]` the same on every server.
- **Without the database** a server works from its files and sends what it collected once the database answers; the pause between tries doubles up to half a minute. What has not gone in yet is kept beside the files (`zitrostats.shared` in `DataPath`, for this `ServerID` and `Database` only) when the server stops, and every half a minute while the database does not answer; the next start sends it before it reads the database. A crash loses what had reached neither the database nor that file: the changes since the last exchange, or up to about half a minute of them while the database does not answer.
- **The files** stay a cache of the database: every start with the database writes them again.
- **One running server for each `ServerID`.** A server holds its number in the database while it runs. A second one with the same number says `another running server uses ServerID ...` and waits, about two minutes at most: a server that crashed or lost its connection frees the number within that time. When it stays taken, the second one plays from its files, exchanges nothing and changes nothing in the database until it is started again; with a `ServerID` of its own it joins then with everything its files hold.
- **A row that cannot be read** (`data` damaged) is never written over, and the console names it. A server that has the account, the map or the server record in its files goes on with that copy; what changes of it stays on this server. Repair the row, or remove it while that server runs: with the next change of the record it writes the row again from its copy (a start reads only what the database holds). A new server does not join while such a row is there.
- **`/zs_restore` is refused:** a backup of one server's files cannot take the place of the database - also when the files of a server cannot be read: move the damaged files away and restart, the start reads the database. Restore the database itself (from its own dump), or start with `Engine = local` first. The times and runs of a `[Climb]` server are in its files only, not in the shared database: there copy the newest backup from `BackupPath` to `DataPath/zitrostats.zsdb` after moving the damaged files away, or make that start with `RestoreOnDamage = 1`, which does it by itself. After a restore of the database, restart every server: the console warns that the change counter of `zs_db_meta` went back.
- **Status:** `/zs_status` shows the exchange: connected (with the exchanges and changes so far), not answering, not reached yet, or off until the next start.
- **Tables** (InnoDB; another table engine is refused): `zs_db_accounts` (`id`, `steam`, `hwid_key` for an account without Steam, `name`, `points`, `kills`, `deaths`, `playtime_sec` and `last_seen` for a website; the whole record in `data`; a removed account keeps its row with `deleted = 1`, and `merged_into` names the account it went into; `data` holds the whole account, its login data included - password hash and salt, e-mail, HWID, IP, trusted computers -, because the servers share the passwords: give a website's database user SELECT on the statistics columns only, e.g. `GRANT SELECT (id, name, points, kills, deaths, playtime_sec, last_seen) ON zs_db_accounts TO 'web'@'...'`, never on `data`), `zs_db_maps`, `zs_db_server`, `zs_db_seasons`, `zs_db_meta`, `zs_db_jobs` and `zs_db_player_maps` (the per-map player records of `[Matrix]`, keyed by account id and map name, merged the same three-way as the accounts).
- The shared database also keeps the most recently accepted offline checkpoint for each server in `zs_db_recovery`. Its transaction includes the results needed to restore local account numbers after an interrupted restart. The table contains private account data and belongs to the game-server database role. Keep it in the same database backup as the shared tables.

- **The tables of the website:** with `WebsiteTables = 1` (the default) a server on the shared database also writes the tables a website reads, as `Engine = mirror` does - `zs_players` (with `FullJson = 1` the whole record of every account, the login data never), `zs_maps`, `zs_server`, `zs_player_map_stats` ([Matrix]) and with `[Climb] MySQLTables` the climb tables, the replays, the demos of the runs and the decisions of the website - every `MirrorIntervalSeconds`, under its own `ServerID`. The Shared switches are off with `Engine = mysql`: the shared database adds the servers up itself. `WebsiteTables = 0` writes the shared database alone.
- **Climb:** the climb times and runs of a server stay its own (in its files, and in the climb tables of the website); an account that gets a number of the database at the first start, or that another server merges into another one, takes them along.
- `source_dll/tests/test_sqldb.pas` runs three servers against a database of your own (`test_sqldb <host> <port> <database> <user> <password>`), a restart without the database included.

#### Both

- **Settings:** after `/zs_reload` the mirror starts again with changed `[MySQL]` settings, all but `ServerID`, `Host`, `Port` and `Database`: those need a restart of the server. `Engine = mysql` takes every one of them at the next start (a running exchange says so on the console), `mysql-primary` also `User`, `Password` and `ServerPublicKey`.
- **Console:** the mirror writes `[ZitroStats] MySQL: ...` lines (`connected to ...`, `mirror failed: ...`; the same error at most every 10 minutes), `Engine = mysql` writes `[ZitroStats] shared database: ...` lines. An error the database itself answers reads `MySQL error <n>: <text>`.
- **Timeouts:** 2.5 seconds to connect and 30 seconds for every answer. A slower answer (a busy database, a lock another server holds) counts as a lost connection (`the connection to the database was lost (no answer)`); the next try opens a new one.
- **No client library.** ZitroStats speaks the MySQL protocol itself, so the 32-bit server writes into any MySQL or MariaDB - 32- or 64-bit, on the same machine or another one - without `libmysql.dll` or `libmysqlclient.so`. Tested against MySQL 8.4 and MariaDB 11.4 with the login methods servers use: `caching_sha2_password` (the MySQL 8 default, including the first login after a server start, when the password is sent encrypted with the server's RSA key) and `mysql_native_password`; `sha256_password` works with the server's RSA key as well. What it does not do is an encrypted (TLS) connection: a user made with `REQUIRE SSL` or a server with `require_secure_transport = ON` refuses the login, and the console shows the answer of the database (for `REQUIRE SSL` that is `Access denied`). So the statistics, the account records and the login cross the network unencrypted: reach a database on another machine through a LAN, a VPN or an SSH tunnel. The RSA key that protects the password of the full `caching_sha2_password` check is taken from the database itself only when it runs on the same machine (`127.0.0.1` or `localhost`; connections go over IPv4), because over the network somebody on the way could send his own key and read the password; for a database on another machine set `[MySQL] ServerPublicKey` to the path of its `public_key.pem`, or give the user `mysql_native_password`. Other login methods (MariaDB's `ed25519`, PAM, LDAP and the like) are not supported either.
- **Text:** the tables are `utf8mb4`; player and map names are converted from `[General] SourceCodepage`. Values are sent as hex literals, so no name a player chooses can change a statement.

---

## Statistics website

The folder `website/` holds the website: PHP that reads the tables the game servers write (`[MySQL] Engine = mirror`, `mysql` or `mysql-primary`) and never changes the records itself. Its decisions - a run approved, the difficulty of a map, a reset, a backup - reach the game server through `zs_climb_decisions` (see [Climb](#climb)), and changes of `settings.ini` through `zs_settings_requests`. One site serves several servers (ServerIDs), in English and Polish.

- **Public pages:** the servers with their current map, players and live chat; the players and their profiles; rankings and seasons; weapons; maps with a preview of their objects, heat maps and statistics; the Climb boards, the run history and the map of the day; replays drawn in the browser with the weather of the map, with the server demo where there is one and background music; the live map of a running game, with its chat beside it (made wider or narrower, or folded).
- **Player accounts:** players sign in with their game account or Steam. A member signed in with Steam moves the account of a computer (a profile played without Steam, protected with `/register`) into the Steam profile of the same server with its password from the game: the game merges the two, with a backup first, and once it has, what the old account had on the website (favourites, ratings, lists, follows, comments, conversations) comes along; a move the game refuses (the old account is playing, say) changes nothing on the website. Signed-in players mark favourite maps and rate maps, and choose who sees their lists. Limits per account and per network stop flooding, and a burst of equal ratings waits for a moderator before it counts.
- **Comments, messages and friends:** signed-in players comment on runs and maps in threads with replies and votes, write private messages to each other, invite friends and block players, in BBCode or Markdown with a preview; each chooses in its privacy who may write to it and invite it, which notifications it gets (each kind has its own switch; messages and what the moderation decided about it always come) and whether the game tells it of new messages, and in **Player account → Sounds** the sound of each kind of notification. A comment or a message can be reported. Everything has its limits and switches in **Admin → Community** ([website/README.md](website/README.md#comments-messages-friends-and-reports)).
- **Moderators:** the admin makes players moderators. They approve or hide ratings, one by one or all at once, block accounts from rating or favourites for a time, and mute accounts in the chat of the website (from 30 minutes to a month; until further notice by an admin), where they see the lines written from the website; a member who keeps writing too fast is muted for 10 minutes by itself. They decide the reports of comments (and of messages, when the admin lets them): close them with an answer, remove the words, warn the author or mute its comments or messages; they approve, remove and restore comments. Every action goes to the moderation log.
- **Admin panel:** the review of Climb runs and its rules, map uploads (who may upload to each server is set in the list of servers), the map rotation of each server (removing a map can be undone for 30 seconds, and the history records who changed what and when), music, the sounds of the notifications, appearance, the menu of the website (short or full), seasons, servers, network limits and the community settings. **Server data** resets a player, all maps, all players or the sums of a server, removes inactive accounts, removes or numbers again the archives of seasons, ends a season, merges two accounts and makes or restores backups; **Game settings** changes the settings of `settings.ini` a website may change (messages, HUD, map vote, team balance, seasons, ranking, matches, Climb) after a review of the changes. Both ask for the admin's password again, and the game server saves a backup (or the old `settings.ini`) first. The page Map archive (off by default) lists every map file of a server's map folders; `tools/thumbs.php` draws its pictures ahead of the visitors and `--pack` prepares the archive of the whole collection. Requests of the players (a map for the rotation, a coop mark) are decided in the moderation.
- **System status:** **Admin → System status** shows on one page the fight log, AntiFake, the decisions the game took, the queues, the replays and demos of the runs, the mail and the shared map files.
- **E-mails:** the website sends the e-mails of the game servers (`[Mail] Method = website`, the default since 7.7.0: the codes of `/setemail` and `/forgotpass` and the security notices) and of its own members: in **Player account → Notifications and e-mail** a member chooses which notifications also come by e-mail (private messages, friends, replies, moderation, requests, runs, followed players, a beaten time), to the verified address of one of its game accounts; nothing is sent to a member who chose nothing, every such e-mail has a one-click way out, and a member gets at most a set number a day. The mail worker (`tools/mail-worker.php`, a service or a scheduled task) sends them in the member's language through PHP's `mail()` or an SMTP server; **Admin → Mail** sets the sender, the way out, the kinds the members may choose and the limits, sends a test e-mail and shows the log with hidden addresses ([E-mail recovery](#accounts-and-identity)).
- **Fight log:** with `[FightLog]` on, every death of a player by a player can be checked later: the list of a server's fights, the page of a fight as `!lastfight` shows it, and a card in the profile; see [Fight log](#fight-log).
- **AntiFake:** with AntiFake Extended on a shared database the panel shows what AntiFake keeps about the accounts of the players, masked, to the admins alone, and the website keeps an archive of the visits; see [AntiFake on the website](#antifake-on-the-website). A signed-in player finds what it keeps about their own accounts on **My AntiFake data**, which starts with **My week**: the visits by day.
- **Setup:** `install.py web` creates the site and `install.py grants` the rights of its database account, as [INSTALL.md](INSTALL.md) describes; [website/README.md](website/README.md) covers the configuration, several servers and security.

---

## Fight log

With `[FightLog] Enabled = 1` (7.12.0, off by default) a game server keeps every death of a player by a player in the website's database with what `!lastfight` shows of it, so that every kill can be checked later on the website.

- **What is kept.** One row a death (`zs_fights`): the time, the map, the victim and the killer (account and name), the weapon, the zone, distance and flight of the hit that killed, the dodge estimate, the points lost and gained, the assists and the length of the life, with the record of the fight: who took part (bots marked), every hit both ways with its zones, damage, health, distance, flight, speed and dodge, the kills and the notes of the HUD, from `[LastFight] BeforeSeconds` before the death to `AfterSeconds` after it. Deaths by a bot, by the world or by the player himself are not kept; a teammate's kill only with `TeamKills = 1`; `OnlyCounted = 1` keeps only the deaths the statistics counted.
- **Turning it on.** Add `[FightLog]` to `settings.ini` and restart the game. The first copy to SQL makes the tables; after it give the website its rights again (step 4 of the [upgrade](INSTALL.md#upgrade-from-any-version)): they cover only tables that are there.
- **When it runs.** It needs the copy to SQL (`[MySQL] Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`); a `[Climb]` server that counts no fights (`CountCombatStats = 0`) keeps it off. The game thread never waits for the database: the copy to SQL writes a fight when its record closes, up to 200 a pass, and keeps up to 2000 waiting while the database is away.
- **How long and how much.** `KeepDays` (1-365, 90 by default) and `MaxSizeMB` (64-16384, 256 by default): the oldest fights go when the log counts 70% of `MaxSizeMB`, which leaves room for its indexes and free space. A smaller value deletes the oldest fights for good at the next pass. The file of the table never shrinks by itself (`OPTIMIZE TABLE zs_fights`, by hand); `tools/server_monitor.py` warns when it grows past 1.5 times the limits. `/zs_status` shows the fights, the size, the oldest and the lost ones.
- **Accounts.** Merges, resets of a player and resets of all players or of the server reach the fights already written, in portions (`zs_fight_accounts`); the website follows them, so a fight names the account as it is now (a reset player by his name alone). A reset of all players or of the server deletes the fights before it. A restore of a backup of the statistics (`/zs_restore`) undoes none of it.
- **On the website.** The card **Last fights** of a server's page and the list (`?p=fights`, newest first, by weapon, team kills when asked), the page of a fight (`?p=fight&id=N`: the facts, the hits second by second both ways, who hit the victim and whom the victim hit), the card **Fights** of a profile (his deaths and kills, by opponent and weapon), the line of the log in **Admin → Server data**, the section `[FightLog]` of **Admin → Game settings** with its warnings, and a paragraph of the page **Privacy policy**. The website's account only reads the three tables.
- **Privacy.** A player who hides his statistics or his activity is a hidden player in every fight, for everybody; an account forgotten at its request is a removed player ([INSTALL.md](INSTALL.md#forgetting-an-account)).
- **Backups.** A dump may leave the fights out: `mariadb-dump --ignore-table=<database>.zs_fights <database>`, then `mariadb-dump --no-data <database> zs_fights` into the same file for the empty table. The small tables `zs_fight_state` and `zs_fight_accounts` go whole. Restored, the log starts from zero, and the numbers of the fights go on.

---

## AntiFake on the website

With AntiFake Extended on the game servers keeping one shared database (`[MySQL] Engine = mysql`, AntiFake 2.1.1 or newer), the admin panel has a group **AntiFake** (7.10.0): what AntiFake keeps about the accounts of the players, to read, and - with AntiFake 2.2.0 (7.11.0) - its settings and the decisions about pairs.

- **What the admins see.** **Overview** (accounts, new accounts, the days played, the state of the data), **Players** (a search by name, former name, similar name, Steam, computer, address or account number), **Account** (names, Steam accounts, computers and addresses with their dates and who else used them, the visits, a calendar of the days played, the linked accounts), **Multi-accounts** (pairs that share a computer, a Steam account or an address, how their play times and days fit together, candidates by place), **Activity** (the last visits and visitors, the days, the places) and **System** (the connection, the index, the archive, what the players see, the privacy of the panel, the journal). An account has the number the game shows (`/statusa`). **AntiFake settings** (AntiFake 2.2.0) change the settings of the game servers and the limits of keeping shared by all of them, with a review, the password again and a history of the answers with Undo; the pairs can be decided (same person, family, ignore, clear) and **Multi-accounts → Groups** joins the pairs worth a look. Each change is a request the game server checks against its own list, ranges and floor.
- **Masked by default.** Addresses, computers and Steam accounts are masked until an admin asks for the full view with the password again (30 minutes by default). Every full view, every search by a value and every change of a switch goes to a journal in AntiFake's database that the panel cannot change or remove; a searched value never stands in the address of a page.
- **What the players see.** The public page **Privacy policy** (`?p=privacy`, linked in the footer) says what is kept, why, for how long, who sees it and whom to ask for a removal. The list **Last visitors** (names and times, no addresses or places) is off until an admin turns it on, shows only while the games let it (`PlayerLastVisitors = all`, public commands on) and leaves out the players who hide their activity. **My AntiFake data** (Account, off by default) shows a signed-in player, on request, what the game lets him see about his own accounts linked by Steam, the addresses masked.
- **The archive of visits and the days of activity.** AntiFake keeps the 200 newest visits of an account at most. The background worker (`tools/antifake-worker.php`, the service `zitrostats-antifake`) copies every visit into the website's archive (when, how long, the name, the address and the computer) for 12 months, and the days of activity (the date, the time played and the number of visits, without the address or the computer) for 400 days; the totals of days, weeks and months stay. The periods are set in the worker's file, and `archive_visit_days = 0` turns the archive off: what was collected stays until it ages out, or `--archive-reset` empties it at once. The archive cannot be rebuilt from AntiFake, so the backups of AntiFake's database keep it with its data; when the data of AntiFake look restored or replaced, the archive pauses until the owner of the server lets it go on.
- **Threat model.** Only the admins see the data: the panel reads through a database account of its own that has no right on the tables of the games and writes only requests, journal entries and jobs; the worker reads the games' tables with an account that cannot write and writes the website's tables with one that cannot read the games', as a system user of its own outside the website's files; the website's public account has no right in AntiFake's database and inserts nothing but the asks of My AntiFake data, and the public pages read only a public set without addresses, places, computers or Steam ids.

Requirements: [REQUIREMENTS.md](REQUIREMENTS.md#antifake-optional); connecting it, the archive and a player's request to forget its account: [INSTALL.md](INSTALL.md#antifake-in-the-admin-panel); the pages: [website/README.md](website/README.md#antifake).

---

## Files, backups and admin safety

- **Journal and snapshots.**
  - Player statistics go to the journal every `JournalFlushSeconds`, map and server totals once a minute.
  - A new snapshot is written `CompactIntervalMinutes` after the last one (when anything changed) or when the journals since it reach `CompactJournalMB`. Both count over restarts and `/recompile`: the time from the date of the last snapshot, the size from the journals on disk since it, so a server restarted often still folds its journals. A start writes no snapshot by itself. `/zs_perf` and `/zs_status` show the journal since the last snapshot (`KB since snapshot`), the runs before this one included.
  - The previous snapshot is kept as `zitrostats.zsdb.prev`, together with the journals it needs.
  - A damaged snapshot or journal end is detected by checksums, and the last good state is loaded: the previous snapshot with its journals, or a journal up to its damaged end. A journal file found under the number that is about to be used is never appended to; it is renamed to `*.journal.<date>.old`.
  - A journal that cannot be written (a full disk) makes ZitroStats write a full snapshot instead, and again every minute and when the server stops, until one is on the disk. When there was no room until the end, `errors.log` says so.
  - Records that cannot be read are left out: the console and `audit.log` count them, and the files they are in are kept as `*.damaged-<date>`.
  - When the server stops or the script is recompiled, the events queued before are applied after startup completes, the time on the names of the players still on the server is added, and only the journal is written; the next start replays it after the last snapshot. A snapshot or backup that is still being written is dropped; a due automatic backup runs again after the next start.
- **When nothing is saved.** Where it is not known what to do with the statistics - `settings.ini` cannot be read, `Engine` or `ServerID` of `[MySQL]` is wrong, the database cannot be read, one of its files cannot be opened, another server holds the data folder - people can play, but nothing is saved, deleted or exported until the cause is gone and the server is restarted. The console says why at the start, `/zs_status` at any time, every admin who joins reads it once, and `not-saved.txt` in `LogPath` holds the reason as long as it lasts: `tools/server_monitor.py` sends it as an alarm. A database of `mysql-primary` that does not answer is something else: the changes wait on the disk, and `/zs_status` counts them.
- **A database that cannot be read.** With `RestoreOnDamage = 1` (default) the unreadable files (snapshot, `.prev`, `.tmp` and journals) are renamed to `*.damaged-<date>` - never deleted - and the newest readable backup from `BackupPath` (`nickreg/backup/`) becomes the live database. With `RestoreOnDamage = 0`, or when no backup can be read, the server only reports it and saves nothing until an admin runs `/zs_restore <file>`, which is allowed in that state (not with `Engine = mysql`, where the start reads the shared database). The numbers of accounts, maps and climb runs then go on 1000 above the last one the damaged files or the backup tell, so nobody gets a number somebody had after that backup. A file another program holds open cannot be renamed: the console names it, and such a journal is never emptied or replayed. A file that cannot even be opened (its rights, another program that holds it for longer than five seconds) is not damaged: no backup takes its place, and nothing is saved until it can be read and the server is restarted. A locked folder (see below) gets neither the automatic restore nor `/zs_restore`.
- **A database of a newer ZitroStats.** A snapshot written by a newer release (a higher file format) is not damaged: it is left as it is, never replaced by a backup (also not with `RestoreOnDamage = 1`), and the library stays read-only and saves nothing. Use `main.pas` and the library of that release.
- **One server per data folder.** `zitrostats.lock` stops a second server from using the same `DataPath`. That server says at once that it waits for the folder, which a server that was just stopped may still hold, and tries again for 40 seconds (`mysql-primary`: until it is free, as it waits for its database). Then it prints `ERROR: data directory ... is locked or not writable (...) - statistics are NOT saved`, keeps nothing and exports nothing. The same happens when the data cannot be loaded.
- **Backups.**
  - Backups are saved in `BackupPath` as `zitrostats-YYYYMMDD-HHMMSS-auto.zsdb`, `-manual.zsdb` (`/zs_backup`) or `-before-<operation>.zsdb`. Each is a complete snapshot of the moment it is finished: what changes while it is written is in it too. A second backup made in the same second gets a number before the reason (`zitrostats-YYYYMMDD-HHMMSS-2-<reason>.zsdb`, `-3-` ...), so no backup overwrites another and the automatic ones still end in `-auto.zsdb`. On Linux only the account of the server can read the backups and the files of the statistics (they hold the password checks and e-mails of the accounts): a backup program of your own runs as that account or as root.
  - Automatic backups run every `AutoBackupDays` (default 14, 0 = off), the first one right after the first start; the newest `BackupKeep` automatic backups are kept. A date of the last automatic backup more than a day in the future (a clock that was wrong) counts as due: the backup runs at once.
  - Backups made with `/zs_backup`, `before-<operation>` backups and those made from the website are deleted once they are `[Database] BackupDays` (30) days old (0 = never); the 5 newest backups always stay. The copies of `settings.ini` kept before a change from the website and the replays an operation removed (`BackupPath/trash-*`, put back by restoring the backup made before it) expire the same way.
  - `/zs_backups` lists the 10 newest; `/zs_restore <file>` restores one (refused with `[MySQL] Engine = mysql`, see [MySQL / MariaDB](#mysql--mariadb)).
- **Two-step admin operations.** Resets, restores, merges, `/zs_unregister`, `/zs_setpass` and `/removeolderthan` need:
  1. The command says what will happen.
  2. The same admin confirms within `ConfirmSeconds` with `/yes <ConfirmPassword>`.
  3. A backup named `before-<operation>` is saved before the operation runs (not for `/zs_setpass`, which changes one password, and not while the database is read-only).

  An operation from the website's **Admin → Server data** needs no `/yes` either: the website asks for the admin's password again (and for the biggest for the name of the server), and the library saves the `before-<operation>` backup the same way and answers in the row of `zs_climb_decisions` (see [website/README.md](website/README.md)). An operation the game server has not taken within an hour (it was off) expires and is not run.

  `/zs_fixpoints apply` needs no `/yes` but saves its `before-fix-points` backup the same way, and waits while another operation waits for `/yes` or runs.

  A wrong password - or `!yes <text>` typed in public chat - locks `/yes` for `ConfirmLockMinutes` and cancels the operation that was waiting; `/yes` typed without a password is only a hint to use `/yes <ConfirmPassword>`. While an operation waits for one admin's `/yes`, another admin's operation is refused until it is confirmed, cancelled or its `ConfirmSeconds` are over; an admin who starts a new one replaces his own waiting operation and is told so. The server console and every admin connected over TCP (Soldat Admin) count as one admin: one of them can confirm what another started.
- **Audit log.** With `AuditLog = 1`, `audit.log` records every admin command - ZitroStats' and Soldat's own - with the admin's name, IP address and account (the server console and TCP admins as `console`, without an address; the passwords of `/yes`, `/zs_setpass`, `/password` and `/adminlog` and the text of `/pm` are written as `***`), confirmed admin operations, account events and e-mail errors. Internal errors go to `errors.log` (at most 10 lines a minute of each place and kind of error, then one line with how many more there were), and what the stop of the game could not write to the website's database any more: an answer to a request of the website, fights of the fight log, a merge or a reset it should have followed (the stop waits 3 seconds for that at most). Line breaks and other control characters in names and texts are written as `?` in every log. `crash.log` records every serious exception of the server process (any module: the server, Steam, a script library) with module, address, registers, a stack trace and the last events of ZitroStats; a C++ exception also with the place that raised it. Exceptions that Free Pascal code raises and catches itself (code E0465043) are not written; one that nothing catches is written before the process ends (`not caught by any handler: the process ends`).

---

## Colours

Every colour ZitroStats writes in the game is a setting, so the output can match the rest of
your server. They live in `[Colors]` in `settings.ini` and are written as `RRGGBB` (a `#`, a
`$` or a `0x` in front is allowed). A line left out keeps the built-in colour.

| Setting | Default | Where it is used |
| :-- | :-- | :-- |
| `ColorHeader` | `FFD700` | the title line of a table |
| `ColorSubHeader` | `00E5FF` | the section lines inside a table |
| `ColorCombat` | `55FF55` | kills, deaths, streaks |
| `ColorShooting` | `FFFFFF` | shots, hits, accuracy |
| `ColorFeats` | `FFB703` | sprees, achievements, records |
| `ColorObjective` | `FFA500` | flags, points, admin commands |
| `ColorTeamplay` | `FF6B6B` | assists, team damage, balance |
| `ColorMatches` | `A8E6CF` | matches, rounds, wins |
| `ColorActivity` | `B0C4DE` | time played, visits, rules |
| `ColorHint` | `80D0FF` | the legends under a table |
| `ColorTop1` / `ColorTop2` / `ColorTop3` | `FFD700` / `E0E0E0` / `CD7F32` | the first three places |
| `ColorYou` | `00FF66` | the row that is you |
| `ColorOtherRow` | `9BD0E8` | the other rows of a ranking |
| `ColorBad` | `CC3300` | something went wrong |
| `ColorGood` | `66CC66` | something worked |
| `ColorWarn` | `FF8C00` | something to notice |
| `ColorRankLine` | `00E5FF` | the rank line of a profile |

A colour that is not a hex number from `000000` to `FFFFFF` is refused with a line in the console
and the built-in one is used, so a typo never leaves the output unreadable. Write all six digits:
`FFF` is read as `000FFF`.

---
## Building from source

Requirements: Free Pascal 3.2 for **i386**, because the Soldat server is 32-bit. On 64-bit Linux that is the official `fpc-3.2.2.i386-linux.tar` (it has every package the library uses; the i386 packages of Debian and Ubuntu do not), `binutils` and the 32-bit C library files (`libc6-dev-i386`):

```bash
sudo apt-get install binutils libc6-dev-i386
wget https://downloads.sourceforge.net/project/freepascal/Linux/3.2.2/fpc-3.2.2.i386-linux.tar
tar xf fpc-3.2.2.i386-linux.tar && cd fpc-3.2.2.i386-linux && sudo ./install.sh
```

```bat
cd scripts\ZitroStats-Core\source_dll
build.bat            :: zitrostats_dll.dll
build.bat debug      :: range and overflow checks, line numbers kept in the library
```

```bash
cd scripts/ZitroStats-Core/source_dll
sh build.sh          # zitrostats_dll.so
sh build.sh debug    # range and overflow checks, line numbers kept in the library
```

`crash.log` names a place in the library as `zitrostats_dll.dll+0002A628`, with a debug build too. The line of the source comes from that very library file: add `10000000` (hexadecimal, where the library wants to be loaded) to the offset and ask the `gdb` that comes with Free Pascal: `gdb -batch -ex "info line *0x1002A628" zitrostats_dll.dll`.

`build.sh` writes the new library beside the old one and renames it over it: a running server keeps the library it loaded; the new one takes effect when the server starts again.

`build.sh` first compiles a small library with the same units. When a package is missing it names the unit and says how to get it, instead of stopping the real build halfway (`Can't find unit StrUtils` means the packages of FPC are not installed or not in `fpc.cfg`). `FPCUNITS=/usr/local/lib/fpc/3.2.2/units/i386-linux sh build.sh` reads the packages from that folder whatever `fpc.cfg` says.

MySQL - the mirror and the database of every server - is always part of the library and needs nothing else on the server.

The scripts compile into `source_dll/build/` and copy only the finished library into the script folder. `clean.bat` / `clean.sh` remove `build/`.

The tests in `source_dll/tests/` are plain programs. `python tests/run_all.py` builds the library and runs every test, the ones of the website and the installer too, in a copy of its own (its head says what each group needs; `--mariadb` and the folder of a MariaDB add the SQL tests). On Windows `run_tests.bat` runs the tests of the library that need no database, after `build.bat`; `run_tests.bat climb dll` runs two of them. By hand, for example:

```bash
mkdir -p build/test
fpc -Mobjfpc -Sh -Fu. -Fi. -FUbuild/test -FEbuild/test tests/test_engine.pas
```

`test_dll` takes the path of the built library as its argument. What each group of tests needs is in [REQUIREMENTS.md](REQUIREMENTS.md#tests-developers). Three programs are not tests but tools: `tests/check_settings.pas <settings.ini>` reads a settings file with the reader of the library and prints every warning with its line and whether that server would save anything, and why not (exit code 0 or 1; what may be a secret is not printed), `tests/bench_db.pas [accounts]` times the heavy paths on a large ranking (60000 accounts by default), and `tests/bench_climb.pas` the markers and the HUD of the climbers.

---

## Troubleshooting

| Message or problem | Cause and fix |
| :--- | :--- |
| Soldat logs `Can't keep up, tick took ...` near joins or at regular intervals | Record the loaded library hash from startup and compare two `/zs_perf` reports across the incident. `clock incl. output` measures the clock callback from `ZS_Frame` through applying queued actions in Soldat. `output polls deferred (busy queue)` counts polls retried on a later tick. The game log measures the whole server. To isolate join delays, repeat the same join and team change on a copy with the same map, database and players, first with ZitroStats alone and then with the other scripts enabled. |
| `ERROR: zitrostats_dll could not be started (code -15)` (or another negative number) | `main.pas` and the library come from different releases: the library answers with its own API number, negative, when `main.pas` speaks another one. Copy both again and delete `main.psb`. A library of an older release is reported this way too: `main.pas` loads with it (the newer calls are delay-loaded) and says so at the start instead of ScriptCore's `Cannot Import`; `main.pas` then keeps the account commands out of the console log (see [Commands](#commands)). |
| `ERROR: zitrostats_dll could not be started (code 0)` | The library could not start its engine; nothing of it keeps running. Look at the console lines before it. |
| `WARNING: the admin token was already taken - admin commands are disabled until the server restarts.` | Another script called the reserved `ZS_Claim_Token` first. Remove that script and restart the server. |
| Changes to `main.pas` have no effect | The server runs `main.psb`, the compiled script of the old version: delete it and restart the server. |
| Script error about `zitrostats_dll` or an unknown external | The library is not in `scripts/ZitroStats-Core/`, the folder was renamed, or `AllowDlls` is off. |
| Linux: `Cannot Import dll` and `cannot restore segment prot after reloc: Permission denied` | SELinux (Fedora, RHEL, CentOS in enforcing mode) refuses a library whose code the loader has to relocate, as the `.so` built by `build.sh` does. Allow it once: `chcon -t textrel_shlib_t scripts/ZitroStats-Core/zitrostats_dll.so`. Debian and Ubuntu load it as it is. |
| `ERROR: settings.ini cannot be read. Statistics are NOT saved` (after `Cannot read ...`) | The account the server runs under may not read the file (installed as root?): give it `scripts/ZitroStats-Core` with everything in it and restart. Until then the built-in settings count. |
| `ERROR: [MySQL] Engine = ... is not local, mirror, mysql or mysql-primary` or `[MySQL] ServerID = ... is not a number from 1 to 65535` | A typo in `[MySQL]`: nothing is saved (with `mirror` and a wrong `ServerID` only the copy stops). Correct the line and restart. |
| `WARNING: data directory ... is locked or not writable (...). ZitroStats waits for it`, then `ERROR: ... - statistics are NOT saved` | Another server uses the same `DataPath`, or the folder is not writable. The warning alone is normal right after a crash or a restart: the folder was free again in time. |
| `ERROR: cannot open ... in ...` | A file of the statistics is there, but the account of the server may not read it (the server ran as root once?), or another program holds it. Nothing is lost: correct it and restart the server. |
| `ERROR: the database in ... could not be read` | The data files are damaged (or there are journals without a snapshot). With `RestoreOnDamage = 1` ZitroStats renames them to `*.damaged-<date>` and continues from the newest readable backup by itself; otherwise, or when no backup can be read, use `/zs_backups` and `/zs_restore <file>`, which work in this state. |
| `ERROR: loading failed: ... - statistics are NOT saved` | An error stopped the loading; the text says which. No backup is loaded and `/zs_restore` is refused: fix the cause and restart. |
| `ERROR: the database in ... was written by a newer ZitroStats` | The files come from a newer release. They are left as they are and nothing is saved: use `main.pas` and the library of that release. |
| `ERROR: import of ... failed` | The 4.x accounts file cannot be read. Nothing is saved: fix or remove the file and restart. |
| A line `library ... (... bytes, sha256 ...)` at start | Normal: it says which file the server really runs. A `WARNING` after it means the library was loaded from another folder. |
| "Cover (live)" or "Cover (shot)" looks wrong | With `[Bridges] MapGeometry` the library casts the rays on the map file: `/zs_perf` says whether it read it (`map walls: ...`). Without it, set `[Debug] RayCastLog = 1`, `/zs_reload`, and kill a bot: every kill prints what `Map.RayCast` answered for both lines and how the kill was counted. |
| A climber reads `runs are not timed here`, the console `climb: runs are not timed here` | The library does not read the server's memory: `[Bridges] MemoryReads = 0`, or it was switched off. `/zs_perf` says why. |
| `bridges: hook CreateBullet not found` / `... holds other code` / `memory: not available: ...` in `/zs_perf` | The server is not the Soldat 2.8.2 build the library knows, or another program changed its code there: the script reads the players itself. Nothing to do; `[Bridges] ServerHook = 0` and `MemoryReads = 0` stop the attempts. |
| `The server's memory is not read any more (/zs_perf tells why)` | The check once a second found a player whose properties differ from the server's memory (`memory: off: soldier <n>: <what> differs ...`). The script reads the players itself until the server restarts; please report the line. |
| `MySQL: ... Access denied` or `shared database: ... Access denied` | The user, the password or the host part of the user (`'user'@'%'`, `'user'@'localhost'`) do not match, or the user was made with `REQUIRE SSL` (ZitroStats does not speak TLS); the same login has to work with `mysql -h <host> -u <user> -p` with TLS turned off. |
| `... the server wants the password method ...` | The user was made with a method ZitroStats does not speak (MariaDB's `ed25519`, PAM, LDAP): give it `mysql_native_password` or `caching_sha2_password`. |
| `... wants the full password check, which without TLS needs its RSA public key ...` | The database runs on another machine and checks the user with `caching_sha2_password` or `sha256_password`. Copy its `public_key.pem` (in its data folder; `SHOW STATUS LIKE 'Caching_sha2_password_rsa_public_key'` shows it as well) to the game server and set `[MySQL] ServerPublicKey` to its full path, or give the user `mysql_native_password`. |
| `... cannot reach the database` | Host or port wrong, the database server is down, or a firewall is in the way. The mirror and `Engine = mysql` try again on their own. |
| `... the connection to the database was lost (no answer)` | The database closed the connection, or took longer than 30 seconds to answer (busy, or waiting for a lock). The mirror and `Engine = mysql` try again on their own. |
| `... Unknown database ...` | Check the database name in `[MySQL] Database`. For a new MariaDB installation, use `install.py database --db-setup create --role game --database NAME --user GAME_USER` or ask your database administrator to create it. The game writer creates its tables at startup. |
| `shared database: ... so nothing is exchanged until ... started again ...` | The first start with `Engine = mysql` did not reach the database (`has not joined the database yet`), or joining it or reading it back failed. Restart the server while the database answers; one that has not joined yet joins then. After `reading it back failed`, what the server collects until that restart does not reach the database. |
| `another running server uses ServerID ...` | Two servers of one database have the same `[MySQL] ServerID`, or the server that had it vanished without closing its connection. The start waits about two minutes for the number. Still taken after that: give this server a `ServerID` of its own and restart it. |
| `shared database: WARNING: ... cannot be read` | The named rows of the database are damaged. Nothing is written over them; restore them from the dump of the database, or remove them while the server runs ([Engine = mysql](#engine--mysql-one-database-for-every-server)). |
| `shared database: ... needs InnoDB` | A `zs_db_*` table uses another table engine: run the `ALTER TABLE ... ENGINE = InnoDB` the line names. |
| The server stops without a message | Look at `logs/zitrostats/crash.log`. From the start of the server (the line `ZitroStats <version> diagnostics started` with the time) it records every serious exception of the server process - in any module, the server, Steam or a script library - with module, address, registers, a stack trace and the last events of ZitroStats, and a Free Pascal exception that nothing caught. If the last start has no record after its line, the process ended without such an exception (closed, killed) or ZitroStats was not running; on Linux the file is not written. |
| `Set ConfirmPassword in the [Admin] section of settings.ini ...` | Every operation confirmed with `/yes` (resets, restores, merges, `/zs_unregister`, `/zs_setpass`, `/removeolderthan`) needs `[Admin] ConfirmPassword`. |
| A team score jumped and went back, or a capture did not count | The score guard took a point back that the server gave for a join, a team change, a double capture or a match without opponents; the line is in `integrity.log`. `[Integrity] Enabled = 0` turns it off. |
| A player was moved to the other team, or could not join a team | The team balance. `/balinfo` shows every player's strength and the last decisions (all of them are in `teambalance.log`); `/bal off` pauses it, `[Balance] Enabled = 0` turns it off. |
| `WARNING: scripts/... looks like another team balancer` | Two balancers move players against each other: turn one of them off. |
| No e-mails | Check `[Mail] Enabled = 1`. With `Method = website` (the default): the website's database for the game (`Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`; the console warns at the start otherwise), the mail worker running (**Admin → Mail** shows its last pass, the queue and the log with the reason of a failed e-mail) and a sender address of your domain with SPF, DKIM and DMARC. With curl, sendmail or your command: a valid `FromAddress` (otherwise the console warns at start and e-mail stays off) and the program itself; delivery errors are in `audit.log` (`mail: delivery failed`). `/forgotpass` needs an address verified with `/verifyemail`, `MinIntervalMinutes` and `MaxPerDay` limit the e-mails of each account, `MaxPerDayServer` those of the server and `MaxPerDaySource` those one computer or network asks for (`audit.log` says when the server reached its limit). |
| `Please wait N s before the next search or page.`, `The server is busy with other lists, try again in a moment.` | The limits of the heavy lists: `[Commands] SearchCooldownSeconds` and `HeavyCooldownSeconds` per player, three lists a second on the whole server (see [Commands](#commands)). |
| `Wait a moment - your last answers are still being sent.` | 300 or more lines of the player's earlier answers still wait to be sent; the command is answered once they are out. |
| `Logins to this account from here are locked for N min.` | `LoginMaxAttempts` wrong passwords came from this computer or network; the owner elsewhere can still log in, and `/forgotpass` works. |
| `settings.ini: [section] key=value ...` lines in the console | A key is misspelt or a value is invalid or out of range; the line says what is used instead. |

For scripts that read statistics from ZitroStats see [DEVELOPER_API.md](DEVELOPER_API.md).

---

## License

ZitroStats is released under the [MIT License](LICENSE).

Author: **Dominik (TryHackX)**, based on the original ZitroStats by Zitro.
