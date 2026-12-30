program test_staff;

{ [Rights] (zs_engine_staff.inc): commands of the admins by a SteamID - of settings.ini and of the website's list - only
  after the answer of Steam, only the ones named, and gone with the player. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, StrUtils, Classes, zs_types, zs_util, zs_config, zs_fileio, zs_db, zs_engine, zs_commands, zs_help,
  zs_testkit, zs_testengine;

var
  Dir: AnsiString;
  Kinds: array of TZSAction;

procedure Settle;
var
  A: TZSAction;
  T0: Int64;
begin
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 20000) do
    Sleep(5);
  Sleep(60);
  while Engine.PopAction(A) do
  begin
    SetLength(Kinds, Length(Kinds) + 1);
    Kinds[High(Kinds)] := A;
  end;
end;

procedure Join(Slot: LongInt; const Name, Hwid, IP: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S3 := Hwid;
  Ev.S4 := IP;
  Ev.I[0] := TEAM_NONE;
  Ev.I[1] := 1;
  Push(Ev);
end;

procedure Leave(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeLeave);
  Ev.Slot := Slot;
  Push(Ev);
end;

{ State: 0 = confirmed, STEAM_NAMED = the game of the player names it, STEAM_THERE = and the script has just started }
procedure Steam(Slot: LongInt; const Id: AnsiString; State: LongInt = 0);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSteamAuth);
  Ev.Slot := Slot;
  Ev.S1 := Id;
  Ev.I[0] := State;
  Push(Ev);
end;

