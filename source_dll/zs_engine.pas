unit zs_engine;

{ The statistics engine.

  The game thread never does stats work: the ZS_Ev_* exports copy an event into a queue and
  return, ZS_Action_Begin and ZS_Action_Next hand back console lines, HUD texts and other output,
  and the ZS_API_* readers take the state lock for a moment. Everything else has a thread of its own:

    engine       applies events under the state lock, runs timers (identity, daily balance, seasons,
                 HUD, journal flushes, snapshots, backups)
    IO           the files of the statistics and the logs (zs_store)
    service      password hashing, e-mail, HTTP (zs_service)
    MySQL        the copy for websites (zs_mysql), the exchange of Engine = mysql (zs_sqldb), the
                 publisher of Engine = mysql-primary (zs_primary)
    background   the demos of climb runs (zs_demo), the replay files read for !replay and the ghost
                 (zs_replay_reader), the maps folder (zs_maps)

  Event payloads (TZSEvent) are documented next to the exports in zs_main.pas. }

{$mode objfpc}{$H+}

interface

uses
  zs_fight, zs_fightlog, zs_primary, zs_eventqueue,
  SysUtils, Classes, Math, zs_types, zs_util, zs_config, zs_fields, zs_fileio, zs_store, zs_legacy,
  zs_db, zs_rank, zs_rating, zs_weapons, zs_live, zs_rules, zs_service, zs_identity, zs_balance, zs_maps, zs_geo,
  zs_climbrec, zs_climb, zs_climb_replay, zs_climb_live, zs_climb_show, zs_replay_reader, zs_climb_histogram, zs_tele;

