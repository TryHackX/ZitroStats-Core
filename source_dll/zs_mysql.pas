unit zs_mysql;

{ Optional one-way mirror of the statistics into a MySQL or MariaDB database for websites.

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

  [Climb] MySQLTables: the climb module writes its own tables for a website - zs_climb_maps, _times,
  _runs, _replays (ReplaysToMySQL: the .zrep files) and _mapgeo (the walls of the maps) - and reads
  zs_climb_decisions, the one table a website writes: a row (server_id, run_id, action = approve,
  reject or delete, reason, admin; or map_name, action = tier, kind or mintime, value) is applied as
  an admin's command in the game would be, and gets applied_at and result. ReviewSource = game leaves
  that table unread. }

{$mode objfpc}{$H+}

interface

uses
  SysUtils, Classes, Math, zs_types, zs_util, zs_db, zs_rules, zs_engine;

procedure MirrorTick(E: TZSEngine; NowMs: Int64);
{ 7.15.0 (CMD-ZS-19): the state of the copy to the website in one line, at once (no wait for the database), with no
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
{ 7.5.0: the fingerprint of the public map lists of a server ([MapVote] ListCommands): how many, the latest
  change, the pins, the maps and which lists. Unchanged, the game reads nothing more of them. }
function MapListsPrintSQL(ServerId: LongInt): AnsiString;
{ 7.6.0: the new private messages of the website told in the game (zs_inbox): whether this server tells them
  ([Messages] MessageNotices and the copy to MySQL), and !checkmessages / !newmessages of a player }
function InboxOn(E: TZSEngine): Boolean;
procedure InboxCommand(E: TZSEngine; Slot: LongInt);
{ 7.6.0: the SQL of the unread messages of these members (a list of IDs) by sender, counted as the website counts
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
  { the Steam keys: the website finds a player of every server by his Steam account (7.0) }
  PLAYER_KEYS = 'PRIMARY KEY (server_id, profile_id), KEY idx_points (server_id, points), KEY idx_steam (steam_id), ' +
    'KEY idx_site_steam (site_steam)';
  { 7.7.0: the verified recovery addresses of the accounts, for the e-mails of the website (lib/mail.php): the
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
  { 7.5.0: backups - the list of the backups of the server for the website's tab "Server data"; settings -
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
    { 7.5.0: marked /climb_ranked, gives points ([Climb] RankedMaps) }
    'ranked TINYINT NOT NULL DEFAULT 0', 'scores TINYINT NOT NULL DEFAULT 1',
    { 7.13.0: the tele set of the map and its state ('' none, on, off, stale: drawn on another revision) }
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
    { 7.13.0: the official teleports and launch pads of the run, the tele set at its finish, its events (zs_tele) }
    'teles SMALLINT NOT NULL DEFAULT 0', 'pads SMALLINT NOT NULL DEFAULT 0', 'tele_set INT NOT NULL DEFAULT 0',
    'tele_events TEXT NULL',
    { 7.15.0 (IDEA-04): the best the player raced against and the parts of the way (zs_climbrec version 8) }
    'prev_run INT NOT NULL DEFAULT 0', 'prev_best INT NOT NULL DEFAULT 0', 'prev_splits VARCHAR(255) NOT NULL DEFAULT ''''',
    'auto_splits VARCHAR(255) NOT NULL DEFAULT ''''');
  { the website's lists by date: all runs, a player's, a map's in a mode (7.0) }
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
    { 7.13.0: the text of a tele set (tele_set) }
    'payload MEDIUMTEXT NULL');
  CD_KEYS = 'PRIMARY KEY (id), KEY idx_open (server_id, applied_at)';
  { 7.5.0: the changes of settings.ini the website asks for (the tab "Game settings"): one line per key,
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
    7.5.0: or a row of zs_settings_requests (Table 1: Value = the hash of settings.ini the website read,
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
    { 7.7.0: the verified recovery address (zs_mail_contacts, the e-mails of the website), '' = none }
    Email: AnsiString;
  end;

  TMirrorMap = record
    MapId, Plays, Kills, Caps: LongInt;
    Name: AnsiString;
    Shared: AnsiString;    { SharedMaps: the whole record of the map (base64), '' = not in this pass }
    Json: AnsiString;      { FullJson (5.8): the whole record for the website (MapJson), '' = not in this pass }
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
    ServerJson: AnsiString; { FullJson (5.8): the whole record of the server for the website (ServerJson) }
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
    { 7.5.0: the list of the backups and the keys of the tab "Game settings" ('' = not written) }
    BackupsJson, SettingsJson: AnsiString;
    { [MapVote] ListCommands (7.5.0): the public map lists of the website are read (every 5 minutes);
      ListsEpoch counts the /zs_reload of the engine: lists that could not be read are tried again }
    ReadLists: Boolean;
    ListsEpoch: LongInt;
    { 7.12.0 [FightLog]: the log works (FightOn: write, clean), or the server may have fights in the database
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
    FDecisionsOk: Boolean;   { the table of the website's requests is there (7.4.0) }
    FDecisionsSwept: Boolean; { 7.5.0: the rows taken before this thread and never answered are marked }
    FSettingsOk, FSettingsSwept: Boolean; { the same for zs_settings_requests (7.5.0) }
    FReplaysUp: TStringList;
    FReplaysRead: Boolean;
    FDecisions: TMirrorDecisions;
    { a stop waits for them (AnswersWait): rows are being taken now; a batch with answers is not written yet }
    FClaiming, FAnswersOut: Boolean;
    { 7.13.0: the engine lost data/climb-teles.txt: the set decisions of this server, read once and waiting for it }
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
    { 7.6.0: the messages of the website for the players online (zs_inbox): the ask of the engine waiting for the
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
    { 7.13.0: read the tele set decisions of this server again (AskTeleRows), the rows when they came }
    procedure AskTeleRows;
    function TakeTeleRows(out Rows: TStringArray): Boolean;
    { [Climb]: the map votes of the website when they were read again since the last call }
    function TakeRatings(out Names: TStringArray; out Sums, Counts: TIntArray): Boolean;
    { [MapVote] ListCommands: the map lists of the website when they were read again since the last
      call, and whether they can be read (TZSEngine.WebListsState) }
    function TakeLists(out L: TWebMapLists; out State: LongInt): Boolean;
    { 7.6.0: the messages of the website of these players, read at the thread's next turn (only on an open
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
  { the website's requests: of [Climb], and on every server the map statistics reset (7.4.0); without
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
  { 7.5.0: the changes of settings.ini asked by the website; a table that cannot be made costs only them }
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
    if Scalar1('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() '
      + 'AND TABLE_NAME=''zs_climb_runs'' AND INDEX_NAME=''idx_map_time''') = '0' then
    try
      FConn.Exec('ALTER TABLE zs_climb_runs ADD INDEX idx_map_time (server_id,map_name,climb_mode,ticks,run_id)');
    except
      on Ex: Exception do Report('map history index: ' + Ex.Message, False);
    end;
    MyPrepareTable(FConn, 'zs_climb_run_members', MEMBER_COLS, MEMBER_KEYS);
    MyPrepareTable(FConn, 'zs_climb_replays', CRP_COLS, CRP_KEYS);
    MyPrepareTable(FConn, 'zs_climb_demos', CRP_COLS, CRP_KEYS);
    MyPrepareTable(FConn, 'zs_climb_mapgeo', CG_COLS, CG_KEYS);
    FReplaysRead := False;
    FDemosRead := False;
    FGeoRead := False;
  end;
  { the largest statement the server takes: the replays of [Climb], the fights of [FightLog] (7.12.0) }
  FMaxPacket := 4 * 1024 * 1024;
  try
    FMaxPacket := StrToInt64Def(Scalar1('SELECT @@max_allowed_packet'), FMaxPacket);
  except
  end;
  { 7.12.0: the fight log reads its table again on a new connection (a lost answer, the numbers) }
  FFights.Reset;
  { the other servers read what changed since they last looked; the index is there after the
    first run (a second try fails, which is fine) }
  if FReadPlayers then
    try
      FConn.Exec('ALTER TABLE zs_players ADD INDEX idx_shared (shared_at)');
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

procedure TMirrorThread.WriteBatch(const B: TMirrorBatch);
var
  Rows, Whole: TMyBatch;
  k, n: LongInt;
  Stamp, Sid, Line, Cols, Tail, Ids, Id: AnsiString;
  Secs: Int64;
begin
  { a second later than any pass before (LastStampSec); the half second keeps the formatting in it }
  Secs := Trunc(Now * 86400);
  if Secs <= LastStampSec then
    Secs := LastStampSec + 1;
  LastStampSec := Secs;
  Stamp := MyDate((Secs + 0.5) / 86400);
  Sid := MyInt(FServerId);
  Cols := SQL_PLAYER_COLS + ', site_steam';
  Tail := SQL_PLAYER_TAIL + ', site_steam = VALUES(site_steam)';
  if B.FullJson then
  begin
    Cols := Cols + ', data';
    Tail := Tail + ', data = VALUES(data)';
  end;
  if B.SharePlayers then
  begin
    Cols := Cols + ', steam_id';
    Tail := Tail + ', steam_id = VALUES(steam_id)';
  end;
  FConn.Exec('START TRANSACTION');
  try
    { two shapes of row: the accounts whose whole record goes along (Shared switches) and the rest }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_players (' + Cols + ') VALUES', Tail, 1024 * 1024);
    Whole := TMyBatch.Create(FConn, 'INSERT INTO zs_players (' + Cols + ', shared_data, shared_at) VALUES',
      Tail + ', shared_data = VALUES(shared_data), shared_at = VALUES(shared_at)', 1024 * 1024);
    try
      for k := 0 to High(B.Players) do
      begin
        if FStop then
          Break;
        Line := '(' + Sid + ', ' + MyInt(B.Players[k].ProfileId) + ', ' +
          MyStrMax(CpToUtf8(B.Players[k].Name, FCodepage), 64) + ', ' + MyInt(B.Players[k].Points) + ', ' +
          MyInt(B.Players[k].RankPos) + ', ' + MyFloat(B.Players[k].Rating) + ', ' + MyInt(B.Players[k].Kills) + ', ' +
          MyInt(B.Players[k].Deaths) + ', ' + MyInt(B.Players[k].Assists) + ', ' + MyInt(B.Players[k].Headshots) + ', ' +
          MyInt(B.Players[k].Shots) + ', ' + MyInt(B.Players[k].Hits) + ', ' + MyInt(B.Players[k].Wins) + ', ' +
          MyInt(B.Players[k].Loses) + ', ' + MyInt(B.Players[k].Caps) + ', ' + MyInt(B.Players[k].PlaySeconds) + ', ' +
          MyDate(B.Players[k].LastSeen) + ', ' + Stamp + ', NULLIF(' + MyStr(B.Players[k].SiteSteam) + ', '''')';
        if B.FullJson then
          Line := Line + ', ' + MyStr(B.Players[k].Json);
        if B.SharePlayers then
        begin
          if B.Players[k].SteamId = '' then
            Line := Line + ', NULL'
          else
            Line := Line + ', ' + MyStr(B.Players[k].SteamId);
        end;
        if B.SharePlayers and (B.Players[k].Shared <> '') then
          Whole.Add(Line + ', ' + MyStr(B.Players[k].Shared) + ', NOW())')
        else
          Rows.Add(Line + ')');
      end;
      Rows.Flush;
      Whole.Flush;
    finally
      Rows.Free;
      Whole.Free;
    end;

    { Every complete traversal collects the password-registered accounts, including offline ones.
      Reconciliation in the same transaction revokes changed, merged and removed registrations: the
      rows of the accounts not in the list go. A row whose values stay the same is not written again
      (seen_at is the first time the row was seen), so a pass without changes costs no writes. }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_player_credentials ' +
      '(server_id,profile_id,account_stamp,salt,iterations,verifier,codepage,seen_at) VALUES',
      'ON DUPLICATE KEY UPDATE account_stamp=VALUES(account_stamp),salt=VALUES(salt),' +
      'iterations=VALUES(iterations),verifier=VALUES(verifier),codepage=VALUES(codepage)', 1024 * 1024);
    try
      for k := 0 to High(B.Credentials) do
        with B.Credentials[k] do
          Rows.Add('(' + Sid + ',' + MyInt(ProfileId) + ',SHA2(' + MyStr(Registration) + ',256),' +
            MyStr(Salt) + ',' + MyInt(Iterations) + ',' + MyStr(Verifier) + ',' + MyInt(FCodepage) + ',' + Stamp + ')');
      Rows.Flush;
    finally
      Rows.Free;
    end;
    if Length(B.Credentials) = 0 then
      FConn.Exec('DELETE FROM zs_player_credentials WHERE server_id=' + Sid)
    else
    begin
      { the numbers of the list, written once into a string of the size they need }
      SetLength(Ids, Length(B.Credentials) * 12);
      n := 0;
      for k := 0 to High(B.Credentials) do
      begin
        Id := IntToStr(B.Credentials[k].ProfileId);
        if k > 0 then
        begin
          Inc(n);
          Ids[n] := ',';
        end;
        Move(Id[1], Ids[n + 1], Length(Id));
        Inc(n, Length(Id));
      end;
      SetLength(Ids, n);
      FConn.Exec('DELETE FROM zs_player_credentials WHERE server_id=' + Sid + ' AND profile_id NOT IN (' + Ids + ')');
    end;

    { 7.7.0: the verified recovery addresses, for the e-mails of the website (lib/mail.php) - from the same
      complete list: an address that was removed or changed goes in the same pass; updated: when it changed }
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_mail_contacts (server_id,profile_id,email,updated) VALUES',
      'ON DUPLICATE KEY UPDATE updated=IF(email=VALUES(email),updated,VALUES(updated)),email=VALUES(email)', 256 * 1024);
    Ids := '';
    try
      for k := 0 to High(B.Credentials) do
        if B.Credentials[k].Email <> '' then
        begin
          Rows.Add('(' + Sid + ',' + MyInt(B.Credentials[k].ProfileId) + ',' + MyStr(B.Credentials[k].Email) + ',' +
            Stamp + ')');
          if Ids <> '' then
            Ids := Ids + ',';
          Ids := Ids + IntToStr(B.Credentials[k].ProfileId);
        end;
      Rows.Flush;
    finally
      Rows.Free;
    end;
    if Ids = '' then
      FConn.Exec('DELETE FROM zs_mail_contacts WHERE server_id=' + Sid)
    else
      FConn.Exec('DELETE FROM zs_mail_contacts WHERE server_id=' + Sid + ' AND profile_id NOT IN (' + Ids + ')');

    { FullJson: the whole record of a map goes with the maps played since the last pass (every map in a
      whole pass); a row without it keeps the one it has }
    Cols := SQL_MAP_COLS;
    Tail := SQL_MAP_TAIL;
    if B.FullJson then
    begin
      Cols := Cols + ', data';
      Tail := Tail + ', data = COALESCE(VALUES(data), data)';
    end;
    Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_maps (' + Cols + ') VALUES', Tail, 1024 * 1024);
    Whole := TMyBatch.Create(FConn, 'INSERT INTO zs_maps (' + Cols + ', shared_data, shared_at) VALUES',
      Tail + ', shared_data = VALUES(shared_data), shared_at = VALUES(shared_at)', 1024 * 1024);
    try
      for k := 0 to High(B.Maps) do
      begin
        if FStop then
          Break;
        Line := '(' + Sid + ', ' + MyInt(B.Maps[k].MapId) + ', ' + MyStrMax(CpToUtf8(B.Maps[k].Name, FCodepage), 64) +
          ', ' + MyInt(B.Maps[k].Plays) + ', ' + MyInt(B.Maps[k].Kills) + ', ' + MyInt(B.Maps[k].Caps) + ', ' +
          MyInt(B.Maps[k].PlaySeconds) + ', ' + MyDate(B.Maps[k].LastPlayed) + ', ' + Stamp;
        if B.FullJson then
        begin
          if B.Maps[k].Json = '' then
            Line := Line + ', NULL'
          else
            Line := Line + ', ' + MyStr(B.Maps[k].Json);
        end;
        if B.ShareMaps and (B.Maps[k].Shared <> '') then
          Whole.Add(Line + ', ' + MyStr(B.Maps[k].Shared) + ', NOW())')
        else
          Rows.Add(Line + ')');
      end;
      Rows.Flush;
      Whole.Flush;
    finally
      Rows.Free;
      Whole.Free;
    end;

    { [Matrix]: the player-on-map records }
    if B.SendPM then
    begin
      Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_player_map_stats (' + SQL_PM_COLS + ') VALUES', SQL_PM_TAIL,
        1024 * 1024);
      try
        for k := 0 to High(B.PlayerMaps) do
        begin
          if FStop then
            Break;
          Rows.Add('(' + Sid + ', ' + MyInt(B.PlayerMaps[k].AccountId) + ', ' +
            MyStrMax(CpToUtf8(B.PlayerMaps[k].MapName, FCodepage), 64) + ', ' + MyInt(B.PlayerMaps[k].Matches) + ', ' +
            MyInt(B.PlayerMaps[k].Wins) + ', ' + MyInt(B.PlayerMaps[k].Losses) + ', ' + MyInt(B.PlayerMaps[k].Draws) + ', ' +
            MyInt(B.PlayerMaps[k].RoundsWon) + ', ' + MyInt(B.PlayerMaps[k].RoundsLost) + ', ' +
            MyInt(B.PlayerMaps[k].Kills) + ', ' + MyInt(B.PlayerMaps[k].Deaths) + ', ' + MyInt(B.PlayerMaps[k].Assists) +
            ', ' + MyInt(B.PlayerMaps[k].Selfkills) + ', ' + MyInt(B.PlayerMaps[k].Teamkills) + ', ' +
            MyInt(B.PlayerMaps[k].Points) + ', ' + MyInt(B.PlayerMaps[k].Caps) + ', ' + MyInt(B.PlayerMaps[k].Shots) +
            ', ' + MyInt(B.PlayerMaps[k].Hits) + ', ' + MyInt(B.PlayerMaps[k].Headshots) + ', ' +
            MyFloat(B.PlayerMaps[k].DamageDealt) + ', ' + MyFloat(B.PlayerMaps[k].DamageReceived) + ', ' +
            MyInt(B.PlayerMaps[k].PlaySeconds) + ', ' + MyDate(B.PlayerMaps[k].FirstPlayed) + ', ' +
            MyDate(B.PlayerMaps[k].LastPlayed) + ', ' + Stamp + ')');
        end;
        Rows.Flush;
      finally
        Rows.Free;
      end;
    end;

    Line := ' (' + Sid + ', ' + MyInt(B.Accounts) + ', ' + MyInt(B.PeakOnline) + ', ' + MyInt(B.TotalMatches) + ', ' + Stamp;
    { FullJson: the whole record of the server (its weapons, activity, days, seasons) }
    Cols := SQL_SERVER_COLS;
    Tail := SQL_SERVER_TAIL;
    if B.SendClimb and FWriteClimb then
    begin
      Cols := Cols + ', run_members_at, climb_review_mode, climb_protection_ticks, climb_review_web';
      Tail := Tail + ', run_members_at = VALUES(run_members_at), climb_review_mode = VALUES(climb_review_mode)' +
        ', climb_protection_ticks = VALUES(climb_protection_ticks), climb_review_web = VALUES(climb_review_web)';
      Line := Line + ', ' + Stamp + ', ' + MyStr(B.ClimbReviewMode) + ', ' + MyInt(B.ClimbProtectionTicks) +
        ', ' + MyInt(Ord(B.ClimbReviewWeb));
    end;
    if B.FullJson and (B.ServerJson <> '') then
    begin
      Cols := Cols + ', data';
      Tail := Tail + ', data = VALUES(data)';
      Line := Line + ', ' + MyStr(B.ServerJson);
    end;
    if B.BackupsJson <> '' then
    begin
      Cols := Cols + ', backups';
      Tail := Tail + ', backups = VALUES(backups)';
      Line := Line + ', ' + MyStr(CpToUtf8(B.BackupsJson, FCodepage));
    end;
    if B.SettingsJson <> '' then
    begin
      Cols := Cols + ', settings';
      Tail := Tail + ', settings = VALUES(settings)';
      Line := Line + ', ' + MyStr(CpToUtf8(B.SettingsJson, FCodepage));
    end;
    if B.ShareServer then
      FConn.Exec('INSERT INTO zs_server (' + Cols + ', shared_data, shared_sum, shared_at) VALUES' + Line +
        ', ' + MyStr(B.ServerBlob) + ', ' + MyStr(B.SumBlob) + ', NOW()) ' + Tail +
        ', shared_data = VALUES(shared_data), shared_sum = VALUES(shared_sum), shared_at = VALUES(shared_at)')
    else
      FConn.Exec('INSERT INTO zs_server (' + Cols + ') VALUES' + Line + ') ' + Tail);

    if B.SendClimb and FWriteClimb then
      WriteClimb(B, Sid, Stamp);
    WriteAnswers(B.Decided, Sid);

    { this pass wrote every account and map of this server, so older rows are accounts that were
      deleted or merged in the meantime }
    if B.Full and not FStop then
    begin
      FConn.Exec('DELETE FROM zs_players WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
        ' OR updated_at IS NULL)');
      FConn.Exec('DELETE FROM zs_maps WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
        ' OR updated_at IS NULL)');
      { records pruned, reset or merged away here }
      if B.SendPM then
        FConn.Exec('DELETE FROM zs_player_map_stats WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
      { times and runs that are gone (accounts removed or merged, runs deleted) }
      if B.SendClimb and FWriteClimb then
      begin
        FConn.Exec('DELETE FROM zs_climb_maps WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
        FConn.Exec('DELETE FROM zs_climb_times WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
        FConn.Exec('DELETE FROM zs_climb_runs WHERE server_id = ' + Sid + ' AND (updated_at < ' + Stamp +
          ' OR updated_at IS NULL)');
      end;
    end;
    { Account for time in the worker queue and the transaction before advertising this sample as fresh. }
    WriteLive(B.LiveJson, B.LiveSampleMs, B.LiveTTL);
    if FStop then
      raise EAbort.Create('mirror stopped');
    FConn.Exec('COMMIT');
    FRetryGone := nil;
    { the answers to the decisions went in with it }
    FRetryDecided := nil;
  except
    try
      if FConn.Connected then
        FConn.Exec('ROLLBACK');
    except
    end;
    raise;
  end;
end;

{ the first column of the first row of a query, '' when there is none }
function TMirrorThread.Scalar1(const SQL: AnsiString): AnsiString;
var
  R: TMyResult;
begin
  R := FConn.Query(SQL);
  try
    if R.RowCount > 0 then
      Result := R.Str(0, 0)
    else
      Result := '';
  finally
    R.Free;
  end;
end;

function ClimbMs(Ticks: LongInt): Int64;
begin
  Result := (Int64(Ticks) * 1000 + TICKS_PER_SECOND div 2) div TICKS_PER_SECOND;
end;

function SplitsText(const Splits: TClimbSplits): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to High(Splits) do
  begin
    if k > 0 then
      Result := Result + ',';
    Result := Result + IntToStr(Splits[k]);
  end;
end;

function NullOr(const Utf8: AnsiString; MaxChars: LongInt): AnsiString;
begin
  if Utf8 = '' then
    Result := 'NULL'
  else
    Result := MyStrMax(Utf8, MaxChars);
end;

procedure TMirrorThread.WriteRunMembers(const B: TMirrorBatch; const Sid: AnsiString);
var
  Rows: TMyBatch;
  k, j, n: LongInt;
  Ids: AnsiString;
begin
  if B.Full then
    FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid)
  else
  begin
    { Only new/edited runs need their participants replaced. Bound the size of each IN list. }
    Ids := '';
    n := 0;
    for k := 0 to High(B.ClimbRuns) do
      if B.ClimbRuns[k].WriteMembers then
      begin
        if n > 0 then Ids := Ids + ',';
        Ids := Ids + MyInt(B.ClimbRuns[k].RunId);
        Inc(n);
        if n = 256 then
        begin
          FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Ids + ')');
          Ids := '';
          n := 0;
        end;
      end;
    if n > 0 then
      FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Ids + ')');
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_run_members (server_id, account_id, run_id) VALUES',
    'ON DUPLICATE KEY UPDATE run_id = VALUES(run_id)');
  try
    for k := 0 to High(B.ClimbRuns) do
      with B.ClimbRuns[k] do
        if WriteMembers then
        begin
          if FStop then raise EAbort.Create('mirror stopped');
          if AccountId > 0 then Rows.Add('(' + Sid + ',' + MyInt(AccountId) + ',' + MyInt(RunId) + ')');
          for j := 0 to High(Members) do
            if (Members[j] > 0) and (Members[j] <> AccountId) then
              Rows.Add('(' + Sid + ',' + MyInt(Members[j]) + ',' + MyInt(RunId) + ')');
        end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
end;

{ [Climb]: the maps, times and runs of this pass, the geometry, and the answers to the decisions }
procedure TMirrorThread.WriteClimb(const B: TMirrorBatch; const Sid, Stamp: AnsiString);
var
  Rows: TMyBatch;
  k, i: LongInt;
  Gone: AnsiString;
begin
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_maps (' + SQL_CM_COLS + ') VALUES', SQL_CM_TAIL);
  try
    for k := 0 to High(B.ClimbMaps) do
      with B.ClimbMaps[k] do
        Rows.Add('(' + Sid + ', ' + MyStrMax(CpToUtf8(Name, FCodepage), 64) + ', ' + MyStr(Kind) + ', ' + MyInt(Tier) + ', ' +
          MyInt(TierUsed) + ', ' + MyInt(TierSug) + ', ' + MyInt(Runs) + ', ' + MyInt(Finishes) + ', ' + MyInt(Resets) + ', ' +
          MyInt(Seconds) + ', ' + MyInt(FirstId) + ', ' + MyDate(FirstDate) + ', ' + MyInt(MinTicks) + ', ' +
          MyStrMax(Zones, 1024) + ', ' + MyInt(PureWr) + ', ' + MyInt(PureWrId) + ', ' + MyInt(PureN) + ', ' +
          MyInt(SaveWr) + ', ' + MyInt(SaveWrId) + ', ' + MyInt(SaveN) + ', ' + Stamp + ', ' +
          MyInt(ReviewPercent) + ', ' + MyStr(FinishHistoryJSON(FinishHistory, FServerId)) + ', ' + MyInt(Ranked) + ', ' +
          MyInt(Scores) + ', ' + MyInt(TeleSet) + ', ' + MyStrMax(TeleState, 16) + ')');
    Rows.Flush;
  finally
    Rows.Free;
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_times (' + SQL_CT_COLS + ') VALUES', SQL_CT_TAIL, 1024 * 1024);
  try
    for k := 0 to High(B.ClimbTimes) do
    begin
      if FStop then
        Break;
      with B.ClimbTimes[k] do
        Rows.Add('(' + Sid + ', ' + MyInt(AccountId) + ', ' + MyStrMax(CpToUtf8(MapName, FCodepage), 64) + ', ' +
          MyStr(LowerCase(ClimbModeTitle(Mode))) + ', ' + MyInt(BestTicks) + ', ' + MyInt(ClimbMs(BestTicks)) + ', ' +
          MyDate(BestDate) + ', ' + MyInt(Finishes) + ', ' + MyInt(Attempts) + ', ' + MyDate(LastDate) + ', ' +
          MyStr(ClimbStatusTitle(Status)) + ', ' + MyInt(ApprovedTicks) + ', ' + MyInt(Rank) + ', ' + MyFloat(Points) +
          ', ' + MyInt(BestRun) + ', ' + MyStrMax(Splits, 255) + ', ' + Stamp + ')');
    end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
  Rows := TMyBatch.Create(FConn, 'INSERT INTO zs_climb_runs (' + SQL_CR_COLS + ') VALUES', SQL_CR_TAIL, 1024 * 1024);
  try
    for k := 0 to High(B.ClimbRuns) do
    begin
      if FStop then
        Break;
      with B.ClimbRuns[k] do
        Rows.Add('(' + Sid + ', ' + MyInt(RunId) + ', ' + MyInt(AccountId) + ', ' +
          MyStrMax(CpToUtf8(MapName, FCodepage), 64) + ', ' + MyStr(LowerCase(ClimbModeTitle(Mode))) + ', ' +
          MyStrMax(CpToUtf8(PlayerName, FCodepage), 64) + ', ' + MyInt(Ticks) + ', ' + MyInt(ClimbMs(Ticks)) + ', ' +
          MyDate(Date) + ', ' + MyStr(ClimbStatusTitle(Status)) + ', ' + MyStrMax(ClimbFlagsText(Flags), 128) + ', ' +
          MyInt(Flags) + ', ' + MyInt(Loads) + ', ' + MyInt(Saves) + ', ' + MyFloat(MaxStep / 10) + ', ' +
          MyInt(PrevTicks) + ', ' + MyStrMax(Splits, 255) + ', ' + MyInt(Ord(Replay)) + ', ' +
          NullOr(CpToUtf8(Demo, FCodepage), 128) + ', ' + MyInt(DemoAt) + ', ' +
          NullOr(CpToUtf8(DecidedBy, FCodepage), 64) + ', ' + MyDate(DecidedDate) + ', ' +
          NullOr(CpToUtf8(Reason, FCodepage), 255) + ', ' + Stamp + ', ' + NullOr(CpToUtf8(Squad, FCodepage), 60000) + ', ' +
          NullOr(RouteId, 25) + ', ' + MyStrMax(RouteZones, 1024) + ', ' + MyInt(GameViews) + ', ' +
          MyInt(Min(Teles, 32767)) + ', ' + MyInt(Min(Pads, 32767)) + ', ' + MyInt(TeleSet) + ', ' +
          NullOr(TeleEvents, 65000) + ', ' + MyInt(PrevRun) + ', ' + MyInt(PrevBest) + ', ' + MyStrMax(PrevSplits, 255) + ', ' +
          MyStrMax(AutoSplits, 255) + ')');
    end;
    Rows.Flush;
  finally
    Rows.Free;
  end;
  WriteRunMembers(B, Sid);
  if Length(B.ClimbGone) > 0 then
  begin
    Gone := '';
    for k := 0 to High(B.ClimbGone) do
    begin
      if k > 0 then
        Gone := Gone + ', ';
      Gone := Gone + MyInt(B.ClimbGone[k]);
      i := FReplaysUp.IndexOf(IntToStr(B.ClimbGone[k]));
      if i >= 0 then
        FReplaysUp.Delete(i);
      i := FDemosUp.IndexOf(IntToStr(B.ClimbGone[k]));
      if i >= 0 then
        FDemosUp.Delete(i);
    end;
    FConn.Exec('DELETE FROM zs_climb_runs WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_run_members WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_replays WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
    FConn.Exec('DELETE FROM zs_climb_demos WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
  end;
  for k := 0 to High(B.ClimbGeo) do
    FConn.Exec('INSERT INTO zs_climb_mapgeo (server_id, map_name, geo_hash, geometry, updated_at) VALUES (' + Sid + ', ' +
      MyStrMax(CpToUtf8(B.ClimbGeo[k].Name, FCodepage), 64) + ', ' + MyStr(B.ClimbGeo[k].Hash) + ', ' +
      MyStr(B.ClimbGeo[k].Json) + ', ' + Stamp + ') ON DUPLICATE KEY UPDATE geo_hash = VALUES(geo_hash), ' +
      'geometry = VALUES(geometry), updated_at = VALUES(updated_at)');
  for k := 0 to High(B.ClimbGeo) do
    FGeoUp.Add(LowerCase(B.ClimbGeo[k].Name));
end;

{ the answers to the website's decisions: the ones a failed pass left and the ones of this pass (Fresh) }
procedure TMirrorThread.WriteAnswers(const Fresh: TMirrorDecisions; const Sid: AnsiString);
var
  D: TMirrorDecisions;
  k: LongInt;
  Changes: AnsiString;
begin
  D := Concat(FRetryDecided, Fresh);
  for k := 0 to High(D) do
    if D[k].Table = 1 then
    begin
      if D[k].Changes <> '' then
        Changes := MyStr(CpToUtf8(D[k].Changes, FCodepage))
      else
        Changes := 'NULL';
      FConn.Exec('UPDATE zs_settings_requests SET applied_at = NOW(), result = ' +
        MyStrMax(CpToUtf8(D[k].Answer, FCodepage), 255) + ', changes = ' + Changes + ' WHERE id = ' + MyInt(D[k].Id) +
        ' AND server_id = ' + Sid);
    end
    else
      FConn.Exec('UPDATE zs_climb_decisions SET applied_at = NOW(), result = ' + MyStrMax(CpToUtf8(D[k].Answer, FCodepage), 255) +
        ' WHERE id = ' + MyInt(D[k].Id) + ' AND server_id = ' + Sid);
end;

function HexOf(const Data: AnsiString): AnsiString;
const
  Digits: array[0..15] of AnsiChar = '0123456789ABCDEF';
var
  k: LongInt;
begin
  if Data = '' then
    Exit('''''');
  SetLength(Result, 2 + Length(Data) * 2);
  Result[1] := '0';
  Result[2] := 'x';
  for k := 1 to Length(Data) do
  begin
    Result[1 + k * 2] := Digits[Ord(Data[k]) shr 4];
    Result[2 + k * 2] := Digits[Ord(Data[k]) and 15];
  end;
end;

{ the files of the runs of this pass join the ones an earlier pass left; a whole pass names every file there is, so the
  list starts again with it. A run deleted in the meantime goes from the list: its file is not sent back }
procedure TMirrorThread.QueueRunFiles(var Left: TMirrorReplays; const Items: TMirrorReplays; const B: TMirrorBatch);
var
  Was: TMirrorReplays;
  k, n: LongInt;

  function Named(RunId: LongInt): Boolean;
  var
    i: LongInt;
  begin
    for i := 0 to High(Items) do
      if Items[i].RunId = RunId then
        Exit(True);
    Result := False;
  end;

  procedure Add(const Item: TMirrorReplay);
  var
    i: LongInt;
  begin
    for i := 0 to High(B.ClimbGone) do
      if B.ClimbGone[i] = Item.RunId then
        Exit;
    Left[n] := Item;
    Inc(n);
  end;

begin
  Was := nil;
  if not B.Full then
    Was := Left;
  Left := nil;
  SetLength(Left, Length(Was) + Length(Items));
  n := 0;
  for k := 0 to High(Was) do
    if not Named(Was[k].RunId) then
      Add(Was[k]);
  for k := 0 to High(Items) do
    Add(Items[k]);
  SetLength(Left, n);
end;

{ the file of one run; True when no other pass is needed for it: it is in the table, or never will be }
function TMirrorThread.SendRunFile(const Table, What: AnsiString; var Item: TMirrorReplay; Up, Bad: TStringList): Boolean;
var
  Id, Data: AnsiString;
begin
  Id := IntToStr(Item.RunId);
  if (Up.IndexOf(Id) >= 0) or (Bad.IndexOf(Id) >= 0) then
    Exit(True);
  { not written yet (the store's thread, the cutter): the next pass }
  if not ReadWholeFile(Item.Path, Data, REPLAY_SQL_MAX) then
  begin
    Inc(Item.Tries);
    Exit(Item.Tries >= RUN_FILE_TRIES);
  end;
  Result := True;
  { what a crash left of a file: nothing the table could use }
  if Data = '' then
  begin
    Bad.Add(Id);
    Report(Format('the %s of run #%d is an empty file: not in %s', [What, Item.RunId, Table]), False);
    Exit;
  end;
  { as hex it is twice as long, and has to fit into one packet of the server }
  if Int64(Length(Data)) * 2 + 1024 > FMaxPacket then
  begin
    Bad.Add(Id);
    Report(Format('the %s of run #%d (%d KB) does not fit into max_allowed_packet (%d KB): not in %s',
      [What, Item.RunId, Length(Data) div 1024, FMaxPacket div 1024, Table]), False);
    Exit;
  end;
  try
    FConn.Exec('INSERT INTO ' + Table + ' (server_id, run_id, format, bytes, data, updated_at) VALUES (' +
      MyInt(FServerId) + ', ' + MyInt(Item.RunId) + ', 1, ' + MyInt(Length(Data)) + ', ' + HexOf(Data) + ', NOW()) ' +
      'ON DUPLICATE KEY UPDATE format = VALUES(format), bytes = VALUES(bytes), data = VALUES(data), ' +
      'updated_at = VALUES(updated_at)');
  except
    on Ex: EMyError do
    begin
      { only a refusal of this file itself marks it for good (too big, a value the column cannot hold), and the
        others go on; a lost connection, a lock wait or a restart of the database tries again next pass }
      case Ex.Code of
        1118, 1153, 1264, 1292, 1366, 1406: Bad.Add(Id);
      else
        raise;
      end;
      Report(Format('the %s of run #%d is refused, it stays out of %s: %s', [What, Item.RunId, Table, Ex.Message]), False);
      { after a packet too big for it the database closes the connection }
      if Ex.Code = 1153 then
        raise;
      Exit;
    end;
  end;
  Up.Add(Id);
end;

{ [Climb] ReplaysToMySQL: the files of the runs the table does not have yet - the replays (.zrep,
  zs_climb_replays) and the demos cut out of the server's (.sdm, zs_climb_demos) - one statement each
  (after the pass: a big one does not hold the transaction). Left: the files to send (QueueRunFiles); what could
  not be sent stays there. Items: the files of this pass; a whole pass names every file there is, the others leave
  the table }
procedure TMirrorThread.SendRunFiles(const Table, What: AnsiString; const Items: TMirrorReplays; Full: Boolean;
  Up, Bad: TStringList; var Left: TMirrorReplays; var Read: Boolean);
var
  C: TMyCursor;
  Sid, Gone: AnsiString;
  Keep: TStringList;
  k: LongInt;
begin
  Sid := MyInt(FServerId);
  if not Read then
  begin
    Up.Clear;
    C := FConn.Open('SELECT run_id FROM ' + Table + ' WHERE server_id = ' + Sid);
    try
      while C.Next do
        Up.Add(IntToStr(C.Int(0)));
    finally
      C.Free;
    end;
    Read := True;
  end;
  { the newest runs first; the place of a file that is done goes to the last one, which waits for another pass }
  for k := High(Left) downto 0 do
  begin
    if FStop then
      Exit;
    if SendRunFile(Table, What, Left[k], Up, Bad) then
    begin
      Left[k] := Left[High(Left)];
      SetLength(Left, High(Left));
    end;
  end;
  if not Full or FStop then
    Exit;
  Keep := TStringList.Create;
  try
    Keep.Sorted := True;
    Keep.Duplicates := dupIgnore;
    for k := 0 to High(Items) do
      if (What <> 'demo') or FileExists(Items[k].Path) then
        Keep.Add(IntToStr(Items[k].RunId));
    Gone := '';
    for k := Up.Count - 1 downto 0 do
      if Keep.IndexOf(Up[k]) < 0 then
      begin
        if Gone <> '' then
          Gone := Gone + ', ';
        Gone := Gone + Up[k];
        Up.Delete(k);
      end;
  finally
    Keep.Free;
  end;
  if Gone <> '' then
    FConn.Exec('DELETE FROM ' + Table + ' WHERE server_id = ' + Sid + ' AND run_id IN (' + Gone + ')');
end;

procedure TMirrorThread.SendReplays(const B: TMirrorBatch);
begin
  SendRunFiles('zs_climb_replays', 'replay', B.ClimbReplays, B.Full, FReplaysUp, FReplayBad, FReplaysLeft, FReplaysRead);
  if not FStop then
    SendRunFiles('zs_climb_demos', 'demo', B.ClimbDemos, B.Full, FDemosUp, FDemoBad, FDemosLeft, FDemosRead);
end;

{ [Climb], a whole pass: the walls of the climb maps played before (nickreg/climb/maps/<map>.json,
  written when a map loads) that zs_climb_mapgeo does not have - a website can draw every map
  played, not only the ones that ran while the copy was on; at most 100 a pass }
procedure TMirrorThread.SendGeoFiles(const B: TMirrorBatch);
const
  GEO_FILE_MAX = 4 * 1024 * 1024;
  PER_PASS = 100;
var
  C: TMyCursor;
  SR: TSearchRec;
  Sid, Data, Name, Key: AnsiString;
  p, q, Sent: LongInt;
begin
  if B.ClimbGeoDir = '' then
    Exit;
  Sid := MyInt(FServerId);
  if not FGeoRead then
  begin
    FGeoUp.Clear;
    C := FConn.Open('SELECT map_name FROM zs_climb_mapgeo WHERE server_id = ' + Sid);
    try
      while C.Next do
        FGeoUp.Add(LowerCase(Utf8ToCodepage(C.Str(0), FCodepage)));
    finally
      C.Free;
    end;
    FGeoRead := True;
  end;
  Sent := 0;
  if FindFirst(B.ClimbGeoDir + '*.json', faAnyFile, SR) <> 0 then
    Exit;
  try
    repeat
      if FStop or (Sent >= PER_PASS) then
        Exit;
      Key := LowerCase(ChangeFileExt(SR.Name, ''));
      if (SR.Attr and faDirectory <> 0) or (Key = '') or (FGeoUp.IndexOf(Key) >= 0) then
        Continue;
      if not ReadWholeFile(B.ClimbGeoDir + SR.Name, Data, GEO_FILE_MAX) or (Copy(Data, 1, 10) <> '{"format":') or
         (Int64(Length(Data)) * 2 + 1024 > FMaxPacket) then
      begin
        FGeoUp.Add(Key);
        Continue;
      end;
      { the map's own name, as the file has it in lower case }
      Name := Key;
      p := Pos('"map": "', Data);
      if p > 0 then
      begin
        q := Pos('"', Data, p + 8);
        if (q > p + 8) and SameText(Copy(Data, p + 8, q - p - 8), Key) then
          Name := Copy(Data, p + 8, q - p - 8);
      end;
      FConn.Exec('INSERT IGNORE INTO zs_climb_mapgeo (server_id, map_name, geo_hash, geometry, updated_at) VALUES (' + Sid + ', ' +
        MyStrMax(CpToUtf8(Name, FCodepage), 64) + ', ' + MyStr(IntToHex(Crc32Str(Data), 8)) + ', ' + MyStr(Data) + ', NOW())');
      FGeoUp.Add(Key);
      Inc(Sent);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
end;

{ 7.5.0: the rows of Table taken before this thread and never answered: the game stopped between
  taking one and the pass that writes its answer. Whether it was applied is not known here (audit.log of
  the game knows), so it is not applied again: its answer says so. }
procedure TMirrorThread.SweepRunning(const Table: AnsiString);
begin
  FConn.Exec('UPDATE ' + Table + ' SET applied_at = NOW(), result = ' +
    MyStr('unknown: the game server stopped before it answered; check audit.log of the server') +
    ' WHERE server_id = ' + MyInt(FServerId) + ' AND applied_at IS NULL AND result = ''running''');
end;

const
  { 7.5.0: a request of the website waits an hour for the game server at most (ExpireOld) }
  WEB_REQUEST_EXPIRE_S = 3600;
  { the operations of the tab "Server data" and the reset of a map expire; the decisions of [Climb] do not }
  WEB_SERVER_OPS = '''mapreset'', ''mapsreset'', ''playerreset'', ''playersreset'', ''serverreset'', ' +
    '''removeolder'', ''backupnow'', ''restore'', ''seasonfix'', ''seasondel'', ''seasonend'', ''merge''';

{ 7.5.0: a request of the website the game server did not take within the hour (it was off, or its copy
  failed) is refused, not applied when the server comes back hours later: the admin who sent it may have
  forgotten it by then. The website shows it expired after the same hour (both by the clock of the
  database). Only: more conditions of the rows. }
procedure TMirrorThread.ExpireOld(const Table, Only: AnsiString);
var
  n: Int64;
begin
  FConn.Exec('UPDATE ' + Table + ' SET applied_at = NOW(), result = ' +
    MyStr('refused: expired: the game server did not take it within an hour') + ' WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL AND created_at < NOW() - INTERVAL ' +
    IntToStr(WEB_REQUEST_EXPIRE_S) + ' SECOND' + Only);
  n := FConn.AffectedRows;
  if n > 0 then
    Report(Format('%d request(s) of the website in %s waited more than an hour for this server: refused, ' +
      'not applied', [n, Table]), False);
end;

{ each row is taken before the engine applies it (result 'running'; the website still sees it
  waiting, applied_at stays empty until the answer): a game that stops before the answer is written
  never applies it a second time after its restart, and a row taken is not read again. The rows taken
  go to the engine, also when taking the next one fails (a row not taken is read again next pass). }
procedure TMirrorThread.ClaimRows(const Table: AnsiString; const Cand: TMirrorDecisions);
var
  Got: TMirrorDecisions;
  k: LongInt;
begin
  if Cand = nil then
    Exit;
  Got := nil;
  EnterCriticalSection(FLock);
  FClaiming := True;
  LeaveCriticalSection(FLock);
  try
    for k := 0 to High(Cand) do
    begin
      FConn.Exec('UPDATE ' + Table + ' SET result = ''running'' WHERE id = ' + MyInt(Cand[k].Id) +
        ' AND server_id = ' + MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL');
      if FConn.AffectedRows = 1 then
      begin
        SetLength(Got, Length(Got) + 1);
        Got[High(Got)] := Cand[k];
      end;
    end;
  finally
    EnterCriticalSection(FLock);
    try
      FDecisions := Concat(FDecisions, Got);
      FClaiming := False;
    finally
      LeaveCriticalSection(FLock);
    end;
  end;
end;

{ 7.13.0: the tele set decisions this server applied ("action<TAB>map<TAB>value<TAB>payload", the oldest first) }
procedure TMirrorThread.ReadTeleRows;
var
  C: TMyCursor;
  Rows: TStringArray;
begin
  Rows := nil;
  C := FConn.Open('SELECT action, map_name, value, payload FROM zs_climb_decisions WHERE server_id = ' +
    MyInt(FServerId) + ' AND action IN (''tele_set'', ''tele_off'', ''tele_on'') AND result LIKE ''ok%'' ORDER BY id');
  try
    while C.Next do
    begin
      SetLength(Rows, Length(Rows) + 1);
      Rows[High(Rows)] := C.Str(0) + #9 + Utf8ToCodepage(C.Str(1), FCodepage) + #9 + C.Str(2) + #9 +
        StringReplace(StringReplace(C.Str(3), #9, '', [rfReplaceAll]), #10, '', [rfReplaceAll]);
    end;
  finally
    C.Free;
  end;
  EnterCriticalSection(FLock);
  try
    FTeleRows := Rows;
    FTeleNew := True;
    FTeleAsk := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.AskTeleRows;
begin
  EnterCriticalSection(FLock);
  try
    FTeleAsk := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeTeleRows(out Rows: TStringArray): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FTeleNew;
    Rows := FTeleRows;
    FTeleRows := nil;
    FTeleNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

{ [Climb]: the decisions of the website not taken yet, the oldest first; each one goes to the engine
  once (ClaimRows). The operations of the website older than an hour expire first (ExpireOld). }
procedure TMirrorThread.ReadDecisions;
var
  C: TMyCursor;
  D: TMirrorDecision;
  Cand: TMirrorDecisions;
begin
  Cand := nil;
  if not FDecisionsSwept then
  begin
    SweepRunning('zs_climb_decisions');
    FDecisionsSwept := True;
  end;
  ExpireOld('zs_climb_decisions', ' AND run_id = 0 AND action IN (' + WEB_SERVER_OPS + ')');
  { every decision not taken yet: two admins saving at once can commit a higher id first, so the newest
    id read is no mark to go on from }
  C := FConn.Open('SELECT id, run_id, action, reason, admin, map_name, value, payload FROM zs_climb_decisions WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL ORDER BY id LIMIT 100');
  try
    while C.Next do
    begin
      D := Default(TMirrorDecision);
      D.Id := C.Int(0);
      D.RunId := C.Int(1);
      D.Action := C.Str(2);
      D.Reason := Utf8ToCodepage(C.Str(3), FCodepage);
      D.Admin := Utf8ToCodepage(C.Str(4), FCodepage);
      D.MapName := Utf8ToCodepage(C.Str(5), FCodepage);
      D.Value := C.Str(6);
      { 7.13.0: the text of a tele set (ASCII) }
      if D.Action = 'tele_set' then
        D.Payload := C.Str(7);
      SetLength(Cand, Length(Cand) + 1);
      Cand[High(Cand)] := D;
    end;
  finally
    C.Free;
  end;
  ClaimRows('zs_climb_decisions', Cand);
end;

{ 7.5.0: the changes of settings.ini the website asked for and not applied yet, the oldest first, taken
  as the decisions are and handed to the engine with them (TMirrorDecision.Table = 1) }
procedure TMirrorThread.ReadSettingsRequests;
var
  C: TMyCursor;
  D: TMirrorDecision;
  Cand: TMirrorDecisions;
begin
  Cand := nil;
  if not FSettingsSwept then
  begin
    SweepRunning('zs_settings_requests');
    FSettingsSwept := True;
  end;
  ExpireOld('zs_settings_requests', '');
  C := FConn.Open('SELECT id, admin, file_hash, payload FROM zs_settings_requests WHERE server_id = ' +
    MyInt(FServerId) + ' AND applied_at IS NULL AND result IS NULL ORDER BY id LIMIT 10');
  try
    while C.Next do
    begin
      D := Default(TMirrorDecision);
      D.Id := C.Int(0);
      D.Table := 1;
      D.Admin := Utf8ToCodepage(C.Str(1), FCodepage);
      D.Value := C.Str(2);
      D.Payload := Utf8ToCodepage(C.Str(3), FCodepage);
      SetLength(Cand, Length(Cand) + 1);
      Cand[High(Cand)] := D;
    end;
  finally
    C.Free;
  end;
  ClaimRows('zs_settings_requests', Cand);
end;

{ [Climb]: the mean score of each map from the votes of the website; a website that keeps no votes (no
  table) leaves the list empty }
procedure TMirrorThread.ReadRatings;
var
  C: TMyCursor;
  Names: TStringArray;
  Sums, Counts: TIntArray;
  n: LongInt;
begin
  Names := nil;
  Sums := nil;
  Counts := nil;
  n := 0;
  if Scalar1('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ' +
    'TABLE_NAME = ''zs_web_ratings''') = '1' then
  begin
    C := FConn.Open('SELECT target, SUM(score), COUNT(*) FROM zs_web_ratings WHERE server_id = ' + MyInt(FServerId) +
      ' AND kind = ''map'' GROUP BY target LIMIT 50000');
    try
      while C.Next do
      begin
        if n >= Length(Names) then
        begin
          SetLength(Names, n * 2 + 64);
          SetLength(Sums, n * 2 + 64);
          SetLength(Counts, n * 2 + 64);
        end;
        Names[n] := Utf8ToCodepage(C.Str(0), FCodepage);
        Sums[n] := LongInt(Min(C.Int(1), High(LongInt)));
        Counts[n] := LongInt(Min(C.Int(2), High(LongInt)));
        Inc(n);
      end;
    finally
      C.Free;
    end;
  end;
  EnterCriticalSection(FLock);
  try
    FRatingNames := Copy(Names, 0, n);
    FRatingSums := Copy(Sums, 0, n);
    FRatingCounts := Copy(Counts, 0, n);
    FRatingsNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeRatings(out Names: TStringArray; out Sums, Counts: TIntArray): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FRatingsNew;
    Names := FRatingNames;
    Sums := FRatingSums;
    Counts := FRatingCounts;
    FRatingNames := nil;
    FRatingSums := nil;
    FRatingCounts := nil;
    FRatingsNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function MapListsPrintSQL(ServerId: LongInt): AnsiString;
begin
  { which lists as well: the moderation hiding one and restoring another (it does not touch updated) leaves the
    count and the sums as they were }
  Result := 'SELECT COUNT(*), COALESCE(MAX(updated), 0), COALESCE(SUM(pins), 0), COALESCE(SUM(items), 0), ' +
    'COALESCE(BIT_XOR(CRC32(id)), 0) FROM zs_web_lists WHERE server_id = ' + MyInt(ServerId) +
    ' AND visibility = ''public'' AND state = ''ok''';
end;

{ [MapVote] ListCommands (7.5.0): the public map lists of this server, as the website shows them in
  its directory (popular first, the maps in the order they were added). A cheap fingerprint first:
  unchanged, nothing more is read (but once an hour, for the names of the authors). At most 500 lists;
  the maps come in a second query, so no LIMIT cuts a list in two. }
procedure TMirrorThread.ReadLists;
const
  LISTS_MAX = 500;
var
  C: TMyCursor;
  L: TWebMapLists;
  Print, Ids: AnsiString;
  Index: TStringList;
  n, k, At: LongInt;
begin
  Print := '';
  C := FConn.Open(MapListsPrintSQL(FServerId));
  try
    if C.Next then
      Print := C.Str(0) + '/' + C.Str(1) + '/' + C.Str(2) + '/' + C.Str(3) + '/' + C.Str(4);
  finally
    C.Free;
  end;
  if (Print = FListsPrint) and (FListsFullMs > 0) and (MonoMs - FListsFullMs < 60 * 60 * 1000) then
    Exit;
  L := nil;
  n := 0;
  Index := TStringList.Create;
  try
    Index.Sorted := True;
    Index.Duplicates := dupIgnore;
    C := FConn.Open('SELECT l.id, l.title, l.pins, COALESCE(m.display, '''') FROM zs_web_lists l ' +
      'LEFT JOIN zs_web_members m ON m.owner = l.owner WHERE l.server_id = ' + MyInt(FServerId) +
      ' AND l.visibility = ''public'' AND l.state = ''ok'' ORDER BY l.pins DESC, l.items DESC, l.updated DESC, l.id DESC ' +
      'LIMIT ' + IntToStr(LISTS_MAX));
    try
      SetLength(L, LISTS_MAX);
      Ids := '';
      while C.Next do
      begin
        L[n].Id := LongInt(C.Int(0));
        L[n].Title := Utf8ToCodepage(C.Str(1), FCodepage);
        L[n].Pins := LongInt(Min(C.Int(2), High(LongInt)));
        L[n].Author := Utf8ToCodepage(C.Str(3), FCodepage);
        L[n].Maps := nil;
        Index.AddObject(IntToStr(L[n].Id), TObject(PtrInt(n)));
        if Ids <> '' then
          Ids := Ids + ',';
        Ids := Ids + IntToStr(L[n].Id);
        Inc(n);
      end;
    finally
      C.Free;
    end;
    SetLength(L, n);
    if n > 0 then
    begin
      C := FConn.Open('SELECT list_id, name FROM zs_web_list_items WHERE list_id IN (' + Ids + ') ' +
        'ORDER BY list_id, created, target');
      try
        while C.Next do
        begin
          k := Index.IndexOf(C.Str(0));
          if k < 0 then
            Continue;
          At := LongInt(PtrInt(Index.Objects[k]));
          SetLength(L[At].Maps, Length(L[At].Maps) + 1);
          L[At].Maps[High(L[At].Maps)] := Utf8ToCodepage(C.Str(1), FCodepage);
        end;
      finally
        C.Free;
      end;
    end;
  finally
    Index.Free;
  end;
  FListsPrint := Print;
  FListsFullMs := MonoMs;
  PutLists(L, 1);
end;

procedure TMirrorThread.PutLists(const L: TWebMapLists; State: LongInt);
begin
  EnterCriticalSection(FLock);
  try
    FLists := L;
    FListsState := State;
    FListsNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeLists(out L: TWebMapLists; out State: LongInt): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FListsNew;
    L := FLists;
    State := FListsState;
    FLists := nil;
    FListsNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function InboxUnreadSQL(const Members: AnsiString): AnsiString;
begin
  { both sides of a conversation (lib/messages.php: pm_mine_sql): what the member deleted (cleared, trash) hides the
    messages up to there; a message counts while unread, not removed and not the member's own }
  Result := 'SELECT x.me, m.sender_id, COUNT(*), MAX(m.id) FROM (' +
    'SELECT t.id, t.u_low AS me, t.low_cleared AS cleared, t.low_trash AS trash, t.last_id ' +
    'FROM zs_web_pm_threads t WHERE t.u_low IN (' + Members + ') UNION ALL ' +
    'SELECT t.id, t.u_high, t.high_cleared, t.high_trash, t.last_id ' +
    'FROM zs_web_pm_threads t WHERE t.u_high IN (' + Members + ')) x ' +
    'JOIN zs_web_pm_messages m ON m.thread_id = x.id AND m.id > GREATEST(x.cleared, x.trash) ' +
    'WHERE x.last_id > GREATEST(x.cleared, x.trash) AND m.sender_id <> x.me AND m.read_at = 0 AND m.removed = '''' ' +
    'GROUP BY x.me, m.sender_id';
end;

{ 7.6.0: the members of the profiles asked (zs_web_member_profiles, written by the website), their unread messages
  by sender and the senders' names as the website shows them (lib/people.php: people_cards). A profile the website
  does not know is IB_NOLINK; the others IB_READ, Quiet when the member wants no notices in the game. }
procedure TMirrorThread.ReadInbox(const Ask: TInboxAsks; var L: TInboxNewsList);
type
  TSent = record
    Member, Sender, Count: LongInt;
    Newest: Int64;
  end;
var
  C: TMyCursor;
  Pids, Mids, Sids: AnsiString;
  Member: array of LongInt;
  Sent: array of TSent;
  SenderId: array of LongInt;
  SenderName: array of AnsiString;
  Mine: array of LongInt;
  k, j, i, n, Pid, Best: LongInt;
  T: LongInt;

  function NameOf(Id: LongInt): AnsiString;
  var
    q: LongInt;
  begin
    for q := 0 to High(SenderId) do
      if SenderId[q] = Id then
        Exit(SenderName[q]);
    Result := '#' + IntToStr(Id);
  end;

  procedure AddId(var List: AnsiString; Id: LongInt);
  begin
    if Pos(',' + IntToStr(Id) + ',', ',' + List + ',') > 0 then
      Exit;
    if List <> '' then
      List := List + ',';
    List := List + IntToStr(Id);
  end;

begin
  SetLength(L, Length(Ask));
  SetLength(Member, Length(Ask));
  Pids := '';
  for k := 0 to High(Ask) do
  begin
    L[k] := Default(TInboxNews);
    L[k].Slot := Ask[k].Slot;
    L[k].Gen := Ask[k].Gen;
    L[k].Profile := Ask[k].Profile;
    L[k].State := IB_NOLINK;
    Member[k] := 0;
    AddId(Pids, Ask[k].Profile);
  end;
  if Pids = '' then
    Exit;
  C := FConn.Open('SELECT mp.profile_id, mp.member_id, m.pm_game FROM zs_web_member_profiles mp ' +
    'JOIN zs_web_members m ON m.id = mp.member_id WHERE mp.server_id = ' + MyInt(FServerId) +
    ' AND mp.profile_id IN (' + Pids + ')');
  try
    while C.Next do
    begin
      Pid := LongInt(C.Int(0));
      for k := 0 to High(Ask) do
        if Ask[k].Profile = Pid then
        begin
          Member[k] := LongInt(C.Int(1));
          L[k].State := IB_READ;
          L[k].Quiet := C.Int(2) = 0;
        end;
    end;
  finally
    C.Free;
  end;
  Mids := '';
  for k := 0 to High(Ask) do
    if Member[k] > 0 then
      AddId(Mids, Member[k]);
  if Mids = '' then
    Exit;
  Sent := nil;
  Sids := '';
  C := FConn.Open(InboxUnreadSQL(Mids));
  try
    while C.Next do
    begin
      n := Length(Sent);
      SetLength(Sent, n + 1);
      Sent[n].Member := LongInt(C.Int(0));
      Sent[n].Sender := LongInt(C.Int(1));
      Sent[n].Count := LongInt(Min(C.Int(2), Int64(High(LongInt))));
      Sent[n].Newest := C.Int(3);
      AddId(Sids, Sent[n].Sender);
    end;
  finally
    C.Free;
  end;
  if Sids = '' then
    Exit;
  SenderId := nil;
  SenderName := nil;
  C := FConn.Open('SELECT m.id, COALESCE(NULLIF(TRIM(p.name), ''''), NULLIF(TRIM(m.display), ''''), ' +
    'CONCAT(''#'', m.id)) FROM zs_web_members m LEFT JOIN zs_players p ' +
    'ON p.server_id = IF(m.social_pid > 0, m.social_sid, m.home_sid) ' +
    'AND p.profile_id = IF(m.social_pid > 0, m.social_pid, m.home_pid) WHERE m.id IN (' + Sids + ')');
  try
    while C.Next do
    begin
      n := Length(SenderId);
      SetLength(SenderId, n + 1);
      SetLength(SenderName, n + 1);
      SenderId[n] := LongInt(C.Int(0));
      SenderName[n] := InboxName(Utf8ToCodepage(C.Str(1), FCodepage));
    end;
  finally
    C.Free;
  end;
  for k := 0 to High(Ask) do
  begin
    if Member[k] <= 0 then
      Continue;
    { this member's senders, newest first }
    Mine := nil;
    for j := 0 to High(Sent) do
      if Sent[j].Member = Member[k] then
      begin
        SetLength(Mine, Length(Mine) + 1);
        Mine[High(Mine)] := j;
      end;
    for i := 0 to High(Mine) - 1 do
    begin
      Best := i;
      for j := i + 1 to High(Mine) do
        if Sent[Mine[j]].Newest > Sent[Mine[Best]].Newest then
          Best := j;
      T := Mine[i];
      Mine[i] := Mine[Best];
      Mine[Best] := T;
    end;
    if Length(Mine) = 0 then
      Continue;
    for i := 0 to High(Mine) do
    begin
      L[k].Unread := L[k].Unread + Sent[Mine[i]].Count;
      if i < INBOX_NAMES then
        L[k].Names[i] := NameOf(Sent[Mine[i]].Sender);
    end;
    L[k].Newest := Sent[Mine[0]].Newest;
    L[k].Senders := Length(Mine);
  end;
end;

procedure TMirrorThread.InboxPass(const Ask: TInboxAsks; Epoch: LongInt);
var
  L: TInboxNewsList;
  State, k: LongInt;
begin
  if Epoch <> FInboxEpoch then
  begin
    FInboxEpoch := Epoch;
    FInboxOff := False;
  end;
  L := nil;
  State := IB_READ;
  if FInboxOff then
    State := IB_FAIL
  else if (FConn = nil) or not FConn.Connected then
    State := IB_DOWN
  else
    try
      ReadInbox(Ask, L);
    except
      on Ex: Exception do
      begin
        { no table or column (the website's community.sql of 7.6.0 not applied) or no right: said once }
        if (Ex is EMyError) and ((EMyError(Ex).Code = 1054) or (EMyError(Ex).Code = 1142) or
           (EMyError(Ex).Code = 1146)) then
        begin
          FInboxOff := True;
          State := IB_FAIL;
          Report('the messages of the website cannot be read (' + Ex.Message + '): players are not told of new ' +
            'messages until /zs_reload', True);
        end
        else
        begin
          State := IB_DOWN;
          Report('reading the messages of the website: ' + Ex.Message, True);
          Disconnect;
        end;
      end;
    end;
  if State <> IB_READ then
  begin
    SetLength(L, Length(Ask));
    for k := 0 to High(Ask) do
    begin
      L[k] := Default(TInboxNews);
      L[k].Slot := Ask[k].Slot;
      L[k].Gen := Ask[k].Gen;
      L[k].Profile := Ask[k].Profile;
      L[k].State := State;
    end;
  end;
  PutInbox(L);
end;

procedure TMirrorThread.PutInbox(const L: TInboxNewsList);
var
  k, n: LongInt;
begin
  EnterCriticalSection(FLock);
  try
    { answers the engine did not take yet stay: the newer ones come after them }
    n := Length(FInboxNews);
    SetLength(FInboxNews, n + Length(L));
    for k := 0 to High(L) do
      FInboxNews[n + k] := L[k];
    FInboxNew := True;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

function TMirrorThread.TakeInbox(out L: TInboxNewsList): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FInboxNew;
    L := FInboxNews;
    FInboxNews := nil;
    FInboxNew := False;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TMirrorThread.SubmitInbox(const Ask: TInboxAsks; Epoch: LongInt);
begin
  EnterCriticalSection(FLock);
  try
    FInboxAsk := Copy(Ask);
    FInboxAskEpoch := Epoch;
    FInboxHasAsk := True;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TMirrorThread.TakeDecisions(out D: TMirrorDecisions): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    D := FDecisions;
    FDecisions := nil;
  finally
    LeaveCriticalSection(FLock);
  end;
  Result := Length(D) > 0;
end;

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
      PoolLoaded(POOL_PROFILES, ServersIn(FRawPlayers));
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

{ ---------------- engine side ---------------- }

function MirrorRecordDue(Full, Active: Boolean; LastPlayed, Since: TDateTime): Boolean;
begin
  Result := Full or (Since <= 0) or Active or (LastPlayed >= Since - 5 / 1440);
end;

{ what the mirror thread takes from the settings when it is made (the password only as a
  fingerprint) }
function MirrorKey(E: TZSEngine): AnsiString;
begin
  Result := Format('%s|%d|%s|%s|%s|%s|%d|%d|%d|%d%d%d%d%d%d', [E.Cfg.MySQLHost, E.Cfg.MySQLPort, E.Cfg.MySQLDatabase,
    E.Cfg.MySQLUser, MD5Print(MD5String(E.Cfg.MySQLPassword)), E.Cfg.MySQLServerPublicKey, E.Cfg.MySQLServerID,
    E.Cfg.SourceCodepage,
    E.Cfg.StartingPoints, Ord(E.Cfg.MySQLShareProfiles or E.Cfg.MySQLShareRankings), Ord(E.Cfg.MySQLShareMaps),
    Ord(E.Cfg.MySQLShareWeapons or E.Cfg.MySQLShareServer), Ord(E.Cfg.MatrixEnabled),
    Ord(E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL), Ord(E.Cfg.MySQLFullJson)]);
end;

function SquadJson(const Q: TCoopMembers): AnsiString;
var
  k: LongInt;
begin
  Result := '';
  if Length(Q) = 0 then
    Exit;
  Result := '[';
  for k := 0 to High(Q) do
  begin
    if k > 0 then
      Result := Result + ', ';
    Result := Result + Format('{"id": %d, "name": %s, "share_permille": %d, "carried_px": %d, "height_px": %d, ' +
      '"held_ticks": %d, "passes": %d, "capped": %s}', [Q[k].AccountId, JsonStr(Q[k].Name), Q[k].Share, Q[k].Carried,
      Q[k].Height, Q[k].Holds, Q[k].Passes, BoolToStr(Q[k].Capped, 'true', 'false')]);
  end;
  Result := Result + ']';
end;

procedure TMirrorBuild.StartClimb(E: TZSEngine);
var
  Names: TStringArray;
  k: LongInt;
begin
  ClimbVersion := E.DB.Climb.KeyVersion;
  RunRevision := E.DB.Climb.RunRevision;
  ClimbNames := TStringList.Create;
  ClimbNames.CaseSensitive := False;
  Names := E.ClimbTakeDirty(Batch.Full);
  for k := 0 to High(Names) do
    ClimbNames.Add(Names[k]);
  ClimbNames.Sorted := True;
  SetLength(Batch.ClimbMaps, ClimbNames.Count);
  if (ClimbNames.Count > 0) or (RunRevision <> LastRunRevision) then
    RunLimit := E.DB.Climb.RunPlaces;
end;

procedure TMirrorBuild.StartClimbMap(E: TZSEngine);
var
  M: LongInt;
begin
  with Batch.ClimbMaps[NextClimbMap] do
  begin
    Name := ClimbNames[NextClimbMap];
    Kind := 'normal';
    E.TeleMapInfo(Name, TeleSet, TeleState);
    M := E.DB.FindMap(Name, False);
    Scores := Ord(E.ClimbMapScores(M));
    if M >= 0 then
    begin
      Name := E.DB.Maps[M].MapName;
      case E.DB.Maps[M].ClimbType of
        CLIMB_TYPE_NADE: Kind := 'nade';
        CLIMB_TYPE_COOP: Kind := 'coop';
        CLIMB_TYPE_BROKEN: Kind := 'broken';
      end;
      Tier := E.DB.Maps[M].ClimbTier;
      Ranked := E.DB.Maps[M].ClimbRanked;
      Runs := E.DB.Maps[M].ClimbAttempts;
      Finishes := E.DB.Maps[M].ClimbFinishes;
      Resets := E.DB.Maps[M].ClimbResets;
      Seconds := E.DB.Maps[M].ClimbSeconds;
      FirstId := E.DB.Maps[M].ClimbFirstId;
      FirstDate := E.DB.Maps[M].ClimbFirstTime;
      ReviewPercent := E.Cfg.ClimbReviewImprove;
      MinTicks := E.DB.Maps[M].ClimbMinTicks;
      Zones := E.DB.Maps[M].ClimbZones;
      FinishHistory := E.DB.Maps[M].ClimbFinishHistory;
    end;
    MapTimes := E.DB.Climb.OfMap(Name);
  end;
  Best[CLIMB_PURE] := Default(TClimbTime);
  Best[CLIMB_SAVE] := Default(TClimbTime);
  NextTime := 0;
  MapStarted := True;
end;

procedure TMirrorBuild.AddClimbTime(T: PClimbTime);
begin
  if T = nil then Exit;
  if (T^.Mode in [CLIMB_PURE, CLIMB_SAVE]) and ClimbCounts(T^) then
  begin
    if (Best[T^.Mode].AccountId = 0) or ClimbBetter(T^, Best[T^.Mode]) then
      Best[T^.Mode] := T^;
    if T^.Mode = CLIMB_PURE then Inc(Batch.ClimbMaps[NextClimbMap].PureN)
    else Inc(Batch.ClimbMaps[NextClimbMap].SaveN);
  end;
  if TimeRows = Length(Batch.ClimbTimes) then
    SetLength(Batch.ClimbTimes, TimeRows * 2 + 32);
  with Batch.ClimbTimes[TimeRows] do
  begin
    AccountId := T^.AccountId;
    Mode := T^.Mode;
    MapName := T^.MapName;
    BestTicks := T^.BestTicks;
    BestDate := T^.BestDate;
    Finishes := T^.Finishes;
    Attempts := T^.Attempts;
    LastDate := T^.LastDate;
    Status := T^.Status;
    ApprovedTicks := T^.ApprovedTicks;
    Rank := T^.Rank;
    Points := T^.Points;
    BestRun := T^.BestRun;
    Splits := SplitsText(T^.Splits);
  end;
  Inc(TimeRows);
end;

procedure TMirrorBuild.FinishClimbMap(E: TZSEngine);
var
  M, Tried: LongInt;
  Per: Double;
begin
  with Batch.ClimbMaps[NextClimbMap] do
  begin
    PureWr := Best[CLIMB_PURE].BestTicks;
    PureWrId := Best[CLIMB_PURE].AccountId;
    SaveWr := Best[CLIMB_SAVE].BestTicks;
    SaveWrId := Best[CLIMB_SAVE].AccountId;
    { the difficulty as the engine has it (7.5.0: no copy of its rules here) }
    M := E.DB.FindMap(Name, False);
    if M >= 0 then
    begin
      TierSug := E.ClimbSuggestTier(M, Per, Tried);
      TierUsed := E.ClimbTierOf(M);
    end;
  end;
  MapTimes := nil;
  MapStarted := False;
  Inc(NextClimbMap);
end;

procedure TMirrorBuild.AddClimbRun(E: TZSEngine; CR: PClimbRunRec);
var
  k: LongInt;
begin
  if CR = nil then Exit;
  if (ClimbNames.IndexOf(CR^.MapName) < 0) and (Batch.Full or (CR^.ChangedAt <= LastRunRevision)) then Exit;
  if RunRows = Length(Batch.ClimbRuns) then
    SetLength(Batch.ClimbRuns, RunRows * 2 + 32);
  Batch.ClimbRuns[RunRows].RunId := CR^.RunId;
  Batch.ClimbRuns[RunRows].AccountId := CR^.AccountId;
  Batch.ClimbRuns[RunRows].Mode := CR^.Mode;
  Batch.ClimbRuns[RunRows].MapName := CR^.MapName;
  Batch.ClimbRuns[RunRows].PlayerName := CR^.PlayerName;
  Batch.ClimbRuns[RunRows].Ticks := CR^.Ticks;
  Batch.ClimbRuns[RunRows].Date := CR^.Date;
  Batch.ClimbRuns[RunRows].Status := CR^.Status;
  Batch.ClimbRuns[RunRows].Flags := CR^.Flags;
  Batch.ClimbRuns[RunRows].Loads := CR^.Loads;
  Batch.ClimbRuns[RunRows].Saves := CR^.Saves;
  Batch.ClimbRuns[RunRows].MaxStep := CR^.MaxStep;
  Batch.ClimbRuns[RunRows].PrevTicks := CR^.PrevTicks;
  Batch.ClimbRuns[RunRows].Splits := SplitsText(CR^.Splits);
  Batch.ClimbRuns[RunRows].RouteId := CR^.RouteId;
  Batch.ClimbRuns[RunRows].GameViews := CR^.GameViews;
  Batch.ClimbRuns[RunRows].Teles := CR^.Teles;
  Batch.ClimbRuns[RunRows].Pads := CR^.Pads;
  Batch.ClimbRuns[RunRows].TeleSet := CR^.TeleSet;
  Batch.ClimbRuns[RunRows].TeleEvents := CR^.TeleEvents;
  Batch.ClimbRuns[RunRows].PrevRun := CR^.PrevRun;
  Batch.ClimbRuns[RunRows].PrevBest := CR^.PrevBest;
  Batch.ClimbRuns[RunRows].PrevSplits := SplitsText(CR^.PrevSplits);
  Batch.ClimbRuns[RunRows].AutoSplits := SplitsText(CR^.AutoSplits);
  Batch.ClimbRuns[RunRows].RouteZones := CR^.RouteZones;
  Batch.ClimbRuns[RunRows].Replay := CR^.Replay;
  Batch.ClimbRuns[RunRows].Demo := CR^.Demo;
  Batch.ClimbRuns[RunRows].DemoAt := CR^.DemoAt;
  Batch.ClimbRuns[RunRows].DecidedBy := CR^.DecidedBy;
  Batch.ClimbRuns[RunRows].DecidedDate := CR^.DecidedDate;
  Batch.ClimbRuns[RunRows].Reason := CR^.Reason;
  Batch.ClimbRuns[RunRows].Squad := SquadJson(CR^.Squad);
  with Batch.ClimbRuns[RunRows] do
  begin
    WriteMembers := Batch.Full or (CR^.ChangedAt > LastRunRevision);
    if WriteMembers and (Mode = CLIMB_COOP) then
    begin
      SetLength(Members, Length(CR^.Squad));
      for k := 0 to High(Members) do
        Members[k] := CR^.Squad[k].AccountId;
    end;
  end;
  Inc(RunRows);
  if CR^.Replay and Batch.SendReplays then
  begin
    if ReplayRows >= Length(Batch.ClimbReplays) then
      SetLength(Batch.ClimbReplays, ReplayRows * 2 + 16);
    Batch.ClimbReplays[ReplayRows].RunId := CR^.RunId;
    Batch.ClimbReplays[ReplayRows].Path := E.ClimbReplayFile(CR^.RunId);
    Inc(ReplayRows);
  end;
  { its demo, once cut out of the server's }
  if (CR^.Demo <> '') and Batch.SendReplays then
  begin
    if DemoRows >= Length(Batch.ClimbDemos) then
      SetLength(Batch.ClimbDemos, DemoRows * 2 + 16);
    Batch.ClimbDemos[DemoRows].RunId := CR^.RunId;
    Batch.ClimbDemos[DemoRows].Path := E.ClimbRunDemoFile(CR^.RunId);
    Inc(DemoRows);
  end;
end;

function TMirrorBuild.CollectClimbItem(E: TZSEngine): Boolean;
begin
  Result := True;
  if ClimbNames = nil then StartClimb(E)
  else if NextClimbMap < ClimbNames.Count then
  begin
    if not MapStarted then StartClimbMap(E)
    else if NextTime < Length(MapTimes) then
    begin
      AddClimbTime(E.DB.Climb[MapTimes[NextTime]]);
      Inc(NextTime);
    end
    else FinishClimbMap(E);
  end
  else if NextRun < RunLimit then
  begin
    AddClimbRun(E, E.DB.Climb.RunItems[NextRun]);
    Inc(NextRun);
  end
  else Result := False;
end;

destructor TMirrorBuild.Destroy;
begin
  ClimbNames.Free;
  inherited Destroy;
end;

{ the answers of the engine that come after the first one ("done: ...", "failed: ...") go after it, in the same or a
  later pass }
procedure TakeLaterAnswers(E: TZSEngine);
var
  Later: TWebAnswers;
  W: TMirrorDecision;
  k: LongInt;
begin
  if E.TakeWebAnswers(Later) then
    for k := 0 to High(Later) do
    begin
      W := Default(TMirrorDecision);
      W.Id := Later[k].Id;
      W.Answer := Later[k].Answer;
      SetLength(Decided, Length(Decided) + 1);
      Decided[High(Decided)] := W;
    end;
end;

procedure ApplyRequests(E: TZSEngine); forward;

{ what the thread read for the engine; the requests of the website are applied at once, their answers go with the
  next pass }
procedure ApplyDecisions(E: TZSEngine);
var
  State: LongInt;
  Names: TStringArray;
  Sums, Counts: TIntArray;
  Lists: TWebMapLists;
begin
  { the map votes of the website, read again by the thread }
  if (Mirror <> nil) and Mirror.TakeRatings(Names, Sums, Counts) then
    E.MapRatingsSet(Names, Sums, Counts);
  { the map lists of the website: built by the thread, only handed over here }
  if (Mirror <> nil) and Mirror.TakeLists(Lists, State) then
  begin
    E.WebLists := Lists;
    E.WebListsState := State;
    E.WebListsTime := Now;
  end;
  { data/climb-teles.txt was lost: the set decisions again }
  if (Mirror <> nil) and E.TeleTakeRebuild then
    Mirror.AskTeleRows;
  if (Mirror <> nil) and Mirror.TakeTeleRows(Names) then
    E.TeleRebuild(Names);
  ApplyRequests(E);
end;

procedure ApplyRequests(E: TZSEngine);
var
  D: TMirrorDecisions;
  k: LongInt;
begin
  if (Mirror <> nil) and Mirror.TakeDecisions(D) then
    for k := 0 to High(D) do
    begin
      { a row taken is answered whatever happens (else it stays 'running' until the next start) }
      try
        if D[k].Table = 1 then
          D[k].Answer := E.WebSettingsRequest(D[k].Admin, D[k].Value, D[k].Payload, D[k].Changes)
        else
        begin
          { an operation of the website remembers its row: "done:"/"failed:" come later (WebAnswer) }
          E.WebDecisionId := D[k].Id;
          E.WebDecisionPayload := D[k].Payload;
          try
            D[k].Answer := E.ClimbWebDecision(D[k].RunId, D[k].Action, D[k].Admin, D[k].Reason, D[k].MapName,
              D[k].Value);
          finally
            E.WebDecisionId := 0;
            E.WebDecisionPayload := '';
          end;
        end;
      except
        on Ex: Exception do
        begin
          D[k].Answer := 'failed: ' + Ex.Message;
          E.WriteServer('[ZitroStats] a request of the website failed: ' + Ex.Message);
        end;
      end;
      D[k].Payload := '';
      SetLength(Decided, Length(Decided) + 1);
      Decided[High(Decided)] := D[k];
    end;
  { the maps that give points changed with them (Admin - Maps): every account counted again, once }
  E.ClimbRankedFlush;
  TakeLaterAnswers(E);
end;

constructor TMirrorBuild.Create(E: TZSEngine; AFull: Boolean; ASince: TDateTime);
var
  k, Slot: LongInt;
begin
  inherited Create;
  Since := ASince;
  Batch.Stamp := E.DB.NowValue;
  Batch.Full := AFull;
  Batch.FullJson := E.Cfg.MySQLFullJson;
  Batch.SharePlayers := E.Cfg.MySQLShareProfiles or E.Cfg.MySQLShareRankings;
  Batch.ShareMaps := E.Cfg.MySQLShareMaps;
  Batch.ShareServer := E.Cfg.MySQLShareWeapons or E.Cfg.MySQLShareServer;
  Batch.SendClimb := E.Cfg.ClimbEnabled and E.Cfg.ClimbMySQL;
  Batch.SendReplays := Batch.SendClimb and E.Cfg.ClimbReplaysSql;
  { every server reads the website's requests: a map statistics reset comes on any server (7.4.0); a
    decision of [Climb] there is answered by ClimbWebDecision (refused without [Climb] or ReviewSource) }
  Batch.ReadDecisions := True;
  Batch.ReadLists := E.Cfg.MapVoteEnabled and (E.Cfg.MapVoteCommands and MVC_LISTS <> 0);
  Batch.ListsEpoch := E.ConfigReloads;
  Batch.SendPM := E.Cfg.MatrixEnabled;
  KeyVersion := E.DB.KeyVersion;
  PMVersion := E.DB.PM.KeyVersion;
  ChangeNumber := E.DB.ChangeNumber;
  PMChangeNumber := E.DB.PM.ChangeNumber;
  if Batch.SendPM then
    PMLimit := E.DB.PM.Places;
  SetLength(Batch.Maps, E.DB.MapCount);
  SetLength(Online, E.DB.ProfileCount);
  for Slot := 1 to MAX_PLAYERS do
  begin
    k := E.Identity.ProfileIndex(Slot);
    if (k >= 0) and (k < Length(Online)) then
      Online[k] := True;
  end;
  { Freeze the order once so a player cannot take two places while we build successive slices. }
  SetLength(Ranks, E.DB.ProfileCount);
  for k := 1 to E.DB.Ranks[RANK_POINTS].Count do
    Ranks[E.DB.Ranks[RANK_POINTS].At(k)] := k;
  Batch.Accounts := E.DB.LiveProfiles;
end;

procedure TMirrorBuild.AddPlayer(E: TZSEngine; k: LongInt);
var
  P: PPlayerProfile;
  Due: Boolean;
begin
  if not E.DB.Valid(k) then
    Exit;
  P := E.DB.Profiles[k];
  if not IsRealSteam(P^.ActiveSteam) and (Length(P^.PassHash) = 64) and
     (Length(P^.PassSalt) = 32) and (P^.PassIter > 0) then
  begin
    if CredentialRows = Length(Batch.Credentials) then
      SetLength(Batch.Credentials, CredentialRows * 2 + 8);
    with Batch.Credentials[CredentialRows] do
    begin
      ProfileId := P^.ID;
      Salt := LowerCase(P^.PassSalt);
      Verifier := BytesToHex(DigestToStr(Sha256Str(LowerCase(P^.PassHash))));
      Iterations := P^.PassIter;
      if P^.RegisterTime > 0 then
        Registration := IntToHex(PQWord(@P^.RegisterTime)^, 16)
      else
        Registration := Salt;
      Email := '';
      if P^.EmailVerified and IsValidEmail(P^.Email) then
        Email := P^.Email;
    end;
    Inc(CredentialRows);
  end;
  if Batch.ShareServer then
    SumProfileCounters(Sum, P^);
  if Batch.FullJson then
    AddWeaponTotals(Weapons, P^);
  Due := (P^.ChangedAt > LastChangeNumber) or MirrorRecordDue(Batch.Full, Online[k], P^.LastPlayedTime, Since);
  if not Due and (k < Length(LastRanks)) and (Ranks[k] = LastRanks[k]) then
    Exit;
  if PlayerRows = Length(Batch.Players) then
    SetLength(Batch.Players, Min(Length(Ranks), 2 * PlayerRows + 32));
  Batch.Players[PlayerRows].ProfileId := P^.ID;
  Batch.Players[PlayerRows].Name := P^.ActiveName;
  Batch.Players[PlayerRows].SiteSteam := Trim(P^.ActiveSteam);
  if (Length(Batch.Players[PlayerRows].SiteSteam) > 40) or (Batch.Players[PlayerRows].SiteSteam = '0') or
     (Batch.Players[PlayerRows].SiteSteam = 'S0') then
    Batch.Players[PlayerRows].SiteSteam := '';
  Batch.Players[PlayerRows].Points := P^.Points;
  Batch.Players[PlayerRows].RankPos := Ranks[k];
  Batch.Players[PlayerRows].Rating := PerformanceRating(P^, E.Match.GameStyle, E.Match.Survival, E.Match.FriendlyFire, E.Cfg.RatingMode);
  Batch.Players[PlayerRows].Kills := P^.Kills;
  Batch.Players[PlayerRows].Deaths := P^.Deaths;
  Batch.Players[PlayerRows].Assists := P^.Assist;
  Batch.Players[PlayerRows].Headshots := P^.ShotsHitsHead;
  Batch.Players[PlayerRows].Shots := Max(P^.Shots, P^.ShotsHits);
  Batch.Players[PlayerRows].Hits := P^.ShotsHits;
  Batch.Players[PlayerRows].Wins := P^.Wins;
  Batch.Players[PlayerRows].Loses := P^.Loses;
  Batch.Players[PlayerRows].Caps := P^.FlagsScore;
  Batch.Players[PlayerRows].PlaySeconds := P^.TimePlayed;
  Batch.Players[PlayerRows].LastSeen := P^.LastPlayedTime;
  if Batch.FullJson then
    Batch.Players[PlayerRows].Json := PlayerJson(E, k, Ranks[k]);
  { the record of an account (by SteamID, or by computer without Steam), for the other servers
    of this database (SharedProfiles, SharedRankings): MirrorRecordDue. Websites read this table,
    so the record goes without its login data (password, e-mail, HWID, IP, trusted computers):
    the other servers add up only its statistics. }
  if Batch.SharePlayers then
  begin
    Batch.Players[PlayerRows].SteamId := SharedIdentityOf(E.DB, k);
    if (Batch.Players[PlayerRows].SteamId <> '') and Due then
      Batch.Players[PlayerRows].Shared := EncodeStringBase64(EncodeSharedProfile(P^));
  end;
  Inc(PlayerRows);
end;

procedure TMirrorBuild.AddMap(E: TZSEngine; k: LongInt);
var
  Due: Boolean;
begin
  Due := (E.DB.Maps[k].ChangedAt > LastChangeNumber) or
    MirrorRecordDue(Batch.Full, k = E.Match.MapIndex, E.DB.Maps[k].LastPlayedTime, Since);
  Batch.Maps[k].MapId := E.DB.Maps[k].ID;
  Batch.Maps[k].Name := E.DB.Maps[k].MapName;
  Batch.Maps[k].Plays := E.DB.Maps[k].ActiveMapPlays;
  Batch.Maps[k].Kills := E.DB.Maps[k].Kills;
  Batch.Maps[k].Caps := E.DB.Maps[k].FlagsScore;
  Batch.Maps[k].PlaySeconds := E.DB.Maps[k].ActiveTimePlays;
  Batch.Maps[k].LastPlayed := E.DB.Maps[k].LastPlayedTime;
  { FullJson: the whole record of the maps played since the last pass (the running one always), of every
    map in a whole pass }
  if Batch.FullJson and Due then
    Batch.Maps[k].Json := MapJson(E, k);
  { SharedMaps: the whole map (MirrorRecordDue; the running map always) }
  if Batch.ShareMaps and Due then
    Batch.Maps[k].Shared := EncodeStringBase64(EncodeMap(E.DB.Maps[k]));
end;

procedure TMirrorBuild.AddPlayerMap(PR: PPlayerMapStats);
begin
  if (PR = nil) or ((PR^.ChangedAt <= LastPMChangeNumber) and
    not MirrorRecordDue(Batch.Full, False, PR^.LastPlayed, Since)) then
    Exit;
  if PMRows = Length(Batch.PlayerMaps) then
    SetLength(Batch.PlayerMaps, Min(PMLimit, 2 * PMRows + 64));
  Batch.PlayerMaps[PMRows].AccountId := PR^.AccountId;
  Batch.PlayerMaps[PMRows].MapName := PR^.MapName;
  Batch.PlayerMaps[PMRows].Matches := PR^.Matches;
  Batch.PlayerMaps[PMRows].Wins := PR^.Wins;
  Batch.PlayerMaps[PMRows].Losses := PR^.Losses;
  Batch.PlayerMaps[PMRows].Draws := PR^.Draws;
  Batch.PlayerMaps[PMRows].RoundsWon := PR^.RoundsWon;
  Batch.PlayerMaps[PMRows].RoundsLost := PR^.RoundsLost;
  Batch.PlayerMaps[PMRows].Kills := PR^.Kills;
  Batch.PlayerMaps[PMRows].Deaths := PR^.Deaths;
  Batch.PlayerMaps[PMRows].Assists := PR^.Assists;
  Batch.PlayerMaps[PMRows].Selfkills := PR^.Selfkills;
  Batch.PlayerMaps[PMRows].Teamkills := PR^.Teamkills;
  Batch.PlayerMaps[PMRows].Points := PR^.Points;
  Batch.PlayerMaps[PMRows].Caps := PR^.Caps;
  Batch.PlayerMaps[PMRows].Shots := PR^.Shots;
  Batch.PlayerMaps[PMRows].Hits := PR^.Hits;
  Batch.PlayerMaps[PMRows].Headshots := PR^.HitsHead;
  Batch.PlayerMaps[PMRows].DamageDealt := PR^.DamageDealt;
  Batch.PlayerMaps[PMRows].DamageReceived := PR^.DamageReceived;
  Batch.PlayerMaps[PMRows].PlaySeconds := PR^.TimePlayed;
  Batch.PlayerMaps[PMRows].FirstPlayed := PR^.FirstPlayed;
  Batch.PlayerMaps[PMRows].LastPlayed := PR^.LastPlayed;
  Inc(PMRows);
end;

function TMirrorBuild.CollectSlice(E: TZSEngine): Boolean;
var
  Deadline: Int64;
begin
  Deadline := MicroNow + MIRROR_SLICE_US;
  repeat
    if NextPlayer < Length(Ranks) then
    begin
      AddPlayer(E, NextPlayer);
      Inc(NextPlayer);
    end
    else if NextMap < Length(Batch.Maps) then
    begin
      AddMap(E, NextMap);
      Inc(NextMap);
    end
    else if NextPM < PMLimit then
    begin
      AddPlayerMap(E.DB.PM.Items[NextPM]);
      Inc(NextPM);
    end
    else if not Batch.SendClimb or not CollectClimbItem(E) then
      Exit(True);
  until MicroNow >= Deadline;
  Result := False;
end;

procedure TMirrorBuild.Finish(E: TZSEngine);
var
  G: TMirrorGeo;
begin
  SetLength(Batch.Players, PlayerRows);
  SetLength(Batch.Credentials, CredentialRows);
  SetLength(Batch.PlayerMaps, PMRows);
  if Batch.ShareServer then
  begin
    Batch.ServerBlob := EncodeStringBase64(EncodeServer(E.DB.Server));
    Batch.SumBlob := EncodeStringBase64(EncodeProfile(Sum));
  end;
  if Batch.FullJson then
    Batch.ServerJson := ServerJson(E, Weapons);
  Batch.PeakOnline := E.DB.Server.PeakOnlineCount;
  Batch.TotalMatches := E.DB.Server.TotalMatches;
  if Batch.SendClimb then
  begin
    Batch.ClimbReviewMode := E.ClimbReviewPolicy;
    Batch.ClimbProtectionTicks := E.ClimbProtectionTicks;
    Batch.ClimbReviewWeb := E.Cfg.ClimbReviewSource <> 0;
    SetLength(Batch.ClimbTimes, TimeRows);
    SetLength(Batch.ClimbRuns, RunRows);
    SetLength(Batch.ClimbReplays, ReplayRows);
    SetLength(Batch.ClimbDemos, DemoRows);
    if Batch.Full and E.Cfg.ClimbJsonExport then
      Batch.ClimbGeoDir := ExtractFilePath(ResolvePath(E.Cfg.ClimbJsonPath)) + 'climb' + PathDelim + 'maps' + PathDelim;
    if E.ClimbGeoTake(Batch.Full, G.Name, G.Hash, G.Json) then
    begin
      SetLength(Batch.ClimbGeo, 1);
      Batch.ClimbGeo[0] := G;
    end;
    Batch.ClimbGone := E.ClimbTakeGoneRuns;
  end;
  Batch.LiveJson := E.PublicLiveJson;
  Batch.LiveSampleMs := MonoMs;
  Batch.LiveTTL := Min(120, 2 * Max(5, E.Cfg.MySQLMirrorSeconds) + 5);
  Batch.Decided := Decided;
  Batch.BackupsJson := E.BackupsJson;
  Batch.SettingsJson := E.SettingsJsonNow;
  Batch.FightOn := E.FightLogActive;
  Batch.FightOps := FlOpsOn(E.Cfg);
  Batch.FightKeepDays := FlKeepDays(E.Cfg);
  Batch.FightMaxMB := E.Cfg.FightLogMaxSizeMB;
  Mirror.Submit(Batch);
  Decided := nil;
  LastRanks := Ranks;
  LastKeyVersion := KeyVersion;
  LastPMKeyVersion := PMVersion;
  if Batch.SendClimb and (ClimbNames <> nil) then LastClimbKeyVersion := ClimbVersion;
  LastChangeNumber := ChangeNumber;
  LastPMChangeNumber := PMChangeNumber;
  if Batch.SendClimb then LastRunRevision := RunRevision;
end;

{ ---------------- 7.6.0: the messages of the website in the game (game thread) ---------------- }

var
  InboxAskedMs: Int64 = 0;
  InboxGenNext: LongWord = 0;
  { after an answer "the database is not reachable now": the players not read yet are asked again from then on }
  InboxHoldMs: Int64 = 0;

function InboxOn(E: TZSEngine): Boolean;
begin
  Result := E.Cfg.MessageNotices and MirrorOn(E);
end;

{ a player whose messages may be read: a person on the server whose account is known and its own (not waiting for
  Steam, not a registered account before its /login) }
function InboxPlayer(E: TZSEngine; S: LongInt): Boolean;
begin
  Result := (S >= 1) and (S <= MAX_PLAYERS) and E.Live[S].Active and E.Live[S].Human and
    not E.Identity.IsPending(S) and not E.Identity.Slots[S].Locked and E.DB.Valid(E.Identity.ProfileIndex(S));
end;

{ 7.7.0 (G-18): the account whose messages the player of the slot may see now (0 = none) }
function InboxAccount(E: TZSEngine; S: LongInt): LongInt;
begin
  if InboxPlayer(E, S) then
    Result := E.DB.Profiles[E.Identity.ProfileIndex(S)]^.ID
  else
    Result := 0;
end;

{ what was read and told for the account that was in the slot goes }
procedure InboxForget(E: TZSEngine; S: LongInt);
begin
  E.Extra[S].InboxGen := 0;
  E.Extra[S].InboxState := IB_NONE;
  E.Extra[S].InboxUnread := 0;
  E.Extra[S].InboxSenders := 0;
  E.Extra[S].InboxNewest := 0;
  E.Extra[S].InboxTold := 0;
  E.Extra[S].InboxNames := '';
  E.Extra[S].InboxReadMs := 0;
end;

procedure SayLines(E: TZSEngine; S: LongInt; const Lines: TInboxLines; Color: LongInt);
var
  k: LongInt;
begin
  for k := 0 to High(Lines) do
    E.Say(S, Lines[k], Color);
end;

{ the answer of !checkmessages from what the last answer of the thread said }
procedure InboxAnswer(E: TZSEngine; S: LongInt);
var
  Url: AnsiString;
begin
  Url := E.Cfg.WebsiteUrl;
  if E.Extra[S].InboxReadMs = 0 then
    E.Say(S, InboxDownText, CLR_HINT)
  else
    case E.Extra[S].InboxState of
      IB_NOLINK: SayLines(E, S, InboxNoLinkLines(Url), CLR_HINT);
      IB_FAIL: SayLines(E, S, InboxFailLines(Url), CLR_HINT);
      IB_READ:
        if E.Extra[S].InboxUnread > 0 then
          SayLines(E, S, InboxListLines(E.Extra[S].InboxUnread, InboxUnpackNames(E.Extra[S].InboxNames),
            E.Extra[S].InboxSenders, Url), CLR_HINT)
        else
          E.Say(S, InboxNoneText, CLR_HINT);
    else
      E.Say(S, InboxDownText, CLR_HINT);
    end;
end;

{ an answer of the thread: kept for the player it was asked for; a newer message is told (after the welcome all the
  unread ones, later the newest) unless the member wants no notices or the player asked (then the answer tells) }
procedure InboxApply(E: TZSEngine; const N: TInboxNews; NowMs: Int64);
var
  S: LongInt;
  First, Waiting: Boolean;
begin
  S := N.Slot;
  if (S < 1) or (S > MAX_PLAYERS) or (N.Gen = 0) or not E.Live[S].Active or (E.Extra[S].InboxGen <> N.Gen) or
     (E.Extra[S].InboxProfile <> N.Profile) then
    Exit;
  { 7.7.0 (G-18): the answer is for the account that is in the slot now - after a /login to another account (or a
    lock) in the same connection, the senders and the number of the other account's messages are not told }
  if InboxAccount(E, S) <> N.Profile then
  begin
    InboxForget(E, S);
    Exit;
  end;
  Waiting := E.Extra[S].InboxWaitMs > 0;
  if N.State = IB_DOWN then
  begin
    { not read yet (a join while the connection was being made again): asked again in a moment, not in 20 s }
    if E.Extra[S].InboxReadMs = 0 then
    begin
      E.Extra[S].InboxDue := True;
      InboxHoldMs := NowMs + 3000;
    end;
  end
  else
  begin
    First := E.Extra[S].InboxReadMs = 0;
    E.Extra[S].InboxState := N.State;
    E.Extra[S].InboxQuiet := N.Quiet;
    E.Extra[S].InboxUnread := N.Unread;
    E.Extra[S].InboxSenders := N.Senders;
    E.Extra[S].InboxNewest := N.Newest;
    E.Extra[S].InboxNames := InboxPackNames(N.Names);
    E.Extra[S].InboxReadMs := NowMs;
    if (N.State = IB_READ) and (N.Unread > 0) and (N.Newest > E.Extra[S].InboxTold) then
    begin
      if not N.Quiet and not Waiting and E.Cfg.MessageNotices then
      begin
        if First then
          SayLines(E, S, InboxListLines(N.Unread, N.Names, N.Senders, E.Cfg.WebsiteUrl), CLR_GOOD)
        else
          SayLines(E, S, InboxNewLines(N.Unread, N.Names[0], E.Cfg.WebsiteUrl), CLR_GOOD);
      end;
      E.Extra[S].InboxTold := N.Newest;
    end;
  end;
  if Waiting then
  begin
    E.Extra[S].InboxWaitMs := 0;
    InboxAnswer(E, S);
  end;
end;

{ every tick of the mirror: the answers of the thread, the commands that waited too long, and the asks - every
  INBOX_EVERY_MS for every player, at once for one who came (after its welcome) or asked. The players to ask are
  kept in Slots; the list for the thread is made only when it goes (this runs many times a second) }
procedure InboxTick(E: TZSEngine; NowMs: Int64);
var
  L: TInboxNewsList;
  Ask: TInboxAsks;
  Slots: array[1..MAX_PLAYERS] of LongInt;
  k, S, n, Id: LongInt;
  Due: Boolean;
begin
  if Mirror.TakeInbox(L) then
    for k := 0 to High(L) do
      InboxApply(E, L[k], NowMs);
  for S := 1 to MAX_PLAYERS do
    if (E.Extra[S].InboxWaitMs > 0) and (NowMs - E.Extra[S].InboxWaitMs >= INBOX_WAIT_MS) then
    begin
      E.Extra[S].InboxWaitMs := 0;
      { 7.7.0 (G-18): what was read for another account of the slot is not the answer }
      if (E.Extra[S].InboxGen <> 0) and (E.Extra[S].InboxProfile <> InboxAccount(E, S)) then
        InboxForget(E, S);
      if E.Live[S].Active then
        InboxAnswer(E, S);
    end;
  if not E.Cfg.MessageNotices then
    Exit;
  Due := (InboxAskedMs = 0) or (NowMs - InboxAskedMs >= INBOX_EVERY_MS);
  n := 0;
  for S := 1 to MAX_PLAYERS do
  begin
    if not InboxPlayer(E, S) then
      Continue;
    { the notices come after the welcome (a spectator gets none: then at once); a command does not wait for it }
    if not E.Extra[S].Welcomed and (E.Live[S].Team <> TEAM_SPEC) and (E.Extra[S].InboxWaitMs = 0) then
      Continue;
    Id := E.DB.Profiles[E.Identity.ProfileIndex(S)]^.ID;
    { another account in the slot (a /login): what was read and told was the other one's }
    if (E.Extra[S].InboxGen <> 0) and (E.Extra[S].InboxProfile <> Id) then
      InboxForget(E, S);
    if E.Extra[S].InboxGen = 0 then
    begin
      Inc(InboxGenNext);
      if InboxGenNext = 0 then
        InboxGenNext := 1;
      E.Extra[S].InboxGen := InboxGenNext;
      E.Extra[S].InboxProfile := Id;
      Due := True;
    end;
    if E.Extra[S].InboxDue and (NowMs >= InboxHoldMs) then
      Due := True;
    Inc(n);
    Slots[n] := S;
  end;
  if not Due or (n = 0) then
    Exit;
  SetLength(Ask, n);
  for k := 0 to n - 1 do
  begin
    S := Slots[k + 1];
    Ask[k].Slot := S;
    Ask[k].Gen := E.Extra[S].InboxGen;
    { the profile of the slot now: InboxProfile was set to it above with the number }
    Ask[k].Profile := E.Extra[S].InboxProfile;
    E.Extra[S].InboxDue := False;
  end;
  InboxAskedMs := NowMs;
  Mirror.SubmitInbox(Ask, E.ConfigReloads);
end;

procedure InboxCommand(E: TZSEngine; Slot: LongInt);
begin
  if (Slot < 1) or (Slot > MAX_PLAYERS) then
    Exit;
  if not InboxOn(E) then
    SayLines(E, Slot, InboxOffLines(E.Cfg.WebsiteUrl), CLR_HINT)
  else if E.Identity.IsPending(Slot) then
    E.Say(Slot, 'Waiting for account identification. Try again in a moment.', CLR_HINT)
  else if not InboxPlayer(E, Slot) then
    E.Say(Slot, 'Log in first: /login <password>', CLR_WARN)
  else if (Mirror = nil) or (Owner <> E) then
    E.Say(Slot, InboxDownText, CLR_HINT)
  { read now (a message may have come a moment ago); while the answer to the last one is on its way, nothing more }
  else if E.Extra[Slot].InboxWaitMs = 0 then
  begin
    E.Extra[Slot].InboxWaitMs := MonoMs;
    E.Extra[Slot].InboxDue := True;
  end;
end;

{ 7.15.0 (CMD-ZS-19): the wait between two batches - the setting (5 s at least), longer after failures in a row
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
  { 7.6.0: the new messages of the website of the players (zs_inbox) }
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
