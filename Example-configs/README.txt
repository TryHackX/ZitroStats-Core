ZitroStats - example settings
=============================

Short files for the usual kinds of server. Each holds only the settings that kind of server
needs, with a line above them that says why; settings.example.ini describes every setting. The
server never reads this folder.

For Climb, or for accounts shared by servers that keep their own statistics, run install.py game
with --mode climb or --mysql-primary and a --server-id of its own: INSTALL.md has the steps.


How to use one
--------------

1. The game mode itself is set in the server's soldat.ini, not here: GameStyle (0 deathmatch,
   1 pointmatch, 2 teammatch, 3 CTF, 4 rambomatch, 5 infiltration, 6 hold the flag),
   Survival_Mode and Realistic_Mode. An example only fits ZitroStats to that mode.
2. Open scripts/ZitroStats-Core/settings.ini of your server (keep a copy of it) and write the
   lines of the example into it, each into the section of the same name in place of the line
   with the same key; a section that is not there yet goes in with its name. Do not copy the
   example over your settings.ini: the database, the password and the mode set there would be
   gone. Only a new server without the installer can start from an example alone - what it does
   not say has its default then.
3. The Level lines of [Sprees] go in together, in place of all the Level lines you have: the
   first one clears the built-in list.
4. Type /zs_reload in the game or in the server console. The admins hear "Settings reloaded.";
   a line that could not be used is named in the console ("settings.ini: ..."). After the lines
   of several-servers-mysql.ini restart the server.

Settings that are always yours: [Admin] ConfirmPassword (without it /yes confirms nothing; not
the server's admin password), [Messages] ContactText (the answer of !contact), and the Host,
Database, User, Password and ServerID of [MySQL] - every server of a database its own ServerID.
[Mail] and [Webhook] are only for e-mail codes and for posts to a website or to Discord. Never
publish a settings.ini with your passwords in it.


What each file sets
-------------------

file                               Balance  Filter  Streaks  Aborted  Bink  Engine
(settings.example.ini)             1        0       3-30     0        35    local
deathmatch.ini                     0        1       5-50     .        .     .
deathmatch-survival-realistic.ini  0        .       .        1        15    .
ctf.ini                            1        1       .        .        .     .
ctf-survival-realistic.ini         1        .       .        1        15    .
teammatch.ini                      1        1       5-50     .        .     .
infiltration.ini                   1        1       .        .        .     .
hold-the-flag.ini                  1        1       .        .        .     .
pointmatch.ini                     0        1       5-50     .        .     .
rambomatch.ini                     0        1       5-50     .        .     .
several-servers-mysql.ini          .        .       .        .        .     mysql
website-mirror.ini                 .        .       .        .        .     mirror

. = not set there: your value, or the default. Balance = [Balance] Enabled, Filter = [MapVote]
FilterByGameStyle, Streaks = the kills of the first and the last level of [Sprees], Aborted =
[Matches] CountAbortedMatches, Bink = [Mechanics] BinkDamage, Engine = [MySQL] Engine
(website-mirror.ini also has FullJson = 1).

- FilterByGameStyle goes by the start of the map names (ctf_, inf_, htf_; other names are for
  deathmatch, pointmatch, teammatch and rambomatch). The RSCS examples leave it out: RSCS maps
  are played in deathmatch and in CTF, and the filter would hide them in one of the two.
- A game mode on several servers: the lines of the mode and those of several-servers-mysql.ini
  (or website-mirror.ini).
