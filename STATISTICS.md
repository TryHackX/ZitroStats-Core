# ZitroStats 7.21.0 - Statistics reference

This document lists the statistics ZitroStats 7.21.0 collects, how the code counts them and where they are shown. It is written from the source code (`source_dll/`, `main.pas`). Setting names are given as `[Section] Key`; the values in brackets are the ones in the public `settings.example.ini`.

Climb map history includes two populations. The approved-PB chart counts players. The finish-time chart counts timed finishes, including slower repeats, guests and later moderation decisions. Each COOP capture contributes one team time. A sample starts at its first observation and belongs to one server, mode, map file and checkpoint layout. The website displays its start date.

Climb attempts (`[Climb] AttemptMinSeconds` (3), `AttemptMinDistance` (120), `AttemptsPerMinute` (6)): a run is an attempt of the map once it is real - it went on 3 s, the player got 120 px from where it started (R, a death or a capture says where the player is) or it finished - and at most 6 attempts of a player count a minute; a finish always counts, and an account keeps its count over a reconnect. An attempt counts once a run, for the map, the profile and the record of the account on the map, which the first attempt makes; R pressed again and again at the start counts nothing. A SAVE run is one attempt through its deaths and loads. `AttemptMinSeconds = 0` counts every start. Counters kept from before 7.5.0 counted every start. The share of players who finished (players with a finish of the map / players with an attempt) does not depend on how many attempts a player makes.

## Contents

