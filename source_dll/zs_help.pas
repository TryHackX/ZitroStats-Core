unit zs_help;

{ The commands behind !zitro, one table: how each is typed, what it does in a sentence, the topic it
  belongs to, more words to find it by, its other names and what it needs to be there - and the
  search through them. It knows no engine: what this server and this player have, and the printing,
  are in zs_cmd_help.inc (zs_commands).

  In a usage name* must be given, [name] may be left out and a|b is either; HELP_LETTERS says what the
  short names mean. The order of the rows of a topic is the order of the help, the most useful first.
  A new command needs a row here: tests/test_help.pas compares the table with the name lists of
  zs_commands, runs every row and measures its line. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils;

type
  { what a command needs to be there: the server, a switch of its settings, the mode played, who asks }
  TCmdNeed = (
    cnClimb,          { a climb server }
    cnMapTop,         { ... whose !top lists the times of the map ([Climb] TopCommand = map) }
    cnNoFights,       { ... that counts climbing only (CountCombatStats = 0) }
    cnFights,         { any other: kills and deaths count }
    cnReplays, cnTele, cnReview,        { [Climb] ReplayBots, Tele; the runs are decided in the game }
    cnHud, cnMatrix, cnPlayerHeat, cnLastFight, cnSeasons, cnInbox,
    cnTeamMode,       { a mode with teams }
    cnTeams,          { ... and the team balance (no climb server) }
    cnPM, cnRM,       { Pointmatch, Rambomatch }
    { the commands of [MapVote] that answer }
    cnVote, cnNextMap, cnLastMap, cnRandomMap, cnMap, cnVoteMap, cnSlashVoteMap, cnMaps, cnAllMaps, cnSearchMap,
    cnFlagReset, cnLists,
    cnPlayer,         { a player asks, not the server console }
    cnPassword,       { ... without Steam: the account may have a password }
    cnNewAccount,     { ... and has none }
    cnLoggedIn,       { ... and has one, and the player is logged in }
    cnMail, cnDropPassword,
    cnAdmin);
  TCmdNeeds = set of TCmdNeed;

  { the topics in the order of the help; those of a climb server come first }
  TCmdTopic = (ctNone, ctRun, ctTime, ctTop, ctStats, ctMap, ctVote, ctWeapon, ctRival, ctTeam, ctServer, ctAccount,
    ctPage, ctAdmin, ctReset, ctReview);
  TCmdTopics = set of TCmdTopic;

  TCmdHelp = record
    Use: AnsiString;          { as it is typed, the command first: !topby m* [pg] }
    What: AnsiString;         { what it does; <key> = the key that saves too ([Climb] SaveKey) }
    Home: TCmdTopic;          { the topic !zitro all lists it under }
    Also: TCmdTopics;         { the other topics it answers to }
    Needs: TCmdNeeds;
    Words: AnsiString;        { more words to find it by }
    Others: AnsiString;       { its other names }
    Places: AnsiString;       { its names that take a place of the ranking instead of a player (!statsi 3) }
    { where a server has all of Kind the command is this instead ('' and ctNone: as above). With a topic of
      its own it is about something else there, so Words do not lead to it }
    Kind: TCmdNeeds;
    KindUse, KindWhat: AnsiString;
    KindHome: TCmdTopic;
  end;
  TCmdHelps = array of TCmdHelp;

  { where a command typed on the website runs (zs_engine_webcmd.inc) }
  TWebKind = (
    wkNone,                   { no command of ours }
    wkPublic,                 { it only shows what everybody in the game may ask for }
    wkGame,                   { of a player in the game: votes, saves, replays, the own screen }
    wkAccount,                { passwords and the account: never from a chat }
    wkAdmin,                  { an admin of the website may run it ([MySQL] WebCommands = 2) }
    wkPanel);                 { it deletes, or wants the confirm password: the panel or the console }

const
  { Word: what is typed after !zitro; More: other words that mean the topic }
  HELP_TOPICS: array[TCmdTopic] of record
    Word, Title, More: AnsiString;
  end = (
    (Word: ''; Title: ''; More: ''),
    (Word: 'run'; Title: 'Your run'; More: 'climb climbing bieg wspinaczka'),
    (Word: 'time'; Title: 'Times and records'; More: 'record czas czasy rekord rekordy'),
    (Word: 'top'; Title: 'Rankings'; More: 'ranking best najlepsi'),
    (Word: 'stats'; Title: 'You and others'; More: 'statistics player profile statystyki statystyka gracz gracze'),
    (Word: 'map'; Title: 'Maps'; More: 'mapa mapy'),
    (Word: 'vote'; Title: 'Votes'; More: 'voting glosowanie glosuj'),
    (Word: 'weapon'; Title: 'Weapons'; More: 'gun bron bronie'),
    (Word: 'rival'; Title: 'Rivals, map by map'; More: 'enemy duel rywal rywale przeciwnik'),
    (Word: 'team'; Title: 'Teams'; More: 'balance druzyna druzyny'),
    (Word: 'server'; Title: 'Server and help'; More: 'serwer pomoc'),
    (Word: 'account'; Title: 'Your account'; More: 'password konto haslo'),
    (Word: 'page'; Title: 'Pages of a list'; More: 'strona strony'),
    (Word: 'admin'; Title: 'Admin: the library'; More: ''),
    (Word: 'reset'; Title: 'Admin: accounts'; More: ''),
    (Word: 'review'; Title: 'Admin: climb'; More: ''));

  { what the short names of the usages mean, said only under usages that have them; <m>, <flag> = the
    command whose help lists them }
  HELP_LETTERS: array[0..31] of record
    Letter, Means: AnsiString;
  end = (
    (Letter: 'p'; Means: 'p = player name or #id'),
    (Letter: 'p2'; Means: 'p2 = the other player'),
    (Letter: 'map'; Means: 'map = map name'),
    (Letter: 'w'; Means: 'w = weapon (ak)'),
    (Letter: 'm'; Means: 'm = sort by (<m> help)'),
    (Letter: 'flag'; Means: 'flag = order (<flag> help)'),
    (Letter: 'n'; Means: 'n = place'),
    (Letter: 't'; Means: 't = text'),
    (Letter: 'season'; Means: 'season = number (!seasons)'),
    (Letter: '#season'; Means: '#season = e.g. #3 (!seasons)'),
    (Letter: 's'; Means: 's = server slot'),
    (Letter: '#id'; Means: '#id = account number'),
    (Letter: 'nr'; Means: 'nr = list number'),
    (Letter: 'save|coop'; Means: 'save, coop = that mode (else PURE)'),
    (Letter: 'wr'; Means: 'wr = record'),
    (Letter: 'pb'; Means: 'pb = your best'),
    (Letter: 'run'; Means: 'run = run number'),
    (Letter: '#run'; Means: '#run = run number'),
    (Letter: 'id'; Means: 'id = account number'),
    (Letter: 'pw'; Means: 'pw = password'),
    (Letter: 'npw'; Means: 'npw = new password'),
    (Letter: 'mail'; Means: 'mail = e-mail address'),
    (Letter: 'code'; Means: 'code = from the e-mail'),
    (Letter: 'cpw'; Means: 'cpw = confirm password'),
    (Letter: 'team'; Means: 'team = alpha, bravo, charlie, delta, spec'),
    (Letter: 'kind'; Means: 'kind = normal, nade, coop, broken'),
    (Letter: 'sec'; Means: 'sec = seconds'),
    (Letter: 'd'; Means: 'd = days'),
    (Letter: 'd2'; Means: 'd2 = days (maps)'),
    (Letter: 'f'; Means: 'f = file (/zs_backups)'),
    (Letter: 'why'; Means: 'why = reason'),
    (Letter: 'pg'; Means: 'pg = page'));

  { Soldat's own commands of an admin that the website has; the library carries them out (zs_engine_webcmd.inc) }
  WEB_SERVER: array[0..7] of record
    Use, What: AnsiString;
  end = (
    (Use: '/players'; What: 'who is on the server: slot, team, kills, account'),
    (Use: '/say t*'; What: 'a line of the admin to everybody in the game'),
    (Use: '/pm p* t*'; What: 'a line of the admin to one player'),
    (Use: '/map map*'; What: 'change the map now'),
    (Use: '/nextmap'; What: 'go to the next map of the list now'),
    (Use: '/restart'; What: 'start this map again'),
    (Use: '/kick p*'; What: 'throw a player out of the server'),
    (Use: '/ban p* time* [why]'; What: 'ban a player: 30m, 12h or 7d'));

var
  { every command once; read only after the start of the program }
  CMD_HELP: TCmdHelps;

{ the command of a usage with its ! or /: "!topby m* [pg]" is !topby }
function HelpCommand(const Use: AnsiString): AnsiString;
{ every name of a row without ! or /: the command, its other names, the ones that take a place }
function HelpNames(const H: TCmdHelp): TStringArray;
{ a row as a server with Has has it }
function HelpHere(const H: TCmdHelp; const Has: TCmdNeeds): TCmdHelp;
{ a word as the search compares it: small letters, without ! or /, without the signs of Polish letters
  and the s of a plural (maps = map) }
function HelpWord(const S: AnsiString): AnsiString;
{ the topic a word means (as HelpWord gives it), ctNone = none }
function HelpTopicOf(const Word: AnsiString): TCmdTopic;
{ how well a row answers a word: 0 = its topic, then its names, its search words and its sentence (from two
  letters on); -1 = not at all. Topic: the topic the word means here, ctNone = none }
function HelpScore(const H: TCmdHelp; const Word: AnsiString; Topic: TCmdTopic): LongInt;
{ how far a word is from the closest name of a row in letters to change, MaxInt = not close }
function HelpNearness(const H: TCmdHelp; const Word: AnsiString): LongInt;
{ a short name of HELP_LETTERS stands among the arguments of a usage }
function HelpHasLetter(const Use, Letter: AnsiString): Boolean;
{ what the website may do with a command; one this list does not name is refused }
function HelpWebKind(const H: TCmdHelp): TWebKind;
{ ... with a command by any of its names, spelled as NormalizeCommand gives it without ! or /. Admin: typed as an
  admin's command (/bal on is another one than !bal) }
function WebKindOf(const Name: AnsiString; Admin: Boolean): TWebKind;

implementation

uses
  Math, zs_util;

{ ---------------- the table ---------------- }

{ a command; AlsoIn and Elsewhere say more about the one added last }
procedure Cmd(Home: TCmdTopic; const Use, What: AnsiString; const Needs: TCmdNeeds = []; const Words: AnsiString = '';
  const Others: AnsiString = ''; const Places: AnsiString = '');
var
  H: ^TCmdHelp;
begin
  SetLength(CMD_HELP, Length(CMD_HELP) + 1);
  H := @CMD_HELP[High(CMD_HELP)];
  H^ := Default(TCmdHelp);
  H^.Home := Home;
  H^.Use := Use;
  H^.What := What;
  H^.Needs := Needs;
  H^.Words := Words;
  H^.Others := Others;
  H^.Places := Places;
  { !zitro admin finds every command of the admins }
  if cnAdmin in Needs then
    H^.Also := [ctAdmin];
end;

{ it answers to these topics as well }
procedure AlsoIn(const Topics: TCmdTopics);
var
  H: ^TCmdHelp;
begin
  H := @CMD_HELP[High(CMD_HELP)];
  H^.Also := H^.Also + Topics;
end;

{ what it is on a server that has all of Kind; '' and ctNone: the same }
procedure Elsewhere(const Kind: TCmdNeeds; const Use, What: AnsiString; Home: TCmdTopic = ctNone);
var
  H: ^TCmdHelp;
begin
  H := @CMD_HELP[High(CMD_HELP)];
  H^.Kind := Kind;
  H^.KindUse := Use;
  H^.KindWhat := What;
  H^.KindHome := Home;
end;

procedure BuildTable;
begin
  { !top first, whatever it lists: the times of the map on a climb server with TopCommand = map }
  Cmd(ctTop, '!top [pg|p|m]', 'the best players by points; with a name: around that player', [],
    'punkty topall topplayers');
  Elsewhere([cnMapTop], '!top [save|coop] [map] [pg]', 'the best times of this map, or of another one', ctTime);

  { ---- a climb server: the run ---- }
  Cmd(ctRun, '!mode [pure|save]', 'PURE = no saves, SAVE = with saves; a change starts over', [cnClimb], 'tryb');
  Cmd(ctRun, '!r', 'start again; the R key (reload) does it too', [cnClimb], 'restart again respawn nowa', 'reset');
  Cmd(ctRun, '!s', 'SAVE mode: save where you stand<key>', [cnClimb], 'zapisz', 'save');
  Cmd(ctRun, '!l', 'SAVE mode: back to your last save; the R key does it too', [cnClimb], 'wczytaj', 'load');
  Cmd(ctRun, '!prev', 'SAVE mode: drop the last save, back to the one before', [cnClimb], 'previous undo cofnij');
  Cmd(ctRun, '!race [wr|pb|off]', 'a marker shows where the record (or your best) was by now', [cnClimb]);
  Cmd(ctRun, '!trail [wr|pb|off]', 'dots along the way of the record (or of your best)', [cnClimb], 'route trasa droga');
  Cmd(ctRun, '!ghost [pb|wr|off]', 'a bot runs your best (or the record) along with you', [cnClimb, cnReplays], 'duch');
  Cmd(ctRun, '!replay [wr|pb|#run|p]', 'a bot shows a run of this map; also: pause, restart, stop', [cnClimb, cnReplays],
    'demo watch powtorka');
  Cmd(ctRun, '!watch', 'go to the spectators and watch your replay', [cnClimb, cnReplays]);

  { ---- a climb server: the times ---- }
  Cmd(ctTime, '!wr [map]', 'the record of this map and the second best', [cnClimb], 'world');
  Cmd(ctTime, '!pb [save|coop] [p]', 'your best time here, its place and the gap to the record', [cnClimb], 'personal');
  Cmd(ctTime, '!mytimes [recent] [save|coop] [p] [pg]', 'all your finishes on this map; recent = your typical time',
    [cnClimb], 'history typical', 'topmeall');
  Cmd(ctTime, '!topruns [save|coop] [map] [pg]', 'every finish on a map, the fastest first', [cnClimb], 'history all');
  Cmd(ctTime, '!recent [pg]', 'the last personal bests on this server', [cnClimb], 'new ostatnie nowe');
  Cmd(ctTime, '!times [save|coop] [map] [pg]', 'the best times of a map', [cnClimb]);
  Elsewhere([cnMapTop], '', 'the best times of a map, the same as !top');
  Cmd(ctTime, '!coop [run]', 'a coop map: who carried the flag, or the parts of a run', [cnClimb], 'squad druzyna');
  Cmd(ctTime, '!coopme run* run*', 'your part in two coop runs, side by side', [cnClimb], 'compare');
  Cmd(ctTime, '!routeinfo', 'whether the route changed since your best time here', [cnClimb],
    'checkpoints compare trasa');

  { ---- rankings ---- }
  Cmd(ctTop, '!climbtop [save|coop] [pg|p]', 'the best climbers by the points of their times', [cnClimb],
    'punkty topall topplayers', 'ctop');
  Cmd(ctTop, '!topday [pg|m]', 'the best players of today; with m: sorted by it', [], 'daily dzis dzisiaj');
  Cmd(ctTop, '!topweek [pg|m]', 'the best players of this week; with m: sorted by it', [], 'weekly tydzien');
  Cmd(ctTop, '!topmonth [pg|m]', 'the best players of this month; with m: sorted by it', [], 'monthly miesiac');
  Cmd(ctTop, '!topseason [season] [m]', 'the best of this season, or of an older one by its number', [cnSeasons],
    'sezon', 'topseasons topseazons');
  Cmd(ctTop, '!topby m* [pg]', 'the best players by what you choose, e.g. kills or accuracy', [],
    'sort metric deaths kdr acc headshots caps flags time');
  Elsewhere([cnNoFights], '', 'the best players by what you choose, e.g. climbmaps');
  Cmd(ctTop, '!topo', 'the players on the server now, the best first', [], 'online teraz', 'toponline');
  Cmd(ctTop, '!topme [p]', 'the ranking around you, or around a player', [], 'my place miejsce');
  Elsewhere([cnMapTop], '!topme [save|coop] [p] [pg]', 'your finishes on this map, the same as !mytimes', ctTime);
  Cmd(ctTop, '!toppoints [pg|p|m]', 'the same as !top', [], 'punkty', 'topp ranking topplayers topall');
  Elsewhere([cnMapTop], '', 'the best players by points; with a name: around that player');
  Cmd(ctTop, '!topdayby m* [pg]', 'the best of today by what you choose, e.g. kdr', [], 'daily sort metric dzis');
  Elsewhere([cnNoFights], '', 'the best of today by what you choose, e.g. finishes');
  Cmd(ctTop, '!topweekby m* [pg]', 'the best of this week by what you choose', [], 'weekly sort metric tydzien');
  Cmd(ctTop, '!topmonthby m* [pg]', 'the best of this month by what you choose', [], 'monthly sort metric miesiac');
  Cmd(ctTop, '!topseasonby [#season] m* [pg]', 'the best of a season by what you choose', [cnSeasons],
    'sort metric sezon');
  Cmd(ctTop, '!seasons [pg]', 'every season: its number, its dates and the best three', [cnSeasons], 'sezon sezony');
  Cmd(ctTop, '!topskill [pg]', 'players by skill rating: MMR, Glicko-2 or OpenSkill', [cnFights], 'elo', 'toprating');
  Cmd(ctTop, '!topi n*', 'the ranking around a place', [], 'position miejsce');
  Cmd(ctTop, '!topid [s|#id]', 'the ranking around the player in a slot of the server');

  { ---- players ---- }
  Cmd(ctStats, '!stats [p]', 'your numbers, or a player''s: kills, deaths, accuracy, rank', [], 'score kdr', '',
    'statsi');
  Elsewhere([cnClimb], '', 'your climbing, or a player''s: points, maps, records, finishes');
  Cmd(ctStats, '!rank [p]', 'your place in the ranking, or a player''s', [], 'position points miejsce punkty', '',
    'ranki ranknum');
  Cmd(ctStats, '!climb [p]', 'a climber: points, place, maps finished, records, attempts', [cnClimb], '', 'cstats');
  Cmd(ctStats, '!session [p|rate]', 'this visit: kills, points, time; rate = per hour', [], 'visit sesja czas czasy', 'today',
    'sessioni');
  Elsewhere([cnClimb], '!session [p]', 'this visit: attempts, finishes, time online');
  Cmd(ctStats, '!lastfight [1-3]', 'your last deaths: who hit you, with what and from how far', [cnLastFight],
    'killer smierc');
  Cmd(ctStats, '!achievements [p]', 'the achievements and season badges you have', [], 'medal osiagniecia',
    'ach badges', 'achievementsi achi badgesi');
  Cmd(ctStats, '!achlist [p]', 'every achievement and what it takes', [], 'osiagniecia', 'achievementslist',
    'achlisti achievementslisti');
  Cmd(ctStats, '!spree [p]', 'kill streaks and multi-kills', [cnFights], 'seria medal record rekord rekordy',
    'pointmatch pm', 'spreei');
  Elsewhere([cnPM], '', 'kill streaks, multi-kills and the flag bonus of Pointmatch');
  Cmd(ctStats, '!rambo [p]', 'Rambomatch: kills with the bow and time with it', [cnFights, cnRM], 'luk', '', 'ramboi');
  Cmd(ctStats, '!otherstats [p]', 'every detail: aim, damage, movement, flags, medals', [cnFights],
    'more healing kits szczegoly', '', 'otherstatsi');
  Cmd(ctStats, '!status [p]', 'play time, first and last visit, the kind of account', [], 'seen czas czasy konto', '',
    'statusi');
  Elsewhere([cnNoFights], '', 'time climbed, first and last visit, the kind of account');
  Cmd(ctStats, '!zs_search t*', 'find a player by a part of the name', [], 'nick szukaj', 'zssearch');
  Cmd(ctStats, '!hud', 'show or hide your line on the screen: rank and points', [cnHud], 'ekran');
  Elsewhere([cnClimb], '', 'show or hide your line on the screen: mode, time, record');
  AlsoIn([ctRun]);

  { ---- maps ---- }
  Cmd(ctMap, '!map [map]', 'the current, next and last map; with a name: vote for it', [cnMap], 'now teraz nastepna');
  AlsoIn([ctVote]);
  Cmd(ctMap, '!maps [pg|map]', 'the maps list of the server; with a name: where it is', [cnMaps], 'rotation lista',
    'maplist');
  Cmd(ctMap, '!mapinfo [map|attempts]', 'this map: difficulty, record; attempts = what counts as one', [cnClimb],
    'tier rekord');
  Cmd(ctMap, '!mapstats [map]', 'this map: play time, the best players, the weapons', [], 'info');
  Elsewhere([cnClimb], '', 'the same as !mapinfo');
  Cmd(ctMap, '!topmaps [pg|map]', 'the most played maps', [], 'popular', 'topmapsp');
  Elsewhere([cnClimb], '', 'the maps with the most finishes, and their records');
  AlsoIn([ctTop]);
  Cmd(ctMap, '!mapday [vote]', 'the map of the day and its best times; vote = vote for it', [cnClimb], 'today dzis',
    'daymap');
  Cmd(ctMap, '!mapweek [vote]', 'the map of the week and its best times; vote = vote for it', [cnClimb], 'week tydzien',
    'weekmap');
  Cmd(ctMap, '!cmaps [pg]', 'every climb map: difficulty, record and your place', [cnClimb]);
  Cmd(ctMap, '!unbeaten [pg]', 'the maps nobody has finished yet', [cnClimb], 'uncapped');
  Cmd(ctMap, '!rankedmaps [pg]', 'the maps that give points, with their difficulty', [cnClimb, cnMaps], 'punkty',
    'maprankedlist rankedlist');
  Cmd(ctMap, '!searchmap t* [pg]', 'find a map by a part of its name', [cnSearchMap], 'szukaj');
  Cmd(ctMap, '!allmaps [pg|map]', 'every map file of the server, also outside the maps list', [cnAllMaps]);
  Cmd(ctMap, '!heatmap [map]', 'a picture of where people die on this map', [cnFights], '', 'heat');
  Cmd(ctMap, '!lists [t] [pg]', 'map lists that players made on the website', [cnLists], 'lista');
  Cmd(ctMap, '!list nr* [pg]', 'the maps of one list of the website', [cnLists], 'lista', 'maplistid');
  Cmd(ctMap, '!topmapsby m* [pg]', 'maps by what you choose, e.g. kills or lastplayed', [], 'sort metric');
  Elsewhere([cnClimb], '!topmapsby m* [asc|desc] [pg]', 'maps by caps, or by the record: pure, save or coop');
  Cmd(ctMap, '!topmapsi n*', 'the list of the top maps around a place');
  Cmd(ctMap, '!showtele', 'show the teleports and launch pads of this map for 30 s', [cnClimb, cnTele], 'tunnel boost');
  Cmd(ctMap, '!tplist', 'where the teleports and launch pads of this map are', [cnClimb, cnTele], 'tunnel boost');

  { ---- votes ---- }
  Cmd(ctVote, '!v', 'yes to the vote that runs; the F12 key does it too', [cnVote], 'tak', 'vote');
  Cmd(ctVote, '!nextmap', 'vote for the next map of the list', [cnNextMap], 'skip change nastepna zmien', 'nm');
  Cmd(ctVote, '!randommap', 'vote for a random map', [cnRandomMap], 'losowa');
  Cmd(ctVote, '!resflag', 'vote to put the flags back where they belong', [cnFlagReset],
    'reset resetflag lost stuck flaga flagi', 'fixflag fixflags flagfix resflags resetflags');
  Cmd(ctVote, '!lastmap', 'vote for the map played before this one', [cnLastMap], 'previous back poprzednia',
    'votelast votelastmap');
  Cmd(ctVote, '!votemap map*', 'vote for a map by its name or a part of it', [cnVoteMap]);
  Cmd(ctVote, '/votemap map*', 'vote for a map; the vote menu of the game uses it too', [cnSlashVoteMap]);
  Cmd(ctVote, '!randomlist nr*', 'vote for a random map of one list of the website', [cnLists, cnRandomMap], 'losowa');
  Cmd(ctVote, '!randommapunplayed', 'vote for a random map you never tried', [cnClimb, cnRandomMap], 'losowa',
    'randomunplayed');
  Cmd(ctVote, '!randomuncaped', 'vote for a random map you have no time on', [cnClimb, cnRandomMap], 'losowa',
    'randomuncapped');
  Cmd(ctVote, '!randomunfinished', 'vote for a random map you tried and never finished', [cnClimb, cnRandomMap], 'losowa');
  Cmd(ctVote, '!randomchase', 'vote for a random map where you are close to the record', [cnClimb, cnRandomMap], 'losowa');
  Cmd(ctVote, '!randomeasy', 'vote for a random easy map (difficulty 1-2)', [cnClimb, cnRandomMap], 'losowa latwa');
  Cmd(ctVote, '!randomhard', 'vote for a random hard map (difficulty 3-6)', [cnClimb, cnRandomMap], 'losowa trudna');
  Cmd(ctVote, '!randomrated', 'vote for a random map with 4 stars or more', [cnClimb, cnRandomMap], 'losowa');
  Cmd(ctVote, '!randomranked', 'vote for a random map that gives points', [cnClimb, cnRandomMap], 'losowa punkty',
    'maprandomranked');
  Cmd(ctVote, '!randomuncapedhere', 'vote for a random map nobody here has finished', [cnClimb, cnRandomMap], 'losowa',
    'randomuncappedhere');
  Cmd(ctVote, '!randomuncapedall', 'vote for a random map nobody at all has finished', [cnClimb, cnRandomMap], 'losowa',
    'randomuncappedall');

  { ---- weapons ---- }
  Cmd(ctWeapon, '!wep w* [p]', 'one weapon of yours: kills, accuracy, reloads, distances', [cnFights], '', 'weapon weap',
    'wepi weaponi weapi');
  Cmd(ctWeapon, '!allweapons [p]', 'all your weapons in one table', [cnFights], '', 'weapons', 'allweaponsi weaponsi');
  Cmd(ctWeapon, '!topweapons [w] [pg]', 'the weapons with the most kills; with w: who is best with it', [cnFights], '',
    'topweps topweaps');
  AlsoIn([ctTop]);
  Cmd(ctWeapon, '!matchup [w] [pg]', 'weapon against weapon: which one wins', [cnFights], 'duel', 'matchups matrix');
  Cmd(ctWeapon, '!serverweapons', 'all weapons of the whole server in one table', [cnFights], '',
    'serverweps serverweaps srvweapons srvweps srvweaps');
  Cmd(ctWeapon, '!serverwep w*', 'one weapon on the whole server, and who is best with it', [cnFights], '',
    'serverweapon serverweap srvwep srvweap');
  Cmd(ctWeapon, '!allweaponsby m* [p]', 'all your weapons, sorted by what you choose', [cnFights], 'sort metric',
    'weaponsby', 'allweaponsbyi weaponsbyi');
  Cmd(ctWeapon, '!topweaponsby m* [pg]', 'weapons by what you choose, e.g. acc or hs', [cnFights], 'sort metric',
    'topwepsby topweapsby');
  Cmd(ctWeapon, '!serverweaponsby m*', 'the weapons of the whole server by what you choose', [cnFights], 'sort metric',
    'serverwepsby serverweapsby srvweaponsby srvwepsby srvweapsby');
  Cmd(ctWeapon, '!mapweapstats [map] [flag] [pg]', 'all weapons on one map', [cnFights, cnMatrix], '',
    'mapweapsstats mapwepstats mapwepsstats');
  AlsoIn([ctMap]);
  Cmd(ctWeapon, '!mapwep w* [map]', 'one weapon on one map, and who kills most with it', [cnFights, cnMatrix], '',
    'mapweapon mapweap');
  AlsoIn([ctMap]);

  { ---- player against player and the data of every map ([Matrix]) ---- }
  Cmd(ctRival, '!rivals [flag] [pg] [p]', 'whom you fight most: kills, deaths, points won and lost', [cnFights, cnMatrix],
    'nemesis victim', '', 'rivalsi');
  Cmd(ctRival, '!versus [flag] [pg] p* [p2]', 'you against one player, map by map', [cnFights, cnMatrix], 'against',
    '', 'versusi');
  Cmd(ctRival, '!playermaps [flag] [pg] [p]', 'your numbers on every map', [cnFights, cnMatrix], '', '', 'playermapsi');
  AlsoIn([ctMap]);
  Cmd(ctRival, '!playermatchup [w] [flag] [pg] [p]', 'your weapon against the weapons of others', [cnFights, cnMatrix],
    '', 'playermatrix', 'playermatchupi playermatrixi');
  Cmd(ctRival, '!mapplayerstats [map] [p]', 'your numbers on one map', [cnFights, cnMatrix], '', '', 'mapplayerstatsi');
  AlsoIn([ctMap]);
  Cmd(ctRival, '!mapplayerotherstats [map] [p]', 'every detail of you on one map', [cnFights, cnMatrix], '', '',
    'mapplayerotherstatsi');
  Cmd(ctRival, '!mapplayerweapstats [map] [p]', 'your weapons on one map', [cnFights, cnMatrix], '', 'mapplayerwepstats',
    'mapplayerweapstatsi mapplayerwepstatsi');
  Cmd(ctRival, '!mapplayerrivals [map] [flag] [pg] [p]', 'whom you fight most on one map', [cnFights, cnMatrix], '', '',
    'mapplayerrivalsi');
  Cmd(ctRival, '!mapplayermatchup [map] [flag] [pg] [p]', 'your weapon against others on one map', [cnFights, cnMatrix],
    '', 'mapplayermatrix', 'mapplayermatchupi mapplayermatrixi');
  Cmd(ctRival, '!playerheatmap [map] [p]', 'a picture of where you kill and die on a map',
    [cnFights, cnMatrix, cnPlayerHeat], '', '', 'playerheatmapi');
  Cmd(ctRival, '!maprivals [map] [flag] [pg]', 'who fights whom most on one map', [cnFights, cnMatrix]);
  Cmd(ctRival, '!mapmatchup [map] [w] [flag] [pg]', 'weapon against weapon on one map', [cnFights, cnMatrix], '',
    'mapmatrix');

  { ---- teams ---- }
  Cmd(ctTeam, '!bal', 'the teams: players, strength and who should win', [cnTeams], 'chance', 'teams');
  Cmd(ctTeam, '!switch', 'go to the weaker team', [cnTeams], 'change zmien');
  Cmd(ctTeam, '!join', 'as a spectator: join the team that needs a player', [cnTeams]);
  Cmd(ctTeam, '/bal [on|off]', 'even the teams now; on, off = the automatic balance', [cnTeams, cnAdmin]);
  Cmd(ctTeam, '/mix', 'new teams at random, evened out', [cnTeams, cnAdmin]);
  Cmd(ctTeam, '/swap p* p*', 'swap two players', [cnTeams, cnAdmin]);
  Cmd(ctTeam, '/move p* team*', 'move a player to a team or to the spectators', [cnTeamMode, cnAdmin]);
  Cmd(ctTeam, '/balinfo', 'the balance in detail: strength, predictions, decisions', [cnTeams, cnAdmin]);
  Cmd(ctTeam, '/balexclude p*', 'the balance leaves this player alone; again: lifts it', [cnTeams, cnAdmin]);

  { ---- the server ---- }
  Cmd(ctServer, '!server', 'the server: visitors, totals, the best of all time', [], 'record rekord rekordy info',
    'serverstats');
  Elsewhere([cnClimb], '', 'the server: attempts, finishes, time climbed');
  Cmd(ctServer, '!activity', 'when people play here: the busiest days and hours', [], 'hour godziny');
  Cmd(ctServer, '!contact', 'how to reach the admins', [], 'admin kontakt forum discord');
  Cmd(ctServer, '!zitro [t|pg|all]', 'this help: a topic, a word, a command, or all of them', [],
    'commands author komenda komendy', 'help info credits autor tworca');

  { ---- the account: the password commands for a player without Steam ---- }
  Cmd(ctAccount, '!reginfo', 'how your account works and how to protect it', [], 'register login steam');
  Cmd(ctAccount, '!checkmessages', 'new messages for you on the website', [cnInbox], 'mail wiadomosci', 'newmessages');
  Cmd(ctAccount, '/account', 'the state of your account', [cnPlayer]);
  Elsewhere([cnLoggedIn], '/account [untrust|trust on|trust off]', 'your account; trust = computers that need no password');
  Cmd(ctAccount, '/register pw* pw*', 'protect your account with a password, typed twice', [cnPassword, cnNewAccount]);
  Cmd(ctAccount, '/login pw*', 'log in to the account of this computer', [cnPassword], 'zaloguj');
  Cmd(ctAccount, '/logout', 'this computer asks for your password again', [cnPassword, cnLoggedIn], 'wyloguj');
  Cmd(ctAccount, '/changepass pw* npw* npw*', 'a new password, typed twice after the old one', [cnPassword, cnLoggedIn]);
  Cmd(ctAccount, '/setemail mail*', 'an e-mail address to get a lost password back', [cnPassword, cnMail]);
  Cmd(ctAccount, '/verifyemail code*', 'confirm that address with the code you got', [cnPassword, cnMail]);
  Cmd(ctAccount, '/forgotpass [mail]', 'a code by e-mail when you forgot your password', [cnPassword, cnMail], 'lost');
  Cmd(ctAccount, '/resetpass code* npw* npw*', 'set a new password with that code', [cnPassword, cnMail], 'lost');
  Cmd(ctAccount, '/removemypass pw*', 'take the password off your account', [cnPassword, cnDropPassword]);
  Cmd(ctAccount, '/stolen', 'you lost your account or somebody took it: ask for it', [cnPassword], 'lost hacked recover');

  { ---- pages ---- }
  Cmd(ctPage, '/zs_next', 'the next page of the list you opened last', [], 'more dalej', 'zsnext');
  Cmd(ctPage, '/zs_prev', 'the page before', [], 'back', 'zsprev');
  Cmd(ctPage, '/zs_page pg*', 'a page by its number', [], '', 'zspage');
  Cmd(ctPage, '/zs_first', 'the first page', [], '', 'zsfirst');
  Cmd(ctPage, '/zs_end', 'the last page', [], '', 'zsend');

  { ---- the admins ---- }
  Cmd(ctAdmin, '/zs_status [p]', 'the state of the library; with a player: check that account', [cnAdmin], 'audit', '',
    'zs_statusi');
  Cmd(ctAdmin, '/zs_reload', 'read settings.ini again', [cnAdmin], 'config');
  Cmd(ctAdmin, '/zs_save', 'write the changes to the disk now', [cnAdmin], '', 'zs_sync');
  Cmd(ctAdmin, '/zs_backup', 'make a backup now', [cnAdmin]);
  Cmd(ctAdmin, '/zs_backups [plan]', 'the newest backups; plan = when the next one is due', [cnAdmin]);
  Cmd(ctAdmin, '/zs_restore f*', 'put a backup back', [cnAdmin]);
  Cmd(ctAdmin, '/zs_export', 'write the JSON files of the statistics now', [cnAdmin]);
  Cmd(ctAdmin, '/zs_suspects', 'suspicious series of kills', [cnAdmin], 'cheat farm');
  Cmd(ctAdmin, '/zs_perf [delta]', 'how fast the library works; delta = the last minute', [cnAdmin], 'speed lag');
  Cmd(ctAdmin, '/zs_mirror', 'the copy to the website: does it work', [cnAdmin], 'mysql');
  Cmd(ctAdmin, '/zs_fightbudget', 'how much room the fight log takes', [cnAdmin], 'mysql');
  Cmd(ctAdmin, '/zs_matrixpreview [d] [d2]', 'what clearing old data of the maps would delete today', [cnAdmin]);
  Cmd(ctAdmin, '/zs_mapvote [cancel]', 'the settings of the map vote; cancel = end the vote', [cnAdmin]);
  AlsoIn([ctVote]);
  Cmd(ctAdmin, '/zs_maps [rescan]', 'the maps folder and its problems; rescan = read it again', [cnAdmin]);
  AlsoIn([ctMap]);
  Cmd(ctAdmin, '/randomizemaplist', 'put the maps list in a random order', [cnAdmin], 'shuffle losowo', 'shufflemaplist');
  AlsoIn([ctMap]);

  Cmd(ctReset, '/searcha t*', 'find an account by an old name, IP, HWID or SteamID too', [cnAdmin], 'search');
  Cmd(ctReset, '/zs_statusid id*', 'check an account by its number', [cnAdmin], 'audit');
  Cmd(ctReset, '/zs_merge id* id*', 'merge the first account into the second', [cnAdmin], 'join');
  Cmd(ctReset, '/zs_setpass id* npw*', 'a new password for an account', [cnAdmin]);
  Cmd(ctReset, '/zs_unregister id*', 'take the password and the e-mail off an account', [cnAdmin]);
  Cmd(ctReset, '/resetplayerstats p*', 'reset the statistics of one player', [cnAdmin]);
  Cmd(ctReset, '/resetmapstats [map]', 'reset the statistics of one map', [cnAdmin]);
  Cmd(ctReset, '/resetserverstats', 'reset the statistics of the server', [cnAdmin]);
  Cmd(ctReset, '/resetallplayersstats', 'reset the statistics of every player', [cnAdmin]);
  Cmd(ctReset, '/resetallmapsstats', 'reset the statistics of every map', [cnAdmin]);
  Cmd(ctReset, '/removeolderthan d*', 'delete accounts without a password not seen for d days', [cnAdmin],
    'inactive old');
  Cmd(ctReset, '/zs_fixpoints [apply]', 'the one-time repair of points paid before 5.8', [cnAdmin]);
  Cmd(ctReset, '/yes cpw*', 'confirm the reset, restore or merge you asked for', [cnAdmin]);
  Cmd(ctReset, '/no', 'cancel it', [cnAdmin]);

  Cmd(ctReview, '/climb_pending [pg|age]', 'the runs that wait for a check; age = how long', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_run run*', 'one run: its marks, replay, demo and decision', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_approve run*', 'approve a run, also one rejected by mistake', [cnClimb, cnReview, cnAdmin]);
  Cmd(ctReview, '/climb_reject run* [why]', 'reject a run: the player reads why and keeps the old best',
    [cnClimb, cnReview, cnAdmin]);
  Cmd(ctReview, '/climb_delrun run* [yes]', 'delete a run with its replay; without yes it is shown first',
    [cnClimb, cnReview, cnAdmin]);
  Cmd(ctReview, '/climb_tier map* 0-6*', 'the difficulty of a map: 0 not rated, 1 Easy ... 6 Godlike',
    [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_type map* kind*', 'the kind of a map; broken = no points, no random pick', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_ranked [map on|off]', 'whether a map gives points; alone: how it is set', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_mintime map* sec*', 'a faster run of the map waits for a check; 0 = none', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_cp [list|add|del|clear]', 'the checkpoints of this map, for the splits', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_ghost [on|off]', 'a bot that runs the record of the map', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/climb_hud [preview]', 'the places of the texts on the screen; preview = a sample', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/tele_off', 'the teleports and launch pads of this map off', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/tele_on', 'the teleports and launch pads of this map on again', [cnClimb, cnAdmin]);
  Cmd(ctReview, '/tele_reload', 'read the file of the teleports again', [cnClimb, cnAdmin]);
end;

{ ---------------- a row ---------------- }

function HelpCommand(const Use: AnsiString): AnsiString;
begin
  Result := Copy(Use, 1, Pos(' ', Use + ' ') - 1);
end;

function HelpNames(const H: TCmdHelp): TStringArray;
begin
  Result := SplitWords(Copy(HelpCommand(H.Use), 2, MaxInt) + ' ' + H.Others + ' ' + H.Places);
end;

const
  WEB_PUBLIC = ' top wr pb mytimes topruns recent times coop coopme routeinfo climbtop topday topweek topmonth topseason ' +
    'topby topo topme toppoints topdayby topweekby topmonthby topseasonby seasons topskill topi topid ' +
    'stats rank climb session achievements achlist spree rambo otherstats status zs_search ' +
    'map maps mapinfo mapstats topmaps mapday mapweek cmaps unbeaten rankedmaps searchmap allmaps heatmap lists list ' +
    'topmapsby topmapsi tplist ' +
    'wep allweapons topweapons matchup serverweapons serverwep allweaponsby topweaponsby serverweaponsby ' +
    'mapweapstats mapwep ' +
    'rivals versus playermaps playermatchup mapplayerstats mapplayerotherstats mapplayerweapstats mapplayerrivals ' +
    'mapplayermatchup playerheatmap maprivals mapmatchup ' +
    'bal server activity contact zitro zs_next zs_prev zs_page zs_first zs_end ';
  WEB_ADMIN = ' bal mix swap move balinfo balexclude searcha zs_status zs_statusid zs_reload zs_save zs_backup zs_backups ' +
    'zs_export zs_suspects zs_perf zs_mirror zs_fightbudget zs_matrixpreview zs_mapvote zs_maps randomizemaplist ' +
    'climb_pending climb_run climb_approve climb_reject climb_tier climb_type climb_ranked climb_mintime climb_cp ' +
    'climb_ghost climb_hud tele_off tele_on tele_reload ';

function HelpWebKind(const H: TCmdHelp): TWebKind;
var
  Name: AnsiString;
begin
  Name := ' ' + Copy(HelpCommand(H.Use), 2, MaxInt) + ' ';
  if cnAdmin in H.Needs then
  begin
    Result := wkPanel;
    if Pos(Name, WEB_ADMIN) > 0 then
      Result := wkAdmin;
  end
  else if Pos(Name, WEB_PUBLIC) > 0 then
    Result := wkPublic
  else if (H.Home = ctAccount) and (H.Use[1] = '/') then
    Result := wkAccount
  else
    Result := wkGame;
end;

function WebKindOf(const Name: AnsiString; Admin: Boolean): TWebKind;
var
  k, i: LongInt;
  Names: TStringArray;
begin
  Result := wkNone;
  for k := 0 to High(CMD_HELP) do
  begin
    Names := HelpNames(CMD_HELP[k]);
    for i := 0 to High(Names) do
      if Names[i] = Name then
      begin
        if (cnAdmin in CMD_HELP[k].Needs) = Admin then
          Exit(HelpWebKind(CMD_HELP[k]));
        if Result = wkNone then
          Result := HelpWebKind(CMD_HELP[k]);
      end;
  end;
end;

function HelpHere(const H: TCmdHelp; const Has: TCmdNeeds): TCmdHelp;
begin
  Result := H;
  if (H.Kind = []) or not (H.Kind <= Has) then
    Exit;
  if H.KindUse <> '' then
    Result.Use := H.KindUse;
  if H.KindWhat <> '' then
    Result.What := H.KindWhat;
  if H.KindHome <> ctNone then
  begin
    Result.Home := H.KindHome;
    Result.Words := '';
  end;
end;

function HelpHasLetter(const Use, Letter: AnsiString): Boolean;
const
  LETTERS = ['a'..'z', '0'..'9', '#'];
var
  Args: AnsiString;
  p, After: LongInt;
begin
  Result := False;
  { a space at either end, so the ends need no test of their own }
  Args := Copy(Use, Length(HelpCommand(Use)) + 1, MaxInt) + ' ';
  p := Pos(Letter, Args);
  while p > 0 do
  begin
    After := p + Length(Letter);
    if not (Args[p - 1] in LETTERS) and not (Args[After] in LETTERS) then
      Exit(True);
    p := Pos(Letter, Args, p + 1);
  end;
end;

{ ---------------- the search ---------------- }

{ the Polish letters without their signs, as UTF-8 and as the Windows code page 1250 write them; any other
  letter as it is }
function PlainLetters(const S: AnsiString): AnsiString;
const
  PLAIN: AnsiString = 'acelnoszzACELNOSZZ';
  CP1250: AnsiString = #$B9#$E6#$EA#$B3#$F1#$F3#$9C#$9F#$BF#$A5#$C6#$CA#$A3#$D1#$D3#$8C#$8F#$AF;
  UTF8: array[1..18] of AnsiString = (#$C4#$85, #$C4#$87, #$C4#$99, #$C5#$82, #$C5#$84, #$C3#$B3, #$C5#$9B, #$C5#$BA,
    #$C5#$BC, #$C4#$84, #$C4#$86, #$C4#$98, #$C5#$81, #$C5#$83, #$C3#$93, #$C5#$9A, #$C5#$B9, #$C5#$BB);
var
  k, p: LongInt;
begin
  Result := S;
  for k := Low(UTF8) to High(UTF8) do
    Result := StringReplace(Result, UTF8[k], PLAIN[k], [rfReplaceAll]);
  for k := 1 to Length(Result) do
  begin
    p := Pos(Result[k], CP1250);
    if p > 0 then
      Result[k] := PLAIN[p];
  end;
end;

function HelpWord(const S: AnsiString): AnsiString;
var
  k: LongInt;
begin
  Result := LowerCase(Trim(S));
  for k := 1 to Length(Result) do
    if Result[k] > #127 then
    begin
      Result := LowerCase(PlainLetters(Result));
      Break;
    end;
  while (Result <> '') and (Result[1] in ['!', '/']) do
    Delete(Result, 1, 1);
  if (Length(Result) > 3) and (Result[Length(Result)] = 's') and (Result[Length(Result) - 1] <> 's') then
    SetLength(Result, Length(Result) - 1);
end;

function HelpTopicOf(const Word: AnsiString): TCmdTopic;
var
  T: TCmdTopic;
  L: TStringArray;
  k: LongInt;
begin
  Result := ctNone;
  if Word = '' then
    Exit;
  for T := Succ(ctNone) to High(TCmdTopic) do
  begin
    L := SplitWords(HELP_TOPICS[T].Word + ' ' + HELP_TOPICS[T].More);
    for k := 0 to High(L) do
      if HelpWord(L[k]) = Word then
        Exit(T);
  end;
end;

{ the words of a text: its letters and digits, everything else between them }
function TextWords(const S: AnsiString): TStringArray;
var
  k: LongInt;
  T: AnsiString;
begin
  T := S;
  UniqueString(T);
  for k := 1 to Length(T) do
    if not (T[k] in ['a'..'z', 'A'..'Z', '0'..'9']) then
      T[k] := ' ';
  Result := SplitWords(T);
end;

function HelpScore(const H: TCmdHelp; const Word: AnsiString; Topic: TCmdTopic): LongInt;
const
  NONE = 100;

  { the best of the words of a list: the whole word, its beginning, a part of it (Part, a name only) }
  function Best(const L: TStringArray; Whole, Start, Part: LongInt): LongInt;
  var
    k: LongInt;
    W: AnsiString;
  begin
    Result := NONE;
    for k := 0 to High(L) do
    begin
      W := HelpWord(L[k]);
      if W = Word then
        Result := Min(Result, Whole)
      else if (Length(Word) >= 2) and (Part < NONE) and (Pos(Word, W) = 1) then
        Result := Min(Result, Start)
      else if (Length(Word) >= 3) and (Pos(Word, W) = 1) then
        Result := Min(Result, Start)
      else if (Length(Word) >= 3) and (Pos(Word, W) > 0) then
        Result := Min(Result, Part);
    end;
  end;

begin
  if Word = '' then
    Exit(-1);
  if (Topic <> ctNone) and (H.Home = Topic) then
    Exit(0);
  if (Topic <> ctNone) and (Topic in H.Also) then
    Exit(1);
  Result := Best(HelpNames(H), 2, 3, 4);
  if (Result = NONE) and (Length(Word) >= 2) then
    Result := Best(SplitWords(H.Words), 5, 6, NONE);
  if (Result = NONE) and (Length(Word) >= 2) then
    Result := Best(TextWords(H.What), 6, 7, NONE);
  if Result = NONE then
    Result := -1;
end;

function HelpNearness(const H: TCmdHelp; const Word: AnsiString): LongInt;
var
  L: TStringArray;
  k, D, Allowed: LongInt;
  Name: AnsiString;
begin
  Result := MaxInt;
  { one letter of up to five, two of up to eight, three of more }
  if Length(Word) < 3 then
    Exit
  else if Length(Word) <= 5 then
    Allowed := 1
  else if Length(Word) <= 8 then
    Allowed := 2
  else
    Allowed := 3;
  L := HelpNames(H);
  for k := 0 to High(L) do
  begin
    Name := HelpWord(L[k]);
    { as many letters more or less have to change at least }
    if Abs(Length(Name) - Length(Word)) > Allowed then
      Continue;
    D := EditDistance(Word, Name);
    if (D <= Allowed) and (D < Result) then
      Result := D;
  end;
end;

initialization
  BuildTable;

end.
