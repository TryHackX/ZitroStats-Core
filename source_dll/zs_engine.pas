unit zs_engine;

{ The statistics engine.

  The game thread never does stats work: the ZS_Ev_* exports copy an event into a queue and
  return, ZS_Poll_Action hands back console lines, HUD texts and other output, and the
  ZS_API_* readers take the state lock for a moment. Everything else runs here:

    engine thread   applies events under the state lock, runs timers (identity, daily
                    balance, seasons, HUD, journal flushes, snapshots, backups)
    IO thread       all file writes (zs_store)
    service thread  password hashing, e-mail, HTTP (zs_service)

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
  { 7.5.0, the website's tab "Server data" (zs_engine_webops.inc): the archived seasons - empty ones
    removed and all numbered from 1, one removed (and the rest numbered again), the running one ended }
  OP_SEASON_FIX = 12;
  OP_SEASON_DELETE = 13;
  OP_SEASON_END = 14;
  { [Climb] SAVE: the most saves a player keeps ([Climb] SaveSlots) }
  CLIMB_SAVE_MAX = 50;
  { 7.9.0 (review PP-03, PP-07): what every command of the team balance answers on a climb server - [Climb] switches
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
    { 7.6.0: the messages of the website (zs_inbox; zs_mysql: InboxTick, InboxCommand): the number the asks of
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
    { the reload of the weapon in hand (zs_engine_reload.inc) }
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
    { 7.5.0: the row of zs_climb_decisions that asked for it (the website; 0 = an admin in the game): it
      hears "done:" or "failed:" at the end }
    WebId: Int64;
    { the backup made before it: the replays it removes go to the trash folder of that backup }
    BackupName: AnsiString;
    { the admins and the website were told how it ended (RunPendingOpGuarded) }
    Answered: Boolean;
  end;

  { 7.5.0: an answer to a row of zs_climb_decisions that comes after its first one (WebAnswer) }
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
    { 7.5.0: where the run started, and whether it is an attempt of the map already (ClimbTryAttempt) }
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

  { [Climb] AttemptsPerMinute (7.5.0): the attempts a player may still have counted - tokens, one back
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
    Paused: Boolean;   { 7.7.0: the game was paused during the run (CRF_PAUSED, as a solo run) }
    StartTick, LastTick, DropTick, DropSlot, Count, MapSerial, Ended, LastTicks: LongInt;
    Route: LongWord;
    Links: array of TCoopLink;
  end;

  { [Climb]: what the times of an account are worth (worked out from the boards, kept in memory) }
  TClimbAccount = record
    Pure, Save, Coop: Double;   { points of the PURE and the SAVE times, and the parts of coop runs }
    Maps, Records, Top3: LongInt;   { PURE: maps finished, records held, places 1-3 }
    SaveRecords, CoopRecords: LongInt;   { 7.9.0: the records of the SAVE and the COOP boards (their rankings' order) }
  end;

  { [MapVote] ListCommands (7.5.0): a public map list of the website (zs_web_lists), read by the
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

  { 7.14.0 (CMD-ZS-16): the counters of /zs_perf once a second }
  TPerfSample = record
    Ms, Events, Micros: Int64;
    Dropped: LongInt;
    Deferred: LongWord;
  end;

  TZSEngine = class(TIdentityHost)
  private
    FThread: TEngineThread;
    FEvents: TEventQueue;
    FInputClosed: LongInt;
    FEventsDropped: LongInt;
    FEventsShed: LongInt;      { 7.7.0: dropped because the queue was over EVENTS_SOFT_LIMIT / EVENTS_HARD_LIMIT }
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
    { 7.5.0: the website (zs_engine_webops.inc) - the row ClimbWebDecision answers now, the answers that
      come later, the row waiting for its manual backup, the list of the backups for the copy, when it
      was asked for and the day the backups last expired }
    FWebDecisionId: Int64;
    FWebAnswers: TWebAnswers;
    FBackupWebId: Int64;
    { 7.7.0: a restore of local files answers the website once its snapshot is on the disk (PollResults) }
    FRestoreWebId: Int64;
    FRestoreWhat: AnsiString;
    FRestoreSaving: Boolean;
    FRestoreUnsaved: Boolean;  { its snapshot failed: written again once a minute until it is on the disk }
    FDiskBehind: Boolean;      { a journal write failed: the files lack changes until the next whole snapshot }
    FBackupsJson: AnsiString;
    FBackupsListedMs: Int64;
    FExpireDay: LongInt;
    { 7.5.0: the tab "Game settings" - the keys of settings.ini for the copy (zs_server.settings), the time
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
    FBalPublished: TBalSnapshot;   { worker publication, protected by FBalLock }
    FBalSnap: TBalSnapshot;        { last snapshot acquired by the game thread }
    FJoinReqs: TBalExpectedArray;
    FJoinReqId: LongInt;
    FLoadMs: Int64;                 { how long loading the data took (the notice of a /recompile) }
    FScriptKept: Boolean;           { main.pas was loaded again while the library kept running }
    { [Bridges] (5.6): the map's walls for the rays, and what the game thread said it reads }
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
    FPlaces: LongInt;                  { Game.MaxPlayers, 0 = not known yet }
    FClimbAdvanceTick, FClimbMapTick: LongInt;
    { who may take that map change back with R: the only player, 0 = nobody }
    FClimbStaySlot: LongInt;
    { [Climb] WelcomeMaps: the maps whose files are there and the one picked last; since when nobody has been in a team
      (0 = somebody is), when somebody joined last, no new try before; a vote or an admin chose the map that runs }
    FWelcomeMaps: TStringArray;
    FWelcomeLast: AnsiString;
    FEmptySince, FJoinedAt, FWelcomeWait: Int64;
    FWelcomeHold: Boolean;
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
    FClimbRankedLater: Boolean;   { 7.5.0: ClimbRankedLater asked for a recount (ClimbRankedFlush) }
    FClimbGeoName, FClimbGeoHash, FClimbGeoJson: AnsiString;
    { 7.13.0: the tele sets (data/climb-teles.txt), the set of the map that runs and its state ('' none, on, off,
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
    { DeleteDemosWithoutRuns (5.8): the demos of the server seen from their start, with the captures made
      in each (<DataPath>climb/demo_caps.txt, a line "<demo><TAB><captures>"): only a demo seen whole
      without a capture is deleted, a demo never seen stays; the captures of the map that runs (made
      before its demo was found count as well) }
    FDemoCaps: TStringList;
    FDemoMapCaps: LongInt;
    { the website's map votes (MapRatingsSet): lower-case names, sorted; the object is
      mean-in-tenths shl 16 or the number of votes }
    FMapRatings: TStringList;
    { the map of the day (ClimbDayMap), its day, and when it was looked for in vain (MonoMs) }
    FDayMap: AnsiString;
    FDayMapDay: LongInt;
    FDayMapTried: Int64;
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

    { reloads: zs_engine_reload.inc }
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
    { the achievements of the accounts of a run after a decision about it (zs_engine_climb.inc) }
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

    { team balance: zs_engine_balance.inc }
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

    { commands and output: zs_engine_admin.inc }
    procedure EvCommand(var E: TZSEvent);
    procedure EvReloadConfig(var E: TZSEvent);
    function AdminCommand(Slot: LongInt; const W: TStringArray; Source: LongInt): Boolean;
    procedure Confirm(Slot: LongInt; const W: TStringArray; Source: LongInt);
    procedure AskConfirmation(Slot, Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt; const What: AnsiString;
      const Note: AnsiString = ''; const Note2: AnsiString = '');
    procedure RunPendingOp;
    { 7.5.0: RunPendingOp that stops with an exception still ends the operation (failed: for the website) }
    procedure RunPendingOpGuarded;
    procedure ClearPending;
    { the backup becomes the statistics (local: the files; mysql-primary: zs_game_records too); False:
      nothing changed, Msg says why }
    function RestoreBackup(const FileName: AnsiString; AdminSlot: LongInt; out Msg: AnsiString): Boolean;
    { 7.5.0, the website's tab "Server data": zs_engine_webops.inc }
    function WebOperation(Kind: LongInt; const Arg: AnsiString; IntArg, IntArg2: LongInt;
      const By, What: AnsiString): AnsiString;
    function BackupKnown(const Name: AnsiString): Boolean;
    function WebBackupNow(const By: AnsiString): AnsiString;
    function WebRestore(const FileName, By: AnsiString): AnsiString;
    function SeasonsRework(Apply, RemoveEmpty: Boolean; DeleteId: LongInt; const DeleteStart: AnsiString;
      out What: AnsiString): LongInt;
    function WebSeasonAction(const A, Value, Reason, By: AnsiString): AnsiString;
    { 7.5.3: /zs_merge from the website - Value "<#from>><#into>" }
    function WebMerge(const Value, By: AnsiString): AnsiString;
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

    { climb: zs_engine_climb.inc }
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
    function ClimbMode(S: LongInt): LongInt;
    function ClimbMapTeam: LongInt;
    function ClimbBotTeam: LongInt;
    function ClimbStartOk(Team: LongInt; X, Y: Single): Boolean;
    function ClimbAttemptToken(S, Tick: LongInt; Finish: Boolean): Boolean;
    procedure ClimbTryAttempt(S, Tick: LongInt; X, Y: Single; HasPos, Finish: Boolean);
    procedure EvClimb(var E: TZSEvent);
    procedure ClimbScheduleAdvance(S: LongInt);
    procedure ClimbStay(S: LongInt);
    procedure ClimbChangeMap(const Map: AnsiString);
    procedure ClimbAdvanceNow;
    procedure ClimbReadWelcomeMaps;
    procedure ClimbWelcomeSecond;
    procedure ClimbFinish(S, Ticks, FinishTick: LongInt);
    procedure ClimbOnFlag(S, Kind, FlagTeam, Tick: LongInt; X, Y: Single);
    procedure ClimbSecond(Paused: Boolean);
    procedure ClimbTimers(NowMs: Int64);

    { map vote: zs_engine_mapvote.inc }
    function MvEligible(S: LongInt): Boolean;
    procedure MvCount(out Yes, Voters: LongInt);
    function MvPasses(Yes, Voters: LongInt): Boolean;
    function MvCountText(Yes, Voters: LongInt): AnsiString;
    function MvCmdOn(Bit: LongInt): Boolean;
    function MvVoteKeys: AnsiString;
    procedure MvAction(Kind, P1: LongInt; const Text: AnsiString);
    procedure MvFinish(const Outcome, Line: AnsiString; Color: LongInt);
    procedure MvPass(const Line: AnsiString);
    procedure MvStart(Slot: LongInt; const Target: AnsiString; Key, Kind: LongInt);
    { the line of a vote that passed: "<map> won the vote (2/3)" or the flag reset's own }
    function MvWonLine(Yes, Voters: LongInt): AnsiString;
    { how a player votes in the vote that runs: a flag reset has no dialog of Soldat (no F12) }
    function MvKeysNow: AnsiString;
    function FlagVoteKeys: AnsiString;
    { 7.5.3: main.pas answered ACT_FLAG_RESET (FLAG_RESET): Done the flags put back, Asked those of the vote and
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
    { 7.12.0 [FightLog]: the fights waiting for the website's database and the operations on accounts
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
    { 7.14.0 (CMD-ZS-16): the last 61 samples, one a second, for /zs_perf delta }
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
    { [MapVote] ListCommands (7.5.0): the public map lists of the website, popular first, as the mirror
      thread last read them; WebListsState 0 = not read yet, 1 = read, 2 = they cannot be read (no
      table or no right: logged once, read again after /zs_reload) }
    WebLists: TWebMapLists;
    WebListsState: LongInt;
    WebListsTime: TDateTime;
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
    procedure KickPlayer(Slot: LongInt; const Reason: AnsiString); override;
    function SubmitJob(const Job: TServiceJob): Boolean; override;
    procedure SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt); override;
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
    function SnapshotBusy: Boolean;
    function BackupFileName(const Reason: AnsiString): AnsiString;
    function StatsOn: Boolean;
    { 7.12.0 [FightLog] (zs_engine_fight.inc): the log works on this server; an account took another number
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
    function ApiTopPlayerWait(Rank: LongInt; WithHwid: Boolean = False): AnsiString;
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
    function ClimbSeasonImprovement(Account, Mode, Ticks: LongInt; const Map: AnsiString): Boolean;
    function ClimbAccountOf(AccountId: LongInt): TClimbAccount;
    function ClimbAccountRank(AccountId, Mode: LongInt; out Points: Double): LongInt;
    { 7.9.0: the points and the records of an account on the board of a mode, what the climb rankings order by }
    procedure ClimbScore(AccountId, Mode: LongInt; out Points: Double; out Recs: LongInt);
    { 7.9.0: the board of the approved runs made since a time (!topday, !topweek, !topmonth), counted as a season's }
    function ClimbBoardSince(Since: TDateTime): TClimbSeasonEntries;
    function ClimbBoardOf(Since: TDateTime; KeepBest: Boolean): TClimbSeasonEntries;
    { the climbers of that board (Season: of the running season's, since its start) in its order, each with the runs, the
      records and the time his approved runs add up to: the lists of a period by a metric (!topdayby, !topseasonby) }
    function ClimbTotalsSince(Since: TDateTime; Season: Boolean): TClimbTotals;
    function ClimbRunInPeriod(R: PClimbRunRec; Since: TDateTime): Boolean;
    { 7.9.0: a replay the race marker or the trail of S can show for Kind is there, or is being read }
    function ClimbRaceHasReplay(S, Kind: LongInt): Boolean;
    { the difficulty the points of a map use: the admin's, the suggested one (AutoTier), else 1 }
    function ClimbTierOf(M: LongInt): LongInt;
    { [Climb] RankedMaps (7.5.0): the map (its index, -1 = no record of it) gives points }
    function ClimbMapScores(M: LongInt): Boolean;
    { the maps that give points changed (/climb_ranked, broken, the website): every account counted again }
    procedure ClimbRankedChanged;
    { the same once, a little later (7.5.0): ClimbRankedFlush does it after the decisions of a pass of the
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
    function ClimbReplayRun: LongInt;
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
    { 7.13.0 (zs_engine_tele.inc) }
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
    { 7.14.0 (!routeinfo): the route of the splits of this map now (as a run keeps it in RouteId) }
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
    { 7.4.0: the website resets the statistics of a map, or of all maps (a backup first) }
    function WebMapReset(All: Boolean; const MapName, By: AnsiString): AnsiString;
    { 7.5.0: the actions of the website's tab "Server data" (Handled = False: not one of them) }
    function WebServerAction(const A, MapName, Value, Reason, By: AnsiString; out Handled: Boolean): AnsiString;
    { the row ClimbWebDecision answers now (set by the copy around the call), and the answers that come
      after the first one (done:/failed:), taken by the copy for its next pass }
    property WebDecisionId: Int64 read FWebDecisionId write FWebDecisionId;
    procedure WebAnswer(Id: Int64; const Answer: AnsiString);
    function TakeWebAnswers(out A: TWebAnswers): Boolean;
    procedure WebOperationStop;
    { the list of the backups for the website (JSON, '' = not listed yet): zs_server.backups }
    property BackupsJson: AnsiString read FBackupsJson;
    { 7.5.0: the keys of settings.ini the website may change, as the parser reads the file now (JSON,
      '' = the file cannot be read; built again when the file changed): zs_server.settings; a change the
      website asks for (zs_settings_requests): the answer, and the keys changed (JSON) }
    function SettingsJsonNow: AnsiString;
    function WebSettingsRequest(const Admin, Hash, Payload: AnsiString; out Changes: AnsiString): AnsiString;
    property ClimbReviewPolicy: AnsiString read FReviewPolicy;
    property ClimbProtectionTicks: LongInt read FProtectionTicks;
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
    function MapVoteRequest(Slot: LongInt; const Target: AnsiString): LongInt;
    { 7.5.3, !resflag: a vote to put the flags back in their bases (a yes when that vote runs) }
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
    { the map of the day of a climb server ('' while none fits or the maps list is not known) and the best
      PURE runs of today on a map, one an account }
    function ClimbDayMap: AnsiString;
    function ClimbTodayBoard(const Map: AnsiString; Limit: LongInt): TIntArray;
    { the votes of the website for a map (zs_web_ratings, read by the mirror thread): their mean in
      tenths of the 1-10 score (0 = no votes) and their number }
    function MapRating(const MapName: AnsiString; out Votes: LongInt): LongInt;
    procedure MapRatingsSet(const Names: TStringArray; const Sums, Counts: TIntArray);
    { [MapVote] ShuffleMapList and /randomizemaplist: the maps list in a random order (mapslist_random.txt,
      loaded by main.pas); Info says how it went }
    function MapListShuffle(out Info: AnsiString): Boolean;
    function MapVoteCurrentMap: AnsiString;
    function MapVoteFolder: AnsiString;
    function MapVoteStartHint: AnsiString;
    function MapVoteSecondsLeft: LongInt;
    function MapVoteYesCount(out Voters: LongInt): LongInt;
    procedure MapVoteRescan(Asker: LongInt);
  end;

function NewEvent(Kind: TZSEventKind): TZSEvent;
function NewAction(Kind, Slot, Color: LongInt; const Text: AnsiString): TZSAction;
{ 7.9.0: the order of the climb rankings, as on the website: the points to a millionth (the website rounds their sum
  so), then the records of the mode, then the account number - one order and one place in every list }
function ClimbPointsKey(Points: Double): Int64;
function ClimbBefore(KeyA: Int64; RecsA, IdA: LongInt; KeyB: Int64; RecsB, IdB: LongInt): Boolean;
{ 7.9.0 (review PP-05): the first n accounts sorted into that order by their keys (ClimbPointsKey), records and
  numbers, each computed once by the caller; Tag moves with its account }
procedure ClimbSortAccounts(var Keys: array of Int64; var Recs, Ids, Tag: array of LongInt; n: LongInt);

var
  { how long the start waits for a data folder another process holds, and a snapshot that failed for the next try
    (the tests set less) }
  DataLockWaitMs: LongInt = 40000;
  SnapRetryMs: LongInt = 60000;

implementation

uses
  base64, zs_commands, zs_export, zs_crash, zs_mysql, zs_sqldb, zs_matrix, zs_bridge, zs_mem, zs_demo, zs_fixpoints,
  zs_setedit, zs_inbox;

{ the name of an operation (zs_engine_admin.inc): in the backup's file name, audit.log and the website }
function OpDescription(Kind: LongInt): AnsiString; forward;

function NewEvent(Kind: TZSEventKind): TZSEvent;
begin
  Result.Kind := Kind;
  Result.Tick := 0;
  Result.Slot := 0;
  Result.Slot2 := 0;
  Result.Serial := 0;
  Result.Serial2 := 0;
  FillChar(Result.I, SizeOf(Result.I), 0);
  FillChar(Result.F, SizeOf(Result.F), 0);
  Result.S1 := '';
  Result.S2 := '';
  Result.S3 := '';
  Result.S4 := '';
  Result.Tape := nil;
end;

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
  ClimbReadWelcomeMaps;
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
  { 7.7.0: Method = website - the outbox is in the database of the website tables }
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

{ ---------------- loading ---------------- }

{ <LogPath>not-saved.txt is there, with the reason, as long as nothing is saved: the monitor of the website reads it }
procedure TZSEngine.NoteNotSaved;
var
  Path: AnsiString;
begin
  if LogDir = '' then
    Exit;
  Path := StorePath(LogDir, 'not-saved.txt');
  if FReadOnly then
    WriteFileAtomic(Path, LoadMessage + LineEnding)
  else
  begin
    SysUtils.DeleteFile(Path);
    { while settings.ini could not be read LogPath was the built-in one }
    SysUtils.DeleteFile(ResolvePath('logs/zitrostats/not-saved.txt'));
  end;
end;

{ once to every admin who comes, or becomes one: nothing is saved, and why }
procedure TZSEngine.TellNotSaved;
var
  S: LongInt;
begin
  if not FReadOnly then
    Exit;
  for S := 1 to MAX_PLAYERS do
    if Live[S].Active and Live[S].Human and Live[S].Admin and not Extra[S].NotSavedTold then
    begin
      Extra[S].NotSavedTold := True;
      Say(S, 'Nothing is saved: ' + LoadMessage, CLR_BAD);
      Say(S, 'Correct it and restart the server; the console says more.', CLR_BAD);
    end;
end;

{ ZS_Shutdown came while the data loads (a /recompile in the first seconds after the start): the load
  stops between its steps, and what it read so far is never written or sent anywhere - the engine is
  read-only from here on. }
function TZSEngine.StopLoading: Boolean;
begin
  Result := FStopping;
  if Result and not FLoadAborted then
  begin
    FLoadAborted := True;
    FReadOnly := True;
    LoadMessage := 'loading was stopped by the shutdown';
  end;
end;

function TZSEngine.LoadPause: Boolean;
var
  Retry: LongInt;
begin
  LeaveCriticalSection(StateLock);
  try
    for Retry := 1 to 30 do
    begin
      if FStopping then
        Break;
      Sleep(100);
    end;
  finally
    EnterCriticalSection(StateLock);
  end;
  ReportShedEvents;
  Result := not StopLoading;
end;

const
  { the events wait in memory while the worker cannot take them (Engine = mysql-primary waits for its
    database at the start; an operation that holds the state). A 32-bit game process must not run out of memory
    for them: over the first limit the high-volume events (samples, shots) are dropped and counted, over the
    second everything but what keeps the players, their teams, the map and the admins right. An event takes
    about 180 bytes: the first limit is about 35 MB (a stall of minutes on a full server; the 100010 samples
    of test_fix_ws2 ZSE1-09 all stay), a full queue about 90 MB. What the website shows live is about 1.5 KB an
    event and worth nothing a second later: it goes first, over EVENTS_WEB_LIMIT, and is no loss to count. }
  EVENTS_WEB_LIMIT = 2000;
  EVENTS_SOFT_LIMIT = 200000;
  EVENTS_HARD_LIMIT = 500000;

{ 7.7.0: the console hears of events PushEvent dropped over the limits of the queue (on the worker, never on
  the game thread): once when it starts and again for every further 10000 }
procedure TZSEngine.ReportShedEvents;
var
  Shed: LongInt;
begin
  Shed := InterlockedCompareExchange(FEventsShed, 0, 0);
  if (Shed = 0) or ((FShedReported > 0) and (Shed - FShedReported < 10000)) then
    Exit;
  FShedReported := Shed;
  WriteServer(Format('[ZitroStats] WARNING: %d events dropped so far: %d waited in memory while the statistics ' +
    'could not take them (see the database messages above)', [Shed, FEvents.Pending]));
  Audit(Format('events: %d dropped over the queue limit (%d / %d)', [Shed, EVENTS_SOFT_LIMIT, EVENTS_HARD_LIMIT]));
end;

procedure TZSEngine.LoadData;
var
  St: TStoreState;
  Info: TStoreLoadInfo;
  Res: TStoreLoadResult;
  L: TStringList;
  k: LongInt;
  Migrated: Boolean;
  SR: TSearchRec;
  QueueDir: AnsiString;
  LastError: AnsiString;
  Since: Int64;
begin
  LastError:='';
  if StopLoading then
    Exit;
  EnsureDir(DataDir);
  if LogDir <> '' then
    EnsureDir(LogDir);
  { it is not known where the statistics belong: the files are read to show what they hold, but nothing is saved,
    imported or replaced by a backup }
  if Cfg.NoSave <> '' then
  begin
    FReadOnly := True;
    LoadMessage := Cfg.NoSave;
    WriteServer('[ZitroStats] ERROR: ' + LoadMessage + '. Statistics are NOT saved: correct settings.ini (or its ' +
      'rights) and restart the server.');
  end;
  IO := TStoreIO.Create(DataDir, Cfg.SnapshotFile, Cfg.JournalFile);
  { the server before this one may be ending still. mysql-primary waits for the folder as long as for its database:
    without either there is nothing to show }
  if (IO.LockError <> '') and not FReadOnly then
  begin
    WriteServer('[ZitroStats] WARNING: ' + IO.LockError + '. ZitroStats waits for it; until then nothing is loaded ' +
      'and nothing is saved.');
    Since := MonoMs;
    repeat
      if not LoadPause then
        Exit;
      FreeAndNil(IO);
      IO := TStoreIO.Create(DataDir, Cfg.SnapshotFile, Cfg.JournalFile);
    until (IO.LockError = '') or ((Cfg.MySQLEngine <> MYSQL_PRIMARY) and (MonoMs - Since >= DataLockWaitMs));
    if IO.LockError <> '' then
    begin
      FReadOnly := True;
      LoadMessage := IO.LockError;
      WriteServer('[ZitroStats] ERROR: ' + IO.LockError + ' - statistics are NOT saved');
    end;
  end;

  if (Cfg.MySQLEngine = MYSQL_PRIMARY) and (Cfg.NoSave = '') then begin
    repeat
      FPrimary:=TPrimaryStore.Create(DataDir,Cfg);
      try
        FPrimary.Open(St,DataDir,Cfg,@FStopping);
        Break;
      except on Ex:Exception do begin
        ClearStoreState(St); FreeAndNil(FPrimary);
        if not FStopping and (LastError<>Ex.Message) then begin
          LastError:=Ex.Message;
          WriteServer('[ZitroStats] Waiting for authoritative SQL: '+LastError);
        end;
      end; end;
    until not LoadPause;
    if StopLoading then begin ClearStoreState(St); Exit; end;
    DB.TakeState(St);
    repeat
      try Identity.OpenDirectory(FPrimary.StoreEpoch); Break;
      except on Ex:Exception do begin
        if LastError<>Ex.Message then begin
          LastError:=Ex.Message;
          WriteServer('[ZitroStats] Waiting for the shared account directory: '+LastError);
        end;
      end; end;
    until not LoadPause;
    if StopLoading then Exit;
    Writer:=TStoreWriter.Create(IO,StoreHighestGen(DataDir,Cfg.SnapshotFile,Cfg.JournalFile));
    Writer.JournalSink:=@FPrimary.Queue;
    WriteServer(Format('[ZitroStats] SQL ServerID %d loaded %d profiles and %d maps',[Cfg.MySQLServerID,DB.LiveProfiles,DB.MapCount]));
  end else begin
  Migrated := False;
  Res := StoreLoad(DataDir, Cfg.SnapshotFile, Cfg.JournalFile, St, Info);
  FLoadInfo := Info;
  L := TStringList.Create;
  try
    L.Text := Info.Messages;
    for k := 0 to L.Count - 1 do
      if Trim(L[k]) <> '' then
        WriteServer('[ZitroStats] storage: ' + L[k]);
  finally
    L.Free;
  end;
  if StopLoading then
    Exit;

  case Res of
    slLoaded:
      begin
        DB.TakeState(St);
        WriteServer(Format('[ZitroStats] %d accounts, %d maps loaded (snapshot %d + %d journal records)',
          [DB.LiveProfiles, DB.MapCount, Int64(Info.SnapshotGen), Info.JournalRecords]));
        { a date more than a day ahead (the clock was wrong when it was written) makes the next
          routine snapshot due }
        if Info.SnapshotCreated > Now + 1 then
          FSnapshotAgeMs := Int64(3650) * 86400000
        else if Info.SnapshotCreated > 0 then
          FSnapshotAgeMs := Round(EnsureRange(Now - Info.SnapshotCreated, 0.0, 3650.0) * 86400000.0);
      end;
    slEmpty:
      if not Info.NewerFormat and not StopLoading and (Cfg.NoSave = '') then
        Migrated := MigrateLegacy(St);
    slFailed:
      begin
        FReadOnly := True;
        FLoadFailed := (Cfg.NoSave = '') and (Info.Unread = '');
        if FLoadFailed then
          LoadMessage := 'the database could not be read';
        if Info.Unread = '' then
          WriteServer('[ZitroStats] ERROR: the database in ' + DataDir +
            ' could not be read. Statistics are NOT saved until it is repaired or restored.');
        if FLoadFailed and Cfg.RestoreOnDamage and (IO.LockError = '') and not Info.NewerFormat and not StopLoading and
           AutoRestoreBackup then
        begin
          FReadOnly := False;
          FLoadFailed := False;
        end
        else if FLoadFailed and not Info.NewerFormat then
          WriteServer('[ZitroStats] an admin can load a backup with /zs_backups and /zs_restore <file>.');
      end;
  end;
  { a file that is there and cannot be opened is not damaged: no backup takes its place, and nothing is saved over
    what it holds }
  if Info.Unread <> '' then
  begin
    FReadOnly := True;
    if Cfg.NoSave = '' then
      LoadMessage := 'cannot open ' + Info.Unread + ' in the data folder';
    WriteServer('[ZitroStats] ERROR: cannot open ' + Info.Unread + ' in ' + DataDir + ' (its rights, or another ' +
      'program holds it). Statistics are NOT saved: correct it and restart the server.');
  end;
  { a database of a newer ZitroStats is never overwritten or replaced by a backup of this older
    library, whatever else could be read: the statistics stay off until the newer one runs }
  if Info.NewerFormat then
  begin
    FReadOnly := True;
    if Cfg.NoSave = '' then
      LoadMessage := 'the database was written by a newer ZitroStats';
    WriteServer('[ZitroStats] ERROR: the database in ' + DataDir + ' was written by a newer ZitroStats. ' +
      'Statistics are NOT saved: use main.pas and zitrostats_dll of that release.');
  end;
  { A data folder that ran with Engine = mysql-primary keeps its statistics in SQL: the files here
    are the last backup made then (without one, they are from before), and what would be saved on top of
    them now would be lost again on the way back to SQL. The statistics stay off until Engine is
    mysql-primary again, or the queue folder is renamed to go back to these files on purpose. }
  if not FReadOnly then
  begin
    QueueDir := '';
    if FindFirst(IncludeTrailingPathDelimiter(DataDir) + 'sql-queue-*', faDirectory, SR) = 0 then
    try
      repeat
        if (SR.Attr and faDirectory <> 0) and
           FileExists(IncludeTrailingPathDelimiter(DataDir) + SR.Name + PathDelim + 'origin') then
          QueueDir := IncludeTrailingPathDelimiter(DataDir) + SR.Name;
      until (QueueDir <> '') or (FindNext(SR) <> 0);
    finally
      FindClose(SR);
    end;
    if QueueDir <> '' then
    begin
      FReadOnly := True;
      LoadMessage := 'this data folder ran with Engine = mysql-primary';
      WriteServer('[ZitroStats] ERROR: ' + QueueDir + ' shows that this server ran with Engine = ' +
        'mysql-primary: its statistics are in SQL and the files here are as old as its last backup. Statistics are ' +
        'NOT saved. Set Engine = mysql-primary again, or rename that folder to go back to these files on purpose.');
    end;
  end;

  if StopLoading then
    Exit;
  if not FReadOnly and (Writer = nil) then
  begin
    KeepBadFiles(Info);
    { the journals replayed after the snapshot count towards CompactJournalMB as if this run had
      written them (their headers aside) }
    Writer := TStoreWriter.Create(IO, Info.MaxGen, Info.JournalBytes - Int64(Info.JournalFiles) * STORE_HEADER_SIZE);
    if Migrated or (Res = slEmpty) then
    begin
      { store the imported or fresh database before the first change }
      DB.BeginSnapshot(Writer);
      while not DB.ContinueSnapshot(Writer, MaxInt) do ;
      Writer.CommitSnapshot(SNAP_ROUTINE, '');
    end;
  end;

  { Engine = mysql: the shared database replaces what the files hold, and the files keep a copy }
  if StopLoading then
    Exit;
  if (Cfg.MySQLEngine = MYSQL_SHARED) and not FReadOnly and (Writer <> nil) then
    if SqlStart(Self) then
      StartSnapshot(SNAP_ROUTINE, '');
  end;
  LoadSuspects;
  BalLoadHistory;
  UpdateLeagues(DB, Cfg);
  if SeasonDue(DB, Cfg) and (DB.Server.SeasonId <= 0) and (SqlState = nil) then
    StartSeason(DB, Cfg);
end;

{ the files with records the state lacks (they do not decode, or stand behind a damaged place): the next snapshots leave
  those out and the journals go, so the files are copied aside first. Once: a restart before the next snapshot finds
  the same files again }
procedure TZSEngine.KeepBadFiles(const Info: TStoreLoadInfo);
var
  Bad, Copies: TStringList;
  i, k: LongInt;
  Names, Lost: AnsiString;
begin
  if Info.BadFiles = '' then
    Exit;
  Names := '';
  Lost := '';
  Bad := TStringList.Create;
  try
    Bad.Text := Info.BadFiles;
    for i := 0 to Bad.Count - 1 do
    begin
      Names := Names + ' ' + ExtractFileName(Bad[i]);
      Copies := ListFiles(DataDir, ExtractFileName(Bad[i]) + '.damaged-*');
      k := Copies.Count - 1;
      while (k >= 0) and (FileSizeOf(StorePath(DataDir, Copies[k])) <> FileSizeOf(Bad[i])) do
        Dec(k);
      Copies.Free;
      if (k < 0) and not CopyFileDurable(Bad[i], Bad[i] + '.damaged-' + FormatDateTime('yyyymmdd-hhnnss', Now)) then
        Lost := Lost + ' ' + ExtractFileName(Bad[i]);
    end;
  finally
    Bad.Free;
  end;
  Names := 'damaged data were left out, in' + Names;
  if Info.BadRecords > 0 then
    Names := Names + Format(' (%d record(s))', [Info.BadRecords]);
  if Lost = '' then
    Names := Names + '; the files are kept as *.damaged-<date>'
  else
    Names := Names + '; NOT kept as *.damaged-<date>:' + Lost;
  WriteServer('[ZitroStats] WARNING: ' + Names);
  Audit('load: ' + Names);
end;

{ Files that could not be read are renamed, never deleted, so they can still be repaired or examined after the
  server has continued from a backup, and Backup takes the place of the snapshot at once: a crash before the next
  snapshot is on the disk must not leave a folder that looks like a new server's. The damaged snapshot goes last, when
  the copy lies ready as .tmp - which a start reads as well. }
procedure TZSEngine.ArchiveDamagedFiles(const Backup: AnsiString);
var
  L: TStringList;
  k, c: LongInt;
  Stamp, Path, Base, Ext, Name, Gen, Failed: AnsiString;
  Journal, Ready: Boolean;
begin
  Stamp := '.damaged-' + FormatDateTime('yyyymmdd-hhnnss', Now);
  { a file another program holds open cannot be renamed: it is named in the console, and the
    store never empties or replays such a journal }
  Failed := '';
  Path := StorePath(DataDir, Cfg.SnapshotFile);
  if FileExists(Path + '.prev') and not RenameFile(Path + '.prev', Path + '.prev' + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path + '.prev');
  if FileExists(Path + '.tmp') and not RenameFile(Path + '.tmp', Path + '.tmp' + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path + '.tmp');
  { Engine = mysql: what waited for the shared database belonged to those files }
  Path := StorePath(DataDir, ChangeFileExt(Cfg.SnapshotFile, '.shared'));
  if FileExists(Path) and not RenameFile(Path, Path + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path);
  { Journals are named <base>.<generation><extension> (JournalFileName in zs_store), and only they
    are renamed: <base>.* alone also takes the lock file this server holds (zitrostats.lock -
    renamed on Linux, it lets a second server lock the same folder) and the files renamed above. }
  Ext := ExtractFileExt(Cfg.JournalFile);
  if Ext = '' then
    Ext := '.journal';
  Base := ChangeFileExt(ExtractFileName(Cfg.JournalFile), '');
  L := ListFiles(DataDir, Base + '.*' + Ext);
  Ready := True;
  try
    for k := 0 to L.Count - 1 do
    begin
      Name := L[k];
      Gen := Copy(Name, Length(Base) + 2, Length(Name) - Length(Base) - 1 - Length(Ext));
      Journal := (Gen <> '') and SameText(Copy(Name, 1, Length(Base) + 1), Base + '.') and
        SameText(Copy(Name, Length(Name) - Length(Ext) + 1, Length(Ext)), Ext);
      for c := 1 to Length(Gen) do
        if not (Gen[c] in ['0'..'9']) then
          Journal := False;
      if Journal then
        if not RenameFile(StorePath(DataDir, Name), StorePath(DataDir, Name) + Stamp) then
        begin
          Failed := Failed + ' ' + Name;
          { the next start would replay it over the backup }
          Ready := False;
        end;
    end;
  finally
    L.Free;
  end;
  Path := StorePath(DataDir, Cfg.SnapshotFile);
  Ready := Ready and CopyFileDurable(Backup, Path + '.tmp');
  if FileExists(Path) and not RenameFile(Path, Path + Stamp) then
    Failed := Failed + ' ' + ExtractFileName(Path)
  else if Ready then
    ReplaceFile(Path + '.tmp', Path);
  WriteServer('[ZitroStats] the unreadable files were renamed to *' + Stamp);
  if Failed <> '' then
    WriteServer('[ZitroStats] WARNING: could not rename (held open by another program?):' + Failed);
end;

{ a backup takes the place of a database that could not be read: the numbers given out since that backup are never given
  out again (replays, fights and the rows of the website carry them). The damaged files told some of them; the rest is
  covered by a margin }
procedure TZSEngine.SkipNumbers(var S: TServerRecords);
const
  MARGIN = 1000;
begin
  S.NextProfileID := Max(S.NextProfileID, FLoadInfo.NextProfile) + MARGIN;
  S.NextMapID := Max(S.NextMapID, FLoadInfo.NextMap) + MARGIN;
  S.ClimbNextRun := Max(S.ClimbNextRun, FLoadInfo.NextRun) + MARGIN;
end;

{ Newest backup first: the first one that reads completely becomes the live database. }
function TZSEngine.AutoRestoreBackup: Boolean;
var
  L: TStringList;
  St: TStoreState;
  Info: TStoreLoadInfo;
  k: LongInt;
begin
  Result := False;
  L := ListBackups(BackupDir);
  try
    for k := L.Count - 1 downto 0 do
    begin
      if not StoreLoadFile(StorePath(BackupDir, L[k]), St, Info) then
      begin
        WriteServer('[ZitroStats] backup ' + L[k] + ' cannot be read either, trying an older one.');
        Continue;
      end;
      ArchiveDamagedFiles(StorePath(BackupDir, L[k]));
      SkipNumbers(St.Server);
      DB.TakeState(St);
      { the raised numbers go into the journal, before the snapshot }
      DB.TouchServer;
      { above the number of the backup too: a start reads the snapshot with the highest one first }
      Writer := TStoreWriter.Create(IO, Max(Int64(FLoadInfo.MaxGen), Int64(Info.SnapshotGen)));
      DB.BeginSnapshot(Writer);
      while not DB.ContinueSnapshot(Writer, MaxInt) do ;
      Writer.CommitSnapshot(SNAP_ROUTINE, '');
      LoadMessage := 'the damaged database was replaced by backup ' + L[k];
      WriteServer(Format('[ZitroStats] %d accounts restored from backup %s, statistics are saved again.',
        [DB.LiveProfiles, L[k]]));
      if Info.BadRecords > 0 then
      begin
        WriteServer(Format('[ZitroStats] WARNING: %d damaged record(s) of that backup were left out.', [Info.BadRecords]));
        Audit(Format('load: %d damaged record(s) of backup %s were left out', [Info.BadRecords, L[k]]));
      end;
      Exit(True);
    end;
  finally
    L.Free;
  end;
end;

function TZSEngine.MigrateLegacy(var St: TStoreState): Boolean;
var
  Path, Err: AnsiString;
  Profiles: TProfilePtrArray;
  Maps: TMapProfileArray;
  Count, Version, NextId, Reassigned, NextMap, k: LongInt;
  Phantoms: Int64;
  Imported: Boolean;
begin
  Result := False;
  ClearStoreState(St);

  Path := ResolvePath(Cfg.LegacyAccountsBin);
  if FileExists(Path) then
  begin
    if not LegacyLoadAccountsBin(Path, Profiles, Count, Version, Err) then
    begin
      FReadOnly := True;
      LoadMessage := Err;
      WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err +
        '. Nothing was written; fix or remove the file and restart.');
      DB.TakeState(St);
      Exit;
    end;
    if Err <> '' then
      WriteServer('[ZitroStats] import: ' + Err);
    WriteServer(Format('[ZitroStats] imported %d accounts from %s (format v%d)', [Count, Path, Version]));
  end
  else
  begin
    Path := ResolvePath(Cfg.LegacyAccountsDb);
    if FileExists(Path) then
    begin
      if not LegacyImportAccountsDb(Path, Profiles, Count, Err) then
      begin
        FReadOnly := True;
        LoadMessage := Err;
        WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err);
        DB.TakeState(St);
        Exit;
      end;
      { an import that worked may still say what it left out ("trailing lines ignored") }
      if Err <> '' then
        WriteServer('[ZitroStats] import: ' + Err);
      WriteServer(Format('[ZitroStats] imported %d accounts from %s', [Count, Path]));
    end
    else
      Count := 0;
  end;
  if Count > 0 then
  begin
    LegacyAssignProfileIds(Profiles, Count, NextId, Reassigned);
    if Reassigned > 0 then
      WriteServer(Format('[ZitroStats] import: %d duplicate or invalid account ids replaced', [Reassigned]));
    St.Profiles := Profiles;
    St.ProfileCount := Count;
    St.Server.NextProfileID := NextId;
    Result := True;
  end;

  Path := ResolvePath(Cfg.LegacyMapsBin);
  Count := 0;
  { 7.7.0: a maps file that is there but cannot be read stops the import as the accounts file does. Before,
    the maps started empty and the first snapshot ended the migration for good: the repaired file was never
    read again. }
  if not FileExists(Path) then
    Path := ResolvePath(Cfg.LegacyMapsDb);
  if FileExists(Path) then
  begin
    if SameFileName(Path, ResolvePath(Cfg.LegacyMapsBin)) then
      Imported := LegacyLoadMapsBin(Path, Maps, Count, Version, Err)
    else
      Imported := LegacyImportMapsDb(Path, Maps, Count, Err);
    if not Imported then
    begin
      FReadOnly := True;
      LoadMessage := Err;
      WriteServer('[ZitroStats] ERROR: import of ' + Path + ' failed: ' + Err +
        '. Nothing was written; fix or remove the file and restart.');
      ClearStoreState(St);
      DB.TakeState(St);
      Exit(False);
    end;
    if Err <> '' then
      WriteServer('[ZitroStats] import: ' + Err);
    WriteServer(Format('[ZitroStats] imported %d maps from %s', [Count, Path]));
  end;
  if Count > 0 then
  begin
    LegacyAssignMapIds(Maps, Count, NextMap, Reassigned);
    St.Maps := Maps;
    St.MapCount := Count;
    St.Server.NextMapID := NextMap;
    for k := 0 to Count - 1 do
      St.Maps[k].LoadCount := St.Maps[k].ActiveMapPlays;
    Result := True;
  end;

  Path := ResolvePath(Cfg.LegacyServerRecords);
  if LegacyImportServerRecords(Path, St.Server, Phantoms) then
  begin
    WriteServer(Format('[ZitroStats] imported server records from %s (%d double-counted matchups removed)',
      [Path, Phantoms]));
    Result := True;
  end;
  DB.TakeState(St);
end;

{ ---------------- queues ---------------- }

function TZSEngine.GetEventsQueued: LongInt;
begin
  Result := FEvents.Pending;
end;

procedure TZSEngine.PushEvent(const E: TZSEvent);
var
  Event: TZSEvent;
  Waiting: LongInt;
begin
  if InterlockedCompareExchange(FInputClosed, 0, 0) <> 0 then begin
    InterlockedIncrement(FEventsDropped);
    Exit;
  end;
  Waiting := FEvents.Pending;
  if (Waiting >= EVENTS_WEB_LIMIT) and (E.Kind = zeClimb) and
     ((E.I[0] = CL_WEB_FRAMES) or (E.I[0] = CL_WEB_OBJECTS)) then
    Exit;
  if (Waiting >= EVENTS_SOFT_LIMIT) and
     ((E.Kind in [zeSample, zeTick, zeShot, zeBullet, zeRay, zeAmmo, zeLife, zeHeal, zeDamage, zeGrenade,
       zeKnifeThrow, zeWeapon, zeKit]) or
      ((Waiting >= EVENTS_HARD_LIMIT) and not (E.Kind in [zeJoin, zeLeave, zeTeam, zeSteamAuth, zeTeamRequest,
       zeMoveResult, zeMapBefore, zeMapAfter, zeCommand, zeAdmin, zeAuthResult, zeMailResult, zeReloadConfig,
       zeShutdown, zeBridge]))) then
  begin
    InterlockedIncrement(FEventsDropped);
    InterlockedIncrement(FEventsShed);
    Exit;
  end;
  Event := E;
  if (E.Kind in [zeJoin, zeLeave]) and (E.Slot >= 1) and (E.Slot <= MAX_PLAYERS) then
    Event.Serial := LongWord(InterlockedIncrement(FInputSession[E.Slot]));
  FEvents.Push(Event);
end;

{ False when the action was dropped: text above its limits (ACTION_LIMIT, SLOT_TEXT_LIMIT) }
function TZSEngine.EmitAction(const A: TZSAction): Boolean;
var
  n, i, Own: LongInt;
begin
  CrashTrail('emit', A.Kind, A.Slot);
  Result := False;
  { the player a console line or a big text is for, 0 = none }
  Own := 0;
  if (A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT]) and (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) then
    Own := A.Slot;
  EnterCriticalSection(FActionLock);
  try
    if A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT, ACT_BROADCAST, ACT_WRITELN] then
    begin
      if FPendingActions >= ACTION_LIMIT then
        Exit;
      if (Own > 0) and (FSlotText[Own] >= SLOT_TEXT_LIMIT) then
        Exit;
    end;
    if FActionCount >= Length(FActions) then
    begin
      { move what is still waiting to the front; the places the paced output already took
        (Kind 0) go }
      n := 0;
      FillChar(FStreamHead, SizeOf(FStreamHead), 0);
      FillChar(FStreamTail, SizeOf(FStreamTail), 0);
      for i := 0 to FActionCount - 1 do
        if FActions[i].Kind <> ACT_NONE then
        begin
          if i <> n then
            FActions[n] := FActions[i];
          LinkAction(n);
          Inc(n);
        end;
      for i := n to FActionCount - 1 do
      begin
        FActions[i].Kind := ACT_NONE;
        FActions[i].Text := '';
      end;
      FActionCount := n;
      if FActionCount >= Length(FActions) - Length(FActions) div 4 then
        SetLength(FActions, Length(FActions) * 2 + 256);
    end;
    FActions[FActionCount] := A;
    FActions[FActionCount].SlotSession := -1;
    if (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) and (A.Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT,
      ACT_KICK, ACT_MOVE, ACT_SETTEAM, ACT_CLIMB_RESPAWN, ACT_CLIMB_SPAWNPOS]) then
      FActions[FActionCount].SlotSession := FEngineSession[A.Slot];
    LinkAction(FActionCount);
    Inc(FActionCount);
    Inc(FPendingActions);
    if Own > 0 then
      Inc(FSlotText[Own]);
    Result := True;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;

{ which queue an action waits in: every player has one, so the output of one player keeps its
  order; lines to everybody and to the console share one, ray casts have one, and the settings
  of the score guard are never held back }
procedure TZSEngine.LinkAction(Index: LongInt);
var
  Stream, Tail: LongInt;
begin
  Stream := PaceStream(FActions[Index]);
  Tail := FStreamTail[Stream];
  if Tail = 0 then FStreamHead[Stream] := Index + 1
  else FActions[Tail - 1].NextInStream := Index + 1;
  FActions[Index].NextInStream := 0;
  FStreamTail[Stream] := Index + 1;
end;

function TZSEngine.PaceStream(const A: TZSAction): LongInt;
begin
  case A.Kind of
    ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT, ACT_KICK, ACT_SETTEAM, ACT_MOVE:
      if (A.Slot >= 1) and (A.Slot <= MAX_PLAYERS) then
        Result := A.Slot
      else
        Result := 0;
    ACT_BROADCAST, ACT_WRITELN:
      Result := PACE_SERVER_TEXT;
    ACT_RAYCAST:
      Result := PACE_RAY_STREAM;
  else
    Result := PACE_STREAMS;
  end;
end;

{ may this action still go out in this tick; if so, it is counted }
function TZSEngine.PaceAllows(const A: TZSAction; Stream: LongInt): Boolean;
begin
  Result := False;
  case A.Kind of
    ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT:
      begin
        if (FPaceLines >= PACE_LINES) or (FPaceSlotLines[Stream] >= PACE_PLAYER_LINES) then
          Exit;
        Inc(FPaceLines);
        Inc(FPaceSlotLines[Stream]);
      end;
    { a kick rewrites the ban lists and runs every script's OnLeave: counted like a move }
    ACT_MOVE, ACT_SETTEAM, ACT_KICK:
      begin
        if FPaceMoves >= PACE_MOVES then
          Exit;
        Inc(FPaceMoves);
      end;
    ACT_BROADCAST:
      begin
        if FPaceBroadcasts >= PACE_BROADCASTS then
          Exit;
        Inc(FPaceBroadcasts);
      end;
    ACT_WRITELN:
      begin
        if FPaceWrites >= PACE_WRITES then
          Exit;
        Inc(FPaceWrites);
      end;
    ACT_RAYCAST:
      begin
        if FPaceRays >= PACE_RAYS then
          Exit;
        Inc(FPaceRays);
      end;
  end;
  Result := True;
end;

{ The script opens every tick with this (ZS_Action_Begin); from then on PopAction keeps to the
  limits of a tick. Returns how many actions wait, so an empty tick costs one call - and 0 for a
  tick that comes right after the last one (Soldat catching up after a stall). A script that
  never calls it gets every action in order, without limits. }
function TZSEngine.BridgeReport: AnsiString;
var
  G: AnsiString;
begin
  Result := BridgeStatus;
  if not Cfg.BridgeGeometry then
    G := 'map walls: off ([Bridges] MapGeometry = 0)'
  else if (FGeo <> nil) and FGeo.Loaded then
    G := Format('map walls: %s, %d polygons, %d colliders; Cover rays %d', [FGeo.Name, FGeo.Polys, FGeo.Colliders,
      FGeoRays])
  else
    G := Format('map walls: not read (%d) - the script casts the rays', [FGeoResult]);
  if Result <> '' then
    Result := Result + #10;
  Result := Result + G;
  if FZoneSame + FZoneDiff > 0 then
    Result := Result + #10 + Format('zones where the damage tells it too: %d the same, %d different', [FZoneSame,
      FZoneDiff]);
end;

function TZSEngine.TryOutputPoll: Boolean;
begin
  Result := TryEnterCriticalSection(FActionLock) <> 0;
  if not Result then Inc(FDeferredOutputPolls); { only the game thread writes this counter }
end;

function TZSEngine.BeginActions: LongInt;
var
  T: Int64;
begin
  Result := 0;
  { If the producer is growing or compacting the queue, leave the entire
    batch for a later tick. Only a successful poll resets the pace limits. }
  if not TryOutputPoll then Exit;
  try
    T := MicroNow;
    if FPaceOn and (T - FPaceLastUs < PACE_TICK_US) then
      Exit;
    FPaceLastUs := T;
    FPaceOn := True;
    FPaceStaleLeft := PACE_STALE_LIMIT;
    FPaceLines := 0;
    FPaceMoves := 0;
    FPaceBroadcasts := 0;
    FPaceWrites := 0;
    FPaceRays := 0;
    FillChar(FPaceSlotLines, SizeOf(FPaceSlotLines), 0);
    FillChar(FPaceHeld, SizeOf(FPaceHeld), 0);
    Result := FPendingActions;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;

function TZSEngine.PopAction(out A: TZSAction): Boolean;
var
  I, S, Stream, Head: LongInt;
  Stale: Boolean;
begin
  Result := False;
  if FPaceOn then begin
    if not TryOutputPoll then Exit;
  end else
    EnterCriticalSection(FActionLock);
  try
    while FPendingActions > 0 do begin
      { Pick the oldest eligible head. A thousand held lines for one player
        cost one comparison and cannot hide another player's move. }
      Head := 0;
      Stream := 0;
      for S := 0 to PACE_STREAMS do
        if (FStreamHead[S] <> 0) and (not FPaceOn or not FPaceHeld[S]) and
          ((Head = 0) or (FStreamHead[S] < Head)) then begin
          Head := FStreamHead[S];
          Stream := S;
        end;
      if Head = 0 then Exit;
      I := Head - 1;
      S := FActions[I].Slot;
      Stale := (FActions[I].SlotSession <> -1) and
        (FActions[I].SlotSession <> InterlockedCompareExchange(FInputSession[S], 0, 0));
      if FPaceOn then begin
        if Stale then begin
          if FPaceStaleLeft = 0 then begin
            FPaceHeld[Stream] := True;
            Continue;
          end;
          Dec(FPaceStaleLeft);
        end else if not PaceAllows(FActions[I], Stream) then begin
          FPaceHeld[Stream] := True;
          Continue;
        end;
      end;
      FStreamHead[Stream] := FActions[I].NextInStream;
      if FStreamHead[Stream] = 0 then FStreamTail[Stream] := 0;
      if (FActions[I].Kind in [ACT_CONSOLE, ACT_BIGTEXT, ACT_WORLDTEXT]) and
        (S >= 1) and (S <= MAX_PLAYERS) and (FSlotText[S] > 0) then Dec(FSlotText[S]);
      if not Stale then A := FActions[I];
      FActions[I].Kind := ACT_NONE;
      FActions[I].Text := '';
      Dec(FPendingActions);
      if FPendingActions = 0 then FActionCount := 0;
      if not Stale then Exit(True);
    end;
  finally
    LeaveCriticalSection(FActionLock);
  end;
end;

procedure TZSEngine.ProcessEvent(var E: TZSEvent);
var
  Old: LongInt;
begin
  if E.Tick > GameTick then
  begin
    GameTick := E.Tick;
    FTickMs := MonoMs;
  end
  { the server's tick counter started again at 0 (ZSE1-08): the game time goes on from the new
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
    zeShutdown: FStopping := True;
  end;
  { [Climb]: the events of a climber up to this tick are handled and his HUD line is published - the
    clock the game thread foretold (zs_climb_show) gives way to it. Not a tape: it comes with the tick
    it was cut at, before the events of that tick }
  if ClimbOn and SlotValid(E.Slot) and ((E.Kind = zeFlag) or (E.Kind = zeSpawn) or
     ((E.Kind = zeClimb) and (E.I[0] <> CL_TAPE))) then
    ShowHudAck(E.Slot, E.Tick);
end;

{ ---------------- timers and persistence ---------------- }

{ Every step on its own: an error that repeats in one of them stops none of the others - the
  journal (PersistenceTimers) is written whatever happens before it. }
procedure TZSEngine.Timers;
var
  NowMs: Int64;
begin
  NowMs := MonoMs;
  DB.SetNow(Now);
  if NowMs - FLastSecondMs >= 1000 then
  begin
    FLastSecondMs := NowMs;
    try
      Identity.Tick;
    except
      on Ex: Exception do
        ReportError('timers (identity)', Ex);
    end;
    try
      WallSecond;
    except
      on Ex: Exception do
        ReportError('timers (second)', Ex);
    end;
    if (FErrorKeys <> nil) and (NowMs - FErrorWindowMs > 60000) then
      ErrorSummary;
  end;
  try
    PollResults;
  except
    on Ex: Exception do
      ReportError('timers (results)', Ex);
  end;
  try
    MapVoteTimers(NowMs);
  except
    on Ex: Exception do
      ReportError('timers (map vote)', Ex);
  end;
  try
    ClimbTimers(NowMs);
  except
    on Ex: Exception do
      ReportError('timers (climb)', Ex);
  end;
  if not FReadOnly and (Writer <> nil) then
    try
      PersistenceTimers(NowMs);
    except
      on Ex: Exception do
        ReportError('timers (journal)', Ex);
    end;
  { a read-only engine holds data it may not save; exporting it could overwrite the files of the
    server that owns the data }
  if not FReadOnly then
  begin
    try
      ExportTick(Self, NowMs);
    except
      on Ex: Exception do
        ReportError('timers (export)', Ex);
    end;
    try
      MirrorTick(Self, NowMs);
    except
      on Ex: Exception do
        ReportError('timers (mirror)', Ex);
    end;
    if SqlState <> nil then
      try
        SqlTick(Self, NowMs);
      except
        on Ex: Exception do
          ReportError('timers (mysql)', Ex);
      end;
  end;
end;

procedure TZSEngine.WallSecond;
var
  Rep: TBalanceReport;
  H, M, S, MS: Word;
  Today: LongInt;
  NowMs: Int64;
  Line: AnsiString;

  { a big line above the HUD for the admin who has to answer /yes or /no; it fades by itself }
  procedure ConfirmCountdown(const Text: AnsiString);
  var
    A: TZSAction;
  begin
    if not SlotValid(Pending.AdminSlot) or not Live[Pending.AdminSlot].Human then
      Exit;
    A := NewAction(ACT_BIGTEXT, Pending.AdminSlot, CLR_WARN, Text);
    A.P1 := Cfg.HudLayer + 1;
    A.P2 := Cfg.HudX;
    A.P3 := Max(0, Cfg.HudY - 26);
    A.F1 := Cfg.HudScale;
    A.F2 := TICKS_PER_SECOND + TICKS_PER_SECOND div 3;
    EmitAction(A);
  end;

begin
  NowMs := MonoMs;
  DecodeTime(Now, H, M, S, MS);
  Today := DayKey(Now);
  if (Pending.Kind <> OP_NONE) and not Pending.WaitingBackup then
    if MonoMs > Pending.Expires then
    begin
      { a confirmation nobody answered must not keep a new password in memory }
      Say(Pending.AdminSlot, 'The time to confirm is over, nothing was changed.', CLR_WARN);
      ClearPending;
    end
    else
      ConfirmCountdown(Format('Confirm: /yes <password> or /no  (%d s)', [Max(1, (Pending.Expires - MonoMs + 999) div 1000)]));
  TellNotSaved;
  { a backup before an operation that never finished; the backups that expire, their list }
  WatchPendingBackup;
  BackupTimers(Today);
  VisitsTrim(Today);
  ClimbReplaysTrim(Today);
  { the archive and the next season (also the website's "end the season now", RollSeasonNow), before the daily
    balance: a balance due on the first day of the season (BalanceHour 0, or a start after a break) charges the new
    season and leaves the archived one as it ended }
  SeasonStartCheck;
  if not FReadOnly and SeasonDue(DB, Cfg) and
     ((SqlState = nil) or SqlJob(Self, 'season', DB.Server.SeasonId)) then
    RollSeasonNow;
  { with one database for several servers only one of them does it (zs_sqldb) }
  if (DB.Server.LastBalanceDay <> Today) and (H >= Cfg.BalanceHour) and FReady and not FReadOnly and
     ((SqlState = nil) or SqlJob(Self, 'balance', Today)) then
  begin
    DB.Server.LastBalanceDay := Today;
    DB.TouchServer;
    DailyMaintenance(DB, Cfg, Rep);
    { kept up to date even while the tiers are shown instead of the leagues }
    UpdateLeagues(DB, Cfg);
    ScanForSuspects;
    Line := Format('daily balance (%s): %d accounts, %d active, %d inactive, protection used %d, collected %d, paid %d to %d; check points +%d -%d',
      [Cfg.InactivityMode, Rep.Accounts, Rep.Active, Rep.Inactive, Rep.ProtectionUsed, Rep.Collected, Rep.Paid,
       Rep.Recipients, Rep.CheckPaid, Rep.CheckTaken]);
    if Rep.CheckForced > 0 then
      Line := Line + Format(', %d of it from the least active accounts after the surplus waited %d days ' +
        '(CheckPointsMaxWaitDays)', [Rep.CheckForced, Rep.CheckWaitDays]);
    if Rep.CheckWaiting > 0 then
    begin
      Line := Line + Format(' (%d more is left over, waiting %d day(s): it is taken from inactive accounts without ' +
        'protection days, a little every day', [Rep.CheckWaiting, Rep.CheckWaitDays]);
      if Cfg.CheckPointsMaxWaitDays > 0 then
        Line := Line + Format(', and after %d days from the least active accounts', [Cfg.CheckPointsMaxWaitDays]);
      Line := Line + ')';
    end;
    if Rep.MatrixPruned > 0 then
      Line := Line + Format('; %d player-on-map records removed ([Matrix] MatrixPruneDays %d, MatrixMapPruneDays %d)',
        [Rep.MatrixPruned, Cfg.MatrixPruneDays, Cfg.MatrixMapPruneDays]);
    WriteServer('[ZitroStats] ' + Line);
    AppendLog('balance.log', Line);
    if DB.HideAfterDays > 0 then
      DB.RebuildRanks;
  end;

  if (Cfg.InfoBroadcastSeconds > 0) and (Trim(Cfg.InfoBroadcastText) <> '') and
     (NowMs - FLastInfoMs >= Int64(Cfg.InfoBroadcastSeconds) * 1000) then
  begin
    FLastInfoMs := NowMs;
    if HumansOnline > 0 then
      Broadcast(Cfg.InfoBroadcastText, CLR_HINT);
  end;
end;

function TZSEngine.SnapshotBusy: Boolean;
begin
  Result := (Writer = nil) or DB.SnapshotActive or (Pending.WaitingBackup);
end;

procedure TZSEngine.StartSnapshot(Tag: LongInt; const BackupPath: AnsiString);
begin
  if (Writer = nil) or FReadOnly or DB.SnapshotActive then
    Exit;
  FSnapTag := Tag;
  FSnapBackupPath := BackupPath;
  try
    DB.BeginSnapshot(Writer);
  except
    on Ex: Exception do
    begin
      { the SQL queue did not take what goes before it (a full disk) }
      DB.AbortSnapshot(Writer);
      SnapshotFailed(Tag, Ex.Message);
      raise;
    end;
  end;
  FLastSnapshotMs := MonoMs;
  FSnapshotAgeMs := 0;
end;

function TZSEngine.BackupFileName(const Reason: AnsiString): AnsiString;
var
  Stamp: AnsiString;
begin
  { two backups in one second (two /zs_backup, an automatic and a manual one) get numbers: the file of
    the first may not be written yet, so the name is told apart here, not on the disk alone }
  Stamp := FormatDateTime('yyyymmdd-hhnnss', Now);
  if Stamp = FBackupStamp then
    Inc(FBackupSeq)
  else
  begin
    FBackupStamp := Stamp;
    FBackupSeq := 1;
  end;
  Result := StorePath(BackupDir, 'zitrostats-' + Stamp + '-' + Reason + '.zsdb');
  while (FBackupSeq > 1) or FileExists(Result) do
  begin
    if FBackupSeq < 2 then
      FBackupSeq := 2;
    Result := StorePath(BackupDir, 'zitrostats-' + Stamp + '-' + IntToStr(FBackupSeq) + '-' + Reason + '.zsdb');
    if not FileExists(Result) then
      Break;
    Inc(FBackupSeq);
  end;
end;

procedure TZSEngine.PersistenceTimers(NowMs: Int64);
var
  Shared: Boolean;
begin
  if DB.SnapshotActive then
  begin
    if IO.PendingBytes < SNAPSHOT_IO_HIGH_WATER then
      if DB.ContinueSnapshot(Writer, SNAPSHOT_BUDGET) then
      begin
        { the accounts written first have changed since: the changes go in before it is closed }
        try
          DB.FlushJournal(Writer, True);
        except
          on Ex: Exception do
          begin
            Writer.AbortSnapshot;
            SnapshotFailed(FSnapTag, Ex.Message);
            raise;
          end;
        end;
        Writer.CommitSnapshot(FSnapTag, FSnapBackupPath);
      end;
  end;

  if NowMs - FLastFlushMs >= Int64(Max(1, Cfg.JournalFlushSeconds)) * 1000 then
  begin
    Shared := (FPrimary<>nil) or (NowMs - FLastSharedFlushMs >= 60000);
    { the times are set first: a flush that fails (a full disk) keeps its records and is tried
      again after the same pause, not on every pass of the timers }
    FLastFlushMs := NowMs;
    if Shared then
      FLastSharedFlushMs := NowMs;
    DB.FlushJournal(Writer, Shared);
  end;

  if DB.SnapshotActive or (NowMs < FSnapRetryMs) then
    Exit;
  if FPrimary<>nil then begin
    if FPrimary.Status<>FPrimaryError then begin
      FPrimaryError:=FPrimary.Status;
      if FPrimaryError<>'' then WriteServer('[ZitroStats] SQL queue pending: '+FPrimaryError)
      else WriteServer('[ZitroStats] SQL queue synchronized');
    end;
    { the automatic backups are written in mysql-primary too (a file of this server, as the backups before an
      operation): without them a quiet month would leave no backup at all }
    if (Cfg.AutoBackupDays > 0) and not FBackupInFlight and ((Now - DB.Server.LastAutoBackup >= Cfg.AutoBackupDays) or
       (DB.Server.LastAutoBackup > Now + 1)) then
    begin
      FBackupInFlight := True;
      StartSnapshot(SNAP_BACKUP, BackupFileName('auto'));
    end;
    Exit;
  end;
  { a date of the last automatic backup more than a day ahead (the clock was wrong) would stop the
    backups, and the snapshots they write, for good: a backup is due then }
  if (Cfg.AutoBackupDays > 0) and not FBackupInFlight and ((Now - DB.Server.LastAutoBackup >= Cfg.AutoBackupDays) or
     (DB.Server.LastAutoBackup > Now + 1)) then
  begin
    { the date is stored once the IO thread confirms the file; until then no second backup }
    FBackupInFlight := True;
    StartSnapshot(SNAP_BACKUP, BackupFileName('auto'));
  end
  { a restored state whose snapshot failed is written again (once a minute, FSnapRetryMs), also on a quiet server
    whose journal stays empty }
  else if FRestoreUnsaved then
    StartSnapshot(SNAP_RESTORED, '')
  { what a failed journal write lost is in memory only, also when the next journal works again }
  else if FDiskBehind then
    StartSnapshot(SNAP_ROUTINE, '')
  else if (Writer.JournalBytes >= Int64(Max(1, Cfg.CompactJournalMB)) * 1024 * 1024) or
          ((Writer.JournalBytes > 0) and (NowMs - FLastSnapshotMs >= Int64(Max(5, Cfg.CompactIntervalMinutes)) * 60000)) then
    StartSnapshot(SNAP_ROUTINE, '');
end;

{ a snapshot that is not on the disk and will not be: who waits for it hears why, the next one is tried in a minute }
procedure TZSEngine.SnapshotFailed(Tag: LongInt; const Why: AnsiString);
begin
  FSnapRetryMs := MonoMs + SnapRetryMs;
  if Tag = SNAP_BACKUP then
    FBackupInFlight := False;
  if Tag = SNAP_RESTORED then
  begin
    { the restored state is in memory, not on the disk: a restart now would start from the state
      before the restore. The routine snapshot tries again; the website hears the truth meanwhile. }
    if not FRestoreUnsaved then
      NotifyAdmins('[ZitroStats] The restored database could not be saved (' + Why + '): it is used ' +
        'until a restart, the next snapshot tries again.', CLR_BAD);
    WebAnswer(FRestoreWebId, 'failed: ' + FRestoreWhat + ', but it could not be saved (' + Why +
      '): the game uses it until a restart and tries to save it again');
    FRestoreWebId := 0;
    FRestoreSaving := False;
    FRestoreUnsaved := True;
  end;
  if (Tag = SNAP_MANUAL) and (BackupAsker >= 0) then
  begin
    if BackupAsker > 0 then
      Say(BackupAsker, '[ZitroStats] The backup failed: ' + Why, CLR_BAD);
    BackupAsker := -1;
    WebAnswer(FBackupWebId, 'failed: the backup failed: ' + Why);
    FBackupWebId := 0;
  end;
  if (Tag = SNAP_PREOP) and Pending.WaitingBackup then
  begin
    NotifyAdmins('[ZitroStats] The backup failed, the operation was cancelled.', CLR_BAD);
    Audit('admin ' + Pending.AdminName + ': ' + OpDescription(Pending.Kind) + ' cancelled, the backup failed: ' + Why);
    WebAnswer(Pending.WebId, 'failed: the backup failed (' + Why + '), nothing was changed');
    ClearPending;
  end;
end;

procedure TZSEngine.PollResults;
var
  SaveIndex: LongInt;
  R: TStoreResult;
  SR: TServiceResult;
  Job: TStoreJob;
  Idx: LongInt;
begin
  if IO <> nil then
    while IO.PollResult(R) do
    begin
      if R.Kind = sjSnapshotCommit then
      begin
        if R.Tag = SNAP_BACKUP then
          FBackupInFlight := False;
        if R.Ok then
        begin
          FDiskBehind := False;
          case R.Tag of
            SNAP_BACKUP, SNAP_MANUAL, SNAP_PREOP:
              begin
                WriteServer('[ZitroStats] backup saved: ' + R.Message);
                if (R.Tag = SNAP_MANUAL) and (BackupAsker > 0) then
                  Say(BackupAsker, Format('[ZitroStats] Backup saved: %s (%d KB, %d accounts).',
                    [ExtractFileName(R.Message), R.Bytes div 1024, DB.LiveProfiles]), CLR_GOOD);
                if R.Tag = SNAP_MANUAL then
                begin
                  BackupAsker := -1;
                  { the website asked for it }
                  WebAnswer(FBackupWebId, 'done: backup saved: ' + ExtractFileName(R.Message));
                  FBackupWebId := 0;
                end;
                RequestBackupList;
                if R.Tag = SNAP_BACKUP then
                begin
                  DB.Server.LastAutoBackup := Now;
                  DB.TouchServer;
                  { only automatic backups rotate; manual and pre-operation backups stay. BackupKeep 0: the
                    setting is wrong and nothing rotates until it is fixed }
                  if Cfg.BackupKeep > 0 then
                  begin
                    Job := NewJob(sjPruneBackups);
                    Job.Path := BackupDir;
                    Job.Keep := Cfg.BackupKeep;
                    IO.Enqueue(Job);
                  end;
                end;
                { the backup of the operation that waits: a late one of an operation given up is not it }
                if (R.Tag = SNAP_PREOP) and Pending.WaitingBackup and
                   SameText(ExtractFileName(R.Message), ExtractFileName(Pending.BackupName)) then
                  RunPendingOpGuarded;
              end;
            SNAP_RESTORED:
              begin
                NotifyAdmins('[ZitroStats] restored database saved.', CLR_GOOD);
                { the website hears "done" only now }
                WebAnswer(FRestoreWebId, 'done: ' + FRestoreWhat + ', saved');
                FRestoreWebId := 0;
                FRestoreSaving := False;
                FRestoreUnsaved := False;
              end;
          end;
        end
        else
        begin
          WriteServer('[ZitroStats] ERROR: snapshot failed: ' + R.Message);
          SnapshotFailed(R.Tag, R.Message);
        end;
      end
      else if (R.Kind = sjWriteFile) and (R.Tag = TAG_EXPORT) then
      begin
        { /zs_export: every file that was asked for is written, or says why not }
        if R.Ok then
        begin
          if ExportAsker >= 0 then
            Say(ExportAsker, Format('[ZitroStats] Export written: %s (%d KB).', [R.Message, R.Bytes div 1024]),
              CLR_GOOD);
        end
        else
        begin
          WriteServer('[ZitroStats] storage: ' + R.Message);
          if ExportAsker > 0 then
            Say(ExportAsker, '[ZitroStats] The export failed: ' + R.Message, CLR_BAD);
        end;
      end
      else if (R.Kind = sjNotify) and (R.Tag = TAG_EXPORT_DONE) then
        ExportAsker := -1
      { the backups that expired ([Database] BackupDays), the list of the backups for the website }
      else if (R.Kind = sjExpireBackups) and R.Ok then
      begin
        if R.Message <> '' then
        begin
          Audit(Format('backups expired after %d days: %s', [Cfg.BackupDays, R.Message]));
          WriteServer(Format('[ZitroStats] backups older than %d days removed: %s', [Cfg.BackupDays, R.Message]));
        end;
      end
      else if (R.Kind = sjListBackups) and R.Ok then
        FBackupsJson := R.Message
      else if (R.Kind = sjNotify) and (R.Tag = TAG_SAVE) then
      begin
        { /zs_save: everything before this mark has been written }
        if Length(SaveRequests) > 0 then
        begin
          if SaveRequests[0].Asker >= 0 then
            if SaveRequests[0].Failed then
              Say(SaveRequests[0].Asker, '[ZitroStats] Some changes could not be saved. See the server console and retry /zs_save.', CLR_BAD)
            else
              Say(SaveRequests[0].Asker, '[ZitroStats] All changes are written.', CLR_GOOD);
          Delete(SaveRequests, 0, 1);
        end;
      end
      { the replay of a climb run (tag -RunId, ClimbOnTape): a write that failed takes the replay back }
      else if (R.Kind = sjWriteFile) and (R.Tag < 0) then
      begin
        if not R.Ok then
          ClimbReplayNotWritten(-R.Tag, R.Message);
      end
      else if R.Tag = TAG_VISITS then
      begin
        if not FVisitLogBad then
          WriteServer('[ZitroStats] short visits: ' + R.Message);
        FVisitLogBad := True;
      end
      else if not R.Ok then
      begin
        if R.Kind = sjAppend then
          for SaveIndex := 0 to High(SaveRequests) do
            SaveRequests[SaveIndex].Failed := True;
        WriteServer('[ZitroStats] storage: ' + R.Message);
        if (R.Kind = sjAppend) and (FPrimary = nil) then
          FDiskBehind := True;
        { a journal that cannot be written holds no change until the next snapshot, so write one
          now, at most one attempt per minute }
        if (R.Kind = sjAppend) and not FReadOnly and (Writer <> nil) and not DB.SnapshotActive and
           (MonoMs >= FSnapRetryMs) then
        begin
          FSnapRetryMs := MonoMs + SnapRetryMs;
          WriteServer('[ZitroStats] the journal failed, writing a full snapshot instead.');
          StartSnapshot(SNAP_ROUTINE, '');
        end;
      end;
    end;
  if Service <> nil then
    while Service.PollResult(SR) do
    begin
      Identity.HandleServiceResult(SR);
      { /zs_setpass: the new password counts from here, once its hash is made and stored }
      if (SR.Kind = svHash) and (SR.Op = AUTH_ADMINSET) then
      begin
        Idx := DB.IndexOfId(SR.ProfileId);
        if SR.Ok and DB.Valid(Idx) and (SR.Hash <> '') and (DB.Profiles[Idx]^.PassHash = SR.Hash) then
          NotifyAdmins(Format('[ZitroStats] password of #%d %s was changed.', [SR.ProfileId,
            DB.Profiles[Idx]^.ActiveName]), CLR_GOOD)
        else
        begin
          Audit(Format('account #%d: the password set by an admin could not be stored', [SR.ProfileId]));
          NotifyAdmins(Format('[ZitroStats] password of #%d was not changed: the account is gone or its hash ' +
            'failed.', [SR.ProfileId]), CLR_BAD);
        end;
      end;
    end;
end;

{ ---------------- output ---------------- }

procedure TZSEngine.Say(Slot: LongInt; const Text: AnsiString; Color: LongInt);
begin
  if Slot <= 0 then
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

procedure TZSEngine.AppendLog(const FileName, Line: AnsiString; Tag: LongInt);
var
  Job: TStoreJob;
  Text: AnsiString;
  k: LongInt;
begin
  if (IO = nil) or (LogDir = '') then
    Exit;
  { a name or a message with control characters (a line break, ESC) would start a line of its own or
    drive the terminal that shows the log: each becomes '?', so the fields stay apart }
  Text := Line;
  for k := 1 to Length(Text) do
    if (Text[k] < ' ') or (Text[k] = #127) then
      Text[k] := '?';
  Job := NewJob(sjAppendText, 0, Tag);
  Job.Path := StorePath(LogDir, FileName);
  Job.Data := FormatDateTime('yyyy-mm-dd hh:nn:ss', Now) + '  ' + Text + LineEnding;
  IO.Enqueue(Job);
end;

{ One line saying exactly which library file the server runs, plus a note about copies left over
  from older versions. }
procedure TZSEngine.NoteLibrary(const Path: AnsiString);
var
  F: TFileStream;
  Ctx: TSha256Ctx;
  D: TSha256Digest;
  Buf: array[0..32767] of Byte;
  n: LongInt;
  Hash, Root, Own, Dir: AnsiString;

  procedure NoteOldCopy(const P: AnsiString);
  begin
    if FileExists(P) and (CompareText(ExpandFileName(P), Own) <> 0) then
      WriteServer('[ZitroStats] note: ' + P + ' is an unused copy of the library and can be deleted.');
  end;

begin
  if FLibraryNoted or (Path = '') then
    Exit;
  FLibraryNoted := True;
  Own := ExpandFileName(Path);
  Hash := '';
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      Sha256Init(Ctx);
      repeat
        n := F.Read(Buf, SizeOf(Buf));
        if n > 0 then
          Sha256Update(Ctx, @Buf[0], n);
      until n <= 0;
      Sha256Final(Ctx, D);
      Hash := BytesToHex(DigestToStr(D));
    finally
      F.Free;
    end;
  except
    Hash := '';
  end;
  if Hash <> '' then
    WriteServer(Format('[ZitroStats] library %s (%d bytes, sha256 %s)', [Own, FileSizeOf(Path), Hash]))
  else
    WriteServer('[ZitroStats] library ' + Own);

  Dir := ExcludeTrailingPathDelimiter(ExpandFileName(ScriptDir));
  Root := ExtractFileDir(ExtractFileDir(Dir));
  if Root <> '' then
  begin
    NoteOldCopy(StorePath(Root, 'zitrostats_dll.dll'));
    NoteOldCopy(StorePath(Root, 'zitrostats_dll.so'));
  end;
  if CompareText(ExcludeTrailingPathDelimiter(ExtractFileDir(Own)), Dir) <> 0 then
    WriteServer('[ZitroStats] WARNING: the library runs from ' + ExtractFileDir(Own) +
      ' instead of the script folder ' + Dir + '.');
end;

{ A second player on the same computer (Kind 1), address (2) or Steam account (3). Mode allow does
  nothing, warn tells the admins, kick removes the player who joined later. False = kicked. }
function TZSEngine.CheckDuplicate(S: LongInt; const What, Mode: AnsiString; Kind: LongInt; const Value: AnsiString): Boolean;
var
  k: LongInt;
  V, Other: AnsiString;
begin
  Result := True;
  V := Copy(Trim(Value), 1, MAX_STRING_LEN - 1);
  if Kind = 3 then
  begin
    V := NormalizeSteam(V);
    if not IsRealSteam(V) then
      Exit;
  end;
  if (V = '') or SameText(Mode, 'allow') then
    Exit;
  for k := 1 to MAX_PLAYERS do
  begin
    if (k = S) or not Live[k].Active or not Live[k].Human or not Identity.Slots[k].InUse then
      Continue;
    case Kind of
      1: Other := Identity.Slots[k].Hwid;
      2: Other := Identity.Slots[k].IP;
      else Other := NormalizeSteam(Identity.Slots[k].Steam);
    end;
    if (Other = '') or not SameText(Other, V) then
      Continue;
    if SameText(Mode, 'kick') then
    begin
      Audit(Format('identity: %s kicked, same %s as %s', [Live[S].Name, What, Live[k].Name]));
      KickPlayer(S, 'A player with the same ' + What + ' is already on this server.');
      Exit(False);
    end;
    NotifyAdmins(Format('[ZitroStats] %s uses the same %s as %s.', [Live[S].Name, What, Live[k].Name]), CLR_WARN);
    Exit;
  end;
end;

{ one line for /zs_suspects and suspicious.log }
procedure TZSEngine.NoteSuspect(const Text: AnsiString; Notify: Boolean);
begin
  Suspects.Add(FormatDateTime('yyyy-mm-dd hh:nn', Now) + '  ' + Text);
  while Suspects.Count > SUSPECTS_MAX do
    Suspects.Delete(0);
  AppendLog('suspicious.log', Text);
  if Notify and Cfg.SuspiciousNotifyAdmins then
    NotifyAdmins('[ZitroStats] ' + Text, CLR_WARN);
end;

{ the newest lines of suspicious.log: /zs_suspects is not empty after a restart, and the daily report knows what it
  has said (SuspectKeys) }
procedure TZSEngine.LoadSuspects;
const
  TAIL = 128 * 1024;
var
  F: TFileStream;
  L: TStringList;
  Data: AnsiString;
  Path: AnsiString;
  k: LongInt;
  Cut: Boolean;
begin
  if LogDir = '' then
    Exit;
  Path := StorePath(LogDir, 'suspicious.log');
  if not FileExists(Path) then
    Exit;
  Data := '';
  try
    F := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    try
      Cut := F.Size > TAIL;
      if Cut then
        F.Position := F.Size - TAIL;
      SetLength(Data, F.Size - F.Position);
      if Length(Data) > 0 then
        F.ReadBuffer(Data[1], Length(Data));
    finally
      F.Free;
    end;
  except
    Exit;
  end;
  L := TStringList.Create;
  try
    L.Text := Data;
    if Cut and (L.Count > 0) then
      L.Delete(0);
    for k := Max(0, L.Count - SUSPECTS_MAX) to L.Count - 1 do
      if Trim(L[k]) <> '' then
        Suspects.Add(L[k]);
  finally
    L.Free;
  end;
end;

const
  { the notes of the daily report, as SuspectKeys finds them }
  NOTE_COMPUTER = ' accounts last used the same computer';
  NOTE_ADDRESS = ' accounts last came from the same address';
  NOTE_BOTH = ' and address';
  NOTE_HEADSHOTS = ': headshots at least ';
  NOTE_ACCURACY = ': accuracy at least ';

{ what a line of the daily report is about, whatever the names and the shares in it are today: its kind, how many
  accounts and the numbers written - two for a group that shares the computer and the address; none for another line }
function SuspectKeys(const Line: AnsiString): TStringArray;

  function DigitsFrom(k: LongInt): AnsiString;
  begin
    Result := '';
    while (k <= Length(Line)) and (Line[k] in ['0'..'9']) do
    begin
      Result := Result + Line[k];
      Inc(k);
    end;
  end;

  procedure Add(const Kind, Rest: AnsiString);
  begin
    SetLength(Result, Length(Result) + 1);
    Result[High(Result)] := Kind + ' ' + Rest;
  end;

var
  p, k: LongInt;
  Rest: AnsiString;
  Address: Boolean;
begin
  Result := nil;
  Address := False;
  p := Pos(NOTE_COMPUTER, Line);
  if p = 0 then
  begin
    p := Pos(NOTE_ADDRESS, Line);
    Address := p > 0;
  end;
  if p > 0 then
  begin
    k := p;
    while (k > 1) and (Line[k - 1] in ['0'..'9']) do
      Dec(k);
    Rest := DigitsFrom(k) + ':';
    for k := p + 1 to Length(Line) do
      if (Line[k] = '#') and (Line[k - 1] = ' ') then
        Rest := Rest + ' ' + DigitsFrom(k + 1);
    if not Address then
      Add('computer', Rest);
    if Address or (Copy(Line, p + Length(NOTE_COMPUTER), Length(NOTE_BOTH)) = NOTE_BOTH) then
      Add('address', Rest);
    Exit;
  end;
  { "#12 name: headshots at least 41% of ..." }
  Address := Pos(NOTE_HEADSHOTS, Line) = 0;
  p := Max(Pos(NOTE_HEADSHOTS, Line), Pos(NOTE_ACCURACY, Line));
  k := Pos('#', Line);
  if (p > 0) and (k > 0) and (k < p) then
    if Address then
      Add('accuracy', DigitsFrom(k + 1))
    else
      Add('headshots', DigitsFrom(k + 1));
end;

{ Once a day: accounts that share a computer or an address, and accounts whose headshot share or
  accuracy stands far above the server. Both are hints for an admin, never an automatic penalty;
  the share is judged by the lower end of its confidence interval, so a short lucky series of a
  new account does not land here. What /zs_suspects holds already is not said again. }
procedure TZSEngine.ScanForSuspects;
const
  MIN_HITS = 200;
  MIN_SHOTS = 500;
  REPORT_MAX = 12;             { new notes of a kind a day }
  BY_COMPUTER = 1;
  BY_ADDRESS = 2;
type
  TNote = record
    Text: AnsiString;
    Last: Double;              { when one of its accounts was seen last }
  end;
var
  Known: TStringArray;         { the SuspectKeys of the notes /zs_suspects holds }
  Notes: array of TNote;
  NoteCount: LongInt;

  function NamesOf(const A: TIntArray): AnsiString;
  var
    k: LongInt;
  begin
    Result := '';
    for k := 0 to High(A) do
    begin
      if k = 4 then
        Exit(Result + Format(' and %d more', [Length(A) - 4]));
      if Result <> '' then
        Result := Result + ', ';
      Result := Result + Format('#%d %s', [DB.Profiles[A[k]]^.ID, DB.Profiles[A[k]]^.ActiveName]);
    end;
  end;

  function IsKnown(const Key: AnsiString): Boolean;
  var
    k: LongInt;
  begin
    Result := True;
    for k := 0 to High(Known) do
      if Known[k] = Key then
        Exit;
    Result := False;
  end;

  procedure Collect(const Text: AnsiString; const Accounts: TIntArray);
  var
    Keys: TStringArray;
    k: LongInt;
    IsNew: Boolean;
  begin
    Keys := SuspectKeys(Text);
    IsNew := False;
    for k := 0 to High(Keys) do
      IsNew := IsNew or not IsKnown(Keys[k]);
    if not IsNew then
      Exit;
    if NoteCount >= Length(Notes) then
      SetLength(Notes, NoteCount * 2 + 16);
    Notes[NoteCount].Text := Text;
    Notes[NoteCount].Last := 0;
    for k := 0 to High(Accounts) do
      Notes[NoteCount].Last := Max(Notes[NoteCount].Last, DB.Profiles[Accounts[k]]^.LastPlayedTime);
    Inc(NoteCount);
  end;

  { the notes of the accounts seen last first; What the others are, that wait for the next days }
  procedure Report(const What: AnsiString);
  var
    k, j, Best: LongInt;
    T: TNote;
  begin
    for k := 0 to Min(REPORT_MAX, NoteCount) - 1 do
    begin
      Best := k;
      for j := k + 1 to NoteCount - 1 do
        if Notes[j].Last > Notes[Best].Last then
          Best := j;
      T := Notes[k];
      Notes[k] := Notes[Best];
      Notes[Best] := T;
      NoteSuspect(Notes[k].Text, k < 3);
    end;
    if NoteCount > REPORT_MAX then
      NoteSuspect(Format('%d more %s: %d new notes a day, the players seen last first', [NoteCount - REPORT_MAX, What,
        REPORT_MAX]), False);
    NoteCount := 0;
  end;

var
  ByHwid, ByIp: TStrIndex;
  Group, One: TIntArray;
  Done: array of Byte;         { the groups of an account looked at }
  Keys: TStringArray;
  i, k: LongInt;
  P: PPlayerProfile;
  Hits, Head, Shots, SumHits, SumHead, SumShots: Int64;
  HsAvg, AccAvg, Bound: Double;
  Both: Boolean;
begin
  if not Cfg.SuspiciousEnabled then
    Exit;
  Notes := nil;
  NoteCount := 0;
  Known := nil;
  for i := 0 to Suspects.Count - 1 do
  begin
    Keys := SuspectKeys(Suspects[i]);
    for k := 0 to High(Keys) do
    begin
      SetLength(Known, Length(Known) + 1);
      Known[High(Known)] := Keys[k];
    end;
  end;
  if Cfg.SuspiciousSharedDevices then
  begin
    ByHwid := TStrIndex.Create(4096);
    ByIp := TStrIndex.Create(4096);
    try
      for i := 0 to DB.ProfileCount - 1 do
      begin
        P := DB.Profiles[i];
        if P = nil then
          Continue;
        if P^.ActiveHWID <> '' then
          ByHwid.Add(LowerCase(P^.ActiveHWID), i);
        if P^.ActiveIP <> '' then
          ByIp.Add(P^.ActiveIP, i);
      end;
      Done := nil;
      SetLength(Done, DB.ProfileCount);
      for i := 0 to DB.ProfileCount - 1 do
      begin
        P := DB.Profiles[i];
        if P = nil then
          Continue;
        if (P^.ActiveHWID <> '') and (Done[i] and BY_COMPUTER = 0) then
        begin
          Group := ByHwid.Find(LowerCase(P^.ActiveHWID));
          { the very same accounts by the address: one note says both }
          Both := (P^.ActiveIP <> '') and (Length(Group) > 1) and (Length(ByIp.Find(P^.ActiveIP)) = Length(Group));
          for k := 0 to High(Group) do
          begin
            Done[Group[k]] := Done[Group[k]] or BY_COMPUTER;
            Both := Both and (DB.Profiles[Group[k]]^.ActiveIP = P^.ActiveIP);
          end;
          if Both then
          begin
            for k := 0 to High(Group) do
              Done[Group[k]] := Done[Group[k]] or BY_ADDRESS;
            Collect(Format('%d%s: %s', [Length(Group), NOTE_COMPUTER + NOTE_BOTH, NamesOf(Group)]), Group);
          end
          else if Length(Group) > 1 then
            Collect(Format('%d%s: %s', [Length(Group), NOTE_COMPUTER, NamesOf(Group)]), Group);
        end;
        if (P^.ActiveIP <> '') and (Done[i] and BY_ADDRESS = 0) then
        begin
          Group := ByIp.Find(P^.ActiveIP);
          for k := 0 to High(Group) do
            Done[Group[k]] := Done[Group[k]] or BY_ADDRESS;
          if Length(Group) > 1 then
            Collect(Format('%d%s: %s', [Length(Group), NOTE_ADDRESS, NamesOf(Group)]), Group);
        end;
      end;
    finally
      ByHwid.Free;
      ByIp.Free;
    end;
    Report('groups of accounts with one computer or address');
  end;

  if not Cfg.SuspiciousOutliers then
    Exit;
  SumHits := 0;
  SumHead := 0;
  SumShots := 0;
  for i := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[i];
    if P = nil then
      Continue;
    Inc(SumHits, P^.ShotsHits);
    Inc(SumHead, P^.ShotsHitsHead);
    Inc(SumShots, Max(P^.Shots, P^.ShotsHits));
  end;
  if (SumHits < MIN_HITS * 10) or (SumShots < MIN_SHOTS * 10) then
    Exit;
  HsAvg := SumHead / SumHits;
  AccAvg := SumHits / SumShots;
  One := nil;
  SetLength(One, 1);
  for i := 0 to DB.ProfileCount - 1 do
  begin
    P := DB.Profiles[i];
    if P = nil then
      Continue;
    One[0] := i;
    Hits := P^.ShotsHits;
    Head := P^.ShotsHitsHead;
    Shots := Max(P^.Shots, P^.ShotsHits);
    if Hits >= MIN_HITS then
    begin
      Bound := WilsonLower(Head, Hits);
      if (HsAvg > 0) and (Bound > HsAvg * 2.0) and (Bound > 0.35) then
      begin
        Collect(Format('#%d %s%s%.0f%% of %d hits (server %.0f%%)',
          [P^.ID, P^.ActiveName, NOTE_HEADSHOTS, Bound * 100, Hits, HsAvg * 100]), One);
        Continue;
      end;
    end;
    if Shots >= MIN_SHOTS then
    begin
      Bound := WilsonLower(Hits, Shots);
      if (AccAvg > 0) and (Bound > AccAvg * 1.8) and (Bound > 0.6) then
      begin
        Collect(Format('#%d %s%s%.0f%% of %d shots (server %.0f%%)',
          [P^.ID, P^.ActiveName, NOTE_ACCURACY, Bound * 100, Shots, AccAvg * 100]), One);
      end;
    end;
  end;
  Report('accounts with a high share of headshots or hits');
end;

procedure TZSEngine.ReportError(const Where: AnsiString; E: Exception);
begin
  ReportErrorDetail(Where, E.ClassName, E.Message);
end;

procedure TZSEngine.ReportErrorDetail(const Where, Kind, Detail: AnsiString);
var
  NowMs: Int64;
  Key: AnsiString;
  k: LongInt;
begin
  NowMs := MonoMs;
  if NowMs - FErrorWindowMs > 60000 then
  begin
    ErrorSummary;
    FErrorWindowMs := NowMs;
    FErrorCount := 0;
  end;
  Inc(FErrorCount);
  if FErrorCount <= 10 then
    WriteServer('[ZitroStats] internal error in ' + Where + ': ' + Kind + ': ' + Detail);
  { an error that comes with every event of a kind would write the disk full: errors.log takes the
    first ERROR_LOG_LINES of each place and kind a minute (ErrorSummary counts the rest) }
  Key := Where + ': ' + Kind;
  k := High(FErrorKeys);
  while (k >= 0) and (FErrorKeys[k] <> Key) do
    Dec(k);
  if k < 0 then
  begin
    k := Length(FErrorKeys);
    { more kinds than that in one minute: the last place counts all the others }
    if k >= ERROR_KEYS_MAX - 1 then
    begin
      Key := 'other errors';
      k := ERROR_KEYS_MAX - 1;
    end;
    if k >= Length(FErrorKeys) then
    begin
      SetLength(FErrorKeys, k + 1);
      SetLength(FErrorKeyCounts, k + 1);
      FErrorKeys[k] := Key;
      FErrorKeyCounts[k] := 0;
    end;
  end;
  Inc(FErrorKeyCounts[k]);
  if FErrorKeyCounts[k] <= ERROR_LOG_LINES then
    AppendLog('errors.log', Where + ': ' + Kind + ': ' + Detail);
end;

{ the end of a minute of errors: how many of each kind errors.log did not take }
procedure TZSEngine.ErrorSummary;
var
  k: LongInt;
begin
  for k := 0 to High(FErrorKeys) do
    if FErrorKeyCounts[k] > ERROR_LOG_LINES then
      AppendLog('errors.log', Format('%s: %d more in the same minute, not written',
        [FErrorKeys[k], FErrorKeyCounts[k] - ERROR_LOG_LINES]));
  FErrorKeys := nil;
  FErrorKeyCounts := nil;
end;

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
  { the script moved this player: it is not their own switch to the spectators }
  if SlotValid(Slot) then
    Live[Slot].ScriptTeamTick := GameTick;
  A := NewAction(ACT_SETTEAM, Slot, 0, '');
  A.P1 := TEAM_SPEC;
  EmitAction(A);
end;

{ a player who logged in after being parked on the spectators: the balance picks the team,
  and without the balance the smaller team gets them }
procedure TZSEngine.ReturnToGame(Slot: LongInt);
var
  A: TZSAction;
  T, Best, BestCount, Cnt, Teams, k: LongInt;
  S: LongInt;
  TeamNo: TBalTeamNos;
begin
  if not SlotValid(Slot) or not Live[Slot].Active or (Live[Slot].Team <> TEAM_SPEC) then
    Exit;
  if TeamGame then
  begin
    if Cfg.BalanceEnabled and not Bal.Paused then
    begin
      BalJoinTeam(Slot);
      Exit;
    end;
    { the smallest of the teams in play (Teammatch: Charlie and Delta too when they are used), as the
      balance would see them }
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
  end
  else
    Best := TEAM_NONE;
  Live[Slot].ScriptTeamTick := GameTick;
  A := NewAction(ACT_MOVE, Slot, 0, '');
  A.P1 := Best;
  EmitAction(A);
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

{ [MySQL] WebLiveChat: a line of the public chat goes to the website as everybody on the server saw
  it. Team chat (^), commands (! and /: a password may follow) and lines of bots, spectators that
  were kicked or an empty text never do; control characters go, a line is at most 160 bytes. }
procedure TZSEngine.WebChatLine(Slot: LongInt; const Text: AnsiString);
var
  T, Line: AnsiString;
  k: LongInt;
begin
  if not Cfg.WebLiveChat or not SlotValid(Slot) or not Live[Slot].Active or not Live[Slot].Human or
     Live[Slot].PendingKick then
    Exit;
  T := Text;
  for k := 1 to Length(T) do
    if T[k] < ' ' then
      T[k] := ' ';
  T := Trim(T);
  if (T = '') or (T[1] in ['^', '!', '/']) then
    Exit;
  if Length(T) > 160 then
    T := Copy(T, 1, 160);
  Inc(FWebChatSeq);
  Line := '{"n":' + IntToStr(FWebChatSeq) + ',"t":' + IntToStr(UnixNow) + ',"name":' +
    JsonStr(CpToUtf8(Live[Slot].Name, Cfg.SourceCodepage)) + ',"text":' + JsonStr(CpToUtf8(T, Cfg.SourceCodepage));
  if Live[Slot].Team = TEAM_SPEC then
    Line := Line + ',"spec":1';
  Line := Line + '}';
  WebChatKeep(Line, UnixNow);
end;

const
  { a line of the live chat stays this many seconds at most, over the maps and a restart of the server }
  WEB_CHAT_SECONDS = 7 * SecsPerDay;

{ the newest line of the live chat (a JSON object); the oldest go past [MySQL] WebLiveChatLines }
procedure TZSEngine.WebChatKeep(const Line: AnsiString; At: Int64);
var
  k, Keep: LongInt;
begin
  Keep := Max(1, Cfg.WebLiveChatLines);
  if Length(FWebChat) >= Keep then
  begin
    for k := 0 to Keep - 2 do
      FWebChat[k] := FWebChat[Length(FWebChat) - Keep + 1 + k];
    SetLength(FWebChat, Keep - 1);
  end;
  SetLength(FWebChat, Length(FWebChat) + 1);
  FWebChat[High(FWebChat)].Line := Line;
  FWebChat[High(FWebChat)].At := At;
end;

{ 7.3.0: a line of the website's chat (lib/webchat.php: a signed-in player, the name of their profile, a
  flood guard): said to everybody as "[WWW] Name: text" in the server's code page and, with WebLiveChat,
  kept for the live chat with the badge of the website ("web":1). Name and Text come in UTF-8.
  7.8.0: Text holds up to three lines (line feeds: the website wraps a longer message at its words), each said
  as a line of its own after the same "[WWW] Name: "; the live chat keeps them as one message, with the start of
  the id of the website's job ("wid": the website sees its message arrive, audit WWW-08) }
procedure TZSEngine.WebChatSay(const Name, Text: AnsiString; const Wid: AnsiString = '');
const
  GAME_LINES = 3;
var
  N, T, Rest, Prefix, Joined, Line: AnsiString;
  P, Said: LongInt;
begin
  N := Trim(CpToUtf8(Copy(Name, 1, 96), 65001));
  if N = '' then
    Exit;
  Prefix := '[WWW] ' + Utf8ToCp(N, Cfg.SourceCodepage) + ': ';
  Rest := Text;
  Joined := '';
  Said := 0;
  while (Rest <> '') and (Said < GAME_LINES) do
  begin
    P := Pos(#10, Rest);
    if P = 0 then
      P := Length(Rest) + 1;
    T := Trim(CpToUtf8(Copy(Rest, 1, Min(P - 1, 600)), 65001));
    Delete(Rest, 1, P);
    if T = '' then
      Continue;
    Broadcast(Prefix + Utf8ToCp(T, Cfg.SourceCodepage), CLR_HINT);
    Inc(Said);
    if Joined <> '' then
      Joined := Joined + ' ';
    Joined := Joined + T;
  end;
  if (Said = 0) or not Cfg.WebLiveChat then
    Exit;
  Inc(FWebChatSeq);
  Line := '{"n":' + IntToStr(FWebChatSeq) + ',"t":' + IntToStr(UnixNow) + ',"name":' + JsonStr(N) +
    ',"text":' + JsonStr(Joined) + ',"web":1';
  if Wid <> '' then
    Line := Line + ',"wid":' + JsonStr(Wid);
  WebChatKeep(Line + '}', UnixNow);
end;

{ [MySQL] WebLiveChat: the chat of the last sample this server published before it was started again (Data) goes
  on, unless a line came in already. A line is taken only as WebChatLine and WebChatSay write it and not too old;
  the numbers go on after the largest one, as the website shows a line once by its number }
procedure TZSEngine.WebChatRestore(const Data: AnsiString);
const
  HEAD = ',"chat":[';
var
  P, From: LongInt;
  N, T: Int64;

  function Take(const S: AnsiString): Boolean;
  begin
    Result := Copy(Data, P, Length(S)) = S;
    if Result then
      Inc(P, Length(S));
  end;

  function Number(out V: Int64): Boolean;
  var
    At: LongInt;
  begin
    At := P;
    while (P <= Length(Data)) and (Data[P] in ['0'..'9']) do
      Inc(P);
    Result := (P - At <= 15) and TryStrToInt64(Copy(Data, At, P - At), V);
  end;

  { a text in quotes as JsonStr writes it }
  function Quoted: Boolean;
  var
    k: LongInt;
  begin
    Result := False;
    if not Take('"') then
      Exit;
    while (P <= Length(Data)) and (Data[P] >= ' ') and (Data[P] <> '"') do
    begin
      if Take('\u') then
      begin
        for k := P to P + 3 do
          if (k > Length(Data)) or not (Data[k] in ['0'..'9', 'a'..'f', 'A'..'F']) then
            Exit;
        Inc(P, 4);
      end
      else if not Take('\') then
        Inc(P)
      else if (P <= Length(Data)) and (Data[P] in ['"', '\', 'b', 'f', 'n', 'r', 't']) then
        Inc(P)
      else
        Exit;
    end;
    Result := Take('"');
  end;

begin
  P := Pos(HEAD, Data);
  if (P = 0) or (FWebChatSeq > 0) or not Cfg.WebLiveChat then
    Exit;
  Inc(P, Length(HEAD));
  repeat
    From := P;
    if not (Take('{"n":') and Number(N) and Take(',"t":') and Number(T) and Take(',"name":') and Quoted and
      Take(',"text":') and Quoted) then
      Break;
    if not Take(',"spec":1') then
      if Take(',"web":1') and Take(',"wid":') and not Quoted then
        Break;
    if not Take('}') or (N <= FWebChatSeq) then
      Break;
    FWebChatSeq := N;
    if (T > UnixNow - WEB_CHAT_SECONDS) and (T < UnixNow + 300) then
      WebChatKeep(Copy(Data, From, P - From), T);
  until not Take(',');
end;

{ Keep the payload compatible with older TEXT columns. Under load every active player still
  has recent motion frames; spectators never receive private identifiers. }
function TZSEngine.PublicLiveJson: AnsiString;
const
  LIVE_MAX_BYTES = 60000;
var
  Detail, Chat: LongInt;
begin
  while (FWebChat <> nil) and (FWebChat[0].At <= UnixNow - WEB_CHAT_SECONDS) do
    Delete(FWebChat, 0, 1);
  Chat := Length(FWebChat);
  for Detail := 2 downto 0 do
  begin
    Result := PublicLiveJsonPart(Detail, Chat);
    while (Detail = 0) and (Length(Result) > LIVE_MAX_BYTES) and (Chat > 0) do
    begin
      Chat := Chat div 2;
      Result := PublicLiveJsonPart(Detail, Chat);
    end;
    if Length(Result) <= LIVE_MAX_BYTES then
      Exit;
  end;
end;

{ Detail 2: full; 1: no shots; 0: only the latest twelve motion and weapon frames. }
function TZSEngine.PublicLiveJsonPart(Detail, Chat: LongInt): AnsiString;
var
  S, Idx, Id: LongInt;
  Status, Next: AnsiString;
  First, Motion: Boolean;

  function TailFrames(const Encoded: AnsiString; FrameBytes: LongInt): AnsiString;
  var Raw: AnsiString;
  begin
    if (Detail > 0) or (Length(Encoded) <= 16 * FrameBytes) then Exit(Encoded);
    Raw := DecodeStringBase64(Encoded);
    Result := EncodeStringBase64(Copy(Raw, Length(Raw) - 12 * FrameBytes + 1, 12 * FrameBytes));
  end;
begin
  Motion := ClimbOn and Cfg.ClimbMySQL and Cfg.ClimbWebMotion;
  Result := '{"map":' + JsonStr(CpToUtf8(Match.MapName, Cfg.SourceCodepage));
  if Match.MapName <> '' then Result := Result + ',"mode":' + IntToStr(Match.GameStyle);
  if FPlaces > 0 then Result := Result + ',"max":' + IntToStr(FPlaces);
  if Match.EndsAt > 0 then Result := Result + ',"ends":' + IntToStr(Match.EndsAt);
  Next := MapVoteNextMap;
  if Next <> '' then Result := Result + ',"next":' + JsonStr(CpToUtf8(Next, Cfg.SourceCodepage));
  if TeamGame then
    Result := Result + Format(',"score":[%d,%d,%d,%d]', [Match.TeamScore[1], Match.TeamScore[2], Match.TeamScore[3],
      Match.TeamScore[4]]);
  if Motion then begin
    Result := Result + ',"motion":1,"objects":[';
    First := True;
    for S:=Low(FWebObjects) to High(FWebObjects) do if FWebObjects[S]<>'' then begin
      if not First then Result:=Result+',';
      First:=False; Result:=Result+FWebObjects[S];
    end;
    Result:=Result+']';
  end;
  Result := Result + ',"players":[';
  First := True;
  for S := 1 to MAX_PLAYERS do
  begin
    if not Live[S].Active or not Live[S].Human or Live[S].PendingKick then Continue;
    if not First then Result := Result + ',';
    First := False;
    Idx := Identity.ProfileIndex(S);
    Id := 0;
    if DB.Valid(Idx) then Id := Max(0, DB.Profiles[Idx]^.ID);
    if Live[S].Team = TEAM_SPEC then Status := 'spectating'
    else if ClimbOn and FClimb[S].Running then Status := LowerCase(ClimbModeTitle(FClimb[S].Mode))
    else Status := 'playing';
    Result := Result + '{"id":' + IntToStr(Id) + ',"name":' + JsonStr(CpToUtf8(Live[S].Name, Cfg.SourceCodepage)) +
      ',"status":' + JsonStr(Status);
    if not ClimbOn then
    begin
      if TeamGame and (Live[S].Team in [TEAM_ALPHA..TEAM_SPEC]) then
        Result := Result + ',"team":' + IntToStr(Live[S].Team);
      Result := Result + ',"kills":' + IntToStr(Live[S].MatchKills) + ',"deaths":' + IntToStr(Live[S].MatchDeaths);
    end;
    if Motion and (Id > 0) and Live[S].Alive and (Live[S].Team <> TEAM_SPEC) and
       (Live[S].SampleTick > 0) and (GameTick >= Live[S].SampleTick) and (GameTick - Live[S].SampleTick <= 120) and
       (Abs(Live[S].X) <= 1000000) and (Abs(Live[S].Y) <= 1000000) then
      Result := Result + ',"x":' + IntToStr(Round(Live[S].X)) + ',"y":' + IntToStr(Round(Live[S].Y));
    if Motion and (Id > 0) and Live[S].Alive and (Live[S].Team <> TEAM_SPEC) and
       (FWebFrames[S] <> '') and (MonoMs - FWebFrameAt[S] < 1200) then
    begin
      Result := Result + ',"frames":' + JsonStr(TailFrames(FWebFrames[S],19));
      if FWebWeapons[S]<>'' then Result:=Result+',"weapons":'+JsonStr(TailFrames(FWebWeapons[S],3));
      if (Detail >= 2) and (FWebShots[S]<>'') then Result:=Result+',"shots":'+JsonStr(FWebShots[S]);
      if FWebColors[S]<>'' then Result:=Result+',"colors":'+JsonStr(FWebColors[S]);
    end;
    Result := Result + '}';
  end;
  Result := Result + ']';
  if Cfg.WebLiveChat then
  begin
    Result := Result + ',"chat":[';
    for S := Max(0, Length(FWebChat) - Chat) to High(FWebChat) do
    begin
      if S > Max(0, Length(FWebChat) - Chat) then
        Result := Result + ',';
      Result := Result + FWebChat[S].Line;
    end;
    Result := Result + ']';
  end;
  Result := Result + '}';
end;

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
{$I zs_engine_reload.inc}
{$I zs_engine_combat.inc}
{$I zs_engine_match.inc}
{$I zs_engine_admin.inc}
{$I zs_engine_webops.inc}
{$I zs_engine_balance.inc}
{$I zs_engine_mapvote.inc}
{$I zs_engine_climb.inc}
{$I zs_engine_climb_season.inc}
{$I zs_engine_tele.inc}

end.
