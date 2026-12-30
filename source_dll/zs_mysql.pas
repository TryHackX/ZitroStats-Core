unit zs_mysql;

{ The tables of a website in a MySQL or MariaDB database: a copy of the statistics ([MySQL] Engine = mirror, and
  WebsiteTables with mysql and mysql-primary), and the way back for what a website asks for.

  The connection is made by mysqlwire, which speaks the database protocol itself: no client
  library is needed, so a 32-bit server writes into any MySQL or MariaDB, 32- or 64-bit.
  The game never waits for the database: every MirrorIntervalSeconds the engine thread collects
  the changed rows and the mirror thread writes them, many rows per statement.
  The statistics files stay the source of truth; the database is only a copy, so tables can be
  dropped at any time and are filled again within an hour. Every full pass also deletes the rows
  it did not write again, so accounts that were removed or merged disappear from the copy.
  Several game servers can share one database; every row carries the ServerID. With a Shared
  switch the rows also carry what the other servers add up (zs_shared), and after every pass the
  thread reads what the other servers wrote into the pool of zs_shared.

  [Climb] MySQLTables: the climb module writes its own tables - zs_climb_maps, _times, _runs, _run_members,
  _replays (ReplaysToMySQL: the .zrep files), _demos and _mapgeo (the walls of the maps).

  What a website writes and this thread reads: zs_climb_decisions (runs, maps, teleports and the operations
  of an admin) and zs_settings_requests, the ratings of the maps, the public map lists and the private
  messages told in the game. A request is claimed here, carried out by the engine thread as an admin's
  command in the game would be (zs_engine_climb_web.inc), and gets applied_at and result. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_db, zs_rules, zs_engine;

procedure MirrorTick(E: TZSEngine; NowMs: Int64);
{ the state of the copy to the website in one line, at once (no wait for the database), with no
  error text, address or query: building or writing a batch, the last good one, failures in a row, the next try }
function MirrorStatusLine(E: TZSEngine; NowMs: Int64): AnsiString;
function MirrorPreparing(E: TZSEngine): Boolean;
procedure MirrorShutdown(E: TZSEngine);
{ the stop of the game: the answers to the requests of the website and the fights of the fight log still waiting are
  written now, within FL_FINAL_MS, and the copy stops. What could not be written is said in errors.log }
procedure MirrorLastStep(E: TZSEngine);
{ the whole record of an account (SharedProfiles, SharedRankings) or of a map (SharedMaps) goes
  along in this pass: in every whole pass (the first one, then one an hour) - so a change made
  without a game, such as the daily balance or a reset, reaches the other servers within the hour,
  as the other columns do - and in between when it was played since the last pass (Active: on
  the server now, or the running map) }
function MirrorRecordDue(Full, Active: Boolean; LastPlayed, Since: TDateTime): Boolean;
{ the fingerprint of the public map lists of a server ([MapVote] ListCommands): how many, the latest
  change, the pins, the maps and which lists. Unchanged, the game reads nothing more of them. }
function MapListsPrintSQL(ServerId: LongInt; Official: Boolean = False): AnsiString;
{ the new private messages of the website told in the game (zs_inbox): whether this server tells them
  ([Messages] MessageNotices and the copy to MySQL), and !checkmessages / !newmessages of a player }
function InboxOn(E: TZSEngine): Boolean;
procedure InboxCommand(E: TZSEngine; Slot: LongInt);
{ the SQL of the unread messages of these members (a list of IDs) by sender, counted as the website counts
  them (website/lib/messages.php: messages_unread_count): the member, the sender, how many, the newest }
function InboxUnreadSQL(const Members: AnsiString): AnsiString;

implementation

uses
  base64, md5, mysqlwire, zs_config, zs_fields, zs_service, zs_crash, zs_export, zs_shared, zs_matrix, zs_fileio, zs_climbrec,
  zs_climb, zs_commands, zs_climb_histogram, zs_inbox, zs_fightlog;

const
  ERROR_REPEAT_MS = 10 * 60 * 1000;
  MIRROR_SLICE_US = 2000;
  FULL_MIRROR_MS = 60 * 60 * 1000;

  { the tables: a table that is already there gets the columns it lacks (MyPrepareTable) }
  PLAYER_COLS: array[0..22] of AnsiString = (
    'server_id INT NOT NULL', 'profile_id INT NOT NULL', 'name VARCHAR(64) NOT NULL DEFAULT ''''',
    'points INT NOT NULL DEFAULT 0', 'rank_pos INT NOT NULL DEFAULT 0', 'rating DOUBLE NOT NULL DEFAULT 0',
    'kills INT NOT NULL DEFAULT 0', 'deaths INT NOT NULL DEFAULT 0', 'assists INT NOT NULL DEFAULT 0',
    'headshots INT NOT NULL DEFAULT 0', 'shots INT NOT NULL DEFAULT 0', 'hits INT NOT NULL DEFAULT 0',
    'wins INT NOT NULL DEFAULT 0', 'loses INT NOT NULL DEFAULT 0', 'caps INT NOT NULL DEFAULT 0',
    'playtime_sec BIGINT NOT NULL DEFAULT 0', 'last_seen DATETIME NULL', 'updated_at DATETIME NULL',
    'data MEDIUMTEXT NULL', 'steam_id VARCHAR(40) NULL', 'shared_data MEDIUMTEXT NULL', 'shared_at DATETIME NULL',
    'site_steam VARCHAR(40) NULL');
  { the Steam keys: the website finds a player of every server by his Steam account }
  PLAYER_KEYS = 'PRIMARY KEY (server_id, profile_id), KEY idx_points (server_id, points), KEY idx_steam (steam_id), ' +
    'KEY idx_site_steam (site_steam)';
  { the verified recovery addresses of the accounts, for the e-mails of the website (lib/mail.php): the
    website reads them, the game writes them with the credentials }
  CONTACT_COLS: array[0..3] of AnsiString = (
    'server_id INT NOT NULL', 'profile_id INT NOT NULL', 'email VARCHAR(255) NOT NULL',
    'updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
  CREDENTIAL_COLS: array[0..7] of AnsiString = (
    'server_id INT NOT NULL', 'profile_id INT NOT NULL', 'account_stamp CHAR(64) NOT NULL',
    'salt CHAR(32) NOT NULL', 'iterations INT NOT NULL', 'verifier CHAR(64) NOT NULL',
    'codepage INT NOT NULL', 'seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
  MAP_COLS: array[0..11] of AnsiString = (
    'server_id INT NOT NULL', 'map_id INT NOT NULL', 'name VARCHAR(64) NOT NULL DEFAULT ''''',
    'plays INT NOT NULL DEFAULT 0', 'kills INT NOT NULL DEFAULT 0', 'caps INT NOT NULL DEFAULT 0',
    'playtime_sec BIGINT NOT NULL DEFAULT 0', 'last_played DATETIME NULL', 'updated_at DATETIME NULL',
    'shared_data MEDIUMTEXT NULL', 'shared_at DATETIME NULL', 'data MEDIUMTEXT NULL');
  MAP_KEYS = 'PRIMARY KEY (server_id, map_id), KEY idx_name (server_id, name)';
  { backups - the list of the backups of the server for the website's tab "Server data"; settings -
    the keys of settings.ini the website's tab "Game settings" may change, with their values and limits
    (kept out of data, the public record of the server) }
  SERVER_COLS: array[0..14] of AnsiString = (
    'server_id INT NOT NULL', 'accounts INT NOT NULL DEFAULT 0', 'peak_online INT NOT NULL DEFAULT 0',
    'total_matches BIGINT NOT NULL DEFAULT 0', 'updated_at DATETIME NULL', 'shared_data MEDIUMTEXT NULL',
    'shared_sum MEDIUMTEXT NULL', 'shared_at DATETIME NULL', 'data MEDIUMTEXT NULL',
    'run_members_at DATETIME NULL', 'climb_review_mode VARCHAR(12) NULL', 'climb_protection_ticks INT NOT NULL DEFAULT 0',
    'climb_review_web TINYINT NOT NULL DEFAULT 0', 'backups MEDIUMTEXT NULL', 'settings MEDIUMTEXT NULL');
  SERVER_KEYS = 'PRIMARY KEY (server_id)';
  { MEDIUMTEXT: with the motion of the climbers (frames, shots, weapons) and the chat a sample of a
    full server goes well past the 64 KB of TEXT }
  LIVE_COLS: array[0..3] of AnsiString = ('server_id INT NOT NULL', 'sampled_at DATETIME NULL',
    'ttl_seconds INT NOT NULL DEFAULT 0', 'data MEDIUMTEXT NULL');

  { the rows go in many at a time: INSERT ... VALUES (...), (...) ON DUPLICATE KEY UPDATE ...; the
    columns of FullJson and of the Shared switches are added to these when they are on }
  SQL_PLAYER_COLS =
    'server_id, profile_id, name, points, rank_pos, rating, kills, deaths, assists, headshots, ' +
    'shots, hits, wins, loses, caps, playtime_sec, last_seen, updated_at';
  SQL_PLAYER_TAIL =
    'ON DUPLICATE KEY UPDATE name = VALUES(name), points = VALUES(points), rank_pos = VALUES(rank_pos), ' +
    'rating = VALUES(rating), kills = VALUES(kills), deaths = VALUES(deaths), assists = VALUES(assists), ' +
    'headshots = VALUES(headshots), shots = VALUES(shots), hits = VALUES(hits), wins = VALUES(wins), ' +
    'loses = VALUES(loses), caps = VALUES(caps), playtime_sec = VALUES(playtime_sec), last_seen = VALUES(last_seen), ' +
    'updated_at = VALUES(updated_at)';
  SQL_MAP_COLS = 'server_id, map_id, name, plays, kills, caps, playtime_sec, last_played, updated_at';
  SQL_MAP_TAIL =
    'ON DUPLICATE KEY UPDATE name = VALUES(name), plays = VALUES(plays), kills = VALUES(kills), caps = VALUES(caps), ' +
    'playtime_sec = VALUES(playtime_sec), last_played = VALUES(last_played), updated_at = VALUES(updated_at)';
  SQL_SERVER_COLS = 'server_id, accounts, peak_online, total_matches, updated_at';
  SQL_SERVER_TAIL =
    'ON DUPLICATE KEY UPDATE accounts = VALUES(accounts), peak_online = VALUES(peak_online), ' +
    'total_matches = VALUES(total_matches), updated_at = VALUES(updated_at)';

  { [Matrix]: what every account did on every map of this server (zs_matrix), the main counters of
    each record, for websites }
  PM_COLS: array[0..24] of AnsiString = (
    'server_id INT NOT NULL', 'account_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL',
    'matches INT NOT NULL DEFAULT 0', 'wins INT NOT NULL DEFAULT 0', 'losses INT NOT NULL DEFAULT 0',
    'draws INT NOT NULL DEFAULT 0', 'rounds_won INT NOT NULL DEFAULT 0', 'rounds_lost INT NOT NULL DEFAULT 0',
    'kills INT NOT NULL DEFAULT 0', 'deaths INT NOT NULL DEFAULT 0', 'assists INT NOT NULL DEFAULT 0',
    'selfkills INT NOT NULL DEFAULT 0', 'teamkills INT NOT NULL DEFAULT 0', 'points INT NOT NULL DEFAULT 0',
    'caps INT NOT NULL DEFAULT 0', 'shots INT NOT NULL DEFAULT 0', 'hits INT NOT NULL DEFAULT 0',
    'headshots INT NOT NULL DEFAULT 0', 'damage_dealt DOUBLE NOT NULL DEFAULT 0',
    'damage_received DOUBLE NOT NULL DEFAULT 0', 'playtime_sec BIGINT NOT NULL DEFAULT 0',
    'first_played DATETIME NULL', 'last_played DATETIME NULL', 'updated_at DATETIME NULL');
  PM_KEYS = 'PRIMARY KEY (server_id, account_id, map_name), KEY idx_map (server_id, map_name)';
  SQL_PM_COLS =
    'server_id, account_id, map_name, matches, wins, losses, draws, rounds_won, rounds_lost, kills, deaths, ' +
    'assists, selfkills, teamkills, points, caps, shots, hits, headshots, damage_dealt, damage_received, ' +
    'playtime_sec, first_played, last_played, updated_at';
  SQL_PM_TAIL =
    'ON DUPLICATE KEY UPDATE matches = VALUES(matches), wins = VALUES(wins), losses = VALUES(losses), ' +
    'draws = VALUES(draws), rounds_won = VALUES(rounds_won), rounds_lost = VALUES(rounds_lost), ' +
    'kills = VALUES(kills), deaths = VALUES(deaths), assists = VALUES(assists), selfkills = VALUES(selfkills), ' +
    'teamkills = VALUES(teamkills), points = VALUES(points), caps = VALUES(caps), shots = VALUES(shots), ' +
    'hits = VALUES(hits), headshots = VALUES(headshots), damage_dealt = VALUES(damage_dealt), ' +
    'damage_received = VALUES(damage_received), playtime_sec = VALUES(playtime_sec), ' +
    'first_played = VALUES(first_played), last_played = VALUES(last_played), updated_at = VALUES(updated_at)';

  { [Climb] MySQLTables }
  CM_COLS: array[0..26] of AnsiString = (
    'server_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL', 'kind VARCHAR(8) NOT NULL DEFAULT ''normal''',
    'review_percent INT NULL', 'tier INT NOT NULL DEFAULT 0', 'tier_used INT NOT NULL DEFAULT 1', 'tier_suggested INT NOT NULL DEFAULT 0',
    'runs INT NOT NULL DEFAULT 0', 'finishes INT NOT NULL DEFAULT 0', 'resets INT NOT NULL DEFAULT 0',
    'seconds BIGINT NOT NULL DEFAULT 0', 'first_id INT NOT NULL DEFAULT 0', 'first_date DATETIME NULL',
    'min_ticks INT NOT NULL DEFAULT 0', 'checkpoints VARCHAR(1024) NOT NULL DEFAULT ''''',
    'pure_wr_ticks INT NOT NULL DEFAULT 0', 'pure_wr_id INT NOT NULL DEFAULT 0', 'pure_finishers INT NOT NULL DEFAULT 0',
    'save_wr_ticks INT NOT NULL DEFAULT 0', 'save_wr_id INT NOT NULL DEFAULT 0', 'save_finishers INT NOT NULL DEFAULT 0',
    'updated_at DATETIME NULL', 'finish_histogram MEDIUMTEXT NULL',
    { marked /climb_ranked, gives points ([Climb] RankedMaps) }
    'ranked TINYINT NOT NULL DEFAULT 0', 'scores TINYINT NOT NULL DEFAULT 1',
    { the tele set of the map and its state ('' none, on, off, stale: drawn on another revision) }
    'tele_set INT NOT NULL DEFAULT 0', 'tele_state VARCHAR(16) NOT NULL DEFAULT ''''');
  CM_KEYS = 'PRIMARY KEY (server_id, map_name)';
  SQL_CM_COLS = 'server_id, map_name, kind, tier, tier_used, tier_suggested, runs, finishes, resets, seconds, first_id, ' +
    'first_date, min_ticks, checkpoints, pure_wr_ticks, pure_wr_id, pure_finishers, save_wr_ticks, save_wr_id, ' +
    'save_finishers, updated_at, review_percent, finish_histogram, ranked, scores, tele_set, tele_state';
  SQL_CM_TAIL = 'ON DUPLICATE KEY UPDATE kind = VALUES(kind), tier = VALUES(tier), tier_used = VALUES(tier_used), ' +
    'tier_suggested = VALUES(tier_suggested), runs = VALUES(runs), finishes = VALUES(finishes), resets = VALUES(resets), ' +
    'seconds = VALUES(seconds), first_id = VALUES(first_id), first_date = VALUES(first_date), ' +
    'min_ticks = VALUES(min_ticks), checkpoints = VALUES(checkpoints), pure_wr_ticks = VALUES(pure_wr_ticks), ' +
    'pure_wr_id = VALUES(pure_wr_id), pure_finishers = VALUES(pure_finishers), save_wr_ticks = VALUES(save_wr_ticks), ' +
    'save_wr_id = VALUES(save_wr_id), save_finishers = VALUES(save_finishers), updated_at = VALUES(updated_at), ' +
    'review_percent = VALUES(review_percent), finish_histogram = VALUES(finish_histogram), ranked = VALUES(ranked), ' +
    'scores = VALUES(scores), tele_set = VALUES(tele_set), tele_state = VALUES(tele_state)';
  CT_COLS: array[0..16] of AnsiString = (
    'server_id INT NOT NULL', 'account_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL',
    'climb_mode VARCHAR(8) NOT NULL', 'best_ticks INT NOT NULL DEFAULT 0', 'best_ms BIGINT NOT NULL DEFAULT 0',
    'best_date DATETIME NULL', 'finishes INT NOT NULL DEFAULT 0', 'runs INT NOT NULL DEFAULT 0', 'last_date DATETIME NULL',
    'status VARCHAR(12) NOT NULL DEFAULT ''approved''', 'approved_ticks INT NOT NULL DEFAULT 0',
    'rank_pos INT NOT NULL DEFAULT 0', 'points DOUBLE NOT NULL DEFAULT 0', 'best_run INT NOT NULL DEFAULT 0',
    'splits VARCHAR(255) NOT NULL DEFAULT ''''', 'updated_at DATETIME NULL');
  CT_KEYS = 'PRIMARY KEY (server_id, account_id, map_name, climb_mode), KEY idx_board (server_id, map_name, climb_mode, rank_pos)';
  SQL_CT_COLS = 'server_id, account_id, map_name, climb_mode, best_ticks, best_ms, best_date, finishes, runs, last_date, ' +
    'status, approved_ticks, rank_pos, points, best_run, splits, updated_at';
  SQL_CT_TAIL = 'ON DUPLICATE KEY UPDATE best_ticks = VALUES(best_ticks), best_ms = VALUES(best_ms), ' +
    'best_date = VALUES(best_date), finishes = VALUES(finishes), runs = VALUES(runs), last_date = VALUES(last_date), ' +
    'status = VALUES(status), approved_ticks = VALUES(approved_ticks), rank_pos = VALUES(rank_pos), ' +
    'points = VALUES(points), best_run = VALUES(best_run), splits = VALUES(splits), updated_at = VALUES(updated_at)';
  CR_COLS: array[0..35] of AnsiString = (
    'server_id INT NOT NULL', 'run_id INT NOT NULL', 'account_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL',
    'climb_mode VARCHAR(8) NOT NULL', 'player_name VARCHAR(64) NOT NULL DEFAULT ''''', 'ticks INT NOT NULL DEFAULT 0',
    'ms BIGINT NOT NULL DEFAULT 0', 'run_date DATETIME NULL', 'status VARCHAR(12) NOT NULL DEFAULT ''approved''',
    'flags VARCHAR(128) NOT NULL DEFAULT ''''', 'flag_bits INT NOT NULL DEFAULT 0', 'loads INT NOT NULL DEFAULT 0',
    'saves INT NOT NULL DEFAULT 0', 'max_step_px DOUBLE NOT NULL DEFAULT 0', 'prev_ticks INT NOT NULL DEFAULT 0',
    'splits VARCHAR(255) NOT NULL DEFAULT ''''', 'replay TINYINT NOT NULL DEFAULT 0', 'demo VARCHAR(128) NULL',
    'demo_at INT NOT NULL DEFAULT 0', 'decided_by VARCHAR(64) NULL', 'decided_at DATETIME NULL', 'reason VARCHAR(255) NULL',
    'updated_at DATETIME NULL', 'squad TEXT NULL', 'route_id VARCHAR(25) NULL', 'route_zones VARCHAR(1024) NULL', 'game_views INT NOT NULL DEFAULT 0',
    { the official teleports and launch pads of the run, the tele set at its finish, its events (zs_tele) }
    'teles SMALLINT NOT NULL DEFAULT 0', 'pads SMALLINT NOT NULL DEFAULT 0', 'tele_set INT NOT NULL DEFAULT 0',
    'tele_events TEXT NULL',
    { the best the player raced against and the parts of the way (zs_climbrec version 8) }
    'prev_run INT NOT NULL DEFAULT 0', 'prev_best INT NOT NULL DEFAULT 0', 'prev_splits VARCHAR(255) NOT NULL DEFAULT ''''',
    'auto_splits VARCHAR(255) NOT NULL DEFAULT ''''');
  { the website's lists by date: all runs, a player's, a map's in a mode }
  CR_KEYS = 'PRIMARY KEY (server_id, run_id), KEY idx_map (server_id, map_name), KEY idx_status (server_id, status), ' +
    'KEY idx_map_time (server_id, map_name, climb_mode, ticks, run_id), KEY idx_date (server_id, run_date, run_id), ' +
    'KEY idx_account (server_id, account_id, run_date), KEY idx_map_date (server_id, map_name, climb_mode, run_date, run_id)';
  SQL_CR_COLS = 'server_id, run_id, account_id, map_name, climb_mode, player_name, ticks, ms, run_date, status, flags, ' +
    'flag_bits, loads, saves, max_step_px, prev_ticks, splits, replay, demo, demo_at, decided_by, decided_at, reason, updated_at, ' +
    'squad, route_id, route_zones, game_views, teles, pads, tele_set, tele_events, prev_run, prev_best, prev_splits, auto_splits';
  SQL_CR_TAIL = 'ON DUPLICATE KEY UPDATE account_id = VALUES(account_id), player_name = VALUES(player_name), ' +
    'status = VALUES(status), flags = VALUES(flags), flag_bits = VALUES(flag_bits), max_step_px = VALUES(max_step_px), ' +
    'replay = VALUES(replay), demo = VALUES(demo), demo_at = VALUES(demo_at), decided_by = VALUES(decided_by), ' +
    'decided_at = VALUES(decided_at), reason = VALUES(reason), updated_at = VALUES(updated_at), squad = VALUES(squad), ' +
    'route_id = VALUES(route_id), route_zones = VALUES(route_zones), game_views = VALUES(game_views), ' +
    'teles = VALUES(teles), pads = VALUES(pads), tele_set = VALUES(tele_set), tele_events = VALUES(tele_events), ' +
    'prev_run = VALUES(prev_run), prev_best = VALUES(prev_best), prev_splits = VALUES(prev_splits), auto_splits = VALUES(auto_splits)';
  MEMBER_COLS: array[0..2] of AnsiString = (
    'server_id INT NOT NULL', 'account_id INT NOT NULL', 'run_id INT NOT NULL');
  MEMBER_KEYS = 'PRIMARY KEY (server_id, account_id, run_id), KEY idx_run (server_id, run_id)';
  CRP_COLS: array[0..5] of AnsiString = (
    'server_id INT NOT NULL', 'run_id INT NOT NULL', 'format INT NOT NULL DEFAULT 1', 'bytes INT NOT NULL DEFAULT 0',
    'data MEDIUMBLOB NULL', 'updated_at DATETIME NULL');
  CRP_KEYS = 'PRIMARY KEY (server_id, run_id)';
  CG_COLS: array[0..4] of AnsiString = (
    'server_id INT NOT NULL', 'map_name VARCHAR(64) NOT NULL', 'geo_hash VARCHAR(16) NOT NULL DEFAULT ''''',
    'geometry MEDIUMTEXT NULL', 'updated_at DATETIME NULL');
  CG_KEYS = 'PRIMARY KEY (server_id, map_name)';
  CD_COLS: array[0..11] of AnsiString = (
    'id BIGINT NOT NULL AUTO_INCREMENT', 'server_id INT NOT NULL', 'run_id INT NOT NULL', 'action VARCHAR(16) NOT NULL',
    'reason VARCHAR(255) NULL', 'admin VARCHAR(64) NULL', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
    'applied_at DATETIME NULL', 'result VARCHAR(255) NULL', 'map_name VARCHAR(64) NULL', 'value VARCHAR(32) NULL',
    { the text of a tele set (tele_set) }
    'payload MEDIUMTEXT NULL');
  CD_KEYS = 'PRIMARY KEY (id), KEY idx_open (server_id, applied_at)';
  { the changes of settings.ini the website asks for (the tab "Game settings"): one line per key,
    "Section.Key=value" or "Section.Key" (back to the default); the website may SELECT and INSERT }
  SR_COLS: array[0..8] of AnsiString = (
    'id BIGINT NOT NULL AUTO_INCREMENT', 'server_id INT NOT NULL', 'admin VARCHAR(64) NULL',
    'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP', 'file_hash CHAR(64) NOT NULL DEFAULT ''''',
    'payload MEDIUMTEXT NULL', 'applied_at DATETIME NULL', 'result VARCHAR(255) NULL', 'changes MEDIUMTEXT NULL');
  SR_KEYS = 'PRIMARY KEY (id), KEY idx_open (server_id, applied_at)';
  { a replay bigger than this stays out of the table (the packet limit of the database) }
  REPLAY_SQL_MAX = 6 * 1024 * 1024;
  { a file that is not there is looked for in this many passes, then again with the next whole pass }
  RUN_FILE_TRIES = 20;

type
  { [Climb] the rows of the climb tables }
  TMirrorClimbMap = record
    Name, Kind, Zones: AnsiString;
    FinishHistory: TFinishHistory;
    Tier, TierUsed, TierSug, Runs, Finishes, Resets, FirstId, MinTicks, ReviewPercent: LongInt;
    PureWr, PureWrId, PureN, SaveWr, SaveWrId, SaveN: LongInt;
    Ranked, Scores: LongInt;
    TeleSet: LongInt;
    TeleState: AnsiString;
    Seconds: Int64;
    FirstDate: TDateTime;
  end;

  TMirrorClimbTime = record
    AccountId, Mode, BestTicks, Finishes, Attempts, Status, ApprovedTicks, Rank, BestRun: LongInt;
    MapName, Splits: AnsiString;
    Points: Double;
    BestDate, LastDate: TDateTime;
  end;

  TMirrorClimbRun = record
    RunId, AccountId, Mode, Ticks, Status, Flags, Loads, Saves, MaxStep, PrevTicks, DemoAt: LongInt;
    GameViews: LongInt;
    Teles, Pads, TeleSet: LongInt;
    TeleEvents: AnsiString;
    PrevRun, PrevBest: LongInt;
    PrevSplits, AutoSplits: AnsiString;
    MapName, PlayerName, Splits, DecidedBy, Reason, Demo, RouteId, RouteZones: AnsiString;
    Members: TIntArray;
    WriteMembers: Boolean;
    Squad: AnsiString;           { COOP: the members and their parts as JSON, '' = none }
    Replay: Boolean;
    Date, DecidedDate: TDateTime;
  end;

  TMirrorReplay = record
    RunId: LongInt;
    Path: AnsiString;
    Tries: LongInt;              { the passes that did not find the file }
  end;
  TMirrorReplays = array of TMirrorReplay;

  TMirrorGeo = record
    Name, Hash, Json: AnsiString;
  end;

  { a row of zs_climb_decisions: read by the thread, applied by the engine, its answer written back;
    or a row of zs_settings_requests (Table 1: Value = the hash of settings.ini the website read,
    Payload = the changes, Changes = the keys changed, for the website's history) }
  TMirrorDecision = record
    Id: Int64;
    RunId: LongInt;
    Action, Reason, Admin, Answer: AnsiString;
    MapName, Value: AnsiString;     { a decision about a map: tier, kind, mintime }
    Table: Byte;
    Payload, Changes: AnsiString;
  end;
  TMirrorDecisions = array of TMirrorDecision;

  TMirrorPlayer = record
    ProfileId, Points, RankPos, Kills, Deaths, Assists, Headshots, Shots, Hits, Wins, Loses, Caps: LongInt;
    Name: AnsiString;
    Json, SiteSteam: AnsiString;
    SteamId: AnsiString;   { SharedProfiles/SharedRankings: the account's name on every server }
    Shared: AnsiString;    { its whole record (base64), '' = not in this pass (MirrorRecordDue) }
    Rating: Double;
    PlaySeconds: Int64;
    LastSeen: TDateTime;
  end;

  TMirrorCredential = record
    ProfileId, Iterations: LongInt;
    Registration, Salt, Verifier: AnsiString;
    { the verified recovery address (zs_mail_contacts, the e-mails of the website), '' = none }
    Email: AnsiString;
  end;

  TMirrorMap = record
    MapId, Plays, Kills, Caps: LongInt;
    Name: AnsiString;
    Shared: AnsiString;    { SharedMaps: the whole record of the map (base64), '' = not in this pass }
    Json: AnsiString;      { FullJson: the whole record for the website (MapJson), '' = not in this pass }
    PlaySeconds: Int64;
    LastPlayed: TDateTime;
  end;

  { one player-on-map record ([Matrix]) }
  TMirrorPM = record
    AccountId, Matches, Wins, Losses, Draws, RoundsWon, RoundsLost, Kills, Deaths, Assists: LongInt;
    Selfkills, Teamkills, Points, Caps, Shots, Hits, Headshots: LongInt;
    MapName: AnsiString;
    DamageDealt, DamageReceived: Double;
    PlaySeconds: Int64;
    FirstPlayed, LastPlayed: TDateTime;
  end;

  TMirrorBatch = record
    Players: array of TMirrorPlayer;
    Credentials: array of TMirrorCredential;
    Maps: array of TMirrorMap;
    PlayerMaps: array of TMirrorPM;
    SendPM: Boolean;        { [Matrix] Enabled: the table zs_player_map_stats is written }
    Accounts, PeakOnline: LongInt;
    ClimbReviewMode: AnsiString;
    ClimbProtectionTicks: LongInt;
    ClimbReviewWeb: Boolean;
    TotalMatches: Int64;
    Stamp: TDateTime;
    Full: Boolean;      { holds every account, so rows that are missing may be deleted }
    FullJson: Boolean;  { the rows carry the JSON column }
    SharePlayers: Boolean;  { the player rows carry the SteamID and the whole record }
    ShareMaps: Boolean;     { the map rows carry the whole record }
    ShareServer: Boolean;   { the server row carries its record and the sum of its accounts }
    LiveJson: AnsiString;
    LiveSampleMs: Int64;
    LiveTTL: LongInt;
    ServerBlob, SumBlob: AnsiString;
    ServerJson: AnsiString; { FullJson: the whole record of the server for the website (ServerJson) }
    { [Climb] MySQLTables: the maps whose times changed (every climb map in a whole pass), their
      times and runs, the replays of those runs (ReplaysToMySQL), the geometry of the map that runs,
      the answers to the decisions of the website applied since the last pass }
    SendClimb, SendReplays, ReadDecisions: Boolean;
    ClimbMaps: array of TMirrorClimbMap;
    ClimbTimes: array of TMirrorClimbTime;
    ClimbRuns: array of TMirrorClimbRun;
    ClimbReplays: TMirrorReplays;
    ClimbDemos: TMirrorReplays;           { the runs' demos cut out of the server's (.sdm) }
    ClimbGeo: array of TMirrorGeo;
    ClimbGone: array of LongInt;    { runs deleted since the last pass: their rows go now }
    { a whole pass: the folder of the walls of every climb map played (nickreg/climb/maps/*.json),
      for the maps zs_climb_mapgeo does not have yet; '' = none }
    ClimbGeoDir: AnsiString;
    Decided: TMirrorDecisions;
    { the list of the backups and the keys of the tab "Game settings" ('' = not written) }
    BackupsJson, SettingsJson: AnsiString;
    { [MapVote] ListCommands: the public map lists of the website are read (every 5 minutes);
      ListsEpoch counts the /zs_reload of the engine: lists that could not be read are tried again }
    ReadLists: Boolean;
    ListsEpoch: LongInt;
    { [Rights] FromWebsite: the people of the website's panel with commands of the admins (every 30 seconds) }
    ReadStaff: Boolean;
    { [FightLog]: the log works (FightOn: write, clean), or the server may have fights in the database
      (FightOps: the operations on accounts reach them); KeepDays and MaxSizeMB as they are now }
    FightOn, FightOps: Boolean;
    FightKeepDays, FightMaxMB: LongInt;
  end;

  { Owned by the engine until Submit. Only plain records and strings cross to the SQL thread. }
  TMirrorBuild = class
    Batch: TMirrorBatch;
    Since: TDateTime;
    Online: array of Boolean;
    Ranks: TIntArray;
    NextPlayer, NextMap, NextPM, PlayerRows, CredentialRows, PMRows, PMLimit: LongInt;
    KeyVersion, PMVersion: LongWord;
    ChangeNumber, PMChangeNumber, RunRevision: QWord;
    ClimbNames: TStringList;
    ClimbVersion: LongWord;
    NextClimbMap, NextTime, NextRun, RunLimit: LongInt;
    TimeRows, RunRows, ReplayRows, DemoRows: LongInt;
    MapTimes: TIntArray;
    Best: array[CLIMB_PURE..CLIMB_SAVE] of TClimbTime;
    MapStarted: Boolean;
    Sum: TPlayerProfile;
    Weapons: array[0..WSLOT_COUNT - 1] of TWeaponTotals;
    constructor Create(E: TZSEngine; AFull: Boolean; ASince: TDateTime);
    destructor Destroy; override;
    procedure StartClimb(E: TZSEngine);
    procedure StartClimbMap(E: TZSEngine);
    procedure AddClimbTime(T: PClimbTime);
    procedure FinishClimbMap(E: TZSEngine);
    procedure AddClimbRun(E: TZSEngine; CR: PClimbRunRec);
    function CollectClimbItem(E: TZSEngine): Boolean;
    procedure AddPlayer(E: TZSEngine; k: LongInt);
    procedure AddMap(E: TZSEngine; k: LongInt);
    procedure AddPlayerMap(PR: PPlayerMapStats);
    function CollectSlice(E: TZSEngine): Boolean;
    procedure Finish(E: TZSEngine);
  end;

  { what one key (a SteamID, a map name, a server) holds on each of the other servers }
  TRawEntry = record
    Sid: LongInt;
    Stamp: Int64;
    Data, Sum: AnsiString;
  end;

  TRawGroup = class
    Rows: array of TRawEntry;
    Seen: Boolean;
    function Find(Sid: LongInt): LongInt;
    function Put(Sid: LongInt; Stamp: Int64; const Data, Sum: AnsiString): Boolean;
  end;

  TMirrorThread = class(TThread)
  private
    FLock: TRTLCriticalSection;
    FWake: PRTLEvent;
    FBatch: TMirrorBatch;
    FHasBatch: Boolean;
    FMotion: AnsiString;               { newest sample only, handed to the worker under FLock }
    FMotionMs: Int64;
    { [MySQL] WebLiveChat: the sample of the last run is still to be read, before the first one of this run takes its
      place; its text, waiting for the engine (under FLock) }
    FChatAsk: Boolean;
    FChatOld: AnsiString;
    FBusy: Boolean;
    FStop: Boolean;
    FDoneStamp: TDateTime;
    FFailures: LongInt;
    FMessages: TStringList;
    FLastError: AnsiString;
    FLastErrorMs: Int64;
    FHost, FDatabase, FUser, FPassword, FServerKey: AnsiString;
    FPort, FServerId, FCodepage: LongInt;
    FConn: TMyConnection;
    FWritePM: Boolean;     { [Matrix] Enabled: the table of the player-on-map records }
    { what is read from the other servers (zs_shared) }
    FReadPlayers, FReadMaps, FReadServer: Boolean;
    FStart: LongInt;
    FRawPlayers, FRawMaps, FRawServers: TStringList;   { key -> TRawGroup }
    FSincePlayers, FSinceMaps: Int64;                  { the newest shared_at read (database clock) }
    FListedMs: Int64;
    { [Climb]: the tables, the replays in zs_climb_replays (read once a connection), the decisions
      taken (ClaimRows) and not yet handed to the engine, the answers a failed pass did not write }
    FWriteClimb: Boolean;
    FDecisionsOk: Boolean;   { the table of the website's requests is there }
    FDecisionsSwept: Boolean; { the rows taken before this thread and never answered are marked }
    FSettingsOk, FSettingsSwept: Boolean; { the same for zs_settings_requests }
    FReplaysUp: TStringList;
    FReplaysRead: Boolean;
    FDecisions: TMirrorDecisions;
    { a stop waits for them (AnswersWait): rows are being taken now; a batch with answers is not written yet }
    FClaiming, FAnswersOut: Boolean;
    { the engine lost data/climb-teles.txt: the set decisions of this server, read once and waiting for it }
    FTeleAsk, FTeleNew: Boolean;
    FTeleRows: TStringArray;
    { [Climb]: the website's map votes (zs_web_ratings, for !randomrated), read every 10 minutes and
      waiting for the engine: the names, the sums of the scores and the numbers of votes }
    FRatingNames: TStringArray;
    FRatingSums, FRatingCounts: TIntArray;
    FRatingsNew: Boolean;
    FRatingsMs: Int64;
    FRetryDecided: TMirrorDecisions;
    FRetryGone: TIntArray;
    { [MapVote] ListCommands: the public map lists of the website (zs_web_lists), read every 5 minutes
      when their fingerprint changed (and at least once an hour, for the names of the authors) and
      waiting for the engine; FListsOff: the table is missing or may not be read (1142, 1146), not
      tried again before the next /zs_reload (FListsEpoch) }
    FLists: TWebMapLists;
    FListsState: LongInt;
    FListsNew, FListsOff: Boolean;
    FListsMs, FListsFullMs: Int64;
    FListsPrint: AnsiString;
    FListsEpoch: LongInt;
    { [Rights]: the people of zs_web_staff, new for the engine when something of them changed; FStaffOff: as FListsOff }
    FStaff: TStaffRows;
    FStaffNew, FStaffOff: Boolean;
    FStaffMs: Int64;
    FStaffPrint: AnsiString;
    FStaffEpoch: LongInt;
    { the messages of the website for the players online (zs_inbox): the ask of the engine waiting for the
      thread, the answers waiting for the engine; FInboxOff: the tables cannot be read (1054, 1142, 1146), not tried
      again before the next /zs_reload (FInboxEpoch) }
    FInboxAsk: TInboxAsks;
    FInboxHasAsk: Boolean;
    FInboxAskEpoch: LongInt;
    FInboxNews: TInboxNewsList;
    FInboxNew, FInboxOff: Boolean;
    FInboxEpoch: LongInt;
    FMaxPacket: Int64;                 { the server's max_allowed_packet }
    FReplayBad: TStringList;           { replays the table cannot take (too big, refused): not again }
    FDemosUp, FDemoBad: TStringList;   { the same for the runs' demos (zs_climb_demos) }
    FDemosRead: Boolean;
    { the replays and demos still to send: not written yet, or the pass broke off before them (the engine names a
      run only once, when it changes) }
    FReplaysLeft, FDemosLeft: TMirrorReplays;
    FGeoUp: TStringList;               { the maps zs_climb_mapgeo has (lower case), read once a connection }
    FGeoRead: Boolean;
    { [FightLog]: the list of the engine (it outlives the thread), the SQL of the log, the settings of the last batch }
    FFightQ: TFightQueue;
    FFights: TFightWriter;
    FFightOn: Boolean;
    FFightKeep, FFightMax: LongInt;
    { the last step of a stop (LastStep): until when (MonoMs, 0 = not asked for), the last answers of the engine }
    FFinalUntil: Int64;
    FFinalAnswers: TMirrorDecisions;
    FFinalDone: PRTLEvent;
    procedure FightPass(FinalUntil: Int64);
    function WriteLastAnswers(const Fresh: TMirrorDecisions): Boolean;
    procedure WriteRunMembers(const B: TMirrorBatch; const Sid: AnsiString);
    procedure WriteClimb(const B: TMirrorBatch; const Sid, Stamp: AnsiString);
    procedure WriteAnswers(const Fresh: TMirrorDecisions; const Sid: AnsiString);
    procedure QueueRunFiles(var Left: TMirrorReplays; const Items: TMirrorReplays; const B: TMirrorBatch);
    procedure SendReplays(const B: TMirrorBatch);
    procedure SendRunFiles(const Table, What: AnsiString; const Items: TMirrorReplays; Full: Boolean;
      Up, Bad: TStringList; var Left: TMirrorReplays; var Read: Boolean);
    function SendRunFile(const Table, What: AnsiString; var Item: TMirrorReplay; Up, Bad: TStringList): Boolean;
    procedure SendGeoFiles(const B: TMirrorBatch);
    procedure SweepRunning(const Table: AnsiString);
    procedure ExpireOld(const Table, Only: AnsiString);
    procedure ClaimRows(const Table: AnsiString; const Cand: TMirrorDecisions);
    procedure ReadDecisions;
    procedure ReadTeleRows;
    procedure ReadSettingsRequests;
    procedure ReadRatings;
    procedure ReadLists;
    procedure PutLists(const L: TWebMapLists; State: LongInt);
    procedure ReadStaff;
    procedure InboxPass(const Ask: TInboxAsks; Epoch: LongInt);
    procedure ReadInbox(const Ask: TInboxAsks; var L: TInboxNewsList);
    procedure PutInbox(const L: TInboxNewsList);
    function Scalar1(const SQL: AnsiString): AnsiString;
    procedure Report(const Msg: AnsiString; IsError: Boolean);
    procedure Connect;
    procedure Disconnect;
    procedure WriteBatch(const B: TMirrorBatch);
    procedure WriteLive(const Data: AnsiString; SampleMs: Int64; TTL: LongInt);
    procedure SyncShared;
    procedure SyncRows(Raw: TStringList; const Table, KeyCol: AnsiString; var Since: Int64; Listing: Boolean;
      Changed: TStringList);
    procedure SyncServers;
    procedure RebuildPlayer(const Id: AnsiString);
    procedure RebuildMap(const Key: AnsiString);
  protected
    procedure Execute; override;
  public
    constructor Create(E: TZSEngine);
    destructor Destroy; override;
    function Busy: Boolean;
    function DoneStamp: TDateTime;
    function Failures: LongInt;
    procedure Submit(var B: TMirrorBatch);
    procedure SubmitMotion(const Data: AnsiString; SampleMs: Int64);
    function TakeMessage(out Msg: AnsiString): Boolean;
    { [MySQL] WebLiveChat: the sample this server had in the database when the copy started, once }
    function TakeOldSample(out Data: AnsiString): Boolean;
    { [Climb]: the decisions of the website read since the last call }
    function TakeDecisions(out D: TMirrorDecisions): Boolean;
    { read the tele set decisions of this server again (AskTeleRows), the rows when they came }
    procedure AskTeleRows;
    function TakeTeleRows(out Rows: TStringArray): Boolean;
    { [Climb]: the map votes of the website when they were read again since the last call }
    function TakeRatings(out Names: TStringArray; out Sums, Counts: TIntArray): Boolean;
    { [MapVote] ListCommands: the map lists of the website when they were read again since the last
      call, and whether they can be read (TZSEngine.WebListsState) }
    function TakeLists(out L: TWebMapLists; out State: LongInt): Boolean;
    { [Rights]: the people of the website's panel when they changed since the last call }
    function TakeStaff(out Rows: TStaffRows): Boolean;
    { the messages of the website of these players, read at the thread's next turn (only on an open
      connection: the passes open it), and the answers read since the last call }
    procedure SubmitInbox(const Ask: TInboxAsks; Epoch: LongInt);
    function TakeInbox(out L: TInboxNewsList): Boolean;
    { the stop: Answers (the last ones of the engine) and the fights waiting are written now, waiting TimeoutMs at most }
    procedure LastStep(const Answers: TMirrorDecisions; TimeoutMs: LongInt);
    { answers on their way to the database, or requests taken that the engine has not got yet }
    function AnswersWait: Boolean;
    procedure StopAndWait;
    { after StopAndWait: the answers no pass has written, the oldest first }
    function AnswersLeft: TMirrorDecisions;
  end;

var
  Owner: TZSEngine = nil;
  OwnerKey: AnsiString = '';        { the settings the thread was made with (MirrorKey) }
  Mirror: TMirrorThread = nil;
  Building: TMirrorBuild = nil;
  LastRanks: TIntArray;
  LastKeyVersion, LastPMKeyVersion, LastClimbKeyVersion: LongWord;
  LastChangeNumber, LastPMChangeNumber, LastRunRevision: QWord;
  LastRunMs: Int64;
  LastMotionCheck, LastMotionSent: Int64;
  LastMotionJson: AnsiString;
  LastFullMs: Int64;
  { [Climb]: the answers to decisions of the website the engine applied, for the next pass }
  Decided: TMirrorDecisions = nil;
  { The whole seconds of the newest updated_at a pass wrote: every pass writes a later one. A whole
    pass deletes the rows older than its own, and DATETIME keeps whole seconds - the first pass of
    a copy started again (a reload of settings.ini) could fall into the second of the pass before
    it and keep a row that is gone. Only one copy runs at a time, the next after the last stopped. }
  LastStampSec: Int64 = 0;

{ ---------------- what the other servers wrote ---------------- }

function TRawGroup.Find(Sid: LongInt): LongInt;
var
  k: LongInt;
begin
  for k := 0 to High(Rows) do
    if Rows[k].Sid = Sid then
      Exit(k);
  Result := -1;
end;

{ True when the row is new or changed }
function TRawGroup.Put(Sid: LongInt; Stamp: Int64; const Data, Sum: AnsiString): Boolean;
var
  k: LongInt;
begin
  k := Find(Sid);
  if k < 0 then
  begin
    k := Length(Rows);
    SetLength(Rows, k + 1);
    Rows[k].Sid := Sid;
  end
  else if (Rows[k].Stamp = Stamp) and (Stamp <> 0) then
    Exit(False);
  Rows[k].Stamp := Stamp;
  Rows[k].Data := Data;
  Rows[k].Sum := Sum;
  Result := True;
end;

function NewRawList: TStringList;
begin
  Result := TStringList.Create;
  Result.Sorted := True;
  Result.Duplicates := dupIgnore;
  Result.CaseSensitive := True;
  Result.OwnsObjects := True;
end;

{ the other servers found in a list }
function ServersIn(Raw: TStringList): LongInt;
var
  Seen: TStringList;
  i, k: LongInt;
begin
  Seen := TStringList.Create;
  try
    Seen.Sorted := True;
    Seen.Duplicates := dupIgnore;
    for i := 0 to Raw.Count - 1 do
      for k := 0 to High(TRawGroup(Raw.Objects[i]).Rows) do
        Seen.Add(IntToStr(TRawGroup(Raw.Objects[i]).Rows[k].Sid));
    Result := Seen.Count;
  finally
    Seen.Free;
  end;
end;

{ ---------------- thread ---------------- }

constructor TMirrorThread.Create(E: TZSEngine);
begin
  InitCriticalSection(FLock);
  FWake := RTLEventCreate;
  FMessages := TStringList.Create;
  FHost := E.Cfg.MySQLHost;
  FPort := E.Cfg.MySQLPort;
  FDatabase := E.Cfg.MySQLDatabase;
  FUser := E.Cfg.MySQLUser;
  FPassword := E.Cfg.MySQLPassword;
  FServerKey := E.Cfg.MySQLServerPublicKey;
  FServerId := E.Cfg.MySQLServerID;
  FCodepage := E.Cfg.SourceCodepage;
  FReadPlayers := E.Cfg.MySQLShareProfiles or E.Cfg.MySQLShareRankings;
  FReadMaps := E.Cfg.MySQLShareMaps;
  FReadServer := E.Cfg.MySQLShareWeapons or E.Cfg.MySQLShareServer;
  FWritePM := E.Cfg.MatrixEnabled;
  FWriteClimb := E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL;
  FChatAsk := E.Cfg.WebLiveChat;
  FReplaysUp := TStringList.Create;
  FReplaysUp.Sorted := True;
  FReplaysUp.Duplicates := dupIgnore;
  FGeoUp := TStringList.Create;
  FGeoUp.Sorted := True;
  FGeoUp.Duplicates := dupIgnore;
  FReplayBad := TStringList.Create;
  FReplayBad.Sorted := True;
  FReplayBad.Duplicates := dupIgnore;
  FDemosUp := TStringList.Create;
  FDemosUp.Sorted := True;
  FDemosUp.Duplicates := dupIgnore;
  FDemoBad := TStringList.Create;
  FDemoBad.Sorted := True;
  FDemoBad.Duplicates := dupIgnore;
  FStart := E.Cfg.StartingPoints;
  FRawPlayers := NewRawList;
  FRawMaps := NewRawList;
  FRawServers := NewRawList;
  FFightQ := E.FightQueue;
  FFights := TFightWriter.Create(FFightQ, FServerId);
  FFightOn := E.FightLogActive;
  FFightKeep := FlKeepDays(E.Cfg);
  FFightMax := E.Cfg.FightLogMaxSizeMB;
  FFinalDone := RTLEventCreate;
  FreeOnTerminate := False;
  inherited Create(False);
end;

destructor TMirrorThread.Destroy;
begin
  Disconnect;
  FMessages.Free;
  FRawPlayers.Free;
  FRawMaps.Free;
  FRawServers.Free;
  FReplaysUp.Free;
  FGeoUp.Free;
  FReplayBad.Free;
  FDemosUp.Free;
  FDemoBad.Free;
  FFights.Free;
  RTLEventDestroy(FFinalDone);
  RTLEventDestroy(FWake);
  DoneCriticalSection(FLock);
  WipeString(FPassword);
  inherited Destroy;
end;

procedure TMirrorThread.Report(const Msg: AnsiString; IsError: Boolean);
begin
  { the same connection error every minute would flood the console }
  if IsError and (Msg = FLastError) and (MonoMs - FLastErrorMs < ERROR_REPEAT_MS) then
    Exit;
  if IsError then
  begin
    FLastError := Msg;
    FLastErrorMs := MonoMs;
  end
  else
    FLastError := '';
  EnterCriticalSection(FLock);
  try
    FMessages.Add(Msg);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.Connect;
var
  C: TMyConnection;
begin
  { a connection the database ended while it waited (a restart, wait_timeout) is made again here,
    instead of failing the pass that finds it }
  if (FConn <> nil) and FConn.Usable then
    Exit;
  Disconnect;
  C := TMyConnection.Create;
  C.Host := FHost;
  C.Port := FPort;
  C.Database := FDatabase;
  C.User := FUser;
  C.Password := FPassword;
  C.ServerPublicKey := FServerKey;
  { StopAndWait reaches the connection under the lock, to cut it }
  EnterCriticalSection(FLock);
  try
    FConn := C;
  finally
    LeaveCriticalSection(FLock);
  end;
  if FStop then
    FConn.Abort;
  FConn.Connect;
  MyPrepareTable(FConn, 'zs_players', PLAYER_COLS, PLAYER_KEYS);
  MyPrepareTable(FConn, 'zs_player_credentials', CREDENTIAL_COLS, 'PRIMARY KEY (server_id, profile_id)');
  MyPrepareTable(FConn, 'zs_mail_contacts', CONTACT_COLS, 'PRIMARY KEY (server_id, profile_id), KEY by_email (email)');
  MyPrepareTable(FConn, 'zs_maps', MAP_COLS, MAP_KEYS);
  MyPrepareTable(FConn, 'zs_server', SERVER_COLS, SERVER_KEYS);
  MyPrepareTable(FConn, 'zs_server_live', LIVE_COLS, SERVER_KEYS);
  { a table of an older build has data TEXT: widen it once (a server without the right keeps the old
    column; the sample is then cut to fit, PublicLiveJson) }
  try
    if LowerCase(Scalar1('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ' +
      'AND TABLE_NAME = ''zs_server_live'' AND COLUMN_NAME = ''data''')) = 'text' then
      FConn.Exec('ALTER TABLE zs_server_live MODIFY data MEDIUMTEXT NULL');
  except
  end;
  if FWritePM then
    MyPrepareTable(FConn, 'zs_player_map_stats', PM_COLS, PM_KEYS);
  { the website's requests: of [Climb], and on every server the map statistics reset; without
    [Climb] a table that cannot be made costs only the requests }
  try
    MyPrepareTable(FConn, 'zs_climb_decisions', CD_COLS, CD_KEYS);
    FDecisionsOk := True;
  except
    on Ex: Exception do
    begin
      FDecisionsOk := False;
      if FWriteClimb then
        raise;
      Report('the website requests (zs_climb_decisions): ' + Ex.Message, True);
    end;
  end;
  { the changes of settings.ini asked by the website; a table that cannot be made costs only them }
  try
    MyPrepareTable(FConn, 'zs_settings_requests', SR_COLS, SR_KEYS);
    FSettingsOk := True;
  except
    on Ex: Exception do
    begin
      FSettingsOk := False;
      Report('the website settings requests (zs_settings_requests): ' + Ex.Message, False);
    end;
  end;
  if FWriteClimb then
  begin
    MyPrepareTable(FConn, 'zs_climb_maps', CM_COLS, CM_KEYS);
    MyPrepareTable(FConn, 'zs_climb_times', CT_COLS, CT_KEYS);
    MyPrepareTable(FConn, 'zs_climb_runs', CR_COLS, CR_KEYS);
    MyPrepareTable(FConn, 'zs_climb_run_members', MEMBER_COLS, MEMBER_KEYS);
    MyPrepareTable(FConn, 'zs_climb_replays', CRP_COLS, CRP_KEYS);
    MyPrepareTable(FConn, 'zs_climb_demos', CRP_COLS, CRP_KEYS);
    MyPrepareTable(FConn, 'zs_climb_mapgeo', CG_COLS, CG_KEYS);
    FReplaysRead := False;
    FDemosRead := False;
    FGeoRead := False;
  end;
  { the largest statement the server takes: the replays of [Climb], the fights of [FightLog] }
  FMaxPacket := 4 * 1024 * 1024;
  try
    FMaxPacket := StrToInt64Def(Scalar1('SELECT @@max_allowed_packet'), FMaxPacket);
  except
  end;
  { the fight log reads its table again on a new connection (a lost answer, the numbers) }
  FFights.Reset;
  { the other servers read what changed since they last looked; a database that refuses the index has a
    slower search, no more }
  if FReadPlayers then
    try
      MyPrepareTable(FConn, 'zs_players', PLAYER_COLS, 'KEY idx_shared (shared_at)');
    except
    end;
  Report(Format('connected to %s:%d/%s (%s)', [FHost, FPort, FDatabase, FConn.ServerVersion]), False);
end;

procedure TMirrorThread.Disconnect;
var
  C: TMyConnection;
begin
  EnterCriticalSection(FLock);
  try
    C := FConn;
    FConn := nil;
  finally
    LeaveCriticalSection(FLock);
  end;
  if C <> nil then
  begin
    C.Close;
    WipeString(C.Password);
    C.Free;
  end;
end;

{$I zs_mysql_write.inc}
{$I zs_mysql_read.inc}

{ The rows of one table the other servers wrote, by key (an account's SharedIdentity - its SteamID
  or its computer - or a map name): the rows written since the newest one read before (with two
  minutes to spare, for passes that were still open), or every row the first time. Listing reads
  every key again - without the records - so rows the other servers deleted leave the pool as
  well. The keys whose rows changed go into Changed. }
procedure TMirrorThread.SyncRows(Raw: TStringList; const Table, KeyCol: AnsiString; var Since: Int64; Listing: Boolean;
  Changed: TStringList);
var
  C: TMyCursor;
  Where, Key: AnsiString;
  Sid, i, k: LongInt;
  Stamp, Newest, Old: Int64;
  G: TRawGroup;
begin
  Old := Since;
  try
    Where := ' FROM ' + Table + ' WHERE server_id <> ' + MyInt(FServerId) + ' AND ' + KeyCol + ' IS NOT NULL' +
      ' AND shared_data IS NOT NULL';
    Newest := Since;
    if Since > 0 then
      C := FConn.Open('SELECT ' + KeyCol + ', server_id, UNIX_TIMESTAMP(shared_at), shared_data' + Where +
        ' AND shared_at >= FROM_UNIXTIME(' + IntToStr(Since - 120) + ')')
    else
      C := FConn.Open('SELECT ' + KeyCol + ', server_id, UNIX_TIMESTAMP(shared_at), shared_data' + Where);
    try
      while C.Next do
      begin
        if FStop then
          Break;
        Key := Trim(C.Str(0));
        if KeyCol = 'name' then
          Key := LowerCase(Key);
        Sid := C.Int(1);
        Stamp := C.Int(2);
        if (Key = '') or (Sid = FServerId) then
          Continue;
        if Stamp > Newest then
          Newest := Stamp;
        i := Raw.IndexOf(Key);
        if i < 0 then
          i := Raw.AddObject(Key, TRawGroup.Create);
        if TRawGroup(Raw.Objects[i]).Put(Sid, Stamp, DecodeStringBase64(C.Str(3)), '') then
          Changed.Add(Key);
      end;
    finally
      C.Free;
    end;
    Since := Newest;
    if not Listing or FStop then
      Exit;
    { the keys and servers that are still there; the rows of the others are dropped }
    C := FConn.Open('SELECT ' + KeyCol + ', server_id' + Where);
    try
      while C.Next do
      begin
        Key := Trim(C.Str(0));
        if KeyCol = 'name' then
          Key := LowerCase(Key);
        i := Raw.IndexOf(Key);
        if i < 0 then
          Continue;
        G := TRawGroup(Raw.Objects[i]);
        k := G.Find(C.Int(1));
        if k >= 0 then
          G.Rows[k].Stamp := -Abs(G.Rows[k].Stamp) - 1;   { marked as seen }
      end;
    finally
      C.Free;
    end;
    for i := Raw.Count - 1 downto 0 do
    begin
      G := TRawGroup(Raw.Objects[i]);
      for k := High(G.Rows) downto 0 do
        if G.Rows[k].Stamp >= 0 then
        begin
          { not seen: the other server deleted it }
          G.Rows[k] := G.Rows[High(G.Rows)];
          SetLength(G.Rows, Length(G.Rows) - 1);
          Changed.Add(Raw[i]);
        end
        else
          G.Rows[k].Stamp := -G.Rows[k].Stamp - 1;
      if Length(G.Rows) = 0 then
        Raw.Delete(i);
    end;
  except
    { a cut connection half way: what the rows read so far changed is not built yet. The next pass
      reads them again (Since stays) and finds them changed (their stamps are cleared); the marks of
      the listing are taken back. }
    Since := Old;
    for i := 0 to Raw.Count - 1 do
    begin
      G := TRawGroup(Raw.Objects[i]);
      for k := 0 to High(G.Rows) do
        if G.Rows[k].Stamp < 0 then
          G.Rows[k].Stamp := -G.Rows[k].Stamp - 1;
    end;
    for i := 0 to Changed.Count - 1 do
    begin
      k := Raw.IndexOf(Changed[i]);
      if k >= 0 then
      begin
        G := TRawGroup(Raw.Objects[k]);
        for Sid := 0 to High(G.Rows) do
          G.Rows[Sid].Stamp := 0;
      end;
    end;
    raise;
  end;
end;

{ one account of the pool (SharedIdentity): every other server's record of it added up }
procedure TMirrorThread.RebuildPlayer(const Id: AnsiString);
var
  i, k, n: LongInt;
  Others, P: TPlayerProfile;
  Gain: Int64;
  Name: AnsiString;
  Latest: Double;
  G: TRawGroup;
begin
  i := FRawPlayers.IndexOf(Id);
  if i < 0 then
  begin
    PoolDropPlayer(Id);
    Exit;
  end;
  G := TRawGroup(FRawPlayers.Objects[i]);
  ClearProfile(Others);
  Gain := 0;
  n := 0;
  Name := '';
  Latest := -1;
  for k := 0 to High(G.Rows) do
  begin
    ClearProfile(P);
    if not DecodeProfile(G.Rows[k].Data, P) then
      Continue;
    AlignPeriods(Others, P);
    MergeProfileInto(Others, P, FStart);
    Inc(Gain, Int64(P.Points) - FStart);
    Inc(n);
    if P.LastPlayedTime > Latest then
    begin
      Latest := P.LastPlayedTime;
      Name := P.ActiveName;
    end;
  end;
  if n = 0 then
    PoolDropPlayer(Id)
  else
    PoolPutPlayer(Id, Name, Others, Gain, n);
end;

procedure TMirrorThread.RebuildMap(const Key: AnsiString);
var
  i, k, n: LongInt;
  Others, M: TMapProfile;
  G: TRawGroup;
begin
  i := FRawMaps.IndexOf(Key);
  if i < 0 then
  begin
    PoolDropMap(Key);
    Exit;
  end;
  G := TRawGroup(FRawMaps.Objects[i]);
  ClearMap(Others);
  n := 0;
  for k := 0 to High(G.Rows) do
  begin
    ClearMap(M);
    if not DecodeMap(G.Rows[k].Data, M) then
      Continue;
    MergeMapInto(Others, M);
    if Others.MapName = '' then
      Others.MapName := M.MapName;
    Inc(n);
  end;
  if n = 0 then
    PoolDropMap(Key)
  else
    PoolPutMap(Key, Others, n);
end;

{ the server rows are few and small: all of them every pass, the pool built again on a change }
procedure TMirrorThread.SyncServers;
var
  C: TMyCursor;
  Changed: Boolean;
  i, k, n: LongInt;
  Others, S: TServerRecords;
  Sums, P: TPlayerProfile;
  G: TRawGroup;
  Key: AnsiString;
begin
  Changed := False;
  for i := 0 to FRawServers.Count - 1 do
    TRawGroup(FRawServers.Objects[i]).Seen := False;
  C := FConn.Open('SELECT server_id, UNIX_TIMESTAMP(shared_at), shared_data, shared_sum FROM zs_server WHERE server_id <> ' +
    MyInt(FServerId) + ' AND shared_data IS NOT NULL');
  try
    while C.Next do
    begin
      Key := IntToStr(C.Int(0));
      i := FRawServers.IndexOf(Key);
      if i < 0 then
        i := FRawServers.AddObject(Key, TRawGroup.Create);
      G := TRawGroup(FRawServers.Objects[i]);
      G.Seen := True;
      if G.Put(C.Int(0), C.Int(1), DecodeStringBase64(C.Str(2)), DecodeStringBase64(C.Str(3))) then
        Changed := True;
    end;
  finally
    C.Free;
  end;
  for i := FRawServers.Count - 1 downto 0 do
    if not TRawGroup(FRawServers.Objects[i]).Seen then
    begin
      FRawServers.Delete(i);
      Changed := True;
    end;
  if Changed or (SharedServerCount(POOL_SERVER) <> FRawServers.Count) then
  begin
    ClearServer(Others);
    ClearProfile(Sums);
    n := 0;
    for i := 0 to FRawServers.Count - 1 do
    begin
      G := TRawGroup(FRawServers.Objects[i]);
      for k := 0 to High(G.Rows) do
      begin
        ClearServer(S);
        if not DecodeServer(G.Rows[k].Data, S) then
          Continue;
        MergeServerInto(Others, S);
        ClearProfile(P);
        if DecodeProfile(G.Rows[k].Sum, P) then
          SumProfileCounters(Sums, P);
        Inc(n);
      end;
    end;
    PoolPutServer(Others, Sums, n);
  end;
  PoolLoaded(POOL_SERVER, FRawServers.Count);
end;

procedure TMirrorThread.SyncShared;
var
  Changed: TStringList;
  Listing: Boolean;
  i: LongInt;
begin
  { every quarter of an hour the keys are read again, for the rows the other servers deleted }
  Listing := MonoMs - FListedMs >= 15 * 60 * 1000;
  if Listing then
    FListedMs := MonoMs;
  Changed := TStringList.Create;
  try
    Changed.Sorted := True;
    Changed.Duplicates := dupIgnore;
    Changed.CaseSensitive := True;
    if FReadPlayers and not FStop then
    begin
      SyncRows(FRawPlayers, 'zs_players', 'steam_id', FSincePlayers, Listing, Changed);
      for i := 0 to Changed.Count - 1 do
        RebuildPlayer(Changed[i]);
      PoolLoaded(POOL_PROFILES, 0);
    end;
    Changed.Clear;
    if FReadMaps and not FStop then
    begin
      SyncRows(FRawMaps, 'zs_maps', 'name', FSinceMaps, Listing, Changed);
      for i := 0 to Changed.Count - 1 do
        RebuildMap(Changed[i]);
      PoolLoaded(POOL_MAPS, ServersIn(FRawMaps));
    end;
    if FReadServer and not FStop then
      SyncServers;
  finally
    Changed.Free;
  end;
end;

procedure TMirrorThread.WriteLive(const Data: AnsiString; SampleMs: Int64; TTL: LongInt);
var
  Old: AnsiString;
begin
  if FChatAsk then
  begin
    FChatAsk := False;
    Old := Scalar1('SELECT data FROM zs_server_live WHERE server_id = ' + MyInt(FServerId));
    EnterCriticalSection(FLock);
    FChatOld := Old;
    LeaveCriticalSection(FLock);
  end;
  FConn.Exec('INSERT INTO zs_server_live (server_id, sampled_at, ttl_seconds, data) VALUES (' + MyInt(FServerId) +
    ', DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' + MyInt(Max(Int64(0), MonoMs - SampleMs) div 1000) + ' SECOND), ' +
    MyInt(TTL) + ', ' + MyStr(Data) + ') ON DUPLICATE KEY UPDATE sampled_at=VALUES(sampled_at), ' +
    'ttl_seconds=VALUES(ttl_seconds), data=VALUES(data)');
end;

{ [FightLog]: a pass of the fight log on the connection of the copy (after the statistics), or the last try of the
  stop (FinalUntil <> 0); a failure is said and costs only this pass (the fights stay on the list) }
procedure TMirrorThread.FightPass(FinalUntil: Int64);
var
  k: LongInt;
begin
  try
    Connect;
    if FinalUntil <> 0 then
      FFights.Final(FConn, FFightOn, FFightKeep, FFightMax, FMaxPacket, FinalUntil)
    else
      FFights.Pass(FConn, FFightOn, FFightKeep, FFightMax, FMaxPacket);
  except
    on Ex: Exception do
    begin
      Report('fight log: ' + Ex.Message, True);
      Disconnect;
    end;
  end;
  for k := 0 to FFights.Messages.Count - 1 do
    Report(FFights.Messages[k], False);
  FFights.Messages.Clear;
end;

{ the last step of a stop: the answers no pass has written, then the requests that were taken and never reached the
  engine go back to the ones waiting, for the next start. False: the database does not take them, so the fights need
  not try it either }
function TMirrorThread.WriteLastAnswers(const Fresh: TMirrorDecisions): Boolean;
const
  TABLES: array[0..1] of AnsiString = ('zs_climb_decisions', 'zs_settings_requests');
var
  Back: TMirrorDecisions;
  k: LongInt;
begin
  Result := True;
  FRetryDecided := Concat(FRetryDecided, Fresh);
  if not TakeDecisions(Back) and (FRetryDecided = nil) then
    Exit;
  try
    Connect;
    WriteAnswers(nil, MyInt(FServerId));
    FRetryDecided := nil;
    for k := 0 to High(Back) do
      FConn.Exec('UPDATE ' + TABLES[Back[k].Table] + ' SET result = NULL WHERE id = ' + MyInt(Back[k].Id) +
        ' AND server_id = ' + MyInt(FServerId) + ' AND applied_at IS NULL AND result = ''running''');
  except
    on Ex: Exception do
    begin
      Report('the last answers to the website: ' + Ex.Message, True);
      Disconnect;
      Result := False;
    end;
  end;
end;

procedure TMirrorThread.Execute;
var
  B: TMirrorBatch;
  Motion: AnsiString;
  SampleMs, Final: Int64;
  Have, Wrote, HaveAsk: Boolean;
  Last: TMirrorDecisions;
  AskEpoch: LongInt;
  Ask: TInboxAsks;

  { the connection for the next step of a pass that wrote its batch: a step that failed has closed it. When it
    cannot be made again the steps left wait for the next pass, else each of them would wait for the database }
  function Ready: Boolean;
  begin
    Result := Wrote and not FStop;
    if Result then
      try
        Connect;
      except
        on Ex: Exception do
        begin
          Report(Ex.Message, True);
          Disconnect;
          Wrote := False;
          Result := False;
        end;
      end;
  end;

begin
  GuardWorkerThread;
  CrashThread(CT_MIRROR);
  AskEpoch := 0;
  while not FStop do
  begin
    RTLEventWaitFor(FWake, 1000);
    EnterCriticalSection(FLock);
    try
      Final := FFinalUntil;
      FFinalUntil := 0;
      Last := FFinalAnswers;
      FFinalAnswers := nil;
      Have := FHasBatch;
      Motion := FMotion;
      SampleMs := FMotionMs;
      FMotion := '';
      if Have then
      begin
        B := FBatch;
        FBatch := Default(TMirrorBatch);
        FHasBatch := False;
      end;
      HaveAsk := FInboxHasAsk;
      if HaveAsk then
      begin
        Ask := FInboxAsk;
        AskEpoch := FInboxAskEpoch;
        FInboxAsk := nil;
        FInboxHasAsk := False;
      end;
    finally
      LeaveCriticalSection(FLock);
    end;
    if FStop then Break;
    { the last step of a stop: the answers first, also those of a batch that waits now; they are few and short }
    if Final <> 0 then
    begin
      if Have then
        Last := Concat(B.Decided, Last);
      if WriteLastAnswers(Last) and ((FFightQ.Count > 0) or FFightQ.HasOps) then
        FightPass(Final);
      RTLEventSetEvent(FFinalDone);
      { a request taken after this would reach nobody }
      Break;
    end;
    { the messages of the website of the players online, before a pass that may take a while }
    if HaveAsk then
    begin
      InboxPass(Ask, AskEpoch);
      Ask := nil;
    end;
    if not Have then
    begin
      { Let the normal mirror pass establish/recover the connection with its usual backoff. }
      if (Motion <> '') and (MonoMs - SampleMs < 2000) and (FConn <> nil) and FConn.Connected then
        try
          WriteLive(Motion, SampleMs, 12);
        except
          on Ex: Exception do begin Report('live map: ' + Ex.Message, True); Disconnect end;
        end;
      Continue;
    end;
    Wrote := False;
    if Length(FRetryGone) > 0 then
      B.ClimbGone := Concat(FRetryGone, B.ClimbGone);
    try
      Connect;
      WriteBatch(B);
      Wrote := True;
      EnterCriticalSection(FLock);
      FDoneStamp := B.Stamp;
      FFailures := 0;
      FAnswersOut := False;
      LeaveCriticalSection(FLock);
    except
      on Ex: Exception do
      begin
        if (Ex is EMyError) and (EMyError(Ex).Code = 1366) and
           (Pos('incorrect string value', LowerCase(Ex.Message)) > 0) then
          Report('mirror failed: ' + Ex.Message + '. Check the character set of the existing table and column; ' +
            'the website tables use utf8mb4.', True)
        else
          Report('mirror failed: ' + Ex.Message, True);
        Disconnect;
        EnterCriticalSection(FLock);
        Inc(FFailures);
        LeaveCriticalSection(FLock);
        FRetryGone := B.ClimbGone;
        { the answers to the decisions go with the next pass }
        FRetryDecided := Concat(FRetryDecided, B.Decided);
      end;
    end;
    { the runs of a batch that went in are not named again: their files are kept until they are sent }
    if Wrote and B.SendReplays then
    begin
      QueueRunFiles(FReplaysLeft, B.ClimbReplays, B);
      QueueRunFiles(FDemosLeft, B.ClimbDemos, B);
    end;
    { [FightLog]: the fights after the statistics, with the settings of this batch }
    if (B.FightOn or B.FightOps) and Ready then
    begin
      FFightOn := B.FightOn;
      FFightKeep := B.FightKeepDays;
      FFightMax := B.FightMaxMB;
      FightPass(0);
    end;
    { the decisions of the website }
    if B.ReadDecisions and FDecisionsOk and Ready then
      try
        ReadDecisions;
      except
        on Ex: Exception do
        begin
          Report('reading zs_climb_decisions: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    if B.ReadDecisions and FDecisionsOk and FTeleAsk and Ready then
      try
        ReadTeleRows;
      except
        on Ex: Exception do
        begin
          Report('reading the tele sets of zs_climb_decisions: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    if B.ReadDecisions and FSettingsOk and Ready then
      try
        ReadSettingsRequests;
      except
        on Ex: Exception do
        begin
          Report('reading zs_settings_requests: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    { [MapVote] ListCommands: the map lists of the website (!lists, !list), every 5 minutes; after a
      /zs_reload at once, and tried again when they could not be read }
    if Wrote and B.ReadLists and not FStop then
    begin
      if B.ListsEpoch <> FListsEpoch then
      begin
        FListsEpoch := B.ListsEpoch;
        FListsOff := False;
        FListsMs := 0;
        FListsPrint := '';
      end;
      if not FListsOff and ((FListsMs = 0) or (MonoMs - FListsMs >= 5 * 60 * 1000)) and Ready then
        try
          FListsMs := MonoMs;
          ReadLists;
        except
          on Ex: Exception do
          begin
            { no table (the website's community.sql not applied) or no right to read it: said once }
            if (Ex is EMyError) and ((EMyError(Ex).Code = 1142) or (EMyError(Ex).Code = 1146)) then
            begin
              FListsOff := True;
              FListsPrint := '';
              PutLists(nil, 2);
              Report('the map lists of the website cannot be read (' + Ex.Message + '): !lists and !list stay ' +
                'without lists until /zs_reload', True);
            end
            else
              Report('reading zs_web_lists: ' + Ex.Message, True);
            Disconnect;
          end;
        end;
    end;
    { [Rights]: who may use commands of the admins by their SteamID. A database without the table (no website, or one before
      7.32.0) has nobody: nothing to tell }
    if Wrote and B.ReadStaff and not FStop then
    begin
      if B.ListsEpoch <> FStaffEpoch then
      begin
        FStaffEpoch := B.ListsEpoch;
        FStaffOff := False;
        FStaffMs := 0;
      end;
      if not FStaffOff and ((FStaffMs = 0) or (MonoMs - FStaffMs >= 30 * 1000)) and Ready then
        try
          FStaffMs := MonoMs;
          ReadStaff;
        except
          on Ex: Exception do
          begin
            if (Ex is EMyError) and (EMyError(Ex).Code = 1146) then
              { looked for again in ten minutes: the website may get its table while the game runs }
              FStaffMs := MonoMs + 10 * 60 * 1000
            else if (Ex is EMyError) and (EMyError(Ex).Code = 1142) then
            begin
              FStaffOff := True;
              Report('the moderators and admins of the website cannot be read (' + Ex.Message + '): nobody gets ' +
                'commands by a SteamID of that list until /zs_reload', True);
            end
            else
              Report('reading zs_web_staff: ' + Ex.Message, True);
            Disconnect;
          end;
        end;
    end;
    { [Climb]: the map votes of the website (!randomrated), every 10 minutes }
    if B.SendClimb and ((FRatingsMs = 0) or (MonoMs - FRatingsMs >= 10 * 60 * 1000)) and Ready then
      try
        FRatingsMs := MonoMs;
        ReadRatings;
      except
        on Ex: Exception do
        begin
          Report('reading zs_web_ratings: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    if B.SendClimb and FWriteClimb and B.SendReplays and Ready then
      try
        SendReplays(B);
      except
        on Ex: Exception do
        begin
          Report('zs_climb_replays: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    if B.SendClimb and FWriteClimb and (B.ClimbGeoDir <> '') and Ready then
      try
        SendGeoFiles(B);
      except
        on Ex: Exception do
        begin
          Report('zs_climb_mapgeo: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    { then what the other servers wrote, for the Shared switches of this one; the copy went in, so
      a failure here is not a failed pass (that would lengthen the pause of the copy) }
    if (FReadPlayers or FReadMaps or FReadServer) and Ready then
      try
        SyncShared;
      except
        on Ex: Exception do
        begin
          Report('reading what the other servers wrote failed: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    B := Default(TMirrorBatch);
    EnterCriticalSection(FLock);
    FBusy := False;
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.Busy: Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FBusy or FHasBatch;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

{ failed passes since the last one that reached the database }
function TMirrorThread.Failures: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    Result := FFailures;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

{ collection time of the last batch that reached the database, 0 before the first success }
function TMirrorThread.DoneStamp: TDateTime;
begin
  EnterCriticalSection(FLock);
  try
    Result := FDoneStamp;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.SubmitMotion(const Data: AnsiString; SampleMs: Int64);
begin
  EnterCriticalSection(FLock);
  try
    FMotion := Data;
    FMotionMs := SampleMs;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

procedure TMirrorThread.Submit(var B: TMirrorBatch);
begin
  EnterCriticalSection(FLock);
  try
    FBatch := B;
    FHasBatch := True;
    FBusy := True;
    FAnswersOut := FAnswersOut or (B.Decided <> nil);
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TMirrorThread.TakeOldSample(out Data: AnsiString): Boolean;
begin
  EnterCriticalSection(FLock);
  Data := FChatOld;
  FChatOld := '';
  LeaveCriticalSection(FLock);
  Result := Data <> '';
end;

function TMirrorThread.TakeMessage(out Msg: AnsiString): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FMessages.Count > 0;
    if Result then
    begin
      Msg := FMessages[0];
      FMessages.Delete(0);
    end
    else
      Msg := '';
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.LastStep(const Answers: TMirrorDecisions; TimeoutMs: LongInt);
begin
  RTLEventResetEvent(FFinalDone);
  EnterCriticalSection(FLock);
  try
    FFinalUntil := MonoMs + TimeoutMs;
    FFinalAnswers := Answers;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
  RTLEventWaitFor(FFinalDone, TimeoutMs);
end;

function TMirrorThread.AnswersWait: Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FAnswersOut or FClaiming or (FDecisions <> nil);
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.AnswersLeft: TMirrorDecisions;
begin
  Result := Concat(FRetryDecided, FBatch.Decided, FFinalAnswers);
end;

{ the server stops: a pass that waits for the database is cut at once instead of waiting out
  the time limit of a database that does not answer }
procedure TMirrorThread.StopAndWait;
begin
  FStop := True;
  EnterCriticalSection(FLock);
  try
    if FConn <> nil then
      FConn.Abort;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
  WaitFor;
end;

{$I zs_mysql_build.inc}
{$I zs_mysql_inbox.inc}

{ the wait between two batches - the setting (5 s at least), longer after failures in a row
  (doubled with each, 15 min at most) }
function MirrorWaitMs(E: TZSEngine; Failures: LongInt): Int64;
begin
  Result := Int64(Max(5, E.Cfg.MySQLMirrorSeconds)) * 1000;
  if Failures > 0 then
    Result := Max(Result, Min(Int64(15 * 60 * 1000), Result shl Min(Failures, 8)));
end;

procedure MirrorTick(E: TZSEngine; NowMs: Int64);
var
  Msg: AnsiString;
  Wait, Started: Int64;
  Failures: LongInt;
  Since: TDateTime;
  Full: Boolean;
begin
  { [MySQL] switched off or changed by a reload of settings.ini: the thread still works with the
    old settings, so it stops (a pass that waits for the database is cut) and the copy starts
    again with the new ones }
  if (Mirror <> nil) and (Owner = E) and (not MirrorOn(E) or (MirrorKey(E) <> OwnerKey)) then
  begin
    while Mirror.TakeMessage(Msg) do
      E.WriteServer('[ZitroStats] MySQL: ' + Msg);
    { the requests it took are applied all the same: their rows say 'running', and nobody would take them again }
    Mirror.StopAndWait;
    ApplyRequests(E);
    MirrorShutdown(E);
    PoolReset;
  end;
  if not MirrorOn(E) or not E.IsReady or E.IsReadOnly then
    Exit;
  if Owner <> E then
  begin
    Owner := E;
    OwnerKey := MirrorKey(E);
    Mirror := TMirrorThread.Create(E);
    LastRunMs := NowMs - Int64(E.Cfg.MySQLMirrorSeconds) * 1000;
    LastFullMs := 0;
    LastMotionCheck := 0;
    LastMotionSent := 0;
    LastMotionJson := '';
    PoolReset;
  end;
  while Mirror.TakeMessage(Msg) do
    E.WriteServer('[ZitroStats] MySQL: ' + Msg);
  if Mirror.TakeOldSample(Msg) then
    E.WebChatRestore(Msg);
  ApplyDecisions(E);
  { the new messages of the website of the players (zs_inbox) }
  InboxTick(E, NowMs);
  { the fast live sample: the climbers' motion, or the chat ([MySQL] WebLiveChat) on any server; unchanged
    it is sent again every 4 s so it never expires while the server runs }
  if ((E.ClimbOn and E.Cfg.ClimbMySQL and E.Cfg.ClimbWebMotion) or E.Cfg.WebLiveChat) and
     (NowMs - LastMotionCheck >= 250) then
  begin
    LastMotionCheck := NowMs;
    Msg := E.PublicLiveJson;
    if (Msg <> LastMotionJson) or (NowMs - LastMotionSent >= 4000) then
    begin
      LastMotionJson := Msg;
      LastMotionSent := NowMs;
      Mirror.SubmitMotion(Msg, NowMs);
    end;
  end;
  Started := MicroNow;
  if Building = nil then
  begin
    if Mirror.Busy then
      Exit;
    Failures := Mirror.Failures;
    Wait := MirrorWaitMs(E, Failures);
    if NowMs - LastRunMs < Wait then
      Exit;
    Since := Mirror.DoneStamp;
    { records of players on maps that are gone (a map statistics reset, from the website as well,
      a deleted or merged account, the daily pruning) leave zs_player_map_stats only in a whole pass:
      one comes at once, not within the hour, so a map's page shows no player rows of before }
    Full := (Since <= 0) or (Failures > 0) or (LastKeyVersion <> E.DB.KeyVersion) or
      (E.Cfg.MatrixEnabled and (LastPMKeyVersion <> E.DB.PM.KeyVersion)) or
      { climb records gone (a reset of a map takes the ones with attempts only) }
      (E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL and (LastClimbKeyVersion <> E.DB.Climb.KeyVersion)) or
      (NowMs - LastFullMs >= FULL_MIRROR_MS);
    Building := TMirrorBuild.Create(E, Full, Since);
  end;
  try
    { A removed/renumbered key captured by an earlier slice cannot go into a pruning pass. }
    if (Building.KeyVersion <> E.DB.KeyVersion) or
      (Building.Batch.SendPM and (Building.PMVersion <> E.DB.PM.KeyVersion)) or
      ((Building.ClimbNames <> nil) and (Building.ClimbVersion <> E.DB.Climb.KeyVersion)) then
    begin
      FreeAndNil(Building);
      Building := TMirrorBuild.Create(E, True, Mirror.DoneStamp);
    end;
    if Building.CollectSlice(E) then
    begin
      Building.Finish(E);
      if Building.Batch.Full then
        LastFullMs := NowMs;
      LastRunMs := NowMs;
      FreeAndNil(Building);
    end;
    Inc(E.PerfMirrorSlices);
    E.PerfMirrorMaxMicros := Max(E.PerfMirrorMaxMicros, MicroNow - Started);
  except
    FreeAndNil(Building);
    LastRanks := nil;
    LastFullMs := NowMs - FULL_MIRROR_MS;
    LastRunMs := NowMs;
    raise;
  end;
end;

function MirrorPreparing(E: TZSEngine): Boolean;
begin
  Result := (Owner = E) and (Building <> nil);
end;

procedure MirrorLastStep(E: TZSEngine);
var
  n: LongInt;
  Msg: AnsiString;

  { nobody reads the console queue any more while the game stops }
  procedure Note(const S: AnsiString);
  begin
    E.WriteServer('[ZitroStats] ' + S);
    E.AppendLog('errors.log', S);
  end;

begin
  if (Mirror = nil) or (Owner <> E) then
    Exit;
  E.WebOperationStop;
  TakeLaterAnswers(E);
  { an operation on accounts (a merge, a reset) waits with no fight before it as well }
  if (Decided = nil) and not Mirror.AnswersWait and (E.FightQueue.Count = 0) and not E.FightQueue.HasOps then
    Exit;
  Mirror.LastStep(Decided, FL_FINAL_MS);
  Decided := nil;
  while Mirror.TakeMessage(Msg) do
    Note('MySQL: ' + Msg);
  MirrorShutdown(E);
  for n := 0 to High(Decided) do
    Note(Format('the answer to request %d of the website could not be written before the stop: %s',
      [Decided[n].Id, Decided[n].Answer]));
  n := E.FightQueue.Count;
  if n > 0 then
  begin
    E.FightQueue.AddLost(n);
    Note(Format('fight log: %d fight(s) could not be written before the stop and are lost', [n]));
  end;
  if E.FightQueue.HasOps then
    Note('fight log: could not be written before the stop, the fights in the database stay as they were: ' +
      E.FightQueue.OpsText);
end;

function MirrorStatusLine(E: TZSEngine; NowMs: Int64): AnsiString;
var
  Failures: LongInt;
  Done: TDateTime;
  Next: Int64;
begin
  Result := 'Mirror (website copy) | ';
  if not MirrorOn(E) then
    Exit(Result + 'off');
  if (Mirror = nil) or (Owner <> E) then
    Exit(Result + 'not started yet');
  Failures := Mirror.Failures;
  Done := Mirror.DoneStamp;
  if Building <> nil then
    Result := Result + 'building a batch'
  else if Mirror.Busy then
    Result := Result + 'writing to the database'
  else
    Result := Result + 'idle';
  if Done > 0 then
    Result := Result + Format(' | last good batch %d s ago', [Max(0, Round((E.DB.NowValue - Done) * 86400))])
  else
    Result := Result + ' | no good batch yet';
  if Failures > 0 then
    Result := Result + Format(' | %d failed in a row', [Failures]);
  if (Building = nil) and not Mirror.Busy then
  begin
    Next := LastRunMs + MirrorWaitMs(E, Failures) - NowMs;
    if Next > 0 then
      Result := Result + Format(' | next in %d s at the earliest', [(Next + 999) div 1000])
    else
      Result := Result + ' | next now';
  end;
  if LastMotionSent > 0 then
    Result := Result + Format(' | live sample %d s ago', [Max(Int64(0), (NowMs - LastMotionSent) div 1000)]);
end;

procedure MirrorShutdown(E: TZSEngine);
begin
  if (Mirror = nil) or (Owner <> E) then
    Exit;
  FreeAndNil(Building);
  LastRanks := nil;
  Mirror.StopAndWait;
  { the library stays loaded over a /recompile: the next thread sends them with its first pass }
  Decided := Concat(Mirror.AnswersLeft, Decided);
  FreeAndNil(Mirror);
  Owner := nil;
end;

end.