{ what the player of the slot types, as ZS_Command queues it; Server = one of the server's own }
procedure Types(Slot: LongInt; const Text: AnsiString; Server: Boolean = False; Admin: Boolean = False);
var
  Ev: TZSEvent;
begin
  Kinds := nil;
  Ev := NewEvent(zeCommand);
  Ev.Slot := Slot;
  Ev.S1 := Text;
  Ev.I[0] := SRC_COMMAND;
  Ev.I[1] := Ord(Admin);
  if Server then
    Ev.I[2] := 2;
  Push(Ev);
  Settle;
end;

{ what the player of the slot was told since }
function Told(Slot: LongInt; const Part: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to High(Kinds) do
    if (Kinds[k].Kind = ACT_CONSOLE) and (Kinds[k].Slot = Slot) and (Pos(Part, Kinds[k].Text) > 0) then
      Exit(True);
end;

function Action(Kind: LongInt; out A: TZSAction): Boolean;
var
  k: LongInt;
begin
  Result := False;
  A := Default(TZSAction);
  for k := 0 to High(Kinds) do
    if Kinds[k].Kind = Kind then
    begin
      A := Kinds[k];
      Exit(True);
    end;
end;

function Audited(const Words: AnsiString): Boolean;
var
  Log: AnsiString;
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    if ReadWholeFile(IncludeTrailingPathDelimiter(Engine.LogDir) + 'audit.log', Log) and (Pos(Words, Log) > 0) then
      Exit(True);
    Sleep(50);
  until MonoMs - T0 > 5000;
  Result := False;
end;

{ the list of the website as the mirror thread hands it over }
procedure Website(const Rows: array of AnsiString);
var
  L: TStaffRows;
  k: LongInt;
begin
  L := nil;
  SetLength(L, Length(Rows) div 3);
  for k := 0 to High(L) do
  begin
    L[k].Steam := Rows[k * 3];
    L[k].Admin := Rows[k * 3 + 1] = 'admin';
    L[k].Words := Rows[k * 3 + 2];
  end;
  Kinds := nil;
  EnterCriticalSection(Engine.StateLock);
  try
    Engine.StaffSet(L);
  finally
    LeaveCriticalSection(Engine.StateLock);
  end;
  Settle;
end;

procedure TestForms;
begin
  { settings.ini names Alice as STEAM_0:1:1500, Bob as a number of 64 bits, Dora by the address of her profile }
  Check('nobody has a right before Steam has answered', (Engine.StaffRole(1) = '') and not Engine.StaffMay(1, 'zs_status'));
  Steam(1, 'S3001', STEAM_NAMED);
  Steam(2, 'S3002', STEAM_THERE);
  Settle;
  Check('nor while the game only names the account', (Engine.StaffRole(1) = '') and (Engine.StaffRole(2) = '') and
    not Engine.StaffMay(1, 'zs_status') and not Engine.StaffServer(2, '/kick'));
  Kinds := nil;
  Steam(1, 'S3001');
  Steam(2, 'S3002');
  Steam(3, 'S3003');
  Steam(4, '76561197960268732');
  Settle;
  Check('STEAM_0:1:1500 is the admin', Engine.StaffRole(1) = 'admin');
  Check('7656... is a moderator', Engine.StaffRole(2) = 'moderator');
  Check('the address of a profile is one too', Engine.StaffRole(4) = 'moderator');
  Check('nobody else', Engine.StaffRole(3) = '');
  Check('who has rights is told', Told(1, 'You are an admin of this server: !zitro admin') and
    Told(2, 'You are a moderator of this server') and not Told(3, 'of this server: !zitro admin'));
end;

procedure TestWords;
begin
  Check('* is every command of the admins, of AntiFake too', Engine.StaffMay(1, 'zs_perf') and Engine.StaffMay(1, '/kick') and
    Engine.StaffMay(1, 'searchall') and Engine.StaffMay(1, 'bal'));
  Check('but none that deletes or changes an account', not Engine.StaffMay(1, 'zs_merge') and not Engine.StaffMay(1, 'yes') and
    not Engine.StaffMay(1, 'zs_setpass') and not Engine.StaffMay(1, 'resetallplayersstats') and
    not Engine.StaffMay(1, 'af_forget') and not Engine.StaffMay(1, 'storage'));
  Check('a moderator has the named ones', Engine.StaffMay(2, 'kick') and Engine.StaffMay(2, '/zs_status') and
    not Engine.StaffMay(2, 'zs_perf') and not Engine.StaffMay(2, 'map') and not Engine.StaffMay(2, '*') and
    not Engine.StaffMay(2, ''));
  Check('no slot, no right', not Engine.StaffMay(0, 'kick') and not Engine.StaffMay(33, 'kick') and
    not Engine.StaffMay(3, 'kick'));
  Check('the commands of the server the library does', Engine.StaffServer(2, '/kick') and Engine.StaffServer(1, '/map') and
    not Engine.StaffServer(2, '/map') and not Engine.StaffServer(1, '/password') and not Engine.StaffServer(1, '/zs_perf') and
    not Engine.StaffServer(3, '/kick'));
end;

procedure TestCommands;
var
  X: TZSAction;
begin
  Types(1, '/zs_perf');
  Check('a command of the admins runs for the admin by SteamID', Told(1, 'events') or Told(1, 'Engine') or Told(1, 'engine'));
  Check('audit.log says by which right', Audited('admin by SteamID): /zs_perf'));
  Types(2, '/zs_status');
  Check('... and for the moderator', Told(2, 'accounts') and not Told(2, 'This command is for admins'));
  Check('audit.log names the moderator', Audited('moderator by SteamID): /zs_status'));
  Types(2, '/zs_perf');
  Check('what the role does not have is refused', Told(2, 'This command is for admins'));
  Types(3, '/zs_status');
  Check('and everything to a player without rights', Told(3, 'This command is for admins'));
  Types(1, '/zs_merge 1 2');
  Check('a merge needs an admin of the server', Told(1, 'This command is for admins'));
  { the notices to the admins stay with those of the server }
  Check('nobody became an admin of the server', not Engine.Live[1].Admin and not Engine.Live[2].Admin);

  Types(2, '/players', True);
  Check('/players in the game', Told(2, 'Players on the server: 4') and Told(2, 'Carl'));
  Types(2, '/kick carl', True);
  Check('/kick by a moderator', Action(ACT_KICK, X) and (X.Slot = 3) and Told(2, 'Carl was removed from the server'));
  Types(2, '/kick alice', True);
  Check('not of an admin', not Action(ACT_KICK, X) and Told(2, 'Alice is an admin: a moderator cannot do that'));
  Types(2, '/ban dora 30d', True);
  Check('a moderator bans for a week at most', not Action(ACT_BAN, X) and Told(2, 'at most 7 days'));
  Types(2, '/ban dora 2d spam', True);
  Check('/ban by a moderator', Action(ACT_BAN, X) and (X.Slot = 4) and (X.P1 = 2880) and (X.Text = 'spam'));
  Types(2, '/map ctf_Ash', True);
  Check('a command that came for no right is refused', not Action(ACT_MAP_CHANGE, X) and Told(2, 'This command is for admins'));
  Types(2, '/say hello', True);
  Check('/say of a moderator', Action(ACT_BROADCAST, X) and (X.Text = '[Moderator] hello'));
  Types(1, '/say hello', True);
  Check('/say of an admin', Action(ACT_BROADCAST, X) and (X.Text = '[Admin] hello'));
  Types(1, '/map', True);
  Check('/map without a map says how', Told(1, 'Usage: /map') and not Action(ACT_MAP_CHANGE, X));
  Check('audit.log has the commands of the server too', Audited('moderator by SteamID): /ban dora 2d spam'));
end;

procedure TestHelp;
begin
  Types(2, '!zitro admin 1');
  Check('!zitro admin lists the commands of the moderator', Told(2, '/zs_status') and not Told(2, '/zs_perf') and
    not Told(2, '/zs_merge'));
  Types(3, '!zitro admin 1');
  Check('none to a player', not Told(3, '/zs_status'));
end;

procedure TestWebsite;
var
  A: TZSAction;
begin
  Website(['76561197960268731', 'moderator', 'bal, /say zs_backups', 'nonsense', 'admin', 'kick', '76561197960265729', 'admin', '*']);
  Check('the list of the website', (Engine.StaffRole(3) = 'moderator') and Engine.StaffMay(3, 'say') and
    Engine.StaffMay(3, 'bal') and Engine.StaffMay(3, 'zs_backups') and not Engine.StaffMay(3, 'kick'));
  Check('who came in with it is told', Told(3, 'You are a moderator of this server'));
  Check('settings.ini goes on beside it', (Engine.StaffRole(1) = 'admin') and Engine.StaffMay(2, 'kick'));
  Website(['76561197960268731', 'admin', 'kick say']);
  Check('another role and other commands at once', (Engine.StaffRole(3) = 'admin') and Engine.StaffMay(3, 'kick') and
    not Engine.StaffMay(3, 'bal') and not Told(3, 'of this server'));
  Types(3, '/kick alice', True);
  Check('an admin of the website may do it to another', Action(ACT_KICK, A) and (A.Slot = 1));
  Website(['76561197960268731', 'moderator', '']);
  Check('a role without commands is none', Engine.StaffRole(3) = '');
  Website(['76561197960268731', 'moderator', 'say']);
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.StaffFromWebsite := False;
  Engine.StaffSettings;
  LeaveCriticalSection(Engine.StateLock);
  Check('FromWebsite = 0 leaves the list out', (Engine.StaffRole(3) = '') and (Engine.StaffRole(2) = 'moderator'));
  EnterCriticalSection(Engine.StateLock);
  Engine.Cfg.StaffFromWebsite := True;
  Engine.StaffSettings;
  LeaveCriticalSection(Engine.StateLock);
  Check('and 1 takes it back', Engine.StaffRole(3) = 'moderator');
  Website([]);
  Check('taken off the list: gone at once', Engine.StaffRole(3) = '');
end;

procedure TestLeave;
begin
  Engine.StaffForget(1);
  Check('gone for the game thread before the event is read', not Engine.StaffMay(1, 'zs_perf'));
  Leave(2);
  Join(2, 'Bob', 'HWB', '2.2.2.2');
  Settle;
  Check('the next one in the slot has nothing', (Engine.StaffRole(2) = '') and not Engine.StaffServer(2, '/kick'));
  Steam(2, 'S3002', STEAM_NAMED);
  Settle;
  Check('not by the name of the account alone', Engine.StaffRole(2) = '');
  Types(2, '/kick carl', True);
  Check('nor a command that is on its way', Told(2, 'This command is for admins'));
  Kinds := nil;
  Steam(2, 'S3002');
  Settle;
  Check('with the answer of Steam again', (Engine.StaffRole(2) = 'moderator') and Told(2, 'You are a moderator'));
end;

var
  Root: AnsiString;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'staff_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  SetCurrentDir(Root);
  Dir := Root + PathDelim + 'script' + PathDelim;
  WriteFileAtomic(Dir + 'settings.ini', '[Rights]'#10 +
    'Admins = STEAM_0:1:1500, nobody ; the owner'#10 +
    'Moderators = 76561197960268730 https://steamcommunity.com/profiles/76561197960268732/'#10 +
    'CommandsOfModerators = /kick, /ban, players, say, zs_status'#10, False);

  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready and writable', WaitReady and not Engine.IsReadOnly);
  Engine.Cfg.CommandsPerSecond := 1000;
  CurTick := 0;
  Join(1, 'Alice', 'HWA', '1.1.1.1');
  Join(2, 'Bob', 'HWB', '2.2.2.2');
  Join(3, 'Carl', 'HWC', '3.3.3.3');
  Join(4, 'Dora', 'HWD', '4.4.4.4');
  Settle;
  TestForms;
  TestWords;
  TestCommands;
  TestHelp;
  TestWebsite;
  TestLeave;

  Engine.Free;
  SetCurrentDir(ExtractFileDir(Root));
  DeleteTree(Root);
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Failures);
end.
