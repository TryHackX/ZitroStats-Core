library zitrostats_dll;

{ ZitroStats native core.

  Every export uses cdecl and never lets an exception reach the caller. All of them return at
  once except ZS_Shutdown, which waits while the engine thread writes what is pending and stops,
  and ZS_API_Top_Player_Copy, which waits for the engine and is never called from the game
  thread. Game events are only queued here; the engine thread does the work (see zs_engine).
  The input FIFO retains published events in memory until the worker consumes them. Publishing
  an event is independent of the worker's progress and preserves the order of game callbacks.

  The library pins itself on the first ZS_Init. A script reload therefore finds the running
  engine again instead of unloading code under running threads. ZS_Shutdown (called from the
  script's finalization) writes pending data and stops the threads; the next ZS_Init starts a
  fresh engine from the files.

  Lifecycle:
    ZS_Init             script folder, API version: ZS_API_VERSION when the engine runs,
                        -ZS_API_VERSION when main.pas comes from another release, 0 when the
                        engine could not start (nothing is left running then)
    ZS_Shutdown         writes pending data and stops the threads
    ZS_Is_Ready         1 once the data is loaded
    ZS_Get_Api_Version  the ZS_API_VERSION of this library
    ZS_Get_Version      the release of this library ('7.7.0'), for main.pas to tell a library of
                        another release (same API, other features and settings) at the start

  Event exports (Tick = Game.TickCount):
    ZS_Ev_Join          slot, name, SteamID (one Steam has confirmed; main.pas gives ''), HWID, IP (all
                        three '' for a bot), team, human, admin token
    ZS_Ev_Leave         slot, kicked
    ZS_Ev_Team          slot, new team
    ZS_Ev_Steam_Auth    slot, SteamID, state: 0 = Steam confirmed the player, STEAM_NAMED = their game named
                        the account and Steam has not answered yet, STEAM_THERE = the same of a player who was
                        there when the script started, anything else = Steam refused them
    ZS_Ev_Admin         slot, the admin token while the player has the server's admin rights, 0 when
                        he lost them (API 17; main.pas sends a change once a second)
    ZS_Ev_Spawn         slot, primary, secondary, position
    ZS_Ev_Kill          killer, victim, bullet id, weapon, EF_* flags (EF_SERVER_KILL: the server
                        killed the player itself, no death), victim weapon,
                        killer x/y, victim x/y, bullet x/y (valid with EF_BULLET), victim vest
    ZS_Ev_Damage        shooter, victim, bullet id, weapon, EF_* flags, damage, victim vest
                        before the hit, bullet x/y, bullet velocity x/y, victim x/y, victim health
                        before the hit, victim velocity x/y, shooter velocity x/y (pixels a tick)
    ZS_Ev_Ammo          slot, weapon, ammunition before and now, 1 = the reload key was down when
                        the magazine emptied, shooter position: shots and reloads
    ZS_Ev_Grenade       slot, grenades thrown, cluster (0/1), position
    ZS_Ev_Knife_Throw   slot, position
    ZS_Ev_Weapon        slot, primary, secondary, the ammunition of both
    ZS_Ev_Realistic     realistic mode switched on (1) or off (0) while the script runs
    ZS_Ev_Kit           slot, kit style
    ZS_Ev_Heal          slot, kits that healed, health got back from regenerating polygons (up to
                        the full health) and from medical, berserker and predator kits; the script
                        adds it up and sends it once a second and when the player leaves
    ZS_Ev_Flag          slot, FLAG_* kind, the team of the flag, FLAG_INFO_* bits (taken in its
                        base, a bot), position; humans and bots (API 28: the time of a capture is
                        the time the flag spent outside its base). Slot 0: FLAG_BASE = where a flag
                        stands in its base, FLAG_INBASE = which flags stand in their bases now
    ZS_Ev_Sample        slot, EF_A_* flags, weapon, ammo, jets, position
    ZS_Ev_Tick          once per second: team scores, time left, game style, 1 while the game is
                        paused (/pause: the seconds count for nothing)
    ZS_Ev_Map_Before    next map, final team scores, time left, score limit
    ZS_Ev_Map_After     map, game style, score limit, time limit, MF_* flags (MF_RUNNING = 16 only
                        from the script's start: the map already runs, its score is not new)
    ZS_Ev_Player_Score  slot, scoreboard kills, deaths (sent right before ZS_Ev_Map_Before); slot 0: the places
                        of the server instead of the kills, at the start and when they change
    ZS_Ev_Vote          slot, kind (1 map vote started, 2 kick vote started, 3 a vote cast for the
                        map vote that runs), target. With [MapVote] Enabled the map vote is the
                        library's: kind 1 (the vote menu, the server's /votemap; OnVoteMapStart
                        returns True so Soldat's own vote does not start) asks for a vote for that
                        map, kind 3 (F12) is a yes vote
    ZS_Ev_Map_List      the server's maps list: the number of maps, Game.MapsList.CurrentMapId, why
                        it is sent (MAPLIST_START, MAPLIST_MAPCHANGE, MAPLIST_ADMIN after /addmap,
                        /delmap or /loadlist, MAPLIST_CHANGED when the check of the script saw
                        another list), the tick and the names, each followed by a line break (#10)
    ZS_Ev_Ray           answer to an ACT_RAYCAST action: request id, RAY_CLEAR / RAY_BLOCKED /
                        RAY_UNKNOWN (Map.RayCast not calibrated yet)
    ZS_Ev_Move_Result   answer to an ACT_MOVE action: slot, team, MOVE_DONE / MOVE_ALIVE /
                        MOVE_FLAGGER / MOVE_REFUSED / MOVE_ALREADY
    ZS_Ev_Integrity     what the score guard of main.pas did: slot, IGE_* kind, team, a value (the
                        score it set back, or how many players IGE_RESPAWN put back on their
                        feet), 1 when a capture was taken back, text (the map of IGE_MAPCHANGE)
  Actions: ZS_Action_Begin once a tick (it returns how many wait, and 0 for a tick that comes
  less than 8 ms after the last one, when Soldat catches up after a stall), then ZS_Action_Next
  until 0 or the script's per-tick limit. After a nonempty Begin, call ZS_Action_End after
  applying the actions to finish the clock sample. ZS_Action_Slot, ZS_Action_Color,
  ZS_Action_Int and ZS_Action_Text describe the action
  ZS_Action_Next returned last (0 and '' after it returned 0); the text stays valid until the
  next ZS_Action_Next. They are for one reader, the game thread. The library keeps to the limits
  of a tick (4 console lines or big texts per player and 24 in all, 2 team moves or kicks, 2
  broadcasts, 4 server console lines, 8 ray casts) and leaves the rest for the next tick. Kinds:
  ACT_CONSOLE (slot, colour, text), ACT_BROADCAST (colour, text), ACT_BIGTEXT (slot, colour,
  text, Int 1 layer, Int 2,3 position, Int 4 scale x 10000, Int 5 time in ticks), ACT_WRITELN
  (text for the server console), ACT_SETTEAM (slot, team Int 1), ACT_KICK (slot, a last line to
  the player), ACT_RAYCAST - the library cannot see the map, so it asks the script whether the
  line from Int 2,3 to Int 6,7 is clear and waits for ZS_Ev_Ray with Int 1 - and
  ACT_MOVE: the team balance moves the player to team Int 1 (Int 2 = MOVE_DEAD_ONLY: only while
  dead), the script answers with ZS_Ev_Move_Result, and ACT_INTEGRITY, which carries the settings
  of the score guard (Int 1 = IG_* flags, Int 2 = the opponents a point needs). The map vote:
  ACT_VOTE_START (text = the map: the script keeps Game.VotePercent, sets it to 200 and calls
  Game.StartVoteMap, so the clients see the vote and F12 works while Soldat never passes it),
  ACT_VOTE_END (the percent goes back once Soldat's own vote has run out; Int 1 = the percent when
  the script does not know the old one, 0 = leave it), ACT_MAP_CHANGE (text = the map; Int 1 = 1:
  it is Game.NextMap, Map.NextMap moves the list on, otherwise Map.SetMap) and ACT_MAPVOTE, its
  settings (Int 1 = MV_* flags, Int 2 = [MapVote] RestoreVotePercent).
  ZS_Team_Join is called from a Game.Teams[n].OnBeforeJoin handler: it returns the team the
  player should enter (or -1 to keep a player in the team they have) at once, from a picture of
  the teams the engine keeps up to date; it never waits for the engine. A player who joins the
  server (OldTeam 255) always gets a team, never -1.
  ZS_Command copies the text and returns at once, 1 when it is a ZitroStats command; the script
  should then report the command as handled so it is neither processed further nor logged. The
  answer comes later, through the actions. /votemap (what F12 and the vote menu of the clients send
  too) is a ZitroStats command while [MapVote] Enabled and SlashVoteMap are on; /map and /nextmap
  always stay the server's.
  ZS_Claim_Token hands main.pas a random token, once per script. A script that is loaded again
  (a recompile or a change of the game mode) may claim it again. The admin arguments of
  ZS_Ev_Join and ZS_Command count only when they carry this token, and console commands need
  it, so another script cannot run admin commands through the library.
  Developer API (compatible with 4.5, see DEVELOPER_API.md): the ZS_API_Get_* functions answer
  at once. While the engine is busy those about a slot give 0 or '', the others may repeat their
  last value. The text that
  ZS_API_Get_Player_Name and ZS_API_Get_Top_Player return is one buffer, valid until the next of
  these calls, so they belong to the game thread; another library on a thread of its own uses
  ZS_API_Top_Player_Copy, which writes into a buffer of the caller. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  {$IFDEF WINDOWS}Windows,{$ENDIF}
  SysUtils, zs_types, zs_util, zs_identity, zs_engine, zs_commands, zs_crash, zs_maps, zs_bridge, zs_hook, zs_climb_live, zs_climb_show, zs_climb_kits,
  zs_mem, zs_tele;

const
  { the names of the maps list (ZS_Ev_Map_List) are read up to this length }
  MAPLIST_TEXT_MAX = 256 * 1024;
  GET_MODULE_HANDLE_EX_FLAG_PIN = 1;
  GET_MODULE_HANDLE_EX_FLAG_UNCHANGED_REFCOUNT = 2;
  GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS = 4;
{$IFNDEF WINDOWS}
  RTLD_NOW_FLAG = 2;
  RTLD_NODELETE_FLAG = $1000;
{$ENDIF}

type
  TReloadRunner = record
    Steam, Hwid, IP: AnsiString;
    Team: LongInt;
    Live: TLiveClimb;
    Event: TZSEvent;
  end;

var
  ReloadRunners: array[1..MAX_PLAYERS] of TReloadRunner;
  ReloadMap, ReloadDir: AnsiString;
  ReloadStyle, LastFrameTick: LongInt;
  ReloadAt: QWord;
  ReloadRoster: Boolean;
  TeamSpawnStyle: array[Boolean, 1..255] of Byte; { live ScriptCore slots; game thread only }
  PublishedSpawns: Boolean;
  Engine: TZSEngine = nil;
  { the log folder of the crash reports as last read (game thread) }
  CrashDir: AnsiString;
  Pinned: Boolean = False;
  CurAction: TZSAction;
  ActionTextBuf: AnsiString;
  ApiTextBuf: AnsiString;
  { another library asks the engine on a thread of its own (ZS_API_Top_Player_Copy) while the game
    thread may free it (ZS_Shutdown): the engine is freed only when no such call is inside }
  ExtLock: TRTLCriticalSection;

{$IFDEF WINDOWS}
function PinModuleHandle(Flags: DWORD; Addr: Pointer; var Module: HMODULE): BOOL; stdcall;
  external 'kernel32.dll' name 'GetModuleHandleExA';
{$ELSE}
type
  TDlInfo = record
    dli_fname: PAnsiChar;
    dli_fbase: Pointer;
    dli_sname: PAnsiChar;
    dli_saddr: Pointer;
  end;

function zs_dladdr(Addr: Pointer; var Info: TDlInfo): LongInt; cdecl; external 'dl' name 'dladdr';
function zs_dlopen(Name: PAnsiChar; Flags: LongInt): Pointer; cdecl; external 'dl' name 'dlopen';
{$ENDIF}

procedure PinModule;
{$IFDEF WINDOWS}
var
  H: HMODULE;
begin
  H := 0;
  if not Pinned then
    Pinned := PinModuleHandle(GET_MODULE_HANDLE_EX_FLAG_PIN or GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS, @PinModule, H);
end;
{$ELSE}
var
  Info: TDlInfo;
begin
  if Pinned then
    Exit;
  FillChar(Info, SizeOf(Info), 0);
  if (zs_dladdr(@PinModule, Info) <> 0) and (Info.dli_fname <> nil) then
    Pinned := zs_dlopen(Info.dli_fname, RTLD_NOW_FLAG or RTLD_NODELETE_FLAG) <> nil;
end;
{$ENDIF}

{ the file this code runs from, so the log can name it }
function SelfModulePath: AnsiString;
{$IFDEF WINDOWS}
var
  H: HMODULE;
  Buf: array[0..MAX_PATH] of AnsiChar;
  n: DWORD;
begin
  Result := '';
  H := 0;
  if not PinModuleHandle(GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS or GET_MODULE_HANDLE_EX_FLAG_UNCHANGED_REFCOUNT,
       @PinModule, H) or (H = 0) then
    Exit;
  n := GetModuleFileNameA(H, @Buf[0], MAX_PATH);
  if n > 0 then
    Result := Copy(StrPas(@Buf[0]), 1, n);
end;
{$ELSE}
var
  Info: TDlInfo;
begin
  Result := '';
  FillChar(Info, SizeOf(Info), 0);
  if (zs_dladdr(@PinModule, Info) <> 0) and (Info.dli_fname <> nil) then
    Result := StrPas(Info.dli_fname);
end;
{$ENDIF}

function Str(P: PChar; MaxLen: LongInt): AnsiString;
var
  N: LongInt;
begin
  if (P = nil) or (MaxLen <= 0) then Exit('');
  N := 0;
  while (N < MaxLen) and (P[N] <> #0) do Inc(N);
  SetString(Result, P, N);
end;

procedure Queue(var Ev: TZSEvent);
begin
  if Engine <> nil then
    Engine.PushEvent(Ev);
end;

{ ---------------- lifecycle ---------------- }

{ where the crash log goes: the log folder, or the data folder without one }
function CrashDirOf(E: TZSEngine): AnsiString;
begin
  if E.LogDir <> '' then
    Result := E.LogDir
  else
    Result := E.DataDir;
  UniqueString(Result);
end;

function ZS_Init(ScriptDir: PChar; ApiVersion: LongInt): LongInt; cdecl;
var
  Fresh: Boolean;
  Dir: AnsiString;
begin
  Result := 0;
  Fresh := False;
  try
    if ApiVersion <> ZS_API_VERSION then
      Exit(-ZS_API_VERSION);
    PinModule;
    BridgePush := @Queue;
    ClimbPush := @Queue;
    TelePush := @Queue;
    BridgeReset;
    if Engine = nil then
    begin
      Fresh := True;
      { ZS_Team_Spawn draws a spawn point with Random: without a seed every server start would
        hand them out in the same order }
      Randomize;
      Engine := TZSEngine.Create(Str(ScriptDir, 1024));
      Engine.LibraryPath := SelfModulePath;
      Engine.Start;
      { the log folder is known once Start has read settings.ini, here on the game thread; the
        engine thread changes it only at a settings reload, which no event asked for yet. Read
        without the state lock, which loading the database holds for long. }
      Dir := CrashDirOf(Engine);
    end
    else
    begin
      { the script was loaded again while the library kept running: the new main.pas claims the
        admin token again, and the settings of the score guard are sent to it again }
      Engine.NoteScriptReloaded;
      { a settings reload on the engine thread may give the log folder a new value; the engine can
        hold the state lock for long (loading the data, a timer), so the game thread never waits for
        it: busy, the folder read the last time stays }
      Dir := CrashDir;
      if System.TryEnterCriticalSection(Engine.StateLock) <> 0 then
      try
        Dir := CrashDirOf(Engine);
      finally
        LeaveCriticalSection(Engine.StateLock);
      end;
    end;
    CrashDir := Dir;
    CrashInstall(Dir, 'ZitroStats ' + ZS_VERSION_STR);
    CrashTrail('init', ApiVersion, 0);
    Result := ZS_API_VERSION;
  except
    Result := 0;
    { main.pas stays off after a failed start and never calls ZS_Shutdown: an engine this call
      created goes again, or the next ZS_Init would take it for a running one }
    if Fresh then
      try
        EnterCriticalSection(ExtLock);
        try
          FreeAndNil(Engine);
        finally
          LeaveCriticalSection(ExtLock);
        end;
      except
        Engine := nil;
      end;
  end;
end;

procedure ClearReloadRunners;
var
  S: LongInt;
begin
  for S := 1 to MAX_PLAYERS do ReloadRunners[S] := Default(TReloadRunner);
  ReloadMap := '';
  ReloadRoster := False;
end;

procedure SaveReloadRunners;
var
  S: LongInt;
begin
  ClearReloadRunners;
  if not Engine.IsReady then Exit;
  for S := 1 to MAX_PLAYERS do
    if Engine.ClimbReloadEvent(S, ReloadRunners[S].Event) and ClimbLiveTakeForReload(S, ReloadRunners[S].Live) then
    begin
      ReloadRunners[S].Steam := Engine.Identity.Slots[S].Steam;
      ReloadRunners[S].Hwid := Engine.Identity.Slots[S].Hwid;
      ReloadRunners[S].IP := Engine.Identity.Slots[S].IP;
      ReloadRunners[S].Team := Engine.Live[S].Team;
      ReloadMap := Engine.Match.MapName;
      ReloadStyle := Engine.Match.GameStyle;
      ReloadDir := Engine.ScriptDir;
    end;
  ReloadAt := GetTickCount64;
end;

{ Every step on its own: whatever fails, the engine goes (FreeAndNil clears the variable before the
  object is freed) - an engine left behind half stopped would take events no thread reads, and the
  next ZS_Init would reuse it instead of starting a new one. }
procedure ZS_Shutdown; cdecl;
begin
  try
    CrashTrail('shutdown', 0, 0);
    { the bullets of the last tick still count: they reach the engine before it stops }
    BridgeDrainShots;
  except
  end;
  try
    { the hooks in the server go while the script is away; the next ZS_Frame puts them back. The
      map walls go with the engine. }
    HookRemove;
    BridgeTimerOff;
    BridgeGeoReady := 0;
  except
  end;
  if Engine = nil then
    Exit;
  try
    Engine.Shutdown;
  except
  end;
  try
    SaveReloadRunners;
  except
  end;
  EnterCriticalSection(ExtLock);
  try
    try
      FreeAndNil(Engine);
    except
      Engine := nil;
    end;
  finally
    LeaveCriticalSection(ExtLock);
  end;
end;

function ZS_Is_Ready: LongInt; cdecl;
begin
  try
    Result := Ord((Engine <> nil) and Engine.IsReady);
  except
    Result := 0;
  end;
end;

var
  VersionText: AnsiString = ZS_VERSION_STR;

function ZS_Get_Version: PChar; cdecl;
begin
  Result := PChar(VersionText);
end;

function ZS_Get_Api_Version: LongInt; cdecl;
begin
  try
    Result := ZS_API_VERSION;
  except
    Result := 0;
  end;
end;

function ZS_Claim_Token: LongInt; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ClaimToken
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

{ ---------------- events ---------------- }

procedure ZS_Ev_Join(Slot: LongInt; Name, Steam, Hwid, IP: PChar; Team, Human, Admin, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
  Saved: ^TReloadRunner;
begin
  try
    Ev := NewEvent(zeJoin);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.S1 := Str(Name, 64);
    Ev.S2 := Str(Steam, 64);
    Ev.S3 := Str(Hwid, 64);
    Ev.S4 := Str(IP, 64);
    Ev.I[0] := Team;
    Ev.I[1] := Human and 1;
    Ev.I[2] := Ord((Engine <> nil) and Engine.TokenValid(Admin));
    { nothing the last player of the slot could use is left for the next one, before their events are read }
    if Engine <> nil then
      Engine.StaffForget(Slot);
    Queue(Ev);
    BridgeJoin(Slot, Ev.I[1]);
    if (Slot >= 1) and (Slot <= MAX_PLAYERS) and ReloadRoster then
    begin
      Saved := @ReloadRunners[Slot];
      if (Human = 3) and (Saved^.Live.TCount > 0) and (Saved^.Team = Team) and
         (Saved^.IP = Ev.S4) and (Saved^.Hwid = Trim(Ev.S3)) and
         (NormalizeSteam(Ev.S2) = Saved^.Steam) and ((Saved^.Steam <> '') or (Saved^.Hwid <> '')) then
      begin
        ClimbLiveResume(Slot, Saved^.Live);
        Saved^.Event.Tick := Tick;
        Queue(Saved^.Event);
      end;
      Saved^ := Default(TReloadRunner);
    end;
    CrashTrail('join', Slot, Human);
  except
  end;
end;

procedure ZS_Ev_Leave(Slot, Kicked, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeLeave);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kicked;
    if Engine <> nil then
      Engine.StaffForget(Slot);
    Queue(Ev);
    BridgeLeave(Slot);
    CrashTrail('leave', Slot, Kicked);
  except
  end;
end;

procedure ZS_Ev_Team(Slot, Team, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeTeam);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Team;
    Queue(Ev);
    BridgeRestart(Slot);
    CrashTrail('team', Slot, Team);
  except
  end;
end;

procedure ZS_Ev_Steam_Auth(Slot: LongInt; Steam: PChar; State, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeSteamAuth);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.S1 := Str(Steam, 64);
    Ev.I[0] := State;
    Queue(Ev);
    CrashTrail('steam auth', Slot, State);
  except
  end;
end;

procedure ZS_Ev_Admin(Slot, IsAdmin: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeAdmin);
    Ev.Slot := Slot;
    { as the admin of ZS_Ev_Join: only with the token main.pas claimed; 0 takes the rights away }
    Ev.I[0] := Ord((Engine <> nil) and Engine.TokenValid(IsAdmin));
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Spawn(Slot, Primary, Secondary, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeSpawn);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Primary;
    Ev.I[1] := Secondary;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
    BridgeRestart(Slot);
    ClimbLiveSpawn(Slot, Tick, X, Y);
  except
  end;
end;

procedure ZS_Ev_Kill(Killer, Victim, BulletId, Weapon, Flags, VictimWeapon, Tick: LongInt;
  KX, KY, VX, VY, BX, BY, VictimVest: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeKill);
    Ev.Tick := Tick;
    Ev.Slot := Killer;
    Ev.Slot2 := Victim;
    Ev.I[0] := BulletId;
    Ev.I[1] := Weapon;
    Ev.I[2] := Flags;
    Ev.I[3] := VictimWeapon;
    Ev.F[0] := KX;
    Ev.F[1] := KY;
    Ev.F[2] := VX;
    Ev.F[3] := VY;
    Ev.F[4] := BX;
    Ev.F[5] := BY;
    Ev.F[6] := VictimVest;
    BridgeAddToKill(Ev);
    Queue(Ev);
    CrashTrail('kill', Killer, Victim);
  except
  end;
end;

procedure ZS_Ev_Damage(Shooter, Victim, BulletId, Weapon, Flags, Tick: LongInt;
  Damage, VictimVest, BX, BY, BVX, BVY, VX, VY, VictimHealth, VictimVelX, VictimVelY, ShooterVelX,
  ShooterVelY: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeDamage);
    Ev.Tick := Tick;
    Ev.Slot := Shooter;
    Ev.Slot2 := Victim;
    Ev.I[0] := BulletId;
    Ev.I[1] := Weapon;
    Ev.I[2] := Flags;
    Ev.F[0] := Damage;
    Ev.F[1] := VictimVest;
    Ev.F[2] := BX;
    Ev.F[3] := BY;
    Ev.F[4] := BVX;
    Ev.F[5] := BVY;
    Ev.F[6] := VX;
    Ev.F[7] := VY;
    Ev.F[8] := VictimHealth;
    Ev.F[9] := VictimVelX;
    Ev.F[10] := VictimVelY;
    Ev.F[11] := ShooterVelX;
    Ev.F[12] := ShooterVelY;
    BridgeAddToDamage(Ev);
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Grenade(Slot, Count, Cluster, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeGrenade);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Count;
    Ev.I[1] := Cluster;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Knife_Throw(Slot, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeKnifeThrow);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Weapon(Slot, Primary, Secondary, PrimaryAmmo, SecondaryAmmo, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeWeapon);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Primary;
    Ev.I[1] := Secondary;
    Ev.I[2] := PrimaryAmmo;
    Ev.I[3] := SecondaryAmmo;
    { the ammunition of both weapons is known (the reload tracking uses it) }
    Ev.I[4] := 1;
    Queue(Ev);
    BridgeWeapon(Slot, Primary, PrimaryAmmo);
  except
  end;
end;

procedure ZS_Ev_Ammo(Slot, Weapon, OldAmmo, NewAmmo, Flags, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeAmmo);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Weapon;
    Ev.I[1] := OldAmmo;
    Ev.I[2] := NewAmmo;
    Ev.I[3] := Flags;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Realistic(Realistic, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeRealistic);
    Ev.Tick := Tick;
    Ev.I[0] := Realistic;
    Queue(Ev);
  except
  end;
end;

{ 1 = the health the kit gave was read from memory and counted here (main.pas then counts
  nothing), 0 = main.pas counts it from its own reading }
function ZS_Ev_Kit(Slot, Style, Tick: LongInt): LongInt; cdecl;
var
  Ev: TZSEvent;
  Heal: Single;
begin
  Result := 0;
  try
    Ev := NewEvent(zeKit);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Style;
    Queue(Ev);
    if BridgeKitHeal(Slot, Style, Heal) then
    begin
      Result := 1;
      if Heal > 0 then
      begin
        Ev := NewEvent(zeHeal);
        Ev.Tick := Tick;
        Ev.Slot := Slot;
        Ev.I[0] := 1;
        Ev.F[1] := Heal;
        Queue(Ev);
      end;
    end;
  except
    Result := 0;
  end;
end;

procedure ZS_Ev_Heal(Slot, Kits, Tick: LongInt; Regen, Kit: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeHeal);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kits;
    Ev.F[0] := Regen;
    Ev.F[1] := Kit;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Flag(Slot, Kind, Team, Info, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeFlag);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kind;
    Ev.I[1] := Team;
    Ev.I[2] := Info;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
    { [Climb]: the clock of the capper stops at this tick on his next HUD, before the engine got the event }
    if (Kind = FLAG_SCORE) and (Info and FLAG_INFO_BOT = 0) then
      ClimbLiveCaptured(Slot, Tick);
  except
  end;
end;

procedure ZS_Ev_Sample(Slot, Flags, Weapon, Ammo, Jets, Tick: LongInt; X, Y: Single); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeSample);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Flags;
    Ev.I[1] := Weapon;
    Ev.I[2] := Ammo;
    Ev.I[3] := Jets;
    Ev.F[0] := X;
    Ev.F[1] := Y;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Tick(Tick, Alpha, Bravo, Charlie, Delta, TimeLeft, GameStyle, Paused: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeTick);
    Ev.Tick := Tick;
    Ev.I[0] := Alpha;
    Ev.I[1] := Bravo;
    Ev.I[2] := Charlie;
    Ev.I[3] := Delta;
    Ev.I[4] := TimeLeft;
    Ev.I[5] := GameStyle;
    Ev.I[6] := Paused;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Map_Before(NextMap: PChar; Alpha, Bravo, Charlie, Delta, TimeLeft, ScoreLimit, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeMapBefore);
    Ev.Tick := Tick;
    Ev.S1 := Str(NextMap, 64);
    Ev.I[0] := Alpha;
    Ev.I[1] := Bravo;
    Ev.I[2] := Charlie;
    Ev.I[3] := Delta;
    Ev.I[4] := TimeLeft;
    Ev.I[5] := ScoreLimit;
    Queue(Ev);
    CrashTrail('map end', Alpha, Bravo);
  except
  end;
end;

procedure ZS_Ev_Map_After(MapName: PChar; GameStyle, ScoreLimit, TimeLimit, Flags, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeMapAfter);
    Ev.Tick := Tick;
    Ev.S1 := Str(MapName, 64);
    Ev.I[0] := GameStyle;
    Ev.I[1] := ScoreLimit;
    Ev.I[2] := TimeLimit;
    Ev.I[3] := Flags;
    { R6: the walls of the map before are no walls of this one; the engine says when it has these }
    BridgeGeoReady := 0;
    ReloadRoster := (ReloadMap <> '') and (Flags and MF_RUNNING <> 0) and
      (Engine <> nil) and (Engine.ScriptDir = ReloadDir) and (ReloadMap = Ev.S1) and
      (ReloadStyle = GameStyle) and (Int64(Tick) >= LastFrameTick) and
      (Int64(Tick) - LastFrameTick <= 2) and (GetTickCount64 - ReloadAt < 30000);
    if not ReloadRoster and (ReloadMap <> '') then ClearReloadRunners;
    { what the game thread kept of the map before (zones, ghost, replay) goes before the engine hears
      of the new one: queued first, the engine could publish the new map's zones and ghost before
      this forgets them }
    BridgeMapChange;
    Queue(Ev);
    CrashTrail('map start', GameStyle, Flags);
  except
  end;
end;

procedure ZS_Ev_Player_Score(Slot, Kills, Deaths, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zePlayerScore);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kills;
    Ev.I[1] := Deaths;
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Vote(Slot, Kind: LongInt; Target: PChar; Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeVote);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kind;
    Ev.S1 := Str(Target, 64);
    Queue(Ev);
    CrashTrail('vote', Slot, Kind);
  except
  end;
end;

{ the server's maps list (the map vote); Names = every name followed by #10 }
procedure ZS_Ev_Map_List(Count, CurrentId, Reason, Tick: LongInt; Names: PChar); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeMapList);
    Ev.Tick := Tick;
    Ev.I[0] := Count;
    Ev.I[1] := CurrentId;
    Ev.I[2] := Reason;
    Ev.S1 := Str(Names, MAPLIST_TEXT_MAX);
    Queue(Ev);
    CrashTrail('map list', Count, Reason);
  except
  end;
end;

procedure ZS_Ev_Ray(RequestId, Answer, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeRay);
    Ev.Tick := Tick;
    Ev.I[0] := RequestId;
    Ev.I[1] := Answer;
    Queue(Ev);
  except
  end;
end;

{ the score guard of main.pas took something back or repaired something }
procedure ZS_Ev_Integrity(Slot, Kind, Team, Value, Extra: LongInt; Text: PChar; Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeIntegrity);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Kind;
    Ev.I[1] := Team;
    Ev.I[2] := Value;
    Ev.I[3] := Extra;
    Ev.S1 := Str(Text, 64);
    Queue(Ev);
  except
  end;
end;

procedure ZS_Ev_Move_Result(Slot, Team, MoveResult, Tick: LongInt); cdecl;
var
  Ev: TZSEvent;
begin
  try
    Ev := NewEvent(zeMoveResult);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.I[0] := Team;
    Ev.I[1] := MoveResult;
    Queue(Ev);
  except
  end;
end;

{ API 27. The script samples Soldat's live spawn properties in small batches.
  Keep slot IDs, not coordinates: the script validates the selected point and
  reads its actual position when placing a redirected player. }
function ZS_Team_Spawn(Op, ID, Team: LongInt): LongInt; cdecl;
var
  Slots: array[1..255] of Byte;
  k, Count: LongInt;
begin
  Result := 0;
  try
    case Op of
      0: FillChar(TeamSpawnStyle[not PublishedSpawns], SizeOf(TeamSpawnStyle[False]), 0);
      1: if (ID >= 1) and (ID <= 255) and (Team >= TEAM_ALPHA) and (Team <= TEAM_DELTA) then
           TeamSpawnStyle[not PublishedSpawns,ID] := Team;
      2: if (Team >= TEAM_ALPHA) and (Team <= TEAM_DELTA) then
         begin
           Count := 0;
           for k := 1 to 255 do
             if TeamSpawnStyle[PublishedSpawns,k] = Team then
             begin
               Inc(Count);
               Slots[Count] := k;
             end;
           if Count > 0 then Result := Slots[1 + Random(Count)];
         end;
      3: PublishedSpawns := not PublishedSpawns;
    end;
  except
    Result := 0;
  end;
end;

{ OnBeforeJoin: OldTeam 255 for a player who is joining the server. The answer is never -1 for
  such a player, because the server would send them away as if it were full. }
function ZS_Team_Join(Slot, Team, OldTeam, Tick: LongInt): LongInt; cdecl;
begin
  Result := Team;
  try
    if Engine <> nil then
      Result := Engine.TeamJoinAdvice(Slot, Team, OldTeam, Tick);
    if ((OldTeam < 0) or (OldTeam > TEAM_SPEC)) and ((Result < 0) or (Result > TEAM_SPEC)) then
      Result := Team;
  except
    Result := Team;
  end;
end;

function ZS_Command(Slot: LongInt; Text: PChar; Source, AdminToken, Tick: LongInt): LongInt; cdecl;
var
  S, First: AnsiString;
  Sp: LongInt;
  Ev: TZSEvent;
  AdminOk, Mine: Boolean;
begin
  Result := 0;
  try
    if (Engine = nil) or (Text = nil) then
      Exit;
    { a chat line for the website: queued as it is, never parsed as a command }
    if Source = SRC_SAY then
    begin
      Ev := NewEvent(zeCommand);
      Ev.Tick := Tick;
      Ev.Slot := Slot;
      Ev.S1 := Str(Text, 256);
      Ev.I[0] := SRC_SAY;
      Queue(Ev);
      Exit;
    end;
    AdminOk := Engine.TokenValid(AdminToken);
    if (Source = SRC_CONSOLE) and not AdminOk then
      Exit;
    S := Trim(Str(Text, 256));
    Sp := Pos(' ', S);
    if Sp > 0 then
      First := Copy(S, 1, Sp - 1)
    else
      First := S;
    Mine := IsZitroCommandFrom(First, Source) and ((Engine.ClimbOff = 0) or not IsClimbSharedWord(First));
    { /votemap - also what F12 and the vote menu of the clients send - belongs to the map vote while
      [MapVote] Enabled and SlashVoteMap are on (the engine keeps MapVoteSlash); otherwise it is
      the server's own }
    if not Mine and (Source = SRC_COMMAND) and (Engine.MapVoteSlash <> 0) and IsVoteMapWord(First) then
      Mine := True;
    if not Mine then
    begin
      { Soldat's own admin commands stay the server's; audit.log still records who ran them }
      if AdminOk and (Source <> SRC_CHAT) and IsSoldatAdminLine(S) then
      begin
        Ev := NewEvent(zeCommand);
        Ev.Tick := Tick;
        Ev.Slot := Slot;
        Ev.S1 := S;
        Ev.I[0] := Source;
        Ev.I[1] := 1;
        Ev.I[2] := 1;
        Queue(Ev);
      end
      { [Rights]: the server refuses /kick, /map and the like to a player; the library does them for one who may use
        them by their SteamID }
      else if not AdminOk and (Source = SRC_COMMAND) and Engine.StaffServer(Slot, First) then
      begin
        Ev := NewEvent(zeCommand);
        Ev.Tick := Tick;
        Ev.Slot := Slot;
        Ev.S1 := S;
        Ev.I[0] := Source;
        Ev.I[2] := 2;
        Queue(Ev);
        Result := 1;
      end;
      Exit;
    end;
    Ev := NewEvent(zeCommand);
    Ev.Tick := Tick;
    Ev.Slot := Slot;
    Ev.S1 := S;
    Ev.I[0] := Source;
    Ev.I[1] := Ord(AdminOk);
    Queue(Ev);
    Result := 1;
    CrashTrail('command', Slot, Source);
  except
    Result := 0;
  end;
end;

{ ---------------- [Bridges]: the server read directly ---------------- }

{ the first call of every tick: the bullets of the last tick, the humans followed from the server's
  memory (bit = slot - 1: main.pas leaves those out of its own TrackPlayer), the bots' lives }
function ZS_Frame(Tick: LongInt): LongInt; cdecl;
begin
  Result := 0;
  try
    if ReloadRoster then ClearReloadRunners;
    LastFrameTick := Tick;
    Result := BridgeFrame(Tick);
  except
    Result := 0;
  end;
end;

{ [Climb]: the flags the bots of the ghost and the replay could take or return now (Mask: 1 = red, 2 = blue) and
  where they are: the bots keep away from them }
procedure ZS_Climb_LiveFlags(Mask: LongInt; RedX, RedY, BlueX, BlueY: Single); cdecl;
begin
  try ShowLiveFlags(Mask, RedX, RedY, BlueX, BlueY); except end;
end;

procedure ZS_Web_Object(Tick, Id, Style: LongInt; X,Y: Single); cdecl;
begin
  try ClimbLiveObject(Tick,Id,Style,X,Y); except end;
end;

{ [Climb] (API 18): the slots that pressed R since the last call (bit = slot - 1); main.pas calls it
  right after ZS_Frame on a climb server and respawns them in the same tick }
function ZS_Climb_Tick(Tick: LongInt): LongInt; cdecl;
begin
  try
    Result := ClimbLiveTakeResets;
  except
    Result := 0;
  end;
end;

{ [Climb] (API 30): the slots a tunnel or a launch pad of the map moves in this tick (bit = slot - 1; zs_tele),
  read by main.pas right after the resets of ZS_Climb_Tick; for each ZS_Tele_Value(Slot, Field): 0 what to do
  (1 Move to x, y then SetVelocity, 2 SetVelocity only), 1 x, 2 y, 3 vx, 4 vy (hundredths); then
  ZS_Tele_Done(Slot, Tick, Ok, Ping) with Ok = 0 when the player was gone and his ping in milliseconds }
function ZS_Tele_Tick(Tick: LongInt): LongInt; cdecl;
begin
  try
    Result := TeleTakeMask;
  except
    Result := 0;
  end;
end;

function ZS_Tele_Value(Slot, Field: LongInt): LongInt; cdecl;
begin
  try
    Result := TeleValue(Slot, Field);
  except
    Result := 0;
  end;
end;

function ZS_Tele_Done(Slot, Tick, Ok, Ping: LongInt): LongInt; cdecl;
begin
  Result := 0;
  try
    TeleDone(Slot, Tick, Ok, Ping);
  except
  end;
end;

{ [Climb] (API 19): the marks of this tick, read by main.pas right after ZS_Climb_Tick - the texts of
  the HUD, the race markers, the trails and the place of the ghost; then ZS_Climb_Mark(k, Field) for
  k = 0 .. count - 1 (the fields: ShowMark in zs_climb_show.pas) }
function ZS_Climb_Marks: LongInt; cdecl;
begin
  try
    Result := ShowMarkCount;
  except
    Result := 0;
  end;
end;

function ZS_Climb_Mark(k, Field: LongInt): LongInt; cdecl;
begin
  try
    Result := ShowMark(k, Field);
  except
    Result := 0;
  end;
end;

{ [Climb] (API 29): every number of mark k in one call (the fields 0 .. 11 of ZS_Climb_Mark) instead of a
  call for each: 1 = written, 0 = no such mark. k = -1 writes 100 + the number of the field to each one
  and returns ZS_API_VERSION - main.pas checks with it that its interpreter passes numbers by reference }
function ZS_Climb_MarkAll(k: LongInt; var Slot, X, Y, Kind, F4, F5, F6, F7, F8, F9, F10,
  F11: LongInt): LongInt; cdecl;
begin
  try
    if k = -1 then
    begin
      Slot := 100; X := 101; Y := 102; Kind := 103; F4 := 104; F5 := 105;
      F6 := 106; F7 := 107; F8 := 108; F9 := 109; F10 := 110; F11 := 111;
      Result := ZS_API_VERSION;
      Exit;
    end;
    Result := 0;
    if (k < 0) or (k >= ShowMarkCount) then
      Exit;
    Slot := ShowMark(k, 0); X := ShowMark(k, 1); Y := ShowMark(k, 2); Kind := ShowMark(k, 3);
    F4 := ShowMark(k, 4); F5 := ShowMark(k, 5); F6 := ShowMark(k, 6); F7 := ShowMark(k, 7);
    F8 := ShowMark(k, 8); F9 := ShowMark(k, 9); F10 := ShowMark(k, 10); F11 := ShowMark(k, 11);
    Result := 1;
  except
    Result := 0;
  end;
end;

{ [Climb]: the kits of a climb map: the library plans them, main.pas creates them (Op = K_* of zs_climb_kits.pas) }
function ZS_Climb_Kits(Op, Id, Value, X, Y: LongInt): LongInt; cdecl;
begin
  try
    Result := KitControl(Op, Id, Value, X, Y);
  except
    Result := 0;
  end;
end;

{ [Climb] (API 23): the slot of the bot of a track (0 the ghost of the record, 1 the replay a player asked
  for) after main.pas bound it, 0 = gone; 1 = its soldier is written directly, 0 = main.pas plays the marks }
function ZS_Climb_GhostTrack(Track, Slot: LongInt): LongInt; cdecl;
var
  Use: LongInt;
begin
  try
    Use := 0;
    if (Slot >= 1) and (Slot <= 32) and MemBound(Slot) then
      Use := Slot;
    if not (Track in [TRACK_WR, TRACK_REPLAY]) then Exit(0);
    ShowSetBotSlot(Track, Use);
    Result := Ord(Use > 0);
  except
    Result := 0;
  end;
end;

procedure ZS_Ev_Appearance(Slot, Shirt, Pants, Skin: LongInt); cdecl;
var E: TZSEvent;
begin
  try
    E:=NewEvent(zeClimb); E.Slot:=Slot; E.I[0]:=CL_APPEARANCE;
    E.I[1]:=Shirt and $ffffff; E.I[2]:=Pants and $ffffff; E.I[3]:=Skin and $ffffff;
    Queue(E);
  except
    { Keep script callbacks independent of the lifetime of the library. }
  end;
end;

{ The SC3 bot slot exists even when native movement is unavailable. }
procedure ZS_Climb_BotResult(Request, Slot: LongInt); cdecl;
var
  E: TZSEvent;
begin
  try
    E := NewEvent(zeClimb);
    E.I[0] := CL_REPLAY_BOT;
    E.I[1] := Request;
    E.I[2] := Slot;
    Queue(E);
  except
    { Never unwind a DLL exception into SC3. }
  end;
end;

{ [Climb] (API 20): the text of mark k (the HUD line), valid until the next ZS_Climb_MarkText }
var
  MarkTextBuf: AnsiString = '';

function ZS_Climb_MarkText(k: LongInt): PChar; cdecl;
begin
  try
    MarkTextBuf := ShowMarkText(k);
  except
    MarkTextBuf := '';
  end;
  Result := PChar(MarkTextBuf);
end;

{ the soldier of a slot: Obj is the script's player object (ScriptCore passes the object itself),
  X, Y its Player.X, Player.Y of this moment; 1 = bound }
function ZS_Bind(Slot: LongInt; Obj: Pointer; X, Y: Single): LongInt; cdecl;
begin
  Result := 0;
  try
    Result := BridgeBind(Slot, Obj, X, Y);
  except
    Result := 0;
  end;
end;

{ once a second, one player: his properties against the server's memory (State: bit 0 alive, 1 on
  the ground, 2 prone, 3 flagger; Keys: bit 0 left, 1 right, 2 up, 3 crouch, 4 fire, 5 jetpack,
  6 grenade, 7 change weapon, 8 throw weapon, 9 reload, 10 prone, 11 flag throw). 1 = the same,
  0 = a difference (the reading is off for good, main.pas reads the properties), -1 = not checked }
function ZS_Check(Slot, State, W, A, SW, SA, Gren, Jets, Team, Keys: LongInt; X, Y, Health, Vest: Single): LongInt;
  cdecl;
begin
  Result := -1;
  try
    Result := BridgeCheck(Slot, State, W, A, SW, SA, Gren, Jets, Team, Keys, X, Y, Health, Vest);
  except
    Result := -1;
  end;
end;

{ 1 = shot hook, 2 = soldier memory, 4 = hit-zone hook, 8 = the walls of the map are loaded,
  16 = ScriptCore can skip binding player positions until the next status refresh. }
function ZS_Bridges: LongInt; cdecl;
begin
  Result := 0;
  try
    Result := BridgeState;
    if (BridgeWantMemory = 0) or MemBindUnavailable then Result := Result or 16;
  except
    Result := 0;
  end;
end;

{ OnDamage with the ids only (Damage as OnDamage got it, above 0): 1 = read and queued, 0 = the
  players cannot be read - main.pas sends ZS_Ev_Damage }
function ZS_Ev_Hit(Shooter, Victim, BulletId, Tick: LongInt; Damage: Single): LongInt; cdecl;
var
  Ev: TZSEvent;
begin
  Result := 0;
  try
    if BridgeHit(Shooter, Victim, BulletId, Tick, Damage, Ev) then
    begin
      Queue(Ev);
      Result := 1;
    end;
  except
    Result := 0;
  end;
end;

{ OnKill with the ids only (Flags: EF_SERVER_KILL when the server killed the player itself): 1 =
  read and queued, 0 = main.pas sends ZS_Ev_Kill }
function ZS_Ev_Death(Killer, Victim, BulletId, Flags, Tick: LongInt): LongInt; cdecl;
var
  Ev: TZSEvent;
begin
  Result := 0;
  try
    if BridgeDeath(Killer, Victim, BulletId, Flags, Tick, Ev) then
    begin
      Queue(Ev);
      Result := 1;
      CrashTrail('kill', Killer, Victim);
    end;
  except
    Result := 0;
  end;
end;

{ ---------------- output ---------------- }

function ZS_Action_Begin: LongInt; cdecl;
begin
  Result := 0;
  try
    if Engine <> nil then
      Result := Engine.BeginActions;
  except
    Result := 0;
  end;
  if Result = 0 then
    try BridgeTickEnd; except end;
end;

procedure ZS_Action_End; cdecl;
begin
  try BridgeTickEnd; except end;
end;

{ the action the script reads after ZS_Action_Next said 0: nothing, not the last one again }
procedure ClearAction;
begin
  try
    CurAction := NewAction(ACT_NONE, 0, 0, '');
    ActionTextBuf := '';
  except
  end;
end;

function ZS_Action_Next: LongInt; cdecl;
begin
  Result := 0;
  try
    if (Engine <> nil) and Engine.PopAction(CurAction) then
    begin
      ActionTextBuf := CurAction.Text;
      Result := CurAction.Kind;
      CrashTrail('script action', CurAction.Kind, CurAction.Slot);
    end
    else
      ClearAction;
  except
    Result := 0;
    ClearAction;
  end;
end;

function ZS_Action_Slot: LongInt; cdecl;
begin
  try
    Result := CurAction.Slot;
  except
    Result := 0;
  end;
end;

function ZS_Action_Color: LongInt; cdecl;
begin
  try
    Result := CurAction.Color;
  except
    Result := 0;
  end;
end;

{ Index 1..3 = P1..P3; 4 = F1 x 10000 (BigText scale), 5 = F2 rounded (BigText time in ticks);
  6, 7 = P4, P5. Scripts get whole numbers only, floating point results are not passed through
  the script engine. }
function ZS_Action_Int(Index: LongInt): LongInt; cdecl;
begin
  try
    case Index of
      1: Result := CurAction.P1;
      2: Result := CurAction.P2;
      3: Result := CurAction.P3;
      4: Result := Round(CurAction.F1 * 10000);
      5: Result := Round(CurAction.F2);
      6: Result := CurAction.P4;
      7: Result := CurAction.P5;
      else Result := 0;
    end;
  except
    Result := 0;
  end;
end;

{ valid until the next ZS_Action_Next: the buffer holds the text of the current action only }
function ZS_Action_Text: PChar; cdecl;
begin
  try
    Result := PChar(ActionTextBuf);
  except
    Result := PChar('');
  end;
end;

{ ---------------- developer API (compatible with 4.5) ---------------- }

function ZS_API_Get_Player_Stat(SlotID: LongInt; StatID: LongInt): Double; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ApiPlayerStat(SlotID, StatID)
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Player_Name(SlotID: LongInt): PChar; cdecl;
begin
  try
    if Engine <> nil then
      ApiTextBuf := Engine.ApiPlayerName(SlotID)
    else
      ApiTextBuf := '';
  except
    ApiTextBuf := '';
  end;
  Result := PChar(ApiTextBuf);
end;

function ZS_API_Get_Player_Rank(SlotID: LongInt): LongInt; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ApiPlayerRank(SlotID)
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Profile_Stat(ProfileID: LongInt; StatID: LongInt): Double; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ApiProfileStat(ProfileID, StatID)
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Profile_Count: LongInt; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ApiProfileCount
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Top_Player(Rank: LongInt): PChar; cdecl;
begin
  try
    if Engine <> nil then
      ApiTextBuf := Engine.ApiTopPlayer(Rank)
    else
      ApiTextBuf := '';
  except
    ApiTextBuf := '';
  end;
  Result := PChar(ApiTextBuf);
end;

{ For another library of the server, on a thread of its own - never the game thread, it waits
  for the statistics: the account at a position of the ranking (!top) as name, tab, SteamID,
  copied into Buf of Size bytes with the closing zero. The result is the length; 0 = nobody,
  and Buf is then an empty string. }
function TopPlayerInto(Rank: LongInt; Computer: Boolean; Buf: PChar; Size: LongInt; Account: Boolean = False): LongInt;
var
  S: AnsiString;
begin
  Result := 0;
  try
    if (Buf = nil) or (Size < 1) then
      Exit;
    Buf[0] := #0;
    if Size < 2 then
      Exit;
    S := '';
    EnterCriticalSection(ExtLock);
    try
      if Engine <> nil then
        S := Engine.ApiTopPlayerWait(Rank, Computer, Account);
    finally
      LeaveCriticalSection(ExtLock);
    end;
    if Length(S) >= Size then
      SetLength(S, Size - 1);
    if S <> '' then
      Move(S[1], Buf^, Length(S));
    Buf[Length(S)] := #0;
    Result := Length(S);
  except
    Result := 0;
  end;
end;

function ZS_API_Top_Player_Copy(Rank: LongInt; Buf: PChar; Size: LongInt): LongInt; cdecl;
begin
  Result := TopPlayerInto(Rank, False, Buf, Size);
end;

{ The same as ZS_API_Top_Player_Copy with the computer of the account as well (API 17): name, tab,
  SteamID, tab, HWID. Another library can then find an account without a SteamID by its computer
  instead of by a name anybody can take. }
function ZS_API_Top_Player_Copy2(Rank: LongInt; Buf: PChar; Size: LongInt): LongInt; cdecl;
begin
  Result := TopPlayerInto(Rank, True, Buf, Size);
end;

{ The same text (name, tab, SteamID, tab, HWID) of the account with this number instead of the one
  at a position (API 31): the website names who asks by it, and another library finds its own
  account of that player. }
function ZS_API_Account_Copy(Id: LongInt; Buf: PChar; Size: LongInt): LongInt; cdecl;
begin
  Result := TopPlayerInto(Id, True, Buf, Size, True);
end;

{ [Rights] (API 32): 1 = the player of the slot may use this command of the admins (its name without ! or /) by their
  SteamID, of this script or of another one: AntiFake asks for its own. 0 = no, also for an admin of the server, whose
  rights the server knows. For the thread of the scripts }
function ZS_API_Staff_May(Slot: LongInt; Cmd: PChar): LongInt; cdecl;
begin
  Result := 0;
  try
    if (Engine <> nil) and (Cmd <> nil) then
      Result := Ord(Engine.StaffMay(Slot, Str(Cmd, 32)));
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Server_Peak: LongInt; cdecl;
begin
  try
    if Engine <> nil then
      Result := Engine.ApiServerPeak
    else
      Result := 0;
  except
    Result := 0;
  end;
end;

function ZS_API_Get_Player_HUD(SlotID: LongInt): LongInt; cdecl;
begin
  try
    Result := Ord((Engine <> nil) and Engine.ApiPlayerHud(SlotID));
  except
    Result := 0;
  end;
end;

exports
  ZS_Init,
  ZS_Shutdown,
  ZS_Is_Ready,
  ZS_Get_Api_Version,
  ZS_Get_Version,
  ZS_Claim_Token,
  ZS_Ev_Join,
  ZS_Ev_Leave,
  ZS_Ev_Team,
  ZS_Ev_Steam_Auth,
  ZS_Ev_Admin,
  ZS_Ev_Appearance,
  ZS_Ev_Spawn,
  ZS_Ev_Kill,
  ZS_Ev_Damage,
  ZS_Ev_Grenade,
  ZS_Ev_Knife_Throw,
  ZS_Ev_Weapon,
  ZS_Ev_Ammo,
  ZS_Ev_Realistic,
  ZS_Ev_Kit,
  ZS_Ev_Heal,
  ZS_Ev_Flag,
  ZS_Ev_Sample,
  ZS_Ev_Tick,
  ZS_Ev_Map_Before,
  ZS_Ev_Map_After,
  ZS_Ev_Player_Score,
  ZS_Ev_Vote,
  ZS_Ev_Map_List,
  ZS_Ev_Ray,
  ZS_Ev_Move_Result,
  ZS_Ev_Integrity,
  ZS_Team_Join,
  ZS_Team_Spawn,
  ZS_Command,
  ZS_Action_Begin,
  ZS_Action_End,
  ZS_Action_Next,
  ZS_Action_Slot,
  ZS_Action_Color,
  ZS_Action_Int,
  ZS_Action_Text,
  ZS_API_Get_Player_Stat,
  ZS_API_Get_Player_Name,
  ZS_API_Get_Player_Rank,
  ZS_API_Get_Profile_Stat,
  ZS_API_Get_Profile_Count,
  ZS_API_Get_Top_Player,
  ZS_API_Top_Player_Copy,
  ZS_API_Top_Player_Copy2,
  ZS_API_Account_Copy,
  ZS_API_Staff_May,
  ZS_API_Get_Server_Peak,
  ZS_API_Get_Player_HUD,
  ZS_Frame,
  ZS_Climb_Tick,
  ZS_Tele_Tick,
  ZS_Tele_Value,
  ZS_Tele_Done,
  ZS_Climb_LiveFlags,
  ZS_Web_Object,
  ZS_Climb_Marks,
  ZS_Climb_Mark,
  ZS_Climb_MarkText,
  ZS_Climb_MarkAll,
  ZS_Climb_Kits,
  ZS_Climb_GhostTrack,
  ZS_Climb_BotResult,
  ZS_Bind,
  ZS_Check,
  ZS_Bridges,
  ZS_Ev_Hit,
  ZS_Ev_Death;

begin
  InitCriticalSection(ExtLock);
end.