const
  MF_SURVIVAL = 1;
  MF_REALISTIC = 2;
  MF_ADVANCE = 4;
  MF_FRIENDLYFIRE = 8;
  { the script started in the middle of the map (a /recompile): the match goes on }
  MF_RUNNING = 16;

  { text waiting for the game thread (console lines, big texts, broadcasts, server console lines):
    in all, and for one player; a player whose answers wait above SLOT_TEXT_WAIT lines gets a new
    command answered once they are on their way. What controls the game (kicks, moves, the map, the
    settings of the script) always goes in. }
  ACTION_LIMIT = 20000;
  SLOT_TEXT_LIMIT = 1000;
  SLOT_TEXT_WAIT = 300;
  PACE_STALE_LIMIT = 128;
  { What the game thread sends in one tick (ZS_Action_Begin). Soldat sends every console line as
    a reliable packet, and a burst to one player in one tick can hold the whole server up; a
    team move rebuilds the player on every client. The rest waits for the next tick, each
    player's output in its own order. }
  PACE_PLAYER_LINES = 4;     { console lines and big texts of one player }
  PACE_LINES = 24;           { of all players together }
  PACE_MOVES = 2;            { team moves and kicks }
  PACE_BROADCASTS = 2;       { lines to every player }
  PACE_WRITES = 4;           { lines to the server console }
  PACE_RAYS = 8;             { Map.RayCast questions }
  { After a stall Soldat runs the ticks it missed one right after the other; a tick that comes
    sooner than this after the last one sends nothing, so the output keeps to real time. }
  PACE_TICK_US = 8000;
  PACE_SERVER_TEXT = MAX_PLAYERS + 1;
  PACE_RAY_STREAM = MAX_PLAYERS + 2;
  PACE_STREAMS = MAX_PLAYERS + 3;
  HUD_EVENTS_MAX = 4;
  { errors.log takes this many lines of one place and kind of error a minute, then one line that
    says how many more there were }
  ERROR_LOG_LINES = 10;
  ERROR_KEYS_MAX = 32;
  { lines /zs_suspects keeps: the daily scan (NoteSuspect) and the kill series (LogSuspicious) }
  SUSPECTS_MAX = 200;
  SNAPSHOT_BUDGET = 400;
  SNAPSHOT_IO_HIGH_WATER = 8 * 1024 * 1024;

  { the tick counter of the server starts again at 0 after 2147483640 ticks (about 414 days): a tick
    this far behind the last one is the counter starting again }
  TICK_WRAP_GAP = 1000000000;

  { a map change this soon after a map vote started is the vote's result }
  VOTE_PASS_TICKS = 60 * TICKS_PER_SECOND;
  { who is still on the server this long into the next map stayed after the map }
  STAY_CHECK_TICKS = 120 * TICKS_PER_SECOND;
  { the seconds a player spends on a name go to the account this often (and at the leave and the
    shutdown), so a crash loses a few minutes of them at most }
  NAME_TIME_FLUSH_SECONDS = 300;

  SNAP_ROUTINE = 1;
  SNAP_BACKUP = 2;
  SNAP_PREOP = 3;
  SNAP_RESTORED = 4;
  SNAP_MANUAL = 5;

  OP_NONE = 0;
  OP_RESET_ALL_PLAYERS = 1;
  OP_RESET_ALL_MAPS = 2;
  OP_RESET_PLAYER = 3;
  OP_RESET_MAP = 4;
  OP_RESET_SERVER = 5;
  OP_REMOVE_OLDER = 6;
  OP_RESTORE = 7;
  OP_MERGE = 8;
  OP_UNREGISTER = 9;
  OP_SETPASS = 10;
  { /zs_fixpoints apply (zs_fixpoints): no /yes, only the backup before it }
  OP_FIXPOINTS = 11;
  { the website's tab "Server data" (zs_engine_webops.inc): the archived seasons - empty ones
    removed and all numbered from 1, one removed (and the rest numbered again), the running one ended }
  OP_SEASON_FIX = 12;
  OP_SEASON_DELETE = 13;
  OP_SEASON_END = 14;
  { [Climb] SAVE: the most saves a player keeps ([Climb] SaveSlots) }
  CLIMB_SAVE_MAX = 50;
  { what every command of the team balance answers on a climb server - [Climb] switches
    the balance off, whatever [Balance] Enabled and [Climb] CountCombatStats say; the admin commands put the
    [Balance] of their other answers before it }
  CLIMB_NO_BALANCE = 'No team balance on a climb server: nobody is moved to even out the teams.';

type
  TZSEngine = class;

  TEngineThread = class(TThread)
  private
    FEngine: TZSEngine;
  protected
    procedure Execute; override;
  public
    constructor Create(Engine: TZSEngine);
  end;

  TSlotExtra = record
    HudEvents: array of AnsiString;
    HudUntil: array of LongInt;   { per note: 0 = not on the HUD yet, else the tick it goes ([HUD] EventSeconds) }
    HudText: AnsiString;
    HudSentTick: LongInt;
    Welcomed: Boolean;
    { [Rights]: Steam has confirmed the player in this visit; the player was told of their commands }
    SteamSaid, StaffTold: Boolean;
    { the messages of the website (zs_inbox; zs_mysql: InboxTick, InboxCommand): the number the asks of
      this player carry, the profile they were for, the last answer of the mirror thread (its state, whether the
      member wants no notices, the unread ones, the newest one, who sent them (newest first, InboxPackNames) and how
      many, when it came: 0 = none yet), the newest message told, a command that waits for an answer (since then) and
      an ask due at once }
    InboxGen: LongWord;
    InboxProfile: LongInt;
    InboxState: LongInt;
    InboxQuiet: Boolean;
    InboxUnread, InboxSenders: LongInt;
    InboxNewest, InboxTold: Int64;
    InboxNames: AnsiString;
    InboxReadMs, InboxWaitMs: Int64;
    InboxDue: Boolean;
    CmdWindowMs: Int64;
    CmdCount: LongInt;
    HeavyUntilMs: Int64;
    SearchUntilMs: Int64;        { the next name searched in every account or page of such a list (zs_commands) }
    PlaySeconds: LongInt;
    SpecSeconds: LongInt;
    Kicked: Boolean;
    LastQuery: AnsiString;
    LastQueryKind: LongInt;
    Page: LongInt;
    Pages: LongInt;
    YesLockUntil: Double;
    JetTicks: LongInt;
    { !lastfight: the recent fight events and the last deaths (zs_fight, zs_engine_fight.inc) }
    Fight: TLfSlot;
    { the weapon + 1 picked in this life as primary (0) and secondary (1), 0 = none yet }
    Picked: array[0..1] of LongInt;
    { the reload of the weapon in hand (zs_engine_weapon_reload.inc) }
    RlOpen: Boolean;
    RlWeapon: LongInt;
    RlStart: LongInt;           { tick }
    RlExpected: LongInt;        { ticks a whole reload takes }
    RlEarly: Boolean;           { refilled before its time: the late "empty" may still come }
    RlEarlyUntil: LongInt;
    RlResumed: Boolean;         { went on after a weapon change: its length says nothing }
    RlSpas: Boolean;
    RlShellsNeeded: LongInt;
    RlShellsDone: LongInt;
    RlDeathTick: LongInt;       { the change that follows a death is the gun that falls }
    RlSaved: array[0..WSLOT_COUNT - 1] of LongInt;   { per mille + 1 of a reload left by a change }
    RlSavedTicks: array[0..WSLOT_COUNT - 1] of LongInt;   { the ticks it had run by then }
    { his way in counts for the map and the day (EvJoin), so his way out does (EvLeave) }
    JoinCounted: Boolean;
    { the visit (zs_engine_visits.inc): in the game before the script started, how far it got (VST_*), in a team since
      (0 = not), whether the past visits were looked through for him, and whether he is back after a map change }
    VisitOld: Boolean;
    Stage: LongInt;
    TeamSince: Int64;
    VisitLooked: Boolean;
    Refetched: Boolean;
    NotSavedTold: Boolean;      { an admin who heard that nothing is saved (TellNotSaved) }
  end;

  { a visit that ended (zs_engine_visits.inc): who it was (0, '' = not known), when he left, whether a map change was
    the likely reason, whether short-visits.log waits for his return, and whether he read why he dropped out }
  TPastVisit = record
    Account: LongInt;
    Hwid: AnsiString;
    Left: Int64;
    AtMapChange: Boolean;
    Short: Boolean;
    Told: Boolean;
  end;

  TPendingOp = record
    Kind: LongInt;
    AdminSlot: LongInt;
    AdminName: AnsiString;
    Arg: AnsiString;
    IntArg: LongInt;
    IntArg2: LongInt;
    Expires: Int64;        { MonoMs: the deadline of /yes (a clock that never jumps) }
    WaitingBackup: Boolean;
    { the row of zs_climb_decisions that asked for it (the website; 0 = an admin in the game): it
      hears "done:" or "failed:" at the end }
    WebId: Int64;
    { the backup made before it: the replays it removes go to the trash folder of that backup }
    BackupName: AnsiString;
    { the admins and the website were told how it ended (RunPendingOpGuarded) }
    Answered: Boolean;
  end;

  { an answer to a row of zs_climb_decisions that comes after its first one (WebAnswer) }
  TWebAnswer = record
    Id: Int64;
    Answer: AnsiString;
  end;
  TWebAnswers = array of TWebAnswer;

  TTeamTicks = array[TEAM_ALPHA..TEAM_DELTA] of LongInt;

  { an account that left the running match: every stay it left adds its time on each team here }
  TLeaver = record
    ProfileId: LongInt;
    TeamTicks: TTeamTicks;
  end;

  { a kill waiting for main.pas to say whether the line of the lethal shot was clear }
  TRayRequest = record
    Id: LongInt;           { 0 = free }
    ProfileId: LongInt;    { the killer }
    MapSerial: LongInt;    { an answer from another map describes other walls }
    X1, Y1, X2, Y2: LongInt;
  end;

  TMatchState = record
    Active: Boolean;
    MapIndex: LongInt;
    MapName: AnsiString;
    GameStyle: LongInt;
    ScoreLimit: LongInt;
    TimeLimit: LongInt;
    Survival: Boolean;
    Realistic: Boolean;
    Advance: Boolean;
    FriendlyFire: Boolean;
    StartTick: LongInt;
    StartTime: Double;
    Resumed: Boolean;           { the script started in the middle of it (MF_RUNNING) }
    TeamScore: array[1..4] of LongInt;
    ScoreTick: LongInt;         { tick of the last look at the team scores (EvTick): a point seen now came after it }
    ScoreKnown: Boolean;        { False in a match the script started in (MF_RUNNING) until EvTick read the scores }
    MaxDeficit: array[1..4] of LongInt;
    TimeLeft: LongInt;
    EndsAt: Int64;              { when the time of the map runs out (UnixNow), 0 = no limit, a pause or not known }
    FirstBlood: Boolean;
    RoundFirstBlood: Boolean;   { survival: the first kill of the running round was made }
    FirstDamage: Boolean;
    LastStandGiven: array[0..4] of Boolean;
    ClutchSlot: LongInt;
    ClutchProfile: LongInt;   { account of ClutchSlot: a new player in that slot gets nothing }
    RoundOver: Boolean;
    { free-for-all survival: the humans who spawned in the running round (RoundCheck); a round
      decided in RoundTick is settled with the first event of a later tick (RoundSettle) }
    RoundIn: array[1..MAX_PLAYERS] of Boolean;
    RoundJoinTick: array[1..MAX_PLAYERS] of LongInt;   { the tick somebody came into it }
    RoundPending: Boolean;
    RoundTick: LongInt;
    { how survival rounds end (zs_engine_matrix.inc): the tick of the last capture, and whether a
      team round runs (two teams were seen standing since the last round ended) }
    CaptureTick: LongInt;
    RoundLive: Boolean;
    { the flags of Alpha (1) and Bravo (2), whoever moves them (bots too): whether each stood in its
      base at the last report of main.pas (FLAG_INBASE), the slot carrying it (0 = nobody), and the
      game tick it left its base - 0 while it is home (in its base, nobody carrying it), FLAG_OUT_UNKNOWN
      while nobody knows since when (the script started in the middle of a map). A capture takes the
      time of the flag it brought, so a flag picked up near the capper's base keeps the time of the
      whole way. }
    FlagInBase: array[TEAM_ALPHA..TEAM_BRAVO] of Boolean;
    FlagCarrier: array[TEAM_ALPHA..TEAM_BRAVO] of LongInt;
    FlagOutTick: array[TEAM_ALPHA..TEAM_BRAVO] of LongInt;
    Leavers: array of TLeaver;
    HumansMax: LongInt;
    LastVoteMap: AnsiString;    { the last map vote started during this match }
    LastVoteTick: LongInt;
    TotalSeconds: LongInt;      { length of the match: time left plus time played, 0 without a time limit }
  end;

  TBalTeamNos = array[0..BAL_MAX_TEAMS - 1] of LongInt;

  { team balance: what the balance knows about a player slot }
  TBalSlot = record
    Form: Double;              { how the player does on this map, on the MMR scale }
    FormSince: LongInt;        { tick the player started on this map }
    TeamSince: LongInt;        { tick of the last team change }
    LastTeam: LongInt;         { the last team (1-4) the player played for }
    ImmuneUntil: LongInt;      { not chosen again before this tick }
    LockTeam: LongInt;         { team the player may not go back to before LockUntil }
    LockUntil: LongInt;
    Excluded: Boolean;         { /balexclude }
    ReviewUntil: LongInt;      { the join is looked at again once the account is known }
    Reviewed: Boolean;
    Recalled: Boolean;         { what the rejoin memory keeps of the account is back }
    ReturnTeam: LongInt;       { the team the account played for before it left, 0 = none }
    MoveKind: LongInt;         { BK_* of the move main.pas is carrying out, 0 = none }
    MoveTeam: LongInt;
    MoveFrom: LongInt;
    MoveSent: LongInt;
    MoveFav: LongInt;          { the stronger team before the move }
    MoveBefore: Double;        { its chance before }
    MoveAfter: Double;         { imbalance expected after }
    MoveBy: LongInt;           { admin slot of /move, /swap, /mix; 0 = console }
    MoveHelped: Boolean;       { a !switch that evened the match }
    SwitchUntil: LongInt;      { the next !switch of the player not before this tick (BAL_SWITCH_GAP) }
    WaitTeam: LongInt;         { survival: an admin's move that waits for this player's death, 0 = none }
    WaitBy: LongInt;
    JoinNote: AnsiString;
  end;

  { players who leave are remembered, so leaving and rejoining changes nothing }
  TBalMemory = record
    ProfileId: LongInt;
    Expires: Double;
    Team: LongInt;
    LockTeam: LongInt;
    LockUntil: Double;
    ImmuneUntil: Double;
    Form: Double;
    FormSince: LongInt;
    MapSerial: LongInt;
  end;

  { a move or swap the balance decided and carries out at the players' next deaths }
  TBalPending = record
    Active: Boolean;
    Count: LongInt;
    Slot: array[0..1] of LongInt;
    JoinTick: array[0..1] of LongInt;
    Team: array[0..1] of LongInt;
    Done: array[0..1] of Boolean;
    Created: LongInt;
    Deadline: LongInt;
    FavTeam: LongInt;
    Before: Double;
    After: Double;
    CountFix: Boolean;
  end;

  { a join placed by the game thread that the engine has not seen happen yet }
  TBalExpected = record
    Id: LongInt;
    Slot: LongInt;
    Team: LongInt;
    Power: Double;
    Tick: LongInt;
    Requested: LongInt;
    Note: Boolean;
  end;
  TBalExpectedArray = array of TBalExpected;

  TBalSnapPlayer = record
    Active: Boolean;
    Team: LongInt;
    Power: Double;
    Counts: Boolean;
    Human: Boolean;
    LockTeam: LongInt;
    Locked: Boolean;
  end;

  { what the game thread reads to place a joining player without waiting for the engine }
  TBalSnapshot = record
    Valid: Boolean;
    Assign: Boolean;
    TeamCount: LongInt;
    TeamNo: TBalTeamNos;
    Params: TBalParams;
    Tolerance: Double;
    MaxSpread: LongInt;
    MinPlayers: LongInt;
    Players: array[1..MAX_PLAYERS] of TBalSnapPlayer;
    Expected: TBalExpectedArray;
    SeenId: LongInt;
  end;

  TBalState = record
    Paused: Boolean;
    Slots: array[1..MAX_PLAYERS] of TBalSlot;
    Memory: array of TBalMemory;
    Pending: TBalPending;
    Expected: TBalExpectedArray;
    SeenId: LongInt;
    ChanceSince: LongInt;      { a team above the threshold since this tick, 0 = no }
    CountSince: LongInt;       { numbers too far apart since this tick, 0 = no }
    LastMoveTick: LongInt;
    LastCheckTick: LongInt;
    MovesThisMap: LongInt;
    RequestUntil: LongInt;     { a volunteer is asked for until this tick }
    RequestFrom: LongInt;
    RequestTo: LongInt;
    RequestDone: Boolean;
    MapStartTick: LongInt;
    Median: Double;
    BotStrength: Double;
    RefPoints: array of Double;
    RefTick: LongInt;
    RefDone: Boolean;
    PredSum: Double;
    PredCount: LongInt;
    PredTick: LongInt;
    Log: array[0..9] of AnsiString;
    LogNext: LongInt;
    History: TBalRecordArray;
    HistoryCount: LongInt;
    HistoryNext: LongInt;
    FitSize, FitDouble, FitBrier: Double;
    FitCount: LongInt;
    SinceFit: LongInt;          { matches recorded since the last fit }
    NoChangeNoted: Boolean;
    Dirty: Boolean;
  end;

  { [Climb] (zs_engine_climb.inc): the run of a slot }
  TClimbRun = record
    Running: Boolean;
    StartTick: LongInt;         { the tick the time counts from; a /pause moves it on (ShiftTicks) }
    MapSerial: LongInt;
    Mode: LongInt;              { the mode of the run that goes on: CLIMB_PURE, CLIMB_SAVE }
    Chosen: LongInt;            { the mode the player climbs in (!mode) }
    Paused: Boolean;            { the game was paused during the run }
    HudShown: LongInt;          { the seconds (or tenths) of the run last on the HUD }
    RawStart: LongInt;          { the same as the server counts its ticks (the tape) }
    SavesMade: LongInt;         { SAVE: the saves made in the run }
    { SAVE: the places saved in this run, the newest last, and how often the player went back }
    SaveX, SaveY: array[0..CLIMB_SAVE_MAX - 1] of Single;
    SaveCount: LongInt;
    Loads: LongInt;
    { the checkpoints: the next one the run has to pass, and the ticks to each passed one }
    NextCp: LongInt;
    CheckpointRoute: LongWord;
    { the time of the last finish, shown until the next run starts (0 after a reset) }
    LastTicks: LongInt;
    Splits: array[0..CLIMB_CP_MAX - 1] of LongInt;
    { the player heard how a run goes ([Climb] SpawnHint): once a visit }
    Hinted: Boolean;
    { where the run started, and whether it is an attempt of the map already (ClimbTryAttempt) }
    StartX, StartY: Single;
    Counted: Boolean;
    TeleSet: LongInt;           { the set of the map when the run started, 0 = none (TeleRunFill) }
  end;

  { the tele events of a player's run (zs_engine_tele.inc) - apart from TClimbRun, which CL_RESUME copies as bytes;
    they go with it as text (TeleRunText) }
  TTeleRun = record
    Ev: TTeleEventArray;
    Teles, Pads, RawStart, Serial: LongInt;
  end;
  { what became of the events: tunnels or pads, since the start, of a map, of a day }
  TTeleCount = record
    Events, Confirmed, ConfirmSum, ConfirmMax, Rollbacks, Retries, Unconfirmed, Aborted: LongInt;
  end;
  TTeleDay = record
    Day: AnsiString;
    Count: array[0..1] of TTeleCount;
  end;

  { [Climb] AttemptsPerMinute: the attempts a player may still have counted - tokens, one back
    every 60 / AttemptsPerMinute seconds of the game - kept by account (a guest by his slot: -slot) }
  TClimbAttemptBucket = record
    Key: LongInt;
    Tokens: Double;
    Tick: LongInt;
  end;

  { [Climb] coop maps: one carrier of the flag, from his grab to his drop, throw or capture }
  TCoopLink = record
    Slot, AccountId, GrabTick, EndTick: LongInt;
    Name: AnsiString;
    GX, GY, EX, EY: Single;
    Ended, Thrown, Passed, Capped: Boolean;
  end;

  TCoopChain = record
    Active, Held, Thrown: Boolean;
    Paused: Boolean;   { the game was paused during the run (CRF_PAUSED, as a solo run) }
    StartTick, LastTick, DropTick, DropSlot, Count, MapSerial, Ended, LastTicks: LongInt;
    Route: LongWord;
    Links: array of TCoopLink;
  end;

  { [Climb]: what the times of an account are worth (worked out from the boards, kept in memory) }
  TClimbAccount = record
    Pure, Save, Coop: Double;   { points of the PURE and the SAVE times, and the parts of coop runs }
    Maps, Records, Top3: LongInt;   { PURE: maps finished, records held, places 1-3 }
    SaveRecords, CoopRecords: LongInt;   { the records of the SAVE and the COOP boards (their rankings' order) }
  end;

  { [MapVote] ListCommands: a public map list of the website (zs_web_lists), read by the
    mirror thread for !lists, !list and !randomlist: its number, the pins of the others, the title
    and the author (in the codepage of the server) and the maps in the order they were added }
  TWebMapList = record
    Id, Pins: LongInt;
    Title, Author: AnsiString;
    Maps: TStringArray;
  end;
  TWebMapLists = array of TWebMapList;

  { the players on the teams when a map ended, looked at again a while into the next map }
  TStayCheck = record
    MapIndex: LongInt;          { -1 = nothing to check }
    EndTick: LongInt;
    Humans: LongInt;
    Present: array[1..MAX_PLAYERS] of Boolean;
  end;

  { the counters of /zs_perf once a second }
  TPerfSample = record
    Ms, Events, Micros: Int64;
    Dropped: LongInt;
    Deferred: LongWord;
  end;

  { a command typed on the website (zs_engine_webcmd.inc) while it runs: its lines are collected here }
  TWebAsk = record
    Running: Boolean;
    Thread: TThreadID;             { only the lines this thread says belong to it }
    Admin: Boolean;
    Moderator: Boolean;            { an admin's command of a moderator of the website }
    Name: AnsiString;              { who: for audit.log }
    Viewer: LongInt;               { the account of the one who asks: its index, -1 = none }
    State: TSlotExtra;             { their last list, for /zs_next }
    Listed: Boolean;               { this command showed a list }
    Lines: array of record
      Text: AnsiString;
      Color: LongInt;
    end;
    Cut: Boolean;                  { there were more lines than an answer has }
    Who: array of LongInt;         { the ids of the accounts the command named }
  end;
  { [Rights] (zs_engine_staff.inc): somebody with commands of the admins by their SteamID }
  TStaffRow = record
    Steam: AnsiString;             { as NormalizeSteam gives it }
    Admin: Boolean;                { the role: admin, else moderator }
    Words: AnsiString;             { the commands without ! and /, ' kick say '; ' * ' = see STAFF_NAMED }
  end;
  TStaffRows = array of TStaffRow;
  { the last list of somebody on the website }
  TWebPerson = record
    Key: AnsiString;
    Used: Int64;
    Query: AnsiString;
    Kind, Page, Pages: LongInt;
  end;

  TZSEngine = class(TIdentityHost)
  private
    FThread: TEngineThread;
    FEvents: TEventQueue;
    FInputClosed: LongInt;
    FEventsDropped: LongInt;
    FEventsShed: LongInt;      { dropped because the queue was over EVENTS_SOFT_LIMIT / EVENTS_HARD_LIMIT }
    FShedReported: LongInt;    { the part of FEventsShed the console has already heard of }
    FActionLock: TRTLCriticalSection;
    FActions: TZSActionArray;
    FActionCount: LongInt;
    FPendingActions: LongInt;
    { One-based links into FActions. Each stream preserves insertion order. }
    FStreamHead, FStreamTail: array[0..PACE_STREAMS] of LongInt;
    FDeferredOutputPolls: LongWord;
    FInputSession, FEngineSession: array[1..MAX_PLAYERS] of LongInt;
    FSlotText: array[0..MAX_PLAYERS] of LongInt;   { console lines and big texts waiting for each player }
    { what PopAction may still hand out in this tick; BeginActions opens the tick }
    FPaceOn: Boolean;
    FPaceStaleLeft: LongInt;
    FPaceLines: LongInt;
    FPaceMoves: LongInt;
    FPaceBroadcasts: LongInt;
    FPaceWrites: LongInt;
    FPaceRays: LongInt;
    FPaceLastUs: Int64;
    FPaceSlotLines: array[0..PACE_STREAMS] of LongInt;
    FPaceHeld: array[0..PACE_STREAMS] of Boolean;
    FLibraryPath: AnsiString;
    FStopping: Boolean;
    FReady: Boolean;
    FReadOnly: Boolean;
    FLastFlushMs: Int64;
    FRotationRequest: AnsiString;
    FRotationRetry: Int64;
    FRotationTries: LongInt;          { loads of mapslist.txt for FRotationRequest }
    FRotationGaveUp: AnsiString;      { a request whose list never matched the file }
    FLastSharedFlushMs: Int64;
    FLastSnapshotMs: Int64;
    FSnapshotAgeMs: Int64;          { how old the snapshot read at the start was (its header's date) }
    FBackupStamp: AnsiString;       { the second of the last backup name, and how many got it }
    FBackupSeq: LongInt;
    FLastSecondMs: Int64;
    FLastInfoMs: Int64;
    FSnapTag: LongInt;
    FSnapBackupPath: AnsiString;
    FSnapRetryMs: Int64;
    FErrorWindowMs: Int64;
    FErrorCount: LongInt;
    { errors.log in the running minute: the lines of each place and kind of error (ReportError) }
    FErrorKeys: array of AnsiString;
    FErrorKeyCounts: array of LongInt;
    FPeakSince: Double;
    FYesLockUntil: Int64;  { MonoMs }
    FProcessed: LongInt;
    FBackupInFlight: Boolean;
    { the website (zs_engine_webops.inc) - the row ClimbWebDecision answers now, the answers that
      come later, the row waiting for its manual backup, the list of the backups for the copy, when it
      was asked for and the day the backups last expired }
    FWebDecisionId: Int64;
    FWebAnswers: TWebAnswers;
    FBackupWebId: Int64;
    { a restore of local files answers the website once its snapshot is on the disk (PollResults) }
    FRestoreWebId: Int64;
    FRestoreWhat: AnsiString;
    FRestoreSaving: Boolean;
    FRestoreUnsaved: Boolean;  { its snapshot failed: written again once a minute until it is on the disk }
    FDiskBehind: Boolean;      { a journal write failed: the files lack changes until the next whole snapshot }
    FBackupsJson: AnsiString;
    FBackupsListedMs: Int64;
    FExpireDay: LongInt;
    { the tab "Game settings" - the keys of settings.ini for the copy (zs_server.settings), the time
      and size of the file they were built of and when, the hash of the file the game loaded last }
    FSettingsJson: AnsiString;
    FSettingsStamp: AnsiString;
    FSettingsBuiltMs: Int64;
    FSettingsLoadedHash: AnsiString;
    FLoadFailed: Boolean;           { the stored database could not be read }
    FLoadAborted: Boolean;          { the shutdown came during the load: nothing of it is written or sent }
    FLibraryNoted: Boolean;
    FLoadInfo: TStoreLoadInfo;      { what the load saw: a restored backup goes on above its numbers }
    FToken: LongInt;
    FTokenClaimed: Boolean;
    FRays: array[0..63] of TRayRequest;
    FRayNext: LongInt;
    FRayId: LongInt;
    FMapSerial: LongInt;
    FPausedSince: LongInt;          { /pause: the tick of the first second seen paused, 0 = the game runs }
    FStay: TStayCheck;
    FIntegritySent: Boolean;
    FBalLock: TRTLCriticalSection;
    { Who must watch (Identity.MustWatch), kept for the game's thread, which asks before anybody enters a team
      (TeamJoinAdvice) and notes the team such a player picked, plus one (WatchersPass takes it) }
    FHeld, FTeamAsk: array[1..MAX_PLAYERS] of LongInt;
    { the team such a player wants to play in, plus one; 0 = they came to watch }
    FWantTeam: array[1..MAX_PLAYERS] of LongInt;
    { they may play again while the move to the spectators is still on its way: until this tick the way back follows it }
    FBackTick: array[1..MAX_PLAYERS] of LongInt;
    FBalPublished: TBalSnapshot;   { worker publication, protected by FBalLock }
    FBalSnap: TBalSnapshot;        { last snapshot acquired by the game thread }
    FJoinReqs: TBalExpectedArray;
    FJoinReqId: LongInt;
    FLoadMs: Int64;                 { how long loading the data took (the notice of a /recompile) }
    FScriptKept: Boolean;           { main.pas was loaded again while the library kept running }
    { [Bridges]: the map's walls for the rays, and what the game thread said it reads }
    FGeo: TGeoMap;
    FGeoResult: LongInt;            { what loading the map file gave (polygons, or GEO_*) }
    FBrHook: Boolean;               { every bullet comes from the hook: the ammunition counts no shots }
    FBrMem: Boolean;                { the soldiers are read from memory: the bots' lives are known }
    FClimbBlind: LongInt;           { the seconds climbers played without it, up to 10 (ClimbSecond) }
    FBrState: LongInt;              { the hooks and the reading as last told (bits 1, 2, 4), -1 = not yet }
    { the zones of the skeleton compared with the zones the damage tells (weapons whose three
      modifiers differ): the same, different (/zs_perf) }
    FZoneSame: Int64;
    FZoneDiff: Int64;
    FGeoRays: Int64;                { Cover rays the engine cast itself }
    { the accounts and points of the players online before an admin operation or a new season
      changed them (NoteSessionPoints, KeepSessionPoints) }
    FPointsId: array[1..MAX_PLAYERS] of LongInt;
    FPointsBefore: array[1..MAX_PLAYERS] of LongInt;
    { [Climb] (zs_engine_climb.inc): the runs, the map change a finish asked for (0 = none), whether
      main.pas has the settings, and the board of the map that runs while nothing changes }
    FClimb: array[1..MAX_PLAYERS] of TClimbRun;
    FAttemptBuckets: array of TClimbAttemptBucket;
    FReviewPolicy: AnsiString;
    FProtectionTicks: LongInt;
    FWebFrames: array[1..MAX_PLAYERS] of AnsiString;
    FPrimary: TPrimaryStore;
    FPrimaryError: AnsiString;
    FWebWeapons, FWebShots: array[1..MAX_PLAYERS] of AnsiString;
    FWebColors: array[1..MAX_PLAYERS] of AnsiString;
    FWebFrameAt: array[1..MAX_PLAYERS] of Int64;
    FWebObjects: array[0..9] of AnsiString;
    { [MySQL] WebLiveChat: the last public chat lines as JSON objects, oldest first, when each was written (UnixNow),
      and the number of the next one (the website shows a line once by its number) }
    FWebChat: array of record Line: AnsiString; At: Int64; end;
    FWebChatSeq: Int64;
    { [MySQL] WebCommands: the last lists of the visitors, webcmd.json as it was written last ('-' = there is none), when
      the files are looked for again }
    FWebPeople: array of TWebPerson;
    { [Rights]: the people of settings.ini, and what the players of the slots may use now; the game thread reads the
      second one (StaffMay) }
    FStaffFile: TStaffRows;
    FStaffLock: TRTLCriticalSection;
    FStaffSlots: array[1..MAX_PLAYERS] of record
      Words: AnsiString;
      Admin: Boolean;
    end;
    FWebList: AnsiString;
    FWebCmdNext, FWebListNext: Int64;
    FPlaces: LongInt;                  { Game.MaxPlayers, 0 = not known yet }
    FClimbAdvanceTick, FClimbMapTick: LongInt;
    { who may take that map change back with R: the only player, 0 = nobody }
    FClimbStaySlot: LongInt;
    { zs_engine_visits.inc: the clock of the visits and GameTick at its last look, the last map change (0 = none), the
      tick the script started in, the visits that ended, the day short-visits.log was cut last and whether it failed,
      the webhook's event "players": sent for the players of now, and when }
    FVisitClock: Int64;
    FVisitTick: LongInt;
    FMapChangeAt: Int64;
    FScriptTick: LongInt;
    FPast: array of TPastVisit;
    FVisitDay: LongInt;
    { the day ClimbReplaysTrim looked at the replays last }
    FReplayDay: LongInt;
    FVisitLogBad: Boolean;
    FPlayersTold: Boolean;
    FPlayersAt: Int64;
    FClimbSent: Boolean;
    FClimbBoards: array[0..CLIMB_MODES - 1] of TIntArray;
    FClimbBoardVers: array[0..CLIMB_MODES - 1] of LongWord;
    FClimbBoardMaps: array[0..CLIMB_MODES - 1] of AnsiString;
    { when GameTick last moved on (MonoMs): the HUD counts the ticks since then (ClimbEstTick) }
    FTickMs: Int64;
    { [Climb] ReplayPath, resolved }
    FClimbReplayDir: AnsiString;
    { [Climb] RunDemoPath, resolved }
    FClimbRunDemoDir: AnsiString;
    { [Climb]: the points of every account by its number, worked out once after the load }
    FClimbAcc: array of TClimbAccount;
    { [Climb] AutoTier: the tier the points of each map (by its index) were worked out with, and the map whose
      attempts may have moved it (checked once a second) }
    FClimbTierScored: TIntArray;
    FClimbTierMap: AnsiString;
    FSeasonCacheId: LongInt;
    FSeasonRevision: QWord;
    FSeasonBoard: TClimbSeasonEntries;
    { !topday, !topweek, !topmonth: the boards worked out lately, by the start of the period, the revision of the runs
      and FClimbScoreGen (raised where the points change without a run: tiers, ranked maps, seasons), a minute at most }
    FBoardCache: array[0..2] of TClimbBoardCache;
    FBoardNext: LongInt;
    { !topdayby, !topweekby, !topmonthby, !topseasonby: the same boards with the runs, the records and the time }
    FTotalsCache: array[0..3] of TClimbTotalsCache;
    FTotalsNext: LongInt;
    FClimbScoreGen: LongWord;
    FSeasonBest: TIntArray;
    FClimbScored: Boolean;
    { the checkpoints of the map that runs }
    FClimbZoneN: LongInt;
    FCheckpointRoute: LongWord;
    FCheckpointZones: AnsiString;
    FClimbZoneX, FClimbZoneY, FClimbZoneR: array[0..CLIMB_CP_MAX - 1] of LongInt;
    { !race, !trail (RACE_WR, RACE_PB, 0 = off), the dots of a trail shown and when they were sent }
    FRaceKind, FTrailKind: array[1..MAX_PLAYERS] of LongInt;
    { the paths from the replays: the record of the map that runs (its frames for the ghost, the run
      they are of), the best of every slot }
    FRaceWr, FTrailCachePath, FTrailCacheDots: TRacePath;
    FTrailCacheSpacing: LongInt;
    FWrFrames: TTapeFrameArray;
    FWrRun: LongInt;
    FReplayReader: TReplayReader;
    FReadBusy, FReadWanted: Boolean;
    FReadEpoch, FReadWr: LongInt;
    FReadPb: array[1..MAX_PLAYERS] of LongInt;
    FReadViewer: record
      Slot, Run, Mode, Kind, Serial: LongInt;
    end;
    { the flag the ghost could take, lying where a climber dropped it (until the tick it goes back) }
    FLooseOn: array[TEAM_ALPHA..TEAM_BRAVO] of Boolean;
    FLooseX, FLooseY: array[TEAM_ALPHA..TEAM_BRAVO] of Single;
    FLooseUntil: array[TEAM_ALPHA..TEAM_BRAVO] of LongInt;
    { the places the bots stay away from as ClimbGhostGuards sent them (until a tick, 0 = always) }
    FGuardX, FGuardY: array[0..2] of Single;
    FGuardUntil: array[0..2] of LongInt;
    FGuardCount: LongInt;
    { the HUD lines published to the game thread (what was sent, by slot), the last refresh of all }
    FClimbHudKey: array[1..MAX_PLAYERS] of AnsiString;
    FClimbHudMs: Int64;
    FRacePb: array[1..MAX_PLAYERS] of TRacePath;
    { the ghost: wanted (/climb_ghost, [Climb] Ghost), shown, and the run it runs; the seconds its bot is missing or
      there, how often in a row it was asked to join again }
    FGhostOn, FGhostShown: Boolean;
    FGhostRun: LongInt;
    FGhostGone, FGhostStood, FGhostTries: LongInt;
    { the replay bot (!replay, !ghost): the player it runs for (0 = none), the run, how (REPLAY_*), when it
      goes by itself (GameTick), whether the bot is in the game; the frames of the last run read (a cache) }
    FRpCountPending: Boolean;
    FRpSlot, FRpRun, FRpMode, FRpKind, FRpIdleLeft, FRpJoinLeft, FRpRequest, FRpBotSlot: LongInt;
    FRpLastStart: LongInt;
    FRpLastX, FRpLastY: Single;
    FRpShown, FRpPaused: Boolean;
    FRpCacheRun: LongInt;
    FRpCache: TTapeFrameArray;
    { [Climb] for the website: the maps whose times changed since the MySQL copy last looked, the
      geometry of the map that runs (sent once), the maps whose geometry file was written }
    FClimbDirty: TStringList;
    FClimbRankedLater: Boolean;   { ClimbRankedLater asked for a recount (ClimbRankedFlush) }
    FClimbGeoName, FClimbGeoHash, FClimbGeoJson: AnsiString;
    { the tele sets (data/climb-teles.txt), the set of the map that runs and its state ('' none, on, off,
      stale), the events of the runs, /showtele, the counters, the payload of the website's decision }
    FTeleStore: TTeleStore;
    FTeleLoaded, FTeleRebuild: Boolean;
    FTeleSet: TTeleSet;
    FTeleState, FTeleMap, FTeleLayerWhy: AnsiString;
    FTeleRun: array[1..MAX_PLAYERS] of TTeleRun;
    FTeleShown: array[1..MAX_PLAYERS] of LongInt;
    FTeleShowEnd: array[1..MAX_PLAYERS] of LongInt;
    FTeleCmdMs: array[1..MAX_PLAYERS] of Int64;
    FTeleCount, FTeleMapCount: array[0..1] of TTeleCount;
    FTeleDays: array of TTeleDay;
    FTeleSince: TDateTime;
    FWebDecisionPayload: AnsiString;
    FClimbGeoTaken: Boolean;
    FMassFlagWarned: Boolean;     { [Climb]: the console heard about server.ini AntiMassFlag }
    FClimbGeoFiles: TStringList;
    { the runs deleted since the MySQL copy last looked (their rows go at once) }
    FClimbGoneRuns: TIntArray;
    { [Climb] coop maps: the chain of the flag since its first grab (the team's time starts with the
      run of the first carrier), whether the flag is carried now, the last drop or throw, the last
      coop run of this server (!coop) }
    FCoop: array[TEAM_ALPHA..TEAM_DELTA] of TCoopChain;
    FCoopLastRun: LongInt;
    { LinkServerDemos: the demo of the map that runs (found once it is needed), the tick and the time
      the map started, the last look into the demos folder and the last clean-up }
    FDemoFile: AnsiString;
    FDemoMaybe: AnsiString;   { a demo written lately but begun before the map: used until a sure one is found }
    FDemoMapTick: LongInt;
    FDemoMapTime: TDateTime;
    FDemoLookMs, FDemoCleanMs: Int64;
    { DeleteDemosWithoutRuns: the demos of the server seen from their start, with the captures made
      in each (<DataPath>climb/demo_caps.txt, a line "<demo><TAB><captures>"): only a demo seen whole
      without a capture is deleted, a demo never seen stays; the captures of the map that runs (made
      before its demo was found count as well) }
    FDemoCaps: TStringList;
    FDemoMapCaps: LongInt;
    { the website's map votes (MapRatingsSet): lower-case names, sorted; the object is
      mean-in-tenths shl 16 or the number of votes }
    FMapRatings: TStringList;
    { the map of the day and of the week (ClimbDayMap; True = the week's), the first day it is of, and when it was
      looked for in vain (MonoMs) }
    FDayMap: array[Boolean] of AnsiString;
    FDayMapDay: array[Boolean] of LongInt;
    FDayMapTried: array[Boolean] of Int64;
    procedure Run;
    function RunQueued: LongInt;
    function GetEventsQueued: LongInt;
    procedure LoadData;
    procedure NoteNotSaved;
    procedure TellNotSaved;
    function StopLoading: Boolean;
    procedure ReportShedEvents;
    procedure KeepBadFiles(const Info: TStoreLoadInfo);
    procedure ArchiveDamagedFiles(const Backup: AnsiString);
    procedure SkipNumbers(var S: TServerRecords);
    function AutoRestoreBackup: Boolean;
    function ApiTryLock: Boolean;
    function ApiTrySlotLock(Slot: LongInt): Boolean;
    function MigrateLegacy(var St: TStoreState): Boolean;
    procedure ApplyConfig;
    procedure ProcessEvent(var E: TZSEvent);
    procedure Timers;
    procedure WallSecond;
    procedure PersistenceTimers(NowMs: Int64);
    procedure PollResults;
    procedure SnapshotFailed(Tag: LongInt; const Why: AnsiString);
    procedure SaveBehind;
    procedure FinishShutdown;
    function EmitAction(const A: TZSAction): Boolean;
    function TryOutputPoll: Boolean;
    procedure LinkAction(Index: LongInt);
    function PaceStream(const A: TZSAction): LongInt;
    function PaceAllows(const A: TZSAction; Stream: LongInt): Boolean;
    procedure ReportError(const Where: AnsiString; E: Exception);
    procedure ReportErrorDetail(const Where, Kind, Detail: AnsiString);
    procedure ErrorSummary;
    function CheckDuplicate(S: LongInt; const What, Mode: AnsiString; Kind: LongInt; const Value: AnsiString): Boolean;
    procedure NoteSuspect(const Text: AnsiString; Notify: Boolean = True);
    procedure ScanForSuspects;
    procedure LoadSuspects;

    { events: zs_engine_events.inc }
    procedure EvJoin(var E: TZSEvent);
    procedure EvLeave(var E: TZSEvent);
    procedure EvTeam(var E: TZSEvent);
    procedure EvSteamAuth(var E: TZSEvent);
    procedure EvAdmin(var E: TZSEvent);
    procedure EvSpawn(var E: TZSEvent);
    procedure EvShot(var E: TZSEvent);
    procedure EvGrenade(var E: TZSEvent);
    procedure EvKnifeThrow(var E: TZSEvent);
    procedure EvWeapon(var E: TZSEvent);
    procedure EvKit(var E: TZSEvent);
    procedure EvHeal(var E: TZSEvent);
    procedure EvSample(var E: TZSEvent);
    procedure EvVote(var E: TZSEvent);
    procedure CountShots(Slot, Weapon, Count: LongInt; Bullets: Boolean = False);
    { [Bridges]: zs_engine_events.inc }
    procedure EvBullet(var E: TZSEvent);
    procedure EvLife(var E: TZSEvent);
    procedure EvBridge(var E: TZSEvent);
    procedure GeoLoad(const MapName: AnsiString);
    function GeoRay(X1, Y1, X2, Y2: Single; Team: LongInt): LongInt;
    procedure NotePick(S, Which, Weapon: LongInt);

    { reloads: zs_engine_weapon_reload.inc }
    function ReloadMille(S, Tick: LongInt): LongInt;
    function ReloadStats(S, Weapon: LongInt; out Idx: LongInt): PWeaponStats;
    procedure ReloadOpen(S, Weapon, Tick: LongInt; Manual: Boolean; RoundsLeft: LongInt);
    procedure ReloadOpenSpas(S, Tick, Shells: LongInt);
    procedure ReloadClose(S, How, Tick: LongInt);
    procedure ReloadDropSaved(S, WS: LongInt);
    procedure ReloadForget(S: LongInt);
    procedure ReloadForgetAll;
    procedure ReloadDeadlines(Tick: LongInt);
    procedure EvAmmo(var E: TZSEvent);
    procedure ReloadOnWeapon(S, OldW, NewW, NewAmmo, Tick: LongInt);
    procedure ReloadOnDeath(S, Tick: LongInt; Blame: Boolean);
    procedure LoadWeaponsForMode;
    procedure EvRealistic(var E: TZSEvent);
    procedure NoteLoadWeapons(const W: TStringArray);

    { combat: zs_engine_combat.inc }
    procedure EvKill(var E: TZSEvent);
    procedure EvDamage(var E: TZSEvent);
    procedure EvFlag(var E: TZSEvent);
    procedure FlagReport(Mask: LongInt);
    procedure FlagFollow(S, Kind, FlagTeam, Info: LongInt);
    function FlagCaptureTicks(FlagTeam: LongInt): LongInt;
    procedure KillSelf(Slot: LongInt);
    procedure KillTeammate(K, V: LongInt; Flags: LongInt);
    procedure KillEnemy(var E: TZSEvent);
    procedure CountHurt(S, V, Weapon: LongInt; IsSelf, Friendly: Boolean; SIdx, VIdx: LongInt);
    procedure UpdateNemesis(var List: TNemesisArray; TargetId: LongInt);
    procedure HeatAdd(MapIndex: LongInt; X, Y: Single; IsKill: Boolean);
    procedure CheckLastStand(Victim: LongInt);
    procedure LogSuspicious(K, V: LongInt);
    procedure AfterProfileChange(Index: LongInt);
    { the achievements of the accounts of a run after a decision about it (zs_engine_climb_runs.inc) }
    procedure ClimbRunAchievements(CR: PClimbRunRec);
    procedure ClimbRecheckRecords(CR: PClimbRunRec);
    procedure ClimbTakeBack(Account, Ach: LongInt; const Why: AnsiString);
    { the first finish of the map after a decision about a run of it }
    procedure ClimbRecheckFirst(CR: PClimbRunRec);
    procedure ClimbRepairFirsts;
    function ClimbHasTime(Account: LongInt; const MapName: AnsiString): Boolean;
    procedure ClimbSetFirst(M: LongInt; CR: PClimbRunRec);
    procedure ClimbTellRunners(CR: PClimbRunRec; const What: AnsiString; Color: LongInt; const Reason: AnsiString = '');
    procedure AskRay(ProfileId: LongInt; X1, Y1, X2, Y2: Single);
    procedure EvRay(var E: TZSEvent);

    { match flow: zs_engine_match.inc }
    procedure EvTick(var E: TZSEvent);
    procedure ShiftTicks(Delta: LongInt; Wrap: Boolean);
    procedure EvMapBefore(var E: TZSEvent);
    procedure EvMapAfter(var E: TZSEvent);
    procedure EvPlayerScore(var E: TZSEvent);

    { the visits of the players: zs_engine_visits.inc }
    function VisitNow: Int64;
    procedure VisitStage(S, Stage: LongInt);
    function VisitAccount(S: LongInt): LongInt;
    function VisitFind(Account: LongInt; const Hwid: AnsiString): LongInt;
    procedure VisitEnd(S: LongInt; Kicked: Boolean);
    procedure VisitLook(S: LongInt);
    procedure VisitTell(S: LongInt);
    procedure VisitsSecond(Paused: Boolean);
    procedure VisitsTrim(Today: LongInt);
    procedure BeginMatch(const MapName: AnsiString; GameStyle, ScoreLimit, TimeLimit, Flags: LongInt);
    procedure EndMatch(Completed: Boolean);
    procedure PersistResult;
    procedure RoundEnd(WinTeam: LongInt);
    procedure RoundReset;
    procedure RoundEndFfa(WinSlot: LongInt);
    procedure RoundJoin(S: LongInt);
    function RoundHumans: LongInt;
    procedure RoundLeft;
    procedure RoundCheck(ServerWinner: LongInt);
    procedure RoundSettle;
    procedure SecondAccounting;
    procedure NoteNameTime(S: LongInt);
    procedure UpdatePeakOnline;
    function DailyEntry: LongInt;
    function MatchTeamOf(Slot: LongInt): LongInt;
    procedure MatchTicks(Slot: LongInt; out Ticks: TTeamTicks);
    function LeaverIndex(ProfileId: LongInt): LongInt;
    procedure NoteLeaver(S, ProfileId: LongInt);
    function HtfCarrier(Team, Since: LongInt): LongInt;
    procedure StartStayCheck;
    procedure FinishStayCheck;

    { team balance: zs_engine_balance.inc and its parts zs_engine_balance_*.inc }
    procedure BalResetSlot(S: LongInt);
    procedure BalInit;
    function BalParamsFor(TeamCount: LongInt): TBalParams;
    function BalSkill(const P: TPlayerProfile; Family: LongInt; out Games: LongInt): Double;
    procedure BalEnsureReference;
    function BalExcludedAccount(S: LongInt): Boolean;
    function BalInPending(S: LongInt): Boolean;
    function BalCost(S: LongInt): Double;
    function BalHumans(const Cands: TBalCandArray): LongInt;
    procedure BalSend(S, Team, Kind: LongInt; DeadOnly: Boolean; FavTeam: LongInt; Before, After: Double; By: LongInt);
    procedure BalCancelPending(const Why: AnsiString);
    function BalTeamChance(Team: LongInt): Double;
    procedure BalRemember(S: LongInt);
    procedure BalFinishMove(S, Kind: LongInt);
    procedure EvMoveResult(var E: TZSEvent);
    { the score guard of main.pas }
    function IntegrityFlags: LongInt;
    procedure SendIntegrityConfig;
    procedure EvIntegrity(var E: TZSEvent);
    function BalPendingHelps: Boolean;
    procedure BalPendingSend(k: LongInt; DeadOnly: Boolean);
    procedure BalSchedule(const Move: TBalMove; const Cands: TBalCandArray; const TeamNo: TBalTeamNos;
      TeamCount: LongInt; const Ch: TBalTeamValues; CountFix: Boolean);
    procedure BalPendingTimers;
    procedure BalOnKill(K, V, Tick: LongInt);
    procedure BalOnFlag(S, Kind: LongInt);
    procedure BalOnJoin(S: LongInt);
    procedure BalOnLeave(S: LongInt);
    procedure BalOnTeam(S, NewTeam: LongInt);
    procedure BalTellRedirect(S, Asked, Given: LongInt);
    function BalLockText(S: LongInt): AnsiString;
    procedure EvTeamRequest(var E: TZSEvent);
    procedure BalExpire;
    procedure BalReviewJoins;
    function BalSwitchHelps(D0, D1: Double; Spread0, Spread1: LongInt): Boolean;
    function BalVolunteerCanHelp(var Cands: TBalCandArray; TeamCount: LongInt; const P: TBalParams;
      const TeamNo: TBalTeamNos; From, Into: LongInt; D0: Double; Spread0: LongInt): Boolean;
    procedure BalAskVolunteers(const Ch: TBalTeamValues; const Cnt: TBalTeamCounts; const TeamNo: TBalTeamNos;
      TeamCount: LongInt; CountFix: Boolean);
    procedure BalCheck;
    procedure BalPredictionSample;
    procedure BalanceSecond;
    procedure BalMapStart;
    function BalApplyTeams(const Cands: TBalCandArray; const NewTeams: array of LongInt; const TeamNo: TBalTeamNos;
      TeamCount: LongInt; const ChBefore: TBalTeamValues; Kind, By: LongInt): LongInt;
    procedure BalMapStartFix;
    procedure BalRefreshSnapshot;
    procedure BalAddHistory(const R: TBalRecord; Save: Boolean);
    procedure BalLoadHistory;
    procedure BalanceMatchEnd(Completed: Boolean);
    procedure BalCheckOthers;

    { commands and admin operations: zs_engine_admin.inc; HUD and welcome: zs_engine_hud.inc }
    procedure EvCommand(var E: TZSEvent);
    procedure EvReloadConfig(var E: TZSEvent);
    function AdminCommand(Slot: LongInt; const W: TStringArray; Source: LongInt): Boolean;
    procedure Confirm(Slot: LongInt; const W: TStringArray; Source: LongInt);
    procedure AskConfirmation(Slot, Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt; const What: AnsiString;
      const Note: AnsiString = ''; const Note2: AnsiString = '');
    procedure RunPendingOp;
    { RunPendingOp that stops with an exception still ends the operation (failed: for the website) }
    procedure RunPendingOpGuarded;
    procedure ClearPending;
    { the backup becomes the statistics (local: the files; mysql-primary: zs_game_records too); False:
      nothing changed, Msg says why }
    function RestoreBackup(const FileName: AnsiString; AdminSlot: LongInt; out Msg: AnsiString): Boolean;
    { the website's tab "Server data": zs_engine_webops.inc }
    function WebOperation(Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt;
      const By, What: AnsiString): AnsiString;
    function BackupKnown(const Name: AnsiString): Boolean;
    function WebBackupNow(const By: AnsiString): AnsiString;
    function WebRestore(const FileName, By: AnsiString): AnsiString;
    function SeasonsRework(Apply, RemoveEmpty: Boolean; DeleteId: LongInt; const DeleteStart: AnsiString;
      out What: AnsiString): LongInt;
    function WebSeasonAction(const A, Value, Reason, By: AnsiString): AnsiString;
    { /zs_merge from the website - Value "<#from>><#into>" }
    function WebMerge(const Value, By: AnsiString; Known: Boolean): AnsiString;
    function WebAccountTold(const Value: AnsiString): AnsiString;
    function WebAccountClaim(Give: Boolean; const Value, By: AnsiString): AnsiString;
    procedure RollSeasonNow;
    procedure SeasonStartCheck;
    function TrashDirOf(const BackupName: AnsiString): AnsiString;
    procedure TrashRemovedReplays(const BackupName: AnsiString);
    procedure RestoreTrash;
    procedure RequestBackupList;
    function StoreEngineName: AnsiString;
    procedure BackupTimers(Today: LongInt);
    procedure WatchPendingBackup;
    procedure SettingsLoaded;
    function SettingsTrial(const Text: AnsiString; out C: TZSConfig; Warnings: TStrings): Boolean;
    function SettingsCopyPath: AnsiString;
    procedure RefreshHud(Slot: LongInt; Force: Boolean);
    procedure WelcomePlayer(Slot: LongInt);

    { climb: zs_engine_climb.inc and its parts zs_engine_climb_*.inc }
    function ClimbPolicyFile: AnsiString;
    procedure LoadClimbPolicy;
    procedure ClimbClassifyFinish(var Finish: TClimbRunRec; MapIndex, Rank: LongInt);
    procedure ClimbForget(S: LongInt);
    procedure ClimbFixLayers;
    procedure ClimbReplayOnMap;
    procedure ClimbReplayBot(On: Boolean; const Name: AnsiString; Force: Boolean = False);
    function ClimbReplayFrames(RunId: LongInt): TTapeFrameArray;
    procedure ClimbReplaySecond;
    { a big text in the middle of the screen of one climber ([Climb] Notes): Second = the line below }
    procedure ClimbNote(S: LongInt; const Text: AnsiString; Color: LongInt; Second: Boolean = False);
    procedure ClimbMapStart;
    procedure ClimbCountFinish(M, Mode, Ticks: LongInt; Route: LongWord);
    function ClimbRouteGeometry: Int64;
    function ClimbSplitRoute(Route: LongWord): AnsiString;
    procedure ClimbSpawnAt(S: LongInt);
    procedure ClimbClearSaves(S: LongInt);
    procedure ClimbRespawnNow(S: LongInt);
    procedure ClimbStoreSave(S: LongInt; X, Y: Single);
    procedure ClimbFirstNote(S: LongInt);
    procedure ClimbOnSpawn(S: LongInt);
    function ClimbEstTick: LongInt;
    procedure ClimbRetireRun(RunId: LongInt);
    function ClimbValue(Tier, Rank, Finishers, Ticks, WrTicks, Mode: LongInt): Double;
    function ClimbAccPtr(AccountId: LongInt): Pointer;
    function CoopShare(RunId, AccountId: LongInt): LongInt;
    procedure ClimbLoadZones;
    procedure ClimbOnZone(S, Zone, Tick: LongInt);
    procedure ClimbResend;
    procedure ClimbHousekeeping;
    procedure ClimbRebuildRunTimes(CR: PClimbRunRec);
    procedure ClimbRecoverSuperseded;
    function ClimbReturnToReview(RunId: LongInt; const By: AnsiString; out Msg: AnsiString): Boolean;
    procedure ClimbReadReset;
    procedure ClimbReadPump;
    procedure ClimbReadApply(const Data: TReplayData);
    function ClimbReadable(RunNo: LongInt): Boolean;
    procedure ClimbWrLoad(RunNo: LongInt);
    procedure ClimbRaceRetry(S, Kind: LongInt);
    procedure ClimbRecordPlay;
    procedure ClimbReplayEnd;
    function ClimbKitMap: Boolean;
    function ClimbBotMapAllowed: Boolean;
    procedure ClimbGhostGuards;
    procedure ClimbGhostFlag(Kind, FlagTeam, Tick: LongInt; X, Y: Single);
    procedure ClimbHudPublish(S: LongInt; Show: Boolean; const Ev: AnsiString);
    procedure ClimbHudAll;
    function ClimbRaceRun(S, Kind: LongInt): LongInt;
    function ClimbRacePathFor(S, Kind: LongInt): TRacePath;
    procedure ClimbRaceApply(S: LongInt; Quiet: Boolean);
    procedure ClimbTrailSend(S: LongInt);
    procedure ClimbRaceOnTape(const CR: TClimbRunRec; const F: TTapeFrameArray);
    procedure ClimbRaceRefresh;
    procedure ClimbGhostApply(Force: Boolean);
    function ClimbGhostGuarded: Boolean;
    procedure ClimbGhostSecond;
    procedure ClimbGeoExport(const MapName: AnsiString);
    function ClimbCoopSide(S: LongInt): LongInt;
    procedure ClimbReleaseCarrier(S: LongInt);
    procedure ClimbCoopReset(var Chain: TCoopChain);
    procedure ClimbCoopFlag(S, Kind, FlagTeam, Tick: LongInt; X, Y: Single);
    procedure ClimbCoopFinish(var Chain: TCoopChain; S, Tick: LongInt; X, Y: Single);
    function ClimbDemoNow: AnsiString;
    procedure ClimbDemoClean;
    procedure DemoCapsLoad;
    procedure DemoCapsSave;
    { the demo of the map that runs in the list of the demos seen, with the captures made in it; Capture:
      one more capture now }
    procedure DemoCapsNote(Capture: Boolean);
    { LinkServerDemos: the runs whose demo is not cut yet go to the thread that cuts them }
    procedure ClimbQueueDemoCuts;
    procedure ClimbOnTape(var E: TZSEvent);
    procedure ClimbReplayNotWritten(RunId: LongInt; const Why: AnsiString);
    procedure ClimbReplaysTrim(Today: LongInt);
    procedure ClimbSyncRunCounter;
    function ClimbAddRun(var Rec: TClimbRunRec): LongInt;
    function ClimbMapTeam: LongInt;
    function ClimbBotTeam: LongInt;
    function ClimbStartOk(Team: LongInt; X, Y: Single): Boolean;
    function ClimbAtSpawn(Team: LongInt; X, Y: Single): Boolean;
    function ClimbAttemptToken(S, Tick: LongInt; Finish: Boolean): Boolean;
    procedure ClimbTryAttempt(S, Tick: LongInt; X, Y: Single; HasPos, Finish: Boolean);
    procedure EvClimb(var E: TZSEvent);
    procedure ClimbScheduleAdvance(S: LongInt);
    procedure ClimbStay(S: LongInt);
    procedure ClimbChangeMap(const Map: AnsiString);
    procedure ClimbAdvanceNow;
    procedure ClimbFinish(S, Ticks, FinishTick: LongInt);
    procedure ClimbOnFlag(S, Kind, FlagTeam, Tick: LongInt; X, Y: Single);
    procedure ClimbSecond(Paused: Boolean);
    procedure ClimbTimers(NowMs: Int64);

    { map vote: zs_engine_mapvote.inc; the files of the website: zs_engine_webfiles.inc }
    function MvEligible(S: LongInt): Boolean;
    procedure MvCount(out Yes, Voters: LongInt);
    function MvPasses(Yes, Voters: LongInt): Boolean;
    function MvCountText(Yes, Voters: LongInt): AnsiString;
    procedure MvAction(Kind, P1: LongInt; const Text: AnsiString);
    procedure MvFinish(const Outcome, Line: AnsiString; Color: LongInt);
    procedure MvPass(const Line: AnsiString);
    procedure MvStart(Slot: LongInt; const Target: AnsiString; Key, Kind: LongInt);
    { the line of a vote that passed: "<map> won the vote (2/3)" or the flag reset's own }
    function MvWonLine(Yes, Voters: LongInt): AnsiString;
    function FlagVoteKeys: AnsiString;
    { main.pas answered ACT_FLAG_RESET (FLAG_RESET): Done the flags put back, Asked those of the vote and
      in bits 2-3 those without a spawn point, in bits 4-5 those the rule of the object slots kept }
    procedure FlagResetDone(Done, Asked: LongInt);
    procedure MvSayNoVote(Slot: LongInt);
    function MvStarterKey(Slot: LongInt): LongInt;
    function MvCooldownLeft(Key: LongInt): LongInt;
    procedure MvNoteStarter(Key: LongInt);
    procedure PollRotation;
    procedure ConfirmRotation;
    procedure MvScan(const Folder: AnsiString; NowMs: Int64);
    procedure EvMapList(var E: TZSEvent);
    procedure SendMapVoteConfig;
    procedure MapVoteTimers(NowMs: Int64);
    procedure MapVoteSecond;
    procedure MapVoteOnMapBefore;
    procedure MapVoteOnMapAfter(const NewMap: AnsiString);
    procedure MapVoteSoldat(Slot, Kind: LongInt; const Map: AnsiString);
  public
    Cfg: TZSConfig;
    DB: TStatsDB;
    Identity: TIdentityManager;
    Live: TLiveTable;
    Extra: array[1..MAX_PLAYERS] of TSlotExtra;
    { [FightLog]: the fights waiting for the website's database and the operations on accounts
      (zs_fightlog; the engine adds, the mirror thread writes) }
    FightQueue: TFightQueue;
    WeaponsIniOverride: AnsiString;   { /loadwep <name>: that file until the game starts again }
    Match: TMatchState;
    Pending: TPendingOp;
    IO: TStoreIO;
    Writer: TStoreWriter;
    Service: TServiceThread;
    ScriptDir: AnsiString;
    DataDir: AnsiString;
    LogDir: AnsiString;
    BackupDir: AnsiString;
    GameTick: LongInt;
    StateLock: TRTLCriticalSection;
    Warnings: TStringList;
    LoadMessage: AnsiString;
    Suspects: TStringList;          { newest suspicious kill series, shown by /zs_suspects }
    ExportRequested: Boolean;       { /zs_export: write the JSON export on the next timer run }
    { who asked for /zs_backup, /zs_export and /zs_save and hears how it ended; -1 = nobody,
      0 = the server console }
    BackupAsker: LongInt;
    ExportAsker: LongInt;
    SaveRequests: array of record
      Asker: LongInt;
      Failed: Boolean;
    end;

    WebAsk: TWebAsk;                { the command of the website that runs }
    HeavyWindowMs: Int64;           { server-wide limit of lists that go through every account }
    HeavyInWindow: LongInt;
    { engine thread timing, shown by /zs_perf }
    PerfSince: TDateTime;
    PerfEvents: Int64;
    PerfEventMicros: Int64;
    PerfEventMaxMicros: Int64;
    PerfTimerRuns: Int64;
    PerfTimerMicros: Int64;
    PerfTimerMaxMicros: Int64;
    { the last 61 samples, one a second, for /zs_perf delta }
    PerfRing: array[0..60] of TPerfSample;
    PerfRingCount, PerfRingNext: LongInt;
    PerfMirrorSlices, PerfMirrorMaxMicros: Int64;
    PerfBatchMax: LongInt;
    Bal: TBalState;                 { team balance state (zs_engine_balance.inc) }
    SqlState: TObject;              { [MySQL] Engine = mysql: the exchange with the shared database (zs_sqldb) }
    { the map vote (zs_engine_mapvote.inc): the maps list, the maps folder and the vote }
    MV: TMapVoteData;
    MapCat: TMapCatalog;            { reads the maps folder on a thread of its own, made at the first scan }
    MapVoteSlash: LongInt;          { 1 while /votemap belongs to the map vote; read by the game thread }
    ClimbOff: LongInt;              { 1 while [Climb] is off (IsClimbSharedWord); read by the game thread }
    { [MapVote] ListCommands: the public map lists of the website, popular first, as the mirror
      thread last read them; WebListsState 0 = not read yet, 1 = read, 2 = they cannot be read (no
      table or no right: logged once, read again after /zs_reload) }
    WebLists: TWebMapLists;
    WebListsState: LongInt;
    WebListsTime: TDateTime;
    { [Rights]: the people of the website's panel, as the mirror thread last read them (StaffSet) }
    StaffWeb: TStaffRows;
    { /zs_reload counts up: what the mirror thread gave up on is tried again }
    ConfigReloads: LongInt;

    constructor Create(const AScriptDir: AnsiString);
    destructor Destroy; override;
    procedure Start;
    procedure Shutdown;
    function IsReady: Boolean;
    function IsReadOnly: Boolean;
    { admin token for main.pas: ClaimToken returns it once, 0 afterwards }
    function ClaimToken: LongInt;
    function ClimbReloadEvent(S: LongInt; out E: TZSEvent): Boolean;
    procedure NoteScriptReloaded;
    function TokenValid(Value: LongInt): Boolean;
    property Processed: LongInt read FProcessed;
    property EventsDropped: LongInt read FEventsDropped;
    property DeferredOutputPolls: LongWord read FDeferredOutputPolls;
    property EventsQueued: LongInt read GetEventsQueued;
    procedure PushEvent(const E: TZSEvent);
    { /zs_perf: the bridges as the game thread last saw them, the map's walls, the zones (lines
      separated by #10) }
    function BridgeReport: AnsiString;
    function BeginActions: LongInt;
    function PopAction(out A: TZSAction): Boolean;
    { set before Start: the engine thread reads and hashes the file }
    property LibraryPath: AnsiString read FLibraryPath write FLibraryPath;

    procedure Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt); override;
    procedure Audit(const Text: AnsiString); override;
    procedure ForceSpectator(Slot: LongInt); override;
    procedure ReturnToGame(Slot: LongInt); override;
    procedure ForgetWatcher(Slot: LongInt);
    procedure TellWatcher(Slot: LongInt);
    procedure WatchersPass;
    procedure KickPlayer(Slot: LongInt; const Reason: AnsiString); override;
    function SubmitJob(const Job: TServiceJob): Boolean; override;
    procedure SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt); override;
    procedure TellAdmins(const Text: AnsiString); override;
    procedure BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt); override;
    procedure AccountsJoined(FromId, IntoId: LongInt); override;
    { around a change of the points of accounts online that is no play (a reset, a merge, a new
      season): what it gave or took is no gain of the session or the match }
    procedure NoteSessionPoints;
    procedure KeepSessionPoints;

    procedure Say(Slot: LongInt; const Text: AnsiString; Color: LongInt);
    procedure Broadcast(const Text: AnsiString; Color: LongInt);
    procedure WriteServer(const Text: AnsiString); override;
    { while the data load waits for something: three seconds for the others, as the game asks this library meanwhile.
      False = the server stops }
    function LoadPause: Boolean;
    procedure NotifyAdmins(const Text: AnsiString; Color: LongInt);
    procedure HudEvent(Slot: LongInt; const Text: AnsiString);
    procedure AppendLog(const FileName, Line: AnsiString; Tag: LongInt = 0);
    procedure NoteLibrary(const Path: AnsiString);
    procedure StartSnapshot(Tag: LongInt; const BackupPath: AnsiString);
    function AutoBackup: Boolean;
    function SnapshotBusy: Boolean;
    function BackupFileName(const Reason: AnsiString): AnsiString;
    function StatsOn: Boolean;
    { [FightLog] (zs_engine_fight.inc): the log works on this server; an account took another number
      (the shared database's ChangeProfileId) - the fights in memory follow it; an operation on accounts
      (FLOP_MERGE A into B, FLOP_DETACH the accounts A to B, FLOP_RESET) for the fights in the database }
    function FightLogActive: Boolean;
    procedure FightLogRenumber(OldId, NewId: LongInt);
    procedure FightLogOp(Kind, A, B: LongInt);
    function SurvivalOn: Boolean;
    function TeamGame: Boolean;
    function TeamsFilled: Boolean;
    function HumansPlaying: LongInt;
    function HumansOnline: LongInt;
    function EffectiveMaxHealth: LongInt;
    function SlotValid(Slot: LongInt): Boolean;
    function PlayerRank(Index: LongInt): LongInt;
    function PublicLiveJson: AnsiString;
    { a line of the public chat of a player (main.pas sends the ones that are no command) }
    procedure WebChatLine(Slot: LongInt; const Text: AnsiString);
    procedure WebChatKeep(const Line: AnsiString; At: Int64);
    procedure WebChatSay(const Name, Text: AnsiString; const Wid: AnsiString = '');
    procedure WebChatRestore(const Data: AnsiString);
    procedure PollWebChat;
    { the commands typed on the website: zs_engine_webcmd.inc }
    procedure WebLine(const Text: AnsiString; Color: LongInt);
    procedure WebNamed(Idx: LongInt);
    procedure WebPerson(const Key: AnsiString; Keep: Boolean);
    function WebServerCommand(const Cmd: AnsiString; const W: TStringArray; By: LongInt = 0): Boolean;
    { [Rights]: zs_engine_staff.inc. StaffForget, StaffMay and StaffServer are for the game thread as well }
    procedure StaffSettings;
    procedure StaffSet(const Rows: TStaffRows);
    procedure StaffSlot(S: LongInt);
    procedure StaffForget(S: LongInt);
    function StaffMay(S: LongInt; const Word: AnsiString): Boolean;
    function StaffServer(S: LongInt; const Word: AnsiString): Boolean;
    function StaffUses(S: LongInt; const Word: AnsiString): Boolean;
    function StaffRole(S: LongInt): AnsiString;
    function WebRun(const Raw: AnsiString): AnsiString;
    procedure WebListWrite;
    procedure PollWebCommands(NowMs: Int64);
    function PublicLiveJsonPart(Detail, Chat: LongInt): AnsiString;
    function TierName(Index: LongInt): AnsiString;
    function PlainTierName(Index: LongInt): AnsiString;
    function LeagueName(Index: LongInt): AnsiString;
    function LeagueLabel(Index: LongInt): AnsiString;
    function RatingSystem: LongInt;
    function CurrentFamily: LongInt;

    { developer API, called from the game thread }
    function ApiPlayerStat(Slot, StatId: LongInt): Double;
    function ApiProfileStat(ProfileId, StatId: LongInt): Double;
    function ApiPlayerRank(Slot: LongInt): LongInt;
    function ApiPlayerName(Slot: LongInt): AnsiString;
    function ApiTopPlayer(Rank: LongInt): AnsiString;
    function ApiTopPlayerWait(Rank: LongInt; WithHwid: Boolean = False; Account: Boolean = False): AnsiString;
    function ApiProfileCount: LongInt;
    function ApiServerPeak: LongInt;
    function ApiPlayerHud(Slot: LongInt): Boolean;

    { team balance, for the commands and main.pas }
    function BalanceActive: Boolean;
    function BalTeams(out TeamNo: TBalTeamNos): LongInt;
    function BalSizeImpact: Double;
    function BalSkillPerDouble: Double;
    function BalAlphaBias: Double;
    function BalBase(S: LongInt; out Skill: Double; out Games: LongInt): Double;
    function BalFormWeight(S: LongInt): Double;
    function BalStrength(S: LongInt): Double;
    function BalAfk(S: LongInt): Boolean;
    function BalPowerOf(S: LongInt): Double;
    function BalIsTop(S: LongInt): Boolean;
    function BalBlocker(S: LongInt): AnsiString;
    function BalGather(out Cands: TBalCandArray; out TeamNo: TBalTeamNos; out TeamCount: LongInt;
      out Params: TBalParams; out Chances: TBalTeamValues): Double;
    function BalChanceText(const Ch: TBalTeamValues; const TeamNo: TBalTeamNos; TeamCount: LongInt): AnsiString;
    function BalMatchDecided: Boolean;
    function BalMayMove(CountFix: Boolean; out Why: AnsiString): Boolean;
    function BalHumansOnTeams: LongInt;
    function MapDecided: LongInt;
    procedure BalNote(const Text: AnsiString);
    procedure BalSwitch(S: LongInt);
    procedure BalJoinTeam(S: LongInt);
    procedure BalAdminCheck(AdminSlot: LongInt);
    procedure BalMix(AdminSlot: LongInt);
    procedure BalMoveTo(AdminSlot, S, Team: LongInt);
    procedure BalSwap(AdminSlot, A, B: LongInt);
    procedure BalToggleExclude(AdminSlot, S: LongInt);
    procedure BalSetPaused(AdminSlot: LongInt; Paused: Boolean);
    { game thread: the team a joining player should enter, -1 = stay }
    function TeamJoinAdvice(Slot, Team, OldTeam, Tick: LongInt): LongInt;

    { climb, for the commands (zs_cmd_climb.inc) }
    function ClimbOn: Boolean;
    procedure ClimbReset(S: LongInt);
    procedure ClimbSetMode(S, Mode: LongInt);
    procedure ClimbSave(S: LongInt);
    procedure ClimbLoad(S: LongInt);
    procedure ClimbPrev(S: LongInt);
    function ClimbModeOf(S: LongInt): LongInt;
    function ClimbAtStake(S: LongInt): AnsiString;
    { the points of an account, its maps, records and top 3 places }
    function ClimbSeasonBoard: TClimbSeasonEntries;
    function ClimbAccountOf(AccountId: LongInt): TClimbAccount;
    function ClimbAccountRank(AccountId, Mode: LongInt; out Points: Double): LongInt;
    { the points and the records of an account on the board of a mode, what the climb rankings order by }
    procedure ClimbScore(AccountId, Mode: LongInt; out Points: Double; out Recs: LongInt);
    { the board of the approved runs made since a time (!topday, !topweek, !topmonth), counted as a season's }
    function ClimbBoardSince(Since: TDateTime): TClimbSeasonEntries;
    function ClimbBoardOf(Since: TDateTime; KeepBest: Boolean; Before: TDateTime = 0): TClimbSeasonEntries;
    { a run made at RunDate was decided or deleted: the board of the season that ended last is counted again when the
      run belongs to it }
    procedure ClimbSeasonRecount(const RunDate: TDateTime);
    { the runs made from Since on (and before Before, 0 = no end) that wait for a check and would count }
    function ClimbSeasonWaiting(Since, Before: TDateTime): LongInt;
    procedure ClimbSeasonRemind;
    { the climbers of that board (Season: of the running season's, since its start) in its order, each with the runs, the
      records and the time his approved runs add up to: the lists of a period by a metric (!topdayby, !topseasonby) }
    function ClimbTotalsSince(Since: TDateTime; Season: Boolean): TClimbTotals;
    function ClimbRunInPeriod(R: PClimbRunRec; Since: TDateTime; Before: TDateTime = 0): Boolean;
    { a replay the race marker or the trail of S can show for Kind is there, or is being read }
    function ClimbRaceHasReplay(S, Kind: LongInt): Boolean;
    { the difficulty the points of a map use: the admin's, the suggested one (AutoTier), else 1 }
    function ClimbTierOf(M: LongInt): LongInt;
    { [Climb] RankedMaps: the map (its index, -1 = no record of it) gives points }
    function ClimbMapScores(M: LongInt): Boolean;
    { the maps that give points changed (/climb_ranked, broken, the website): every account counted again }
    procedure ClimbRankedChanged;
    { the same once, a little later: ClimbRankedFlush does it after the decisions of a pass of the
      website (a page of Admin - Maps sends one per map) and ClimbHousekeeping after a change of a shared database }
    procedure ClimbRankedLater;
    procedure ClimbRankedFlush;
    { RankedMaps: the map counts for the maps, records and top 3 places of an account }
    function ClimbMapCounted(M: LongInt): Boolean;
    { the map has a row in zs_climb_maps: climb activity, a time, or what an admin set for it }
    function ClimbMapListed(M: LongInt): Boolean;
    { the maps marked /climb_ranked that are not broken: the maps that give points with marked }
    function ClimbRankedCount: LongInt;
    { 1-6 from the attempts it takes the accounts to finish the map (0 = fewer than 5 players tried it) }
    function ClimbSuggestTier(M: LongInt; out RunsPerFinish: Double; out Triers: LongInt): LongInt;
    procedure ClimbRescoreMap(const MapName: AnsiString);
    procedure ClimbAutoTierCheck(const MapName: AnsiString);
    { a climb map's own data changed (its kind, a mark): written, and in the next part of the copy to SQL }
    procedure ClimbMapChanged(M: LongInt);
    procedure ClimbRescoreAll;
    { the checkpoints of the map that runs (/climb_cp) }
    function ClimbZoneCount: LongInt;
    function ClimbZoneText(k: LongInt): AnsiString;
    function ClimbZoneEdit(Slot: LongInt; const What: AnsiString; Arg: LongInt; out Msg: AnsiString): Boolean;
    { !race, !trail: RACE_WR, RACE_PB or 0; /climb_ghost }
    procedure ClimbRaceSet(S, Kind: LongInt);
    procedure ClimbTrailSet(S, Kind: LongInt);
    function ClimbRaceKind(S: LongInt): LongInt;
    function ClimbTrailKind(S: LongInt): LongInt;
    procedure ClimbGhostSet(On: Boolean);
    function ClimbGhostWanted: Boolean;
    { why the ghost is on and yet not in the game, '' = it is, or there is nothing to run }
    function ClimbGhostWaits: AnsiString;
    { /climb_hud preview: a sample of every HUD text of a climber on the screen of player S }
    procedure ClimbHudPreview(S: LongInt);
    { !replay, !ghost: the replay bot for player S - run RunId over and over (REPLAY_LOOP) or along his
      runs (REPLAY_RACE); False with Msg why not. ClimbReplayStop: the bot goes (its player, or anybody
      with Force) }
    function ClimbReplayStart(S, RunId, Mode: LongInt; out Msg: AnsiString; RaceKind: LongInt = 0;
      ReadComplete: Boolean = False): Boolean;
    procedure ClimbReplayStop(S: LongInt; Force: Boolean);
    procedure ClimbReplayPause(S: LongInt);
    procedure ClimbReplayControl(S: LongInt; const Cmd: AnsiString);
    function ClimbReplayOwner: LongInt;
    function ClimbReplayRun: LongInt;   { tests only }
    { [Climb] for the MySQL copy (engine thread): the maps whose times changed since the last call -
      every climb map with All; a decision of the website (zs_climb_decisions) and the answer for its
      row; the geometry of the map that runs, once a map (Again: once more) }
    function ClimbTakeDirty(All: Boolean): TStringArray;
    function ClimbTakeGoneRuns: TIntArray;
    { [Climb] coop: the last coop run of this server (0 = none), the chain of the flag now as lines }
    function ClimbCoopLastRun: LongInt;
    { the HUD line of a slot as last published to the game thread (running|start|frozen|head|tail) }
    function ClimbHudText(S: LongInt): AnsiString;
    { a coop map runs; the places of a coop board (a squad is one place, the last entry the count) }
    function ClimbCoopMap: Boolean;
    function CoopPlaces(const Board: TIntArray): TIntArray;
    function ClimbCoopChain(S: LongInt): TStringArray;
    function ClimbWebDecision(RunId: LongInt; const Action, Admin, Reason, MapName, Value: AnsiString): AnsiString;
    { zs_engine_tele.inc }
    function TeleFile: AnsiString;
    procedure TeleLoad;
    procedure TeleSave;
    procedure TeleSettings;
    procedure TeleLayers;
    procedure TeleMapStart;
    procedure TeleApply(Announce: Boolean);
    function TeleDecision(const Action, MapName, Value: AnsiString; out Handled: Boolean): AnsiString;
    procedure TeleRebuild(const Rows: TStringArray);
    function TeleTakeRebuild: Boolean;
    procedure TeleMapInfo(const MapName: AnsiString; out SetId: LongInt; out State: AnsiString);
    { !routeinfo: the route of the splits of this map now (as a run keeps it in RouteId) }
    function ClimbRouteNow: AnsiString;
    function TeleToday: LongInt;
    procedure TeleOnEvent(S: LongInt; var E: TZSEvent);
    procedure TeleRunFill(S: LongInt; var CR: TClimbRunRec);
    function TeleRunText(S: LongInt): AnsiString;
    procedure TeleRunTake(S: LongInt; const Text: AnsiString);
    function TeleSkip(const F: TTapeFrameArray; const CR: TClimbRunRec): TTapeSkip;
    function TeleNothing: AnsiString;
    function TeleWait(S: LongInt; Admin: Boolean; out Msg: AnsiString): Boolean;
    function TeleShow(S: LongInt; Admin: Boolean; out Color: LongInt): AnsiString;
    function TeleList(S: LongInt; Admin: Boolean; out Lines: TStringArray): Boolean;
    function TeleAdmin(S: LongInt; const Cmd: AnsiString): AnsiString;
    function TeleJson: AnsiString;
    { the text of the set of a tele_set decision (set by the copy around ClimbWebDecision) }
    property WebDecisionPayload: AnsiString read FWebDecisionPayload write FWebDecisionPayload;
    { the website resets the statistics of a map, or of all maps (a backup first) }
    function WebMapReset(All: Boolean; const MapName, By: AnsiString): AnsiString;
    { the actions of the website's tab "Server data" (Handled = False: not one of them) }
    function WebServerAction(const A, MapName, Value, Reason, By: AnsiString; out Handled: Boolean): AnsiString;
    { the row ClimbWebDecision answers now (set by the copy around the call), and the answers that come
      after the first one (done:/failed:), taken by the copy for its next pass }
    property WebDecisionId: Int64 read FWebDecisionId write FWebDecisionId;
    procedure WebAnswer(Id: Int64; const Answer: AnsiString);
    function TakeWebAnswers(out A: TWebAnswers): Boolean;
    procedure WebOperationStop;
    { the list of the backups for the website (JSON, '' = not listed yet): zs_server.backups }
    property BackupsJson: AnsiString read FBackupsJson;
    { the keys of settings.ini the website may change, as the parser reads the file now (JSON,
      '' = the file cannot be read; built again when the file changed): zs_server.settings; a change the
      website asks for (zs_settings_requests): the answer, and the keys changed (JSON) }
    function SettingsJsonNow: AnsiString;
    function WebSettingsRequest(const Admin, Hash, Payload: AnsiString; out Changes: AnsiString): AnsiString;
    property ClimbReviewPolicy: AnsiString read FReviewPolicy;
    property ClimbProtectionTicks: LongInt read FProtectionTicks;
    function ClimbDecisionMap(const Name: AnsiString): LongInt;
    function ClimbWebMapDecision(const A, MapName, Value: AnsiString; out Msg: AnsiString): Boolean;
    function ClimbWebRankedBulk(const Value: AnsiString; out Msg: AnsiString): Boolean;
    { what main.pas needs for a climb server (ACT_CLIMB_MAP) }
    procedure SendClimbConfig;
    function ClimbGeoTake(Again: Boolean; out Name, Hash, Json: AnsiString): Boolean;
    { the geometry of a loaded map as JSON (polygons, colliders, spawn points) }
    function ClimbGeoJson: AnsiString;
    { the file of a run's replay }
    function ClimbReplayFile(RunId: LongInt): AnsiString;
    { the file of a run's demo (cut out of the server's) }
    function ClimbRunDemoFile(RunId: LongInt): AnsiString;
    { an admin (or the website) decides a run that waits: Msg says what happened. Deleting = the run goes right after:
      ClimbDeleteRun tells its runners }
    function ClimbDecide(RunId: LongInt; Approve: Boolean; const By, Reason: AnsiString; out Msg: AnsiString;
      Deleting: Boolean = False): Boolean;
    function ClimbDeleteRun(RunId: LongInt; const By: AnsiString; out Msg: AnsiString): Boolean;
    function ClimbAccountName(AccountId: LongInt): AnsiString;
    { the board of the map that runs in a mode (zs_climb Board), kept while nothing changes }
    function ClimbCurrentBoard(Mode: LongInt): TIntArray;

    { the map vote, for the commands (zs_cmd_mapvote.inc) }
    function MvCmdOn(Bit: LongInt): Boolean;
    function MvVoteKeys: AnsiString;
    { how a player votes in the vote that runs: a flag reset has no dialog of Soldat (no F12) }
    function MvKeysNow: AnsiString;
    function MapVoteRequest(Slot: LongInt; const Target: AnsiString): LongInt;
    { !resflag: a vote to put the flags back in their bases (a yes when that vote runs) }
    function FlagVoteRequest(Slot: LongInt): LongInt;
    { the flags a reset would put back now: on the map, nobody carries them, not at home (bit 0 Alpha's) }
    function FlagResetMask: LongInt;
    procedure MapVoteYes(Slot: LongInt);
    function MapVoteCancel: Boolean;
    function MapVoteLate(Slot: LongInt; const Text: AnsiString): Boolean;
    function MapVoteFind(const Text: AnsiString; out Target, Why, Others: AnsiString): Boolean;
    function MapVoteNextMap: AnsiString;
    function MapVoteLastMap: AnsiString;
    function MapVoteRandomMap(out Why: AnsiString): AnsiString;
    { a random map of a climb server for the player at Slot that the filter keeps (MVF_*), and the
      reason everyone reads when its vote starts; '' and Why when no map fits }
    function MapVoteRandomFiltered(Slot, Filter: LongInt; out Why, Reason: AnsiString): AnsiString;
    { the map of the day (Week: of the week) of a climb server ('' while none fits or the maps list is not known) and
      the best PURE runs of today or of this week on a map, one an account }
    function ClimbDayMap(Week: Boolean = False): AnsiString;
    function ClimbDayBoard(const Map: AnsiString; Limit: LongInt; Week: Boolean = False): TIntArray;
    { the votes of the website for a map (zs_web_ratings, read by the mirror thread): their mean in
      tenths of the 1-10 score (0 = no votes) and their number }
    function MapRating(const MapName: AnsiString; out Votes: LongInt): LongInt;
    procedure MapRatingsSet(const Names: TStringArray; const Sums, Counts: TIntArray);
    procedure MapListAgain(MapChanged: Boolean);
    { [MapVote] ShuffleMapList and /randomizemaplist: the maps list in a random order (mapslist_random.txt,
      loaded by main.pas); Info says how it went }
    function MapListShuffle(out Info: AnsiString): Boolean;
    function MapListIsFile(const FileName: AnsiString): Boolean;
    function MapListRandom: Boolean;
    procedure MapListUnshuffle;
    { ShuffleMapList = hours: the seconds until the next random order, 0 or less = with the next map }
    function MapListShuffleLeft: Int64;
    { the order of the maps list in words (/zs_mapvote) }
    function MapListOrderText: AnsiString;
    function MapVoteCurrentMap: AnsiString;
    function MapVoteFolder: AnsiString;
    function MapVoteStartHint: AnsiString;
    function MapVoteSecondsLeft: LongInt;
    function MapVoteYesCount(out Voters: LongInt): LongInt;
    procedure MapVoteRescan(Asker: LongInt);
  end;

function NewAction(Kind, Slot, Color: LongInt; const Text: AnsiString): TZSAction;
{ the order of the climb rankings, as on the website: the points to a millionth (the website rounds their sum
  so), then the records of the mode, then the account number - one order and one place in every list }
function ClimbPointsKey(Points: Double): Int64;
function ClimbBefore(KeyA: Int64; RecsA, IdA: LongInt; KeyB: Int64; RecsB, IdB: LongInt): Boolean;
{ the first n accounts sorted into that order by their keys (ClimbPointsKey), records and
  numbers, each computed once by the caller; Tag moves with its account }
procedure ClimbSortAccounts(var Keys: array of Int64; var Recs, Ids, Tag: array of LongInt; n: LongInt);

var
  { how long the start waits for a data folder another process holds, and a snapshot that failed for the next try
    (the tests set less) }
  DataLockWaitMs: LongInt = 40000;
  SnapRetryMs: LongInt = 60000;

implementation

uses
  base64, zs_commands, zs_help, zs_export, zs_crash, zs_mysql, zs_sqldb, zs_matrix, zs_bridge, zs_mem, zs_demo, zs_fixpoints,
  zs_setedit, zs_inbox;

{ the name of an operation (zs_engine_admin.inc): in the backup's file name, audit.log and the website }
function OpDescription(Kind: LongInt): AnsiString; forward;

function NewAction(Kind, Slot, Color: LongInt; const Text: AnsiString): TZSAction;
begin
  Result.Kind := Kind;
  Result.SlotSession := 0;
  Result.Slot := Slot;
  Result.Color := Color;
  Result.P1 := 0;
  Result.P2 := 0;
  Result.P3 := 0;
  Result.P4 := 0;
  Result.P5 := 0;
  Result.F1 := 0;
  Result.F2 := 0;
  Result.F3 := 0;
  Result.Text := Text;
end;

function TeamTitle(Team: LongInt): AnsiString;
begin
  case Team of
    TEAM_ALPHA: Result := 'Alpha';
    TEAM_BRAVO: Result := 'Bravo';
    TEAM_CHARLIE: Result := 'Charlie';
    TEAM_DELTA: Result := 'Delta';
    TEAM_SPEC: Result := 'the spectators';
    else Result := 'team ' + IntToStr(Team);
  end;
end;

{$I zs_engine_fight.inc}

{ ---------------- thread ---------------- }

constructor TEngineThread.Create(Engine: TZSEngine);
begin
  FEngine := Engine;
  FreeOnTerminate := False;
  inherited Create(False);
end;

procedure TEngineThread.Execute;
begin
  GuardWorkerThread;
  CrashThread(CT_ENGINE);
  FEngine.Run;
end;

{ ---------------- lifetime ---------------- }

constructor TZSEngine.Create(const AScriptDir: AnsiString);
var
  i: LongInt;
  Tok: AnsiString;
begin
  inherited Create;
  ScriptDir := IncludeTrailingPathDelimiter(AScriptDir);
  BackupAsker := -1;
  ExportAsker := -1;
  MV.ScanAsker := -1;
  FEvents := TEventQueue.Create;
  InitCriticalSection(FActionLock);
  InitCriticalSection(StateLock);
  InitCriticalSection(FStaffLock);
  Warnings := TStringList.Create;
  Suspects := TStringList.Create;
  PerfSince := Now;
  SetConfigDefaults(Cfg);
  Cfg.ScriptDir := ScriptDir;
  DB := TStatsDB.Create;
  Identity := TIdentityManager.Create(DB, @Cfg, Self);
  FGeo := TGeoMap.Create;
  FClimbDirty := TStringList.Create;
  FClimbDirty.Sorted := True;
  FClimbDirty.Duplicates := dupIgnore;
  FTeleStore := TTeleStore.Create;
  FTeleSince := Now;
  FClimbGeoFiles := TStringList.Create;
  FClimbGeoFiles.Sorted := True;
  FClimbGeoFiles.Duplicates := dupIgnore;
  FMapRatings := TStringList.Create;
  FMapRatings.Sorted := True;
  FMapRatings.Duplicates := dupIgnore;
  FGeoResult := GEO_NO_FILE;
  FBrState := -1;
  FScriptTick := -1;
  FightQueue := TFightQueue.Create;
  for i := 1 to MAX_PLAYERS do
    LiveResetSlot(Live, i);
  Pending.Kind := OP_NONE;
  Match.MapIndex := -1;
  FStay.MapIndex := -1;
  BalInit;
  repeat
    Tok := SecureRandomBytes(SizeOf(FToken));
    Move(Tok[1], FToken, SizeOf(FToken));
  until FToken <> 0;
end;

destructor TZSEngine.Destroy;
begin
  Shutdown;
  { stops the thread that reads the maps folder }
  FreeAndNil(FReplayReader);
  FreeAndNil(MapCat);
  FreeAndNil(FGeo);
  FreeAndNil(FClimbDirty);
  FreeAndNil(FClimbGeoFiles);
  FreeAndNil(FTeleStore);
  FreeAndNil(FMapRatings);
  FreeAndNil(FDemoCaps);
  { the mirror thread that wrote from it stopped with Shutdown }
  FreeAndNil(FightQueue);
  Identity.Free;
  DB.Free;
  Suspects.Free;
  Warnings.Free;
  DoneCriticalSection(FBalLock);
  DoneCriticalSection(FStaffLock);
  DoneCriticalSection(StateLock);
  DoneCriticalSection(FActionLock);
  FEvents.Free;
  inherited Destroy;
end;

procedure TZSEngine.Start;
var
  k: LongInt;
begin
  if FThread <> nil then
    Exit;
  DemoWorkCancel(False);
  Warnings.Clear;
  LoadConfigFile(ScriptDir + 'settings.ini', Cfg, Warnings);
  { everything written in the game takes its colour from here on out of the file }
  ApplyPalette(Cfg);
  Cfg.ScriptDir := ScriptDir;
  ApplyConfig;
  for k := 0 to Warnings.Count - 1 do
    WriteServer('[ZitroStats] settings.ini: ' + WarningText(Warnings, k));
  if (Cfg.MySQLWrong <> '') and (Cfg.NoSave = '') then
    WriteServer('[ZitroStats] ERROR: ' + Cfg.MySQLWrong + ': the copy for the website is off until it is corrected ' +
      '(then /zs_reload).');
  { [FightLog] Enabled = 1 in the file, but the gate keeps the log off - one line why, at every load }
  if Cfg.FightLogEnabled and not FightLogActive then
    WriteServer('[ZitroStats] settings.ini: ' + FlOffReason(Cfg));
  SettingsLoaded;
  BalCheckOthers;
  FThread := TEngineThread.Create(Self);
end;

procedure TZSEngine.Shutdown;
begin
  if FThread = nil then
    Exit;
  FStopping := True;
  FEvents.Wake;
  FThread.WaitFor;
  FreeAndNil(FThread);
end;

function TZSEngine.IsReady: Boolean;
begin
  Result := FReady;
end;

function TZSEngine.IsReadOnly: Boolean;
begin
  Result := FReadOnly;
end;

function TZSEngine.ClaimToken: LongInt;
begin
  Result := 0;
  if FTokenClaimed then
    Exit;
  FTokenClaimed := True;
  Result := FToken;
end;

{ The script was loaded again (a recompile or a change of the game mode) while the library kept
  running. The new main.pas has to be able to claim the admin token, or admin commands would stay
  dead until the server restarts, and it needs the settings of the score guard again. }
procedure TZSEngine.NoteScriptReloaded;
begin
  FTokenClaimed := False;
  FIntegritySent := False;
  FClimbSent := False;
  FScriptKept := True;
end;

function TZSEngine.TokenValid(Value: LongInt): Boolean;
begin
  Result := (Value <> 0) and (Value = FToken);
end;

procedure TZSEngine.ApplyConfig;
var
  Dir: AnsiString;
begin
  { ZS_Init reads DataDir and LogDir on the game thread when main.pas is loaded again, while a
    settings reload runs here: a path that did not change is not assigned again, so the string
    that thread may be reading is never freed under it }
  Dir := ResolvePath(Cfg.DataPath);
  if Dir = '' then
    Dir := '.';
  if Dir <> DataDir then
    DataDir := Dir;
  LoadClimbPolicy;
  Dir := ResolvePath(Cfg.LogPath);
  if Dir <> LogDir then
    LogDir := Dir;
  { the achievements named after kill streak levels follow the levels of [Sprees] }
  SetStreakAchievements(Cfg);
  BackupDir := ResolvePath(Cfg.BackupPath);
  DB.RatingSystem := RatingSystemOf(Cfg);
  DB.ClimbRankedOnly := Cfg.ClimbRankedMarked;
  DB.GlickoK := Cfg.GlickoConservative;
  DB.GlickoR := Cfg.GlickoRating;
  DB.GlickoRD := Cfg.GlickoRD;
  DB.GlickoVol := Cfg.GlickoVolatility;
  DB.MmrStart := Cfg.MmrStart;
  DB.MmrK := Cfg.MmrK;
  DB.MmrPlacement := Cfg.MmrPlacementGames;
  DB.SkillMu := Cfg.OSMu;
  DB.SkillSigma := Cfg.OSSigma;
  if SameText(Trim(Cfg.InactivityMode), 'decay') then
    DB.HideAfterDays := Cfg.DecayHideAfterDays
  else
    DB.HideAfterDays := 0;
  { ZS_Command reads this on the game thread: whether /votemap is the map vote's }
  MapVoteSlash := Ord(Cfg.MapVoteEnabled and (Cfg.MapVoteCommands and MVC_SLASHVOTEMAP <> 0));
  { ... and whether the short names of the climb commands are left to the other scripts }
  ClimbOff := Ord(not Cfg.ClimbEnabled);
  { [Bridges]: ZS_Frame reads these on the game thread and puts the hook in or takes it out }
  BridgeWantHook := Ord(Cfg.BridgeHook);
  BridgeWantMemory := Ord(Cfg.BridgeMemory);
  BridgeWantTimer := Ord(Cfg.BridgeTimer);
  { [Climb]: one team plays, nobody to play against - the team balance has nothing to do, and the
    score guard must not take back a capture without opponents (main.pas would not even report it);
    the game thread reads the climb switch and the team }
  if Cfg.ClimbEnabled then
  begin
    Cfg.BalanceEnabled := False;
    Cfg.IntegrityMinOpponents := 0;
    Cfg.IntegrityVoidDoubleCaptures := False;
    { a death on a climb server is a fall: no fight to look back at, no summary after every death }
    Cfg.LastFightEnabled := False;
  end;
  ClimbTeamNo := ClimbMapTeam;
  ClimbSaveGround := Cfg.ClimbSaveGround;
  ClimbSaveSpeedMilli := Round(Cfg.ClimbSaveSpeed * 1000);
  ClimbHoldTicks := Cfg.ClimbHoldTicks;
  FGhostOn := Cfg.ClimbGhost;
  { ReviewSource = web without the climb tables of the MySQL copy: nobody could decide a run }
  if Cfg.ClimbEnabled and (Cfg.ClimbReviewSource = 1) and not (Cfg.MySQLEnabled and Cfg.ClimbMySQL) then
  begin
    WriteServer('[ZitroStats] [Climb] ReviewSource = web needs the tables of the website ([MySQL] Engine = mirror, or mysql / mysql-primary with WebsiteTables = 1) and [Climb] MySQLTables: the game decides as well (both)');
    Cfg.ClimbReviewSource := 2;
  end;
  { what the game thread shows (zs_climb_show) }
  ClimbRaceTicks := Cfg.ClimbRaceTicks;
  ClimbHudDigits := Cfg.ClimbHudDigits;
  case Cfg.ClimbHudDigits of
    0: ClimbHudTicks := TICKS_PER_SECOND;
    1: ClimbHudTicks := TICKS_PER_SECOND div 10;
  else
    ClimbHudTicks := Cfg.ClimbHudTicks;
  end;
  ClimbHudKeepTicks := Max(1, Cfg.HudRefreshSeconds) * TICKS_PER_SECOND;
  ClimbHudLayer := Cfg.HudLayer;
  ClimbHudX := Cfg.HudX;
  ClimbHudY := Cfg.HudY;
  ClimbHudColor := Cfg.HudColor;
  ClimbHudScale := Cfg.HudScale;
  { the layers of the BigTexts of a climb server, each of its own: the HUD line ([HUD] Layer) and the
    messages of [Sprees] after it (Layer + 2, + 3), the confirmation of an admin operation (+ 1), the
    running time (TimerLayer) and the notes in the middle (NoteLayer, NoteLayer + 1). A layer taken
    twice draws one text over the other: the timer and the notes move to free ones }
  ClimbFixLayers;
  ClimbHudSplit := Ord(Cfg.ClimbHudSplit);
  ClimbTimerLayer := Cfg.ClimbTimerLayer;
  ClimbTimerX := Cfg.ClimbTimerX;
  ClimbTimerY := Cfg.ClimbTimerY;
  ClimbTimerScale := Cfg.ClimbTimerScale;
  ClimbTimerColor := Cfg.ClimbTimerColor;
  ClimbRaceScale := Cfg.ClimbRaceScale;
  ClimbRaceColorWR := Cfg.ClimbRaceColorWR;
  ClimbRaceColorPB := Cfg.ClimbRaceColorPB;
  ClimbTrailColorWR := Cfg.ClimbTrailColorWR;
  ClimbTrailColorPB := Cfg.ClimbTrailColorPB;
  { the line of a replay (!replay) right above the HUD line, on the layer after the notes }
  ClimbReplayLayer := Cfg.ClimbNoteLayer + 2;
  ClimbReplayY := Max(0, Cfg.HudY - 30);
  ClimbReplayScale := Cfg.HudScale * 1.5;
  ClimbReplayColor := $00FFFF;
  { the marker and the dots above it: every layer within the byte of the client (WorldTextLayer 200
    with 60 dots would reach 260) }
  Cfg.ClimbWtLayer := ClimbTextLayer(Cfg.ClimbWtLayer, Cfg.ClimbTrailPoints);
  ClimbWtLayer := Cfg.ClimbWtLayer;
  ClimbTrailPool := Cfg.ClimbTrailPoints;
  ClimbTrailHoldTicks := Cfg.ClimbTrailSeconds * TICKS_PER_SECOND;
  ClimbGhostSnap := Cfg.ClimbGhostSnap;
  ClimbGuardRadius := Cfg.ClimbGhostGuard;
  ClimbNetDelta := SoldatIniInt('T1_Delta', 4, 1, 120);
  ClimbWebFrames := Ord(Cfg.ClimbEnabled and Cfg.ClimbWebMotion and Cfg.ClimbMySQL and Cfg.MySQLEnabled);
  if Cfg.ClimbEnabled and Cfg.ClimbRecordReplays then
    ClimbTapeMax := Cfg.ClimbReplayMinutes * 60 * TICKS_PER_SECOND
  else if ClimbWebFrames <> 0 then ClimbTapeMax := 60
  else
    ClimbTapeMax := 0;
  Dir := IncludeTrailingPathDelimiter(ResolvePath(Cfg.ClimbReplayPath));
  if Dir <> FClimbReplayDir then
  begin
    FClimbReplayDir := Dir;
    ClimbReadReset;
  end;
  FClimbRunDemoDir := IncludeTrailingPathDelimiter(ResolvePath(Cfg.ClimbRunDemoPath));
  if Cfg.ClimbSaveKey = 'throw' then
    ClimbSaveKey := MK_THROW
  else if Cfg.ClimbSaveKey = 'changeweapon' then
    ClimbSaveKey := MK_CHANGE
  else if Cfg.ClimbSaveKey = 'flagthrow' then
    ClimbSaveKey := MK_FLAGTHROW
  else
    ClimbSaveKey := 0;
  TeleSettings;
  ClimbWant := Ord(Cfg.ClimbEnabled);
  { MapGeometry switched off: no map; switched on in the middle of a map: the map of now }
  if not Cfg.BridgeGeometry then
  begin
    if FGeo <> nil then
      FGeo.Clear;
    FGeoResult := GEO_NO_FILE;
    BridgeGeoReady := 0;
  end
  else if (FGeo <> nil) and not FGeo.Loaded and (Match.MapName <> '') then
    GeoLoad(Match.MapName);
  { Reloaded settings can change the skill scale and bot percentile. }
  Bal.RefDone := False;
  { Rival lists adopt a lower limit on the next fight. }
  DB.PM.MaxRivals := Cfg.MatrixMaxRivals;
end;

function MailSettingsOf(const Cfg: TZSConfig): TMailSettings;
begin
  Result.Method := Cfg.MailMethod;
  Result.CurlPath := Cfg.MailCurlPath;
  Result.SmtpUrl := Cfg.MailSmtpUrl;
  Result.SmtpUser := Cfg.MailSmtpUser;
  Result.SmtpPassword := Cfg.MailSmtpPassword;
  Result.FromAddress := Cfg.MailFrom;
  Result.FromName := Cfg.MailFromName;
  Result.SendmailPath := Cfg.MailSendmailPath;
  Result.CommandTemplate := Cfg.MailCommand;
  Result.TimeoutSeconds := Cfg.MailTimeoutSeconds;
  { Method = website - the outbox is in the database of the website tables }
  Result.SqlHost := '';
  Result.SqlDatabase := '';
  Result.SqlUser := '';
  Result.SqlPassword := '';
  Result.SqlServerKey := '';
  Result.SqlPort := 0;
  Result.ServerId := Cfg.MySQLServerID;
  if Cfg.MySQLEnabled then
  begin
    Result.SqlHost := Cfg.MySQLHost;
    Result.SqlPort := Cfg.MySQLPort;
    Result.SqlDatabase := Cfg.MySQLDatabase;
    Result.SqlUser := Cfg.MySQLUser;
    Result.SqlPassword := Cfg.MySQLPassword;
    Result.SqlServerKey := Cfg.MySQLServerPublicKey;
  end;
end;

{ Limit this pass to the backlog at entry so new arrivals cannot starve the timers. }
function TZSEngine.RunQueued: LongInt;
var
  Event: TZSEvent;
  Count: LongInt;
  T0: Int64;
begin
  Result := 0;
  Count := FEvents.Pending;
  while (Result < Count) and FEvents.Pop(Event) do
  begin
    EnterCriticalSection(StateLock);
    try
      T0 := MicroNow;
      try
        ProcessEvent(Event);
      except
        on Ex: Exception do
          ReportError('event ' + IntToStr(Ord(Event.Kind)), Ex);
      end;
      T0 := MicroNow - T0;
      Inc(PerfEvents);
      Inc(PerfEventMicros, T0);
      if T0 > PerfEventMaxMicros then
        PerfEventMaxMicros := T0;
    finally
      LeaveCriticalSection(StateLock);
    end;
    Inc(FProcessed);
    { command texts may carry passwords }
    if Event.Kind = zeCommand then WipeString(Event.S1);
    Inc(Result);
  end;
  if Result > PerfBatchMax then PerfBatchMax := Result;
end;

procedure TZSEngine.Run;
var
  T0: Int64;
begin
  try
    Service := TServiceThread.Create;
    Service.SetMailSettings(MailSettingsOf(Cfg));
    EnterCriticalSection(StateLock);
    FLoadMs := MonoMs;
    try
      DB.SetNow(Now);
      LoadData;
    finally
      FLoadMs := MonoMs - FLoadMs;
      LeaveCriticalSection(StateLock);
    end;
  except
    on E: Exception do
    begin
      FReadOnly := True;
      LoadMessage := 'loading failed: ' + E.Message;
      WriteServer('[ZitroStats] ERROR: ' + LoadMessage + ' - statistics are NOT saved');
    end;
  end;
  { the library file is read and hashed here, not on the game thread }
  if not FLoadAborted then
    try
      NoteLibrary(FLibraryPath);
    except
    end;
  FReady := True;
  if not FLoadAborted then
    NoteNotSaved;
  FLastFlushMs := MonoMs;
  FLastSharedFlushMs := FLastFlushMs;
  { the time to the next routine snapshot goes on from the snapshot that was read, so frequent
    restarts and recompiles do not put it off again and again }
  FLastSnapshotMs := FLastFlushMs - FSnapshotAgeMs;
  FLastInfoMs := FLastFlushMs;

  { a load the shutdown stopped goes straight to the end: its events are of no use }
  while not FLoadAborted do
  begin
    { Release StateLock between SQL slices. Events wake either wait immediately. }
    if MirrorPreparing(Self) then
      FEvents.Wait(5)
    else
      FEvents.Wait(50);
    RunQueued;

    EnterCriticalSection(StateLock);
    try
      T0 := MicroNow;
      try
        { the game thread places joins from this picture; it follows every change of the teams }
        if Bal.Dirty and FReady then
          BalRefreshSnapshot;
        if FReady and not FIntegritySent then
        begin
          FIntegritySent := True;
          SendIntegrityConfig;
        end;
        if FReady and not FClimbSent then
        begin
          FClimbSent := True;
          SendClimbConfig;
          { a reload of the script: the ghost and the saves of the players again }
          ClimbResend;
        end;
        ClimbHousekeeping;
        { the points of the climb times, once the data is in }
        if FReady and not FClimbScored then
        begin
          FClimbScored := True;
          if Cfg.ClimbEnabled and not FReadOnly then ClimbRecoverSuperseded;
          ClimbRescoreAll;
        end;
        Timers;
        ReportShedEvents;
      except
        on Ex: Exception do
          ReportError('timers', Ex);
      end;
      T0 := MicroNow - T0;
      Inc(PerfTimerRuns);
      Inc(PerfTimerMicros, T0);
      if T0 > PerfTimerMaxMicros then
        PerfTimerMaxMicros := T0;
      { a sample of the counters a second, for /zs_perf delta }
      if (PerfRingCount = 0) or (MonoMs - PerfRing[(PerfRingNext + Length(PerfRing) - 1) mod Length(PerfRing)].Ms >= 1000) then
      begin
        PerfRing[PerfRingNext].Ms := MonoMs;
        PerfRing[PerfRingNext].Events := PerfEvents;
        PerfRing[PerfRingNext].Micros := PerfEventMicros;
        PerfRing[PerfRingNext].Dropped := FEventsDropped;
        PerfRing[PerfRingNext].Deferred := FDeferredOutputPolls;
        PerfRingNext := (PerfRingNext + 1) mod Length(PerfRing);
        if PerfRingCount < Length(PerfRing) then
          Inc(PerfRingCount);
      end;
    finally
      LeaveCriticalSection(StateLock);
    end;
    if FStopping then
      Break;
  end;
  { what the game thread queued while the last events or the timers ran: ZS_Shutdown waits for it }
  if not FLoadAborted then
    while FEvents.Pending > 0 do begin
      { Another producer may still be publishing the next link. Only this
        worker retries; normal shutdown drains every accepted event. }
      if RunQueued = 0 then Sleep(1);
    end;
  { nothing is read after this: an event pushed now is counted as dropped instead of waiting forever }
  InterlockedExchange(FInputClosed, 1);
  FinishShutdown;
end;

{ the end after a journal write that failed (a full disk): the changes since are in memory only, and the disk may take
  them now - the whole state, once }
procedure TZSEngine.SaveBehind;

  { the answers of the disk. Not PollResults: it would run an operation that waited for its backup }
  procedure Listen;
  var
    R: TStoreResult;
  begin
    while not IO.Idle and not IO.Finished do
      Sleep(5);
    while IO.PollResult(R) do
      if (R.Kind = sjAppend) and not R.Ok then
        FDiskBehind := True
      else if (R.Kind = sjSnapshotCommit) and R.Ok then
        FDiskBehind := False;
  end;

begin
  if (IO = nil) or (Writer = nil) or FReadOnly or (FPrimary <> nil) then
    Exit;
  Listen;
  if not FDiskBehind and not FRestoreUnsaved then
    Exit;
  FDiskBehind := True;
  DB.BeginSnapshot(Writer);
  while not DB.ContinueSnapshot(Writer, MaxInt) do ;
  Writer.CommitSnapshot(SNAP_ROUTINE, '');
  Listen;
  if FDiskBehind then
    raise EInOutError.Create('the last changes could not be saved (is the disk full?), the next start does not have them');
end;

procedure TZSEngine.FinishShutdown;
var
  S: LongInt;

  { an error in one step of the end must not keep the ones after it from running: a thread that goes on or a folder
    that stays locked would be in the way of the next engine of this process (/recompile) }
  procedure StepFailed(const Step: AnsiString; Ex: Exception);
  begin
    try
      ReportError('shutdown: ' + Step, Ex);
    except
    end;
  end;

begin
  EnterCriticalSection(StateLock);
  try
    try
      { a load the shutdown stopped (FLoadAborted) is read-only: nothing of it goes to the journal,
        and it never started the exchange with MySQL or the mirror }
      { the seconds on the names of the players still here (a leave writes them for the others) }
      if not FReadOnly then
        for S := 1 to MAX_PLAYERS do
          if Live[S].Active and Live[S].Human then
            NoteNameTime(S);
      { the records of deaths still open are complete up to now and go to the fight log }
      FightCloseAll(Self);
      { the last changes into the shared database (Engine = mysql), a few seconds at most }
      if SqlState <> nil then
        SqlShutdown(Self);
      { the fights still waiting for an account of the shared database go without it: nobody waits now }
      if SqlState <> nil then
        FightQueue.Settle(MonoMs + FL_HOLD_MS, @FightConfirmed, Self);
      if (Writer <> nil) and not FReadOnly then
      begin
        { The game thread waits for this (the script is unloaded), so only what is not on disk
          yet is written: the journal. A snapshot that is still being written is dropped; the
          next start reads the last complete one and replays the journal after it, on the
          engine thread. }
        if DB.SnapshotActive then
        begin
          if FSnapTag = SNAP_BACKUP then
            FBackupInFlight := False;
          DB.AbortSnapshot(Writer);
          { a backup the website asked for, a restore that was not saved yet }
          if FSnapTag = SNAP_MANUAL then
            WebAnswer(FBackupWebId, 'failed: the game stopped before the backup was written');
          if FSnapTag = SNAP_RESTORED then
            WebAnswer(FRestoreWebId, 'failed: ' + FRestoreWhat + ', but the game stopped before it was saved: ' +
              'it starts with the statistics of before the restore');
        end;
        DB.FlushJournal(Writer, True);
      end;
    except
      on Ex: Exception do
      begin
        ReportError('shutdown', Ex);
        { One more try before the writer goes: the journal leaves in portions, so it needs little
          memory, and what the first try did not hand over is still marked or in the buffer. }
        if (Writer <> nil) and not FReadOnly then
          try
            DB.FlushJournal(Writer, True);
          except
            on Ex2: Exception do
              ReportError('shutdown, second try', Ex2);
          end;
      end;
    end;
  finally
    LeaveCriticalSection(StateLock);
  end;
  { a demo cut or a playback being read stops now: the game thread waits for this shutdown }
  try
    DemoWorkCancel(True);
    DemoCutterStop;
  except
    on Ex: Exception do
      StepFailed('demos', Ex);
  end;
  { the answers to the website and the fights still waiting, FL_FINAL_MS at most }
  try
    MirrorLastStep(Self);
  except
    on Ex: Exception do
      StepFailed('the last step of the copy to MySQL', Ex);
  end;
  { its thread writes from FightQueue: it has to end whatever happened before }
  try
    MirrorShutdown(Self);
    ErrorSummary;
  except
    on Ex: Exception do
      StepFailed('the copy to MySQL', Ex);
  end;
  try
    SaveBehind;
  except
    on Ex: Exception do
      StepFailed('the statistics', Ex);
  end;
  try
    if IO <> nil then
      IO.StopAndWait;
  except
    on Ex: Exception do
      StepFailed('the disk', Ex);
  end;
  try
    FreeAndNil(Writer);
    FreeAndNil(FPrimary);
  except
    on Ex: Exception do
      StepFailed('the store', Ex);
  end;
  try
    FreeAndNil(IO);
  except
    on Ex: Exception do
      StepFailed('the data folder', Ex);
  end;
  try
    if Service <> nil then
      Service.StopAndWait;
    FreeAndNil(Service);
  except
    on Ex: Exception do
      StepFailed('mail and webhooks', Ex);
  end;
end;

{$I zs_engine_load.inc}
{$I zs_engine_actions.inc}

procedure TZSEngine.ProcessEvent(var E: TZSEvent);
var
  Old: LongInt;
begin
  if E.Tick > GameTick then
  begin
    GameTick := E.Tick;
    FTickMs := MonoMs;
  end
  { the server's tick counter started again at 0: the game time goes on from the new
    tick, everything that keeps a tick moved along; the tick of every second tells it }
  else if (E.Kind = zeTick) and (E.Tick < GameTick - TICK_WRAP_GAP) then
  begin
    Old := GameTick;
    GameTick := E.Tick;
    FTickMs := MonoMs;
    ShiftTicks(E.Tick - Old, True);
  end;
  DB.SetNow(Now);
  { every death of the tick that decided a survival round is in }
  if Match.RoundPending and (GameTick <> Match.RoundTick) then
    RoundSettle;
  if not (E.Kind in [zeSample, zeTick, zeShot, zeDamage, zeWeapon, zeGrenade, zeKnifeThrow, zeAmmo, zeHeal, zeBullet,
    zeLife]) then
    CrashTrail('event', Ord(E.Kind), E.Slot);
  case E.Kind of
    zeJoin: EvJoin(E);
    zeLeave: EvLeave(E);
    zeTeam: EvTeam(E);
    zeSteamAuth: EvSteamAuth(E);
    zeAdmin: EvAdmin(E);
    zeSpawn: EvSpawn(E);
    zeKill: EvKill(E);
    zeDamage: EvDamage(E);
    zeShot: EvShot(E);
    zeAmmo: EvAmmo(E);
    zeRealistic: EvRealistic(E);
    zeHeal: EvHeal(E);
    zeGrenade: EvGrenade(E);
    zeKnifeThrow: EvKnifeThrow(E);
    zeWeapon: EvWeapon(E);
    zeKit: EvKit(E);
    zeFlag: EvFlag(E);
    zeSample: EvSample(E);
    zeTick: EvTick(E);
    zeMapBefore: EvMapBefore(E);
    zeMapAfter: EvMapAfter(E);
    zePlayerScore: EvPlayerScore(E);
    zeVote: EvVote(E);
    zeRay: EvRay(E);
    zeTeamRequest: EvTeamRequest(E);
    zeMoveResult: EvMoveResult(E);
    zeIntegrity: EvIntegrity(E);
    zeMapList: EvMapList(E);
    zeBullet: EvBullet(E);
    zeLife: EvLife(E);
    zeBridge: EvBridge(E);
    zeCommand: EvCommand(E);
    zeReloadConfig: EvReloadConfig(E);
    zeClimb: EvClimb(E);
  end;
  { [Climb]: the events of a climber up to this tick are handled and his HUD line is published - the
    clock the game thread foretold (zs_climb_show) gives way to it. Not a tape: it comes with the tick
    it was cut at, before the events of that tick }
  if ClimbOn and SlotValid(E.Slot) and ((E.Kind = zeFlag) or (E.Kind = zeSpawn) or
     ((E.Kind = zeClimb) and (E.I[0] <> CL_TAPE))) then
    ShowHudAck(E.Slot, E.Tick);
end;

{$I zs_engine_timers.inc}

{ ---------------- output ---------------- }

procedure TZSEngine.Say(Slot: LongInt; const Text: AnsiString; Color: LongInt);
begin
  if (Slot <= 0) and WebAsk.Running and (WebAsk.Thread = GetCurrentThreadId) then
    WebLine(Text, Color)
  else if Slot <= 0 then
    WriteServer(Text)
  else if SlotValid(Slot) and Live[Slot].Human then
    EmitAction(NewAction(ACT_CONSOLE, Slot, Color, Text));
end;

procedure TZSEngine.Broadcast(const Text: AnsiString; Color: LongInt);
begin
  EmitAction(NewAction(ACT_BROADCAST, 0, Color, Text));
end;

procedure TZSEngine.WriteServer(const Text: AnsiString);
begin
  EmitAction(NewAction(ACT_WRITELN, 0, 0, Text));
end;

procedure TZSEngine.NotifyAdmins(const Text: AnsiString; Color: LongInt);
var
  S: LongInt;
begin
  WriteServer(Text);
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and Live[S].Admin then
      EmitAction(NewAction(ACT_CONSOLE, S, Color, Text));
end;

{ a HUD entry that only says how many points changed hands ("+22 pts", "-18 pts") }
function PlainPointsEntry(const T: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := (Length(T) >= 6) and (T[1] in ['+', '-']) and (Copy(T, Length(T) - 3, 4) = ' pts');
  if Result then
    for k := 2 to Length(T) - 4 do
      if not (T[k] in ['0'..'9']) then
        Exit(False);
end;

{ HudUntil keeps one entry per note of HudEvents; when HudEvents was set on its own, the missing
  entries are notes not shown yet }
procedure FitHudUntil(var X: TSlotExtra);
var
  k, n: LongInt;
begin
  n := Length(X.HudEvents);
  k := Length(X.HudUntil);
  if k = n then
    Exit;
  SetLength(X.HudUntil, n);
  while k < n do
  begin
    X.HudUntil[k] := 0;
    Inc(k);
  end;
end;

{ The notes on the HUD line: what happened since it was drawn last, and what it shows for
  [HUD] EventSeconds (RefreshHud draws it once a second). At most HUD_EVENTS_MAX: when they are
  full, a new note pushes out the oldest one that had its time on the HUD already (a plain points
  entry first - the points are on the same line anyway), else the oldest plain points entry, so a
  burst of kills still shows its "Triple kill!" or "RAMPAGE!" instead of the points of the first
  kill. }
procedure TZSEngine.HudEvent(Slot: LongInt; const Text: AnsiString);
var
  n, k, Pass, Drop: LongInt;
begin
  { !lastfight keeps what the HUD told the player: points, assists, feats }
  LastFightNote(Self, Slot, Text);
  if not SlotValid(Slot) or not Live[Slot].Human then
    Exit;
  FitHudUntil(Extra[Slot]);
  n := Length(Extra[Slot].HudEvents);
  if n >= HUD_EVENTS_MAX then
  begin
    Drop := -1;
    for Pass := 0 to 2 do
    begin
      for k := 0 to n - 1 do
        if ((Pass = 0) and (Extra[Slot].HudUntil[k] <> 0) and PlainPointsEntry(Extra[Slot].HudEvents[k])) or
           ((Pass = 1) and (Extra[Slot].HudUntil[k] <> 0)) or
           ((Pass = 2) and PlainPointsEntry(Extra[Slot].HudEvents[k])) then
        begin
          Drop := k;
          Break;
        end;
      if Drop >= 0 then
        Break;
    end;
    if Drop < 0 then
      Exit;
    k := Drop;
    while k < n - 1 do
    begin
      Extra[Slot].HudEvents[k] := Extra[Slot].HudEvents[k + 1];
      Extra[Slot].HudUntil[k] := Extra[Slot].HudUntil[k + 1];
      Inc(k);
    end;
    Extra[Slot].HudEvents[n - 1] := Text;
    Extra[Slot].HudUntil[n - 1] := 0;
    Exit;
  end;
  SetLength(Extra[Slot].HudEvents, n + 1);
  SetLength(Extra[Slot].HudUntil, n + 1);
  Extra[Slot].HudEvents[n] := Text;
  Extra[Slot].HudUntil[n] := 0;
end;

{$I zs_engine_logs.inc}

{ ---------------- identity host ---------------- }

procedure TZSEngine.Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt);
begin
  Say(Slot, Text, Color);
end;

procedure TZSEngine.Audit(const Text: AnsiString);
begin
  if Cfg.AdminAuditLog then
    AppendLog('audit.log', Text);
end;

procedure TZSEngine.ForceSpectator(Slot: LongInt);
var
  A: TZSAction;
begin
  if SlotValid(Slot) then
  begin
    { the script moved this player: it is not their own switch to the spectators }
    Live[Slot].ScriptTeamTick := GameTick;
    { the team they come back to (ReturnToGame) }
    if Live[Slot].Team <> TEAM_SPEC then
      FWantTeam[Slot] := Live[Slot].Team + 1;
    FBackTick[Slot] := 0;
    FHeld[Slot] := 1;
  end;
  A := NewAction(ACT_SETTEAM, Slot, 0, '');
  A.P1 := TEAM_SPEC;
  EmitAction(A);
end;

{ A player who waited among the spectators for the login or for Steam goes to the team they were on their way to: the
  one they played in, or the last one they picked meanwhile. Without a word to the others, and the game asks for it as
  for anybody's choice in the menu (TeamJoinAdvice), so the balance and [Climb] have their say. Whoever came to watch
  goes on watching. }
procedure TZSEngine.ReturnToGame(Slot: LongInt);
var
  A: TZSAction;
  T, Best, BestCount, Cnt, Teams, k: LongInt;
  S: LongInt;
  TeamNo: TBalTeamNos;
begin
  if not SlotValid(Slot) or not Live[Slot].Active then
    Exit;
  FHeld[Slot] := 0;
  if Live[Slot].Team <> TEAM_SPEC then
  begin
    { they were asked to the spectators a moment ago and are not there yet }
    FBackTick[Slot] := GameTick + 3 * TICKS_PER_SECOND;
    Exit;
  end;
  if FWantTeam[Slot] = 0 then
    Exit;
  Best := FWantTeam[Slot] - 1;
  FWantTeam[Slot] := 0;
  T := TEAM_BRAVO;
  if Match.GameStyle = GS_TM then
    T := TEAM_DELTA;
  if not TeamGame then
    Best := TEAM_NONE
  else if (Best < TEAM_ALPHA) or (Best > T) then
  begin
    { that team is none any more (another game mode meanwhile): the smallest of the teams in play (Teammatch: Charlie
      and Delta too when they are used), as the balance would see them }
    Teams := BalTeams(TeamNo);
    Best := TEAM_ALPHA;
    BestCount := MaxInt;
    for k := 0 to Teams - 1 do
    begin
      T := TeamNo[k];
      Cnt := 0;
      for S := 1 to MAX_PLAYERS do
        if Live[S].Active and (Live[S].Team = T) then
          Inc(Cnt);
      if Cnt < BestCount then
      begin
        BestCount := Cnt;
        Best := T;
      end;
    end;
  end;
  Live[Slot].ScriptTeamTick := GameTick;
  A := NewAction(ACT_SETTEAM, Slot, 0, '');
  A.P1 := Best;
  A.P3 := 1;
  EmitAction(A);
end;

{ somebody else has the slot }
procedure TZSEngine.ForgetWatcher(Slot: LongInt);
begin
  FHeld[Slot] := 0;
  InterlockedExchange(FTeamAsk[Slot], 0);
  FWantTeam[Slot] := 0;
  FBackTick[Slot] := 0;
end;

{ to a player who picked a team and has to watch still }
procedure TZSEngine.TellWatcher(Slot: LongInt);
var
  Where: AnsiString;
begin
  Where := 'into the game';
  if TeamGame and (FWantTeam[Slot] > TEAM_ALPHA) and (FWantTeam[Slot] <= TEAM_DELTA + 1) then
    Where := 'to ' + TeamTitle(FWantTeam[Slot] - 1);
  if Identity.Slots[Slot].Locked then
    Say(Slot, Format('Log in first: /login <password> - then you go %s at once.', [Where]), CLR_WARN)
  else
    Say(Slot, Format('Steam has not confirmed you yet: you go %s as soon as it does.', [Where]), CLR_WARN);
end;

{ who has to watch, for the game's thread, and the teams they picked since the last look }
procedure TZSEngine.WatchersPass;
var
  S, T: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
  begin
    FHeld[S] := Ord(Live[S].Active and Live[S].Human and Identity.MustWatch(S));
    if FTeamAsk[S] = 0 then
      Continue;
    T := InterlockedExchange(FTeamAsk[S], 0);
    if not Live[S].Active then
      Continue;
    FWantTeam[S] := T;
    if FHeld[S] <> 0 then
      TellWatcher(S)
    else if Live[S].Team = TEAM_SPEC then
      { they were let in just when they picked it }
      ReturnToGame(S);
  end;
end;

procedure TZSEngine.KickPlayer(Slot: LongInt; const Reason: AnsiString);
begin
  { the server needs a moment to drop the player: until then the slot counts for nothing - once the
    kick is on its way }
  if EmitAction(NewAction(ACT_KICK, Slot, 0, Reason)) and SlotValid(Slot) then
    Live[Slot].PendingKick := True;
end;

function TZSEngine.SubmitJob(const Job: TServiceJob): Boolean;
begin
  Result := (Service <> nil) and Service.Enqueue(Job);
end;

procedure TZSEngine.TellAdmins(const Text: AnsiString);
begin
  NotifyAdmins(Text, CLR_WARN);
end;

{ where the big texts of [Sprees] stand by default, on the layer of the admins' countdown }
procedure TZSEngine.BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt);
const
  CENTER_X = 427;   { as SpreeMessage }
  CHAR_W = 140;
  SCALE = 0.1;
var
  A: TZSAction;
  W: LongInt;
begin
  if not SlotValid(Slot) or not Live[Slot].Human then
    Exit;
  W := Round(Length(Text) * SCALE * CHAR_W);
  A := NewAction(ACT_BIGTEXT, Slot, CLR_GOOD, Text);
  A.P1 := Cfg.HudLayer + 1;
  A.P2 := Max(0, Min(CENTER_X - W div 2, 640 - W));
  A.P3 := 130;
  A.F1 := SCALE;
  A.F2 := Seconds * TICKS_PER_SECOND;
  EmitAction(A);
end;

procedure TZSEngine.AccountsJoined(FromId, IntoId: LongInt);
begin
  FightLogOp(FLOP_MERGE, FromId, IntoId);
end;

procedure TZSEngine.SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt);
var
  Idx: LongInt;
begin
  if not SlotValid(Slot) then
    Exit;
  Idx := DB.IndexOfId(NewProfileId);
  if DB.Valid(Idx) then
  begin
    Live[Slot].SessionStartPoints := DB.Profiles[Idx]^.Points;
    Live[Slot].SessionStartAttempts := DB.Profiles[Idx]^.ClimbAttempts;
    Live[Slot].SessionStartFinishes := DB.Profiles[Idx]^.ClimbFinishes;
    Live[Slot].MatchStartPoints := DB.Profiles[Idx]^.Points;
  end;
  Extra[Slot].HudText := '';
end;

procedure TZSEngine.NoteSessionPoints;
var
  S, Idx: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
  begin
    FPointsId[S] := 0;
    Idx := Identity.ProfileIndex(S);
    if SlotValid(S) and DB.Valid(Idx) then
    begin
      FPointsId[S] := DB.Profiles[Idx]^.ID;
      FPointsBefore[S] := DB.Profiles[Idx]^.Points;
    end;
  end;
end;

{ !session and the table of the match show the points won since the start: the start moves by what
  the change gave or took, the player's own gain stays }
procedure TZSEngine.KeepSessionPoints;
var
  S, Idx, Delta: LongInt;
begin
  for S := 1 to MAX_PLAYERS do
  begin
    if FPointsId[S] = 0 then
      Continue;
    Idx := Identity.ProfileIndex(S);
    if SlotValid(S) and DB.Valid(Idx) and (DB.Profiles[Idx]^.ID = FPointsId[S]) then
    begin
      Delta := DB.Profiles[Idx]^.Points - FPointsBefore[S];
      Inc(Live[S].SessionStartPoints, Delta);
      Inc(Live[S].MatchStartPoints, Delta);
    end;
    FPointsId[S] := 0;
  end;
end;

{ ---------------- helpers ---------------- }

function TZSEngine.SlotValid(Slot: LongInt): Boolean;
begin
  Result := (Slot >= 1) and (Slot <= MAX_PLAYERS) and Live[Slot].Active;
end;

function TZSEngine.HumansPlaying: LongInt;
begin
  Result := LiveHumansPlaying(Live);
end;

function TZSEngine.HumansOnline: LongInt;
var
  S: LongInt;
begin
  Result := 0;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and not Live[S].PendingKick then
      Inc(Result);
end;

{ Farming protection: statistics may also require a real line-up, for example two players per
  side in a team game or three in a free-for-all. Both limits are off by default. }
function TZSEngine.TeamsFilled: Boolean;
var
  S, T, Best, Second: LongInt;
  PerTeam: array[TEAM_ALPHA..TEAM_DELTA] of LongInt;
begin
  Result := True;
  if not TeamGame then
  begin
    if Cfg.MinFFAHumans > 0 then
      Result := HumansPlaying >= Cfg.MinFFAHumans;
    Exit;
  end;
  if Cfg.MinTeamPerSide <= 0 then
    Exit;
  for T := TEAM_ALPHA to TEAM_DELTA do
    PerTeam[T] := 0;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and (Live[S].Team >= TEAM_ALPHA) and (Live[S].Team <= TEAM_DELTA) then
      Inc(PerTeam[Live[S].Team]);
  Best := 0;
  Second := 0;
  for T := TEAM_ALPHA to TEAM_DELTA do
    if PerTeam[T] > Best then
    begin
      Second := Best;
      Best := PerTeam[T];
    end
    else if PerTeam[T] > Second then
      Second := PerTeam[T];
  { the two strongest teams must both be filled }
  Result := Second >= Cfg.MinTeamPerSide;
end;

function TZSEngine.StatsOn: Boolean;
begin
  { a climb server counts the runs (zs_engine_climb.inc), not the falls as selfkills }
  Result := FReady and (HumansPlaying >= Max(1, Cfg.MinHumansForStats)) and TeamsFilled and
    not (Cfg.ClimbEnabled and not Cfg.ClimbCountCombat);
end;

{ time alive and the longest life may ask for more players than the other statistics }
function TZSEngine.SurvivalOn: Boolean;
begin
  Result := StatsOn and (HumansPlaying >= Max(1, Cfg.MinHumansForSurvival));
end;

function TZSEngine.TeamGame: Boolean;
begin
  Result := IsTeamStyle(Match.GameStyle);
end;

function TZSEngine.RatingSystem: LongInt;
begin
  Result := DB.RatingSystem;
end;

function TZSEngine.CurrentFamily: LongInt;
begin
  Result := FamilyFor(Cfg, Match.GameStyle);
end;

{ realistic mode gives a player much less health, so an assist needs less damage there }
function TZSEngine.EffectiveMaxHealth: LongInt;
begin
  if Match.Realistic and (Cfg.MaxHealthRealistic > 0) then
    Result := Cfg.MaxHealthRealistic
  else
    Result := Cfg.MaxHealth;
end;

function TZSEngine.PlayerRank(Index: LongInt): LongInt;
begin
  Result := DB.Ranks[RANK_POINTS].RankOf(Index);
end;

{$I zs_engine_live.inc}

{ the league of an account, '' when leagues are off; during placement it says how many matches
  are still missing }
function TZSEngine.LeagueName(Index: LongInt): AnsiString;
begin
  if Cfg.LeaguesEnabled then
    Result := LeagueLabel(Index)
  else
    Result := '';
end;

{ the league whether or not it replaces the tier; during placement how many matches are missing }
function TZSEngine.LeagueLabel(Index: LongInt): AnsiString;
var
  P: PPlayerProfile;
begin
  Result := '';
  if not DB.Valid(Index) or (Cfg.RankTierCount <= 0) then
    Exit;
  P := DB.Profiles[Index];
  if (P^.LeagueTier <= 0) or (P^.LeagueTier > Cfg.RankTierCount) then
  begin
    if Cfg.LeaguePlacementMatches > 0 then
      Result := Format('Placement %d/%d', [Min(LeagueGames(Cfg, P^), Cfg.LeaguePlacementMatches),
        Cfg.LeaguePlacementMatches]);
    Exit;
  end;
  Result := Cfg.RankTiers[P^.LeagueTier - 1].Name;
  if Cfg.LeagueDivisions > 1 then
    Result := Result + ' ' + IntToStr(P^.LeagueDivision);
end;

function TZSEngine.TierName(Index: LongInt): AnsiString;
begin
  Result := LeagueName(Index);
  if Result = '' then
    Result := PlainTierName(Index);
end;

{ the tier of [Ranks] alone, also when leagues are on }
function TZSEngine.PlainTierName(Index: LongInt): AnsiString;
var
  T: LongInt;
begin
  Result := '';
  if not DB.Valid(Index) or (Cfg.RankTierCount <= 0) then
    Exit;
  T := TierIndex(Cfg, DB.Profiles[Index]^, PerformanceRating(DB.Profiles[Index]^, Match.GameStyle, Match.Survival,
    Match.FriendlyFire, Cfg.RatingMode), CurrentFamily, RatingSystem);
  if (T >= 0) and (T < Cfg.RankTierCount) then
    Result := Cfg.RankTiers[T].Name;
end;

{$I zs_engine_matrix.inc}
{$I zs_engine_visits.inc}
{$I zs_engine_events.inc}
{$I zs_engine_weapon_reload.inc}
{$I zs_engine_combat.inc}
{$I zs_engine_match.inc}
{$I zs_engine_admin.inc}
{$I zs_engine_hud.inc}
{$I zs_engine_api.inc}
{$I zs_engine_webops.inc}
{$I zs_engine_balance.inc}
{$I zs_engine_balance_moves.inc}
{$I zs_engine_balance_cmd.inc}
{$I zs_engine_balance_view.inc}
{$I zs_engine_webfiles.inc}
{$I zs_engine_webcmd.inc}
{$I zs_engine_staff.inc}
{$I zs_engine_mapvote.inc}
{$I zs_engine_climb.inc}
{$I zs_engine_climb_runs.inc}
{$I zs_engine_climb_ranking.inc}
{$I zs_engine_climb_zones.inc}
{$I zs_engine_climb_playback.inc}
{$I zs_engine_climb_hud.inc}
{$I zs_engine_climb_web.inc}
{$I zs_engine_climb_coop.inc}
{$I zs_engine_climb_season.inc}
{$I zs_engine_tele.inc}

end.