1. [Basics](#basics)
2. [Where to look](#where-to-look)
3. [Command outputs](#command-outputs)
4. [Metrics for !topby, !topweaponsby and !topmapsby](#metrics-for-topby-topweaponsby-and-topmapsby)
5. [Achievements](#achievements)
6. [Ratings, points and leagues](#ratings-points-and-leagues)
7. [Team balance](#team-balance)
8. [Exports](#exports)
9. [Fight log](#fight-log)
10. [Counted but only in exports or the API](#counted-but-only-in-exports-or-the-api)
11. [Changed in 5.6: the server read directly](#changed-in-56-the-server-read-directly)
12. [Changed in 5.7](#changed-in-57)

---

## Basics

### When statistics are counted ("statistics are on")

The code checks a condition called `StatsOn` at the moment of every event (kill, hit, shot, flag event, and once per second for time counters). Statistics are on when all of these are true:

- The library has finished loading its data.
- At least `[Ranking] MinHumansForStats` (2) human players are in the game. Spectators do not count.
- The line-up is filled (`TeamsFilled`):
  - Team modes (TM, CTF, INF, HTF): if `[Ranking] MinTeamPerSide` (0 = off) is above 0, the two teams with the most human players must each have at least that many humans.
  - Free-for-all modes (DM, PM, RM): if `[Ranking] MinFFAHumans` (0 = off) is above 0, at least that many humans must be in the game.

Time alive and the longest life use a stricter condition, `SurvivalOn`: statistics are on and at least `[Ranking] MinHumansForSurvival` (2) humans are in the game.

The score guard (`[Integrity]`) takes team points back that Soldat gives for a join, a team change, a double capture or a match without an opposing team. What it takes back is never counted: the capture is no capture, and the kill the server makes to end a survival round or to stop somebody joining alive is no death, no selfkill and no loss of points (Soldat counts no death for it either). That is a hit of 4000 on oneself only from the server: at the end of a round or in the tick of a team change; the same hit from a script (`Player.Damage`) is a real death and a selfkill (5.7).

A few things are counted even while statistics are off: spectator time, the play and spectator time stored with each name of an account, map joins, leaves, kicks, spectator joins, map loads, map votes and their results, the players over the match, match durations, aborted matches, the online peak, the number of server sessions per day and the form on the map that the team balance uses.

### Whose statistics are counted

- A player records statistics only when the session is bound to an account that records statistics:
  - A Steam player gets the account of the SteamID once Steam confirms it (the library waits up to `[Identity] SteamAuthWaitSeconds`, 8). Until then the player records nothing. Without a confirmation in that time the account of the computer is used, and a later confirmation moves the player to the Steam account.
  - A player without Steam gets the account of the computer (HWID).
  - A password-protected account records nothing until `/login` or from a trusted computer. The HUD then says `Not logged in - stats are not saved`.
  - If the account is already used by another player on the server, or the game sent no HWID, nothing is recorded for that session.
- Such players still count as humans for `MinHumansForStats` and the other limits.
- While nothing is saved (the database or `settings.ini` could not be read, a wrong `Engine` or `ServerID` in `[MySQL]`), statistics are still counted in memory, but there is no daily balance and no export, and they are gone with the restart.

### Bots

- `main.pas` sends shots, grenades, knife throws, position samples, spawns, weapon changes and kit pickups only for human players. Flag events (grab, return, drop, throw, capture) are sent for bots too, marked as a bot's (`FLAG_INFO_BOT`): the clock of the fastest capture counts from the moment the flag leaves its base, whoever carries it; the statistics of a bot are not kept. Kill and damage events are sent only when at least one human takes part.
- The library counts a kill, death, hit, damage, assist, teamkill or selfkill only when the players involved are human. A kill by or of a bot gives no points, no kill, no death, no map kill, no heat map cell, no weapon matchup and no distance data.
- Bots never count toward `MinHumansForStats`, `MinHumansForSurvival`, `MinTeamPerSide`, `MinFFAHumans` or the online peak.
- Bots have no account, so they never get match results, ratings or achievements, and they are never the winner of a free-for-all match.
- Bots still affect some counters of humans: team scores (match results, rounds in CTF Survival, HTF team points), a bot teammate can be the protected or avenged player of a Savior or Avenger kill, and a hit by a bot on a flag carrier starts the Contested Hold timer.
- Whether a bot lives: with `[Bridges] MemoryReads` (5.6, on by default) the library reads every bot's life from the server's memory, and a living bot counts like a living human - in team Survival a team stands while one of its bots lives, and a DM/PM/RM round a bot outlives is won by nobody (every human of it lost it). Without the reading a bot sends no spawn and no position, so at the end of a Survival round in TM, INF and HTF a team with a bot counts as standing, and in DM/PM/RM with a bot in the game a round ends only when no human of it lives or when the server kills the last one standing.

### Definitions used below

| Term | Meaning in the code |
| :--- | :--- |
| Counted kill | A kill of an enemy (another team in TM, CTF, INF, HTF; any other player in DM, PM, RM) while statistics are on, where killer and victim are humans whose accounts both record statistics. Only counted kills move points and feed kill counters, feats, map kills, heat maps and weapon data. |
| Enemy hit | A damage event from a human to an enemy human while statistics are on, where the shooter's account records statistics. Damage that is not from the shooter's own bullet (fall, lava, script) is ignored. |
| Friendly hit | The same between two humans of the same team in a team mode. It is counted whether or not friendly fire is on. |
| Self hit | Damage players do to themselves with their own weapon. |
| Damage | Hit points of one hit, capped at the health the victim had before the hit (when known) and never more than `[Mechanics] MaxHealth` (150, or `MaxHealthRealistic` 65 in Realistic). |
| Assist | Given at a counted kill to every other human enemy of the victim (in team modes anybody on another team than the victim) whose account records statistics, whose last hit on the victim came at most `[Mechanics] AssistSeconds` (7) before the kill and who did at least `AssistMinDamagePercent` (65) % of the full health (`MaxHealth`, `MaxHealthRealistic` in Realistic) as damage in the victim's current life. Counted in every mode; several players can get an assist for the same kill. |
| Kill distance | Meters from where the lethal shot was fired to where it hit. The shot is the killer's newest shot of the same weapon that could have reached the hit in time (for straight bullets, one that lies behind the bullet in its direction of flight), so moving while a projectile flies (nade boost, M79 jump) does not change the distance. Knife, chainsaw, fists and the stationary gun measure from where the killer stood at the kill. A kill whose shot is not found has no distance and is left out of the longest and average distances. With `[Bridges] MemoryReads` (5.6) the bullet itself says where it was made (its `Initial`): the distance is from there to the hit, the number of the server's own `You killed` message, for every weapon. A bullet of a script made within 2 m of the victim (Basic-Extended finishing a bleeding or downed player) gives the kill no distance; one made farther away (its Javelin, from the launcher) is measured from there (5.7). |
| Accuracy weapons | USSOCOM, Desert Eagles, HK MP5, AK-74, Steyr AUG, Spas-12, Ruger 77, Barrett M82A1, FN Minimi, XM214 Minigun and Rambo Bow. `Shots` and `Hits` (overall accuracy) use only these. The Stationary Gun has its own counter (`M2 MG Hits`) and is not part of the accuracy; with `[Bridges] ServerHook` its shots are counted for its own weapon line (`!wep m2`). |
| Shots | Detected by `main.pas` when the ammunition of the primary weapon drops (never for knife or fists). One shot per bullet: Desert Eagles count 2 per ammo, Spas-12 6. A magazine that drops to 0 with several rounds still in it was reloaded with the reload key: those rounds are thrown away, not fired, and are not shots (see Reload). Commands show `max(shots, hits)` as shots. With `[Bridges] ServerHook` (5.6) the hook in the server's `CreateBullet` counts every bullet instead: each pellet and each bullet of the Desert Eagles as made, every grenade (frag and cluster told apart) and thrown knife; the ammunition then tells only the reloads. Bullets of other scripts are no shots, and their hits are no hits of the accuracy (their damage counts). |
| Reload | Soldat tells scripts nothing about reloading, so it is read from the ammunition of the weapon in hand. A magazine at 0 is being reloaded and the jump back to a full magazine ends the reload; the Spas-12 loads shell by shell. `main.pas` asks for the reload key only in the tick a magazine runs empty, which tells a reload with one round left from the last shot. A reload with rounds left is *manual*. A reload ends once: finished, broken off (the weapon was thrown away, or changed and not taken up again - a reload taken up again goes on where it stood, as in the game, and still ends once; a shot of the Spas-12 stops its loading and breaks it off too) or by the death of the player. A kill the server makes itself (a team change in Survival, the end of a round), a respawn, a team change, a map change, leaving and `/loadwep` end a reload without counting it anywhere. A weapon taken with an empty magazine (picked up, or given by a script) starts a reload at once. Its length is measured in game ticks and compared with `ReloadTime` of `weapons.ini` (`weapons_realistic.ini` in Realistic, or the file `/loadwep` loaded; a Realistic switch while a map runs is noticed within a second). The ammunition of a human arrives from the game a few ticks late, so a refill that comes more than 15 ticks early is only believed when the game's late "empty" does not follow; such a reload counts as finished but not in the times, and neither does one that went on after a weapon change. Counted for USSOCOM, Desert Eagles, HK MP5, AK-74, Steyr AUG, Spas-12, Ruger 77, M79, Barrett M82A1, FN Minimi, XM214 Minigun, Chainsaw, M72 LAW and both bows; not for the knife, the flamer, the stationary gun, fists or grenades. A `Game.LoadWeap` of another script is not seen. |
| Hit zone | Head, body, legs or unclear. Only hits of plain bullets, shotgun pellets, Rambo Bow arrows and the stationary gun have a zone. They are classified from the damage and the weapon's head/chest/leg modifiers (`weapons.ini`, `weapons_realistic.ini` in Realistic). Weapons whose three modifiers are not all different (for example Barrett) use a learned model of where hits land (per victim posture, after 40 samples per zone). A hit of these weapons that cannot be matched is "unclear". Explosives, flames, melee and thrown knives have no zone at all and are not counted as unclear either (data saved by older versions may still hold such hits among the unclear ones). With `[Bridges] ServerHook` (5.6) the zone is the body part the server's own hit test chose (`TSprite.HealthHit`, after its ping compensation), exact for every weapon; the damage only checks it. |
| Hurts / special hits | The weapon counters in `!otherstats`, `!allweapons` and `!wep` (knife stabs, saw hurts, nade hurts ...) count damage events, not shots. |
| Life | From spawn to death. A map change also ends a life without counting a death. So does a kill by the server itself (Survival: the end of a round, a team change mid-round, the players still standing after a capture): it is no death and no selfkill, and the kill streak goes on in the next life on the same map. A hit of 4000 on oneself is the server's only at the end of a round or in the tick of a team change; the same hit from a script (`Player.Damage`) is a real death and a selfkill. |
| Current mode | The game mode and switches of the map that is running when the command is typed. Many rows depend on it, not on where the numbers were collected. |

### Units and formats

- Distances are in meters: pixels / 14 (`PIXELS_PER_METER`). Some settings are in pixels (`CampRadius`, `EscortRadius`, `HeightAdvantagePixels`); `[CaptureTheFlag] BaseRadius` is in meters.
- Times are in seconds. The game runs 60 ticks per second; `main.pas` sends one clock event per second and the time counters add 1 per event - none while the game is paused (`/pause`, 5.7): the time played, alive, spectating, with a weapon or a flag and the length of the match stand still, and the windows of inactivity, camping, assists, multi kills and spawn kills skip the pause.
- Durations are printed as `1d 2h`, `2h 3m`, `3m 4s` or `4s`. Play time in `!stats`, `!status` and `/zs_status` uses the longer form `1d 2h 3m` or `2h 3m 4s`.
- Percentages have one decimal and never exceed 100%. `K/D` is kills / max(1, deaths) with 2 decimals.
- Counters in the command answers (kills, deaths, shots, hits, damage, points, visits ...) and signed point changes (`Season: +7.7M pts`, `Pts Delta: -12.3k`) are written in full below 10 000 and shortened above, never wider than five characters plus the sign: `12.3k`, `123k`, `4.5M`, `45.6M`, `456M`, `1.2B`. The unit is chosen after rounding, so 999 960 is `1.0M`, not `1000k`, and 9 999.7 is `10.0k`. Ids, ranks, positions, pages, slots, dates, percentages and small counts stay in full, and so do the points of the HUD line and of the welcome line.

### Game modes, switches and rating families

| Number | Mode | Kind | Rating family (`RankingFamily = auto`) |
| :---: | :--- | :--- | :--- |
| 0 | DM Deathmatch | free-for-all | FFA |
| 1 | PM Pointmatch | free-for-all | FFA |
| 2 | TM Teammatch | team | Team |
| 3 | CTF Capture the Flag | team, objective | CTF |
| 4 | RM Rambomatch | free-for-all | FFA |
| 5 | INF Infiltration | team, objective | Team |
| 6 | HTF Hold the Flag | team, objective | Team |

- `FamilyFor` uses `RatingFamilyOf`: DM, PM, RM = FFA; CTF = CTF; every other mode (TM, INF, HTF) = Team. `[Ranking] RankingFamily = ffa`, `team` or `ctf` puts every mode into that family.
- `main.pas` sends the Survival, Realistic, Advance and Friendly fire switches at every map start.
- "Objective mode" in the tables below means CTF, INF or HTF.

---

## Where to look

`[p]` = nothing for yourself, a name or part of it, or `#id`: the players on the server are searched first (the closest name among them), the accounts only when nobody on the server matches. `<pos>` = position in the points ranking - the ranking `!toppoints` and `!topi` show, on a climb server that does not count combat the PURE ranking of `!climbtop`. `<pg>` = page. Player commands work with `!` in the chat and with `/`, except `info` and `pm`: ZitroStats answers them only in the chat (`!info`, `!pm`), because `/info` and `/pm` are Soldat's own commands.

| Command or output | What it shows | Game modes / mode-dependent parts |
| :--- | :--- | :--- |
| `!zitro`, `!help`, `!info`, `!credits`, `!autor`, `!tworca` | The commands by topic on one screen. `!zitro <topic or word> [pg]`: the commands for it with a sentence each; `!zitro <command>`: one command with an example, its other names and its letters; `!zitro all [pg]` or `!zitro <pg>`: every command. | Only the commands of the game mode, of the features that are on and of who asks (an admin, a player without Steam). On Climb the topics of the run come first; the combat commands are there only when Climb counts combat. |
| `!checkmessages`, `!newmessages` | New private messages of the website: how many, from whom and where to read them. | Every mode; needs MySQL and the tables of the website of 7.6.0, the address from `[Messages] WebsiteUrl`. |
| `!reginfo` | Account and sign-in instructions. | Steam and HWID sessions get their own guidance. Recovery commands appear when e-mail is enabled. |
| `!stats [p]`, `!statsi <pos>` | Main profile. | Climb shows climb points, maps, records, attempts and finishes. Combat modes show team and objective rows where applicable. Survival, Friendly Fire and the bow affect the combat rows. |
| `!otherstats [p]`, `!otherstatsi <pos>` | Detailed profile. | Uses the climb profile on Climb when combat recording is off. Combat rows depend on the mode, Survival, Realistic and Friendly Fire. |
| `!status [p]`, `!statusi <pos>` | Play time, dates, account type and current session for online players. | Climb shows climb rank and session counters. |
| `!rank [p]`, `!ranki <pos>`, `!ranknum <pos>` | Ranking position and points. | On Climb, uses climb points and identifies the category. Combat modes add rating and K/D. |
| `!session`, `!today` | Your counters for this visit, across map changes. | Climb shows timed attempts and finishes since joining with the current profile, time online, map and category. |
| `!lastfight [1-3]` | Your last 3 deaths since you joined: the killer, a timeline of the hits both ways, who hurt you, what you dealt, points, a dodge estimate; lines after each death. | Runtime only, `[LastFight]`; the role `teammate` only in team modes. |
| `!spree [p]`, `!spreei <pos>`, `!pointmatch [p]`, `!pm [p]` | Kill streaks and multi-kill medals. | Title and `PM Bonus` cell depend on PM. |
| `!rambo [p]` | Rambomatch counters. | Counted only in RM. |
| `!achievements [p]`, `!ach`, `!badges`, `!achievementsi <pos>`, `!achi`, `!badgesi` | Unlocked achievements and season badges. | none |
| `!achlist [p]`, `!achievementslist`, `!achlisti <pos>`, `!achievementslisti` | All 50 achievements with their goal (57 on a climb server). | none |
| `!allweapons [p]`, `!weapons`, `!allweaponsi <pos>`, `!weaponsi` | Table of all weapons and the special weapon counters. | Bow rows and the flamer/bow row are always shown in RM. |
| `!allweaponsby <metrics> [p]`, `!weaponsby`, `!allweaponsbyi <metrics> <pos>`, `!weaponsbyi` | The weapon table of `!allweapons`, sorted by weapon metrics. | Bow rows always shown in RM, as in `!allweapons`. |
| `!wep <weapon> [p]`, `!weapon`, `!weap`, `!wepi <weapon> <pos>`, `!weaponi`, `!weapi` | One weapon of one player, with his own kill distances, times to kill and vest kills (the whole server's: `!serverwep`). | Hit zone row not for explosives. |
| `!serverweapons`, `!serverweps`, `!serverweaps`, `!srvweapons`, `!srvweps`, `!srvweaps` | The weapon table of the whole server: every account added up. | Heavy list (one per `HeavyCooldownSeconds`). |
| `!serverweaponsby <metrics>`, `!serverwepsby`, `!serverweapsby`, `!srvweaponsby`, `!srvwepsby`, `!srvweapsby` | The weapon table of `!serverweapons`, sorted by weapon metrics. | Heavy list; `!serverweaponsby help` is free. |
| `!serverwep <weapon>`, `!serverweapon`, `!serverweap`, `!srvwep`, `!srvweap` | One weapon for the whole server, with the top killer, the best accuracy, the kill distances, times to kill, duels and picks of the server. | Heavy list; `!serverwep help` is free. |
| `!matchup [weapon] [pg]`, `!matchups`, `!matrix` | Weapon against weapon results of the whole server, in pages. | none |
| `!topweapons [pg]`, `!topweps`, `!topweaps`, `!topweaponsby <metrics>`, `!topwepsby`, `!topweapsby` | Weapon rankings. | none |
| `!top [pg]`, `!topp <pg>`, `!top <name>`, `!topi <pos>`, `!topme`, `!topid <slot>` | Points ranking, or the part around a player or position. | On Climb with `TopCommand = map`, `!top` shows map times and `!topme` shows your recorded finishes on the map. |
| `!top <metrics>`, `!topby <metrics> [pg]` | Ranking by up to 5 metrics. | `rating`, `tier`, `skill`, `mmr`, `glicko`, `openskill` use the current mode or family. |
| `!topo`, `!toponline` | Players on the server, by points. | none |
| `!topday`, `!topweek`, `!topmonth` `[pg]` | Best players of the day, ISO week, month. | none |
| `!topdayby`, `!topweekby`, `!topmonthby` `<metrics> [pg]`, also `!topday <metrics>` ... | The same lists by up to 5 metrics of the period. | Fights: `points`, `kills`, `deaths`, `kdr`, `hs`, `caps`, `wins`, `time`, `pace`; on Climb without combat `points`, `maps`, `finishes`, `records`, `time`. |
| `!topskill [pg]`, `!toprating` | Rating list of the current family. | Family from the current mode; with `RankingSystem = elo` the MMR list. |
| `!topseason [season] [pg]`, `!seasons [pg]` | Season standings and archive. | Needs `[Seasons] Enabled`. |
| `!topseasonby [#season] <metrics> [pg]`, also `!topseason [season] <metrics>` | A season by up to 5 metrics, the running or an archived one. | The metrics of `!topdayby` without `hs`; on every Climb server those of climbing, in an archived season `points` and `maps`. |
| `!zs_search <text>`; admins: `/zs_search`, `/searcha` | Account search. | none |
| `!v`, `!vote`, `!nextmap`, `!lastmap`, `!randommap`, `!map [map]`, `!votemap`, `/votemap` | The map vote: vote yes, or start one. | Needs `[MapVote] Enabled`; a command switched off in `[MapVote]` gets no answer. |
| `!maps [pg\|map]`, `!allmaps [pg\|map]`, `!searchmap <part> [pg]` | The maps list with the next and the last map; every map of the maps folder (with a map, both open at the page that has it); the maps of both whose name holds a text. | `[MapVote] Enabled` |
| `!lists [t] [pg]`, `!list <number> [pg]` (`!maplistid`), `!randomlist <number>` | The public map lists of the website for this server; the maps of one list; a vote for a random map of it. | `[MapVote] Enabled` and `ListCommands`, the website's tables (`[MySQL]`); `!randomlist` also `RandomMapCommand` |
| `/zs_mapvote [cancel]`, `/zs_maps [rescan]` | The map vote's settings and state; the maps folder (named from the server folder) and its problem files. | admins |
| `!mapstats [map]` | Climb attempts, finishes, completion rate, resets, climbing time and the PURE record. Combat modes show play time, the last game and map load, team balance and hit distances. | Additional combat sections depend on the mode, including survival rounds and leaders of the current match. |
| `!showtele` | Climb: the teleports and launch pads of the map as text in the world for 30 s - a tunnel its entry and its exit, a pad its arrow (a boost zone, 7.16.0: `B` and its multipliers; 7.17.0: `<`, `>`, `^` or `v` after the `B` for a part that works one way only); again hides them. | `[Climb] Tele = 1`. With more points than half of `TeleTextLayers` (two layers a point), the ones nearest to the player. One per `TeleCmdSeconds` (5) of a player, with `!tplist`. |
| `!tplist` | Climb: the places of the map's objects with their marks, four to a line. | Same limit as `!showtele`. |
| `!heatmap [map]`, `!heat` | Picture of where kills and deaths happen. | Flag bases are only known in CTF and INF. |
| `!topmaps [pg or map]`, `!topmapsp <pg>`, `!topmapsi <pos>`, `!topmapsby <metrics>` | Climb ranks maps by finishes or approved record times, for example `capsdesc` or `pureasc`. | In combat modes the last column of `!topmaps` is `Selfs` in DM/PM/RM and `Flags` in team modes. |
| `!mapplayerstats [map] [p]`, `!mapplayerotherstats [map] [p]`, `!mapplayerweapstats [map] [p]` (`!mapplayerwepstats`); the `i` forms `!mapplayerstatsi [map] <pos>` ... | One player on one map: the rows of `!stats` and the sections of `!otherstats` with what a per-map record keeps, and the weapon table of `!allweapons`. | Rows and sections of a mode (flags, rounds, teams, teamkills, draws, Rambo) in that mode or with such counters; `[Matrix] Enabled`. |
| `!mapplayerrivals [map] [flag] [pg] [p]`, `!mapplayermatchup [map] [flag] [pg] [p]`, `!mapplayermatrix`, `!playerheatmap [map] [p]`; the `i` forms | The same player's rivals (with the points won from and lost to each), weapon matchups and kills and deaths on that map. | `!playerheatmap` needs `[Matrix] PlayerHeatmap`. |
| `!playermaps [flag] [pg] [p]`, `!rivals [flag] [pg] [p]`, `!versus [flag] [pg] <p> [p2]`, `!playermatchup [weapon] [flag] [pg] [p]`, `!playermatrix`; the `i` forms | One player over all his maps: every map with time, K/D, results and points; his rivals; two players head to head; his weapons against the others'. | `[Matrix] Enabled` |
| `!maprivals [map] [flag] [pg]`, `!mapmatchup [map] [weapon] [flag] [pg]`, `!mapmatrix` | One map with all its players: the pairs with the most fights; the weapon duels of the map. | `!maprivals` is a heavy list. |
| `!mapweapstats [map] [flag] [pg]`, `!mapweapsstats`, `!mapwepstats`, `!mapwepsstats`, `!mapwep <weapon> [map]`, `!mapweapon`, `!mapweap` | The weapons of one map: every weapon used there; one weapon there with the players who killed most with it; how far their hits there flew (5.6). | Heavy lists; the kills and picks of the map are counted with `[Matrix] Enabled = 0` as well. |
| `!server`, `!serverstats` | On Climb, attempts, finishes, total time climbing and active maps. Combat modes show visitors, activity, totals and hall of fame. | Includes the FF Index when friendly fire is on. |
| `!activity` | Play time by weekday and hour. | none |
| `!hud` and the HUD line | Rank and points on screen with short event notes. | Hidden for spectators. |
| `!contact` | The contact text from settings. | none |
| `!bal`, `!teams`, a chat line that is only `bal` | Team balance: players, strength and chance of every team, what the balance does, your strength. | Team modes only (TM, CTF, INF, HTF); on a climb server one line instead (no team balance there). |
| `!switch`, `!join` | Change to the weaker team (not with a flag; in survival only while dead; once a minute, unless the balance asks for a volunteer); a spectator joins the team that needs a player. While another team change is on its way both say `[Balance] A team change is on its way, try again in a moment.` No statistic except `Volunteered`. | Team modes only. |
| Chat messages | Welcome, achievement unlocked, round won, match over, season end and start. | Round messages only with Survival. |
| `/zs_status` (no argument) | Library status. | admins |
| `/zs_status <p>`, `/zs_statusid <id>`, `/zs_statusi <pos>` | Account audit. | admins |
| `/zs_suspects` | Suspicious kill series and the daily scan notes. | admins |
| `/zs_perf` | Engine timing and data sizes. | admins |
| `/balinfo` | Team balance details: settings, every player's strength and form, predictions, last decisions. | admins, team modes |
| `/zs_status` | Library status; with `score guard:` the points and captures the guard took back (see `integrity.log`). | admins |
| `stats.json` | Website export: top players, maps, weapons, seasons. | `server.mode` names the current mode. |
| `players.json` | Every account with detailed statistics. | none |
| Webhooks | Events `export`, `match`, `season`, `record`, `players`. | `match`: team scores and winner only in team modes. |
| MySQL | The mirror: tables `zs_players`, `zs_maps`, `zs_server`. One database for every server: the tables `zs_db_*`. | With `[MySQL] Engine = mirror` or `mysql`. |
| Developer API | 40 StatIDs and helper functions for other scripts. | StatIDs 4, 35, 36 and 39 depend on the current mode. |
| Logs | `balance.log` (daily balance), `suspicious.log`, `audit.log`, `teambalance.log` (decisions of the team balance), `teambalance-history.log` (matches recorded for tuning), `integrity.log` (what the score guard took back), `short-visits.log` (visits shorter than 3 minutes: `<mode> \| <map> \| <n> s \| <how far: joined, chose a team, spawned, moved, started a run with its attempts> \| others in teams: <n> \| <left, left at a map change, kicked> \| <name>`, and `<mode> \| back after <n> min \| <name>` within 10 minutes; `[General] ShortVisitDays`, 0 = off). | none |

Lists that go through every account (`!topby`, `!top <metrics>`, `!topday`/`week`/`month`, `!topdayby`/`weekby`/`monthby`/`seasonby`, `!zs_search`, `!server`, `!serverweapons`, `!serverweaponsby`, `!serverwep`, `!topweapons`, `!topweaponsby`, `!topmapsby`, `!topskill` with `elo`, and `!topo` on a climb server that does not count combat), and `!maprivals`, `!mapweapstats` and `!mapwep`, which go through every record of a map, are limited to one per `[Commands] HeavyCooldownSeconds` (5) per player and three per second on the whole server; admins have no per-player limit, and the admins on the server have one more list a second that no player can take (the server console has no limit). A page of such a list (`/zs_next`, `/zs_prev`, `/zs_page`, `/zs_first`, `/zs_end`) and a name looked for in every account (a player not on the server, by a part of his name) wait `[Commands] SearchCooldownSeconds` (2) per player (`Please wait <n> s before the next search or page.`) and count toward the three a second; a name no account has is remembered for 10 seconds and answered at once. A player on the server, an exact account name and an `#id` cost nothing. `!topby`, `!topdayby` and the others of its kind, `!topmapsby` and `!topweaponsby` without any metric show their help without counting. A player whose earlier answers still wait to be sent (300 lines or more) gets `Wait a moment - your last answers are still being sent.` instead of a new answer.

---

## Command outputs

### !stats

Header: `[ Stats: <name> ]`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Rank: <n> (<tier>)` | Position in the points ranking (`-` if the account is hidden from it, see decay). The bracket holds the league (with `[Leagues] Enabled = 1`) or the tier. | always; bracket only when a name exists |
| `Points:` | Current points. | always |
| `Rating: <x>` | Rating index for the current mode and switches (`[Ranking] RatingMode`). It is not points. | always |
| `Kills:` | Counted kills. | always |
| `Deaths:` | Counted deaths (killed by an enemy). | always |
| `K/D Ratio:` | Kills / max(1, deaths). | always |
| `Best Streak:` | Most counted kills in one life (in Survival a streak goes on after a round end, see `Max Streak` in `!otherstats`). | always |
| `Avg Life:` | Time alive / max(1, ended lives). The ended lives are the counted deaths, the deaths by a teammate and the selfkills; a life ended by a bot, by the server or by a map change adds its time but is not counted. | always |
| `Dmg Ratio:` | Damage dealt / damage received (0 if nothing was received). | always |
| `Dealt: <x> (~<y> kills)` | Damage dealt in enemy hits; y = damage / the full health of the current mode (`[Mechanics] MaxHealth` 150, or `MaxHealthRealistic` 65 in Realistic), so "kill equivalents". | when damage dealt or received is above 0 |
| `Taken: <x> (~<y> deaths)` | Damage received in enemy hits; y = damage / full health, as above ("death equivalents"). | same |
| `TK Dmg:` | Damage dealt in friendly hits. | third cell of that row in team modes, when friendly fire is on or the account has friendly damage; blank in a team mode otherwise |
| `Assists:` | Assists. | third cell of that row instead, outside team modes (shown once: team modes show it in the row below) |
| `Healed:` / `Regen:` / `Heal Kits: <n> (<hp> HP)` | Health got back, all told; from regenerating polygons (the healing fields of RSCS maps); from medical, berserker and predator kits, with how many of them healed. Capped at the full health of the current mode. | when the account has healing |
| `Dmg/min alive:` | Damage dealt x 60 / time alive. | when time alive is above 0 |
| `Kills/min alive:` | Kills x 60 / time alive. | same |
| `Longest Life:` | Longest life, counting only seconds when `SurvivalOn` was true, not while the game is paused. | same |
| `Longest: <x>m` | Longest counted kill. | when the longest kill is above 0 |
| `Barrett: <x>m` | Longest Barrett kill. | same |
| `Avg Dist: <x>m` | Sum of kill distances / number of kills that have a distance. | same |
| `Accuracy:` | Hits / shots, accuracy weapons only. | always |
| `Hits: <h>/<s>` | Enemy hits with accuracy weapons / shots. | always |
| `Headshots: <n> (<x>%)` | Head hits on enemies and their share of `Hits`. ` est.` is added when more than 5% of the account's zone hits are unclear, so the zone shares are partly estimated. | always |
| `Matches: <w>W / <l>L` | Match wins and losses. | always |
| `Win%:` | Wins / (wins + losses). | always |
| `Rounds: <w>W / <l>L` | Survival rounds won and lost. | third cell when the current map has Survival on or the account has rounds |
| `Pace: <x> kills/h` | Kills x 3600 / play time. | third cell otherwise |
| `Flag Caps: <n>` | Flag captures. | CTF and INF |
| `Returns:` | Flag returns. | same |
| `Held: <time> (Grabs: <n>)` | Time alive carrying a flag; flag grabs. | same |
| `HTF Points:` / `HTF Hold:` / `HTF Team:` | Carrier points and time holding the flag personally and as a team. | HTF |
| `PM Bonus:` / `Flag Grabs:` / `Flag Hold:` | Pointmatch bonus, grabs and time as a carrier. | PM |
| `Playtime:` | Play time: seconds on a team while statistics were on (alive or dead). | always |
| `Spectator:` | Seconds in the spectator team (counted also while statistics are off). | always |
| `Selfkills:` | Selfkills. | always |
| `Teamkills:` / `TK Deaths:` / `Assists:` | Teamkills made; deaths by a teammate; assists. | team modes, when friendly fire is on or the account has teamkills |
| `Assists:` / `First Blood:` / `Clutches:` | Assists; first bloods (the first kill of a match); clutches won. | team modes without the row above; `Clutches:` when the current map has Survival on |
| `First Dmg:` | Times the account dealt the first enemy damage of a match or round. | replaces `Clutches:` without Survival |
| `Knife Throws:` | Knife throws. | when throws + stabs are above 0 |
| `Knife Hits:` | Thrown knife hits on enemies. | same |
| `Knife Stabs:` | Knife (melee) hits on enemies. | same |
| `Bow Kills:` | Kills with a bow (Rambo Bow or Flamed Arrows) in RM. | RM |
| `Bow Time:` | Seconds alive holding a bow in RM. | same |
| `Rambo Kills:` | Kills of a player who held a bow, in RM. | same |
| `MMR:` / `Glicko-2:` / `OpenSkill:` `<value> (<n> games)` | The value of `[Ranking] RankingSystem` for the current family: MMR, Glicko-2 rating - ConservativeFactor x RD, or OpenSkill mu - 3 x sigma; `unrated` without games. | only when `RankingSystem` is `mmr`, `glicko2` or `openskill` |
| `Season: <+n> pts` | Points won or lost in the running season. When a new season starts, every account starts again at 0. | with `[Seasons] Enabled = 1` or a season stored on the account |
| `Season K/D: <ratio> (<k>/<d>)` | Counted kills and deaths in that season, and their ratio. | same |
| `Achievements: <n>/50` | Unlocked achievements (`/57` on a climb server). | always |
| `Protect: <n> days` | Protection days. | only with `RankingSystem = elo` (takes the place of the skill cell) |

### !otherstats

Header: `[ Detailed Telemetry: <name> ]`. The sections follow in this order.

#### Damage Telemetry & Kill Equivalents

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Dmg Dealt: <x> (~<y> kills)` | Damage dealt in enemy hits; y = damage / full health of the current mode (see `!stats`). | always |
| `Dmg Taken: <x> (~<y> deaths)` | Damage received in enemy hits; y = damage / full health of the current mode. | always |
| `Dmg Ratio:` | Dealt / taken. | always |
| `Healed:` / `Regen:` / `Heal Kits: <n> (<hp> HP)` | Health got back, all told; from regenerating polygons (the healing fields of RSCS maps); from medical, berserker and predator kits, with how many of them healed. Capped at the full health of the current mode. | always (`!stats` shows this row only once there is some) |
| `Kits: Med <n>, Nade <n>, Cluster <n>, Vest <n>, Berserk <n>, Predator <n>, Flamer <n>` | The kits picked up, by kind: medical, grenade, cluster, vest, berserker, predator and flamer kits. Counted for every kit a human picks up while statistics are on, whether it did anything or not (a medical kit that healed also counts in `Heal Kits`). | always, every kind also at 0 |
| `TK Dmg Out:` | Damage dealt in friendly hits. | friendly fire on and friendly damage in or out above 0, or the account has teamkills or deaths by teammates |
| `TK Dmg In:` | Damage received in friendly hits. | same |
| `TK Kills/Deaths: <a>/<b>` | Teamkills made / deaths by a teammate. | same |

#### Top Encounters & Rivals

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Fav Victims:` | Up to three accounts this player killed most, with counts (`None` if empty). Only three names are kept: a new name replaces the weakest of the three and starts again from its first kill, so counts can be too low (kills before a name was dropped are lost). | always |
| `Top Nemeses:` | Up to three accounts that killed this player most, counted the same way. | always |

#### Hitzones, Aim & Distance

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Head: <n> (<x>%)` | Head hits on enemies; share of `Hits` (accuracy weapons). | always |
| `Body: <n> (<x>%)` | Body hits on enemies; share of `Hits`. | always |
| `Legs: <n> (<x>%)` | Leg hits on enemies; share of `Hits`. | always |
| `Longest Kill: <x>m` | Longest counted kill. | always |
| `Longest Barrett: <x>m` | Longest Barrett kill. | always |
| `Avg Kill Dist: <x>m` | Average distance of kills that have a distance. | always |
| `100m+ Kills:` | Counted kills from 100 m or more (any weapon). | always |
| `Barrett Long:` | Barrett kills from 75 m or more. | always |
| `Unclear Zone:` | Enemy hits of bullets, pellets, arrows and the stationary gun whose zone could not be worked out (see Hit zone). | always |
| `Longest Hit: <x>m` | Longest hit on an enemy, measured as the kill distance: from where its bullet was made to where it hit (`[Bridges] MemoryReads`, 5.6). Any weapon but the knife's stab, the chainsaw and the fists - a thrown knife, a grenade or a flame counts from where it left the hand or the gun; never a bullet of a script. `-` = none yet. | when one of the six has a value (they are counted only while the bridges run) |
| `Avg Hit Dist: <x>m` | Average distance of those hits. Kept as the meters added up and their number - two numbers, whatever the number of hits. `-` = none. | same |
| `Avg Hit Air: <x>s` | Average air time of the bullets of those hits: the ticks from the one the bullet was made in to the hit. Not flames, nor hand or cluster grenades (their time is a fuse). `-` = none. | same |
| `Longest Headshot: <x>m` | Longest counted kill whose lethal hit the server's own hit test put in the head (`[Bridges]`, 5.6). | same |
| `Longest Air Time: <x>s` | Longest flight of a lethal bullet, from the tick it was made to the kill; bullets fired straight at the victim only - no grenades (their time is a fuse), flames, blades or bullets of scripts. | same |
| `Avg Kill Air: <x>s` | Average air time of the lethal bullets, under the rule of `Longest Air Time`. `-` = none. | same |
| `Accuracy by stance: stand <x>%, crouch <x>%, prone <x>%, air <x>%` | The accuracy split by how the shooter stood when he fired: in the air (not on the ground), lying, crouching or standing, in that order; a hit counts with the stance of the moment its bullet was made. `-` = no shot that way. Shots of the accuracy weapons read through the hook and the memory (`[Bridges]`). | when such a shot was counted |

#### Timing, Movement & Positioning

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Avg TTK: <x>s` | Average time to kill: from the killer's first hit on the victim in the victim's current life to the kill. | always |
| `Best TTK: <x>s` | Shortest such time (at least 1 tick). | always |
| `Longest Life:` | Longest life (survival seconds only, not while the game is paused). | always |
| `Traveled: <x> km` | Distance moved while alive on a team with statistics on. Position samples 5 times per second; jumps over 250 px (teleports) are ignored. | always |
| `Dist/Life: <x> m` | Traveled meters / (ended lives + 1). | always |
| `Best Life: <x> m` | Most meters moved in one life. | always |
| `Fly Time:` | Seconds in the air while jet fuel was being used (sampled 5 times per second, added in whole seconds). | always |
| `Air Kills:` | Counted kills while the killer was not on the ground (and not prone). | always |
| `Height Kills:` | Counted kills where the killer was more than `[Mechanics] HeightAdvantagePixels` (60) above the victim. | always |
| `Prone Kills:` | Counted kills made lying down. | always |
| `Camp Kills:` | Counted kills after the killer stayed within `CampRadius` (80 px) for `CampSeconds` (12) in the current life. | always |
| `Vest Kills:` | Counted kills of a victim who wore a vest. | always |
| `Spawn Kills:` | Counted kills of a victim who spawned at most `SpawnKillSeconds` (3) ago. Never in Survival: everybody spawns together at the start of a round. | hidden when the current map has Survival on and the account has neither (survival has no spawn kills) |
| `Spawn Deaths:` | Counted deaths at most `SpawnKillSeconds` after spawning. Never in Survival. | same |

#### Combat Feats & Streaks

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Max Streak:` | Most counted kills in one life. A death, a selfkill and a map change end the streak; a kill by the server in Survival (round end, team change) does not, so a streak can go on over several rounds. | always |
| `First Bloods:` | First counted kill of a match, once a match (with Survival too). | always |
| `Round First Bloods:` | Survival: first counted kill of a round, in every round (the first kill of the first round is also the `First Bloods:` of the match). | when the current map has Survival on or the value is above 0 |
| `First Damage:` | First enemy damage of a match (or of a Survival round). | always |
| `Dominations:` | Times this player killed the same player 3 times in a row (without being killed by that player in between; the count restarts at map start). | always |
| `Revenge Kills:` | The first kill of a player who killed this player since this player last killed them (an open revenge ends at map start). | always |
| `Dominations Ended:` | Counted kills of a player who had 3 or more kills in a row on this player. | always |
| `Last Stand:` | Team modes with Survival: a death (not a kill by the server) left this player as the last living human of the team while at least 2 enemy humans lived; once per team and round. DM/PM/RM: the player was the last human alive in a Survival round. Both only with at least `[Mechanics] LastStandMinPlayers` (3) humans in the round (in team modes the humans on the teams, dead or alive), so one against one is none. | when the current map has Survival on or the value is above 0 |
| `Clutches Won:` | Team Survival: a round won by the team whose last-stand player this was. Not counted in DM/PM/RM, where the last one standing gets `Last Stand`. | when the current map has Survival on in a team mode, or the value is above 0 |
| `Saviors:` | Team modes: counted kills of a player who had hit a teammate of the killer within `SaviorSeconds` (3). | in team modes, or when the value is above 0 |
| `Avenger Kills:` | Team modes: counted kills of a player who had killed a teammate of the killer within `AvengerSeconds` (2). | same |
| `Comeback Wins:` | Team match wins where the winning team had been 2 or more points behind the leader at some point (tracked each second while statistics were on). | same |
| `Assists:` | Assists. | always |
| `Posthumous:` | Counted kills made while the killer was already dead. | always |
| `Finishers:` | Counted kills with USSOCOM, Desert Eagles, knife, thrown knife, chainsaw, LAW, flamer or fists within `FinisherSeconds` (3) after the killer's last hit on this victim (in its current life) with MP5, AK-74, AUG, Spas-12, Ruger, M79, Barrett, Minimi or Minigun. | always |
| `Shut Downs:` | Counted kills of a player whose current streak was 5 or more. | always |
| `Nade Kills:` | Counted kills with frag or cluster grenades. | always |
| `Bink Recovery:` | Counted kills of a player who hit the killer within `BinkSeconds` (1.0) before and did at least `BinkDamage` (35) damage to the killer during the killer's current life. Counted in every mode. | instead of `Pace` when the current map has Realistic on or the value is above 0 |
| `Pace: <x> kills/h` | Kills x 3600 / play time. | instead of `Bink Recovery` otherwise |
| `Explosive Multi:` | Times a second kill came from the same explosive weapon (M79, LAW, grenade, cluster, flamed arrows) within 3 ticks of the first. | always |
| `Knife Streak:` | Most knife kills (melee and thrown) in one life. | always |
| `Cover (live):` | Counted kills where no clear line led from the killer to the victim at the moment of the kill. With `[Bridges] MapGeometry` (5.6) the library reads the map file and casts three lines from the killer's eyes, to the victim's head, chest and hips: none of them is clear. Otherwise `Map.RayCast` of the script, between the two players' positions. Not for knife, chainsaw, fists or non-weapon damage. Counted only after `main.pas` has worked out which answer of `Map.RayCast` means a clear line on this server; until then no kill is Cover (live) or Cover (shot). | always |
| `Cover (shot):` | Counted kills where the line from where the lethal shot was fired to where it hit was blocked. With `[Bridges] MapGeometry` the library answers at once on the map file, otherwise `main.pas` answers a tick later; the kill needs a known firing position, and an answer that arrives after a map change is dropped. Not for melee or fists. | always |
| `Forced Selfkills:` | Selfkills of enemies whom this player hit last within `AssistSeconds`. Counted only when the zerosum rule applies (`SelfkillMode = zerosum`, `SelfkillAssistShare` above 0), also when the enemy had no points left to lose. It is not a kill. | always |
| `Selfkills: <n> (<x>%)` | Selfkills and their share of the ended lives. `[Ranking] SelfkillPercentBase` decides what the share is of: `all` (default) every ended life, `enemy` only the deaths caused by opponents. | always |
| `Collaterals:` | Counted kills of a second (third ...) victim by one and the same bullet; not explosions, flames or blades (`[Bridges] MemoryReads`, 5.6). | when above 0 |
| `Back Kills:` / `Back Deaths:` | Counted kills and deaths where the lethal bullet flew the way the victim faced, so it hit his back; not explosions, flames, or shots from (nearly) straight above or below (`[Bridges] MemoryReads`, 5.6). | when either is above 0 |

#### Flag Objectives

The whole section is shown in objective modes (CTF, INF, HTF), or when the account has captures, returns, grabs, drops, flagger kills or flag time.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Flag Caps:` | Flag captures reported by the server. | CTF and INF |
| `Flag Returns:` | Flag returns. | CTF, INF or a recorded return |
| `Flag Grabs:` | Flag grabs, from the base or from the ground. | section |
| `Flag Drops: <n> (<m> thrown)` | Flags dropped (n; a carrier who dies drops the flag) and thrown (m); the two are counted separately. | section |
| `Flagger Kills:` | Counted kills of a flag carrier. | section |
| `Flagger Assists:` | Assists on a kill of a flag carrier. | section |
| `Flag Defense:` | Savior kills where a teammate the victim had hit carried a flag. | section |
| `Kills w/ Flag:` | Counted kills made while carrying a flag. | section |
| `Flag Hold:` | Seconds alive carrying a flag (any mode). | section |
| `Fastest Cap: <x>s` | Shortest flag time of the player's captures: from the moment the captured flag left its base (taken there, or knocked out by an explosion) to the capture, with every carrier in between; a flag dropped back inside its base starts again. Only times of 0.5 s or more count; a capture whose flag left the base before a `/recompile` is not timed. `-` if none. | CTF and INF |
| `Caps under 10s:` | Captures whose flag time (as `Fastest Cap`) is under 10 s (a capture under 0.5 s is not timed and does not count). | CTF and INF |
| `Escort Kills:` | Team modes: counted kills where a living human teammate carrying a flag was within `EscortRadius` (350 px) of the killer or the victim. | CTF, INF and HTF |
| `Flag Juggles:` | Grabs within `JuggleSeconds` (1.5) after the same player dropped or threw a flag. | section |
| `Contested Holds:` | HTF only: the player kept the flag for `ContestedHoldSeconds` (5) after an enemy first hit them while they carried it. | HTF |
| `TK flagger: <a> / w/flag: <b>` | Teamkills of a teammate who carried a flag (a); teamkills made while carrying a flag (b). | section |
| `Base Defense:` | CTF and INF, killer on Alpha or Bravo: counted kills where the victim was within `BaseRadius` (30 m) of the killer's own flag base. | CTF and INF |
| `Base Attack:` | Same modes: counted kills where the killer was within `BaseRadius` of the enemy flag base. | CTF and INF |
| `Base Radius: <n> m` | The `[CaptureTheFlag] BaseRadius` setting, not a statistic. | CTF and INF |
| `HTF Points:` | HTF: points the team scored while this player was its living flag carrier. | HTF |
| `HTF Hold:` | HTF: seconds alive carrying the flag. | same |
| `HTF Team:` | HTF: seconds alive while a living player of the own team (this player included; carriers are known only for humans) carried a flag. | same |

Flag bases are the positions `main.pas` reports every 5 seconds while a flag stands in its base (CTF and INF only); they are saved with the map record. Base Defense, Base Attack and the `A`/`B` marks of the heat map need them.

#### Matches & Competitive Standings

The section is shown when the account has wins, losses or draws, or the current mode is a team mode.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Matches Won:` | Match wins. | section |
| `Matches Lost:` | Match losses (including leaver losses). | section |
| `Win Rate: <x>% (<n>d)` | Wins / (wins + losses); n = draws. | section |
| `Rounds Won:` | Survival rounds won. | when the current map has Survival on or the account has rounds |
| `Rounds Lost:` | Survival rounds lost. | same |
| `Round WR:` | Rounds won / rounds played. | same |
| `Adv Won: <w>/<p>` | Rounds won / rounds played while the Advance switch was on (Survival rounds only). | when Advance rounds or Alpha/Bravo/Charlie/Delta wins are above 0 |
| `Alpha: <w>W / <l>L` | Team match wins and losses on Alpha. | same |
| `Bravo: <w>W / <l>L` | Team match wins and losses on Bravo. | same |
| `Left Lost Matches:` | Losses given for leaving a team match (see match results). | section |
| `Days Played:` | Days with at least one counted second of play. | section |
| `Protection: <n> days` | Protection days. | section |
| `Balance Moves:` | Times the team balance (or an admin through it: `/bal`, `/mix`, `/swap`, `/move`; or the start of a map with `fix` or `shuffle`) moved the player to another team. Not counted: `MapStart = mix`, a join placed in a team, a move to the spectators. | when this or `Volunteered` is above 0 |
| `Volunteered:` | Times the player went to the weaker team with `!switch` and it evened the match (a switch that helps neither the chances nor the numbers counts nothing). | same |

#### Other Ratings (FFA / Team / CTF)

The title names the family of the current mode. The section is always shown.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Elo Points:` | Current points. | always |
| `Rating: <x> (<mode>)` | Rating index and the `RatingMode` in use (`skill`, `gamemode` or `unified`). | always |
| `Ranking uses:` | `ELO`, `MMR`, `Glicko-2` or `OpenSkill` (`RankingSystem`). | always |
| `MMR: <v> (<n>)` | MMR of the current family and its rated matches; `unrated` without matches. | always |
| `Glicko-2: <v> (<n>)` | Glicko-2 rating - ConservativeFactor x RD of the current family; `unrated` without matches. | always |
| `OpenSkill: <v> (<n>)` | mu - 3 x sigma of the current family; `unrated` without matches. | always |
| `MMR FFA:` / `Team:` / `CTF:` | MMR of each family. | always |
| `League: <name> <division>` | League label; during placement `Placement <played>/<needed>`. Shown whether or not `[Leagues] Enabled` is on. | always |
| `Top <x>% of placed` | Position from the top among placed accounts. | when the account is placed |
| `not placed yet` | The account has too few matches. | otherwise |
| `Leagues by:` | `[Leagues] Source` (`mmr` or `rating`). | always |

#### Season & Achievements

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Season <id>: <+n> pts` | Season stored on the account and the points won or lost in it. | always |
| `Season K/D: <ratio> (<k>/<d>)` | Counted kills and deaths in that season, and their ratio. | always |
| `Achievements: <n>/50` | Unlocked achievements (`/57` on a climb server). | always |
| `Season badges: S<id> #<place>, ...` | Top 3 places in archived seasons. | when the account has badges |

#### Multi-Kill Medals

A kill within `[Mechanics] MultiKillWindowSeconds` (3.5) after the same player's previous kill continues a chain. The chain restarts when the player's life ends (also by a selfkill or a kill by the server) and at every spawn, so kills of two lives never form a chain. Each step of a chain adds one medal, so a 4-kill chain gives one Double, one Triple and one Multi. They are stored under "Pointmatch" but counted in every mode.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Double Kills:` | 2nd kill of a chain. | always |
| `Triple Kills:` | 3rd kill of a chain. | always |
| `Multi Kills:` | 4th kill of a chain. | always |
| `Multi x2:` | 5th kill. | always |
| `Serial Kills:` | 6th kill. | always |
| `Insane Kills:` | 7th kill. | always |
| `Gimme More:` | 8th kill. | when Gimme More + Masta Killa + Stop It are above 0 |
| `Masta Killa:` | 9th, 10th and 11th kill (one medal each). | same |
| `Stop It:` | 12th kill. | same |

#### Melee, Explosives & Heavy Arsenal

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Knife Throws:` | Knife throws (a knife left the hand of a living player and a thrown knife appeared within 3 ticks). | always |
| `Knife Hits: <n> (<x>%)` | Thrown knife hits on enemies; share of throws. | always |
| `Knife Stabs:` | Knife (melee) hits on enemies. | always |
| `Nades Thrown:` | Frag grenade throws (grenade count dropped, no cluster kit picked up since the last spawn or grenade kit). | always |
| `Nade Hits: <n> (<x>%)` | Frag grenade damage events on enemies; share of throws. | always |
| `Clusters: <h>/<t>` | Cluster grenade damage events on enemies / cluster throws. | third cell when cluster throws are above 0 |
| `Self Nades:` | Frag grenade self hits. | third cell otherwise |
| `M79 hits: <h>/<s> (<x>%)` | M79 damage events on enemies / M79 shots, their ratio. | always |
| `LAW hits: <h>/<s> (<x>%)` | LAW damage events on enemies / LAW shots, their ratio. | always |
| `Fist Hurts:` | Fist hits on enemies. | always |
| `Saw: <time>, <n> hits` | Seconds alive holding the chainsaw; chainsaw damage events on enemies. | when chainsaw hurts or time, flamer hits or stationary gun hits are above 0 |
| `Flamer hits: <h>/<s>` | Flamer damage events on enemies / flamer shots (ammo drops). | same |
| `M2 MG Hits:` | Stationary gun hits on enemies. | same |

#### Teamplay & Friendly Incidents

The section is shown when the account has teamkills or deaths by teammates, or friendly fire is on and the account has friendly hits.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Teamkills:` | Kills of a teammate (both human, statistics on). | section |
| `Deaths by Team:` | Deaths caused by a teammate. | section |
| `TK Ratio:` | Teamkills / deaths by team (0 if no deaths by team). | section |
| `Friendly Hits:` | Friendly hits made. | section |
| `Hit by Team:` | Friendly hits received. | section |
| `Self Hits:` | Self hits. | section |
| `TK Head:` / `TK Body:` / `TK Legs:` | Friendly hits made, by zone. | when any of the three is above 0 |

#### Game Modes (kills / deaths / wins / time)

One row per mode with recorded activity shows kills, deaths, wins, losses, draws and play time. CTF and INF include captures. HTF includes points earned as the flag carrier.

### !status

Header: `[ Status: <name> ]`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Rank:` | Position in the points ranking or `-`. | always |
| `Points:` | Current points. | always |
| `Rating: <x>` | Rating index for the current mode. | always |
| `Play:` | Play time. | always |
| `Spec:` | Spectator time. | always |
| `Protect: <n> days` | Protection days. | always |
| `First Seen:` | Date the account was created (the first visit; not the date a password was set). | always |
| `Last Seen:` | Date of the last join or leave. For a player who is online this is the join time. | always |
| `Seen At:` | Time of day of the same moment. | always |
| `Account: Steam` / `Account: computer, password protected[, e-mail verified]` / `Account: computer, no password` | Account type. | always |
| `Kills/Deaths: <k>/<d>` | Counted kills and deaths since the player joined the server. | section "Current Session (since joining)", only when the player is online |
| `K/D: <x> (HS: <n>)` | Their ratio; head hits on enemies since joining. | same |
| `Time:` | Time since the player joined the server. | same |
| `Streak: <n> kills` | Counted kills in the current life. | same |
| `Pts Delta:` | Points now minus points when the player joined: what he won or lost by playing (a reset, a merge or a new season with `[Seasons] PointsReset` changes the account, not this number). | same |
| `Slot: <n> (Active)` | Server slot. | same |
| `Not on the server now; the current session shows while the player is here.` | Said instead of the session. | when the player is not on the server |

### !rank

One line: `[Rank] <name> - Rank: <r>/<N> (<tier>) | Points: <p> | Rating: <x> | K/D: <y> | Kills: <k> | Deaths: <d>`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Rank: <r>/<N>` | Position in the points ranking (`-` if hidden) / accounts in the ranking. | always |
| `(<tier>)` | League (with `[Leagues] Enabled = 1`) or tier. | when a name exists |
| `Points:` | Current points. | always |
| `Rating:` | Rating index for the current mode. | always |
| `K/D:` / `Kills:` / `Deaths:` | As in `!stats`. | always |

### !session

`!session [p]` (`!today`) for yourself or a player on the server, `!sessioni <pos>` for the player on the server at that ranking position. Sessions exist only for players who are on the server: about anybody else the answer is `No player on the server matches that (sessions are for players in the game).` Header: `Session Stats: <name>`. The session starts when the player joins the server (and again at a `/recompile`, which starts the library anew); a map change does not reset it.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Kills:` / `Deaths:` / `K/D:` | Counted kills and deaths since joining. | always |
| `Headshots:` | Head hits on enemies (not kills) since joining. | always |
| `Points:` | Points now minus points when the player joined: what he won or lost by playing this session (a reset, a merge or a new season with `[Seasons] PointsReset` changes the account, not this number). | always |
| `Time:` | Time since the player joined the server. | always |
| `Caps:` | Flag captures since joining. | CTF, INF or a capture during this visit |
| `HTF Points:` | Hold the Flag points earned as the carrier since joining. | HTF |
| `Wins:` | Match wins since joining (a win is added when a counted match ends). | always |
| `Rounds Won:` | Survival rounds won since joining. | when the current map has Survival on, or the account has round wins since joining |
| `Current Streak:` | Counted kills in the current life. | always |
| `Total Points:` | Current points. | always |
| `Rank:` | Position in the points ranking or `-`. | always |
| `Not logged in: this session is not saved to the account (/login).` | The account is password protected and the player is not logged in. | only then |

If Steam has not answered yet the command says `Waiting for Steam to confirm your account, try again in a moment.`; without an account it says `Statistics are off for this session.`

### !lastfight

`!lastfight [1-3]` shows your own deaths since you joined the server, 1 = the last one; the last 3 are kept (runtime only: nothing is saved, and a leave clears them). A death's record holds what happened from `[LastFight] BeforeSeconds` (10) before it - not before that life began - to `AfterSeconds` (4) after it, or to the respawn; while those seconds still run, the report says `The seconds after this death are still being recorded`. The server console has no deaths (`!lastfight is for players on the server ...`), a player without one hears `No death of yours is recorded yet ...`, and with `Enabled = 0` the command says it is off. Bots keep no records; a bot that hit or killed a player is in that player's record, its shots worked out from its bullets (see `Dist`). The server's own kills (the end of a survival round, a team change) are no deaths here.

Header: `[ Last Fight <n>/<kept>: <name> ]`, then:

| Line | What it means |
| :--- | :--- |
| `Died <t> ago (<hh:nn:ss>) on <map>, <t> into the life` | When and where (`Died just now` within 5 s), and how long the life had lasted. |
| `Killed by <name> with <weapon>` | The killer; `your teammate`, `(bot)`, `, who left the server` and `- after his own death` (his bullet or grenade was still flying) as it was. `You killed yourself with <weapon>`; `You died without a weapon hit: ...` (a fall, a deadly polygon, the kill command, a script). |
| `The hit that killed you: <dmg> dmg to the <zone> from <m> m, you had <hp> HP and a vest` | The killer's hit in the moment of the death: its damage (at most the health that was left), zone, distance and the health before it. For the pellets or bullets of one shot: `The shot that killed you: <n> hits, <dmg> dmg (<zones>) ...`. |

`Timeline (seconds from the death, <b> s before to <a> s after)`: the last 12 events of the record (`... <n> earlier events of these seconds are not shown` when there were more, or when a very long fight overflowed what is kept). The hits you took and the hits you dealt have the same cells: the distance, the flight time, the speed and the dodge estimate of a hit belong to the shot and to the one who was hit.

| Column | What it means |
| :--- | :--- |
| `Time` | Seconds from the death: `-2.41` before it, `+0.35` after it. |
| `Event` | `hit you`, `killed you` (the hit that killed), `own hit` (your own weapon), `you hit`, `you killed`, and the notes of your HUD: `points`, `assist`, `feat`. `x3` = the hits of one burst: the pellets or bullets of one shot, the bomblets of a cluster, a stream of flames or a blade; your hits on one player with one weapon within half a second. |
| `Player` | The other player, `(mate)` after the name of a teammate (the name then cut to 6 letters); for a note its text (`-22 pts`, `Revenge!`). |
| `Dmg` / `HP` | Damage, each hit at most the health that was left, and the health of the one who was hit before the (first) hit. |
| `Zone` | `head`, `body`, `legs`: with `[Bridges] ServerHook` (5.6) the part the server's own hit test chose, otherwise from the damage; `~head` = a guess of the hit model (weapons whose zones do the same damage, like the Barrett); `?` = could not be told; `2h1b` = the zones of a burst; `-` = no zones (explosions, blades, flames). |
| `Dist` | Meters from where the shot was fired to where it hit, like the kill distance - never from where the players stand. With `[Bridges] MemoryReads` (5.6; since 5.7 also with `ServerHook = 0`) the bullet says where it was made: exact, for every shot, a bot's too, without `~`. Without it: a shot `main.pas` saw (the ammunition of a human went down, or a grenade or a knife left his hand, with his position) gives it exactly. `~` = worked out from the bullet at the hit, for a shot nobody saw (a bot's, the stationary gun's): its velocity then, the speed it left the gun with (`Speed` of `weapons.ini` plus `InheritedVelocity` times the shooter's velocity, which `main.pas` sends with the hit) and Soldat's physics of a bullet (every tick gravity adds 0.135 pixels a tick, Soldat's default, and the bullet keeps 99% of its speed) lead back to the gun. That is exact while the shooter kept his pace from the shot to the hit; every pixel a tick he changed it along the line of fire moves it by about 3.6 m, and a bullet slowed by a body or a wall reads as a longer shot. Empty for blades, your own hits, a hit without a weapon, and a shot nobody saw whose bullet tells nothing: the Spas-12 (too slow for its gravity), explosions, flames and thrown knives. |
| `Flight` | Seconds the bullet flew: with `[Bridges] MemoryReads` since it was made (a grenade: from the throw to the blast). Without it from the distance and the bullet speed of the weapon (`weapons.ini`), the bullet keeping 99% of its speed each tick as in Soldat, or the ticks a bullet worked out as above flew (then with `~`), and none for explosions and thrown knives. Never for flames and blades. |
| `Speed` | How fast the one who was hit moved - you for `hit you`, the other player for `you hit` and `you killed` - from his velocity at the hit, which `main.pas` sends with it (m/s, 14 pixels = 1 m). |
| `Dodge (est.)` | Could the one who was hit have dodged it, read from the flight time: under 0.25 s `no` (nobody reacts that fast), up to 0.4 s `hard`, longer `maybe`; `(still)` = he stood still (under 2 m/s); `melee`, `blast`, `flame`, `thrown` = no estimate for blades, explosions, flames and thrown knives; `self` = your own weapon; `?` = no flight time. A kill of yours: `after death` when it came after you died. |

`Who hurt you` (up to 5, most damage first): the player, the role (`killer`; `assist` = met the assist rule of `[Mechanics]` at the death - `AssistSeconds`, `AssistMinDamagePercent` of the health; `teammate`; `bot`; `yourself`), the weapons, hits, damage, the share of all the damage you took, the zones and when (seconds from the death).

`What you dealt` (up to 5): the player, the weapons, hits, damage, zones and `killed at <t> s` or `killed +<t> s after your death` (`, teammate` for a teammate).

`Points: -<n> for the death, +<n> won (+<n> after it); assists: <n>` adds up the notes of your HUD in those seconds; `Points: none - the statistics did not count then (too few players).` when the statistics were off.

Five lines at the end say what the columns mean and what is estimated: `Time: s from your death (+ = after it)  HP: health before the hit  Zone: ~ = a guess, ? = not told`, `Dist: from where the shot was fired to the hit  Flight: time in the air` (ending in `(mate) = a teammate` when the timeline names one), `~ = worked out from the bullet at the hit (nobody saw the shot, e.g. a bot's): within a few m`, `Speed: of the one who was hit  Dodge (est.): under 0.25 s of flight no, to 0.4 s hard, then maybe` and `No flight or dodge for blasts, flames, blades, thrown knives; no ~ for Spas  (still) = stood still`.

**After a death** (`DeathSummary = 1`), when the seconds after it are over or at the respawn, two console lines of at most 100 characters: `Killed by <name> (<weapon>, <m> m, <zone>): <n> hits, <dmg> dmg (<zones>); also hurt by <name> <dmg>, ...; -<n> pts` (a selfkill: `You killed yourself (<weapon>)`) and `You dealt <dmg> dmg: <name> <dmg>, ...; killed <name> after your death; +<n> pts; <n> assists - details: !lastfight` (or `You hit nobody in the last <s> s`). Not to a player who went to the spectators.

### !spree, !pm, !pointmatch

Header: `Pointmatch & Spree Records: <name>` in PM, otherwise `Multi-Kill & Spree Records: <name>`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Best Streak:` | Most counted kills in one life (in Survival a streak goes on after a round end, see `Max Streak` in `!otherstats`). | always |
| `Shut Downs:` | Kills of a player with a current streak of 5 or more; this stays 5, whatever `[Sprees]` says. | always |
| `Finishers:` | See `!otherstats`. | always |

Section `Kill Streaks - times reached`: one cell `<Name> (<N> kill(s)): <count>` per level of `[Sprees]` (name and kills from the level itself), two per row - times a streak reached at least that many kills; a streak of 25 counts for every lower level it passed too. Always shown: at least the built-in levels apply when `settings.ini` sets none.

Section `Multi-Kill Medals`:

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Double:` ... `Cheater:` | Multi-kill medals (see `!otherstats`): `Double` 2nd, `Triple` 3rd, `Multi` 4th, `Multi X2` 5th, `Serial` 6th, `Insane` 7th, `Gimme More` 8th, `Masta Killa` 9th-11th, `Stop It` 12th, `Mercy` 13th, `Cheater` 14th and every later kill of a chain. | always |
| `PM Bonus:` | Pointmatch bonus points: at the end of a counted PM match, scoreboard score minus counted kills of that map, when positive. This also includes the score of kills ZitroStats did not count (bots, kills while statistics were off). Shares its row with `Mercy` and `Cheater`. | in PM, or when the value is above 0 |

The streak is the number of counted kills since the last spawn; it restarts on death and map change, but not on a kill the server makes itself (the end of a survival round, a team change): that streak goes on at the next spawn.

### !rambo

Header: `Rambomatch Stats: <name>`. Every counter here changes only in Rambomatch (RM). `!zitro` lists the command only in RM, but it works everywhere.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Rambo Kills:` | Counted kills of a victim whose primary weapon was a bow (Rambo Bow or Flamed Arrows). | always |
| `Kills With Bow:` | Counted kills made with a bow. | always |
| `Bow Pickups:` | Weapon changes from a non-bow to a bow. | always |
| `Bow Drops:` | Weapon changes from a bow to a non-bow while alive. | always |
| `Kills Non-Rambo:` | Counted kills where neither the killer's weapon nor the victim's weapon was a bow. | always |
| `Deaths Non-Rambo:` | The same kills, counted for the victim. | always |
| `Time With Bow:` | Seconds alive holding a bow. | always |
| `Time Without Bow:` | Seconds alive holding anything else. | always |

### !achievements and !achlist

`!achievements [p]` (`!ach`, `!badges`; by ranking position `!achievementsi <pos>`, `!achi`, `!badgesi`):

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Achievements of <name>: <n>/50` | Header with the number unlocked (`/57` on a climb server). | always |
| names, five per line | Unlocked achievements in id order. `None yet.` if there are none. | always |
| `Season badges: Season <id>: #<place>, ...` | Top 3 places in archived seasons. | when the account has badges |
| `Every achievement and what it takes: !achlist` | Hint. | always |

`!achlist [p]` (`!achievementslist`; by ranking position `!achlisti <pos>`, `!achievementslisti`): header `Achievements of <name>: <n>/50` (or `Achievements (50)` without an account), then all 50 as `[x] <name> <goal>` or `[ ] <name> <goal>`, two per line, unlocked ones first. The goals are listed in [Achievements](#achievements).

### !allweapons

Header: `All Weapons Breakdown: <name>`.

Table columns (one row per weapon):

| Column | What it means |
| :--- | :--- |
| `Weapon` | Weapon name. |
| `Kills` | Counted kills with the weapon. For Rambo Bow the larger of this and the RM bow kills. |
| `Deaths` | Counted deaths caused by this weapon (not deaths while holding it). |
| `K/D` | Kills / max(1, deaths). |
| `Shots` | Shots with the weapon (at least `Hits`). Thrown knives count as knife shots. |
| `Hits` | Enemy hits with the weapon. |
| `Acc%` | Hits / shots. |
| `HS%` | Head hits / hits. |
| `DmgOut` | Damage dealt in enemy hits with the weapon. |
| `DmgR` | DmgOut divided by the damage received from this weapon (`!wep <weapon>` shows both numbers). |
| `Time` | Seconds alive with this as the active primary weapon (fists are not timed). |

- Rows for USSOCOM, Desert Eagles, HK MP5, AK-74, Steyr AUG, Spas-12, Ruger 77, M79, Barrett M82A1, FN Minimi, XM214 Minigun, Combat Knife, Chainsaw and M72 LAW are always shown.
- Section `Bonus, Special & Thrown Weapons`: Flamer, Rambo Bow, Flamed Arrows, Stationary Gun, Fists, Grenade and Cluster Grenade, each only when it has kills, deaths, shots, hits, time or damage. In RM the two bow rows are always shown.
- `Combat Knife` holds melee stabs and thrown knives together.
- Accounts imported from 4.x kept some weapons only in the special counters; for those weapons the table shows the larger of the per-weapon value and the special counter (M79, knife, chainsaw, LAW, flamer, bow kills and time, stationary gun, fists, grenade, cluster).

Then:

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Dmg Dealt:` / `Dmg Taken:` / `Dmg Ratio:` | As in `!otherstats` (section `Damage & Combat Telemetry`). | always |
| `TK Dmg Out:` / `TK Dmg In:` / `TK Kills/Deaths:` | As in `!otherstats`. | same condition as there |
| `Knife Throws:` / `Knife Hits:` / `Knife Stabs:` | As in `!otherstats` (section `Melee, Throws & Combat Hurts`). | always |
| `Saw Time:` | Seconds alive holding the chainsaw. | always |
| `Saw Hurts:` | Chainsaw damage events on enemies. | always |
| `Fist Hurts:` | Fist hits on enemies. | always |
| `Nade Throws:` | Frag grenade throws. | always |
| `Nade Hurts:` | Frag grenade damage events on enemies. | always |
| `Clusters: <h>/<t>` | Cluster damage events on enemies / cluster throws. | third cell when cluster throws are above 0 |
| `TK Nades:` | Frag grenade friendly hits. | third cell otherwise, when above 0 |
| `Self Nades:` | Frag grenade self hits. | third cell otherwise |
| `M79: <s>s / <h>h` | M79 shots and damage events on enemies. | always |
| `LAW: <s>s / <h>h` | LAW shots and damage events on enemies. | always |
| `M2 MG Hits:` | Stationary gun hits on enemies. | third cell when above 0 |
| `TK Explo:` | M79 + LAW friendly hits. | third cell otherwise, when above 0 |
| `Self Explo:` | M79 + LAW self hits. | third cell otherwise |
| `Flamer Hurts:` | Flamer damage events on enemies. | when flamer hurts, flame arrow hurts or bow kills are above 0, or in RM |
| `Flame Arrow:` | Flamed Arrows damage events on enemies. | same |
| `Bow Kills:` | Counted bow kills in RM. | same |

### !serverweapons and !serverwep

`!serverweapons` (`!serverweps`, `!serverweaps`, `!srvweapons`, `!srvweps`, `!srvweaps`) draws the table of `!allweapons` with the numbers of every account added together. Header: `All Weapons Breakdown: the whole server`. Over the whole server every kill with a weapon is somebody's death to it, so the deaths, the K/D and the damage taken would only repeat the kills: the columns are `Weapon`, `Kills`, `Share` (of all kills), `Pick%`, `Shots`, `Hits`, `Acc%`, `HS%`, `DmgOut` and `Time`. `Pick%` is the weapon's share of the spawns with a weapon of its group: the primaries, or the secondaries (Socom, knife, chainsaw, LAW), which every player spawns with as well - counted together, the Socom would always lead; `-` for a weapon nobody spawns with. Numbers of 10000 and more are shortened (`12.3k`, `1.2M`). After the table comes `Server totals`:

| Label as shown | What it means |
| :--- | :--- |
| `Kills:` / `Shots:` / `Hits: <n> (<x>%)` | All weapons together. |
| `Headshots:` / `HS%:` / `Damage: <x> (~<y> kills)` | All weapons together; y = the damage as kills. |
| `Dmg/Kill:` | Damage dealt with every weapon, over every account, per kill. |
| `Most kills:` / `Top primary: <weapon> (<x>%)` / `Top secondary: <weapon> (<x>%)` | The weapon with the most kills; the primary and the secondary weapon players spawn with most often, with their share of their group. |
| `TK Kills:` / `TK Dmg:` | Teamkills and damage to teammates, over every account. Shown in team modes, or when the accounts have some. |
| `Accounts:` | Accounts in the database. |

Then the section `Melee, Throws & Combat Hurts` of `!allweapons`, counted over every account.

`!serverwep <weapon>` (`!serverweapon`, `!serverweap`, `!srvwep`, `!srvweap`) is the deep dive of `!wep` for the whole server. Header: `Weapon: <weapon> - the whole server`. Rows: kills, their share of all kills and how many accounts ever used the weapon; the damage dealt with it as kills (`~<y> kills`), per kill and per hit (the damage taken from it would only repeat the damage dealt); shots, hits (with the accuracy for the guns) and time; headshots (for the weapons with hit zones), hits per kill and the longest kill; `Longest Hit`, `Avg Hit Dist`, `Avg Hit Air` and `Avg Kill Air` of every account together, as in `!wep` (when counted, `[Bridges]` 5.6). Then `Top killer` (the account with the most kills), `Best accuracy (200+ shots)`, `Sweet Spot`, the `Reloading` section of `!wep` counted over every account, and the section `Server-wide for this weapon`:

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Kill distance: <10m .. 100m+` | Share of the counted kills with this weapon in the ranges under 10, 10-25, 25-50, 50-100 and 100 m or more (kills with a known distance), with a bar under each share. | when such kills exist |
| `Avg Kill Dist:` | Average kill distance with the weapon. | always |
| `Avg TTK:` | Average time from the first hit to the kill with the weapon (`-` if none). | always |
| `Vest kills:` | Counted kills with this weapon of victims wearing a vest. | when above 0 |
| `Nemesis: <weapon> (<n>)` | The weapon that most often killed players holding this weapon (never the weapon itself). | when any other weapon has |
| `Top Victim: <weapon> (<n>)` | The weapon most often held by players this weapon killed (never the weapon itself). | when any other weapon has |
| `Picks:` | How often human players took the weapon (primary or secondary) for a life while statistics were on: the weapons of the spawn or, when the weapon menu was open at the spawn, the first ones taken after it. A later change in the same life is no pick. | for USSOCOM through M72 LAW, or any other weapon with picks |
| `Alpha picks: <n> (<x>%)` / `Bravo picks: <n> (<x>%)` | The same picks of players in Alpha and in Bravo, and their share of the picks made in a team. | in team modes, when players in a team took the weapon |
| `Of primaries: <x>%` / `Of secondaries: <x>%` | The weapon's share of the picks of its group (secondaries: Socom, knife, chainsaw, LAW). | when the weapon was picked |
| `Charlie/Delta picks: <c>/<d>` | Picks of players in Charlie and Delta (Teammatch). | same, when above 0 |

Both commands read every account, so they are heavy lists: one per `[Commands] HeavyCooldownSeconds` per player (admins have no limit). `!serverwep help` lists the weapon names and is free. For a player these views (and `!server`, `!topweaponsby`, `!serverweaponsby`) use the sums of every account of up to 10 seconds ago (the server console adds them up anew), so asking again costs the server little.

### !allweaponsby and !serverweaponsby

`!allweaponsby <metrics> [p]` (`!weaponsby`), `!allweaponsbyi <metrics> <pos>` (`!weaponsbyi`) and `!serverweaponsby <metrics>` (`!serverwepsby`, `!serverweapsby`, `!srvweaponsby`, `!srvwepsby`, `!srvweapsby`) draw the weapon table of `!allweapons` or of `!serverweapons` sorted by up to 5 [weapon metrics](#weapon-metrics-topweaponsby). Header: `All Weapons by <m1> > <m2> ...: <name>` (`: the whole server`, or `: all servers` with `SharedWeapons`); metric names that would not fit the line are written ` > ...`.

- The metrics of `!allweaponsby` are its first word, several of them joined by `;` or `,` (`!allweaponsby kd;acc`, `!allweaponsby kd; acc Alice`); what follows is the player, or the ranking position of `!allweaponsbyi`. `!serverweaponsby` takes metrics only, separated by space, comma or semicolon. A metric given twice counts once; unknown words are listed as `[Note] Ignored unknown metric(s): ...`, cut to the width of a line (`...`).
- The rows are the weapons of the plain table: USSOCOM to M72 LAW always, the others when they have kills, deaths, shots, hits, time or damage (with `!serverweaponsby` also picks; with `!allweaponsby` in RM the two bows always). There are no sections: every row is sorted.
- Sorted by the first metric, ties by the next ones, then by kills, then in the order of the plain table. Best first: the highest value, or the lowest for the metrics that are lower-is-better (`ttk`, `reloadtime`, `dmgperkill`, `kdmgratio`), where 0 counts as no value. A value that means nothing for a weapon is `-` and comes last: the accuracy of a weapon without shots of its own or without a shot yet, the headshots of a weapon without hit zones, the shots of the chainsaw, the flamer, the fists and the stationary gun, the reloads of a weapon that has none (knife, flamer, stationary gun, fists, grenades), the hits' distance of the chainsaw and the fists, the air time of a flame or a grenade, a share or a ratio of nothing.
- Columns: `Weapon`, the metrics in their order, then the columns of the plain table that are no metric of the list (`!allweapons`: `Kills`, `Deaths`, `K/D`, `Shots`, `Hits`, `Acc%`, `HS%`, `DmgOut`, `DmgR`, `Time`; `!serverweapons`: `Kills`, `Share`, `Pick%`, `Shots`, `Hits`, `Acc%`, `HS%`, `DmgOut`, `Time`), with the values as there. Every column is as wide as its longest cell and two spaces; columns of the plain table that do not fit the 100 characters of a line are left out, from the end (with five long metrics the last ones go).
- `avgdist`, `ttk`, `picks`, `pick%`, `vestkills`, `alphapicks` and `bravopicks` sort by the server record (kill distances, times to kill and picks counted for the whole server) and work with `!serverweaponsby`; `!allweaponsby` names them in `[Note] Counted for the whole server only (!serverweaponsby): ...` instead. A player's own kill distances, times to kill and vest kills with a weapon (kept since 5.5) are in `!wep`.
- Without metrics, or with `help`, each command lists the metrics it takes. On the server console `!allweaponsby` needs a player. `!serverweaponsby` reads every account, so it is a heavy list like `!serverweapons` (its help and a text without a metric are free); `!allweaponsby` reads one account. Neither has pages: `/zs_next` and the others go on with the last list that has them.

### !wep

`!wep <weapon> [player]` (`!weapon`, `!weap`), and by ranking position `!wepi <weapon> <pos>` (`!weaponi`, `!weapi`). Without a weapon or with `help` it lists the weapon names. Header: `Weapon: <weapon> - <name>`. Values marked "view" use the same larger-of rule for 4.x accounts as `!allweapons`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Kills:` | Counted kills with the weapon (view). | always |
| `Deaths:` | Counted deaths caused by this weapon. | always |
| `K/D:` | Kills / max(1, deaths). | always |
| `Dmg Out: <x> (~<y> kills)` | Damage dealt with the weapon; y = that damage as kills: damage / full health of the current mode (as in `!otherstats`). | always |
| `Dmg In: <x> (~<y> deaths)` | Damage received from this weapon; y = the same as deaths. | always |
| `Dmg Ratio:` | Out / in. | always |
| `Dmg/Kill: <x> HP` | Damage dealt with the weapon per kill with it. | always |
| `Dmg/Death: <x> HP` | Damage received from it per death by it. | always |
| `K-D Dmg:` | Dmg/Kill / Dmg/Death: below 1 the weapon needs less of your damage for a kill than the enemies need of theirs to kill you with it. | always |
| `Shots:` | Shots (view, at least hits). | always |
| `Hits: <n> (<x>%)` | Enemy hits (view); share of shots. | always |
| `Time:` | Seconds alive with the weapon as active primary weapon (view). | always |
| `Head: <n> (<x>%)[ est.]` | Head hits with this weapon; share of hits. ` est.` when more than 5% of this weapon's zone hits are unclear. | only for weapons with hit zones (bullets, pellets, Rambo Bow, stationary gun), or when older data holds zone hits |
| `Body: <n> (<x>%)` | Body hits with this weapon. | same |
| `Legs: <n> (<x>%)` | Leg hits with this weapon. | same |
| `Avg Dmg/Hit: <x> HP` | Damage / hits. | always |
| `HS Lethality:` | Headshot kills / head hits. A headshot kill is a kill whose lethal hit (at most 2 ticks before the kill) was a head hit. | always |
| `Longest Kill: <x>m` | Longest counted kill with the weapon. | always |
| `Dmg/min:` | Damage x 60 / time. | always |
| `Hits/Kill:` | Hits / kills. | always |
| `Kills/Shot:` | Kills / shots. | always |
| `Sweet Spot:` | Fixed text per weapon, not measured. | always |
| `Reloads: <n> (<m> manual)` | Reloads started with the weapon; of them with rounds still in the magazine. `No reloads counted yet.` before the first one. | section `Reloading`, weapons whose reloads are counted (see Reload) |
| `Finished: <x>%, broken off: <n>` | Reloads that ran through, as a share of the reloads started; reloads broken off by a thrown gun, a shot of the Spas-12 or a weapon change after which the reload was not taken up again. Every reload ends once, so finished, broken off and killed reloading never add up to more than the reloads started. | same |
| `Avg reload: <t> (standard <t>)` | Average length of the finished reloads whose length is known (not one that went on after a weapon change); what `weapons.ini` says the same reloads take. A roll, a grenade or a buttstock hit during a reload makes it longer. | same |
| `Avg progress of a reload: <x>%` | How far a reload got when it ended, on average: 100% for a finished one, the share of its time for one broken off or cut short by death. | same |
| `Killed reloading: <n> (<x>%)` | Deaths in the middle of a reload with this weapon (not the kills the server makes itself); their share of the reloads started. | same |
| `At death: <x>% of the reload done` | How far those reloads had got, on average. | same |
| `Rounds thrown away:` | Rounds that were still in the magazine when a manual reload started (the Spas-12 loads on top of its shells and throws none away). | same |
| `Time reloading:` | All the time spent reloading this weapon. | same |
| `Kill distance: <10m .. 100m+` | The player's own counted kills with this weapon in the ranges under 10, 10-25, 25-50, 50-100 and 100 m or more (kills with a known distance), with a bar under each share. | section `Distances and times to kill`, when such kills exist |
| `Avg Kill Dist:` | The player's average kill distance with the weapon (`-` without one). | section |
| `Avg TTK:` | The player's average time from the first hit to the kill with the weapon (`-` if none). | section |
| `Vest kills:` | The player's kills with this weapon of victims wearing a vest. | section, when above 0 |
| `Longest Hit:` / `Avg Hit Dist:` | The player's longest hit on an enemy with the weapon and the average distance of those hits, from where the bullet was made to where it hit (`[Bridges]`, 5.6; `-` = none). Not for the chainsaw or the fists; the knife has only its throws. | section, when such hits were counted |
| `Avg Hit Air:` / `Avg Kill Air:` | Average air time of the weapon's bullets that hit an enemy, and of the lethal ones (`-` = none). Not for the flamer or the hand and cluster grenades (a fuse). | section, when counted |
| `Counted for every account since 5.5: ...` | An account keeps these since 5.5; kills from before have none. | section, when the weapon has kills but none of them is counted so |
| `The hits' distance and air time: counted since 5.6, ...` | The weapon's hits have no distance or air time yet: they are counted since 5.6, and only while `[Bridges]` reads the server. | section, when the weapon has hits but none of them is measured so |
| `Explode Hurts:` / `TK: <a> \| Self: <b>` | M79: damage events on enemies; friendly and self hits. | M79 only |
| `Throws: <t> (Hits: <h>)` / `Stabs: <s> (TK: <f>)` | Knife: throws and thrown hits on enemies; stabs on enemies and on teammates. | knife only |
| `Self Hits:` / `TK Throw Hits:` | Knife: thrown knife self hits and friendly hits. | knife, when one of them is above 0 |
| `Saw Hurts:` / `TK Hurts:` | Chainsaw damage events on enemies and teammates. | chainsaw only |
| `Rocket Hurts:` / `TK: \| Self:` | LAW damage events on enemies; friendly and self hits. | LAW only |
| `Fire Hurts:` / `TK: \| Self:` | Flamer damage events on enemies; friendly and self hits. | flamer only |
| `Pickups: <p> \| Drops: <d>` / `Held:` | RM bow pickups and drops; seconds alive with a bow in RM. | Rambo Bow and Flamed Arrows |
| `Flame Arrow Hurts:` / `TK: \| Self:` | Flamed Arrows damage events on enemies; friendly and self hits. | bows, when above 0 |
| `Stationary Hits:` / `TK Hits:` | Stationary gun hits on enemies and teammates. | stationary gun only |
| `Fist Hurts:` / `TK Hurts:` | Fist hits on enemies and teammates. | fists only |
| `Throws: <t>, enemy hits <h> (<x>%)` / `TK: \| Self: \| Kills:` | Frag throws and enemy damage events; friendly and self hits; `Kills` is the grenade kill counter, which includes cluster kills. | grenade only |
| `Throws: <t>, enemy hits <h>` / `TK: \| Self:` | Cluster throws and enemy damage events; friendly and self hits. | cluster only |

Under the table: `The whole server: !serverwep <weapon>   against the other weapons: !playermatchup <weapon> [p]`.

Weapon names accepted: numbers 0-16, 30, 50, 51, 52 (cluster), 53 (knife), 255 (fists), and the names listed under [weapon metrics](#weapon-based-player-metrics), with a few more words for each weapon (`sniper` and `m82` for the Barrett, `shotgun` for the Spas, `gl` for the M79 ...). The search takes the strongest match it finds: a whole word, then the beginning of the short name, then the beginning of any word (`barr` = Barrett M82A1), then a part of a word (3 letters or more), then one typo (4 letters or more; two from 7 letters). A text that fits more than one weapon gets the list of what it could be, for example `!wep m` - `HK MP5 (mp5), M79 (m79), ...`. With more words, the longest beginning that names a weapon is the weapon and the rest is the player (`!wep desert eagles bob`); whole names are tried before parts of names, and a name of several words has to be whole (`!wep deagle s` is player "s"). A weapon number is digits only. When the rest is a number that no player has in the name, the answer points to `!wepi`, which takes a ranking position.

### !matchup

Server-wide weapon duels. A duel result is added for every counted kill: the killer's weapon beat the victim's primary weapon at the moment of death.

`!matchup [pg]` without a weapon: `Weapon Matchups: Top Rivalries [Page p/P] (<n>)`, every weapon pair that met, the most duels first, `[Ranking] TopDisplayLinesCount` (15) rows per page. A number at the end is the page, unless the whole text is the name of a weapon (`!matchup ak 47`, `!matchup ruger 77`); `/zs_next` and `/zs_prev` browse.

| Column | What it means |
| :--- | :--- |
| `#` | Place by number of duels. |
| `Duel Rivalry` | `<weapon A> vs <weapon B>`. |
| `Duels` | Kills of A on B-holders plus kills of B on A-holders. |
| `A Wins` | Kills by A on B-holders and their share. |
| `B Wins` | Kills by B on A-holders and their share. |
| `Verdict` | `few duels` under 10 duels; `<A> favored` when the lower end of the 95% Wilson range of A's win rate is above 50%; `<B> favored` when the upper end is below 50%; otherwise `even`. |

`!matchup <weapon> [pg]`: `Matchups: <weapon> [Page p/P]`, one row per opponent weapon with duels, the most duels first.

| Column | What it means |
| :--- | :--- |
| `Opponent Weapon` | The other weapon. |
| `Kills` | Kills by this weapon on players holding the opponent weapon. |
| `Deaths` | Kills by the opponent weapon on players holding this weapon. |
| `Win Rate` | Kills / (kills + deaths). |
| `95% Range` | Wilson 95% interval of the win rate. |
| `Ratio` | Kills / max(1, deaths). |
| `Matchup Edge` | `few duels` (under 10); `FAVORED` (lower end above 50% and win rate 58% or more); `slight edge` (lower end above 50%); `DISADVANTAGE` (upper end below 50% and win rate 42% or less); `slight deficit` (upper end below 50%); otherwise `EVEN`. |

### !topweapons and !topweaponsby

`!topweapons [pg]` ranks weapons by server-wide kills; `!topweapons <weapon> [pg]` instead ranks the players who used that weapon (a trailing number is the page, unless it is part of the weapon's own name: `ak 47`, `ruger 77`, `spas 12`); `!topweaponsby <metrics> [pg]` ranks the weapons by up to 5 [weapon metrics](#weapon-metrics-topweaponsby), and so does `!topweapons <metric>` when the word is a metric: a whole name of a weapon comes first, then a metric, then a weapon by a beginning or a typo. `!topweaponsby` alone, or `!topweaponsby help`, shows the metric names. `!topweps` and `!topweaps` are `!topweapons`, `!topwepsby` and `!topweapsby` are `!topweaponsby`.

**`!topweapons <weapon> [pg]`**: header `Top Players with <Weapon>[ of All Servers] [Page p/P] (<n> players)`, 15 rows per page, sorted by kills with the weapon, ties by damage dealt with it, then by fewer deaths to it. `Nobody has used the <Weapon> yet.` when no account has it.

| Column | What it means |
| :--- | :--- |
| `#` | Place. |
| `Nick` | Current name. |
| `Kills` | Counted kills with the weapon. |
| `Deaths` | Counted deaths caused by the weapon. |
| `K/D` | Kills / max(1, deaths); `-` without a kill or a death. |
| `Acc%` | Hits / shots with the weapon. |
| `HS%` | Head hits / hits with the weapon. |
| `Damage` | Damage dealt with the weapon. |
| `Time` | Seconds held as the active primary weapon; `-` if never. |
| `Longest` | Longest kill with the weapon; `-` if none; ` <YOU>` marks the viewer's own row. |

**`!topweapons [pg]`** (weapon rankings) and **`!topweaponsby <metrics> [pg]`**: header `Top Weapons by <metrics> [Page p/P]`, 12 rows per page. Sorted by the first metric, ties by the next ones, then by kills.

- The weapons 0-13 (USSOCOM to M72 LAW) are always listed; the others only when they have kills, deaths, shots, hits, time, picks or damage.
- Weapon values are sums over all accounts (with the 4.x larger-of rule per account); `Picks` and `VestKills` come from the server record; `Longest` is the longest single kill of any account.

With one metric the columns are:

| Column | What it means |
| :--- | :--- |
| `#` | Place. |
| `Weapon` | Weapon name. |
| `<metric>` | The chosen metric. |
| `Share` | The weapon's share of all kills of every weapon, added over all accounts. |
| `Acc%` | Hits / shots. |
| `HS%` | Head hits / hits. |
| `Damage` | Damage dealt. |
| `Time` | Seconds held. |

With several metrics: `#`, `Weapon` and one column per metric.

### !top and !topby

**Points ranking** (`!top [pg]`, `!topp <pg>`): header `Top Ranking [Page p/P] (Total: N)`, `[Ranking] TopDisplayLinesCount` (15) rows per page.

**Around a player or position** (`!top <name>`, `!topi <pos>`, `!topme`, `!topid <slot>`): header `Top Ranking [Rank #a-b of N]`, the target row marked ` <*>`. `!top 0`, a negative number or a number too big for a page: `Usage: !top [page]   !top <player>   !top <metrics> = !topby <metrics>`.

| Column | What it means |
| :--- | :--- |
| `#` | Position in the points ranking. |
| `Nick` | Current name (17 characters). |
| `Tier` | League (with `[Leagues] Enabled = 1`) or tier (13 characters). |
| `Points` | Current points. |
| `Rating` | Rating index for the current mode. |
| `K/D` | Kills / max(1, deaths). |
| `Kills` | Counted kills. |
| `Deaths` | Counted deaths. |
| ` <YOU>` | Marks the viewer's own account. |

Who is in the points ranking: every account, sorted by points; equal points put the older account (lower id) first. In `[Inactivity] Mode = decay`, accounts not seen for `DecayHideAfterDays` (60) are left out until they play again.

**Custom lists** (`!topby <metrics> [pg]`, or `!top <metrics>` when the first word is a whole metric name - a weapon by a whole word of its names, no number): header `Top by <m1> > <m2> ... [Page p/P]`, 15 rows per page. A player on the server called exactly like the metric is shown instead (`!top <name>`), with the hint `The list by that metric: !topby <text>`; a text that is no player and names a metric only roughly gets `Player not found.` and the same hint. `!topby` takes beginnings and typos.

- Up to 5 metrics, separated by space, comma or semicolon; a whole number after them is the page (`0` the first), unless it ends the name of a weapon (`ak 47`, `ruger 77`, `spas 12`). A metric given twice counts once, and those after the fifth are named: `[Note] Only 5 metrics: left out ...`. Unknown words are listed as `[Note] Ignored unknown metric(s): ...`; both notes are cut to the width of a line (`...`).
- Sorted by the first metric, ties by the next ones, then by points. Metrics marked "lower is better" sort a value of 0 last.
- A share or an average made of too few (see [Minimum samples](#minimum-samples)) is `-` and comes after every ranked account (ties among them by the next metrics and the points); under such a page `[Note] "-" = too few yet, listed last. Needed: <Header> <n> <what>, ...` says what each metric needs (`Acc% 100 shots`, `Kills/h 1h 0m played`). The same goes for a rating (`skill`, `mmr`, `glicko`, `openskill`) of an account without a rated match in the current family (`OpenSkill 1 rated match`): a rating can be below 0, so no rating is no 0.
- Every account is a candidate, also accounts without any game.
- On a Climb server that does not count combat (`[Climb] CountCombatStats = 0`) the first metric is one of Climb, `achievements`, `badges` or `spec`, listed with the columns of `!climbtop` and without the accounts that have none; any other gets `This server counts climbing: !topby climbpoints, !climbtop.` With `[MySQL] SharedRankings` the lists stay as they are elsewhere: the numbers come from the other servers.
- With one metric the columns are `#`, `Nick`, `Tier`, the metric, `Points`, `Rating`, `K/D`, `Kills`; a column that is the metric itself (`tier`, `points`, `rating`, `kdr`, `kills`) is left out.
- With several metrics: `#`, `Nick` and one column per metric.
- `!topby` alone or `!topby help` lists metrics relevant to the current mode. `!topby help all` includes metrics for every mode. The normal help includes sample-size guidance, ending with `A share or an average of too few (acc: 100 shots, winrate: 10 matches) is "-", listed last.` (the numbers scaled by `MinSamplePercent`; no such line with 0). All metrics are listed in [Metrics for !topby](#player-metrics-topby).

### Period lists: !topday, !topweek, !topmonth

Header: `Top Today`, `Top This Week` or `Top This Month` `[Page p/P] (N players)`, 15 rows per page. The week is the ISO week (Monday to Sunday); day and month follow the server clock.

- Candidates: accounts whose period record belongs to the current day, week or month and has kills, deaths, captures or wins in it.
- Sorted by the points change, then kills, then fewer deaths.

| Column | What it means |
| :--- | :--- |
| `#` | Place. |
| `Nick` | Current name. |
| `Points` | Sum of all point changes in the period: kills, deaths, captures, selfkill and teamkill penalties, daily balance and check points. |
| `Kills` | Counted kills in the period. |
| `Deaths` | Counted deaths in the period. |
| `K/D` | Kills / max(1, deaths). |
| `HS` | Headshot kills in the period (kills whose lethal hit was a head hit), not head hits. |
| `Caps` or `K/h` | Captures in CTF, INF or a period with recorded captures. Otherwise the column shows kills per hour of play, rounded to the nearest whole number. |
| `Wins` | Match wins in the period. |
| `Time` | Play time in the period. |

On a Climb server that does not count combat (`[Climb] CountCombatStats = 0`, since 7.9.0) the three commands list the climbers instead: header `Top Climbers Today`, `Top Climbers This Week` or `Top Climbers This Month` `[Page p/P] (N players)`, the rows of `!topseason` on Climb with the points of the runs approved since the start of the day, of the week (Monday) or of the month, counted as a season counts them, then the line `The points of the approved runs of the <day|week|month>, counted as !topseason counts a season.`; `No approved climb run <today|this week|this month> yet: !mapday has the best times of the day, !recent the last bests.` when there is none.

**By metrics** (`!topdayby`, `!topweekby`, `!topmonthby` `<metrics> [pg]`; `!topday <metrics>`, `!topweek <metrics>` and `!topmonth <metrics>` are the same, while a number alone stays the page): header `Top Today by <M1>, <M2> ... [Page p/P] (N players)`, on a Climb server that does not count combat `Top Climbers Today by ...`.

- The same candidates, columns and pages as the plain list. `pace` has a column in a mode with captures too (`K/h`; a list by it shows one decimal), and on Climb `Finishes`, `Records` and `Time` are always there.
- Up to 5 metrics, as in `!topby`: separated by space, comma or semicolon, each once, a whole number after them is the page. Sorted by the first metric, the highest value first, ties by the next ones, then by the points of the period.
- The metrics have the names of [Player metrics](#player-metrics-topby), the other names included, but count the period only:

| Metric | What it counts in the period |
| :--- | :--- |
| `points` | The points change (on Climb the climb points of the period). |
| `kills`, `deaths`, `hs`, `caps`, `wins`, `time` | The columns of the plain list (`hs` = headshot kills). |
| `kdr` | Kills / max(1, deaths); `-` and listed last with fewer than 20 kills and deaths together. |
| `pace` | Kills per hour of play; `-` and listed last with less than 10 minutes of play. |
| `maps` (Climb) | Map / mode results: every map once in each mode (PURE, SAVE, COOP) it was finished in. |
| `finishes` (Climb), also `caps`, `runs` | Approved finishes on the maps that give points; a COOP run counts for every member of the squad. |
| `records` (Climb) | Those of the runs that set a record when they were made. |
| `time` (Climb) | The time of those runs together. |

- `[Commands] MinSamplePercent` scales the two minimums as in [Minimum samples](#minimum-samples), and the note under the list is the one of `!topby`.
- A metric this list does not have is left out by name with the reason: `[Note] Left out: acc (all time only: !topby), finishes (climb servers only)`. A word that is no metric is named as in `!topby` (`[Note] Ignored unknown metric(s): ...`). With no metric left the answer is `No valid metric given.` and the short help, which `!topdayby` alone or with `help` shows too: the metrics of this server and an example.

### !topskill

`!topskill [pg]` (`!toprating`) uses the family of the current mode.

- With `[Ranking] RankingSystem = elo` it prints `The ranking uses points (RankingSystem = elo); this is the MMR list of <family> modes.` and then shows `!topby mmr` (every account, `-` without a rated match).
- Otherwise the header is `Top <MMR|Glicko-2|OpenSkill> <FFA|Team|CTF> [Page p/P] (Total: N)`. Only accounts with at least one rated match of that system in the family are listed, best value first (equal values: older account first).

| Column | What it means |
| :--- | :--- |
| `#` | Place. |
| `Nick` | Current name. |
| `Skill` | MMR; Glicko-2 rating - ConservativeFactor x RD; or OpenSkill mu - 3 x sigma (1 decimal). |
| `Games` | Rated matches of that system in the family. |
| `Points` | Current points. |
| `K/D` | Kills / max(1, deaths), all modes. |
| `Kills` | Counted kills, all modes. |

### Seasons: !topseason and !seasons

Seasons run when `[Seasons] Enabled = 1`: a calendar month (`Length = monthly`) or `Days` days (`Length = days`). When a new season starts, the season counters of every account start again from 0 at once. 7.14.0: on the first day of a month the new season starts before the daily balance of `[Inactivity]`, so that balance is charged to the new season, and a loss of the daily balance never takes the points of a season below 0.

`!topseason` (running season): header `Season <id> - ends <date> [Page p/P]`. Candidates: accounts with activity in this season (season play time above 0), sorted by season points (equal: older account first). `Nobody has played in this season yet.` if empty.

`!topseason <id>` (archived season): header `Season <id>  <start> - <end> [Page p/P]`. The archive holds the best `ArchiveTop` (50) accounts with at least `MinSeasonMinutes` (30) of play, sorted by season points, then season kills, then lower id.

| Column | What it means |
| :--- | :--- |
| `#` | Place. |
| `Nick` | Name (in the archive: the name at archive time). |
| `Season` | Points won or lost in the season. |
| `Points` | Current points (in the archive: points at archive time). |
| `K/D` | Season kills / max(1, season deaths). |
| `Caps` or `Kills` | The current season shows captures in CTF and INF and kills in other combat modes. Archived seasons retain their capture totals. |
| `Wins` | Season match wins. |
| `Time` | Season play time. |

After the list: `Past seasons: !topseason <first-last>` when archives exist.

**By metrics** (`!topseasonby [#season] <metrics> [pg]`; `!topseason <metrics>` and `!topseason <season> <metrics>` are the same, while numbers alone stay the season and its page): header `Season <id> by <M1>, <M2> ... - ends <date> [Page p/P] (N players)`, for an archived season `Season <id> by ...  <start> - <end> [Page p/P] (N players)`. The number in front is the season (`#3`, or `3` before a metric); the number of the running season is that season.

- The candidates of `!topseason`: the accounts with activity in the running season, or the players an archived season kept. The archive holds the best `ArchiveTop` by season points, so a list of it by other metrics orders those players, not everybody who played then.
- The columns `Season`, `Points`, `Kills`, `Deaths`, `K/D`, `Caps`, `Wins` and `Time`, with `K/h` for `pace`.
- The metrics, the minimums, the ties (by the season points) and the notes of [the period lists](#period-lists-topday-topweek-topmonth), counted in the season. A season keeps no headshots: `[Note] Left out: hs (not kept for a season)`.
- On every Climb server, also one that counts combat, it lists the climb season as `!topseason` does: header `Climb season <id> by ...`, the metrics `points`, `maps`, `finishes`, `records` and `time` of the approved runs since its start. An archived climb season kept the points and the map / mode results only: `[Note] Left out: finishes (not kept of a past season)`.

`!seasons [pg]`: header `Seasons [Page p/P]`, 10 per page, newest first.

| Column | What it means |
| :--- | :--- |
| `ID` | Season number; `*` marks the running season. |
| `From` / `To` | Start and end date (for the running season the planned end). |
| `1st place` / `2nd place` / `3rd place` | Running season: current standings. Archived season: final top 3. `-` if empty. |

When a season ends, the top 3 archived accounts get a badge (`S<id> #<place>`), and with `[Messages] SeasonBroadcast` the chat shows `Season <id> is over!` with the top 3 and `Season <id> has started. Standings: !topseason`.

### !toponline

`!topo` (`!toponline`): header `Online Ranking (N Players)`. Every human on the server who has an account (also spectators and players not logged in), sorted by points.

On a Climb server that does not count combat: header `Online Climb Ranking (N Players)`, the same players by their climb points (PURE) in the order of `!climbtop`, with the columns `#`, `Nick`, `Points`, `Place` (`#<n>` on `!climbtop`, `-` without PURE points), `Maps`, `Records` and `Top 3`, and the line `Sorted by climb points (PURE); Place is the place on !climbtop.`

| Column | What it means |
| :--- | :--- |
| `#` | Place among the players online. |
| `Nick` | Current name. |
| `Tier` | League or tier. |
| `Points` | Current points. |
| `Rank` | `#<position>` in the whole points ranking, `#-` if hidden. |
| `Rating` | Rating index for the current mode. |
| `K/D` | Kills / max(1, deaths). |
| `Kills` | Counted kills. |

### !zs_search

`!zs_search <text>` (`!zssearch`; AntiFake's search is `!af_search`) takes one character or more: a nick may be a single letter. The closest names come first: the whole name, then names that begin with the text, then names with a word that begins with it, then any other name that holds it; within each of these the player seen last comes first (`Last seen` gives the date and the hour). What an admin finds by a former name, an address, a HWID or a SteamID comes after the names. 10 per page.

Public view: header `Search: "<text>" (N matches) [Page p/P]`; it matches only current account names that contain the text.

| Column | What it means |
| :--- | :--- |
| `#` | Place in the result list. |
| `Nick` | Current name. |
| `Points` | Current points. |
| `Rank` | Position in the points ranking or `-`. |
| `Last seen` | Date and hour of the last join or leave. |

Admin view (an admin using `/searcha`, or `/zs_search` typed as a command or in the server console; `!searcha` in the chat is refused with `Use /searcha <text>, never in chat: everybody on the server reads the chat.`, and `!zs_search` of an admin in the chat is the public view): header `Admin Search: ...`, extra columns `ID` (account number) and `Found by`: `name`, `id` (text `#<id>`), `old name` (name history), `last IP` (prefix of the last IP), `HWID` (part of the last HWID) or `SteamID` (part of the SteamID).

### Map vote

The library's own map vote of `[MapVote]`; see [README.md](README.md#map-vote) for the rules. `map` = a map name or a part of it.

**`!map`** alone: the map being played, the next and the last map of the server's maps list, and the vote running, if any (with a name or a part of it, `!map` votes instead: see the commands table of the README).

| Output | What it means |
| :--- | :--- |
| `Now: <map>[ (<m>:ss left)]  Next: <next>  Last: <last>` | The map being played, with the time left when it has a time limit; the next map of the maps list; the map played before this one. Two lines instead of one when a long name would not fit next to them. |
| `Vote: <map>, <n> s left, <yes>/<voters> (<pct>% needed) - <keys> to vote` | Added when a vote is running. |

**`!maps [page|map]`**: header `Maps list: <n> maps [Page p/P]`, the names of the maps list in a grid of five columns, 60 to a page, the map being played shown as `[name]`. With a map - its name or a part of it, found as `!map <part>` finds it (a space may stand for the `_` of a name, a `.pms` at the end is left out; a number is a page) - the page that has it opens and the map is marked `>name<` (`>[name]<` when it is being played); `/zs_next` and the rest then turn the pages of the whole list. Below the grid, two spaces apart and on a second line when they do not fit on one: `[ ] = the map being played` (when shown on the page), `> < = the map you asked for`, `Next: <next>`, `Last: <last>` (the map played before this one, as in `!map`) and, when a command to start a vote answers, `!map <part> starts a vote` (or `!votemap <part> starts a vote`). A map the list does not have: `No map of the maps list matches "<text>" - try !searchmap.` (`- try !allmaps.` when `!searchmap` is off).

**`!allmaps [page|map]`**: every map of the maps folder, in the order of the folder (by name). Header `All maps of the server: <n> [Page p/P]` (`FilterByGameStyle`: `Maps of this game mode: <n> [Page p/P]`, only the maps of the style played), names in the same grid. With a map, found as in `!maps` among the maps shown, the page that has it opens and the map is marked `>name<`. `*` marks a map that is not in the maps list (`name*`, or `[name*]` for the map being played); below, `* = not in the maps list, can be voted too` (or `cannot be voted` with `AllowAnyMap = 0`), `[ ] = the map being played` and `> < = the map you asked for`. A map the folder does not have: `No map of the server matches "<text>".` (`No map of this game mode matches "<text>".` with `FilterByGameStyle`).

**`!searchmap <part> [page]`**: the maps of the maps list and of the maps folder whose name holds the text, in the order of the search of the vote, so the first one is the map `!map <part>` finds: the maps list first (a map there twice counts once), then the maps only the folder has; in each the whole name, its beginning, the beginning of a word, any part, the shorter name first, then the order of the list or the folder. Header `Map search "<text>": <n> maps [Page p/P]`, the names in the grid of `!maps`, 60 to a page, `*` for a map that is not in the maps list and `[name]` for the map being played, with the legend of `!allmaps` below. When nothing matches as typed, a space stands for the `_` of a name (`!searchmap ctf ash`); a `.pms` at the end is left out, and a number after the text is the page (`!searchmap ctf 2`). `FilterByGameStyle` does not restrict it, as it does not restrict the vote. Without a text: `Usage: !searchmap <part of a map name> [page]`; with no match: `No map of the server matches "<text>".`

**`!lists [text] [page]`**: the public map lists players made on the website for this server (visible and not hidden by a moderator), as the website's directory orders them - the most pinned first. Header `Map lists of the website: <n> [Page p/P]` (`Map lists with "<text>": <n> [Page p/P]` with a text, which keeps the lists whose title or author holds it; a number after the text is the page), then one line a list, ten to a page: `#<number> <title> (<n> maps, <n> pins) - <author>` (the pins of others only, left out at 0; the title cut at 48 characters). Below: `!list <number> = the maps of a list` and, when `!randomlist` answers, `!randomlist <number> = a vote for a random map of it`. The library reads the lists from the website's database every 5 minutes and at once after `/zs_reload`; before the first read: `The map lists of the website are not read yet, try again in a moment.` A database without the tables of the lists, or a game account that may not read them, is said once in the server console and then: `The map lists of the website cannot be read on this server now.` (read again after `/zs_reload`).

**`!list <number> [page]`** (also `!maplistid`, the number with or without `#`): header `List #<number>: <title> [Page p/P]`, a line `by <author>, <n> maps` (with `(<n> without a file on this server, not shown)` for maps the maps folder does not have), then the maps in the order they were added, in the grid of `!allmaps` with its legend (`*` not in the maps list, `[ ]` the map being played) and `!randomlist <number> = a vote for a random one`. A list that is not public on this server: `No public list #<number> on this server (!lists shows them; the lists are read again every 5 minutes).`

**`!randomlist <number>`**: a vote for a random map of the list, as `!randommap` starts one, and to everyone `Random pick from list #<number> (<title>): <map>.` The map is drawn only among those the vote takes: with a file on this server, of the style played (`FilterByGameStyle`), not marked broken, not the map being played, and with `AllowAnyMap = 0` a map of the maps list (`No map of list #<number> can be voted here: only maps of the maps list can be voted.`).

**`/zs_mapvote [cancel]`** (admin): the settings, the vote running or the last one, the maps list and the maps folder.

| Output | What it means |
| :--- | :--- |
| `[Map vote] off ([MapVote] Enabled = 0): the server's own map vote works as usual.` | `Enabled = 0`. |
| `[Map vote] on: passes with <pct>% of <who>, fails after <n> s` | `who` is "the players" (`CountSpectators = 1`) or "the players on the teams and voting spectators" (`CountSpectators = 0`: a spectator counts only for a vote they start or vote for). |
| `[Map vote] none in the first <n> s of a map or with less than <m> s left, a starter waits <s> s` | `BlockAfterChangeSeconds`, `MinTimeLeftSeconds`, `StarterCooldownSeconds`. |
| `[Map vote] after a vote the next one on the same map waits <g> s, whoever starts it` | `GapSeconds` (5.7). A new vote in that time gets `A map vote ended a moment ago: the next one can start in <n> s.`; a vote a map change or a script reload ended leaves no pause. |
| `[Map vote] at least <n> player(s), maps outside the list: yes/no, vote percent put back: <pct>` | `MinPlayers`, `AllowAnyMap`, `RestoreVotePercent`. |
| `[Map vote] running: <map>, <n> s left, <yes>/<voters>` then `[Map vote] asked by <name> <time> ago - /zs_mapvote cancel ends it.` | The vote that runs, and how long ago it was asked (`just now` at first). |
| `[Map vote] none running; the last one: <map>, <result> <time> ago.` (or `[Map vote] no vote since the library started.`) | Without a running vote. |
| `[Map vote] maps list: <n> maps, next <next>` (or `not known yet`) | The maps list. |
| `[Map vote] maps folder: <n> maps (/zs_maps)` (or `not read (/zs_maps)`) | The maps folder. |

`/zs_mapvote cancel` ends a running vote (everybody hears it, see the broadcasts below; the console alone also gets `[Map vote] The vote was cancelled.`); without a vote running it says `No map vote is running.`

**`/zs_maps [rescan]`** (admin): the maps folder, the files Linux may not load, and the maps of the list without a file. `rescan` reads the folder again and, when it is done, tells the admin who asked `[Maps] <n> maps in the folder (<a> new, <r> gone), read in <n> ms.`, or `[Maps] The maps folder could not be read: <error>` / `[Maps] The maps folder was not found (/zs_maps names it).` (never the path).

| Output | What it means |
| :--- | :--- |
| `[Maps] folder: <path>` | The folder read for the maps outside the maps list, named from the server folder (`maps`); a folder elsewhere or a long one by its last folders (`...\soldat\maps`), never the whole path. |
| `[Maps] The folder has not been read yet (/zs_maps rescan reads it now).` / `[Maps] The folder could not be read: <error>` / `[Maps] The folder was not found: set [MapVote] MapsFolder in settings.ini, then /zs_reload.` | The state of the last scan. |
| `[Maps] <n> maps, read at <hh:nn:ss> in <n> ms, read again every <n> min` (or `read again on /zs_maps rescan`) | The last successful scan. |
| `[Maps] <n> file(s) not ending in ".pms" - Linux looks for ".pms" and may not load them:` | Files whose extension is not exactly `.pms`, listed below the line. |
| `[Maps] maps list: <n> maps` | The maps list. |
| `[Maps] <n> map(s) of the list have no file in the folder:` | A map of the list with no matching file, listed below. |
| `[Maps] <n> map(s) of the list differ from their file in case (Linux needs the same case):` | A map found only in another case, listed below. |
| `[Maps] Every map of the list has its file.` | Neither problem exists. |

**Broadcasts.** Everybody in the game hears:

| Message | When |
| :--- | :--- |
| `<name> wants <map>: <keys> to vote, <n> s, <pct>% needed (<yes>/<voters>).` | A vote starts. |
| `<name> wants <map>: the vote passed at once (<yes>/<voters>).` | It already meets `VotePercent` when it starts (nobody else able to vote): the clients never see a vote. |
| `<name> voted for <map> (<yes>/<voters>, <pct>% needed).` | A vote is cast (`!v`, F12, `/votemap`). |
| `<map> won the vote (<yes>/<voters>).` | The vote passes. |
| `The vote for <map> failed (<yes>/<voters>, <pct>% needed).` | `VoteSeconds` runs out first. |
| `The vote for <map> ended: nobody is left to vote.` | Everybody able to vote left the server. |
| `An admin cancelled the vote for <map>.` | `/zs_mapvote cancel`. |
| `The map is changing: the vote for <map> is over.` / `The script was loaded again: the vote for <map> is over.` / `The map vote was switched off: the vote for <map> is over.` | A map change, a script reload or `[MapVote] Enabled` turning off end a running vote. |
| `The server could not change the map to <map>.` | A passed vote's map change did not happen (admins also get `[ZitroStats] map vote: the map did not change to <map>.` and `Is its file there (/zs_maps)? On Linux the server looks for exactly "<map>.pms".`). |

### !mapstats

`!mapstats [map]`: the current map, or the map with that exact name, else the most played map whose name starts with or contains the text. Header: `[ Map Statistics: <map> ]`. Map counters are counted only for human players; most need statistics to be on (the exceptions are marked).

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Played Time:` | Seconds the map ran while statistics were on. | always |
| `Matches:` | Counted matches (see match results). | always |
| `Kills:` | Counted kills on the map. | always |
| `Selfkills:` | Selfkills on the map. | always |
| `Pace: <x> k/min` | Kills x 60 / time. | always |
| `Avg Match:` | Sum of the durations of the matches that reached the time or score limit / the number of those matches; a match left early (see `Aborted`) adds no duration, whether or not it had enough players to count for player statistics. Durations kept from before this counting began are set aside once, so the average starts with the first match measured after that; until then `-`. | always |
| `Quit Rate: <x>%` | Leaves / joins. | always |
| `Leaves:` | Humans who left while the map ran (always counted). | always |
| `Joins:` | Humans who joined while the map ran (always counted; a `/recompile` lets nobody join again, and who is kicked at once by `DuplicateHWID` or `DuplicateIP` counts as no join and no leave). | always |
| `Spec Joins:` | Humans who moved to the spectators during the map. Arriving on the server as a spectator is not counted, and neither are moves made by the balance, `/move`, `/swap` or `/mix`. One switch counts per `[Ranking] TeamSwitchCountSeconds` (5 s); every further switch pushes that window, so going game - spec - game - spec in a loop counts once. | always |
| `Kicks:` | Leaves that the server reported as kicks (always counted). | always |
| `Last Played:` | The last second the map was played with statistics on (before 5.5 it was set when the map was loaded, so old data may still show such a date). | always |
| `Last Loaded:` | The last time the map was started, with or without players. | always |
| `Loads:` | Times the map was started (always counted; a `/recompile` in the middle of the map is none). | always |
| `Aborted:` | Matches that ended before the time or score limit (always counted). | always |
| `Draws:` | Counted team matches that ended in a draw: two teams on the same highest score. A free-for-all draw counts for the players only, not here. | team modes |
| `Votes: <n> (<w> won)` | Map votes started while this map ran, and how many of them changed the map. With `[MapVote] Enabled = 1` (default) these are the library's own map vote (see [Map vote](#map-vote) below): a vote counts here when it starts, and as won when it passes. With `Enabled = 0` a vote counts as won when the map changes to the voted map within 60 s of the vote's start or of its last vote cast (always counted); these are then Soldat's own map votes (the vote menu, `/votemap`), also one another script starts with `Game.StartVoteMap`, which is counted from the first vote cast for it. A vote a script counts entirely on its own (chat commands such as `!v`) is not seen, only the map change it makes. | always |
| `Avg Humans:` | Average number of humans in the game, over the seconds counted in `Time`; `-` before the map has such a second. | always |
| `Close:` | Counted team matches that ended in a draw or with the winner at most 1 point ahead of the next team. | team modes |
| `Comebacks:` | Counted team matches won by a team that was 2 or more points behind the leader at some point. | team modes |
| `First:` | Date the map record was created. | always |
| `Avg Win Score:` | The score of the winner, summed over the matches counted this way (team: the best team's score; free-for-all: the winner's score, only when the match had one) / their count. Scores kept from before this counting began are set aside once, so the average starts with the first match measured after that; until then `-`. | always |
| `Base Gap: <x> m` | Distance between the Alpha and Bravo flag bases. | in CTF and Infiltration once both bases are known, or for a historical map with both bases recorded |
| `Heatmap: !heatmap` | A hint, no statistic. | always |
| `Kills/Match:` | Kills / counted matches. | always |
| `Healing: <hp> HP` / `Healing/Match: <hp> HP` | Health players got back from the map's regenerating polygons (the healing fields of RSCS maps); the same, per counted match. | when the map has healing |
| `Alpha: <n> wins` ... `Delta: <n> wins` | Counted match wins per team (section `Team Breakdown (Alpha / Bravo / Charlie / Delta)`). | when Charlie or Delta have match or round wins |
| `Alpha <n> wins (<x>%) [bar] (<y>%) <m> wins Bravo` | Match wins of Alpha against Bravo (section `Match Win Bias: Alpha [#] vs Bravo [=]`). | otherwise, when Alpha + Bravo wins are above 0 |
| `Alpha share is between <a>% and <b>% (95% confidence, <n> matches)` | Wilson 95% range of Alpha's win share. | same |
| `Alpha <n> rounds (<x>%) [bar] (<y>%) <m> rounds Bravo` | Survival rounds won by Alpha and Bravo (section `Survival Round Balance (Alpha vs Bravo)`). | team modes, when they have rounds and the current map has Survival on or there are more than 5 rounds |
| `Alpha <n> kills (<x>%) [bar] (<y>%) <m> kills Bravo` | Counted kills made by the players of Alpha and of Bravo on the map (section `Kill Balance: Alpha [#] vs Bravo [=]`); with Charlie or Delta kills one row `Alpha: <n> kills` ... `Delta: <n> kills` (section `Kill Balance (Alpha / Bravo / Charlie / Delta)`). Counted in team modes. | team modes, when the teams have kills |
| `Alpha by elimination:` ... `Delta by elimination:` | Survival rounds a team won by wiping out the other teams (section `How the Survival Rounds Ended`), counted where the round wins of the map are counted. | team modes: Alpha and Bravo with Survival on, any team when above 0 |
| `By capture:` | Survival rounds ended by a capture (CTF, INF). | team modes: CTF or INF with Survival on, or when above 0 |
| `Last one standing:` | Free-for-all survival rounds won by the last player standing. | free-for-all with Survival on, or when above 0 |
| `Team rounds:` | In a free-for-all mode: the team rounds of the map (by elimination or capture) together, without the teams. | free-for-all, when above 0 |
| `No survivor:` | Survival rounds without a winner: nobody was left standing (the last ones died together, or a bot won a free-for-all round). | with Survival on, or when above 0 |
| `Cut by map change:` | Survival rounds that were still running when the map changed. | with Survival on, or when above 0 |
| `Over the match (each 10%): <ten numbers>` | Average players on the teams in every tenth of a match, from the start to the end (section `Players on this Map`). The tenth follows from the time played and the time left, so it needs a time limit; seconds without players are not counted. `-` for a tenth without data. | when at least 60 such seconds were counted |
| `Voted in:` | Times a won vote chose this map. | section, shown when there is a curve, a measured map end or a vote |
| `Voted away:` | Votes started on this map that changed the map (the `won` of `Votes`). | same |
| `After the map <x>% stayed (<n> ends)` | Of the players on the teams when a match on this map ended (with statistics on), the share still on the server 120 s into the next map; a player who left and came back in between did not stay. `After the map: not measured yet` without data. | same |
| `Caps:` / `Returns:` / `Grabs:` | Flag captures, returns and grabs on the map (section `Objective Telemetry`). | in objective modes, or when the map has captures, returns or grabs |
| `Drops: <n> (<m> thr)` | Flags dropped and thrown. | same |
| `Fastest Cap: <x>s (by <name>) \| Avg Cap: <y>s` | Fastest capture on the map, timed from the moment the flag left its base (0.5 s or more, as `Fastest Cap` in `!otherstats`), and who made it; average over all timed captures. | same, when a fastest capture exists |
| `Longest Hit: <x>m` / `Avg Hit Dist: <x>m` | The longest hit on an enemy made on this map and the average distance of the hits here, measured as in `!otherstats`: from where the bullet was made to where it hit (section `Range on this Map`; `[Bridges] MemoryReads`, 5.6; `-` = none). How far the fights of a map go: on a big map the hits come from farther away. | when hits or kills were measured here |
| `Avg Hit Air: <x>s` / `Avg Kill Air: <x>s` | How long the bullets of those hits, and the lethal ones, flew on average (not flames, nor hand or cluster grenades: their time is a fuse). | same |
| `From <n> hits and <k> kills measured here since 5.6. ...` | How many hits and kills with a known flight the averages are made of. | same |
| `Deadliest: <weapon> (<n> kills)` | Weapon with the most counted kills on the map (section `Arsenal on this Map`). | when any weapon has kills or picks |
| `Top primary: <weapon> (<x>%)` | Primary weapon held most often at spawn on the map, and its share of the primary picks there. | same |
| `Alpha picks: <weapon> (<x>%)` / `Bravo picks: <weapon> (<x>%)` | The primary weapon Alpha players, and Bravo players, took most often at spawn on this map. | when a team has picks |
| `Top secondary: <weapon> (<x>%)` | The same for the secondaries (Socom, knife, chainsaw, LAW), which every player spawns with as well. | when any weapon has kills or picks |
| `[Kills]` | Top 3 players online by counted kills in this match (since the map started; section `Match Leaders (players on the server now)`). | only for the map that is running |
| `[Points]` | Top 3 by points change in this match (since the map started, or since they joined later). | same |
| `[Rounds]` | Top 3 by Survival rounds won in this match. | same, when the current map has Survival on |
| `[Caps]` | Top 3 by captures in this match. | same, in objective modes without Survival |

### !bal and /balinfo

`!bal` (`!teams`, or a chat line that is only `bal`), team modes only. Header `Team Balance`. On a climb server (whatever `[Climb] CountCombatStats` says) `!bal`, `!teams`, `/bal`, `/mix`, `/swap` and `/balinfo` answer one line in the warning colour instead: `No team balance on a climb server: nobody is moved to even out the teams.` (`/bal`, `/mix` and `/swap` with `[Balance] ` before it, as their other answers).

| Output | What it means |
| :--- | :--- |
| `<Team> <n> players [(<b> bots)] avg <s> power <p> chance <c>% score <x>` | One line per team: players, their average strength, the team's power (sum of the players' powers), its chance to win and its score. |
| `Status: ...` | What the balance does: `even`, `close enough`, `<Team> is stronger (x%)` with the seconds until a change or why none comes (the map is about to end, the match is decided, enough moves on this map, a move was made a moment ago, no change would help now), `the numbers differ by n` with the grace time and, after it, `nobody can be moved: <name> (<why>), ...` when nobody of the bigger team may go, a request for a volunteer, `waiting for n players`, `paused by an admin`, `the team balance is off`. |
| `Next: <name> to <team> after the next death (at most <time>)` | A planned change. ` now` instead when the move is on its way or its time is up; `(carries a flag)` when it waits for the death of a flag carrier; `(dropped after <time>)` in survival for a change that may still be dropped (a count fix and a swap under way never are). |
| `the balance moves you to <team> at your next death (at most <time>)` | The viewer is part of the planned change (` now` when the move is on its way). |
| `You: strength <s> = rating <r> (<g> games, counted as <e>) + form <f> x <w>` | The viewer's strength: the rating of the mode family, the value after the pull towards the median, the form on this map and its weight (`Method = blend`; `global` and `map` show only their part). A spectator sees how to join. |
| `the balance does not move you now: <why>` | carries a flag, excluded, being moved: the balance never moves the viewer then. |
| `you move only if nobody else can even the numbers: <why>` | carries the team (best form of the team), moved recently: protected for the chances, but uneven numbers move such a player when no free player can go. |
| `Switch: ...` | Only when `!switch` would take the viewer, with the same checks: `<Team> has <n> players, <Team> <m>: !switch moves you to <Team>`, `<Team> is stronger (x%): !switch moves you to <Team>`, or `!switch moves you to <Team>`. In survival, while the viewer is still alive, the line ends with `once you are dead`. |
| `you count as away (x% of your power) until you move` | No movement for `AfkSeconds`. |
| `Method: <method>, rating <skill>` | The settings `Method` and `Skill`. |

`/balinfo` (admins): the settings in use (`(tuned)` when `AutoTune` uses the fitted `SizeImpact` and `SkillPerDouble`), the state (running, paused, off or waiting for a team match; moves on this map; the last move; the median, the bot strength and the imbalance in points next to the one the balance acts above), the status, one line per player (slot, name, team, strength, rating, games, form, power and a note: `top` = best form of its team, `flag`, `moved` = moved recently, `moving`, `excluded`, `bot`, `away`), the team lines, the predictions (see [Team balance](#team-balance)), the best fit, the side factor of the map and the last ten decisions (the kind of a move in brackets: balance, volunteer, admin, join, join review, map start).

### !heatmap

`!heatmap [map]` (`!heat`). Header: `[ Where people die: <map> ]`.

- Every counted kill adds a kill at the killer's position and a death at the victim's position, in cells of 64 x 64 px (at most 4096 cells per map).
- The picture has 60 x 16 characters. Each character sums the kills and deaths of the cells that fall on it; `. : + * # @` go from few to many, relative to the busiest character.
- `A` and `B` mark the Alpha and Bravo flag bases when known (CTF and INF).
- A warning is printed when the map has fewer than 10 kills and deaths.
- `Hot spot 1..3: <upper|central|lower> <left|middle|right> part of the map - <k> kills made there, <d> deaths`: the three busiest single cells.
- `Nobody has died on <map> yet.` when the map has no cells.

On the website (7.15.0) the map page draws the same cells over the picture of the map: kills and deaths on one scale, so the two pictures compare, the eight busiest squares numbered, and under them a table of those squares (kills, deaths, their shares) with the totals.

### !topmaps and !topmapsby

`!topmapsby help` suggests metrics for the current game mode. Use `!topmapsby help all` to see every historical map metric.

`!topmaps [pg]` (`!topmapsp <pg>`): header `Top Maps [Page p/P] (Total: N)`, 10 per page, sorted by `Time` (ties: matches). `!topmaps <map>` and `!topmapsi <pos>` show the part around a map, marked ` <*>`. The running map is marked ` <actual>`.

| Column | What it means |
| :--- | :--- |
| `#` | Place by played time. |
| `Map Name` | Map name. |
| `Played Time` | Seconds the map ran while statistics were on. |
| `Matches` | Counted matches. |
| `Kills` | Counted kills. |
| `Selfs` | Selfkills (when the current mode is DM, PM or RM). |
| `Flags` | Flag captures (when the current mode is a team mode). |

`!topmapsby <metrics> [pg]`: header `Top Maps by <metrics> [Page p/P]`, 10 per page, up to 5 [map metrics](#map-metrics-topmapsby), ties by played time. With one metric the columns are `#`, `Map Name`, the metric, `Kills`, `Matches`, `Playtime` (a column equal to the metric is left out). A date metric alone (`lastplayed`, `lastloaded`) shows the hour as well, `never` for a map without one.

On a Climb server `!topmaps` and `!topmapsby` list the climb maps (`#`, `Map`, `Finishes`, `PURE WR`, `SAVE WR`, `COOP WR`): header `Top Climb Maps - <order> [Page p/P]` with the order in words - `most finishes first` (`!topmaps`, `capsdesc`), `fewest finishes first` (`capsasc`), `fastest PURE WR first` (`timeasc`, `pureasc`), `slowest SAVE WR first` (`savedesc`) and so on.

`!mytimes recent [save|coop]` (Climb, 7.15.0) says `<MODE> <map> | last <n> | median <t> | best of them <t>` for the newest 10 approved finishes of the player on the route of now (a run of another known route is left out; a COOP run counts for each of its squad; ties of date: the higher run number first), and with 20 ` | the 10 before <+/-t>` (the median of the 10 before minus this one: + means the 10 before were slower). Until then a hint says when the comparison comes. The website shows the median of the newest 10 approved finishes of the mode (every route) as the typical time next to the best (own times of a map, the runs of a player).

A run that beats the player's best (7.15.0) keeps for good the run and the time it beat (`prev_run`, `prev_best`) and the splits of that run (`prev_splits`): the run's page shows the gain on each part. A map without checkpoints is cut into five parts of the way: the time the run first got 20, 40, 60, 80% of the way from its start to its finish in a straight line (`auto_splits`, from the frames of the run; none when the way is under 100 px). A later best does not change what an earlier one keeps.

### !showtele and !tplist

`!mapinfo attempts [map]` (Climb, 7.14.0) says `Climb attempts: <map>` with `Attempts <a> | finishes <f> | restarts (R) <r>`, what makes an attempt (`An attempt: after <s> s` and `or <d> px from the start` with `[Climb] AttemptMinDistance`, `at most <n> a minute` or `no limit a minute`, `a finish always counts`) and `A quick R adds a restart, not an attempt.` `!routeinfo` names the checkpoints and the tele set of the map now (`<map>: <n> checkpoint(s) | tele set #<id> (<state>)` or `no tele set`) and whether the player's best time (PURE, else SAVE) was made on them: `same route - the times compare` or `had other <checkpoints, tele set or both> - compare with care`. A run belongs to the tele set the map had when it started. `!coopme <run> <run>` puts the player's part of two approved COOP runs of one map side by side: share, time with the flag, passes and time. `!session rate` (not on a climb server) divides the balance of this visit by its hours: points, kills, deaths, rounds won. `/climb_pending age` counts the waiting runs up to 24 hours and older, names the oldest and how many have a replay file. `/zs_perf delta` gives the last minute of the engine (one sample a second): events, the average time of one, dropped events, deferred polls. `/zs_backups plan` says when the next automatic backup is due and which rules keep them. `/zs_fightbudget` sets the fight log against both limits (size from 70% of `[FightLog] MaxSizeMB`, age from `KeepDays`), names the one that trims first and whether trimming works.

`!tplist` (Climb, 7.13.0) starts with `Tele on <map>, set #<n>: <t> tunnels, <p> pads. K = <key>, F = with the flag only, N = without the flag only, x = speed multiplier`, then the tunnels four cells a line (at most 160 characters): `A:IN` and `A:OUT` with X and Y (the middle of the entry, the exit; a two-way tunnel has `B1` and `B2`), and the marks `K` (set off by the key), `F` or `N` and `x<k>` (a speed multiplier other than 1). Then `Pads: angle (0 = right, 90 = up), power in px/tick or x = multiplier along the angle` and the pads: the name, X and Y of the middle, the angle, the power or `x<k>`, the marks. A boost zone (7.16.0) has `B` in place of the angle and `x<k>` or `x<across>/<up and down>`; the line of the pads then ends with `, B = boost: the whole speed times x (across/up and down)`. A part that works one way only (7.17.0) adds `<` or `>` (across) and `^` or `v` (up and down) to the `B`, as in `B^` or `B<v`; the line then ends with `, B = boost: speed times x (across/up+down; < > ^ v = that way only)` instead. Without objects: `No tele objects on this map.`

`!showtele` answers `The tele objects of <map> for 30 s (!tplist: their places); !showtele again hides them.` and writes each point in the world in the colour of its object - a dot and small words beside it, on two of the layers `TeleTextLayer`.. `TeleTextLayer + TeleTextLayers - 1` (78 points with the default 156 layers); when a map has more points it shows the nearest ones and adds `Showing <n> of <m> points (nearest).` Where the server cannot read the players' movement (`[Bridges] MemoryReads = 0`, an unknown server program) the objects do nothing, and both commands say so.

### Per-map views

What every player did on every map (`[Matrix]`): one record per account and map, made at the first event counted for the account on the map (humans only, while statistics are on, with `[Matrix] Enabled = 1`). A record keeps what `!mapplayerstats` and the others show below; the lists inside it (weapons, rivals, weapon matchups, heat cells) hold only what happened. The records exist since 5.5.

**Old per-map data.** The daily work at `[Inactivity] BalanceHour` deletes the records of an account not seen for `[Matrix] MatrixPruneDays` (90) days (its last join or leave, `Last Seen` of `!status`; 0 = never), with everything they hold: its counters on every map, its weapons there, its rivals (player against player, with the points and the damage both ways), its weapon matchups and its heat cells. With `[Matrix] MatrixMapPruneDays` above 0 (5.7; 0 = never, the default) the daily work also deletes, of every account, the record of a map the account has not played on for that many days, and of the records that stay the rival entries of opponents not fought for that many days (an entry without a date stays). The line of the daily balance on the console and in `balance.log` then ends in `; <n> player-on-map records not played for <d> days removed ([Matrix] MatrixPruneDays)`, `<n>` counting the records of both kinds and `<d>` being `MatrixPruneDays`. What stays: the account's own statistics, the maps' own counters and weapon matchups, and the rival entries the other players keep about the account, which go on showing its name. An account deleted altogether (`/removeolderthan`) takes the entries that name it along; the entries of an account merged into another (`/zs_merge`) name the other one. The views say how far back they reach: `Per-map data: counted since 5.5 while the statistics count; deleted after <n> days without play.`

A view without a record says `No per-map data yet for <name> on <map>.`; with `[Matrix] Enabled = 0` the views say `Per-map player data is not recorded on this server ([Matrix] Enabled = 0).`, and a record made before is shown with `Not recorded any more ([Matrix] Enabled = 0): this was recorded before.` A rival this server has no account of is shown by its number (`#<id>`, in lists `#<id> (gone)`).

The words of a per-map command, in this order: the map, when the first word names a map of the statistics - its exact name, else the closest name as the map vote finds it (the whole name, its beginning, the beginning of a word, any part; the shorter first) -, unless it is a number, a sort flag of the command, the start of a weapon's name (the commands that take a weapon) or exactly the name of a player on the server and of no map; then the weapon; then the sort flags; then the page number; then the player - or, in the `i` form of a command, the position in the points ranking (the last number). A text without a map is the map being played, one without a player the caller: `!mapplayerstats ctf_ash Alice`, `!mapplayerstats ash`, `!mapplayerstats Alice`, `!mapplayerstats`, `!mapplayerrivals ctf_ash 2 Alice` (page 2), `!mapplayerrivals lost Alice`, `!mapplayerrivalsi ctf_ash 2 3` (page 2 of the third place). The lists keep the order of before as well: a number after the player is the page (`!rivals Alice 2`). A word that is neither a map nor a player gets `Player not found.` and `"<word>" is no map of the statistics either (!topmaps lists them).`; an `i` form with words that are no position gets its usage (`Usage: !rivalsi [flag] [pg] <n>  (n = a position of the points ranking)`). A player whose nick is a number or a sort flag is found by his `#id`.

**Sort flags.** Each list takes the flags of its kind; the last one given counts, `asc` turns the order round, and the title says the order (`Rivals of Alice, all maps, by points lost (asc) [Page 1/2] (23)`). `<command> help` lists them. A value that means nothing for a row (the accuracy of a knife) comes last either way.

| Lists | Flags (the first is the default) |
| :--- | :--- |
| `!rivals`, `!mapplayerrivals`, the maps of `!versus` | `fights` (kills both ways), `kills` (the player killed the rival), `deaths` (the rival killed the player), `kd`, `delta` (points won - lost, the best first), `won` (on whom the player gains the most), `lost` (who takes the most points from the player), `dmg` (dealt to the rival), `dmgin` (taken from the rival), `last` (the newest fight first) |
| `!maprivals` | `fights` (kills both ways), `dmg` (damage both ways), `points` (points won both ways), `delta` (the most one-sided in points first), `last` |
| `!playermatchup`, `!mapplayermatchup`, `!mapmatchup` | `duels` (won and lost), `wins`, `losses`, `rate` (the share of the duels won); `!mapmatchup` without a weapon lists pairs of weapons, and its `wins`, `losses` and `rate` are the first weapon's |
| `!playermaps` | `time` (played), `kills`, `deaths`, `kd`, `points` (won - lost on the map), `wins` (matches won), `last` (the newest game first) |
| `!mapweapstats` | `kills` (on the map, all time), `picks`, `shots`, `hits`, `acc`, `hs` (the share of headshots), `dmg`, `time`, `players`, `hitdist` (the hits' average distance), `longesthit`, `hitair`, `killair` (how long the bullets of the hits and of the kills flew; these four since 5.6) |

**Points won and lost against a rival.** Every rival entry keeps `PointsWon`, the points the account won from him, and `PointsLost`, the points it lost to him, counted on the map where they moved: a kill adds to the killer's entry of the victim what the kill paid him and to the victim's entry of the killer what it cost the victim - as the points really moved, after the inactive-victim rule of `[AntiFarm]` and `[Ranking] MinimumPoints` (a victim at the floor loses less than his killer wins). With `[Ranking] SelfkillMode = zerosum` a selfkill under an enemy's fire moves its points the same way (the enemy's entry wins, the selfkiller's loses), with no kill or death. The penalties of teamkills and selfkills (they go to nobody), the capture pool of Capture the Flag (the enemy team pays the capping team) and the daily balance of `[Inactivity]` are no rival's points. `Pts Delta` is `Pts Won` less `Pts Lost`; over all maps the maps are added up. An account merged into another brings its points along, and with `[MySQL] Engine = mysql` the servers add them up like the kills.

| Command | What it shows |
| :--- | :--- |
| `!mapplayerstats [map] [p]`, `!mapplayerstatsi [map] <pos>` | `[ Map Stats: <name> on <map> ]`: the rows of `!stats` in their places, with what the record of the map has. Where `!stats` has the rank, the points and the rating: `Map Points` (won minus lost on the map), `Played` and `Kills/h`; then kills, deaths, K/D; `Best Streak`, `Avg Life` (the time alive on the map / its ended lives), `Dmg Ratio`; `Dealt` and `Taken` as kills and deaths (when any), with `TK Dmg` (team modes with friendly fire or such damage) or `Assists` (free-for-all); `Healed`, `Regen`, `Heal Kits` (when any); `Dmg/min alive`, `Kills/min alive`, `Longest Life`; `Longest`, `Barrett`, `Avg Dist` (when the longest kill is above 0); `Accuracy`, `Hits`, `Headshots`; `Matches: <n> (<w>W / <l>L)`, `Win%` and `Draws` (team modes, or above 0); `Rounds`, `Round Win%` and `Round First Bloods` with Survival on or when the record has rounds; the capture row in CTF and INF, or `HTF Points`, `HTF Hold` and `HTF Team` in HTF. Other maps use their recorded counters; the team row of `!stats` in team modes (`Teamkills`, `TK Deaths` and `Assists` with friendly fire or teamkills, else `Assists`, `First Blood` and `Clutches` with Survival on or `First Dmg`); the knife row and the Rambo row as in `!stats`; where `!stats` has the season: `First Bloods` (outside that team row), `Round First Bloods` (when there is no rounds row), `Last Stands` (Survival, or above 0), `Teamkills` (outside team modes, when above 0) and `Selfkills`; `First Played` and `Last Played`. |
| `!mapplayerotherstats [map] [p]`, `!mapplayerotherstatsi [map] <pos>` | `[ Map Telemetry: <name> on <map> ]`: the sections of `!otherstats` in their order, with what the record of the map has. `Damage & Healing`: the damage dealt and taken and their ratio; `Healed`, `Regen`, `Heal Kits` and the kits picked up by kind (all also at 0); `TK Dmg Out`, `TK Dmg In`, `TK Kills/Deaths` (when the record has friendly damage or teamkills); `Dmg/Kill`, `Dmg/Death`. `Rivals on this Map`: `Fav Victims` (the most kills of them), `Top Nemeses` (the most deaths by them), `Pts Won From` (the most points won from them), `Pts Lost To` (the most points lost to them), three each, and `Players fought here`. `Hitzones, Aim & Distance`: the zones, `Longest Kill`, `Longest Barrett`, `Avg Kill Dist`, `Longest Hit`, `Avg Hit Dist`, `Avg Hit Air` and `Avg Kill Air` (when counted), `100m+ Kills`, `Barrett Long`, `Unclear Zone`, accuracy and hits, `Collaterals` (when any) and `Accuracy by stance` (when such shots were counted). `Timing, Movement & Positioning` as in `!otherstats` (the spawn kills and deaths not with Survival on, unless above 0). `Feats & Streaks`: the cells of `Combat Feats & Streaks`, in the same modes (`Best Streak` for `Max Streak`), then `Under Fire: <n> (<x>%)` - the selfkills within `AssistSeconds` of an enemy's hit and their share of the selfkills, when there are any -, `Map Points`, and `Back Kills` and `Back Deaths` when either is above 0. `Flags on this Map`: the rows of `CTF & Objective Telemetry` (objective modes, or flag counters). `Matches & Rounds` (`Matches` without rounds): wins, losses, `Win Rate` (with the draws in team modes or when above 0), the rounds (Survival, or rounds), `Adv Won`, the results on `Alpha` and `Bravo` (when any) and `Left Lost Matches` (team modes, or above 0). `Multi-Kill Medals` (Double to Stop It), `Melee, Explosives & Heavy Arsenal` and `Teamplay & Friendly Incidents` (team modes with friendly fire, or such counters) as in `!otherstats`. `Time on this Map`: `Played`, `Matches Played`, `Kills/h`, `First Played`, `Last Played`, `Dmg/min`. `Weapons on this Map`: `Most Kills`, `Most Held`, `Weapons Used`. |
| `!mapplayerweapstats [map] [p]`, `!mapplayerweapstatsi [map] <pos>` (`!mapplayerwepstats`, `!mapplayerwepstatsi`) | `Map Weapons: <name> on <map>`: the table of `!allweapons` with the weapons of the record only; `Share` (in place of `DmgR`, which a record does not keep) is the weapon's share of the kills on the map. Below it the damage rows of `!wep` for the map, then the range of the weapons there (section `Range: hits measured from where the bullet was made (since 5.6)`): `LongHit`, `HitDist`, `HitAir`, `KillAir` and the hits `Measured`, for each weapon with measured hits or kills (`-` where nothing was measured: the air time of a flame or a grenade). |
| `!mapplayerrivals [map] [flag] [pg] [p]`, `!mapplayerrivalsi [map] [flag] [pg] <pos>` | `Rivals of <name> on <map>, by <order> [Page p/P] (<n>)`: every opponent of the record, the most fights (kills plus deaths between the two) first, of equal ones the latest fight: `Kills` (the account killed him), `Deaths` (he killed the account), `K/D`, `Pts Won`, `Pts Lost`, `Pts Delta` (signed), `Dmg Out`, `Dmg In`, `Last Fight`. |
| `!mapplayermatchup [map] [flag] [pg] [p]`, `!mapplayermatchupi [map] [flag] [pg] <pos>` (also `!mapplayermatrix`, `!mapplayermatrixi`) | `Weapon Matchups of <name> on <map>, by <order>`: every pair of the account's weapon and the weapon the other player held, the most duels first: `Duels`, `Won` (the account killed him), `Lost` (he killed the account) and `Edge` as `Matchup Edge` of `!matchup <weapon>`. |
| `!playerheatmap [map] [p]`, `!playerheatmapi [map] <pos>` | `[ Where <name> kills and dies: <map> ]`: the picture of `!heatmap` with the account's own kills and deaths, drawn in the frame of the map's own heatmap, the kills and deaths with the number of cells they fell in, and the three busiest cells. Needs `[Matrix] PlayerHeatmap = 1`. |
| `!playermaps [flag] [pg] [p]`, `!playermapsi [flag] [pg] <pos>` | `Maps of <name>, by <order> [Page p/P] (<n> maps)`: every map of the account, the one played longest first: `Time`, `Kills`, `Deaths`, `K/D`, `Won/Lost` (matches), `Points` (won minus lost there), `Last Played`; the map being played marked ` <actual>`; the last row adds up every map. |
| `!rivals [flag] [pg] [p]`, `!rivalsi [flag] [pg] <pos>` | `Rivals of <name>, all maps, by <order>`: the table of `!mapplayerrivals` with every map of the account added up. |
| `!versus [flag] [pg] <p> [p2]`, `!versusi [flag] <pos> [pos2]` | `[ <p> vs <p2> - head to head ]` (p2 is the caller when left out; a text that is exactly the name of a player on the server or of an account is one player, else the first word is p and the rest p2; `!versusi` with three numbers: page, pos, pos2): the kills and damage of each against the other over all maps, the K/D, the maps, the points p won from p2 and lost to him with their difference, the last fight and who is ahead, then one line per map (`Per map by <order> - the numbers of <p> first`), the most fights first, in the columns of `!rivals`. Each side keeps its own entry of the other; of a map the larger count of kills and damage of the two is taken (one side may have dropped the other for `MaxRivals`), and p's points come from his own entry (from p2's, turned round, when p has none there). |
| `!playermatchup [weapon] [flag] [pg] [p]`, `!playermatchupi [weapon] [flag] [pg] <pos>` (also `!playermatrix`, `!playermatrixi`) | The table of `!mapplayermatchup` over all maps; with a weapon - its exact name first in the text, or as before the end of the text (see `!wep` for the names; a single word that is exactly the name of a player on the server is the player) - that weapon of the account against every weapon it met, also the same one, in the columns of `!matchup <weapon>`. |
| `!maprivals [map] [flag] [pg]` | `Rivalries on <map>, by <order> [Page p/P] (<n> pairs)`: the pairs of players of the map with the most fights: `Kills` and `Damage` of the first player - of the second, `Points` (won - lost by the first player), `Pts Delta` (their difference), the day of the last fight. When one side has no entry of the other any more (`MaxRivals`, a prune), its points are the other side's turned round. After the map the flags and the page may come in any order. A heavy list: it goes through every record of the map. |
| `!mapmatchup [map] [weapon] [flag] [pg]` (also `!mapmatrix`) | The weapon duels of the map (all time, never pruned) in the tables of `!matchup` and `!matchup <weapon>`: `Weapon Matchups on <map>: Top Rivalries, by <order>` or `Matchups: <weapon> on <map>, by <order>`. A text that is exactly a weapon's name is the weapon on the map being played, unless a map is called so; a weapon may also come before the map, or be a part or a typo of a name. A number is the page. |
| `!mapweapstats [map] [flag] [pg]` (also `!mapweapsstats`, `!mapwepstats`, `!mapwepsstats`) | `Weapons on <map>, by <order> [Page p/P] (<n>)`: every weapon used on the map in the columns of `!serverweapons`: `Kills` (the map's own count, all time), `Share` (of those kills), `Pick%` (the share of the picks of its group on the map: the primaries, or the secondaries), then from the players' records of the map `Shots`, `Hits`, `Acc%`, `HS%`, `DmgOut`, `Players` (who used it there) and `Time`; `Map totals` below: the kills, the deadliest weapon, the players with a record there, the most picked primary and secondary, the damage and the map's own `Avg Hit Dist` (5.6); then the range of the weapons of the page in their order, from the players' records (`LongHit`, `HitDist`, `HitAir`, `KillAir`, `Measured`, as in `!mapplayerweapstats`). A heavy list. |
| `!mapwep <weapon> [map]` (also `!mapweapon`, `!mapweap`) | `Weapon: <weapon> on <map>`: the map's own kills with it and their share, its picks and their share of its group (by team in team modes), the weapon that killed it most there and the one it killed most (`Nemesis`, `Top Victim`, from the duels of the map); then what the players' records of the map hold of it (kills, deaths by it, players, damage, per kill and per hit, shots, hits, time, headshots, hits per kill, and since 5.6 `Longest Hit`, `Avg Hit Dist`, `Avg Hit Air` and `Avg Kill Air` as in `!wep`) and `Best players with the <weapon> here`: the five with the most kills with it (then the most damage): `Kills`, `Deaths`, `K/D`, `Acc%`, `HS%`, `Damage`, `Time`. The weapon is the start of the text (a number or a name, a part or a typo of one), the rest the map. A heavy list; `!mapwep help` lists the weapons. |

What belongs to the account as a whole is in no record of a map: the rank, the Rating, the ratings and the league, the tier, the season, the achievements and badges, the game modes, the protection days, the spectator time, the balance moves, the streak levels, the Mercy and Cheater medals and the Pointmatch bonus of `!spree`, and of `!rambo` all but the bow kills, the Rambo kills and the time with a bow.

The kills and picks of a map in `!mapweapstats` and `!mapwep` are the map's own counters since it was first played (with `SharedMaps` those of every server of the database, as in `!mapstats`); everything else there comes from the players' records of the map, since 5.5 and for the last `MatrixPruneDays` days of play of each account.

Every list has pages of `[Ranking] TopDisplayLinesCount` (15) rows: `/zs_next`, `/zs_prev`, `/zs_page <n>`, `/zs_first` and `/zs_end` go on with it in the order it was opened with; the lists also take the page as a number (before the player, or after it as before).

### !server

`!server` (`!serverstats`). Header: `Server Statistics & Activity Analytics`. Totals are sums over all accounts.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `Today:` | Accounts last seen today (section `Server Visitors & Retention`). | always |
| `Yesterday:` | Accounts counted as unique players in the daily record of yesterday (a player seen yesterday who is back again today still counts here: this is yesterday's own record, not a live query). | always |
| `7 Days:` / `14 Days:` / `30 Days:` / `90 Days:` / `365 Days:` | Accounts last seen within that many days. | always |
| `All-Time:` | Number of accounts. | always |
| `Visits: <n> sessions` | Sum of visits in the name history of every account (at least 1 per account). A join is a new visit when the previous session ended at least `[Mechanics] VisitCooldownMinutes` (15) ago. | always |
| `Returning (14d):` | Accounts seen within 14 days that have more than one visit, as a share of accounts seen within 14 days. | always |
| `Online:` | Humans on the server now, spectators included. | always |
| `New players (7d):` | Accounts created on one of the last 7 days that played a counted second on the day they were created. | always |
| `Came back: <x>% of the <n> accounts new since <date> played on 2+ days, <y>% on 7+` | Of the accounts created since the daily record began (the date named), the share with at least 2, and with at least 7, days played. | when at least one account was created since that date |
| `Peak Record: <n> players (held for <time> on <date>)` | Most humans online at once (spectators included); how long the count stayed at that record after it was set (until it first dropped, measured only while the server kept running); when it was set. `Peak Record: None` without data. | always |
| `Today` / `7 Days` / `14 Days` / `30 Days` bars | The visitor counts above as bars 60 characters wide, relative to the 30-day count (section `Player Activity (30-Day Benchmark & 24h Peak)`). | always |
| `24h Peak [<24 chars>] Peak: <hh>:00-<hh>:00 (<time>)` | Player seconds per hour of the day (all days), one character per hour: `.` up to 5%, `_` 25%, `-` 50%, `=` 75%, `+` 90%, `#` above, of the busiest hour; the busiest hour and its player time. Counted each second while statistics are on: humans in the game added up. `24h Peak: None` without data. | always |
| `Busiest hour of the week: <day> <hh>:00-<hh>:00 (whole week: !activity)` | Busiest weekday-hour cell (see `!activity`). | when weekday data exists |
| `Matches played:` | Counted matches on the server. | same line |
| `Recent Visitors:` | The three accounts seen most recently, with `<n>m ago`, `<n>h ago`, `yesterday` or `<n>d ago`. | always |
| `Kills:` / `Deaths:` / `Suicides:` | Counted kills, counted deaths, selfkills (section `Server Combat & Damage Telemetry`). | always |
| `Combat Dmg: <x> (~<y> kills)` | Damage dealt in enemy hits; y = damage / full health of the current mode. | always |
| `Assists:` / `Flag Caps:` | Assists and flag captures. | assists always, captures in CTF and INF or shared server totals with recorded captures |
| `HTF Points:` | Total points earned by flag carriers. | HTF |
| `Shots:` / `Hits: <n> (<x>%)` | Shots and enemy hits of accuracy weapons. | always |
| `Avg Dmg/Hit: <x> HP` | Damage of all weapons / enemy hits of all weapons (explosions, flames and melee included on both sides). | always |
| `Pace: <x> kills/h` | Kills x 3600 / total play time. | always |
| `Playtime:` | Sum of the play time of all accounts. | always |
| `FF Index: <x>% (TK: <n>)` | Teamkills / (kills + teamkills). | third cell when friendly fire is on |
| `Kills/Match: <x>` | Counted kills / counted matches. | third cell otherwise |
| `Head:` / `Body:` / `Legs:` `<n> (<x>%)` | Hits by zone and their share of hits. | always |
| `Top Gun (Kills): <weapon> (<n>)` | Weapon with the most kills (section `Server Hall of Fame & Weapon Mastery`). | always |
| `Top Gun (Damage): <weapon> (<dmg>)` | Weapon with the most damage dealt. | always |
| `Longest Kill: <x>m by <name>` | Longest kill of any account (`None` if none). | always |
| `Top Streak: <n> kills by <name>` | Best kill streak of any account (`None` if none). | always |
| `#1 Ranked Player: <name> (<p> pts, Rating: <x>)` | First place of the points ranking. | when the ranking is not empty |
| `MVP Today: <name> (<+n> pts)` | Account with the largest points change today among accounts with a kill or death today (`None` if none). | always |

### !activity

Header: `Server Activity: Week by Hour`. The data is the same player-second counter as the 24h line of `!server`, split by weekday and hour of the server clock, for all time.

| Label as shown | What it means |
| :--- | :--- |
| Rows `Mon` ... `Sun` | One row per weekday, Monday first. |
| Columns `00` ... `23` | Hour of the day. A cell shows `..`, `::`, `++`, `**`, `##` or `@@` (6 levels relative to the busiest cell of the week); blank = nobody played. |
| `Day%` | The weekday's share of all counted play time. |
| `Most players:` | The three busiest weekday hours. |
| `Busiest day: <day> (<x>% of all play time)` | Weekday with the most play time. |
| `Total play time:` | Sum of all cells (player seconds). |

`No activity recorded yet - it is counted while enough players are on the server.` when there is no data.

A Climb server counts the activity too (since 7.9.0, also with `[Climb] CountCombatStats = 0`), while at least `MinHumansForStats` humans (and at least one) play. The record of the day (the table "The last days" of the website) counts the same seconds as its play time and the same players as its players: an account once a day, as new when it was made that day.

### HUD and messages

The HUD line is sent by `RefreshHud` once per second for every human when the text changed, and otherwise every `[HUD] RefreshSeconds` (3). A note stays on it for `[HUD] EventSeconds` (2) from the second it first shows.

| Output | What it means | When it is shown |
| :--- | :--- | :--- |
| `Rank: <r>/<N>  Points: <p>` | Position in the points ranking (0 when hidden) / accounts in it; current points. Event notes follow on the same line, each for `EventSeconds` (at most 4: a new note pushes out the oldest one that was on the line already, a points note first, else the oldest points note not shown yet). | when `[HUD] Enabled` is on, the account has `!hud` switched on and the player is not a spectator. New accounts start with the HUD off (on with `[HUD] DefaultOn = 1`). |
| `Not logged in - stats are not saved` | The account is password protected and the player is not logged in. | instead of the rank line |
| `+<n> pts`, `+<n> pts (inactive victim)`, `-<n> pts` | Points of a counted kill for killer and victim; a kill or a capture that pays 0 points gives no note. | notes |
| `-<n> pts selfkill`, `-<n> pts selfkill under fire`, `+<n> pts (selfkill of <name>)` | Selfkill points. | notes |
| `-<n> pts teamkill`, `Teamkill - no points` | Teamkill. | notes |
| `+<n> pts capture`, `+<n> pts team capture`, `-<n> pts enemy capture` | Capture points (CTF pool or fallback). | notes |
| `KILLING SPREE!`, `RAMPAGE!`, `DOMINATING!`, `UNSTOPPABLE!`, `GODLIKE!` | Streak of 5, 10, 15, 20, 25. | notes |
| `Double kill!`, `Triple kill!`, `Multi kill!` | Multi-kill levels 2-4 (higher levels have no note). | notes |
| `FIRST BLOOD!` (the first kill of a match; a `/recompile` in the middle of the map does not give a second one), `ROUND FIRST BLOOD` (Survival: the first kill of a round after the first one), `Long shot: <n> m`, `Shut down <name>'s spree`, `Dominating <name>`, `<name> is dominating you`, `Domination ended!`, `Revenge!`, `Flag carrier down`, `Finisher`, `Assist`, `Savior`, `Avenger` | The feat was counted. | notes |
| `Flag juggle`, `Held the flag under fire`, `Last man standing!`, `Last stand vs <n>`, `Clutch won!` | The feat was counted. | notes |
| `Welcome <name>! Rank <r>/<N>, <p> points.` | Welcome after joining (to the player, or to everybody with `WelcomeBroadcast`). | `[Messages] WelcomeEnabled`, not for spectators or players not logged in |
| `Welcome <name>! Climb PURE: #<r>, <p> points.` (`unranked` without points) / `Welcome <name>! Reach the flag at the end of the map. R = start again.` | The welcome of a climb server: the place on `!climbtop`, or what to do for an account that has not finished a map yet (the others read its place with `WelcomeBroadcast`). | as above |
| `Your game had to fetch this map, so it reconnected.`, `Starter maps in one ZIP: <address>` | To a player who dropped out within 25 seconds after a map change and is back within 2 minutes, after the welcome, once until the server or the script (`/recompile`) starts again. | the second line with `[Messages] StarterMapsUrl` |
| `Statistics, records, replays and messages: <address>` | The website after joining, to the player: `SiteWelcomeText` with `{url}` replaced by `WebsiteUrl` (a text with `{url}` and no address gives no line). | `[Messages] SiteWelcome` |
| `You have <n> new messages on the website from <A> and <B>. Read them: <address>`, `New message on the website from <A> (<n> unread). Read it: <address>` | New private messages of the website, after the welcome and when one comes (checked every 20 s), also the answer of `!checkmessages`; names that do not fit the line become `and <n> others`. | `[Messages] MessageNotices` and the player's own choice in its privacy on the website; needs MySQL |
| `<name> unlocked "<achievement>"` / `Achievement unlocked: <achievement>` | New achievement, to everybody or only to the player. | `[Messages] AchievementBroadcast` decides |
| `Round won by <team>` / `Round won by <team> - clutch by <name>!` | End of a Survival round; in DM/PM/RM `Round won by <name>` names the last one standing. | Survival and `RoundWinBroadcast` |
| `Match over: <team> wins <a>:<b>` / `Match over: <name> wins with <n>` | End of a counted match with a winner; a free-for-all where nobody is ahead gives `Match over: a draw with <n>`. | `RoundWinBroadcast` |
| `[Balance] ...` | Team balance messages: why a join went to another team, a planned change (`you will play for Bravo after your next death`), a change made (`X moved to Bravo (Alpha 64% -> 51%)`), a request for a volunteer, a new split at the start of a map. | `[Balance] Enabled`; broadcasts with `Announce` |

### /zs_status

Admins only.

Without an argument (library status):

| Output | What it means |
| :--- | :--- |
| `[ZitroStats 7.21.0] <a> accounts, <m> maps, <o> online, read-only: <no/YES>` | Accounts, map records, humans online, whether saving is off. |
| `journal gen <g>, <k> KB since snapshot, IO queue <q> KB, dropped events <d>` | Storage state: the journals since the last snapshot, those of the runs before this one included (5.7); events refused after the input closed because startup was aborted. |
| `[Matrix] <n> player-on-map records, about <m> MB in memory` | Records of `[Matrix]` and roughly what they take in memory (the records with their weapons, rivals, matchups and heat cells; the indexes of the table not counted). |
| `NOTHING IS SAVED: <reason>` | Why nothing is saved until it is corrected and the server restarted (README, Troubleshooting). |
| `load: <message>` | Restore note, if any. |
| `mysql-primary: the changes reach the database, <n> on the way` | `[MySQL] Engine = mysql-primary`: the database answers. |
| `the database does not answer now, <n> change(s) wait on the disk until it does:` | The same engine while its database is away, with the error in the next line. Nothing is lost: the changes go there once it answers. |
| `shared database: connected, <n> exchanges, <w> changes written, <r> read, last <s> s ago` | `[MySQL] Engine = mysql`: the exchange with the database of every server. `not answering (<why>), the changes wait` while it does not answer; `not reached yet (<why>), working from the files` after a start without it; `off until the next start - <why>` when nothing is exchanged until a restart (README, Troubleshooting). |

With an account (`/zs_status <name or #id>`, `/zs_statusid <id>`, `/zs_statusi <pos>`): header `[ Admin Audit: <name> ]`.

| Label as shown | What it means | When it is shown |
| :--- | :--- | :--- |
| `DB ID:` | Account number. | always |
| `Slot:` | Server slot, or `Offline`. | always |
| `Rank:` | Position in the points ranking or `-`. | always |
| `Points:` / `Rating: <x>` / `Protect: <n> days` | As in `!status`. | always |
| `Steam:` | SteamID, or `none (computer account)`. | always |
| `IP:` | Last IP address. | always |
| `HWID:` | Last hardware ID. | always |
| `Names (<n>), last used:` | Number of stored names; the three used most recently. | always |
| `Most played:` | The three names with the most time on the server (time on a team, counted also while statistics are off; added every 5 minutes, when the player leaves and when the server stops or the script is recompiled). | always |
| `Most joins:` | The three names with the most visits. | always |
| `First Seen:` / `Last Seen:` | Account creation; last join or leave (date and time). | always |
| `Playtime:` / `Spectator:` | Play time and spectator time. | always |
| `K/D: <ratio> (<k>/<d>)` | Counted kills and deaths, and their ratio. | always |
| `Selfkills: <n> (<x>%)` | Selfkills and their share, see `[Ranking] SelfkillPercentBase`. | always |
| `Under fire: <n> (<x>%)` | Selfkills within `AssistSeconds` of a hit by a human enemy (both selfkill modes), and their share of selfkills. The row turns orange when under-fire selfkills x 10 exceed max(20, deaths). | always |
| `Teamkills:` | Teamkills made. | in a team mode with friendly fire on, or when the account has teamkills |
| `Password: set <date>` / `E-mail: <masked> (verified or not verified)` or `no e-mail` | Password date and recovery address. | registered accounts |
| `Trusted devices:` / `Failed logins:` / `LOCKED` or `not locked` | The trusted computers stored (also those trusted before the last password change, which are no longer trusted), the wrong passwords counted on the account from every computer and network, and the lock of the whole account (`LoginMaxAttemptsAccount`); the lock of one computer or network is not shown here. | registered accounts |
| `Password: none (unregistered account)` | No password. | other accounts |

### /zs_suspects

Admins only. Prints `[ZitroStats] <n> notes: suspicious kill series and the daily report (newest first, HWID/IP in suspicious.log):` and up to 15 of the newest lines. Without notes it prints `No suspicious kill series and no notes from the daily report.` and points to `logs/zitrostats/suspicious.log` for the full history. The list holds the newest 200 lines and reads them from `suspicious.log` at start, so it survives a restart. Nothing here changes points.

| Line | When it is written |
| :--- | :--- |
| `<killer> (#id) killed <victim> (#id) <n> times within <m> min, the victim killed <k>; <h> players on the server` | A killer made `[AntiFarm] SuspiciousKills` (10) counted kills of the same victim within `SuspiciousWindowMinutes` (10, counted from the first of them), the victim made at most `SuspiciousVictimMaxKills` (1) kills meanwhile, on this map and the ones before, and at most `SuspiciousMaxHumans` (4) humans were in the game. Logged once per window. |
| `<n> accounts last used the same computer: ...` / `... came from the same address: ...` / `... used the same computer and address: ...` | Daily scan with the balance (`SharedDevices`): accounts whose last HWID or last IP is the same, the first four of them by name. |
| `#<id> <name>: headshots at least <x>% of <n> hits (server <y>%)` | Daily scan (`Outliers`): accounts with at least 200 hits whose head-hit share (lower end of the 95% Wilson range) is above twice the server average and above 35%. |
| `#<id> <name>: accuracy at least <x>% of <n> shots (server <y>%)` | Same scan: at least 500 shots, lower end of the accuracy range above 1.8 times the server average and above 60%. |

The daily scan says only what the list does not hold yet - the same accounts of a group, or the same note about an account, are not repeated whatever their names and shares are by now - and at most 12 notes of each of the two kinds a day, those of the players seen last first. `<n> more ...: 12 new notes a day` below them counts the ones that wait for the next days. The outlier scan runs only when the server has at least 2000 hits and 5000 shots in total.

### /zs_perf

Admins only. Diagnostics, no player statistics.

| Output | What it means |
| :--- | :--- |
| `[ZitroStats 7.21.0] engine timing since <date>` | Start of the measurement. |
| `events: <n>, avg <x> ms, max <y> ms, batch max <b>, queued <q>, dropped <d>` | Game events applied, time per event, the largest batch, the queue now, and the events refused after the input closed because startup was aborted. |
| `output polls deferred (busy queue): <n>` | Times a game tick found the output queue busy and left the waiting actions for a later tick. |
| `timers: <n> runs, avg <x> ms, max <y> ms` | Timer passes of the engine thread. |
| `data: <a> accounts, <h> free slots, <m> maps, <s> archived seasons` | Data sizes. |
| `storage: journal gen <g>, <k> KB since snapshot, IO queue <q> KB, saving now: <yes/no>` | Storage state (the journals since the last snapshot, the runs before this one included), or `storage: read-only, nothing is saved`. |
| `service: <n> password jobs waiting` | Background password hashing queue. |
| `bridges: hook CreateBullet <state> (shots and throws <n>, other bullets <n>, lost <n>)` | The hook in the server's `CreateBullet` (`[Bridges] ServerHook`): `in place`, or why not; the bullets it reported as shots and throws, the other bullets (blows, cluster bomblets, flames of lava) and bullets lost because more than 1024 came between two ticks. |
| `bridges: HealthHit <state> (hits <n>)` | The hook in the server's hit test and the hits whose body part it noted. |
| `bridges: memory: <state>` | The reading of the server's memory (`MemoryReads`): `on, <n> soldiers bound, <c> checks passed`, `off: <why>` (a check found a difference: the script reads the players itself until the server restarts), or `not available: <why>` (a server the library does not know). |
| `bridges: read from memory: <h> hits, <k> kills; from the script: <n>` | Hits and kills read from memory (`main.pas` sent only the ids), and the ones the script sent in full because a player could not be read. |
| `bridges: zones from the server: <n>; hits of scripts' bullets: <n>` | Hits whose zone came from the server's hit test; hits of bullets other scripts made (no shots of the player). |
| `bridges: clock incl. output: <x> us on average, <y> us at most, <n> ticks` and `library frame: <x> us on average` | The interval from entry to `ZS_Frame` through applying queued actions in Soldat, and time spent inside `ZS_Frame`. The server's full tick also includes separate join callbacks, game simulation and other scripts. |
| `bridges: map walls: <map>, <p> polygons, <c> colliders; Cover rays <n>` | The map file read for the rays of Cover (`MapGeometry`); `not read (<code>) - the script casts the rays` or `off`. |
| `bridges: zones where the damage tells it too: <a> the same, <b> different` | For the weapons whose damage names the zone: how often it named the server's. |

---

## Metrics for !topby, !topweaponsby and !topmapsby

### Player metrics (!topby)

The first alias that matches wins; names are not case sensitive. "Lower is better" metrics sort a value of 0 last.

| # | Aliases | Header | What it means |
| ---: | :--- | :--- | :--- |
| 0 | points pts point | Points | Current points. |
| 1 | rating rate | Rating | Rating index for the current mode (`RatingMode`). |
| 2 | tier division | Tier | Tier from `[Ranks]` (best tier first), shown by name. It uses the tier rules even when leagues are enabled. |
| 3 | skill | Skill | Value of `RankingSystem` for the current family: Glicko-2 conservative value, OpenSkill ordinal or MMR (`-` without a rated match); with `elo` the MMR, as in `!topskill`. |
| 4 | kills kill k frags fragi | Kills | Counted kills. |
| 5 | deaths death d | Deaths | Counted deaths. |
| 6 | kdr kd ratio | K/D | Kills / max(1, deaths). |
| 7 | selfkills self selfs suicide suicides | Selfs | Selfkills. |
| 8 | assists assist ast | Assists | Assists. |
| 9 | shots shot | Shots | max(shots, hits), accuracy weapons. |
| 10 | hits hit | Hits | Enemy hits with accuracy weapons. |
| 11 | acc accuracy | Acc% | Hits / shots. |
| 12 | dmg damage dmgdealt damagedealt dealtdmg | Damage | Damage dealt to enemies. |
| 13 | dmgtaken damagereceived dmgrec dmgin | DmgTaken | Damage received from enemies. |
| 14 | dmgratio damageratio dr | DmgRatio | Dealt / taken. |
| 15 | dmgkills damagekills | DmgKills | Damage dealt / full health of the current mode (150, or 65 in Realistic). |
| 16 | dmgdeaths damagedeaths | DmgDeaths | Damage received / full health of the current mode. |
| 17 | tkdmg friendlydmg | TK_DmgOut | Damage dealt in friendly hits. |
| 18 | tkdmgrec friendlydmgrec | TK_DmgIn | Damage received in friendly hits. |
| 19 | longkill longestkill maxdist | LngKill | Longest counted kill (m). |
| 20 | barretkill barrettkill barretdist longestbarret | BarrettLng | Longest Barrett kill (m). |
| 21 | avgdist avgdistance meandist | AvgDist | Average kill distance (m). |
| 22 | long100 kills100 | 100m+ | Kills from 100 m or more. |
| 23 | barrettlong | BarrettLong | Barrett kills from 75 m or more. |
| 24 | hs headshots headshot head | HS | Head hits on enemies. |
| 25 | hsacc hs% | HS% | Head hits / hits. |
| 26 | chest body | Body | Body hits on enemies. |
| 27 | bodyacc body% | Body% | Body hits / hits. |
| 28 | legs leg | Legs | Leg hits on enemies. |
| 29 | legacc leg% | Leg% | Leg hits / hits. |
| 30 | maxstreak streak killstreak | Streak | Best kill streak in one life. |
| 31 | double doublekills dk | Double | Double kill medals. |
| 32 | triple triplekills | Triple | Triple kill medals. |
| 33 | multi multikills mk | Multi | Multi kill medals (4th kill of a chain). |
| 34 | multix2 multi2 | MultiX2 | 5th kill of a chain. |
| 35 | serial serialkill | Serial | 6th kill of a chain. |
| 36 | insane insanekills | Insane | 7th kill of a chain. |
| 37 | multi57 bigmulti | Multi5-7 | Sum of the MultiX2, Serial and Insane medals (5th to 7th kill of a chain). |
| 38 | gimme gimmemore | Gimme | 8th kill of a chain. |
| 39 | masta mastakilla | Masta | 9th to 11th kill of a chain. |
| 40 | stopit stop | StopIt | 12th kill of a chain. |
| 41 | mercy | Mercy | 13th kill of a chain. |
| 42 | cheater | Cheater | 14th and later kills of a chain. |
| 43 | firstblood fb | FBlood | First bloods: the first kill of a match (a `/recompile` in the middle of the map gives no second one). |
| 44 | firstdmg firstdamage fd | FDmg | First damage of a match or round. |
| 45 | laststand ls | LastStand | Last stands. |
| 46 | clutches clutch | Clutches | Clutches won. |
| 47 | dom doms dominations dominating | Doms | Dominations (3 kills in a row on one player). |
| 48 | revenge | Revenge | Domination-ending kills + revenge kills. |
| 49 | posthumous postromus post | Post | Kills made after the killer died. |
| 50 | savior | Savior | Savior kills. |
| 51 | avenger | Avenger | Avenger kills. |
| 52 | pmscore extrapoints | PMScore | Pointmatch bonus points. |
| 53 | caps flags flag captures | Caps | Flag captures. |
| 54 | returns ret | Returns | Flag returns. |
| 55 | grabs grab | Grabs | Flag grabs. |
| 56 | drops drop flagdeny | Drops | Flags dropped (not thrown). |
| 57 | fkills flaggerkills | FKills | Kills of flag carriers. |
| 58 | flagassist fkillsassist | FAssist | Assists on kills of flag carriers. |
| 59 | saviorflag fdefense | FDefense | Savior kills protecting a flag carrier. |
| 60 | flagtime timeholdingflags | FlagTime | Seconds alive carrying a flag. |
| 61 | killswithflag | FlagKills | Kills made while carrying a flag. |
| 62 | fastcap fastestcap | FastCap | Fastest capture in seconds (lower is better). |
| 63 | escort carrierescort | Escort | Escort kills. |
| 64 | juggles juggle flagjuggle | Juggles | Flag juggles. |
| 65 | contested contestedhold | Contest | Contested holds (HTF). |
| 66 | fastcaps capsunder10 | Caps<10s | Captures with a flag time under 10 s (0.5 s or more). |
| 67 | htfpoints htfscore | HTFPts | HTF points scored as carrier. |
| 68 | htftime htfholdtime | HTFTime | HTF seconds carrying the flag. |
| 69 | htfteamtime | HTFTeam | HTF seconds alive while the own team carried a flag. |
| 70 | wins win w | Wins | Match wins. |
| 71 | losses loses lose l | Losses | Match losses. |
| 72 | draws draw | Draws | Match draws. |
| 73 | winrate wr win% | Win% | Wins / (wins + losses). |
| 74 | rwins roundswon rw | RWins | Survival rounds won. |
| 75 | rlost roundslost rl | RLost | Survival rounds lost. |
| 76 | roundwr roundrate | Round% | Rounds won / rounds played. |
| 77 | roundratio rr | RRatio | Rounds won / max(1, rounds lost). |
| 78 | advrounds advr | AdvRnd | Rounds played with Advance on. |
| 79 | advwins advw | AdvWin | Rounds won with Advance on. |
| 80 | comebacks comebackwins | Comebacks | Comeback wins. |
| 81 | leaverlosses leaves | LeftLost | Losses for leaving a match. |
| 82 | time timeplayed playtime | Time | Play time. |
| 83 | timealive alive survival | Alive | Time alive (survival seconds). |
| 84 | lifespan avglife avglifespan | Lifespan | Time alive / max(1, ended lives), as `Avg Life` in `!stats`. |
| 85 | timedead timedeath | Dead | Seconds dead while on a team, counted like time alive (statistics on and at least `MinHumansForSurvival` humans). |
| 86 | spec spectator spectime | Spec | Spectator time. |
| 87 | longestlife longlife | LongLife | Longest life. |
| 88 | days daysplayed | Days | Days played. |
| 89 | protect protection | Protect | Protection days. |
| 90 | pace kph | Kills/h | Kills x 3600 / play time. |
| 91 | traveled distance km | Km | Distance moved in km. |
| 92 | flytime jets jet fly | FlyTime | Jet flight time. |
| 93 | tk teamkills | TK | Teamkills. |
| 94 | tked deathsbyfriendly | TKed | Deaths by a teammate. |
| 95 | friendlyhits tkhits | TKHits | Friendly hits made. |
| 96 | friendlyhitsby tkedhits | TKedHits | Friendly hits received. |
| 97 | favvictim victim | FavVictim | Kill count of the top victim. |
| 98 | nemesis | Nemesis | Death count by the top nemesis. |
| 99 | stabs stab | Stabs | Knife stabs on enemies. |
| 100 | throws knifethrows | Throws | Knife throws. |
| 101 | knifehits | KnifeHit | Thrown knife hits on enemies. |
| 102 | knifeacc | KnifeAcc | Thrown knife hits / throws. |
| 103 | sawhits | SawHits | Chainsaw damage events on enemies. |
| 104 | sawtime | SawTime | Seconds holding the chainsaw (larger of the two stored counters). |
| 105 | nades nade grenades | Nades | Frag grenade throws. |
| 106 | nadehits | NadeHits | Frag grenade damage events on enemies. |
| 107 | nadeacc | NadeAcc | Nade hits / throws. |
| 108 | cluster clusternades | Cluster | Cluster grenade throws. |
| 109 | clusterhits | ClustHit | Cluster damage events on enemies. |
| 110 | fists punch | Fists | Fist hits on enemies. |
| 111 | m79shots | M79Shots | M79 shots. |
| 112 | m79hits | M79Hits | M79 damage events on enemies. |
| 113 | m79acc | M79Acc | M79 hits / shots. |
| 114 | lawshots | LAWShots | LAW shots. |
| 115 | lawhits | LAWHits | LAW damage events on enemies. |
| 116 | lawacc | LAWAcc | LAW hits / shots. |
| 117 | flamershots | FlamerSh | Flamer shots. |
| 118 | flamerhits | FlamerHit | Flamer damage events on enemies. |
| 119 | flameracc | FlamerAcc | Flamer hits / shots. |
| 120 | statgun m2mg m2 | M2_Hits | Stationary gun hits on enemies. |
| 121 | rambo killrambo | Rambo | RM kills of a bow holder. |
| 122 | bowkills | BowKills | Larger of the RM bow kills and the Rambo Bow weapon kills. |
| 123 | bowtime | BowTime | RM seconds holding a bow. |
| 124 | prone pronekills | Prone | Prone kills. |
| 125 | camp campkill campkills camper | Camp | Camp kills. |
| 126 | bink binkrecovery binkkills | Bink | Bink recovery kills. |
| 127 | airkills air | AirKills | Air kills. |
| 128 | heightkills height | Height | Height kills. |
| 129 | vestkills vest | VestKills | Kills of vest wearers. |
| 130 | nadekills grenadekills | NadeKills | Frag and cluster grenade kills. |
| 131 | explomulti explosionmulti | ExploMulti | Explosive multi-kills. |
| 132 | knifestreak knifelife | KnifeStreak | Most knife kills in one life. |
| 133 | spawnkills | SpawnKills | Spawn kills. |
| 134 | spawndeaths | SpawnDeaths | Spawn deaths. |
| 135 | ttk avgttk | AvgTTK | Average time to kill in seconds (lower is better). |
| 136 | bestttk | BestTTK | Best time to kill in seconds (lower is better). |
| 137 | spree sprees streak5 | Streak5 | Streaks that reached 5. |
| 138 | rampage rampagespree rampage10 streak10 | Streak10 | Streaks that reached 10. |
| 139 | domspree dominatingspree streak15 | Streak15 | Streaks that reached 15. |
| 140 | unstoppable streak20 | Streak20 | Streaks that reached 20. |
| 141 | godlike streak25 | Streak25 | Streaks that reached 25. |
| 142 | shutdowns shutdown | ShutDowns | Shut down kills. |
| 143 | finishers finisher | Finishers | Finisher kills. |
| 144 | seasonpoints season spts | SeasonPts | Points of the season stored on the account. |
| 145 | achievements ach | Achiev | Unlocked achievements. |
| 146 | badges | Badges | Season badges. |
| 147 | cover coverlive wallkills throughcover | CovLive | Cover (live) kills. |
| 148 | mmr hots | MMR | MMR of the current family (`-` without a rated match). |
| 149 | glicko glicko2 | Glicko | Glicko-2 conservative value of the current family (`-` without a rated match). |
| 150 | openskill | OpenSkill | OpenSkill ordinal of the current family (`-` without a rated match). |
| 151 | forced forcedselfkills forcedsuicides | Forced | Forced selfkills. |
| 152 | underfire suicidesunderfire | UnderFire | Own selfkills under fire. |
| 153 | covershot shotcover | CovShot | Cover (shot) kills. |
| 154 | balmoves balancemoves moved | BalMoves | Moves by the team balance. |
| 155 | volunteered volunteers volunteer | Volunteer | `!switch` moves that evened the match. |
| 156 | healed healing heal hp | Healed | Health got back, all told: regen + kits. |
| 157 | regen regenerated fields | Regen | Health got back from regenerating polygons (the healing fields of RSCS maps). |
| 158 | healkits healingkits | HealKits | Medical, berserker and predator kits that healed (`Heal Kits` of `!stats`). |
| 159 | kits allkits | Kits | Every kit picked up, all kinds together. |
| 160 | medkits medikits | MedKits | Medical kits picked up. |
| 161 | nadekits grenadekits | NadeKits | Grenade kits picked up. |
| 162 | clusterkits | ClusterKits | Cluster grenade kits picked up. |
| 163 | vestkits | VestKits | Vest kits picked up. |
| 164 | berserkkits berserkerkits | BerserkKits | Berserker kits picked up. |
| 165 | predatorkits | PredatorKits | Predator kits picked up. |
| 166 | flamerkits | FlamerKits | Flamer kits picked up. |
| 167 | roundfirstblood rfb | RndFBlood | First bloods of Survival rounds: the first kill of a round, every round. |
| 168 | collaterals collateral collats | Collats | Kills of a second (third ...) victim by one bullet (`[Bridges]`, 5.6). |
| 169 | backkills backkill | BackKills | Kills by a bullet that hit the victim's back. |
| 170 | backdeaths backdeath | BackDeaths | Deaths by a bullet in the back. |
| 171 | longesths longhs | LongHS | Longest headshot kill in meters (the server's own zone). |
| 172 | longestair longflight | LongFlight | Longest flight of a lethal bullet in seconds. |
| 173 | accstand standacc | AccStand | Accuracy of the shots fired standing. |
| 174 | acccrouch crouchacc | AccCrouch | Accuracy of the shots fired crouching. |
| 175 | accprone proneacc | AccProne | Accuracy of the shots fired lying. |
| 176 | accair airacc | AccAir | Accuracy of the shots fired in the air. |
| 177 | longesthit longhit | LongHit | Longest hit on an enemy in meters (`[Bridges]`, 5.6). |
| 178 | hitdist avghitdist | HitDist | Average distance of the hits on enemies in meters. |
| 179 | hitair avghitair hitflight | HitAir | Average air time of the bullets that hit an enemy, in seconds. |
| 180 | killair avgkillair killflight | KillAir | Average air time of the lethal bullets, in seconds. |

### Weapon-based player metrics

A word that is not a player metric is read as a weapon: `<weapon>` ranks by kills with it, and a suffix gives another value (for example `aktime`, `spasacc`). Named metrics come first, so `nade`, `cluster`, `fists`, `m2`, `rambo`, `sawtime`, `bowtime`, `knifeacc`, `m79acc`, `lawacc` and `flameracc` mean the table entries above, not the weapon values.

| Form | Header | What it means |
| :--- | :--- | :--- |
| `<weapon>` | `<Short>` | Kills with the weapon (with the 4.x larger-of rule). |
| `<weapon>time` | `<Short>Tm` | Seconds held. |
| `<weapon>acc` | `<Short>Ac%` | Weapon hits / weapon shots. |
| `<weapon>hs` | `<Short>HS` | Head hits with the weapon. |
| `<weapon>dmg` | `<Short>Dmg` | Damage dealt with the weapon. |

Weapon names (short name in brackets, used as header and as key in `players.json` in lower case):

| Weapon | Names accepted |
| :--- | :--- |
| USSOCOM (Socom) | socom, ussocom, colt, pistol, pistolet, 0 |
| Desert Eagles (Deagle) | deagle, deagles, desert, deserteagle, deserteagles, de, 1 |
| HK MP5 (MP5) | mp5, mp5k, hk, hkmp5, heckler, 2 |
| AK-74 (AK) | ak, ak74, ak47, kalash, kalasz, kalashnikov, kalaszek, 3 |
| Steyr AUG (AUG) | aug, steyr, steyraug, 4 |
| Spas-12 (Spas) | spas, spas12, shotgun, pompka, szotgan, 5 |
| Ruger 77 (Ruger) | ruger, ruger77, rug, 6 |
| M79 (M79) | m79, grenadelauncher, gl, granatnik, 7 |
| Barrett M82A1 (Barrett) | barret, barrett, barretm82a1, barrettm82a1, m82, m82a1, sniper, snajper, snajperka, 8 |
| FN Minimi (Minimi) | minimi, fnminimi, m249, fn, 9 |
| XM214 Minigun (Minigun) | minigun, xm214, xm, gatling, chaingun, mini, 10 |
| Combat Knife (Knife) | knife, combatknife, noz, nozyk, kosa, 11, 53 |
| Chainsaw (Saw) | chainsaw, saw, pila, pilka, 12 |
| M72 LAW (LAW) | law, m72, m72law, bazooka, rocket, rpg, rakieta, 13 |
| Flamer (Flamer) | flamer, flame, flamethrower, miotacz, ogien, 14 |
| Rambo Bow (Bow) | bow, rambo, rambobow, luk, 15 |
| Flamed Arrows (FlameBow) | arrow, arrows, flamedarrows, flamebow, strzala, strzaly, 16 |
| Stationary Gun (StatGun) | statgun, stationary, stationarygun, m2, m2mg, turret, ckm, 30 |
| Fists (Fists) | fist, fists, hand, hands, punch, piesc, piesci, 255 |
| Grenade (Nade) | nade, nades, grenade, grenades, granat, granaty, frag, 50 |
| Cluster Grenade (Cluster) | cluster, clusters, clusternade, klaster, 51, 52 |

### Weapon metrics (!topweaponsby)

The same names sort `!allweaponsby` and `!serverweaponsby`. With `!allweaponsby` every value is the account's own, and the values of the server record - 12, 13, 14, 15, 17, 18 and 28 - are not there: an account keeps no kill distances, times to kill, picks or vest kills of its own.

| # | Aliases | Header | What it means |
| ---: | :--- | :--- | :--- |
| 0 | kills kill k frags fragi | Kills | Counted kills with the weapon, all accounts. |
| 1 | deaths death d | Deaths | Counted deaths caused by the weapon. |
| 2 | kd kdr | K/D | Kills / max(1, deaths). |
| 3 | shots shot | Shots | Shots; `-` for the chainsaw and the flamer (their fuel is no shot), the fists and the stationary gun (whose shots are not seen). |
| 4 | hits hit | Hits | Enemy hits. |
| 5 | acc accuracy | Acc% | Hits / shots. |
| 6 | hs headshots head | Headshots | Head hits. |
| 7 | hs% hsacc | HS% | Head hits / hits. |
| 8 | dmg damage | Damage | Damage dealt. |
| 9 | dmgtaken dmgin | DmgIn | Damage received from the weapon. |
| 10 | dmgratio dr | DmgRatio | Dealt / received. |
| 11 | time playtime usage | Time | Seconds held, all accounts. |
| 12 | avgdist distance dist | AvgDist | Server average kill distance. |
| 13 | ttk avgttk | AvgTTK | Server average time to kill (lower is better). |
| 14 | picks pick popularity | Picks | Times held at spawn. |
| 15 | vestkills vest | VestKills | Kills of vest wearers. |
| 16 | longest longkill | Longest | Longest kill of any account. |
| 17 | alphapicks picksalpha | AlphaPicks | Picks by players in Alpha. |
| 18 | bravopicks picksbravo | BravoPicks | Picks by players in Bravo. |
| 19 | reloads reload | Reloads | Reloads started (see Reload). |
| 20 | reloadtime rtime | AvgReload | Average length of a finished reload (lower is better). |
| 21 | finished reloaddone | Finished% | Finished reloads / reloads started. |
| 22 | progress reloadprogress | Progress% | How far a reload gets before it ends, on average. |
| 23 | rdeaths reloaddeaths | DiedReloading | Deaths in the middle of a reload. |
| 24 | rdeath% reloaddeath% | DiedRel% | Those deaths / reloads started. |
| 25 | manual manual% | Manual% | Reloads started with rounds left / reloads started. |
| 26 | dropped roundsdropped | RoundsLost | Rounds thrown away by manual reloads. |
| 27 | reloading reloadingtime | Reloading | Time spent reloading. |
| 28 | pick% pickshare | Pick% | Share of the picks of its group: the primaries, or the secondaries (Socom, knife, chainsaw, LAW). |
| 29 | killeq dmgk | DmgKills | Damage dealt as kills: damage / full health of the current mode. |
| 30 | deatheq dmgd | DmgDeaths | Damage received as deaths. |
| 31 | dmgperkill dpk | Dmg/Kill | Damage dealt per kill (lower is better). |
| 32 | dmgperdeath dpd | Dmg/Death | Damage received per death. |
| 33 | kdmgratio kdmg | KDmgRatio | Dmg/Kill / Dmg/Death (lower is better). |
| 34 | longesthit longhit | LongHit | Longest hit on an enemy, any account (`[Bridges]`, 5.6). |
| 35 | hitdist avghitdist | HitDist | Average distance of the hits on enemies. |
| 36 | hitair avghitair hitflight | HitAir | Average air time of the bullets that hit an enemy (not flames or grenades). |
| 37 | killair avgkillair killflight | KillAir | Average air time of the lethal bullets. |

### Map metrics (!topmapsby)

| # | Aliases | Header | What it means |
| ---: | :--- | :--- | :--- |
| 0 | time playtime duration | Playtime | Seconds the map ran with statistics on. |
| 1 | matches plays games | Matches | Counted matches. |
| 2 | kills kill k | Kills | Counted kills. |
| 3 | selfkills suicides self | Selfkills | Selfkills. |
| 4 | pace | Kills/min | Kills x 60 / played seconds. |
| 5 | avgmatch | AvgMatch | As `Avg Match` in `!mapstats` (0 before the first measured match). |
| 6 | joins traffic | Joins | Human joins. |
| 7 | leaves | Leaves | Human leaves. |
| 8 | quitrate qr | QuitRate | Leaves / joins. |
| 9 | kicks | Kicks | Kicks. |
| 10 | spec specjoins | SpecJoins | Spectator joins. |
| 11 | caps flags | Caps | Flag captures. |
| 12 | returns | Returns | Flag returns. |
| 13 | grabs | Grabs | Flag grabs. |
| 14 | drops | Drops | Flags dropped. |
| 15 | thrown | Thrown | Flags thrown. |
| 16 | rwins rounds | Rounds | Survival round wins of all four teams together. |
| 17 | fastcap speed | FastCap | Fastest capture (lower is better). |
| 18 | comebacks comeback | Comebacks | Comeback matches. |
| 19 | close closematches | CloseMatch | Close matches. |
| 20 | draws | Draws | Draws. |
| 21 | aborted | Aborted | Aborted matches. |
| 22 | loads | Loads | Map starts (a `/recompile` in the middle of the map is none). |
| 23 | humans avghumans | AvgHumans | Average humans in the game. |
| 24 | avgcap | AvgCap | Average capture time (lower is better). |
| 25 | votes | Votes | Map votes started. |
| 26 | votedin chosen | VotedIn | Won votes that chose the map. |
| 27 | votedaway votewins | VotedAway | Votes on the map that changed it. |
| 28 | stayed retention | Stayed% | Share of the players who stayed after the map (0 without data). |
| 29 | leftafter emptying | LeftAfter% | 100 - Stayed% (0 without data): the maps after which the server empties first. |
| 30 | endplayers lastplayers | EndPlayers | Average players in the last tenth of a match. |
| 31 | lastplayed played | LastPlayed | The last second the map was played with statistics on (newest first). |
| 32 | lastloaded loaded | LastLoaded | The last time the map was started, with or without players (newest first). |
| 33 | longesthit longhit | LongHit | The longest hit on an enemy made on the map (`[Bridges]`, 5.6). |
| 34 | hitdist avghitdist | HitDist | Average distance of the hits on the map: the maps where the fights go farthest first. |
| 35 | hitair avghitair hitflight | HitAir | Average air time of the bullets that hit there (not flames or grenades). |
| 36 | killair avgkillair killflight | KillAir | Average air time of the lethal bullets there. |

### Minimum samples

A share or an average of few events says little: 100% of one shot, or one hit from 180 m. In the lists by metrics (`!topby`, `!top <metrics>`, `!topdayby` and the others of a period, `!topweaponsby`, `!topweapons <metric>`, `!allweaponsby`, `!serverweaponsby`, `!topmapsby`) such a value ranks an account, a weapon or a map only once it is made of enough (5.7). Below the minimum the cell is `-` and the row comes after every ranked one; a note under the list says what is needed (`[Note] "-" = too few yet, listed last. Needed: Acc% 100 shots, ...`). The minimums below are those of `[Commands] MinSamplePercent = 100`; the setting scales them (50 = half, 0 = no minimum, as before 5.7). The profiles of one account (`!stats`, `!wep` ...) show every value as it is.

| Metric (list) | Ranked from |
| :--- | :--- |
| `kdr`, `dmgratio` (!topby) | 20 kills and deaths together |
| `acc` (!topby), `<weapon>acc` (`akacc`) | 100 shots (of the accuracy weapons; of that weapon) |
| `accstand`, `acccrouch`, `accprone`, `accair` (!topby) | 100 shots fired in that stance |
| `flameracc` (!topby) | 100 flamer shots |
| `hsacc`, `bodyacc`, `legacc` (!topby) | 50 hits |
| `avgdist` (!topby) | 20 kills with a distance |
| `winrate` (!topby) | 10 matches (wins + losses) |
| `roundwr`, `roundratio` (!topby) | 10 rounds (won + lost) |
| `lifespan` (!topby) | 20 lives |
| `pace` (!topby) | 1 hour played |
| `skill`, `mmr`, `glicko`, `openskill` (!topby) | 1 rated match in the current family, whatever `MinSamplePercent` is |
| `kdr` (!topdayby, !topweekby, !topmonthby, !topseasonby) | 20 kills and deaths together in the period |
| `pace` (!topdayby, !topweekby, !topmonthby, !topseasonby) | 10 minutes played in the period |
| `knifeacc`, `nadeacc` (!topby) | 20 throws |
| `m79acc`, `lawacc` (!topby) | 20 shots |
| `ttk`, `killair` (!topby) | 20 timed kills |
| `hitdist` (!topby) | 20 hits with a distance |
| `hitair` (!topby) | 20 timed hits |
| `acc` (weapon tables: !topweaponsby, !topweapons, !allweaponsby, !serverweaponsby) | 100 shots |
| `hs%` (weapon tables) | 50 hits |
| `avgdist`, `ttk` (weapon tables, server only) | 20 kills with a distance / timed kills |
| `hitdist`, `hitair`, `killair` (weapon tables) | 20 hits with a distance / timed hits / timed kills |
| `hitdist`, `hitair`, `killair` (!topmapsby) | 20 hits with a distance / timed hits / timed kills |

Counts, sums and records (`kills`, `longesthit`, `longest` ...) have no minimum.

---

## Achievements

Achievements need `[Achievements] Enabled = 1`. The code checks them for an account after it makes a counted kill, after it captures a flag, when it wins a Survival round, and when it gets a match result (in free-for-all only when the match had a winner or was a draw, with at least two players). A goal reached at another moment (for example returns, play time, days played, distance, the ranking place or a season badge) unlocks at the next of these events. `!achlist` shows the "Goal" text.

| Id | Name | Goal (as shown) | Exact condition |
| ---: | :--- | :--- | :--- |
| 1 | First Blood | your first kill | Kills >= 1 |
| 2 | Soldier | 100 kills | Kills >= 100 |
| 3 | Veteran | 1000 kills | Kills >= 1000 |
| 4 | Legend | 10000 kills | Kills >= 10000 |
| 5 | Headhunter | 500 headshot kills | Headshot kills of all weapons together >= 500 |
| 6 | Long Shot | a kill from 100 m | Longest kill >= 100 m |
| 7 | Sniper Elite | 50 Barrett 75 m+ | Barrett kills from 75 m or more >= 50 |
| 8 | Flag Runner | 50 flag caps | Flag captures >= 50 |
| 9 | Defender | 100 flag returns | Flag returns >= 100 |
| 10 | Rampage | <n> kills in a row | A streak reached the kills of the `[Sprees]` level named Rampage (5 with the built-in levels; 10 when no level has that name) |
| 11 | Godlike | <n> kills in a row | A streak reached the kills of the `[Sprees]` level named Godlike (25 with the built-in levels; 25 when no level has that name) |
| 12 | Blade Master | 100 knife kills | Combat Knife weapon kills (melee and thrown) >= 100 |
| 13 | Grenadier | 100 grenade kills | Frag + cluster grenade kills >= 100 |
| 14 | Team Player | 250 assists | Assists >= 250 |
| 15 | Guardian | 100 savior kills | Savior kills >= 100 |
| 16 | Marathon | 100 hours played | Play time >= 360000 s |
| 17 | Regular | 100 days played | Days played >= 100 |
| 18 | Winner | 100 matches won | Match wins >= 100 |
| 19 | Clutch King | 25 clutches won | Clutches won >= 25 |
| 20 | Speed Runner | 10 caps under 10 s | Captures with a flag time under 10 s (0.5 s or more) >= 10 |
| 21 | Survivor | 10 min in one life | Longest life >= 600 s |
| 22 | Finisher | 100 finisher kills | Finisher kills >= 100 |
| 23 | Comeback | 10 comeback wins | Comeback wins >= 10 |
| 24 | Top 10 | ranking top 10 | Points ranking position 1-10 while the ranking holds at least 30 accounts |
| 25 | Butcher | 5 knife kills/life | Most knife kills in one life >= 5 |
| 26 | Immortal | 25000 kills | Kills >= 25000 |
| 27 | Centurion | 100 kills in a day | Counted kills of the current day >= 100 |
| 28 | Spree Master | 100 5-kill streaks | Streaks that reached 5 >= 100 |
| 29 | Masta Killa | 9-kill multi-kill | Masta Killa medals >= 1 (a chain reached its 9th kill) |
| 30 | Sharpshooter | 35% acc, 5000 shots | max(shots, hits) >= 5000 and hits x 100 >= that number x 35 |
| 31 | Brain Surgeon | 2000 headshot hits | Head hits on enemies >= 2000 |
| 32 | Far Sight | 100 kills of 100 m | Kills from 100 m or more >= 100 |
| 33 | Sky Hunter | 100 kills in flight | Air kills >= 100 |
| 34 | High Ground | 100 height kills | Height kills >= 100 |
| 35 | Rambo Slayer | kill Rambo 100x | RM kills of a bow holder >= 100 |
| 36 | Wallbanger | 50 kills thru cover | Cover (live) kills >= 50 |
| 37 | Demolition | 25 explosive multis | Explosive multi-kills >= 25 |
| 38 | Arsenal | kill with 14 guns | At least 1 kill with 14 of the 21 weapon slots (fists, grenades and the stationary gun count as slots) |
| 39 | Weapon Master | 100 kills, 10 guns | At least 100 kills with each of 10 weapon slots |
| 40 | Chainsaw Maniac | 100 chainsaw kills | Chainsaw weapon kills >= 100 |
| 41 | Bow Master | 100 bow kills | Rambo Bow + Flamed Arrows weapon kills >= 100 |
| 42 | Flag Master | 250 flag caps | Flag captures >= 250 |
| 43 | Flag Hunter | 100 flagger kills | Kills of flag carriers >= 100 |
| 44 | Iron Wall | 100 base defenses | Base defense kills >= 100 (CTF and INF only) |
| 45 | Raider | 100 base attacks | Base attack kills >= 100 (CTF and INF only) |
| 46 | Holder | HTF: 30 min on flag | HTF seconds carrying the flag >= 1800 |
| 47 | Round Winner | 250 rounds won | Survival rounds won >= 250 |
| 48 | Point Hunter | 500 PM bonus pts | Pointmatch bonus points >= 500 |
| 49 | Globetrotter | travel 1000 km | Distance moved >= 1000000 m |
| 50 | Champion | win a season | The account has a season badge with place 1 |
| 51 | Summit | finish a climb map | Climb maps with a time on the board (any mode) >= 1 |
| 52 | Ten Summits | 10 maps finished | Climb maps with a time on the board >= 10 |
| 53 | Fifty Summits | 50 maps finished | Climb maps with a time on the board >= 50 |
| 54 | Hundred Summits | 100 maps finished | Climb maps with a time on the board >= 100 |
| 55 | Purist | 10 maps in PURE | Climb maps with a PURE time >= 10 |
| 56 | Pioneer | first ever on a map | The account made the first finish of a climb map; taken back when that run is rejected or deleted and the account is the first on no other map |
| 57 | Record Breaker | an approved record | Approved runs that set a record >= 1; 7.14.0: taken back when a run is rejected or deleted and no approved record is left |

51-57 are climb goals: they are checked after a finish and after a run is approved, and they show and count only on a climb server (there the total is 57).

Weapon-slot conditions (12, 38-41) use the stored per-weapon kills, without the 4.x larger-of rule.

---

## Ratings, points and leagues

The account keeps points, the Rating index, MMR, Glicko-2 and OpenSkill at the same time. `[Ranking] RankingSystem` (`elo`, `mmr`, `glicko2`, `openskill`; default `elo`) only decides which rating drives `!topskill`, the `skill` metric, the skill cell of `!stats` and the `rating_system`/`skill_*` export keys. The tiers follow `TierBy` (see Tiers below), whatever the `RankingSystem`. With `elo` the points make the ranking, and `!topskill`, the `skill` metric and `skill_*` use the MMR. `!top` always ranks by points.

### Points

- **Start.** A new account gets `StartingPoints` (1000).
- **Kill.** `MaxPointGive / (MinimumPointDivider + Divider ^ ((killer points - victim points) / PowerDivider))`, rounded, at least `MinPointGive` (defaults 45, 1, 10, 1000, 1). The exponent is limited to -20..20. Beating an account with more points pays more. Only counted kills pay.
- **Victim loss.** The victim loses the same amount, but not below `MinimumPoints` (0); an account already below it loses nothing. The killer still gains the full amount.
- **Inactive victim.** A victim who has not moved more than 24 px or fired for `[AntiFarm] InactiveVictimSeconds` (20) since the last move, shot or spawn is inactive. Repeated kills of the same inactive victim by the same killer pay `InactiveVictimMultipliers` (100,50,25,0) percent in order; the last value applies to all further kills. The count restarts once the victim is active at a kill. The percentage is applied after the minimum, so it can give 0.
- **Selfkill.** A selfkill is never a kill or a death. The code looks for the human enemy who hit the player last within `[Mechanics] AssistSeconds` (7).
  - `SelfkillMode = zerosum` (default), with such an enemy whose account records statistics and `SelfkillAssistShare` (50) above 0: the player loses that percentage of the points a kill of this player would pay (rounded), but not below `MinimumPoints`, and the enemy gets exactly what the player lost. The enemy's Forced Selfkills counter goes up. The enemy gets no kill and the player no death.
  - Otherwise (no such enemy, `penalty` mode, or a share of 0): the player loses `SelfkillPenalty` (2) points. These points leave the pool.
  - In both cases the player's `Under fire` counter (`/zs_status`) goes up when such an enemy exists.
  - Points of a penalty leave the pool; nobody gets them. The daily Check Points pay a missing sum back to active accounts (see below).
  - A player the server kills itself (Survival: a team change mid-round, the end of a round, the players still standing after a capture) gets no selfkill, no death and no penalty. A hit of 4000 on oneself is the server's only at the end of a round or in the tick of a team change; the same hit from a script (`Player.Damage`) is a selfkill.
- **Teamkill.** Never pays anybody. It is no kill for the killer and no death for the victim, who gets a death by a teammate instead. `TeamkillPenalty` (0) points are taken from the killer when above 0.
- **CTF capture.** Every human enemy (on another team, not spectating) whose account records statistics pays `[CaptureTheFlag] CapPoolPoints` (13), not below `MinimumPoints`. The capper gets `CapWinnerSharePercent` (60) percent of what was paid (rounded down); the human teammates with statistics share the rest equally, and what does not divide evenly goes to the capper. Without teammates the capper gets the whole pool. If nobody paid, the capper gets `FlagScoreFallbackPoints` (25).
- **Captures in other modes.** Besides CTF only Infiltration has captures; each pays `FlagScoreFallbackPoints` to the capper. Holding the flag in Hold the Flag pays no points.
- **Floor.** Losses from kills, selfkills, teamkills and captures stop at `MinimumPoints`; the daily balance and check points stop at `[Inactivity] BalanceFloorPoints` (1000).
- **Period and season counters.** Every point change through these rules (kills, captures, penalties, daily balance, check points) is added to the day, week and month record and to the season points. A season reset of the points is not.

### Daily balance, protection and Check Points

The daily work runs once per day, the first time the server clock is at or past `[Inactivity] BalanceHour` (4), and not while the database is read-only. It writes a line to the console and `balance.log`: `daily balance (<mode>): <n> accounts, <n> active, <n> inactive, protection used <n>, collected <n>, paid <n> to <n>; check points +<n> -<n>`. It also recalculates the leagues and runs the suspect scan.

- **Active and inactive.** An account is active when its player joined or left within `InactivityDays` (14). Accounts that were never seen are ignored.
- **Recipients.** Active accounts below `BalanceRecipientMaxPoints` (2500).
- **When it runs.** Only in `Mode = protection` or `decay`, with at least `BalanceMinAccounts` (100) accounts and `BalanceMinRecipients` (15) recipients.
- **Protection mode.** An account at or below `BalanceFloorPoints` pays nothing and keeps its protection days: a day is spent only when it actually spares points. Otherwise an inactive account with protection days uses one and pays nothing; without one it pays 80 + (15 - rank) x 10 points when it is ranked 1-15 (220 down to 80), and 35 otherwise. The rank is the one before the day's payments: every loss is worked out first and taken after.
- **Protection days.** In protection mode an account earns one protection day per day, the first time that day has at least `ProtectSessionSeconds` (90) of play and `ProtectEventsPerDay` (10) counted kills + deaths, up to `ProtectMaxDays` (60). This is checked on every counted kill (killer and victim) and every counted second.
- **Decay mode.** Every inactive account pays 2% of its points above `BalanceFloorPoints` (at least 1). Accounts not seen for `DecayHideAfterDays` (60) are left out of the points ranking until they play.
- **Payment.** No payer drops below `BalanceFloorPoints`. The collected points are split equally among the recipients, at most `BalanceMaxPayout` (225) each; what does not divide evenly goes 1 point each to the poorest recipients. The rest is removed.
- **Check Points** (`CheckPointsEnabled`, independent of the mode, `none` included, and of `BalanceMinAccounts` and `BalanceMinRecipients`). The code compares the sum of all points with accounts x `StartingPoints`.
  - A deficit is paid to accounts active within `CheckPointsActiveDays` (90), at most 25 points each per day, split the same way.
  - A surplus is taken from inactive accounts above the floor, in proportion to their points above the floor, at most 50 each per day; what does not divide evenly comes a point at a time from the richest of them. In `protection` mode an account with protection days is spared, like in the balance itself, also on the day it uses its last one.
  - When no inactive account can give anything (every one of them is protected, or at the floor), nothing is taken that day and `balance.log` says how much is left over; it is taken from the first inactive accounts whose protection runs out. A deficit is paid whatever the protection days.
  - A surplus that has waited `CheckPointsMaxWaitDays` (14) whole days is taken anyway, protection or not: from every account above the floor, active or not, the one that played longest ago first, until the surplus is gone, at most 50 points per account per day (what the account already gave that day included). `0` lets it wait for as long as it takes.

### Rating index (RatingMode)

The "Rating" shown in `!stats`, `!status`, `!rank`, `!top` and the exports is calculated when it is shown, for the mode and the Survival and Friendly fire switches of the current map. The same account can therefore show different values on different maps.

Common parts: accuracy = hits / max(shots, hits), or 0.2 without shots. K/D = kills / deaths (with Friendly fire on in a team mode: (kills - teamkills) / deaths); with no deaths it is the kills (or 1 with no kills); always limited to 0.2-4.0.

- **`skill`** (default): a value of about 0-100 that ignores points.
  - Factors: accuracy 0.6 + 2 x acc (0.6-1.8); head share 0.9 + head hits / hits (0.9-1.3); win share 0.8 + 0.5 x wins / (wins + losses) (0.8-1.3); rounds, only when the current map has Survival: 0.85 + 0.4 x round win share (0.85-1.25); objectives, only in team modes: 0.9 + (2 x caps + returns + flagger kills + assists) / 150 (0.9-1.3).
  - Value = product of the factors and K/D, times 25, limited to 0-100.
  - It is then pulled toward 15: 15 + (value - 15) x n / (n + 300), where n = kills + deaths.
- **`gamemode`**: the ZitroStats 4 index, multiplied by the points.
  - Factors: accuracy 0.5 + 2.5 x acc (0.5-2.0); win ratio wins / losses (0.5-3, 1 without losses); round ratio, only with Survival: rounds won / rounds lost (0.5-3).
  - DM, PM, RM: accuracy x K/D x head factor (0.85 + 1.5 x head share, 0.85-1.5) x streak factor (1 + (double + 2 x triple + 3 x multi) / 100, at most 1.4) / 4.14 x points / 2.
  - CTF: accuracy x K/D x win ratio x flag factor (0.8 + (3 x caps + 1.5 x returns + flagger kills) / 40, 0.8-1.6) / 4.14 x points / 2.
  - TM, INF, HTF: accuracy x K/D x win ratio x team factor (0.85 + (1.5 x assists + saviors + avengers) / 45, 0.85-1.5) x round ratio / 4.14 x points / 2.
  - The result is at least 1.
- **`unified`**: accuracy x K/D x win ratio x round ratio x flag factor (1 + (2 x caps + returns + flagger kills) / 50, at most 1.4) x team factor (1 + (assists + saviors + avengers) / 60, at most 1.3) / 4.14 x points / 2, at least 1.

### Tiers

`[Ranks] TierN = Name, MinPoints, MinRating, Color, MinGlicko, MinOpenSkill, MinMMR`. An account gets the first tier (in file order) whose limit is met, otherwise the last tier. A tier line that leaves out the limit `TierBy` needs is skipped by that check, so a line meant only for `points` still works when `TierBy` asks for something else. `[Ranking] TierBy` says which limit counts:

- `points` (default, and what an unrecognised value falls back to): points >= `MinPoints`, nothing else. The tiers then follow the same order as `!top`, so a higher place never has a lower tier.
- `rating`: only the Rating index for the current mode >= `MinRating`.
- `mmr`: only the MMR of the family of the current mode >= `MinMMR`.
- `glicko2`: only the Glicko-2 conservative value of that family >= `MinGlicko`.
- `openskill`: only the OpenSkill ordinal of that family >= `MinOpenSkill`.
- `both`: points >= `MinPoints` and, when the tier line gives one, Rating >= `MinRating`.
- `all`: every limit the tier line gives - points, Rating, MMR, Glicko-2 and OpenSkill together.

### Match results

- **When a match counts.** A match ends when the map changes. It is completed when the time left is 2 seconds or less, or the score limit was reached (best team score in team modes; in DM/PM/RM the best score of the game's scoreboard, or the most counted kills when the script sent none).
- A match gives results only when it is completed (or `[Matches] CountAbortedMatches = 1`), statistics are on at its end, and it lasted at least `MinParticipationSeconds` (60).
- **Who gets a result.** A human with an account who is still connected and played at least max(`MinParticipationSeconds`, `MinParticipationPercent` (40) % of the match), on all teams together. In team modes the result (win, loss, draw and the per-team counters) goes to the team the player spent most time on.
- **Team modes.**
  - The team with the highest score wins; if two teams share the highest score, every player gets a draw.
  - Per-team counters (`Alpha: W / L` etc.) use the player's main team.
  - Comeback wins, map comebacks and close matches are counted here.
  - **Leavers.** With `LeaverCountsAsLoss` (1), a player who left a match their team did not win or draw, after `LeaverMinProgressPercent` (50) % of the match on that team, gets a loss (and a leaver loss); the time of every stay in the match adds up, and the team played longest counts. Such a player gets no rating update, and only if the account is not online again (a player back on the server is judged with all stays added).
- **DM, PM, RM.**
  - The player with the best score (the game's scoreboard, or the counted kills when the script sent none; ties: fewer deaths) wins; every other player with a result loses.
  - This needs at least two players with a result; a score of 0 can win. When the best of them share the same score and the same deaths, nobody is ahead and every player with a result gets a draw.
  - In PM the bonus points (see `!pm`) are added here, even when there is no winner.
- **Survival rounds.** In Capture the Flag a round ends when a team scores (a capture or a wiped out team both give the point). In Teammatch, Infiltration and Hold the Flag the score does not follow the rounds, so a round ends when only one team still has a living player. Everybody in a team at that moment gets the win or the loss.
- **Ratings.** MMR, Glicko-2 and OpenSkill are updated for the players with a result, when there are at least two of them (in team modes on at least two teams, in free-for-all only with a winner).
  - **Partial play (team modes).** A player who played for several teams is rated for each of them against that team's result, weighted by the share of the time spent there (a part under 5% is left out); the parts are added up and count as one rated match. A team's strength counts its players by the same shares. A player the balance moved half way through a match is therefore rated half for each side. Every counted match also adds 1 to the server's `Matches played`, to the map's `Matches` and sends the `match` webhook.

### Survival rounds

**Team modes.**

- **When a round ends.** Only in team modes with the Survival switch, while statistics are on.
  - CTF: every time a team's score rises, that team wins a round (a capture or a wiped out team both give the point).
  - TM, INF and HTF: the score does not follow the rounds (kills in TM, time in INF and HTF), so a round ends when only one of the teams still has a living player. Whether a bot lives is not known, so a team with a bot counts as standing; a round such a team loses ends with the kill the server makes of the winners (TM, HTF) or with a capture (INF).
  - A round needs an opposing team: the server also gives a round to a team that plays alone, and such a round counts for nobody.
- **Counters.** Every human on Alpha-Delta with an account gets a round win or loss (`Rounds Won`, `Rounds Lost`, per-team round counters). With the Advance switch the Advance counters are added too.
- **Clutch.** The player stored at the latest last stand of the round gets a clutch win when their team wins the round. The account is stored with the slot, so a player who takes over the slot afterwards gets nothing.

**Free-for-all (DM, PM, RM) with Survival.** Rounds are tracked per player, not per team.

- The humans who spawn once a round has ended take part in the next one; a round needs at least two of them and `SurvivalOn`. A player who leaves before the round ends gets nothing for it, one who goes to the spectators alive loses it. When that leaves only one of them standing the round is over at once, with at least two of them still on the server.
- It ends once at most one of the players who took part is still alive: that player wins the round (`Rounds Won`, and `Last Stand` with at least `[Mechanics] LastStandMinPlayers` (3) players in the round: one against one is no last stand) and every other human who took part loses it (`Rounds Lost`).
- When the last two of them die together, or a bot ends up the only one left standing, the round still ends and everybody who took part gets a loss, but nobody wins it.

**Reset.** The first blood of the round, first damage and last stands are reset for the next round, team and free-for-all alike; the first blood of the match is given once a match. A `/recompile` in the middle of a map goes on with the match (`MF_RUNNING`, 5.7): the score the server shows is taken as it is - no round won or lost, no Hold the Flag points out of it - and no second first blood is given. A round the map change cuts short counts for nobody; one decided in the last tick of the map still counts.

### MMR (Heroes of the Storm style)

- Kept per family (FFA, Team, CTF). It starts at `[MMR] Start` (1500).
- A counted match changes it by `Step` (24) x (result - expected), where expected = 1 / (1 + 10 ^ ((opponent - own) / 400)).
- During the first `PlacementMatches` (10) matches of the family the step is 2.5 times larger. The value never drops below 100.
- **Team modes.** Own = average MMR of the player's team (players counted by their share of the match). Opponent = average of the other teams' averages. Result = share of other teams with a lower score (a tie counts 0.5). With partial play the change is the time-weighted sum of the changes for every team played for.
- **DM, PM, RM.** Own = the player's own MMR. Opponent = average of all other players in the match. Result = share of other players with a lower score (a tie counts 0.5).

### Glicko-2

- Kept per family. It starts from `[Glicko2] InitialRating` (1500), `InitialRD` (350) and `InitialVolatility` (0.06); `Tau` is 0.5.
- Every counted match is one rating period (Glickman 2012). Before an update, each full day since the account's last rated match increases the deviation as one empty period.
- **Opponents.** In DM, PM and RM every other player is an opponent, with win, draw or loss by score. In team modes each other team is one opponent, with its average rating and root-mean-square deviation, and the result by team score.
- The deviation is kept within 30-350. The value shown is rating - `ConservativeFactor` (2) x deviation.

### OpenSkill

- Kept per family. The Weng-Lin Plackett-Luce model starts from `[OpenSkill] Mu` (25) and `Sigma` (8.333), with `Beta` (4.1667) and `Kappa` (0.0001). Before each match sigma becomes sqrt(sigma^2 + tau^2) with tau = Mu / 300.
- **Order.** In DM, PM and RM every player is ranked by score. In team modes the teams are ranked by team score.
- **Partial play.** A player counts for a team's mu and sigma^2 by the share of the match played for it, and the player's update shrinks by the same share.
- The value shown is mu - 3 x sigma.

### Leagues

- **When.** Calculated at start and with the daily balance, also while `[Leagues] Enabled = 0`. They need at least one tier in `[Ranks]`.
- **Placement.**
  - With `Source = mmr` (default), the account's main family is the one with the most MMR matches (FFA wins a tie). The account needs `PlacementMatches` (10) MMR matches in that family.
  - With `Source = rating` it needs `PlacementMatches` (10) match wins + losses in all modes. The order is then the Rating index for the mode of the account's main family (FFA: DM, Team: TM, CTF: CTF), without switches, so it does not depend on the map that is running.
  - Accounts with fewer matches are "in placement" and show `Placement <played>/<needed>`.
- **Cut into leagues.** Placed accounts are sorted by the MMR of the main family (`mmr`) or by the Rating index (`rating`) and cut by `Percents` (2,8,20,40,65,85):
  - the best 2% get the first tier, up to 8% the second, and so on;
  - the last tier takes the rest, and a missing number also takes the rest.
- **Divisions.** Each league is split into `Divisions` (5) equal parts by position; division 1 is the best.
- **Where shown.** `!otherstats` always shows the league and "Top x% of placed". With `Enabled = 1` the league replaces the tier in `!stats`, `!rank`, `!top`, `!topo`, `!topby` and `stats.json`/`players.json` `tier`. The `tier` metric of `!topby` still uses the tier rules.

---

## Team balance

`[Balance]`, team modes only. The balance does not change any statistic except `Balance Moves` and `Volunteered`; a team change it makes is a normal team change for all other counters (team time, match results, partial-play ratings).

| Value | How it is calculated |
| :--- | :--- |
| Rating | The rating of `Skill` for the family of the current mode: MMR (`mmr`, the start value when unrated), Glicko-2 rating (`glicko2`, not the conservative value), 1500 + (mu - `[OpenSkill] Mu`) x 200 / `Beta` (`openskill`), or the place of the account's points among the accounts seen in the last 30 days as a normal distribution around 1500 with 200 per standard deviation (`points`). |
| Median | The median rating of the accounts seen in the last 30 days that have rated matches in the family, refreshed every 5 minutes and at every map start; 1500 without such accounts and with `points`. |
| Counted rating | median + (rating - median) x games / (games + `UncertaintyGames`); a player without statistics (no account yet, not logged in) counts as the median. |
| Form | Starts at 0 on every map (and is kept for a player who leaves and comes back to the same map within `RejoinMemoryMinutes`). A kill between humans of different teams moves `FormStep` x (1 - expected) from the victim to the killer, expected = 1 / (1 + 10 ^ ((victim - killer) / 400)) with counted rating + form. A capture adds 1.5 x `FormStep`, a return 0.5 x `FormStep`. Counted in every team mode, whether statistics are on or not. |
| Strength | `blend`: counted rating + form x `FormWeight` x min(1, minutes on the map / `FormFullMinutes`). `global`: counted rating. `map`: median + form. Bots: the rating at the `BotSkill` percentile of the accounts above. |
| Power | 2 ^ ((strength - median) / `SkillPerDouble`), times `AfkFactor` for a living human who did not move or shoot for `AfkSeconds` (the time since the last spawn or team change counts as moving; a dead player is never away). |
| Chance | Team weight = power sum ^ `SizeImpact`, Alpha's weight times the side factor of the map; chance = weight / sum of the weights. Teams: Alpha and Bravo, in Teammatch 2-4 (`TeammatchTeams`, auto = up to the highest team in use; Charlie and Delta are in use once two players the balance counts play in them). |
| Side factor | With `UseMapBias` and at least 10 decided Alpha/Bravo matches on the map: p / (1 - p) with p = (Alpha wins + 5) / (decided matches + 10), p limited to 35-65%. |
| Imbalance | The largest distance of a team's chance from an even share, times teams / 2: 0.10 means 60:40 between two teams. `Threshold` and `Target` are compared as imbalance (Threshold - 50) / 100. |
| Cost of a change | 0.005 for a player on the server for less than 60 s, otherwise 0.01 dead or 0.03 alive; + 0.01 per 5 minutes in the team (at most 0.03); + 0.05 for a living player in survival. A swap adds both players and 0.01. When uneven numbers cannot be evened by free players, the count fix runs again with the protected players at a price: + 0.05 carries the team, + 0.10 moved recently, + 0.15 more while the way back is locked. Bots, excluded players, a player whose move is on its way and a living flag carrier are never taken; a flag carrier who alone can even the numbers changes team at his next death. |
| Top player | The player with the highest form of a team, when the form is at least 2 x `FormStep` and the player has been on the map for 2 minutes. Protected with `ProtectTop`. |
| Prediction | While the balance runs, the chance of Alpha is noted every 10 s of a two-team match with at least `MinPlayers` humans. At the end of a completed match with statistics on that Alpha or Bravo won (not a draw), with at least six notes: Brier score += (average chance - result)^2 and the match goes to one of ten bins by its average chance (`/balinfo`: matches and Alpha wins per bin). The line-up (the counted ratings of the players still on the server and their shares of the match in Alpha and Bravo, the median and the side factor) is written to `teambalance-history.log`; the last 400 matches are loaded at start. |
| Tuning | From 30 recorded matches on, and again every 10 matches, the pair of `SizeImpact` (1-3) and `SkillPerDouble` (200-1000) with the lowest Brier score on the recorded matches. `AutoTune = 1` uses it from 50 matches on. |

---

## Exports

Nothing is exported while the database is read-only. Names are converted from `[General] SourceCodepage` to UTF-8. The files never contain IP addresses, HWIDs, SteamIDs or e-mail addresses. Timestamps are `"yyyy-mm-ddThh:nn:ss"` (server time) or `null`.

### stats.json

Written every `[Export] ExportIntervalMinutes` (5) and on `/zs_export`, when `JSONExportEnabled` (1), to `JSONExportPath`.

| Group | Keys |
| :--- | :--- |
| Top level | `format` (2), `generator`, `generated_at`, `version`, `total_players` (accounts), `total_maps` |
| `server` | `online` (humans on the server), `map`, `mode` (DM, PM, TM, CTF, RM, INF, HTF), `peak_online`, `peak_online_date`, `total_matches` (counted matches), `rating_system` (`elo`, `mmr`, `glicko2` or `openskill`), `season` (running season id), `season_end` |
| `players[]` (best `JSONExportTopCount` (50) of the points ranking) | `rank`, `id`, `name`, `tier` (league or tier), `points`, `rating` (Rating index for the current mode), `kdr`, `kills`, `deaths`, `selfkills`, `assists`, `headshots` (head hits, not kills), `accuracy_pct`, `headshot_pct` (head hits / hits), `playtime_sec`, `max_killstreak`, `damage_dealt`, `damage_received`, `damage_ratio`, `first_bloods` (the first kill of a match), `round_first_bloods` (of a Survival round), `first_damage`, `wins`, `loses`, `draws`, `caps`, `season_points`, `achievements` (count), `registered` (password set), `last_seen` |
| `players[]` distances | `longest_kill_px`, `longest_barret_px`, `avg_kill_dist_px` (whole pixels = meters x 14), `longest_kill_m`, `longest_barrett_m`, `avg_kill_dist_m` |
| `maps[]` (all maps, most played time first) | `id`, `map`, `plays` (counted matches), `kills`, `selfkills`, `playtime_sec` (seconds with statistics on), `caps`, `alpha_wins`, `bravo_wins`, `draws`, `avg_match_sec` (as `Avg Match`, 0 before the first measured match), `avg_players` (as `Avg Humans`), `fastest_cap_sec`, `votes_started`, `votes_won`, `voted_in`, `stayed_pct` (`null` before the first measured map end), `players_by_time` (ten numbers as `Over the match`, `null` for a tenth without data), `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec` (as `Range on this Map`, 5.6; 0 = none), `last_played` |
| `weapons[]` (weapons with kills, shots, hits or picks) | `name`, `kills`, `deaths`, `shots`, `hits`, `headshots` (head hits), `accuracy_pct`, `headshot_pct`, `damage`, `time_sec`, `damage_per_min`, `hits_per_kill`, `longest_kill_m`, `avg_kill_dist_m`, `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec` (5.6, every account together; 0 = none), `avg_ttk_sec`, `picks`, `picks_alpha`, `picks_bravo`, `picks_charlie`, `picks_delta`, `vest_kills` (the same totals as `!topweapons`) |
| `seasons[]` (last three archived) | `id`, `start`, `end`, `top[]` (first three: `place`, `name`, `season_points`, `points`) |

### players.json

Written with the same timer when `FullExportEnabled` (0), to `FullExportPath`. It is built a part every timer run (5.7) and replaces the file at once when complete (the parts go to `players.json.part`): `generated_at` is when it started, `total_players` counts the accounts then (an account removed while it is built is left out of `players[]`). Top level: `format` (2), `generated_at`, `total_players`, `players[]` with one object per account.

| Group | Keys |
| :--- | :--- |
| Identity and ranking | `id`, `name`, `rank` (0 if hidden), `tier`, `points`, `rating`, `league`, `registered`, `first_seen` (account creation), `last_seen` |
| Skill values | `skill_ffa`, `skill_team`, `skill_ctf`: value of `RankingSystem` for each family: Glicko-2 conservative value, OpenSkill ordinal, or MMR (with `mmr` and `elo`); start values when unrated. `mmr_ffa`, `mmr_team`, `mmr_ctf`: MMR of each family (the start value when unrated). |
| Combat | `kills`, `deaths`, `assists`, `selfkills`, `teamkills`, `shots` (max of shots and hits), `hits`, `hits_head`, `hits_body`, `hits_legs`, `damage_dealt`, `damage_received`, `best_streak`, `first_bloods`, `round_first_bloods`, `multi_kills` (only the 4th-kill medal), `knife_kills` (Combat Knife slot), `grenade_kills` (frag + cluster) |
| Distance and timing | `longest_kill_m`, `avg_kill_dist_m`, `avg_ttk_sec`, `kill_dist_n` and `ttk_n` (7.8.0: how many kills each of the two averages counts, so that a reader of several servers weighs them), `longest_life_sec`, `traveled_km`, `best_life_distance_m` |
| Time and activity | `playtime_sec`, `alive_sec`, `spectator_sec`, `days_played`, `protection_days` |
| Matches and objectives | `wins`, `loses`, `draws`, `rounds_won`, `rounds_lost`, `caps`, `returns`, `grabs`, `flag_hold_sec`, `fastest_cap_sec` |
| Season | `season` (the season stored on the account, which can be an older one), `season_points` |
| Cover, bases, balance | `through_cover_kills` (Cover (live)), `through_cover_shot_kills` (Cover (shot)), `base_defense_kills`, `base_attack_kills`, `forced_suicides`, `suicides_under_fire`, `balance_moves`, `balance_volunteers` |
| Healing and kits | `healed_hp` (regen + kits), `regen_hp` (regenerating polygons only), `heal_kits` (kits that healed), `kits` (every kit picked up), `kit_pickups{}` (the kits picked up by kind: `medical`, `grenade`, `cluster`, `vest`, `berserker`, `predator`, `flamer`) |
| Read from the server (5.6) | `collateral_kills`, `back_kills`, `back_deaths`, `longest_headshot_m`, `longest_bullet_flight_sec`, `longest_hit_m`, `avg_hit_dist_m`, `hit_dist_n` (7.8.0: how many hits that average counts), `avg_hit_flight_sec`, `avg_kill_flight_sec` (0 = none), `stance_shots[]` and `stance_hits[]` (four numbers each: standing, crouching, prone, in the air) |
| `achievements` | Names of the unlocked achievements. |
| `badges[]` | `season`, `place`. |
| `weapons{}` | Key = short weapon name in lower case (`socom`, `deagle`, `mp5`, `ak`, `aug`, `spas`, `ruger`, `m79`, `barrett`, `minimi`, `minigun`, `knife`, `saw`, `law`, `flamer`, `bow`, `flamebow`, `statgun`, `fists`, `nade`, `cluster`); includes weapons with time equipped, reload activity, damage dealt or damage received as well as weapons with shots, hits, kills or deaths. The boolean `accuracy_applicable` follows the same weapon rule as `!wep`. Values: `kills`, `deaths`, `shots` (at least hits), `hits`, `headshots` (head hits), `damage`, `time_sec`, `reloads` (reloads started), `reloads_finished`, `killed_reloading`, `avg_reload_sec` (as `Avg reload` of `!wep`, 0 without a timed reload), `longest_hit_m`, `avg_hit_dist_m`, `avg_hit_flight_sec`, `avg_kill_flight_sec` (5.6, 0 = none). The stored per-weapon values, without the 4.x larger-of rule. |
| `modes{}` | Key = `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf` (includes a mode with only play time, a draw or a capture). Values: `kills`, `deaths`, `wins`, `loses`, `draws` (5.8), `caps`, `time_sec`. |
| The whole record (5.8): fighting | `deaths_by_friendly`, `posthumous_kills`, `revenge_kills`, `avenger_kills`, `savior_kills`, `prone_kills`, `camp_kills`, `bink_recovery_kills`, `spawn_kills`, `spawn_deaths`, `air_kills`, `height_kills`, `vest_kills`, `explosion_multi_kills`, `knife_kills_life_best`, `barrett_long_kills`, `long_kills_100`, `shutdown_kills`, `finisher_kills`, `first_damage`, `damage_friendly`, `damage_friendly_received`, `longest_barrett_m`, `best_ttk_sec`, `jet_sec`, `dead_sec`, `comeback_wins`, `leave_losses`, `hits_unknown` |
| Sprees and feats (5.8) | `spree_kills`, `rampage_kills`, `dominating_kills`, `unstoppable_kills`, `godlike_kills`, `streaks[]` (50 numbers: the streaks that reached 1, 2 ... 50 or more kills), `multi{}` (the kills in a row of the Pointmatch announcer: `double`, `triple`, `multi`, `multi_x2`, `serial`, `insane`, `gimme_more`, `masta_killa`, `stop_it`, `mercy`, `cheater`), `pointmatch_extra_points`, `last_stands`, `clutches_won`, `dominations`, `revenge_feats`, `advance_rounds_won`, `advance_rounds_played` |
| Flags and teams (5.8) | `flags_dropped`, `flags_thrown`, `flagger_kills`, `flagger_kill_assists`, `savior_flagger_kills`, `flagger_teamkills`, `kills_with_flag`, `teamkills_with_flag`, `carrier_escort_kills`, `flag_juggles`, `contested_holds`, `caps_under_10s`, `alpha_caps`, `bravo_caps`, `alpha_team_caps`, `bravo_team_caps`, `teams{}` (`alpha`, `bravo`, `charlie`, `delta`: `wins`, `loses`, `rounds_won`, `rounds_lost`) |
| Friendly fire and special weapons (5.8) | `hits_friendly{}`, `hits_by_friendly{}`, `hits_self{}` (`hits`, `head`, `body`, `legs`); `knives{}` (`throws`, `throw_hits`, `throw_hits_self`, `throw_hits_friends`, `throw_hits_by_friends`, `stabs`, `stabs_friendly`, `stabs_by_friendly`), `chainsaw{}` (`time_sec`, `hurts`, `hurts_friendly`, `hurts_by_friendly`), `fists{}` (`hurts`, `hurts_friendly`, `hurts_by_friendly`), `flamer{}`, `grenades{}`, `clusters{}`, `m79{}`, `law{}`, `bow{}` (`shots`, `hurts`, `hurts_friendly`, `hurts_self`, `hurts_by_friendly`), `m2{}` (`hits`, `hits_friendly`, `hits_by_friendly`) |
| Modes, ratings, periods (5.8) | `rambo{}` (`rambo_kills`, `bow_kills`, `bow_pickups`, `bow_drops`, `kills_no_rambo`, `deaths_no_rambo`, `time_with_bow`, `time_without_bow`), `htf{}` (`points`, `team_points`, `alpha_points`, `bravo_points`, `alpha_team_points`, `bravo_team_points`, `time_with_flag`, `time_team_flag`, `time_no_flag`, `time_team_no_flag`), `ratings{}` (`ffa`, `team`, `ctf`: `glicko`, `glicko_rd`, `glicko_games`, `openskill`, `openskill_sigma`, `openskill_games`, `mmr`, `mmr_games`), `season_kills`, `season_deaths`, `season_caps`, `season_wins`, `season_time_sec`, `periods{}` (`day`, `week`, `month`: `current` - the period is the one of now -, `kills`, `deaths`, `points`, `caps`, `wins`, `headshots`, `time_sec`) |
| Climb, rivals, names (5.8) | `climb_runs`, `climb_finishes`, `climb_resets`, `climb_sec`; `top_victims[]` and `top_nemeses[]` (`id`, `kills`); `names[]` (the names played under, the most played first, at most 30: `name`, `time_sec`, `joins`, `first`, `last`). Per weapon also `hits_body`, `hits_legs`, `headshot_kills`, `damage_received`, `longest_kill_m`. |

### Webhooks

`[Webhook] Enabled`, `Url`, `Events` (`season,record`), `Format` (`json`, or `discord` for a text message of at most about 1900 characters). Posted with curl, not repeated on failure.

| Event | When | JSON keys |
| :--- | :--- | :--- |
| `export` | Every export run. | `event`, `generated_at`, `players` (accounts), `online`, `top[]` (first 10 of the points ranking: `rank`, `name`, `points`) |
| `match` | Every counted match. | `event`, `ended_at`, `map`, `mode`, `duration_sec`; team modes also `score` (Alpha, Bravo, Charlie, Delta) and `winner` (`alpha` ... `delta` or `draw`); `players[]`: up to 10 humans not spectating, most counted kills of the map first, with `name`, `team`, `kills` and `deaths` (counted this map) and `score` (scoreboard value) |
| `season` | A season was archived. | `event`, `id`, `start`, `end`, `top[]` (first 10: `place`, `name`, `season_points`, `points`, `kills`, `deaths`) |
| `record` | A new online peak that has not grown for 5 minutes. | `event`, `type` (`peak_online`), `players`, `date` |
| `players` | Somebody has been in a team for `PlayersAfterSeconds` (60) and nobody was before; once until nobody plays any more, at most every `PlayersPauseMinutes` (120). Accounts of `PlayersIgnore` count as nobody. | `event`, `server` (`Climb` or the mode), `map`, `count` (humans in teams), `names[]` (with `PlayersNames = 1`), `address` (`ServerAddress`, when set) |

### MySQL

`[MySQL] Engine = mirror` (and `mysql` / `mysql-primary` with `WebsiteTables = 1`): every `MirrorIntervalSeconds` (60) - the players on the server always, the others when they played since the last run, everybody once an hour: table `zs_players` (`profile_id`, `name`, `points`, `rank_pos`, `rating`, `kills`, `deaths`, `assists`, `headshots`, `shots`, `hits`, `wins`, `loses`, `caps`, `playtime_sec`, `last_seen`, and with `FullJson = 1` the players.json object in `data`), `zs_maps` (`map_id`, `name`, `plays`, `kills`, `caps`, `playtime_sec`, `last_played`, and with `FullJson = 1` the whole record of the map in `data` - 5.8: the keys of the `maps[]` of stats.json and `charlie_wins`, `delta_wins`, `round_wins{}`, `flags{}` (`grabs`, `returns`, `drops`, `thrown`, `caps`), `joins`, `leaves`, `kicks`, `joins_spectator`, `fastest_cap_by`, `comebacks`, `close_matches`, `aborted`, `loads`, `avg_cap_sec`, `avg_score`, `heal_regen_hp`, `first_played`, `last_loaded`, `rounds_end{}`, `kills_by_team[]`, `weapons[]` (`key`, `name`, `kills`, `picks`, `picks_alpha`, `picks_bravo`), `matchups[]` ([killer, victim, kills]), `heat{}` (`cell_px` 64, `cells[]`: [x, y, kills, deaths] of the cells of 64 x 64 pixels), `bounds[]`, `flag_bases{}`; sent with the maps played since the last pass, every map in a full pass) and `zs_server` (`accounts`, `peak_online`, `total_matches`, and with `FullJson = 1` the whole record of the server in `data` - 5.8: `peak_online`, `peak_online_date`, `peak_online_sec`, `total_matches`, `score_fixes`, `voided_captures`, `season{}`, `hourly[]` (24 player-seconds), `weekday_hour[][]` (7 x 24, 0 = Sunday), `weapons[]` (as stats.json, with `key`), `matchups[]`, `daily[]` (the last 180 days: `day`, `uniques`, `new_players`, `sessions`, `play_sec`, `peak_online`, `kills`), `seasons[]` (the ended ones with their best ten), `balance_prediction{}` (`matches`, `brier`, `bins[]`)). Every row carries `server_id` and `updated_at`. The Shared switches (see the README) fill more columns: `zs_players.steam_id` (the SteamID, or for an account without Steam `H:` and a hash of the HWID of its computer), and for the accounts that played since the last run `shared_data` (the record of the account without its login data: no password, e-mail, IP, HWID, SteamID, trusted computers or codes) and `shared_at` (`SharedProfiles`, `SharedRankings`); `zs_maps.shared_data` and `shared_at` for the maps played since the last run (`SharedMaps`); `zs_server.shared_data` (the server record), `shared_sum` (every account added up) and `shared_at` (`SharedWeapons`, `SharedServer`). After every pass the mirror reads what the other servers wrote since the last time, and every quarter of an hour it notices the rows they deleted. With `[Matrix] Enabled = 1` a flat table `zs_player_map_stats` is written the same way, one row per server, account and map: `server_id`, `account_id`, `map_name`, `matches`, `wins`, `losses`, `draws`, `rounds_won`, `rounds_lost`, `kills`, `deaths`, `assists`, `selfkills`, `teamkills`, `points`, `caps`, `shots`, `hits`, `headshots`, `damage_dealt`, `damage_received`, `playtime_sec`, `first_played`, `last_played`, `updated_at` - for a website, not shared between servers; rows pruned, reset or merged away here are deleted from it at the next full pass.

The state of the moment is in `zs_server_live`, one row per server, replaced each time: `sampled_at` (UTC), `ttl_seconds` (how long the sample is valid) and `data` (JSON, at most 60,000 bytes). It is written every `MirrorIntervalSeconds`; with `WebLiveChat = 1` or the live map of a climb server after every change, up to four times a second. What is not known or has no meaning in the mode is left out of `data`:

- `map`; `mode` (0 Deathmatch, 1 Pointmatch, 2 Teammatch, 3 Capture the Flag, 4 Rambomatch, 5 Infiltration, 6 Hold the Flag); `max` (places for players); `next` (the next map of the list).
- `ends`: when the time of the map runs out, as Unix time (UTC). It stays the same number while the map runs. No `ends` without a time limit and during a pause.
- `score`: Alpha, Bravo, Charlie, Delta; team modes only.
- `players[]`: the humans on the server: `id` (account), `name`, `status` (`playing`, `spectating`, or the mode of a running climb: `pure`, `save`, `coop`). Not on a climb server: `team` (1-4, 5 = spectator; team modes only), `kills` and `deaths` (counted this map, as in the webhook `match`).
- `chat[]` with `WebLiveChat = 1`: the last `WebLiveChatLines` lines of the public chat, whatever map they were written on, none older than seven days: `n` (number), `t` (Unix time), `name`, `text`, `spec` (1 = from a spectator), `web` (1 = written on the website) and `wid` (the start of the id it has there). After a restart of the server the lines of the last sample go on.
- `motion`, `objects[]` and the `x`, `y`, `frames`, `weapons`, `shots`, `colors` of a player: the live map of a climb server.

`[MySQL] Engine = mysql`: one database for every server (see the README). `zs_db_accounts` holds every account once: `id`, `steam`, `hwid_key` (for an account without Steam a hash of the HWID of its computer, which finds the account of that computer), `name`, `points`, `kills`, `deaths`, `playtime_sec`, `last_seen`, the complete record in `data` (binary; login data included - not for a website), and `version`, `seq`, `deleted`, `merged_into`, `updated_by` (the `ServerID` that wrote it last), `updated_at`. `zs_db_maps` (`name`, `id`, `plays`, `kills`, `playtime_sec`, `data`), `zs_db_server` (the server record), `zs_db_seasons` (the archived seasons), `zs_db_meta` (the change counter, the next account and map numbers, the servers that joined) and `zs_db_jobs` (which server did the daily balance and the season change). The player-on-map records of `[Matrix]` go into `zs_db_player_maps`, one row per account id and map name (`account_id`, `map_name`, `kills`, `deaths`, `playtime_sec`, `last_played` for a website, the complete record in `data`, `version`, `seq`, `deleted`, `updated_by`, `updated_at`), merged three-way like the accounts and maps; a record removed here (a prune, a reset, a merged-away account) keeps its row with `deleted = 1`.

What the Shared switches change in the headers: a profile with numbers of other servers says `[<n> servers]` after the name (n counts this server too); the player rankings say `of All Servers` (`Top Ranking of All Servers [Page p/P]`, `Top by K/D of All Servers ...`, `Top Today of All Servers ...`); the map lists `Top Maps of All Servers`, `!mapstats` `[ Map Statistics: <map> - <n> servers ]` (`- other servers` for a map played only there); the weapons `All Weapons Breakdown: all servers`, `Weapon: <weapon> - all servers`, `Top Weapons by <metrics> - all servers`; the server `Server Statistics & Activity Analytics - all servers` and `Server Activity: Week by Hour - all servers`.

### Developer API

`ZS_API_Get_Player_Stat(SlotID, StatID)` (account of the player in the slot; nothing while the player is on a registered account without having logged in) and `ZS_API_Get_Profile_Stat(ProfileID, StatID)` (any account) return these values as `Double`; 0 when there is no value. When the engine is busy, the call returns the value it read last for the same arguments.

| StatID | Value in the code |
| ---: | :--- |
| 0 | Points |
| 1 | Kills |
| 2 | Deaths |
| 3 | Kills / deaths; kills when there are no deaths |
| 4 | Rating index for the current mode (`RatingMode`) |
| 5 | Position in the points ranking (0 = not ranked) |
| 6 | Play time (s) |
| 7 | Headshot kills, all weapons |
| 8 | Hits x 100 / shots, at most 100 (uses the stored shots only; 0 without shots) |
| 9 | Flag captures |
| 10 | Assists |
| 11 | Clutches won |
| 12 | Best kill streak |
| 13 | Damage dealt |
| 14 | Damage received |
| 15 | Prone kills |
| 16 | Jet flight time (s) |
| 17 | Camp kills |
| 18 | Bink recovery kills |
| 19 | Streaks that reached 5 |
| 20 | Streaks that reached 10 |
| 21 | Streaks that reached 15 |
| 22 | Streaks that reached 20 |
| 23 | Streaks that reached 25 |
| 24 | Shut down kills |
| 25 | Finisher kills |
| 26 | Fastest capture (s, 0 = none) |
| 27 | Escort kills |
| 28 | Flag juggles |
| 29 | Contested holds |
| 30 | Longest kill (m) |
| 31 | Match wins |
| 32 | Match losses |
| 33 | Protection days |
| 34 | Season points stored on the account |
| 35 | Glicko-2 rating - ConservativeFactor x RD, family of the current mode (start values when unrated) |
| 36 | OpenSkill mu - 3 x sigma, family of the current mode (start values when unrated) |
| 37 | Account number (`#id`) |
| 38 | 1 when the account has a password |
| 39 | MMR, family of the current mode (start value when unrated) |

Other functions: `ZS_Is_Ready` (1 after loading), `ZS_Get_Api_Version` (29 since 7.0.0; a reader of the statistics needs 14 or later), `ZS_Get_Version` (7.7.0: the release, for example `7.7.0`), `ZS_API_Get_Player_Name(Slot)`, `ZS_API_Get_Player_Rank(Slot)` (points ranking position; 0 for a player not logged in to his registered account), `ZS_API_Get_Player_HUD(Slot)` (1 when `!hud` is on), `ZS_API_Get_Profile_Count` (accounts), `ZS_API_Get_Top_Player(Rank)` (name at that points ranking position), `ZS_API_Top_Player_Copy(Rank, Buf, Size)` (the same with the SteamID, for another library), `ZS_API_Top_Player_Copy2(Rank, Buf, Size)` (API 17: the same with the SteamID and the computer of the account), `ZS_API_Get_Server_Peak` (online record).

---

## Fight log

`[FightLog] Enabled` (0; 7.12.0): every death of a player by a player goes to the website's database (the copy to SQL: `[MySQL] Engine = mirror`, or `mysql` / `mysql-primary` with `WebsiteTables = 1`) with what `!lastfight` shows of it. It counts nothing new: the points, kills and deaths are the statistics' as before; the log keeps them fight by fight.

- **Which deaths.** By an enemy, by a teammate (`TeamKills` (1)) or by a killer who left, when the hit tells who he was. Not kept: deaths by a bot, by the world or by the player himself. `OnlyCounted` (0) = only the deaths the statistics counted (both players with an account, enough players, a counted round). A `[Climb]` server with `CountCombatStats = 0` keeps the log off.
- **A row** (`zs_fights`, one a death, numbered per server; the numbers only grow): `at_time`, `map_name`, `victim_id` / `victim_name` and `killer_id` / `killer_name` (the account, 0 = none; the name at the death), `kind` (1 enemy, 2 teammate, 5 the killer left), `weapon` (the game's number, 255 fists, -1 none), `flags` (1 counted by the statistics, 2 a hit after the killer's death, 4 distance estimated, 8 zone estimated, 16 vest, 32 bots took part), `zone` of the hit that killed (0 head, 1 body, 2 legs, 3 not told, -1 none), `dist_px` (14 px = 1 m) and `flight_ms` (65535 = not known), `dodge` (its class, 0 = none), `lost` / `gained` (the points of the victim and of the killer), `assists`, `life_ms`, `events` and `missed` (of the record), `bytes` and `detail`.
- **The record** (`detail`, format 1): who took part (account, name; bot, teammate, killer, assist), then the events from `[LastFight] BeforeSeconds` (10) before the death to `AfterSeconds` (4) after it: every hit and kill with its time, who, the weapon, the zones, damage and health, distance, flight, speed and dodge, and the notes of the HUD with their points - what `!lastfight` shows, for every death and not only the last one.
- **Limits.** `KeepDays` (90; 1-365) and `MaxSizeMB` (256; 64-16384): the log counts what it wrote (`SUM(bytes)` + 400 bytes a fight) and deletes the oldest fights while that passes 70% of `MaxSizeMB` or they are older than `KeepDays`, a few hundred at each pass of the copy. `/zs_status` shows the fights, the size, the oldest and the lost ones (refused by the database, or past the 2000 that wait while it is away).
- **On the map page (7.15.0).** Of the newest 50 000 fights of the server, those of the map: how far they ended (0-5, 5-10, 10-20, 20-30, 30-50, 50-75, 75-100 and 100+ m; measured and estimated apart, unknown counted aside) and the zone of the hit that ended them (head, body, legs on a figure; estimated apart, not told aside). Shown from 20 fights, the zones from 20 told.
- **Accounts.** A merge, a reset of a player (his fights keep his name without the account) and a reset of all players or of the server (the fights before it are deleted) reach the fights already written (`zs_fight_accounts`); the website reads from it the account a fight names now.

---

## Counted but only in exports or the API

These values are stored or used but no in-game command prints them:

| Value | Where it is available |
| :--- | :--- |
| Headshot kills of all weapons together | API StatID 7 (commands show headshot kills only per weapon as `HS Lethality`, and per period as `HS`) |
| Accuracy from stored shots only | API StatID 8 |
| Glicko-2 and OpenSkill values of the families other than the current one | `players.json` `skill_*` (only when that system is the `RankingSystem`) |
| Captures, losses per game mode | `players.json` `modes{}` (`caps`, `loses`) |
| Scoreboard score and team scores of a match, match duration | `match` webhook |
| Per-weapon values without the 4.x larger-of rule | `players.json` `weapons{}` |
| Weapon picks of Charlie and Delta per weapon, as numbers for every team | `stats.json` `weapons[]` (`picks_alpha` ... `picks_delta`); `!wep` shows Charlie/Delta together |

These counters are stored with every account or map but are not printed in the game; the JSON export (`/zs_export`, the website) carries the ones marked *export*:

| Stored value | What is counted |
| :--- | :--- |
| `AlphaScore`, `BravoScore` | Captures made while on Alpha or Bravo (*export* `alpha_caps`, `bravo_caps`). |
| `AlphaTeamScore`, `BravoTeamScore` | CTF captures of a teammate while on Alpha or Bravo (*export* `alpha_team_caps`, `bravo_team_caps`). |
| `CharlieWins`, `DeltaWins` | Team match wins on Charlie or Delta (in the game only used to decide whether a row of `!otherstats` is shown; *export* `teams.charlie.wins`, `teams.delta.wins`, and for a map `charlie_wins`, `delta_wins`). |
| `CharlieLoses`, `DeltaLoses` | Team match losses on Charlie or Delta (*export* `teams.charlie.loses`, `teams.delta.loses`). |
| `RoundsAlphaWins` ... `RoundsDeltaLoses` (8 counters) | Survival round wins and losses per team (*export* `teams.<team>.rounds_won`, `rounds_lost`). |
| `ShotsHitsByFriendlyHead/Body/Leg` | Friendly hits received, by zone. |
| `ShotsHitsSelfHead/Body/Leg` | Self hits, by zone. |
| `KnivesThrowsHitsByFriends`, `KnivesStabsByFriendly`, `ChainsawHurtsByFriendly`, `FlamethrowerHitsByFriendly`, `HandsHurtsByFriendly`, `NadeHurtsByFriendly`, `ClusterNadesHurtsByFriendly`, `M79HurtsByFriendly`, `M72LAWHurtsByFriendly`, `BowFlamedArrowsHurtsByFriendly`, `M2MGHitsByFriendly` | Friendly damage events received from each special weapon. |
| `BowFlamedArrowsShots` | Flamed Arrows shots. |
| HTF `TeamPointsScored`, `AlphaPointsScored`, `BravoPointsScored`, `AlphaTeamPointsScored`, `BravoTeamPointsScored` | HTF points of the own team (all members), and the carrier and team points split by Alpha and Bravo. |
| HTF `TimeWhenNotHaveFlag`, `TimeWhenTeamNotHaveFlag` | HTF seconds alive without the flag, and while the own team had no carrier. |
| Game mode draws | Draws per mode. |
| Glicko-2 deviation and volatility, OpenSkill mu and sigma | Only the combined values are shown. |
| Achievement unlock dates | Date and time of each unlock. |
| Name history: first-use date, spectator time per name | Kept for every stored name. |
| Season archive `Rating` | The Rating index of each archived account, for the mode of its main family (as for leagues). |
| Map area (`MinX`, `MinY`, `MaxX`, `MaxY`) | The extent of all position samples on the map. |
| Server daily records: unique players, sessions, player seconds, online peak, kills (366 days) | Only the new players of the last 7 days are used (`!server`). |
| Server hit-zone model | Positions of classified hits, used to estimate zones of other weapons. |

---

## Changed in 5.6: the server read directly

With `[Bridges]` (all three switches on by default, see the README) the library reads the running server itself. Without them - switched off, or on a server the library does not recognise - everything is counted as in 5.5. What changes:

- **Hit zones** are the body part the server's own hit test chose for the hit (after its ping compensation), for every weapon: the Barrett's zones are no longer a guess of the hit model, a hit through a vest or on a berserker has its zone, and so has damage another script changed. The zone the damage names is only compared with it (`/zs_perf`: `zones where the damage tells it too`). `!lastfight` shows no `~head` any more.
- **Shots** come from the hook in the server's `CreateBullet`, one per bullet: every pellet of the Spas-12 and both bullets of the Desert Eagles are fired, not worked out from the ammunition; frag and cluster grenades are told apart without the cluster kit, thrown knives need no look at the bullets, and the stationary gun's shots are counted for its own weapon line (`!wep m2`; it stays outside the overall accuracy). The ammunition now tells only the reloads.
- **Bullets of scripts** (mines, guided rockets, extra shots of Basic-Extended ...) do not pass the hook. Their hits count as damage and their kills as kills, but they are no hits of the accuracy and have no zone, and a kill by one has no bullet flight, no collateral and no Cover (shot). In 5.5 such hits raised the accuracy.
- **Kill distance** is measured from where the lethal bullet was made (its `Initial`) to where it hit - the number of the server's own `You killed` message - for every weapon, also grenades, M79 and LAW; `!lastfight` measures every hit so, also a bot's, without `~`.
- **Cover (live)** casts three lines from the killer's eyes to the victim's head, chest and hips on the walls of the map file (`MapGeometry`) and counts the kill when none is clear (5.5: one line between the two players' positions). **Cover (shot)** is answered at once by the library, also on its map file.
- **Bots in survival rounds**: their lives are read from the server, so a team stands while one of its bots lives, and a DM/PM/RM round a bot outlives is won by nobody; Infiltration counts the rounds won against bots as the other team modes do.
- **New**: `Collaterals`, `Back Kills` and `Back Deaths`, `Longest Headshot`, `Longest Air Time` (the bullet flight of a kill) and `Accuracy by stance` in `!otherstats` and `!mapplayerotherstats`; the `!topby` metrics 168-176; the `players.json` keys of the same. They are counted only while the bridges run.
- **New, the hits measured like the kills**: `Longest Hit` and `Avg Hit Dist` (from where the bullet was made to where it hit an enemy), `Avg Hit Air` and `Avg Kill Air` (how long the bullets of the hits and of the kills flew) in `!otherstats`, `!mapplayerotherstats` (the averages), `!wep` and `!serverwep` (per weapon); the `!topby` metrics 177-180 and the weapon metrics 34-37 (`longesthit`, `hitdist`, `hitair`, `killair`); the `players.json` keys of the account and its weapons and the `stats.json` keys of the weapons. An average is kept as a sum and a count - two numbers, whatever the number of shots. Only while the bridges run; the hits and kills before have none.
- **New, the same per map**: `Range on this Map` in `!mapstats` and the map metrics 33-36 of `!topmapsby` (the maps' own counters: which maps are fought from farthest away); the weapons of a map with the range of each in `!mapweapstats` (also the flags `hitdist`, `longesthit`, `hitair`, `killair`), `!mapwep` and `!mapplayerweapstats` (the players' records of the map); `Longest Hit` in `!mapplayerotherstats`; the `stats.json` keys of the maps.

---

## Changed in 5.7

What counts differently since 5.6 (the README lists every change of the release):

- **`/pause`**: a paused second counts nothing - no time played, alive, spectating, with a weapon or a flag, no length of the match - and the windows of inactivity, camping, assists, multi kills and spawn kills skip the pause.
- **`/recompile` in the middle of a map** goes on with the match: the score so far gives no round won or lost and no Hold the Flag points, the first kill after it is no second `FIRST BLOOD!`, and the map gets no `Loads` (`MF_RUNNING` of the reserved map event). The match length and the players over the match count from the `/recompile`, as before. The time on the names of the players online is added every 5 minutes and when the script stops, so `Most played` of `/zs_status` loses nothing at a `/recompile` and at most 5 minutes at a crash.
- **Kills by scripts in survival**: a hit of 4000 on oneself from a script (`Player.Damage`, Basic-Extended's `/slay`, `/killall`, bleeding out) is a real death and a selfkill; only the server's own hit at the end of a round or in the tick of a team change is the server's kill.
- **Kill distance of a script's bullet**: a bullet made within 2 m of the victim (Basic-Extended finishing a bleeding or downed player) gives the kill no distance and no `< 10 m` kill of the weapon; one made farther away (the Javelin, from its launcher) is measured from there.
- **Rankings by metrics**: a share or an average below its [minimum](#minimum-samples) is `-` and listed last.
- **`MemoryReads` without `ServerHook`**: the hits and kills are measured from where their bullet was made also with `ServerHook = 0` (5.6 gave them no origin then: no hit distance, no air time, no collateral).
- **Hits of a weapon with a zone modifier of 0** in `weapons.ini` count (5.6 stopped at a division by zero and lost them).
- **The input queue** keeps all published events in FIFO order in RAM until the statistics worker can process them.
- **Per-map data**: `[Matrix] MatrixMapPruneDays` (0 = never) prunes the records of maps an account left and the rivals it no longer meets.
- **Points of the session and the match** (`Points` of `!session`, `Pts Delta` of `!status`) stay what the player won or lost by playing when an admin resets or merges the account or a new season resets the points.

Every measured Climb finish with an account is recorded from this release onward. Historical finishes kept only as counters cannot be reconstructed. `!topruns` ranks saved runs on the map by time. `!topmeall` lists the same history for one player. Rejected runs are excluded.
