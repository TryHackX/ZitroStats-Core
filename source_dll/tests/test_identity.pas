program test_identity;

{ zs_identity: Steam accounts by SteamID, computer accounts by HWID, the wait for Steam and the
  optional passwords of computer accounts. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_types, zs_util, zs_config, zs_fields, zs_db, zs_service, zs_identity, zs_account_directory,
  mysqlwire, zs_testkit;

type
  TTestHost = class(TIdentityHost)
  public
    Messages: TStringList;
    Audits: TStringList;
    Console: TStringList;
    Jobs: array of TServiceJob;
    LastMail: AnsiString;
    { 7.7.0: every e-mail job: kind|to|data (Method = website) }
    MailLog: TStringList;
    Spectated: LongInt;
    Kicked: LongInt;
    Changes: LongInt;
    Returned: LongInt;
    RefuseJobs: Boolean;   { the service queue is full }
    { 7.26.0: the rows for the website (/stolen, the places of the accounts), what the admins heard, the merges }
    Sqls: TStringList;
    FailSql: Boolean;
    Admins: TStringList;
    Joined, Big: AnsiString;
    constructor Create;
    destructor Destroy; override;
    procedure Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt); override;
    procedure Audit(const Text: AnsiString); override;
    procedure WriteServer(const Text: AnsiString); override;
    procedure ForceSpectator(Slot: LongInt); override;
    procedure ReturnToGame(Slot: LongInt); override;
    procedure KickPlayer(Slot: LongInt; const Reason: AnsiString); override;
    function SubmitJob(const Job: TServiceJob): Boolean; override;
    procedure SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt); override;
    procedure TellAdmins(const Text: AnsiString); override;
    procedure BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt); override;
    procedure AccountsJoined(FromId, IntoId: LongInt); override;
  end;

  { the shared accounts without a database: they answer what the profile holds, or fail with Why }
  TTestDirectory = class(TAccountDirectory)
  public
    Why: AnsiString;
    { 7.26.0: the computers somebody logged in on, "HWID|network" a line; what OnComputer answers for one of them }
    Computers: AnsiString;
    There, Shared: LongInt;
    { 7.27.0: the profile ByMail answers with }
    MailOf: LongInt;
    { 7.27.0: what the owner asked for on another server, and what this one told the others: "HWID|ask;" }
    LogoutHere, LogoutAll: Int64;
    LogoutAsk: LongInt;
    LogoutsNoted: AnsiString;
    { 7.28.0: what another server set on the account, instead of what the profile holds }
    SetThere: Boolean;
    Elsewhere: TAccountAuth;
    procedure NoteLogout(const P: TPlayerProfile; const Hwid: AnsiString; Ask: LongInt); override;
    procedure Logouts(const P: TPlayerProfile; const Hwid: AnsiString; out Here, All: Int64; out Ask: LongInt); override;
    function Resolve(const P: TPlayerProfile): TAccountAuth; override;
    function Change(const P: TPlayerProfile; const Expected: TAccountAuth; const Hash, Salt: AnsiString;
      Iterations: LongInt; const Email: AnsiString; Administrator: Boolean = False): Boolean; override;
    procedure NoteComputer(const P: TPlayerProfile; const Hwid, Net: AnsiString); override;
    procedure ForgetComputer(const Hwid: AnsiString); override;
    function OnComputer(const Hwid, Net: AnsiString; out Id: Int64): LongInt; override;
    function ByMail(const Addr: AnsiString): LongInt; override;
    procedure Adopt(const P: TPlayerProfile; Id: Int64); override;
    procedure Merged(ProfileId: LongInt; const Born: TDateTime); override;
  end;

  TDirectoryManager = class(TIdentityManager)
  public
    procedure Use(Directory: TAccountDirectory);
  end;

procedure TTestDirectory.NoteLogout(const P: TPlayerProfile; const Hwid: AnsiString; Ask: LongInt);
begin
  LogoutsNoted := LogoutsNoted + Hwid + '|' + IntToStr(Ask) + ';';
end;

procedure TTestDirectory.Logouts(const P: TPlayerProfile; const Hwid: AnsiString; out Here, All: Int64; out Ask: LongInt);
begin
  Here := LogoutHere;
  All := LogoutAll;
  Ask := LogoutAsk;
end;

function TTestDirectory.Resolve(const P: TPlayerProfile): TAccountAuth;
begin
  if Why <> '' then
    raise Exception.Create(Why);
  if SetThere then
    Exit(Elsewhere);
  Result := Default(TAccountAuth);
  Result.Hash := P.PassHash;
  Result.Salt := P.PassSalt;
  Result.Iterations := P.PassIter;
  if P.EmailVerified then
    Result.Email := P.Email;
end;

function TTestDirectory.Change(const P: TPlayerProfile; const Expected: TAccountAuth; const Hash, Salt: AnsiString;
  Iterations: LongInt; const Email: AnsiString; Administrator: Boolean): Boolean;
begin
  Result := Why = '';
end;

procedure TTestDirectory.NoteComputer(const P: TPlayerProfile; const Hwid, Net: AnsiString);
begin
  Computers := Computers + Hwid + '|' + Net + #10;
end;

procedure TTestDirectory.ForgetComputer(const Hwid: AnsiString);
begin
  Computers := '';
end;

function TTestDirectory.OnComputer(const Hwid, Net: AnsiString; out Id: Int64): LongInt;
begin
  Result := -1;
  Id := 0;
  if Pos(Hwid + '|' + Net + #10, Computers) > 0 then
  begin
    Result := There;
    Id := Shared;
  end;
end;

function TTestDirectory.ByMail(const Addr: AnsiString): LongInt;
begin
  if Why <> '' then
    raise Exception.Create(Why);
  Result := MailOf;
end;

procedure TTestDirectory.Adopt(const P: TPlayerProfile; Id: Int64);
begin
end;

procedure TTestDirectory.Merged(ProfileId: LongInt; const Born: TDateTime);
begin
end;

procedure TDirectoryManager.Use(Directory: TAccountDirectory);
begin
  FDirectory := Directory;
end;

constructor TTestHost.Create;
begin
  inherited Create;
  Messages := TStringList.Create;
  Audits := TStringList.Create;
  Console := TStringList.Create;
  MailLog := TStringList.Create;
  Sqls := TStringList.Create;
  Admins := TStringList.Create;
end;

destructor TTestHost.Destroy;
begin
  Messages.Free;
  Audits.Free;
  Console.Free;
  MailLog.Free;
  Sqls.Free;
  Admins.Free;
  inherited Destroy;
end;

procedure TTestHost.Tell(Slot: LongInt; const Text: AnsiString; Color: LongInt);
begin
  Messages.Add(IntToStr(Slot) + ':' + Text);
end;

procedure TTestHost.Audit(const Text: AnsiString);
begin
  Audits.Add(Text);
end;

procedure TTestHost.WriteServer(const Text: AnsiString);
begin
  Console.Add(Text);
end;

procedure TTestHost.ForceSpectator(Slot: LongInt);
begin
  Inc(Spectated);
end;

procedure TTestHost.ReturnToGame(Slot: LongInt);
begin
  Inc(Returned);
end;

procedure TTestHost.KickPlayer(Slot: LongInt; const Reason: AnsiString);
begin
  Inc(Kicked);
end;

function TTestHost.SubmitJob(const Job: TServiceJob): Boolean;
begin
  Result := not RefuseJobs;
  if not Result then
    Exit;
  SetLength(Jobs, Length(Jobs) + 1);
  Jobs[High(Jobs)] := Job;
end;

procedure TTestHost.SessionProfileChanged(Slot, OldProfileId, NewProfileId: LongInt);
begin
  Inc(Changes);
end;

procedure TTestHost.TellAdmins(const Text: AnsiString);
begin
  Admins.Add(Text);
end;

procedure TTestHost.BigNote(Slot: LongInt; const Text: AnsiString; Seconds: LongInt);
begin
  Big := Big + IntToStr(Slot) + ':' + Text + ';';
end;

procedure TTestHost.AccountsJoined(FromId, IntoId: LongInt);
begin
  Joined := IntToStr(FromId) + '>' + IntToStr(IntoId);
end;

var
  Cfg: TZSConfig;
  DB: TStatsDB;
  Host: TTestHost;
  Id: TIdentityManager;
  Svc: TServiceThread;
  T: Double;

procedure Advance(Seconds: Double);
begin
  T := T + Seconds / 86400;
  DB.SetNow(T);
  Id.Tick;
end;

{ the hashes are made by the service thread itself; the mails only keep their text }
procedure RunJobs(MailOk: Boolean = True);
var
  J: TServiceJob;
  R: TServiceResult;
  k: LongInt;
  T0: Int64;
begin
  while Length(Host.Jobs) > 0 do
  begin
    J := Host.Jobs[0];
    for k := 1 to High(Host.Jobs) do
      Host.Jobs[k - 1] := Host.Jobs[k];
    SetLength(Host.Jobs, Length(Host.Jobs) - 1);
    if J.Kind = svHash then
    begin
      Svc.Enqueue(J);
      T0 := MonoMs;
      while not Svc.PollResult(R) do
      begin
        if MonoMs - T0 > 30000 then
        begin
          WriteLn('       no answer from the service thread');
          Exit;
        end;
        Sleep(1);
      end;
    end
    else
    begin
      R.Kind := J.Kind;
      R.Tag := J.Tag;
      R.Slot := J.Slot;
      R.ProfileId := J.ProfileId;
      R.Op := J.Op;
      R.Ok := True;
      R.Hash := '';
      R.Hash2 := '';
      R.Message := '';
      R.ElapsedMs := 0;
      if J.Kind = svMail then
      begin
        R.Ok := MailOk;
        Host.LastMail := J.Body;
        Host.MailLog.Add(J.MailKind + '|' + J.MailTo + '|' + J.MailData);
      end;
      if J.Kind = svSql then
      begin
        R.Ok := not Host.FailSql;
        for k := 0 to High(J.Sqls) do
          Host.Sqls.Add(J.Sqls[k]);
      end;
    end;
    Id.HandleServiceResult(R);
  end;
end;

procedure Cmd(Slot: LongInt; const Text: AnsiString; FromChat: Boolean = False);
begin
  Id.HandleCommand(Slot, SplitWords(Text), FromChat);
end;

{ the lines of audit.log that hold Part }
function AuditsWith(const Part: AnsiString): LongInt;
var
  i: LongInt;
begin
  Result := 0;
  for i := 0 to Host.Audits.Count - 1 do
    if Pos(Part, Host.Audits[i]) > 0 then
      Inc(Result);
end;

function Said(Slot: LongInt; const Part: AnsiString): Boolean;
var
  k: LongInt;
begin
  Result := False;
  for k := 0 to Host.Messages.Count - 1 do
    if (Copy(Host.Messages[k], 1, Length(IntToStr(Slot)) + 1) = IntToStr(Slot) + ':') and
       (Pos(Part, Host.Messages[k]) > 0) then
      Exit(True);
end;

function ExtractCode(const Body: AnsiString): AnsiString;
var
  L: TStringList;
  k: LongInt;
begin
  Result := '';
  L := TStringList.Create;
  L.Text := Body;
  for k := 0 to L.Count - 1 do
    if (Copy(L[k], 1, 4) = '    ') and (Length(Trim(L[k])) = 12) then
      Result := Trim(L[k]);
  L.Free;
end;

function Prof(Slot: LongInt): PPlayerProfile;
begin
  if Id.ProfileIndex(Slot) >= 0 then
    Result := DB.Profiles[Id.ProfileIndex(Slot)]
  else
    Result := nil;
end;

function ById(ProfileId: LongInt): PPlayerProfile;
begin
  if DB.IndexOfId(ProfileId) >= 0 then
    Result := DB.Profiles[DB.IndexOfId(ProfileId)]
  else
    Result := nil;
end;

{ the account knows this computer from a login long ago, its trust is over: /login opens accounts of the computer only }
procedure Knows(ProfileId: LongInt; const Hwid: AnsiString);
var
  Idx, n: LongInt;
begin
  Idx := DB.IndexOfId(ProfileId);
  DB.BeginIdentityChange(Idx);
  n := Length(DB.Profiles[Idx]^.TrustedDevices);
  SetLength(DB.Profiles[Idx]^.TrustedDevices, n + 1);
  DB.Profiles[Idx]^.TrustedDevices[n] := Default(TTrustedDevice);
  DB.Profiles[Idx]^.TrustedDevices[n].HWID := Hwid;
  DB.Profiles[Idx]^.TrustedDevices[n].Expire := LocalToUtc(T) - 1;
  DB.EndIdentityChange(Idx);
end;

{ the computers the account trusts now; the ones it only knows have no date }
function Trusted(ProfileId: LongInt): LongInt;
var
  P: PPlayerProfile;
  k: LongInt;
begin
  Result := 0;
  P := DB.Profiles[DB.IndexOfId(ProfileId)];
  for k := 0 to High(P^.TrustedDevices) do
    if P^.TrustedDevices[k].Expire >= LocalToUtc(T) then
      Inc(Result);
end;

{ what the climb of a session leaves on its account: the attempts (also on the map) and the seconds }
procedure Climbed(ProfileId, Attempts, Seconds: LongInt);
var
  k: LongInt;
begin
  Inc(ById(ProfileId)^.ClimbAttempts, Attempts);
  Inc(ById(ProfileId)^.ClimbSeconds, Seconds);
  if Attempts = 0 then
    Exit;
  k := DB.Climb.Obtain(ProfileId, 0, 'climb_test');
  Inc(DB.Climb[k]^.Attempts, Attempts);
  DB.Climb.Touch(k);
end;

{ the visits of an account, over all its names }
function Visits(ProfileId: LongInt): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to High(ById(ProfileId)^.OtherNames) do
    Inc(Result, ById(ProfileId)^.OtherNames[k].LoginCount);
end;

{ how often the player read a line with Part }
function Heard(Slot: LongInt; const Part: AnsiString): LongInt;
var
  k: LongInt;
begin
  Result := 0;
  for k := 0 to Host.Messages.Count - 1 do
    if (Pos(IntToStr(Slot) + ':', Host.Messages[k]) = 1) and (Pos(Part, Host.Messages[k]) > 0) then
      Inc(Result);
end;

{ an account that somebody plays already, and shared accounts that do not answer: the reason once, the statistics
  as soon as it is over }
procedure TestPausedAccount;
const
  AGAIN = 'Your statistics are on again.';
  NO_BASE = 'The account database does not answer: your statistics are off now and start by themselves.';
var
  MainDB: TStatsDB;
  MainId: TIdentityManager;
  Directory: TTestDirectory;
  First, k: LongInt;
begin
  MainDB := DB;
  MainId := Id;
  DB := TStatsDB.Create;
  DB.SetNow(T);
  Id := TDirectoryManager.Create(DB, @Cfg, Host);
  Host.Messages.Clear;
  Host.Console.Clear;

  { a lost connection: the old one still stands on the server when the player is back }
  Id.Join(1, 'Ann', 'S701', 'HW-1', '10.0.0.1', True);
  First := Id.Slots[1].ProfileId;
  Prof(1)^.Kills := 3;
  Id.Join(2, 'Ann', 'S701', 'HW-1', '10.0.0.1', True);
  for k := 1 to 10 do
    Advance(3);
  Check('the Steam account plays already: said once', (Id.Slots[2].ProfileId = 0) and
    (Heard(2, 'already playing here - statistics are off until it leaves') = 1) and (Heard(2, AGAIN) = 0));
  Cmd(2, '/login x');
  Check('... and the account is not "being checked"', Heard(2, 'still being checked') = 0);
  Id.Leave(1);
  Advance(6);
  Check('... it is free: the player has it within 5 seconds, told once', (Id.Slots[2].ProfileId = First) and
    (Id.StatsIndex(2) >= 0) and (Heard(2, AGAIN) = 1));
  Advance(20);
  Check('... and nothing more is said', (Heard(2, AGAIN) = 1) and (Heard(2, 'already playing') = 1));
  Id.Leave(2);

  Id.Join(3, 'Bob', '', 'HW-3', '10.0.0.3', True);
  Id.SteamAuthFailed(3);
  First := Id.Slots[3].ProfileId;
  Prof(3)^.Kills := 3;
  Id.Join(4, 'Bob', '', 'HW-3', '10.0.0.3', True);
  Id.SteamAuthFailed(4);
  Advance(12);
  Check('the account of the computer plays already: said once', (Id.Slots[4].ProfileId = 0) and
    (Heard(4, 'already playing here - statistics are off until it leaves') = 1));
  Id.Leave(3);
  Advance(6);
  Check('... and it comes back too', (Id.Slots[4].ProfileId = First) and (Id.StatsIndex(4) >= 0) and
    (Heard(4, AGAIN) = 1));

  { a registered account; its owner sits at a computer it does not know }
  Cmd(4, '/register Password8 Password8');
  RunJobs;
  Id.Leave(4);
  Directory := TTestDirectory.Create(Cfg);
  TDirectoryManager(Id).Use(Directory);
  Directory.Why := 'missing shared account';
  Host.Messages.Clear;
  Id.Join(5, 'Cid', '', 'HW-5', '10.0.0.5', True);
  Id.SteamAuthFailed(5);
  Id.Join(6, 'Bob', '', 'HW-3', '192.0.2.6', True);
  Id.SteamAuthFailed(6);
  for k := 1 to 20 do
    Advance(3);
  Check('the shared accounts do not answer: said once', (Id.Slots[5].ProfileId = 0) and (Heard(5, NO_BASE) = 1) and
    (Heard(6, NO_BASE) = 1));
  Check('... the console and /zs_status know why, the console once', (Host.Console.Count = 1) and
    (Host.Console[0] = '[ZitroStats] the shared accounts do not answer: missing shared account') and
    (Id.DirectoryError = 'missing shared account'));
  Directory.Why := DIRECTORY_WAITS;
  Advance(6);
  Check('... the pause between two tries hides no reason', (Host.Console.Count = 1) and
    (Id.DirectoryError = 'missing shared account'));
  Directory.Why := 'connection refused';
  Advance(6);
  Directory.Why := 'missing shared account';
  Advance(6);
  Check('... another reason is said too, the first not again', (Host.Console.Count = 2) and
    (Pos('connection refused', Host.Console[1]) > 0));

  { a session without an account of its own asks for a code }
  Id.Join(7, 'Dee', '', '', '10.0.0.7', True);
  Id.SteamAuthFailed(7);
  Cmd(7, '/forgotpass dee@example.com');
  Check('/forgotpass: the shared accounts know the address, and they do not answer', (Heard(7, 'database unavailable') = 1) and
    (Heard(7, 'a code is on its way') = 0));

  Directory.Why := '';
  Advance(6);
  Directory.MailOf := DB.IndexOfId(First);
  Cmd(7, '/forgotpass dee@example.com');
  Check('... an account whose address here is another one gets no e-mail', (Heard(7, 'a code is on its way') = 1) and
    (Length(Host.Jobs) = 0));
  Check('the shared accounts answer again: the statistics are on, said once', (Id.StatsIndex(5) >= 0) and
    (Heard(5, AGAIN) = 1));
  Check('... a protected account asks for the password instead', Id.Slots[6].Locked and (Heard(6, AGAIN) = 0) and
    (Heard(6, 'Log in: /login <password>') = 1));
  Id.Leave(6);
  Advance(70);
  Check('... and /zs_status is quiet again', Id.DirectoryError = '');

  Id.Free;
  DB.Free;
  DB := MainDB;
  Id := MainId;
end;

procedure TestSharedLogin;
var
  FirstDB,SecondDB:TStatsDB; First,Second:TIdentityManager;
  Conn:TMyConnection; R:TMyResult; Code,Msg,Original:AnsiString; DayOne:Double;
begin
  if GetEnvironmentVariable('ZS_TEST_DB')<>'zs_directory_fixture' then Exit;
  Cfg.MySQLHost:='127.0.0.1'; Cfg.MySQLUser:='root'; Cfg.MySQLDatabase:='zs_directory_fixture';
  Cfg.MySQLPassword:=GetEnvironmentVariable('ZS_TEST_PASSWORD');
  Cfg.MySQLPort:=StrToInt(GetEnvironmentVariable('ZS_TEST_PORT'));
  Cfg.TrustedDevicesEnabled:=False; Cfg.PasswordIterations:=500;
  FirstDB:=TStatsDB.Create; SecondDB:=TStatsDB.Create;
  FirstDB.SetNow(T);SecondDB.SetNow(T);
  First:=TIdentityManager.Create(FirstDB,@Cfg,Host);Second:=TIdentityManager.Create(SecondDB,@Cfg,Host);
  Conn:=TMyConnection.Create;
  try
    Conn.Host:=Cfg.MySQLHost; Conn.Port:=Cfg.MySQLPort; Conn.User:='root';
    Conn.Password:=Cfg.MySQLPassword; Conn.Database:=Cfg.MySQLDatabase; Conn.Connect;
    Cfg.MySQLServerID:=17; First.OpenDirectory(StringOfChar('c',32));
    Cfg.MySQLServerID:=18; Second.OpenDirectory(StringOfChar('d',32));
    Id:=First; DB:=FirstDB; Id.Join(1,'NetworkUser','S0','test-house','192.0.2.1',True);
    Id.SteamAuthFailed(1); Cmd(1,'/register Firstpass8 Firstpass8'); RunJobs;
    Check('shared registration on first server',IsRegistered(Prof(1)^));
    Advance(3); Cmd(1,'/setemail owner@example.com'); RunJobs;
    Code:=ExtractCode(Host.LastMail);
    Cmd(1,'/verifyemail '+Code);
    Check('shared recovery address was verified',Prof(1)^.EmailVerified);
    { 7.8.0: the button of the e-mail on an account of the network: the new address reaches the other server too }
    Advance(11*60); Cmd(1,'/setemail owner.two@example.com'); RunJobs;
    Code:=ExtractCode(Host.LastMail);
    Check('shared: the button of the e-mail verifies',(Id.WebVerifyEmail(Prof(1)^.ID,Code)='verified') and
      (Prof(1)^.Email='owner.two@example.com'));
    Id:=Second; DB:=SecondDB; Id.Join(1,'SecondNick','S0','test-house','192.0.2.11',True); Id.SteamAuthFailed(1);
    Check('second server locks imported registration',Id.Slots[1].Locked and (Prof(1)^.Email='owner.two@example.com'));
    Cmd(1,'/login Firstpass8'); RunJobs;
    Check('same game password unlocks second server',not Id.Slots[1].Locked);
    Check('server admin can request a reset by default',Id.AdminSetPassword(Id.ProfileIndex(1),'ServerPass9',Msg));
    RunJobs;
    Id:=First; DB:=FirstDB; Id.Leave(1); Id.Join(1,'NetworkUser','S0','test-house','192.0.2.1',True); Id.SteamAuthFailed(1);
    Cmd(1,'/login Firstpass8'); RunJobs; Check('old password is refused on first server after admin reset',Id.Slots[1].Locked);
    Advance(3); Cmd(1,'/login ServerPass9'); RunJobs; Check('admin password works on first server',not Id.Slots[1].Locked);
    Conn.Exec('UPDATE zs_account_policy SET server_admin_reset=0 WHERE id=1');
    Original:=Prof(1)^.PassHash; Id.AdminSetPassword(Id.ProfileIndex(1),'Disabled99',Msg); RunJobs;
    Check('network-only policy blocks local reset and unregister',
      (Prof(1)^.PassHash=Original) and not Id.AdminUnregister(Id.ProfileIndex(1)));
    Advance(11*60); Host.LastMail:=''; Cmd(1,'/forgotpass'); RunJobs;
    Code:=ExtractCode(Host.LastMail); Advance(3); Cmd(1,'/resetpass '+Code+' Recovery98 Recovery98'); RunJobs;
    Check('verified email still recovers the shared password in network-only mode',
      (Length(Code)=12) and (Prof(1)^.PassHash<>Original));
    Id:=Second; DB:=SecondDB; Id.Leave(1); Id.Join(1,'SecondNick','S0','test-house','192.0.2.11',True); Id.SteamAuthFailed(1);
    Cmd(1,'/login Recovery98'); RunJobs; Check('recovered password works on the other server',not Id.Slots[1].Locked);
    Conn.Exec('UPDATE zs_account_policy SET server_admin_reset=1 WHERE id=1');
    Check('default admin unregister removes global password',Id.AdminUnregister(Id.ProfileIndex(1)));
    Id:=First; DB:=FirstDB; Cmd(1,'/account'); Check('first server sees unregister',not IsRegistered(Prof(1)^));
    { 7.24.0: a registered account of the network leaves its password to nobody who plays on the same computer }
    Id.Leave(1); Id.Join(2,'Owner','','shared-pc','192.0.2.50',True); Advance(9);
    Cmd(2,'/register Ownerpass8 Ownerpass8'); RunJobs; Check('registered on the shared computer',IsRegistered(Prof(2)^));
    Id.Leave(2);
    Id:=Second; DB:=SecondDB; Id.Leave(1); Id.Join(3,'Guest','','shared-pc','198.51.100.7',True); Advance(9);
    Check('a guest on that computer, on the other server: no password of somebody else',
      (Id.Slots[3].ProfileId>0) and (Id.Slots[3].Locked or not IsRegistered(Prof(3)^)));
    Id.Leave(3);

    { 7.25.0: the day a password goes without a confirmed address is one for both servers; an address confirmed on one
      of them keeps it, and a password that goes on one of them goes on the other }
    Id:=First; DB:=FirstDB; DB.SetNow(T); Id.Join(4,'Dora','','dora-pc','192.0.2.60',True); Advance(9);
    Cmd(4,'/register Dorapass8 Dorapass8'); RunJobs;
    Id.Join(5,'Emil','','emil-pc','192.0.2.70',True); Advance(9);
    Cmd(5,'/register Emilpass8 Emilpass8'); RunJobs;
    DayOne:=Prof(4)^.MailDue;
    Check('shared: a password without an address has its day',Abs(DayOne-LocalToUtc(T)-30)<0.01);
    Id.Leave(4); Id.Leave(5);
    Advance(5*86400);
    Id:=Second; DB:=SecondDB; DB.SetNow(T); Id.Join(4,'Dora','','dora-pc','192.0.2.60',True); Advance(9);
    Cmd(4,'/login Dorapass8'); RunJobs;
    Id.Join(5,'Emil','','emil-pc','192.0.2.70',True); Advance(9); Advance(3);
    Cmd(5,'/login Emilpass8'); RunJobs; Host.Messages.Clear; Advance(16);
    Check('shared: the other server names the same day, not a new one',(Abs(Prof(4)^.MailDue-DayOne)<0.0001) and
      Said(4,'is removed in 25 days') and Said(5,'is removed in 25 days'));
    Host.LastMail:=''; Cmd(4,'/setemail dora@example.com'); RunJobs; Code:=ExtractCode(Host.LastMail);
    Advance(3); Cmd(4,'/verifyemail '+Code);
    Check('shared: the address confirmed on the second server',Prof(4)^.EmailVerified and (Prof(4)^.MailDue=0));
    { the day comes: the first server takes the password of Emil off, Dora's stays }
    Id:=First; DB:=FirstDB; Host.Audits.Clear; Advance(26*86400); Advance(61); Advance(61);
    Check('shared: the password without an address goes on its day, the confirmed one stays',
      (AuditsWith('(Emil): password removed, no e-mail address was confirmed')=1) and (AuditsWith('(Dora): password removed')=0) and
      not IsRegistered(DB.Profiles[DB.IndexesOfName('Emil')[0]]^) and IsRegistered(DB.Profiles[DB.IndexesOfName('Dora')[0]]^));
    Id:=Second; DB:=SecondDB; Host.Messages.Clear; Advance(11); Advance(16);
    Check('shared: it is gone on the other server too, and its player there hears why',not IsRegistered(Prof(5)^) and
      not Id.Slots[5].Locked and Said(5,'had no confirmed e-mail address') and IsRegistered(Prof(4)^) and
      not Id.Slots[4].Locked);

    { 7.27.0: /logout and "/account trust off" on one server end the trust of the other. The database counts the
      logouts with its own clock, so the one of the test goes a little behind it }
    Cfg.TrustedDevicesEnabled:=True; Cfg.TrustedDeviceDays:=30; T:=Now-1/24;
    Id:=First; DB:=FirstDB; DB.SetNow(T); Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Cmd(6,'/register Gregpass8 Gregpass8'); RunJobs;
    Id:=Second; DB:=SecondDB; DB.SetNow(T); Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Cmd(6,'/login Gregpass8'); RunJobs; Id.Leave(6); Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Check('shared: the computer is trusted on the second server',not Id.Slots[6].Locked and IsRegistered(Prof(6)^));
    Id.Leave(6);
    Id:=First; DB:=FirstDB; Advance(3); Cmd(6,'/logout');
    Check('shared: logged out on the first',Id.Slots[6].Locked);
    Id:=Second; DB:=SecondDB; Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Check('shared: ... and the second asks for the password',Id.Slots[6].Locked and not Prof(6)^.NoTrustedDevices);
    Id.Leave(6);
    Id:=First; DB:=FirstDB; Advance(3); Cmd(6,'/login Gregpass8'); RunJobs; Advance(3); Cmd(6,'/account trust off');
    Id:=Second; DB:=SecondDB; Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Check('shared: "trust off" is one for both',Id.Slots[6].Locked and Prof(6)^.NoTrustedDevices);
    Id.Leave(6);
    Id:=First; DB:=FirstDB; Advance(3); Cmd(6,'/account trust on');
    Id:=Second; DB:=SecondDB; Id.Join(6,'Greg','','greg-pc','192.0.2.80',True); Advance(9);
    Check('shared: "trust on" too',not Prof(6)^.NoTrustedDevices);
    R:=Conn.Query('SELECT COUNT(*),SUM(computer=''''),MAX(ask) FROM zs_account_logouts');
    Check('shared: two rows, one of the computer and one of every computer',(R.Str(0,0)='2') and (R.Str(0,1)='1') and (R.Str(0,2)='2'));
    R.Free;
  finally
    Conn.Free; First.Free; Second.Free; FirstDB.Free; SecondDB.Free; Id:=nil; DB:=nil;
  end;
end;

{ 7.25.0: a password needs a confirmed e-mail address: its player hears of it again and again, and without one the
  password goes on its day. And /login opens an account of this computer only }
procedure TestMailRule;
var
  AdaId, BenId, CyaId, k: LongInt;
  Day: Double;
  Code: AnsiString;
begin
  SetConfigDefaults(Cfg);
  Cfg.PasswordIterations := 500;
  Cfg.MailEnabled := True;
  Cfg.MailFrom := 'noreply@example.com';
  Check('30 days and a word every 5 minutes are the defaults', (Cfg.PasswordWithoutEmailDays = 30) and
    (Cfg.EmailReminderMinutes = 5));
  DB := TStatsDB.Create;
  DB.SetNow(T);
  Id := TIdentityManager.Create(DB, @Cfg, Host);
  Host.Messages.Clear;
  Host.Audits.Clear;

  Id.Join(1, 'Ada', '', 'HW-ADA', '1.1.1.1', True);
  Id.Join(2, 'Ben', '', 'HW-BEN', '1.1.2.1', True);
  Id.Join(3, 'Sam', 'S777', 'HW-SAM', '1.1.3.1', True);
  Id.Join(4, 'Noe', '', 'HW-NOE', '1.1.4.1', True);
  Advance(9);
  Cmd(1, '/register adapass11 adapass11');
  Cmd(2, '/register benpass11 benpass11');
  RunJobs;
  AdaId := Id.Slots[1].ProfileId;
  BenId := Id.Slots[2].ProfileId;
  Prof(2)^.Kills := 12;
  Day := ById(AdaId)^.MailDue;
  Check('the registration asks for an address and names the day', Said(1, 'Now add an e-mail') and
    Said(1, 'removed in 30 days (' + FormatDateTime('dd.mm.yyyy', T + 30) + ')') and (Abs(Day - LocalToUtc(T) - 30) < 0.01));
  Host.Messages.Clear;
  Advance(60);
  Check('no word right after the registration', not Said(1, 'no confirmed e-mail'));
  Advance(5 * 60);
  Advance(60);
  Advance(5 * 60);
  Check('then one every EmailReminderMinutes', (Heard(1, 'no confirmed e-mail') = 2) and (Heard(2, 'no confirmed e-mail') = 2) and
    (Heard(1, '/setemail') = 2));
  Check('not to a player with Steam, nor to one without a password', not Said(3, 'e-mail') and not Said(4, 'e-mail'));
  Cmd(1, '/account');
  Check('/account names the day', Said(1, 'no confirmed e-mail') and Said(1, 'unless you confirm an address'));

  { a changed password does not start the days again }
  Advance(86400);
  Cmd(1, '/changepass adapass11 adapass22 adapass22');
  RunJobs;
  Check('/changepass keeps the day', Said(1, 'Password changed') and (ById(AdaId)^.MailDue = Day));

  { an address that waits for its code: the reminder asks for the code; a confirmed one ends it }
  Advance(3);
  Host.LastMail := '';
  Cmd(1, '/setemail ada@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Host.Messages.Clear;
  Advance(5 * 60 + 1);
  Check('the reminder asks for the code of the e-mail', Said(1, 'Confirm a') and Said(1, '/verifyemail') and
    not Said(1, 'ada@'));
  Cmd(1, '/verifyemail ' + Code);
  Check('a confirmed address ends it', ById(AdaId)^.EmailVerified and (ById(AdaId)^.MailDue = 0));
  Host.Messages.Clear;
  Advance(6 * 60);
  Advance(6 * 60);
  Check('no more words after that', not Said(1, 'no confirmed e-mail'));
  Check('the other one still hears it', Said(2, 'no confirmed e-mail'));

  { a session that waits for the password hears of the login only }
  Id.Leave(1);
  Id.Leave(2);
  Id.Join(2, 'Ben', '', 'HW-BEN', '9.9.2.1', True);
  Advance(9);
  Host.Messages.Clear;
  Advance(31);
  Check('nothing about the address before the login', Id.Slots[2].Locked and not Said(2, 'no confirmed e-mail') and
    Said(2, '/login <password>'));

  { the day comes while he is away: the password goes, the account stays, and he hears why at his next visit, once }
  Id.Leave(2);
  Advance(27 * 86400);
  Check('the password is there until its day', IsRegistered(ById(BenId)^));
  Advance(2 * 86400);
  Advance(61);
  Check('on its day it goes, with a line in audit.log', not IsRegistered(ById(BenId)^) and (ById(BenId)^.Kills = 12) and
    (AuditsWith('password removed, no e-mail address was confirmed') = 1));
  Check('a password with a confirmed address stays', IsRegistered(ById(AdaId)^));
  Host.Messages.Clear;
  Id.Join(2, 'Ben', '', 'HW-BEN', '9.9.2.1', True);
  Advance(9);
  Advance(16);
  Check('he plays on his account and hears why', (Id.Slots[2].ProfileId = BenId) and not Id.Slots[2].Locked and
    (Heard(2, 'it had no confirmed e-mail address') = 1) and Said(2, 'Protect it again'));
  Id.Leave(2);
  Host.Messages.Clear;
  Id.Join(2, 'Ben', '', 'HW-BEN', '9.9.2.1', True);
  Advance(9);
  Advance(16);
  Check('once only', not Said(2, 'it had no confirmed e-mail address'));

  { a password set again has the full time again; a player who is there on the day hears it at once }
  Cmd(2, '/register benpass33 benpass33');
  RunJobs;
  Check('a new password has 30 days again', Abs(ById(BenId)^.MailDue - LocalToUtc(T) - 30) < 0.01);
  Host.Messages.Clear;
  Advance(29.5 * 86400);
  Advance(301);
  Check('the last day', Said(2, 'removed within a day'));
  Host.Messages.Clear;
  Advance(86400);
  Advance(61);
  Check('gone while he plays', not IsRegistered(ById(BenId)^) and not Id.Slots[2].Locked and
    (Heard(2, 'it had no confirmed e-mail address') = 1));

  { the rule off: a word without a day, and the password stays; back on after a long time: the full time again }
  Cmd(2, '/register benpass44 benpass44');
  RunJobs;
  Cfg.PasswordWithoutEmailDays := 0;
  Host.Messages.Clear;
  Advance(60 * 86400);
  Advance(301);
  Check('PasswordWithoutEmailDays = 0: a word, but the password stays', IsRegistered(ById(BenId)^) and
    Said(2, 'cannot be recovered') and not Said(2, 'removed'));
  Cfg.PasswordWithoutEmailDays := 30;
  Advance(61);
  Check('on again after a long time: no password goes at once', IsRegistered(ById(BenId)^) and
    (Abs(ById(BenId)^.MailDue - LocalToUtc(T) - 30) < 0.01));
  { without e-mails nobody could add an address }
  Cfg.MailEnabled := False;
  Host.Messages.Clear;
  Advance(31 * 86400);
  Advance(301);
  Check('[Mail] off: no word and no password goes', IsRegistered(ById(BenId)^) and not Said(2, 'e-mail'));
  Cfg.MailEnabled := True;
  Id.Leave(2);

  { ---- /login: the account is the one of this computer ---- }
  Id.Join(5, 'Ada', '', 'HW-OTHER', '5.5.5.5', True);
  Advance(9);
  CyaId := Id.Slots[5].ProfileId;
  Host.Messages.Clear;
  Host.Jobs := nil;
  Cmd(5, '/login Ada adapass22');
  Check('/login with a name: no password is tried', (Length(Host.Jobs) = 0) and Said(5, 'no name') and Said(5, '/forgotpass'));
  Cmd(5, '/login adapass22');
  Check('nor on a computer without such an account', (Length(Host.Jobs) = 0) and Said(5, 'No account of this computer has a password') and
    (Id.Slots[5].ProfileId = CyaId));
  { the way to a new computer: the code of the e-mail, asked for with its address }
  Advance(3);
  Host.LastMail := '';
  Cmd(5, '/forgotpass ada@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Host.Messages.Clear;
  Host.Jobs := nil;
  Cmd(5, '/login adapass22');
  Check('/forgotpass does not open that account to /login', Length(Host.Jobs) = 0);
  Advance(3);
  Cmd(5, '/resetpass ' + Code + ' adapass33 adapass33');
  RunJobs;
  Check('the code moves the account to the new computer', (Id.Slots[5].ProfileId = AdaId) and not Id.Slots[5].Locked);
  Id.Leave(5);

  { two accounts with a password on one computer: no numbers, the password says which one it opens (7.26.0) }
  Knows(BenId, 'HW-OTHER');
  DB.SetActiveIdentity(DB.IndexOfId(BenId), 'Ben', 'HW-OTHER', '5.5.6.6');
  Host.Messages.Clear;
  Id.Join(6, 'Who', '', 'HW-OTHER', '6.6.6.6', True);
  Advance(9);
  Check('a computer with two of them: one waits for its password, no number is said', Id.Slots[6].Locked and
    not Said(6, '#'));
  Cmd(6, '/login neither11');
  RunJobs;
  Check('a password of neither: one failure, on the one that waits', Said(6, 'Wrong password. (1/5)') and
    (ById(AdaId)^.LoginFailCount + ById(BenId)^.LoginFailCount = 1) and (ById(Id.Slots[6].ProfileId)^.LoginFailCount = 1));
  Advance(3);
  Cmd(6, '/login benpass44');
  RunJobs;
  Check('the password of one opens that one', not Id.Slots[6].Locked and (Id.Slots[6].ProfileId = BenId));
  Advance(3);
  Cmd(6, '/login adapass33');
  RunJobs;
  Check('the password of the other the other', not Id.Slots[6].Locked and (Id.Slots[6].ProfileId = AdaId));
  Host.Messages.Clear;
  Advance(3);
  if Id.Slots[6].ProfileId = AdaId then
    Cmd(6, '/login adapass33')
  else
    Cmd(6, '/login benpass44');
  RunJobs;
  Check('the password of the account played now: logged in already, no failure', Said(6, 'already logged in') and
    (ById(AdaId)^.LoginFailCount + ById(BenId)^.LoginFailCount = 0));
  Id.Free;
  DB.Free;
end;

{ a text among the rows for the website, as MyStr writes it }
function InSql(const S: AnsiString): Boolean;
var
  X: AnsiString;
begin
  X := MyStr(S);
  X := Copy(X, Pos('''', X) + 1, MaxInt);
  Result := Pos(Copy(X, 1, Length(X) - 1), Host.Sqls.Text) > 0;
end;

{ the code a player got with /stolen }
function ReportCode(Slot: LongInt): AnsiString;
const
  MARK = 'The code of your report: ';
var
  k: LongInt;
begin
  Result := '';
  for k := 0 to Host.Messages.Count - 1 do
    if Pos(IntToStr(Slot) + ':' + MARK, Host.Messages[k]) = 1 then
      Result := Copy(Host.Messages[k], Length(IntToStr(Slot) + ':' + MARK) + 1, 12);
end;

{ 7.26.0: an account taken along to a new computer, an account somebody took over with a copy of the computer's ID, and
  how an admin gives it back }
procedure TestLostAccount;
var
  Directory: TTestDirectory;
  VicId, OwnId, OldId, MaxId, ThiefId, Idx, k: LongInt;
  Code, First, Why: AnsiString;
  C: TAccountClaims;
  P: TPlayerProfile;
begin
  Host.Messages.Clear;
  Host.MailLog.Clear;
  Host.Jobs := nil;
  DB := TStatsDB.Create;
  DB.SetNow(T);
  Id := TDirectoryManager.Create(DB, @Cfg, Host);
  Cfg.TrustedDevicesEnabled := True;
  Cfg.TrustedDeviceDays := 30;
  Cfg.LoginGraceSeconds := 0;
  Cfg.UnauthenticatedAction := 'spectator';
  Cfg.PasswordWithoutEmailDays := 0;
  Cfg.MySQLServerID := 4;

  { ---- the account comes along to a new computer with the code of its e-mail, and stays the account of that computer }
  Id.Join(1, 'Max', '', 'HW-M1', '20.5.5.1', True);
  Advance(9);
  MaxId := Id.Slots[1].ProfileId;
  Prof(1)^.Kills := 40;
  Cmd(1, '/register maxpass11 maxpass11');
  RunJobs;
  Advance(3);
  Cmd(1, '/setemail max@example.com');
  RunJobs;
  Cmd(1, '/verifyemail ' + ExtractCode(Host.LastMail));
  Id.Leave(1);
  { the new computer had an account of its own meanwhile }
  Id.Join(1, 'Max', '', 'HW-M2', '20.6.6.1', True);
  Advance(9);
  OldId := Id.Slots[1].ProfileId;
  Prof(1)^.Kills := 2;
  Id.Leave(1);
  Advance(11 * 60);
  Id.Join(1, 'Max', '', 'HW-M2', '20.6.6.1', True);
  Advance(9);
  Cmd(1, '/forgotpass max@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Cmd(1, '/resetpass ' + Code + ' maxpass22 maxpass22');
  RunJobs;
  Check('the code takes the account to the new computer', (Id.Slots[1].ProfileId = MaxId) and not Id.Slots[1].Locked and
    (OldId <> MaxId) and (ById(MaxId)^.ActiveHWID = 'HW-M2') and (Abs(ById(MaxId)^.MovedAt - LocalToUtc(T)) < 0.01));
  Id.Leave(1);
  Advance(86400);
  Id.Join(1, 'Max', '', 'HW-M2', '20.6.6.1', True);
  Advance(9);
  Check('the next day it opens there without a password', (Id.Slots[1].ProfileId = MaxId) and not Id.Slots[1].Locked);
  Id.Leave(1);

  { ---- not from computer to computer all the time: once in NewComputerDays }
  Host.Messages.Clear;
  Host.Jobs := nil;
  Id.Join(2, 'Max', '', 'HW-M3', '20.7.7.1', True);
  Advance(9);
  Cmd(2, '/forgotpass max@example.com');
  RunJobs;
  Check('a third computer within the week: the code goes out, and nothing tells that the account is there',
    Said(2, 'If an account here has this confirmed address') and not Said(2, 'came to a new computer'));
  Advance(3);
  Cmd(2, '/resetpass ' + ExtractCode(Host.LastMail) + ' maxpass33 maxpass33');
  RunJobs;
  Check('... with the code: not yet, and what to do', Said(2, 'came to a new computer on') and Said(2, 'gives it: /stolen') and
    (Id.Slots[2].ProfileId <> MaxId));
  Id.Leave(2);
  Id.Join(2, 'Max', '', 'HW-M1', '20.5.5.1', True);
  Advance(9);
  Cmd(2, '/login maxpass22');
  RunJobs;
  Check('the first computer knows the account: its password works there at once', (Id.Slots[2].ProfileId = MaxId) and
    not Id.Slots[2].Locked);
  Id.Leave(2);
  Advance(6 * 86400);
  Id.Join(2, 'Max', '', 'HW-M3', '20.7.7.1', True);
  Advance(9);
  Host.Jobs := nil;
  Cmd(2, '/forgotpass max@example.com');
  Check('after the week a new one may have it', Length(Host.Jobs) = 1);
  Host.Jobs := nil;
  Id.Leave(2);
  { the trust of the second computer is over: its password is asked for, the older account without one does not open }
  Id.Join(1, 'Max', '', 'HW-M2', '20.6.6.1', True);
  Advance(9);
  Cmd(1, '/login maxpass22');
  RunJobs;
  Id.Leave(1);
  Advance(40 * 86400);
  Id.Join(1, 'Max', '', 'HW-M2', '20.6.6.1', True);
  Advance(9);
  Check('after 40 days the computer still leads to the recovered account, locked', (Id.Slots[1].ProfileId = MaxId) and
    Id.Slots[1].Locked);
  Id.Leave(1);

  { ---- somebody with a copy of the ID of a computer sets a password on its account }
  Cfg.MySQLEnabled := True;
  Cfg.WebsiteUrl := 'https://stats.example.org/';
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  VicId := Id.Slots[1].ProfileId;
  Prof(1)^.Kills := 50;
  Check('the place an account is played from is kept', (Pos('INSERT INTO zs_account_places', Host.Sqls.Text) = 0) and
    (Length(Host.Jobs) > 0));
  RunJobs;
  Check('... without its ID and the whole address', (Pos('INSERT INTO zs_account_places', Host.Sqls.Text) > 0) and
    InSql('20.1.1') and not InSql('20.1.1.5') and not InSql('HW-V'));
  Id.Leave(1);
  Advance(3600);
  Id.Join(3, 'Vic', '', 'HW-V', '30.1.1.9', True);
  Advance(9);
  Cmd(3, '/register thiefpw1 thiefpw1');
  RunJobs;
  Check('the other person has the account now', (Id.Slots[3].ProfileId = VicId) and IsRegistered(ById(VicId)^));
  Id.Leave(3);
  Advance(3600);
  Host.Messages.Clear;
  Host.Spectated := 0;
  Host.Returned := 0;
  Host.Sqls.Clear;
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Check('its player waits as a spectator and hears of /stolen', (Id.Slots[1].ProfileId = VicId) and Id.Slots[1].Locked and
    (Host.Spectated = 1) and Said(1, '/stolen') and Said(1, 'until then you are a spectator'));
  Cmd(1, '/stolen');
  RunJobs;
  Code := ReportCode(1);
  OwnId := Id.Slots[1].ProfileId;
  Check('the report: a code, the page, a word to the admins', (Length(Code) = 12) and
    Said(1, 'https://stats.example.org/?p=stolen') and (Host.Admins.Count = 1) and
    (Pos('took over the account #' + IntToStr(VicId) + ' Vic', Host.Admins[0]) > 0));
  Check('... the code in the middle of the screen too', Host.Big = '1:Code of your report: ' + Code + ';');
  Check('... and an account of their own to play on until it is decided', (OwnId <> VicId) and not Id.Slots[1].Locked and
    (Id.StatsIndex(1) >= 0) and (Host.Returned = 1));
  C := ReadClaims(ById(VicId)^, LocalToUtc(T));
  Check('the profile keeps the code only as a password', (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and (C[0].Hwid = 'HW-V') and
    (C[0].Net = '20.1.1') and (Length(C[0].Hash) = 64) and (Pos(Code, ById(VicId)^.Claims) = 0));
  Check('the row of the website names no computer and no whole address', (Pos('INSERT IGNORE INTO zs_web_account_reports', Host.Sqls.Text) > 0) and
    (Pos('(4,' + IntToStr(VicId) + ',' + MyStr(C[0].Key), Host.Sqls.Text) > 0) and InSql('Vic') and
    not InSql('HW-V') and not InSql('20.1.1.5') and not InSql(Code));
  Check('... and where the account was played last, the network of the other one', (Pos('visits=GREATEST(visits,1)', Host.Sqls.Text) > 0) and
    InSql('30.1.1'));
  { they leave without having played: the empty account goes, the report stays, and they are not locked out }
  Id.Leave(1);
  Check('the empty account goes', ById(OwnId) = nil);
  Advance(3600);
  Host.Messages.Clear;
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  OwnId := Id.Slots[1].ProfileId;
  Check('back again: an account of their own at once', (OwnId <> VicId) and not Id.Slots[1].Locked and
    Said(1, 'about the account Vic is not finished') and Said(1, '/stolen makes a new one') and not Said(1, 'waits for an admin'));
  Prof(1)^.Kills := 7;
  { the same report again: a new code, still one report }
  First := Code;
  Advance(3);
  Cmd(1, '/stolen please');
  RunJobs;
  Code := ReportCode(1);
  C := ReadClaims(ById(VicId)^, LocalToUtc(T));
  Check('the same report again: a new code takes the place of the first', (Length(Code) = 12) and (Code <> First) and
    (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and (Id.Slots[1].ProfileId = OwnId));
  { 7.27.0: told on the website, it waits for an admin, also under the next code from the same place }
  Check('a report of an unknown code is told by nobody', not Id.ClaimTold(DB.IndexOfId(VicId), ClaimKey(First), Why) and
    (Pos('does not know this report', Why) > 0));
  Check('told on the website', Id.ClaimTold(DB.IndexOfId(VicId), ClaimKey(Code), Why) and
    ReadClaims(ById(VicId)^, LocalToUtc(T))[0].Told);
  Id.Leave(1);
  Advance(9 * 86400);
  Host.Messages.Clear;
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Check('... it waits after nine days too, on the same own account', (Id.Slots[1].ProfileId = OwnId) and Said(1, 'waits for an admin') and
    (Length(ReadClaims(ById(VicId)^, LocalToUtc(T))) = 1));
  Cmd(1, '/stolen');
  RunJobs;
  Code := ReportCode(1);
  Check('... and the next code is told already', (Length(Code) = 12) and ReadClaims(ById(VicId)^, LocalToUtc(T))[0].Told);
  { it stays on the screen for 80 seconds, /stolen alone shows it meanwhile, then it is forgotten }
  Host.Big := '';
  Host.Messages.Clear;
  for k := 1 to 2 do
    Advance(21);
  Cmd(1, '/stolen');
  Check('the code is shown again and again', (Host.Big = StringReplace('###', '#', '1:Code of your report: ' + Code + ';', [rfReplaceAll])) and
    (Length(Host.Jobs) = 0) and Said(1, 'It is not shown again'));
  for k := 1 to 4 do
    Advance(21);
  Check('... four times', Pos('####', StringReplace(Host.Big, '1:Code of your report: ' + Code + ';', '#', [rfReplaceAll])) = 0);
  Advance(3);
  Host.FailSql := True;
  Cmd(1, '/stolen');
  RunJobs;
  Host.FailSql := False;
  C := ReadClaims(ById(VicId)^, LocalToUtc(T));
  Check('a new code whose row is not written: the report stays with the code before', Said(1, 'could not be written') and
    (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and C[0].Told);
  { the other person plays on it: nothing tells them }
  Id.Join(3, 'Vic', '', 'HW-V', '30.1.1.9', True);
  Advance(9);
  Check('the other one still has it and hears nothing', (Id.Slots[3].ProfileId = VicId) and not Id.Slots[3].Locked and
    not Said(3, 'report'));

  { ---- an admin gives it back }
  Idx := DB.IndexOfId(VicId);
  Check('a report the game does not know', not Id.ReturnAccount(Idx, ClaimKey(First), Why) and (Pos('does not know', Why) > 0) and
    not Id.Slots[3].Locked);
  Host.Messages.Clear;
  Host.Spectated := 0;
  Check('given back', Id.ReturnAccount(Idx, ClaimKey(Code), Why) and (Why = ''));
  Advance(1);
  Check('who plays on it now is out', Id.Slots[3].Locked and (Host.Spectated = 1) and (Trusted(VicId) = 0) and
    not ById(VicId)^.EmailVerified);
  Check('its player hears it', Said(1, 'gave the account Vic back to you') and (Id.Slots[1].ProfileId = OwnId));
  Cmd(3, '/login thiefpw1');
  RunJobs;
  Check('the password of the other one is no more', Id.Slots[3].Locked and Said(3, 'Wrong password'));
  Id.Leave(3);
  Host.Joined := '';
  Cmd(1, '/login ' + Code);
  RunJobs;
  Check('the code opens it, what was played meanwhile goes along', (Id.Slots[1].ProfileId = VicId) and not Id.Slots[1].Locked and
    (ById(VicId)^.Kills = 57) and (ById(OwnId) = nil) and (Host.Joined = IntToStr(OwnId) + '>' + IntToStr(VicId)) and
    Said(1, '/changepass <code>') and (ById(VicId)^.Claims = ''));
  Advance(3);
  Cmd(1, '/changepass ' + Code + ' vicpass11 vicpass11');
  RunJobs;
  Id.Leave(1);

  { ---- a copy of the ID cannot come between the player and the account: neither with a report nor with the account the
    report gives }
  Host.Messages.Clear;
  Id.Join(3, 'Vic', '', 'HW-V', '30.1.1.9', True);
  Advance(9);
  Check('the copy finds a password', Id.Slots[3].Locked and (Id.Slots[3].ProfileId = VicId));
  Cmd(3, '/stolen');
  RunJobs;
  ThiefId := Id.Slots[3].ProfileId;
  Check('its report opens nothing', (ThiefId <> VicId) and not Id.Slots[3].Locked and (ById(ThiefId)^.Kills = 0));
  Prof(3)^.Kills := 1;
  Id.Leave(3);
  Advance(3600);
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Check('the player still gets the own account', (Id.Slots[1].ProfileId = VicId) and not Id.Slots[1].Locked);
  Id.Leave(1);
  Advance(40 * 86400);
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Check('... also when its trust is over, then with the password', (Id.Slots[1].ProfileId = VicId) and Id.Slots[1].Locked);
  { 7.27.0: a report nobody told more about ends by itself }
  Check('the silent report of the copy is over', ReadClaims(ById(VicId)^, LocalToUtc(T)) = nil);
  { a report from a place where the account was logged in to before: one account of their own, not a new one every visit }
  Host.Messages.Clear;
  Cmd(1, '/stolen');
  RunJobs;
  Code := ReportCode(1);
  k := Id.Slots[1].ProfileId;
  Prof(1)^.Kills := 2;
  Id.Leave(1);
  Advance(3600);
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Check('a report where the account was logged in to before: the same own account, visit after visit', (Length(Code) = 12) and
    (k <> VicId) and (Id.Slots[1].ProfileId = k) and not Id.Slots[1].Locked);
  Id.Leave(1);
  Id.CloseClaim(DB.IndexOfId(VicId), ClaimKey(Code));
  Id.Join(1, 'Vic', '', 'HW-V', '20.1.1.5', True);
  Advance(9);
  Cmd(1, '/login vicpass11');
  RunJobs;
  Check('... turned down: the password again', (Id.Slots[1].ProfileId = VicId) and not Id.Slots[1].Locked);
  Id.Leave(1);
  Id.Join(3, 'Vic', '', 'HW-V', '30.1.1.9', True);
  Advance(9);
  Check('the copy comes back to the account it had', not Id.Slots[3].Locked and (Id.Slots[3].ProfileId = ThiefId));
  Host.Messages.Clear;
  Cmd(3, '/stolen Vic');
  RunJobs;
  Check('its next report, about the account chosen on the website', Id.ClaimTold(DB.IndexOfId(VicId), ClaimKey(ReportCode(3)), Why) and
    (Id.Slots[3].ProfileId = ThiefId) and (ById(ThiefId)^.ClaimOut = ''));
  Id.Leave(3);
  Advance(8 * 86400);
  { an admin turns it down }
  C := ReadClaims(ById(VicId)^, LocalToUtc(T));
  Check('the report of the copy waits', Length(C) = 1);
  Check('meanwhile nobody moves the account to Steam', Pos('reported', Id.MoveRefused(DB.IndexOfId(VicId), True)) > 0);

  Id.CloseClaim(DB.IndexOfId(VicId), C[0].Key);
  Check('turned down: the game forgets it', ReadClaims(ById(VicId)^, LocalToUtc(T)) = nil);
  { 7.27.0: whoever has just set or typed a new password does not take the account away for good }
  { 7.28.0: its owner is asked by e-mail }
  Check('without a confirmed address it does not go', Pos('no confirmed e-mail address', Id.MoveRefused(DB.IndexOfId(VicId), True)) > 0);
  ById(VicId)^.Email := 'vic@example.com';
  ById(VicId)^.EmailVerified := True;
  Check('an old password: the account may go to Steam', Id.MoveRefused(DB.IndexOfId(VicId), False) = '');
  Id.Join(1, 'Vic', '', 'HW-V9', '20.8.8.8', True);
  Advance(9);
  Idx := DB.IndexOfId(VicId);
  { what a login with the password from another network does }
  Id.Slots[1].ProfileId := VicId;
  Id.Slots[1].CachedIndex := -1;
  ById(VicId)^.NetSince := LocalToUtc(T) - 1;
  Id.Leave(1);
  ById(VicId)^.PassSetTime := LocalToUtc(T) - 2;
  Check('a password of two days, played from there since yesterday: not yet, unless the player is known', (Pos('is new',
    Id.MoveRefused(Idx, False)) > 0) and (Id.MoveRefused(Idx, True) = ''));
  ById(VicId)^.NetSince := LocalToUtc(T) - 8;
  Check('... played from there for a week: it may', Id.MoveRefused(Idx, False) = '');
  Check('... an account without one goes any time', Id.MoveRefused(DB.IndexOfId(ThiefId), False) = '');

  { ---- the limits: three reports about one account, three a day from one place }
  for k := 1 to 4 do
  begin
    Id.Join(4, 'Net', '', 'HW-N' + IntToStr(k), '40.1.' + IntToStr(k) + '.1', True);
    Advance(9);
    Host.Messages.Clear;
    Cmd(4, '/stolen Vic');
    RunJobs;
    if k <= 3 then
      Check('report ' + IntToStr(k) + ' from another network', Id.ClaimTold(DB.IndexOfId(VicId), ClaimKey(ReportCode(4)), Why))
    else
      Check('the fourth waits for the admins', not Id.ClaimTold(DB.IndexOfId(VicId), ClaimKey(ReportCode(4)), Why) and
        (Pos('other reports about this account', Why) > 0) and (Length(ReadClaims(ById(VicId)^, LocalToUtc(T))) = 3));
    Id.Leave(4);
  end;
  Id.Join(4, 'Net', '', 'HW-N1', '40.1.1.1', True);
  for k := 1 to 3 do
  begin
    Advance(9);
    Host.Messages.Clear;
    Cmd(4, '/stolen Max');
    RunJobs;
  end;
  Check('from one place three a day', (ReportCode(4) = '') and Said(4, 'Enough reports'));
  Id.Leave(4);
  Advance(86400);
  Id.Join(4, 'Net', '', 'HW-N9', '40.1.9.1', True);
  Advance(9);
  Host.Messages.Clear;
  Host.FailSql := True;
  Cmd(4, '/stolen Max');
  RunJobs;
  Host.FailSql := False;
  Check('no row for the website: no code, and no report in the profile', (ReportCode(4) = '') and Said(4, 'could not be written') and
    (Prof(4)^.ClaimOut = ''));
  Id.Leave(4);

  { ---- a server without a website: the admins hear of it, and the player plays on }
  Cfg.MySQLEnabled := False;
  Host.Admins.Clear;
  Host.Messages.Clear;
  Id.Join(3, 'Vic', '', 'HW-V', '30.9.9.9', True);
  Advance(9);
  if Id.Slots[3].Locked then
  begin
    Cmd(3, '/stolen');
    Check('without a website the admins are told', (Host.Admins.Count = 1) and Said(3, 'Ask them for help'));
  end;
  Check('and the player has an account to play on', not Id.Slots[3].Locked and (Id.Slots[3].ProfileId <> VicId));
  Id.Leave(3);

  { ---- the form of the reports in the profile }
  P := Default(TPlayerProfile);
  SetLength(C, 2);
  for k := 0 to 1 do
  begin
    C[k] := Default(TAccountClaim);
    C[k].Key := '0123456789abcde' + IntToStr(k);
    C[k].Made := LocalToUtc(T) - 61 * k;
    C[k].Hwid := 'HW|with' + #10 + 'marks';
    C[k].Net := '1.2.3';
    C[k].Hash := 'ab';
    C[k].Salt := 'cd';
    C[k].Iterations := 600;
    C[k].Told := True;
    C[k].First := C[k].Made - 1;
  end;
  WriteClaims(P, C);
  C := ReadClaims(P, LocalToUtc(T));
  Check('a report is read back as written, one of 61 days ago is over', (Length(C) = 1) and (C[0].Key = '0123456789abcde0') and
    (C[0].Hwid = 'HW?with?marks') and (C[0].Net = '1.2.3') and (C[0].Iterations = 600) and (Abs(C[0].Made - LocalToUtc(T)) < 0.001) and
    C[0].Told and (Abs(C[0].Made - C[0].First - 1) < 0.001));
  { a line of 7.26.0 has no word about it: such a report keeps its 60 days }
  P.Claims := Copy(P.Claims, 1, Pos('|600|1|', P.Claims) + 3) + #10;
  C := ReadClaims(P, LocalToUtc(T) + 30);
  Check('a report of 7.26.0 after 30 days: still there', (Length(C) = 1) and C[0].Told and (C[0].First = C[0].Made));
  C[0].Told := False;
  WriteClaims(P, C);
  Check('... one nobody told more about: seven days', (Length(ReadClaims(P, LocalToUtc(T) + 6.9)) = 1) and
    (ReadClaims(P, LocalToUtc(T) + 7.1) = nil));

  { ---- the second server: a computer somebody logged in on elsewhere leads to that account, its password is asked for }
  Directory := TTestDirectory.Create(Cfg);
  TDirectoryManager(Id).Use(Directory);
  Directory.There := DB.IndexOfId(MaxId);
  Directory.Shared := 77;
  Directory.Computers := 'HW-NEW9|50.1.1' + #10;
  Id.Join(5, 'Max', '', 'HW-NEW9', '50.1.1.1', True);
  Advance(9);
  Check('a computer new here, known to the network of servers: the account, not an empty one', (Id.Slots[5].ProfileId = MaxId) and
    Id.Slots[5].Locked);
  Cmd(5, '/login maxpass22');
  RunJobs;
  Check('its password opens it', not Id.Slots[5].Locked and (Pos('HW-NEW9|50.1.1' + #10, Directory.Computers) > 0));
  Id.Leave(5);
  Id.Join(5, 'Max', '', 'HW-NEW8', '50.2.2.2', True);
  Advance(9);
  Check('a computer nobody logged in on gets an account of its own', (Id.Slots[5].ProfileId <> MaxId) and not Id.Slots[5].Locked);
  Id.Leave(5);

  Cfg.LoginGraceSeconds := 60;
  Cfg.PasswordWithoutEmailDays := 30;
  Cfg.WebsiteUrl := '';
  Id.Free;
  DB.Free;
end;

{ a server of its own for one of the parts below }
procedure Fresh(Directory: TTestDirectory = nil);
begin
  Host.Messages.Clear;
  Host.Audits.Clear;
  Host.Jobs := nil;
  Host.Joined := '';
  Host.Spectated := 0;
  Host.Returned := 0;
  DB := TStatsDB.Create;
  DB.SetNow(T);
  Id := TDirectoryManager.Create(DB, @Cfg, Host);
  if Directory <> nil then
    TDirectoryManager(Id).Use(Directory);
end;

{ the account is in the ranking of the points }
function Ranked(ProfileId: LongInt): Boolean;
begin
  DB.RefreshRanks(DB.IndexOfId(ProfileId));
  Result := DB.Ranks[RANK_POINTS].Contains(DB.IndexOfId(ProfileId));
end;

{ the player is on the board of climb_test }
function OnBoard(ProfileId: LongInt): Boolean;
var
  B: TIntArray;
  k: LongInt;
begin
  Result := False;
  B := DB.Climb.Board('climb_test', 0);
  for k := 0 to High(B) do
    Result := Result or (DB.Climb[B[k]]^.AccountId = ProfileId);
end;

procedure Fought(ProfileId, Kills: LongInt);
begin
  Inc(ById(ProfileId)^.Kills, Kills);
  Inc(ById(ProfileId)^.TimePlayed, 7200);
  ById(ProfileId)^.LastPlayedTime := T;
end;

{ 7.27.0: the game names the Steam account at once, Steam answers when it can. Until then the account of Steam stays
  closed, an account apart counts, and with the answer everything is on the one of Steam }
procedure TestSteamLate;
var
  SamId, BroId, HelpId, NewId, k, Live: LongInt;
begin
  Cfg.SteamAuthWaitSeconds := 3;
  Cfg.LoginGraceSeconds := 0;
  Cfg.UnauthenticatedAction := 'spectator';
  Fresh;
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Check('named, no answer yet: nothing is chosen', Id.IsPending(1) and Id.WaitsForSteam(1) and (Id.Slots[1].ProfileId = 0));
  Advance(1);
  Id.SteamAuth(1, 'S900');
  SamId := Id.Slots[1].ProfileId;
  Check('Steam answers within a second: its account, not a word about it', (Prof(1)^.ActiveSteam = 'S900') and
    not Id.WaitsForSteam(1) and (Host.Messages.Count = 0) and (Prof(1)^.SteamClaim = ''));
  Fought(SamId, 100);
  Id.Leave(1);
  { the brother plays on the same computer without Steam }
  Id.Join(1, 'Bro', '', 'HW-S', '60.1.1.1', True);
  Advance(4);
  BroId := Id.Slots[1].ProfileId;
  Fought(BroId, 20);
  Id.Leave(1);
  Check('without Steam: three seconds, then the account of the computer', (BroId > 0) and (BroId <> SamId) and Ranked(BroId));

  { Steam is silent }
  Host.Messages.Clear;
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Advance(1);
  Id.SteamNamed(1, 'S900');
  Advance(2);
  Check('the wait starts when the game names the account', Id.IsPending(1));
  Host.Spectated := 0;
  Host.Returned := 0;
  Advance(2);
  Check('no answer: a spectator on no account at all', Id.MustWatch(1) and (Id.Slots[1].ProfileId = 0) and
    not Id.Slots[1].StatsEnabled and (Host.Spectated = 1) and (Heard(1, 'You watch until it does') = 1));
  Advance(40);
  Check('... and goes on watching', Id.MustWatch(1) and (Host.Spectated = 1) and (Host.Returned = 0));
  Advance(20);
  HelpId := Id.Slots[1].ProfileId;
  Check('a minute without an answer: an account apart, not the one of Steam and not the brother''s', (HelpId > 0) and
    (HelpId <> SamId) and (HelpId <> BroId) and Id.OnHelper(1) and (Prof(1)^.SteamClaim = '!S900') and (Id.StatsIndex(1) >= 0) and
    not Id.MustWatch(1) and (Host.Returned = 1));
  Check('... its player knows what becomes of it', (Heard(1, 'you play on a separate account') = 1) and
    (Heard(1, 'neither won nor lost') = 1) and (Heard(1, 'goes to your Steam account') = 1));
  Fought(HelpId, 7);
  DB.Climb[DB.Climb.Obtain(HelpId, 0, 'climb_test')]^.Finishes := 1;
  k := DB.Climb.Find(HelpId, 0, 'climb_test');
  DB.Climb[k]^.BestTicks := 1200;
  DB.Climb.Touch(k);
  Check('... it is in no ranking and on no board', not Ranked(HelpId) and not OnBoard(HelpId) and Ranked(SamId) and
    DB.AccountHidden(HelpId) and not DB.AccountHidden(BroId));
  Cmd(1, '/register Password8 Password8');
  Check('... a password for it makes no sense', (Length(Host.Jobs) = 0) and Said(1, 'no password is needed'));
  Cmd(1, '/account');
  Check('... /account says what it is', Said(1, 'stands in for your Steam account'));
  Id.SteamAuth(1, 'S900');
  Check('Steam answers after all: everything goes along', (Id.Slots[1].ProfileId = SamId) and (ById(HelpId) = nil) and
    (Prof(1)^.Kills = 107) and OnBoard(SamId) and (ById(BroId)^.Kills = 20) and Said(1, 'is on your Steam account now') and
    (Host.Joined = IntToStr(HelpId) + '>' + IntToStr(SamId)));
  Id.Leave(1);

  { it answers while they watch }
  Host.Messages.Clear;
  Host.Returned := 0;
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Advance(4);
  k := DB.LiveProfiles;
  Id.SteamAuth(1, 'S900');
  Check('Steam answers while they watch: into the game on the Steam account, no other account was made',
    (Id.Slots[1].ProfileId = SamId) and not Id.MustWatch(1) and (Host.Returned = 1) and Said(1, 'Steam has confirmed you') and
    (DB.LiveProfiles = k));
  Id.Leave(1);

  { a server that keeps nobody among the spectators }
  Cfg.UnauthenticatedAction := 'none';
  Host.Spectated := 0;
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Advance(4);
  Check('UnauthenticatedAction = none: on the account apart at once', Id.OnHelper(1) and (Host.Spectated = 0));
  Id.Leave(1);
  Cfg.UnauthenticatedAction := 'spectator';

  { not in this visit, but in the next one }
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Advance(4);
  Advance(60);
  HelpId := Id.Slots[1].ProfileId;
  Fought(HelpId, 5);
  Id.Leave(1);
  Advance(3600);
  Id.Join(2, 'Bro', '', 'HW-S', '60.1.1.1', True);
  Advance(4);
  Check('the brother has his own account meanwhile, not the one apart', Id.Slots[2].ProfileId = BroId);
  Id.Leave(2);
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Advance(4);
  Advance(60);
  Check('silent again: the same account apart, not another one', Id.Slots[1].ProfileId = HelpId);
  Id.Leave(1);
  { somebody with a copy of the computer's ID, elsewhere: neither the account nor what is on it }
  Id.Join(3, 'Copy', '', 'HW-S', '99.1.1.1', True);
  Id.SteamNamed(3, 'S900');
  Advance(4);
  Advance(60);
  NewId := Id.Slots[3].ProfileId;
  Check('from another network: an account of its own', (NewId <> HelpId) and (NewId <> SamId) and Id.OnHelper(3));
  Id.Leave(3);
  Check('... which goes when nothing was played on it', ById(NewId) = nil);
  Advance(86400);
  Host.Messages.Clear;
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.77', True);
  Id.SteamNamed(1, 'S900');
  Id.SteamAuth(1, 'S900');
  Check('confirmed at the next visit: it goes along then', (Id.Slots[1].ProfileId = SamId) and (ById(HelpId) = nil) and
    (Prof(1)^.Kills = 112) and Said(1, 'is on your Steam account now'));
  Id.Leave(1);

  { confirmed on another network: what is apart stays apart }
  Id.Join(1, 'Sam', '', 'HW-S', '60.1.1.1', True);
  Id.SteamNamed(1, 'S900');
  Advance(4);
  Advance(60);
  HelpId := Id.Slots[1].ProfileId;
  Fought(HelpId, 3);
  Id.Leave(1);
  Id.Join(1, 'Sam', '', 'HW-S', '61.1.1.1', True);
  Id.SteamAuth(1, 'S900');
  Check('Steam confirms on another network: the account apart waits', (ById(HelpId) <> nil) and (Prof(1)^.Kills = 112) and
    not Ranked(HelpId));
  Id.Leave(1);
  Advance(8 * 86400);
  Check('... and in no ranking, however old it is', not Ranked(HelpId) and DB.AccountHidden(HelpId));

  { a first visit: the SteamID is new here }
  Id.Join(4, 'Nina', '', 'HW-N', '62.1.1.1', True);
  Id.SteamNamed(4, 'S901');
  Advance(4);
  NewId := Id.Slots[4].ProfileId;
  Check('a first visit without an answer: an account like any other', (NewId > 0) and not Id.OnHelper(4) and
    (Prof(4)^.SteamClaim = 'S901') and Ranked(NewId) and Said(4, 'you play on the account of this computer'));
  Fought(NewId, 9);
  Id.Leave(4);
  Id.Join(4, 'Nina', '', 'HW-N', '62.1.1.1', True);
  Id.SteamNamed(4, 'S901');
  Advance(1);
  Id.SteamAuth(4, 'S901');
  Check('... confirmed at the second one: it becomes the one of Steam', (Prof(4)^.ActiveSteam = 'S901') and (ById(NewId) = nil) and
    (Prof(4)^.Kills = 9));
  Id.Leave(4);
  { played without Steam before, then with it: that account is the computer's, only the player can move it }
  Id.Join(5, 'Olek', '', 'HW-OL', '63.1.1.1', True);
  Advance(4);
  NewId := Id.Slots[5].ProfileId;
  Fought(NewId, 30);
  Id.Leave(5);
  Id.Join(5, 'Olek', '', 'HW-OL', '63.1.1.1', True);
  Id.SteamNamed(5, 'S902');
  Advance(4);
  Check('an older account of the computer: played on until Steam answers', (Id.Slots[5].ProfileId = NewId) and
    (Prof(5)^.SteamClaim = '') and not Id.OnHelper(5));
  Id.SteamAuth(5, 'S902');
  Check('... then it stays, a brother''s perhaps', (Id.Slots[5].ProfileId <> NewId) and (ById(NewId)^.Kills = 30));
  Id.Leave(5);

  { the game names the account late, or the server waits for nobody }
  Cfg.SteamAuthWaitSeconds := 0;
  Id.Join(6, 'Sam', '', 'HW-S6', '64.1.1.1', True);
  NewId := Id.Slots[6].ProfileId;
  Check('no wait: the account of the computer at once', (NewId > 0) and not Id.IsPending(6));
  Id.SteamNamed(6, 'S900');
  Advance(1);
  Check('... named: two seconds for the answer', (Id.Slots[6].ProfileId = NewId) and not Id.OnHelper(6));
  Advance(2);
  Check('... none: a spectator', Id.MustWatch(6) and (Id.Slots[6].ProfileId = 0));
  Advance(60);
  Check('... then the new account stands in for the one of Steam', (Id.Slots[6].ProfileId = NewId) and Id.OnHelper(6) and
    (Heard(6, 'separate account') = 1));
  Id.SteamAuth(6, 'S900');
  Check('... confirmed', (Id.Slots[6].ProfileId = SamId) and (ById(NewId) = nil));
  Id.Leave(6);
  Cfg.SteamAuthWaitSeconds := 3;

  { the script starts again under the players: Steam does not answer twice }
  ById(SamId)^.LastPlayedTime := T;
  Id.Join(7, 'Sam', '', 'HW-S', '64.1.1.1', True);
  Id.SteamNamed(7, 'S900', True);
  Check('a new start of the script: who was there keeps the Steam account', Id.IsSteamSession(7) and (Id.Slots[7].ProfileId = SamId));
  Id.Leave(7);
  Id.Join(7, 'Sam', '', 'HW-S', '65.1.1.1', True);
  Id.SteamNamed(7, 'S900', True);
  Check('... not from another address', not Id.IsSteamSession(7) and Id.IsPending(7));
  Id.Leave(7);

  { the account of the computer has a password, Steam is late: a spectator until the answer, then in the game }
  Id.Join(8, 'Ewa', '', 'HW-E', '66.1.1.1', True);
  Advance(4);
  Cmd(8, '/register Password8 Password8');
  RunJobs;
  Id.Leave(8);
  Host.Spectated := 0;
  Host.Returned := 0;
  Id.Join(8, 'Ewa', '', 'HW-E', '67.1.1.1', True);
  Id.SteamNamed(8, 'S903');
  Advance(4);
  Check('the computer has an account with a password: a spectator', Id.Slots[8].Locked and (Host.Spectated = 1));
  Id.SteamAuth(8, 'S903');
  Check('Steam answers: back in the game', not Id.Slots[8].Locked and (Host.Returned = 1) and (Prof(8)^.ActiveSteam = 'S903'));
  Fought(Id.Slots[8].ProfileId, 3);
  Id.Leave(8);
  { next time Steam is silent, and they play on the account of the computer meanwhile }
  Host.Messages.Clear;
  Host.Returned := 0;
  Id.Join(8, 'Ewa', '', 'HW-E', '67.1.1.1', True);
  Id.SteamNamed(8, 'S903');
  Advance(4);
  Check('they watch, and read that /login opens the account of the computer', Id.MustWatch(8) and Said(8, '/login <password>'));
  Cmd(8, '/login Password8');
  RunJobs;
  Check('... logged in: in the game on that account', not Id.MustWatch(8) and not Id.OnHelper(8) and (Host.Returned = 1) and
    IsRegistered(Prof(8)^) and Id.Slots[8].StatsEnabled);
  Advance(70);
  Check('... for the whole visit', not Id.OnHelper(8) and IsRegistered(Prof(8)^));
  Id.Leave(8);

  { nobody notices a server that has lost Steam: the third player in a row without an answer tells it }
  Host.Audits.Clear;
  for k := 1 to 4 do
  begin
    Id.Join(8, 'Silent' + IntToStr(k), '', 'HW-Q' + IntToStr(k), '70.1.1.1', True);
    Id.SteamNamed(8, 'S95' + IntToStr(k));
    Advance(4);
    if k = 2 then
      Check('two players without an answer: nothing yet', AuditsWith('connected to Steam') = 0);
    Id.Leave(8);
  end;
  Check('three in a row: the admins hear of it, once', AuditsWith('connected to Steam') = 1);

  { refused: the server kicks the player, the account of the computer is only a matter of form }
  Live := DB.LiveProfiles;
  Id.Join(9, 'Zed', '', 'HW-Z', '68.1.1.1', True);
  Id.SteamNamed(9, 'S900');
  Id.SteamAuthFailed(9);
  Check('refused by Steam: never the account of Steam', (Id.Slots[9].ProfileId = 0) and Id.MustWatch(9));
  Id.Leave(9);
  Check('... and nothing of it stays', DB.LiveProfiles = Live);

  Id.Free;
  DB.Free;
  Cfg.LoginGraceSeconds := 60;
end;

{ 7.27.0: names are free, so many accounts have one. The game asks for none: the player of a lost account chooses it on the
  website, and the report goes there }
procedure TestChosenOnWebsite;
var
  First, Second, Mine, BroId, SamId: LongInt;
  Code, Old, Why: AnsiString;
  C: TAccountClaims;
begin
  Cfg.MySQLEnabled := True;
  Cfg.MySQLServerID := 4;
  Cfg.WebsiteUrl := 'https://stats.example.org/';
  Cfg.PasswordWithoutEmailDays := 0;
  Fresh;
  Host.Admins.Clear;
  { two players of one name, on computers and networks of their own }
  Id.Join(1, 'Major', '', 'HW-1', '10.1.1.1', True);
  Id.Join(2, 'Major', '', 'HW-2', '10.2.2.1', True);
  Advance(4);
  First := Id.Slots[1].ProfileId;
  Second := Id.Slots[2].ProfileId;
  Fought(First, 10);
  Fought(Second, 20);
  Id.Leave(1);
  Id.Leave(2);

  { ---- a new computer: the player has a new account of the same name on it }
  Advance(30 * 86400);
  Id.Join(4, 'Major', '', 'HW-NEW', '10.9.9.9', True);
  Advance(4);
  Mine := Id.Slots[4].ProfileId;
  Host.Messages.Clear;
  Cmd(4, '/stolen');
  RunJobs;
  Code := ReportCode(4);
  C := ReadClaimLines(ById(Mine)^.ClaimOut, LocalToUtc(T));
  Check('/stolen on a new computer: a code, no question which account', (Length(Code) = 12) and Said(4, 'Choose your account there') and
    (Id.Slots[4].ProfileId = Mine));
  Check('... the report waits with the account they play on, about nobody yet', (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and
    not C[0].Told and (ById(Mine)^.Claims + ById(First)^.Claims + ById(Second)^.Claims = '') and (Host.Admins.Count = 0));
  Check('... its row has the number of that account below zero, and no facts', (Pos('(4,-' + IntToStr(Mine) + ',' + MyStr(C[0].Key),
    Host.Sqls.Text) > 0) and (Pos(',0,0,0,0,0,0)', Host.Sqls.Text) > 0));
  Id.Leave(4);
  Check('the empty account stays while its report is open', ById(Mine) <> nil);
  Advance(3600);
  Host.Messages.Clear;
  Id.Join(4, 'Major', '', 'HW-NEW', '10.9.9.9', True);
  Advance(4);
  Check('back again: the report is not finished', (Id.Slots[4].ProfileId = Mine) and Said(4, 'about a lost account is not finished') and
    Said(4, '/stolen makes a new one'));
  Prof(4)^.Kills := 5;
  Old := Code;
  Host.Sqls.Clear;
  Cmd(4, '/stolen Major the First');
  RunJobs;
  Code := ReportCode(4);
  C := ReadClaimLines(ById(Mine)^.ClaimOut, LocalToUtc(T));
  Check('a new code for the same report, with a name to look for', (Code <> Old) and (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and
    (Pos('(claim=' + MyStr(ClaimKey(Old)), Host.Sqls.Text) > 0) and InSql('Major the First'));

  { ---- the choice on the website }
  Id.Join(5, 'Sam', '', 'HW-S', '10.4.4.4', True);
  Id.SteamAuth(5, 'S700');
  SamId := Id.Slots[5].ProfileId;
  Check('not an account nobody has', not Id.ClaimTold(-1, ClaimKey(Code), Why) and (Pos('no such account', Why) > 0));
  Check('not the one they play on', not Id.ClaimTold(DB.IndexOfId(Mine), ClaimKey(Code), Why) and (Pos('this very account', Why) > 0));
  Check('not one of Steam', not Id.ClaimTold(DB.IndexOfId(SamId), ClaimKey(Code), Why) and (Pos('belongs to Steam', Why) > 0));
  Check('not with the code before', not Id.ClaimTold(DB.IndexOfId(First), ClaimKey(Old), Why) and (Pos('does not know', Why) > 0));
  Check('nothing of that moved the report', (Length(ReadClaimLines(ById(Mine)^.ClaimOut, LocalToUtc(T))) = 1) and
    (ById(First)^.Claims + ById(SamId)^.Claims = ''));
  Host.Sqls.Clear;
  Check('chosen', Id.ClaimTold(DB.IndexOfId(First), ClaimKey(Code), Why) and (Why = ''));
  RunJobs;
  C := ReadClaims(ById(First)^, LocalToUtc(T));
  Check('... the report is about it now, and told', (Length(C) = 1) and C[0].Told and (C[0].Hwid = 'HW-NEW') and
    (ById(Mine)^.ClaimOut = ''));
  Check('... the admins hear of it, the panel gets its facts', (Host.Admins.Count = 1) and (Pos('account #' + IntToStr(First) + ' Major',
    Host.Admins[0]) > 0) and (Pos(',played=7200,', Host.Sqls.Text) > 0) and (Pos('AND registered=0', Host.Sqls.Text) > 0));
  Check('... another one was meant', Id.ClaimTold(DB.IndexOfId(Second), ClaimKey(Code), Why) and (ById(First)^.Claims = '') and
    (Length(ReadClaims(ById(Second)^, LocalToUtc(T))) = 1));
  Id.Leave(4);
  Advance(9 * 86400);
  Host.Messages.Clear;
  Id.Join(4, 'Major', '', 'HW-NEW', '10.9.9.9', True);
  Advance(4);
  Check('it waits for an admin after nine days too', (Id.Slots[4].ProfileId = Mine) and
    Said(4, 'about the account Major waits for an admin'));
  Cmd(4, '/stolen');
  RunJobs;
  Code := ReportCode(4);
  C := ReadClaims(ById(Second)^, LocalToUtc(T));
  Check('another code is one for that report', (Length(Code) = 12) and (Length(C) = 1) and (C[0].Key = ClaimKey(Code)) and C[0].Told and
    (ById(Mine)^.ClaimOut = ''));
  Check('given back', Id.ReturnAccount(DB.IndexOfId(Second), ClaimKey(Code), Why) and Said(4, 'gave the account Major back to you: /login'));
  Advance(3);
  Cmd(4, '/login ' + Code);
  RunJobs;
  Check('the code opens it, and what was played on the new computer goes along from its first day', (Id.Slots[4].ProfileId = Second) and
    (ById(Second)^.Kills = 25) and (ById(Mine) = nil));
  Id.Leave(4);

  { ---- on the computer of somebody else: their account is not the player's }
  Id.Join(6, 'Bro', '', 'HW-BRO', '10.7.7.7', True);
  Advance(4);
  BroId := Id.Slots[6].ProfileId;
  Fought(BroId, 3);
  Id.Leave(6);
  Advance(20 * 86400);
  Id.Join(6, 'Bro', '', 'HW-BRO', '10.7.7.7', True);
  Advance(4);
  Cmd(6, '/stolen');
  RunJobs;
  Code := ReportCode(6);
  Check('a report from an account of long ago', Id.ClaimTold(DB.IndexOfId(First), ClaimKey(Code), Why) and
    Id.ReturnAccount(DB.IndexOfId(First), ClaimKey(Code), Why));
  Advance(3);
  Cmd(6, '/login ' + Code);
  RunJobs;
  Check('... it stays what it is', (Id.Slots[6].ProfileId = First) and (ById(First)^.Kills = 10) and (ById(BroId) <> nil));
  Id.Leave(6);
  { ... unless the player says on the website that it is theirs too }
  Id.Join(7, 'Late', '', 'HW-LATE', '10.6.6.6', True);
  Advance(4);
  Mine := Id.Slots[7].ProfileId;
  Fought(Mine, 4);
  Id.Leave(7);
  Advance(20 * 86400);
  Id.Join(7, 'Late', '', 'HW-LATE', '10.6.6.6', True);
  Advance(4);
  Cmd(7, '/stolen');
  RunJobs;
  Code := ReportCode(7);
  Check('an older account that is the player''s too', Id.ClaimTold(DB.IndexOfId(First), ClaimKey(Code), Why, True) and
    Id.ReturnAccount(DB.IndexOfId(First), ClaimKey(Code), Why));
  Advance(3);
  Cmd(7, '/login ' + Code);
  RunJobs;
  Check('... goes along', (Id.Slots[7].ProfileId = First) and (ById(First)^.Kills = 14) and (ById(Mine) = nil));
  Id.Leave(7);
  { an admin turns a report down whose account the game had refused: it is still with the account it came from }
  Id.Join(7, 'Gone', '', 'HW-GONE', '10.6.7.7', True);
  Advance(4);
  Cmd(7, '/stolen');
  RunJobs;
  Id.ForgetClaim(ClaimKey(ReportCode(7)));
  Check('turned down: forgotten wherever it is', (Length(ReportCode(7)) = 12) and (Prof(7)^.ClaimOut = ''));
  Id.Leave(7);

  { ---- with Steam: an account from an old computer comes back and joins the one of Steam on the website }
  Host.Messages.Clear;
  Cmd(5, '/login something');
  Cmd(5, '/stolen');
  RunJobs;
  Code := ReportCode(5);
  Fought(SamId, 1);
  Check('a player with Steam reports one too', (Length(Code) = 12) and Said(5, 'An admin can join it with your Steam account') and
    (Heard(5, 'no password is needed') = 1) and (ById(SamId)^.ClaimOut <> ''));
  Check('... it is given back', Id.ClaimTold(DB.IndexOfId(BroId), ClaimKey(Code), Why) and
    Id.ReturnAccount(DB.IndexOfId(BroId), ClaimKey(Code), Why) and Said(5, 'Its stats can join this one') and Said(5, '?p=account'));
  Id.Leave(5);
  Host.Messages.Clear;
  Id.Join(5, 'Sam', '', 'HW-S', '10.4.4.4', True);
  Id.SteamAuth(5, 'S700');
  Check('... said at the next visit as well', (Id.Slots[5].ProfileId = SamId) and Said(5, 'gave the account Bro back to you'));
  Id.Leave(5);

  { ---- no website to choose on }
  Cfg.MySQLEnabled := False;
  Host.Admins.Clear;
  Host.Messages.Clear;
  Id.Join(8, 'New', '', 'HW-8', '10.8.8.8', True);
  Advance(4);
  Cmd(8, '/stolen');
  Check('without a website the name is needed', Said(8, 'Usage: /stolen <name of the account>') and (Host.Admins.Count = 0));
  Cmd(8, '/stolen Major');
  Check('... and the admins read the numbers of the accounts called so', (Host.Admins.Count = 1) and Said(8, 'Ask them for help') and
    (Pos('account Major (#' + IntToStr(Second) + ')', Host.Admins[0]) > 0));
  Id.Leave(8);

  Id.Free;
  DB.Free;
  Host.Sqls.Clear;
  Host.Admins.Clear;
  Host.Big := '';
  Cfg.MySQLEnabled := False;
  Cfg.WebsiteUrl := '';
  Cfg.PasswordWithoutEmailDays := 30;
end;

{ 7.27.0: /forgotpass takes no name. Alone it is about the account of this computer; on a new computer the address of the
  account says which one, and no answer tells whether somebody has that address }
procedure TestForgotByAddress;
var
  EvaId: LongInt;
  Code, Nobody, Somebody: AnsiString;
begin
  Cfg.PasswordWithoutEmailDays := 0;
  Fresh;
  Id.Join(1, 'Eva', '', 'HW-E1', '12.1.1.1', True);
  Advance(9);
  EvaId := Id.Slots[1].ProfileId;
  Cmd(1, '/register evapass11 evapass11');
  RunJobs;
  Advance(3);
  Cmd(1, '/forgotpass');
  Check('logged in, without an address: how to add one', (Length(Host.Jobs) = 0) and Said(1, 'First /setemail <address>'));
  Cmd(1, '/setemail Eva@Example.com');
  RunJobs;
  Cmd(1, '/verifyemail ' + ExtractCode(Host.LastMail));
  Advance(11 * 60);
  Host.LastMail := '';
  Cmd(1, '/forgotpass');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Cmd(1, '/resetpass ' + Code + ' evapass22 evapass22');
  RunJobs;
  Check('logged in on their own computer: a new password with the code', Said(1, 'has been reset') and
    (Id.Slots[1].ProfileId = EvaId) and not Id.Slots[1].Locked);
  Id.Leave(1);

  { ---- a new computer }
  Advance(11 * 60);
  Id.Join(2, 'Eva', '', 'HW-E2', '12.2.2.2', True);
  Advance(9);
  Host.Messages.Clear;
  Cmd(2, '/forgotpass Eva');
  Check('a name: none is needed', (Length(Host.Jobs) = 0) and Said(2, 'No name is needed') and Said(2, '/forgotpass <its e-mail address>'));
  Host.Messages.Clear;
  Cmd(2, '/forgotpass');
  Check('alone, on a computer without such an account: with the address', (Length(Host.Jobs) = 0) and
    Said(2, 'No account of this computer has a password') and Said(2, '/forgotpass <its e-mail address>'));
  Cmd(2, '/forgotpass nobody@example');
  Check('... one that can be an address', Said(2, 'is not valid'));
  Host.LastMail := '';
  Host.Messages.Clear;
  Cmd(2, '/forgotpass nobody@example.com');
  RunJobs;
  Advance(3);
  Cmd(2, '/resetpass ABCDEFGHJKMN evapass33 evapass33');
  Nobody := Host.Messages.Text;
  Check('an address nobody has: no e-mail', Host.LastMail = '');
  Advance(3);
  Host.Messages.Clear;
  Cmd(2, '/forgotpass eva@example.COM');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Cmd(2, '/resetpass ABCDEFGHJKMN evapass33 evapass33');
  Somebody := Host.Messages.Text;
  Check('an address somebody has: the e-mail, and the same words, to a wrong code too', (Length(Code) = 12) and (Somebody = Nobody) and
    (Pos('it has expired', Nobody) > 0));
  { they leave the game to read the e-mail }
  Id.Leave(2);
  Advance(120);
  Id.Join(3, 'Eva', '', 'HW-E3', '12.3.3.3', True);
  Advance(9);
  Cmd(3, '/resetpass ' + Code + ' evapass44 evapass44');
  Check('a code belongs to the computer that asked for it', (Length(Host.Jobs) = 0) and Said(3, 'Request a code first'));
  Id.Leave(3);
  Id.Join(2, 'Eva', '', 'HW-E2', '12.2.2.2', True);
  Advance(9);
  Cmd(2, '/resetpass ' + Code + ' evapass33 evapass33');
  RunJobs;
  Check('... which left the game meanwhile and came back', Said(2, 'has been reset') and (Id.Slots[2].ProfileId = EvaId) and
    not Id.Slots[2].Locked);
  Id.Leave(2);

  { ---- the addresses somebody tries count as e-mails of the day }
  Cfg.MailMaxPerDaySource := 2;
  Id.Join(4, 'Try', '', 'HW-E4', '12.4.4.4', True);
  Advance(9);
  Host.Messages.Clear;
  Cmd(4, '/forgotpass one@example.com');
  Advance(3);
  Cmd(4, '/forgotpass two@example.com');
  Advance(3);
  Cmd(4, '/forgotpass three@example.com');
  Check('two addresses a day from here, not three', (Heard(4, 'a code is on its way') = 2) and (Heard(4, 'Too many e-mails') = 1));
  Id.Leave(4);
  Cfg.MailMaxPerDaySource := 5;

  Id.Free;
  DB.Free;
  Cfg.PasswordWithoutEmailDays := 30;
end;

{ 7.28.0: the reset e-mail leads to a page of the website where the new password is set; the website sends its hash }
procedure TestPasswordOnWebsite;
const
  SALT = '00112233445566778899aabbccddeeff';
var
  EvaId, Rounds: LongInt;
  Code: AnsiString;
  There: TTestDirectory;

  function HashOf(const Pw: AnsiString): AnsiString;
  begin
    Result := BytesToHex(Pbkdf2Sha256(Pw, HexToBytes(SALT), 500, 32));
  end;

  function Web(const TheCode, Pw: AnsiString): AnsiString;
  begin
    Result := Id.WebNewPassword(EvaId, TheCode, '', HashOf(Pw), SALT, 500, Length(Pw));
  end;

begin
  Rounds := Cfg.PasswordIterations;
  Cfg.PasswordIterations := 500;
  Cfg.PasswordWithoutEmailDays := 0;
  Cfg.UnauthenticatedAction := 'spectator';
  Cfg.LoginGraceSeconds := 0;
  Fresh;
  Id.Join(1, 'Eva', '', 'HW-E1', '12.1.1.1', True);
  Advance(9);
  EvaId := Id.Slots[1].ProfileId;
  Check('no password: nothing to change', Web('ABCDEFGHJKMN', 'evapass22') = 'unknown');
  Cmd(1, '/register evapass11 evapass11');
  RunJobs;
  Advance(3);
  Cmd(1, '/setemail Eva@Example.com');
  RunJobs;
  Cmd(1, '/verifyemail ' + ExtractCode(Host.LastMail));
  Check('nobody asked for a code', Web('ABCDEFGHJKMN', 'evapass22') = 'none');
  Advance(11 * 60);
  Cmd(1, '/forgotpass');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Check('a password that is too short: the lengths this server allows', Web(Code, 'eva') = 'length 6 20');
  Check('no hash', Id.WebNewPassword(EvaId, Code, '', 'zz', SALT, 500, 9) = 'busy');
  Check('a wrong code', Web('ABCDEFGHJKMN', 'evapass22') = 'wrong');
  Host.Messages.Clear;
  Host.Spectated := 0;
  Check('the right one', Web(Code, 'evapass22') = 'changed');
  RunJobs;
  Check('... the player in the game has to log in with it', Id.Slots[1].Locked and Said(1, 'has a new password, set on the website') and
    (Prof(1)^.PassHash = HashOf('evapass22')) and (Prof(1)^.PassIter = 500) and (AuditsWith('on the website with the code') = 1));
  Advance(1);
  Check('... a spectator meanwhile', Id.MustWatch(1) and (Host.Spectated = 1));
  Check('... the code is used up', Web(Code, 'evapass33') = 'none');
  Advance(3);
  Cmd(1, '/login evapass11');
  RunJobs;
  if not Said(1, 'Wrong password') then
    WriteLn(Host.Messages.Text);
  Check('... the old password is none any more', Id.Slots[1].Locked and Said(1, 'Wrong password'));
  Advance(3);
  Cmd(1, '/login evapass22');
  RunJobs;
  Check('... the new one opens it', not Id.Slots[1].Locked and (Id.Slots[1].ProfileId = EvaId));
  { the account's page: the password of now instead of a code }
  Check('with the password of now', (Id.WebNewPassword(EvaId, '', HashOf('evapass11'), HashOf('evapass33'), SALT, 500, 9) = 'wrong') and
    (Id.WebNewPassword(EvaId, '', UpperCase(HashOf('evapass22')), HashOf('evapass33'), SALT, 500, 9) = 'changed') and
    (Prof(1)^.PassHash = HashOf('evapass33')) and Id.Slots[1].Locked);
  RunJobs;
  Id.Leave(1);

  { ---- a new computer }
  Advance(11 * 60);
  Id.Join(2, 'Eva', '', 'HW-E2', '12.2.2.2', True);
  Advance(9);
  Cmd(2, '/forgotpass eva@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Host.Messages.Clear;
  Cmd(2, '/login evapass33');
  Check('a new computer: the password alone does not open the account there', (Length(Host.Jobs) = 0) and
    Said(2, 'No account of this computer has a password'));
  Id.Leave(2);
  Advance(60);
  Check('... its new password is set on the website', Web(Code, 'evapass44') = 'changed');
  RunJobs;
  Id.Join(3, 'Thief', '', 'HW-E3', '12.3.3.3', True);
  Advance(9);
  Cmd(3, '/login evapass44');
  Check('... another computer did not ask for the e-mail', (Length(Host.Jobs) = 0) and (Id.Slots[3].ProfileId <> EvaId));
  Id.Leave(3);
  Host.Messages.Clear;
  Id.Join(2, 'Eva', '', 'HW-E2', '12.2.2.2', True);
  Advance(9);
  Check('... whoever asked is not logged in by it', (Id.Slots[2].ProfileId <> EvaId) and not Said(2, 'set on the website'));
  Cmd(2, '/login evapass55');
  RunJobs;
  Check('... a wrong password', Said(2, 'Wrong password') and (Id.Slots[2].ProfileId <> EvaId));
  Advance(3);
  Cmd(2, '/login evapass44');
  RunJobs;
  Check('... the new one: the account comes to this computer', (Id.Slots[2].ProfileId = EvaId) and not Id.Slots[2].Locked and
    (Prof(2)^.MovedAt > 0));
  Id.Leave(2);
  { not again within a week, on a third computer }
  Advance(86400);
  Id.Join(4, 'Eva', '', 'HW-E4', '12.4.4.4', True);
  Advance(9);
  Cmd(4, '/forgotpass eva@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Check('... a third computer: the password can be set', Web(Code, 'evapass66') = 'changed');
  RunJobs;
  Advance(3);
  Cmd(4, '/login evapass66');
  RunJobs;
  Check('... but the account stays where it is for NewComputerDays', (Id.Slots[4].ProfileId <> EvaId) and
    Said(4, 'came to a new computer'));
  Id.Leave(4);

  { ---- wrong codes from the website end the button, not the code }
  Advance(86400);
  Id.Join(2, 'Eva', '', 'HW-E2', '12.2.2.2', True);
  Advance(9);
  Cmd(2, '/forgotpass');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Check('five wrong codes on the website', (Web('BADCODE1', 'evapass77') = 'wrong') and (Web('BADCODE2', 'evapass77') = 'wrong') and
    (Web('BADCODE3', 'evapass77') = 'wrong') and (Web('BADCODE4', 'evapass77') = 'wrong') and (Web('BADCODE5', 'evapass77') = 'locked') and
    (Web(Code, 'evapass77') = 'locked'));
  Advance(3);
  Cmd(2, '/resetpass ' + Code + ' evapass77 evapass77');
  RunJobs;
  Check('... in the game the code is good still', Said(2, 'has been reset') and not Id.Slots[2].Locked);
  Advance(11 * 60);
  Cmd(2, '/forgotpass');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(16 * 60);
  Check('a code that is too old', Web(Code, 'evapass88') = 'expired');
  Id.Leave(2);
  Id.Free;
  DB.Free;

  { ---- the account got its password on another server of the same database: a move of its profile here asks for the
    address and for the age of that password too }
  There := TTestDirectory.Create(Cfg);
  There.There := -1;
  Fresh(There);
  Id.Join(1, 'Ela', '', 'HW-E9', '12.9.1.1', True);
  Advance(9);
  EvaId := Id.Slots[1].ProfileId;
  Fought(EvaId, 5);
  Id.Leave(1);
  EvaId := DB.IndexOfId(EvaId);
  Check('no password anywhere: the account may move', Id.MoveRefused(EvaId, False) = '');
  There.SetThere := True;
  There.Elsewhere.Hash := HashOf('elapass11');
  There.Elsewhere.Salt := SALT;
  There.Elsewhere.Iterations := 500;
  Check('a password from the other server without an address: it stays',
    Pos('no confirmed e-mail address', Id.MoveRefused(EvaId, True)) > 0);
  There.Elsewhere.Email := 'ela@example.com';
  DB.Profiles[EvaId]^.NetSince := LocalToUtc(T);
  Check('... with one: a new password waits, unless its player is known there', (Pos('is new', Id.MoveRefused(EvaId, False)) > 0) and
    (Id.MoveRefused(EvaId, True) = ''));
  There.Why := 'gone away';
  Check('... the shared accounts do not answer: not now', Id.MoveRefused(EvaId, True) = 'the shared accounts do not answer');

  Id.Free;
  DB.Free;
  Cfg.PasswordIterations := Rounds;
  Cfg.PasswordWithoutEmailDays := 30;
  Cfg.LoginGraceSeconds := 60;
end;

{ 7.27.0: a session that waits for the password takes the account from nobody, /logout, and the trust that ends on every
  server of the network }
procedure TestLogout;
var
  Directory: TTestDirectory;
  AnnaId: LongInt;
begin
  Cfg.TrustedDevicesEnabled := True;
  Cfg.TrustedDeviceDays := 30;
  Cfg.LoginGraceSeconds := 0;
  Cfg.UnauthenticatedAction := 'spectator';
  Directory := TTestDirectory.Create(Cfg);
  Directory.There := -1;
  Fresh(Directory);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  AnnaId := Id.Slots[1].ProfileId;
  Cmd(1, '/logout');
  Check('/logout without a password: nothing to log out of', Said(1, 'has no password') and not Id.Slots[1].Locked);
  Advance(3);
  Cmd(1, '/register Password8 Password8');
  RunJobs;
  Id.Leave(1);

  { somebody else waits for the password on another network }
  Host.Messages.Clear;
  Id.Join(2, 'Copy', '', 'HW-AN', '71.1.1.1', True);
  Advance(4);
  Check('no login: a spectator', Id.Slots[2].Locked and (Host.Spectated = 1));
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('... the owner plays all the same', (Id.Slots[1].ProfileId = AnnaId) and not Id.Slots[1].Locked and
    (Id.PlayedBy(AnnaId) = 1) and (Id.SlotOfProfile(AnnaId) = 1) and not Said(1, 'already playing'));
  Id.Join(3, 'Copy2', '', 'HW-AN', '72.1.1.1', True);
  Advance(4);
  Check('... and the next one without a login is a spectator too', Id.Slots[3].Locked and (Host.Spectated = 2) and
    (Id.StatsIndex(3) = -1));
  Cmd(3, '/logout');
  Check('/logout before a login', Said(3, 'You are not logged in'));
  Id.Leave(3);
  Id.Leave(2);

  { /logout: this computer, at once, on every server }
  Host.Messages.Clear;
  Host.Spectated := 0;
  Directory.LogoutsNoted := '';
  Cmd(1, '/logout');
  Check('/logout: a spectator at once', Id.Slots[1].Locked and (Host.Spectated = 1) and Id.Slots[1].SpecByLogin and
    (Id.StatsIndex(1) = -1) and Said(1, 'Logged out') and (AuditsWith('logout from') = 1));
  Check('... the other servers know', Directory.LogoutsNoted = 'HW-AN|0;');
  Advance(1);
  Check('... moved once', Host.Spectated = 1);
  Id.Leave(1);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('... and the next visit asks for the password', Id.Slots[1].Locked and (Id.Slots[1].ProfileId = AnnaId));
  Host.Returned := 0;
  Cmd(1, '/login Password8');
  RunJobs;
  Check('the password opens it, back in the game', not Id.Slots[1].Locked and (Host.Returned = 1));
  Cfg.UnauthenticatedAction := 'none';
  Host.Spectated := 0;
  Advance(3);
  Cmd(1, '/logout');
  Check('/logout where nobody has to log in: a spectator too, no way to play without statistics', Id.Slots[1].Locked and
    (Host.Spectated = 1) and Id.Slots[1].SpecByLogin);
  Advance(3);
  Cmd(1, '/login Password8');
  RunJobs;
  Cfg.UnauthenticatedAction := 'spectator';
  Id.Leave(1);

  { logged out on the other server }
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('trusted here', not Id.Slots[1].Locked);
  Id.Leave(1);
  Directory.LogoutHere := Round((LocalToUtc(T) - 25569) * 86400) + 60;
  Advance(120);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('logged out on the other server: the password here too', Id.Slots[1].Locked and (Id.Slots[1].ProfileId = AnnaId));
  Cmd(1, '/login Password8');
  RunJobs;
  Id.Leave(1);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('... a login after it counts again', not Id.Slots[1].Locked);
  { "/account untrust": every computer; "/account trust off": the password every time, on both }
  Directory.LogoutsNoted := '';
  Advance(3);
  Cmd(1, '/account untrust');
  Check('/account untrust reaches the others', Directory.LogoutsNoted = '|0;HW-AN|0;');
  Advance(3);
  Cmd(1, '/login Password8');
  Id.Leave(1);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Cmd(1, '/login Password8');
  RunJobs;
  Directory.LogoutsNoted := '';
  Advance(3);
  Cmd(1, '/account trust off');
  Advance(3);
  Cmd(1, '/account trust on');
  Check('/account trust off and on reach them too', (Pos('|1;', Directory.LogoutsNoted) = 1) and (Pos('|2;', Directory.LogoutsNoted) > 1));
  Id.Leave(1);
  Directory.LogoutHere := 0;
  Directory.LogoutAsk := 1;
  Directory.LogoutAll := Round((LocalToUtc(T) - 25569) * 86400) + 60;
  Advance(120);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('trust off on the other server: the password here too, every time', Id.Slots[1].Locked and ById(AnnaId)^.NoTrustedDevices);
  Cmd(1, '/login Password8');
  RunJobs;
  Id.Leave(1);
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('... also after a login', Id.Slots[1].Locked);
  Id.Leave(1);
  Directory.LogoutAsk := 2;
  Id.Join(1, 'Anna', '', 'HW-AN', '70.1.1.1', True);
  Advance(4);
  Check('trust on again there: here too, from the next login on', not ById(AnnaId)^.NoTrustedDevices);
  Id.Leave(1);

  Id.Free;
  DB.Free;
  Cfg.LoginGraceSeconds := 60;
end;

{ 7.27.0: a quiet word about a password and the Steam version now and then, and "login <password>" without its slash }
procedure TestHints;
const
  PASS_HINT = 'Your account has no password. Protect your stats: /register';
  STEAM_HINT = 'Soldat is free on Steam too';
var
  k, n: LongInt;
begin
  Cfg.WelcomeEnabled := True;
  Cfg.MySQLEnabled := True;
  Cfg.MySQLWebsiteTables := True;
  Cfg.WebsiteUrl := 'https://stats.example.org/';
  Cfg.TrustedDevicesEnabled := True;
  Cfg.PasswordWithoutEmailDays := 0;
  Fresh;
  Id.Join(1, 'Ola', '', 'HW-H1', '80.1.1.1', True);
  Advance(4);
  Advance(60);
  Check('the welcome has said it: nothing more at the join', Host.Messages.Count = 0);
  Advance(30 * 60);
  Check('half an hour later: the password', (Heard(1, PASS_HINT) = 1) and (Heard(1, STEAM_HINT) = 0));
  Advance(30 * 60);
  Check('... then the Steam version', (Heard(1, PASS_HINT) = 1) and (Heard(1, STEAM_HINT) = 1));
  for k := 1 to 60 do
    Advance(60);
  Check('... one of the two every half an hour', (Heard(1, PASS_HINT) = 2) and (Heard(1, STEAM_HINT) = 2));
  Cfg.AccountHintMinutes := 0;
  Advance(30 * 60);
  k := Host.Messages.Count;
  Advance(30 * 60);
  Advance(30 * 60);
  Check('AccountHintMinutes = 0: no more of it', Host.Messages.Count = k);
  Cfg.AccountHintMinutes := 30;
  Fought(Id.Slots[1].ProfileId, 5);

  { with a password: on every tenth visit }
  Cmd(1, '/register Password8 Password8');
  RunJobs;
  Id.Leave(1);
  Host.Messages.Clear;
  n := 0;
  for k := 2 to 21 do
  begin
    Advance(3600);
    if k mod 5 = 1 then
    begin
      { a lost connection is no visit }
      Id.Join(1, 'Ola', '', 'HW-H1', '80.1.1.1', True);
      Advance(4);
      Id.Leave(1);
      Advance(20);
    end;
    Id.Join(1, 'Ola', '', 'HW-H1', '80.1.1.1', True);
    Advance(4);
    Advance(45);
    Advance(3600);
    if Heard(1, STEAM_HINT) > n then
    begin
      Inc(n);
      Check('with a password: visit ' + IntToStr(k), Visits(Id.Slots[1].ProfileId) mod 10 = 0);
    end;
    Id.Leave(1);
  end;
  Check('... on every tenth visit, with the page that moves the statistics', (n = 2) and (Heard(1, STEAM_HINT) = 2) and
    (Heard(1, 'https://stats.example.org/?p=account') = 2) and (Heard(1, PASS_HINT) = 0));

  { with Steam on a computer that has an account without it }
  Host.Messages.Clear;
  for k := 1 to 8 do
  begin
    { every other time a lost connection }
    if Odd(k) then
      Advance(3600);
    Id.Join(2, 'OlaSteam', '', 'HW-H1', '80.1.1.1', True);
    Id.SteamNamed(2, 'S950');
    Id.SteamAuth(2, 'S950');
    Advance(45);
    Fought(Id.Slots[2].ProfileId, 1);
    Id.Leave(2);
  end;
  Check('with Steam: the older account is named twice, with the way to move it', (Heard(2, 'also has an account without Steam: Ola') = 2) and
    (Heard(2, 'type /setemail there once, in the game without Steam') = 2) and (Heard(2, PASS_HINT) = 0) and (Heard(2, STEAM_HINT) = 0));
  Host.Messages.Clear;
  Id.Join(3, 'Pia', '', 'HW-H3', '81.1.1.1', True);
  Id.SteamNamed(3, 'S951');
  Id.SteamAuth(3, 'S951');
  Advance(45);
  Advance(3600);
  Check('with Steam and nothing to move: not a word', Host.Messages.Count = 0);
  Id.Leave(3);
  Id.Join(3, 'Pia', '', 'HW-H3', '81.1.1.1', True);
  Id.SteamNamed(3, 'S951');
  Advance(4);
  Host.Messages.Clear;
  Advance(3600);
  Check('Steam is silent: not a word either', Host.Messages.Count = 0);
  Id.Leave(3);

  { the password in the public chat }
  Id.Join(4, 'Tom', '', 'HW-H4', '82.1.1.1', True);
  Advance(4);
  Host.Messages.Clear;
  Check('"login secret12" without its slash', Id.PasswordInChat(4, 'login secret12') and Said(4, 'Everybody on the server could read that') and
    Said(4, '/changepass'));
  Check('... a wrong slash, a space after it, big letters', Id.PasswordInChat(4, '\Login secret12') and Id.PasswordInChat(4, '/ login secret12') and
    Id.PasswordInChat(4, '.register secret12 secret12') and Id.PasswordInChat(4, 'changepass old12345 new12345 new12345'));
  Host.Messages.Clear;
  Check('talk is talk', not Id.PasswordInChat(4, 'login') and not Id.PasswordInChat(4, 'login does not work') and
    not Id.PasswordInChat(4, 'login please') and not Id.PasswordInChat(4, 'login now') and not Id.PasswordInChat(4, 'register your account') and
    not Id.PasswordInChat(4, 'nice shot') and not Id.PasswordInChat(4, '') and (Host.Messages.Count = 0));
  Id.Leave(4);

  Id.Free;
  DB.Free;
  Host.Sqls.Clear;
  Cfg.MySQLEnabled := False;
  Cfg.WebsiteUrl := '';
  Cfg.PasswordWithoutEmailDays := 30;
end;

var
  AliceId, AliceSteamId, BobId, DaveId, GhostId, EveId, FinnId, Live, k, ClimbPlace: LongInt;
  Code, Hash0: AnsiString;
  WR: TServiceResult;
begin
  SetConfigDefaults(Cfg);
  Cfg.PasswordIterations := 500;
  Cfg.MailEnabled := True;
  Cfg.MailFrom := 'noreply@example.com';
  Check('who has not logged in is a spectator at once', (Cfg.UnauthenticatedAction = 'spectator') and (Cfg.LoginGraceSeconds = 0) and
    (Cfg.NewComputerDays = 7) and Cfg.AccountReports and (Cfg.AccountPlacesDays = 365));
  Cfg.LoginGraceSeconds := 60;
  Svc := TServiceThread.Create;
  DB := TStatsDB.Create;
  Host := TTestHost.Create;
  Id := TIdentityManager.Create(DB, @Cfg, Host);
  T := EncodeDate(2026, 9, 15) + EncodeTime(12, 0, 0, 0);
  DB.SetNow(T);

  Check('steam id formats', (NormalizeSteam('S123') = 'S123') and (NormalizeSteam('123') = 'S123') and
    (NormalizeSteam('[U:1:123]') = 'S123') and (NormalizeSteam('76561197960265851') = 'S123') and
    (NormalizeSteam('0') = '') and (NormalizeSteam('abc') = '') and (NormalizeSteam('S0') = ''));
  Check('ip ranges', (IpPrefix('1.2.3.4') = '1.2.3') and (IpPrefix('2001:db8:1:2:3::1') = '2001:db8:1:2'));
  TestPausedAccount;

  { no SteamID at the join: no account and no statistics until Steam answers }
  Id.Join(1, 'Alice', '', 'HW-A', '1.2.3.4', True);
  Check('waiting for Steam: no account yet', Id.IsPending(1) and (Id.Slots[1].ProfileId = 0) and
    (Id.StatsIndex(1) = -1) and (DB.LiveProfiles = 0));
  Advance(9);
  AliceId := Id.Slots[1].ProfileId;
  Check('no Steam answer: the account of the computer', not Id.IsPending(1) and (AliceId > 0) and
    (Id.StatsIndex(1) >= 0) and (Prof(1)^.ActiveHWID = 'HW-A') and (Prof(1)^.ActiveSteam = ''));
  Prof(1)^.Kills := 5;
  Prof(1)^.TimePlayed := 120;
  Id.Leave(1);

  { Steam refuses the session: the computer account at once }
  Id.Join(2, 'Alice2', '', 'HW-A', '1.2.3.4', True);
  Id.SteamAuthFailed(2);
  Check('failed Steam check: computer account at once', (Id.Slots[2].ProfileId = AliceId) and not Id.IsPending(2));
  Check('names are free, the history grows', (Prof(2)^.ActiveName = 'Alice2') and (Length(Prof(2)^.OtherNames) = 2));
  Id.Leave(2);

  { Steam confirms within the wait: a Steam account, separate from the computer account }
  Live := DB.LiveProfiles;
  Id.Join(3, 'Alice', '', 'HW-A', '1.2.3.4', True);
  Advance(1);
  Id.SteamAuth(3, '76561197960266283');
  AliceSteamId := Id.Slots[3].ProfileId;
  Check('Steam account, never merged with the computer account', (AliceSteamId <> AliceId) and
    (Prof(3)^.ActiveSteam = 'S555') and (Prof(3)^.Kills = 0) and (ById(AliceId)^.Kills = 5) and
    (DB.LiveProfiles = Live + 1));
  Prof(3)^.Kills := 1;
  Id.Leave(3);

  Id.Join(4, 'Whoever', 'S555', 'HW-OTHER', '9.9.9.9', True);
  Check('Steam account follows the SteamID on any computer and under any name',
    (Id.Slots[4].ProfileId = AliceSteamId) and not Id.IsPending(4) and (Prof(4)^.ActiveName = 'Whoever'));
  Id.Leave(4);

  Id.Join(5, 'Alice', '', 'HW-A', '1.2.3.4', True);
  Advance(9);
  Check('the same computer without Steam: the computer account, not the Steam one', Id.Slots[5].ProfileId = AliceId);
  Id.Leave(5);

  { the same name on another computer: another account }
  Id.Join(6, 'Alice', '', 'HW-B', '5.6.7.8', True);
  Advance(9);
  BobId := Id.Slots[6].ProfileId;
  Check('names do not pick accounts', (BobId > 0) and (BobId <> AliceId) and (BobId <> AliceSteamId));
  Prof(6)^.Kills := 7;
  Prof(6)^.TimePlayed := 300;

  { a second game on the same computer }
  Host.Messages.Clear;
  Id.Join(7, 'Twin', '', 'HW-B', '5.6.7.8', True);
  Advance(9);
  Check('a computer account is not shared by two sessions', (Id.Slots[7].ProfileId = 0) and
    (Id.StatsIndex(7) = -1) and Said(7, 'already playing'));
  Id.Leave(7);
  Id.Leave(6);

  { Steam answers after the wait: the player moves to the Steam account }
  Id.Join(8, 'Dave', 'S888', 'HW-X', '4.4.4.4', True);
  DaveId := Id.Slots[8].ProfileId;
  Prof(8)^.Kills := 10;
  Prof(8)^.TimePlayed := 500;
  Id.Leave(8);
  Id.Join(9, 'Dave', '', 'HW-D', '4.4.4.5', True);
  Advance(9);
  GhostId := Id.Slots[9].ProfileId;
  Check('late Steam: the computer account first', (GhostId > 0) and (GhostId <> DaveId));
  Id.SteamAuth(9, 'S888');
  Check('late Steam: moved to the Steam account, the unused computer account removed',
    (Id.Slots[9].ProfileId = DaveId) and (ById(GhostId) = nil) and (Prof(9)^.Kills = 10));
  Host.Messages.Clear;
  Cmd(9, '/register secretpw1 secretpw1');
  Check('Steam players need no password', (Length(Host.Jobs) = 0) and Said(9, 'Steam'));
  Id.Leave(9);

  { climbed while Steam was late, no finish yet: one account, the one of Steam, with the attempts and one more visit }
  Advance(3600);
  k := Visits(DaveId);
  Id.Join(9, 'Dave', '', 'HW-D', '4.4.4.5', True);
  Advance(9);
  GhostId := Id.Slots[9].ProfileId;
  Climbed(GhostId, 3, 40);
  Live := DB.LiveProfiles;
  Id.SteamAuth(9, 'S888');
  Check('late Steam after three attempts: one account, with the attempts', (GhostId <> DaveId) and
    (Id.Slots[9].ProfileId = DaveId) and (ById(GhostId) = nil) and (DB.LiveProfiles = Live - 1) and
    (Prof(9)^.ClimbAttempts = 3) and (Prof(9)^.ClimbSeconds = 40) and (Prof(9)^.Kills = 10) and
    (Prof(9)^.Points = Cfg.StartingPoints) and (Visits(DaveId) = k + 1));
  k := DB.Climb.Find(DaveId, 0, 'climb_test');
  Check('and with the attempts on the map', (k >= 0) and (DB.Climb[k]^.Attempts = 3) and
    (DB.Climb.Find(GhostId, 0, 'climb_test') < 0));
  Id.Leave(9);
  { the same with a SteamID that is new here }
  Id.Join(9, 'Dora', '', 'HW-D2', '4.4.4.6', True);
  Advance(9);
  GhostId := Id.Slots[9].ProfileId;
  Climbed(GhostId, 2, 90);
  Id.SteamAuth(9, 'S889');
  k := Id.Slots[9].ProfileId;
  Check('late Steam, a new SteamID: the attempts on its account, one visit', (k <> GhostId) and (ById(GhostId) = nil) and
    (Prof(9)^.ActiveSteam = 'S889') and (Prof(9)^.ClimbAttempts = 2) and (Prof(9)^.ClimbSeconds = 90) and (Visits(k) = 1));
  Id.Leave(9);
  Check('and the account stays when the player leaves', (ById(k) <> nil) and (ById(k)^.ClimbAttempts = 2));
  { a fight or a climb time: both accounts stay }
  Id.Join(9, 'Dave', '', 'HW-D3', '4.4.4.7', True);
  Advance(9);
  GhostId := Id.Slots[9].ProfileId;
  Climbed(GhostId, 1, 10);
  Prof(9)^.Deaths := 1;
  Id.SteamAuth(9, 'S888');
  Check('late Steam after a fight: everything goes to the Steam account', (Id.Slots[9].ProfileId = DaveId) and (ById(GhostId) = nil) and
    (Prof(9)^.ClimbAttempts = 4) and (Prof(9)^.Deaths = 1) and (Host.Joined = IntToStr(GhostId) + '>' + IntToStr(DaveId)) and
    Said(9, 'is on your Steam account now'));
  Id.Leave(9);
  Id.Join(9, 'Dave', '', 'HW-D4', '4.4.4.8', True);
  Advance(9);
  GhostId := Id.Slots[9].ProfileId;
  Climbed(GhostId, 1, 30);
  k := DB.Climb.Find(GhostId, 0, 'climb_test');
  DB.Climb[k]^.Finishes := 1;
  DB.Climb[k]^.BestTicks := 1500;
  Id.SteamAuth(9, 'S888');
  k := DB.Climb.Find(DaveId, 0, 'climb_test');
  Check('late Steam after a finish: the time too', (Id.Slots[9].ProfileId = DaveId) and (ById(GhostId) = nil) and
    not DB.Climb.HasAccount(GhostId) and DB.Climb.HasAccount(DaveId) and (k >= 0) and (DB.Climb[k]^.BestTicks = 1500));
  Id.Leave(9);

  { a password for a computer account }
  Id.Join(10, 'Bob', '', 'HW-B', '5.6.7.8', True);
  Advance(9);
  Check('back on the computer account', Id.Slots[10].ProfileId = BobId);
  Host.Messages.Clear;
  Cmd(10, '/register secretpw1 secretpw1');
  RunJobs;
  Check('register', (ById(BobId)^.PassHash <> '') and (Length(ById(BobId)^.TrustedDevices) = 1) and Said(10, 'Registered'));
  Advance(3);
  Cmd(10, '/register secretpw1 secretpw1');
  Check('register twice refused', Said(10, 'Already registered'));
  Id.Leave(10);

  { the same HWID from another network (for example a copied HWID): locked until /login }
  Host.Messages.Clear;
  Id.Join(11, 'Mallory', '', 'HW-B', '7.7.7.7', True);
  Advance(9);
  Check('registered computer account locked on another network', (Id.Slots[11].ProfileId = BobId) and
    Id.Slots[11].Locked and (Id.StatsIndex(11) = -1));
  Check('login reminder', Said(11, 'has a password') and Said(11, '/login <password>'));
  Cmd(11, '/login wrongpass');
  RunJobs;
  Check('wrong password counted', (ById(BobId)^.LoginFailCount = 1) and Said(11, '(1/5)'));
  Advance(61);
  Check('grace action applied', Host.Spectated = 1);
  Id.Leave(11);

  { the owner on a computer the account knows from before: an own account there, and /login moves the session }
  Id.Join(12, 'Bob', '', 'HW-NEW', '5.6.7.8', True);
  Advance(9);
  GhostId := Id.Slots[12].ProfileId;
  Check('a new computer gets its own account', (GhostId > 0) and (GhostId <> BobId) and not Id.Slots[12].Locked);
  Prof(12)^.Kills := 3;
  Advance(3);
  Knows(BobId, 'HW-NEW');
  Cmd(12, '/login secretpw1');
  RunJobs;
  Check('login from a computer of the account', (Id.Slots[12].ProfileId = BobId) and not Id.Slots[12].Locked and
    (ById(GhostId) = nil) and (ById(BobId)^.Kills = 10) and (Trusted(BobId) = 2));
  Id.Leave(12);

  Id.Join(13, 'Bob', '', 'HW-NEW', '5.6.7.9', True);
  Advance(9);
  Check('a trusted computer finds the account without a login', (Id.Slots[13].ProfileId = BobId) and
    not Id.Slots[13].Locked);
  Id.Leave(13);

  Id.Join(14, 'Bob', '', 'HW-B', '5.6.7.8', True);
  Advance(9);
  Check('the first computer still works', (Id.Slots[14].ProfileId = BobId) and not Id.Slots[14].Locked);
  SetLength(Host.Jobs, 0);
  Host.Messages.Clear;
  Cmd(14, '!login secretpw1', True);
  Check('password in public chat refused', (Length(Host.Jobs) = 0) and Said(14, 'Never type passwords'));
  Id.Leave(14);

  { lock after failures, password change, e-mail }
  Host.Messages.Clear;
  Id.Join(15, 'Bob', '', 'HW-B', '8.8.8.8', True);
  Advance(9);
  Check('locked again from another network', Id.Slots[15].Locked);
  for k := 1 to 5 do
  begin
    Advance(3);
    Cmd(15, '/login bad' + IntToStr(k) + 'xx');
    RunJobs;
  end;
  Check('this computer locked after 5 failures, not the account',
    (ById(BobId)^.LoginLockUntil < LocalToUtc(T)) and Said(15, 'locked'));
  Advance(3);
  Cmd(15, '/login secretpw1');
  Check('locked account refuses even the right password', (Length(Host.Jobs) = 0) and Said(15, 'Too many failed'));
  Advance(16 * 60);
  Cmd(15, '/login secretpw1');
  RunJobs;
  Check('login after the lock expires', not Id.Slots[15].Locked);

  Advance(3);
  Hash0 := ById(BobId)^.PassHash;
  Cmd(15, '/changepass wrongold newpass22 newpass22');
  RunJobs;
  Check('change password needs the old one', (ById(BobId)^.PassHash = Hash0) and Said(15, 'current password is wrong'));
  Advance(3);
  Cmd(15, '/changepass secretpw1 newpass22 newpass22');
  RunJobs;
  Check('password changed, other computers dropped', (ById(BobId)^.PassHash <> Hash0) and (Trusted(BobId) = 1));

  Advance(3);
  Host.Messages.Clear;
  Cmd(15, '!setemail bob@example.com', True);
  Cmd(15, '!verifyemail PRIVATE123', True);
  Cmd(15, '!forgotpass Bob', True);
  Check('recovery in public chat is refused before queueing or changing an address',
    (Length(Host.Jobs) = 0) and (ById(BobId)^.EmailPending = '') and Said(15, '/setemail') and
    Said(15, '/verifyemail') and Said(15, '/forgotpass') and not Said(15, 'PRIVATE123') and not Said(15, '@'));
  Cmd(15, '/setemail bob@example.com');
  Check('queued mail is not reported as accepted', Said(15, 'e-mail queued') and not Said(15, 'Mail service accepted'));
  RunJobs;
  Check('the private verification instructions follow the transport result', Said(15, 'accepted the verification e-mail'));
  Code := ExtractCode(Host.LastMail);
  Check('verification mail with a code', (Length(Code) = 12) and (ById(BobId)^.EmailPending = 'bob@example.com'));
  { 7.7.0: the website writes the e-mail from its kind and values }
  Check('the verification e-mail carries its kind and values for the website',
    (Host.MailLog.Count > 0) and (Host.MailLog[Host.MailLog.Count - 1] = 'verify|bob@example.com|{"account":' + IntToStr(BobId) +
    ',"server":"Soldat server","code":"' + Code + '","minutes":15}'));
  Cmd(15, '/verifyemail WRONG123');
  Check('wrong code rejected', not ById(BobId)^.EmailVerified and Said(15, 'Wrong code'));
  Cmd(15, '/verifyemail ' + LowerCase(Code));
  Check('e-mail verified', ById(BobId)^.EmailVerified and (ById(BobId)^.Email = 'bob@example.com'));
  Id.Leave(15);

  { password reset from yet another computer }
  Host.Messages.Clear;
  Id.Join(16, 'Bob', '', 'HW-R', '3.3.3.3', True);
  Advance(9);
  Cmd(16, '/forgotpass bob@example.com');
  Check('mail interval respected', (Length(Host.Jobs) = 0) and Said(16, 'a code is on its way'));
  Advance(11 * 60);
  Cmd(16, '/forgotpass bob@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Check('reset mail sent without a word that the address has an account', (Length(Code) = 12) and
    not Said(16, 'accepted the password reset e-mail') and not Said(16, '@example.com'));
  Advance(3);
  Cmd(16, '/resetpass ' + Code + ' resetpw99 resetpw99');
  RunJobs;
  Check('reset logs the player in on this computer', (Id.Slots[16].ProfileId = BobId) and not Id.Slots[16].Locked and
    (ById(BobId)^.ResetCodeHash = '') and Said(16, 'has been reset'));
  Advance(3);
  Hash0 := ById(BobId)^.PassHash;
  Cmd(16, '/resetpass ' + Code + ' again777 again777');
  Check('reset code works once', (Length(Host.Jobs) = 0) and (ById(BobId)^.PassHash = Hash0) and Said(16, '/forgotpass'));
  { 7.7.0: the verified address hears of the reset, with the network it came from }
  Check('the reset is told to the verified address', Host.MailLog.IndexOf('pass_reset|bob@example.com|{"account":' + IntToStr(BobId) +
    ',"server":"Soldat server","net":"3.3.3.*","new":""}') >= 0);
  { a new address: the old one hears that it no longer recovers the account (the e-mail of the day it takes and
    the address are given back below, for the tests after this one) }
  Advance(11 * 60);
  k := ById(BobId)^.MailSentToday;
  Host.MailLog.Clear;
  Cmd(16, '/setemail bob.new@example.org');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(3);
  Cmd(16, '/verifyemail ' + Code);
  RunJobs;
  Check('a new address: the old one is told, the new one only hidden', (ById(BobId)^.Email = 'bob.new@example.org') and
    (Host.MailLog.Count = 2) and (Copy(Host.MailLog[1], 1, Length('mail_changed|bob@example.com|')) = 'mail_changed|bob@example.com|') and
    (Pos('bob.new@example.org', Host.MailLog[1]) = 0) and (Pos('"new":"', Host.MailLog[1]) > 0));
  { [Mail] SecurityNotices = 0: no notice }
  Cfg.MailSecurityNotices := False;
  Host.MailLog.Clear;
  Advance(3);
  Hash0 := ById(BobId)^.PassHash;
  Cmd(16, '/changepass resetpw99 notice777 notice777');
  RunJobs;
  Check('SecurityNotices = 0: a changed password sends nothing', (ById(BobId)^.PassHash <> Hash0) and (Host.MailLog.Count = 0));
  Cfg.MailSecurityNotices := True;
  Advance(3);
  Cmd(16, '/changepass notice777 resetpw99 resetpw99');
  RunJobs;
  Check('a changed password is told to the verified address', (Host.MailLog.Count = 1) and
    (Copy(Host.MailLog[0], 1, Length('pass_changed|bob.new@example.org|')) = 'pass_changed|bob.new@example.org|'));
  ById(BobId)^.MailSentToday := k;
  ById(BobId)^.Email := 'bob@example.com';
  Id.Leave(16);

  { the owner can ask for the password on every computer }
  Host.Messages.Clear;
  Id.Join(24, 'Bob', '', 'HW-R', '3.3.3.3', True);
  Advance(9);
  Check('a trusted computer needs no password', not Id.Slots[24].Locked);
  Cmd(24, '/account trust off');
  Check('trusting off clears the list',
    ById(BobId)^.NoTrustedDevices and (Trusted(BobId) = 0) and Said(24, 'every computer'));
  Id.Leave(24);
  Id.Join(25, 'Bob', '', 'HW-R', '3.3.3.3', True);
  Advance(9);
  Check('the same computer now asks for the password', Id.Slots[25].Locked);
  Cmd(25, '/login resetpw99');
  RunJobs;
  Check('login still works with trusting off',
    not Id.Slots[25].Locked and (Trusted(BobId) = 0));
  Cmd(25, '/account trust on');
  Check('trusting on again remembers this computer',
    not ById(BobId)^.NoTrustedDevices and (Trusted(BobId) = 1));
  Cfg.AllowTrustChoice := False;
  Cmd(25, '/account trust off');
  Check('the server can forbid the choice',
    not ById(BobId)^.NoTrustedDevices and Said(25, 'server admin'));
  Cfg.AllowTrustChoice := True;
  Id.Leave(25);

  { /removemypass: off by default, then the password really goes away }
  Host.Messages.Clear;
  Id.Join(22, 'Bob', '', 'HW-R', '3.3.3.3', True);
  Advance(9);
  Cmd(22, '/login resetpw99');
  RunJobs;
  Check('logged in for the password removal',
    (Id.Slots[22].ProfileId = BobId) and not Id.Slots[22].Locked);
  Advance(3);
  Cmd(22, '/removemypass resetpw99');
  Check('removing the password is refused while the setting is off',
    (Length(Host.Jobs) = 0) and (ById(BobId)^.PassHash <> '') and Said(22, 'cannot be removed'));
  Cfg.AllowPasswordRemoval := True;
  Advance(3);
  Cmd(22, '/removemypass wrongpass1');
  RunJobs;
  Check('a wrong password keeps the account protected',
    (ById(BobId)^.PassHash <> '') and Said(22, 'password is wrong'));
  Advance(3);
  Cmd(22, '/removemypass resetpw99');
  RunJobs;
  Check('the password is gone and nothing is trusted any more',
    (ById(BobId)^.PassHash = '') and (ById(BobId)^.PassSalt = '') and
    (Length(ById(BobId)^.TrustedDevices) = 0) and Said(22, 'Password removed'));
  Id.Leave(22);
  Host.Messages.Clear;
  Id.Join(23, 'Bob', '', 'HW-R', '9.9.9.9', True);
  Advance(9);
  Check('the account is open again after the removal', not Id.Slots[23].Locked and (Id.StatsIndex(23) >= 0));
  { put the password back, the checks below expect a registered account }
  Advance(3);
  Cmd(23, '/register resetpw99 resetpw99');
  RunJobs;
  Check('the account can be protected again', ById(BobId)^.PassHash <> '');
  Id.Leave(23);
  Cfg.AllowPasswordRemoval := False;

  { two sessions log in to one account at the same moment: the password is checked on another
    thread, so both requests pass the first check; only one of them gets the account }
  Host.Messages.Clear;
  Id.Join(26, 'Bob', '', 'HW-R', '6.1.1.1', True);
  Advance(9);
  Id.Join(27, 'Bob2', '', 'HW-Q', '6.2.2.2', True);
  Advance(9);
  Check('one session locked on the account, one on its own', Id.Slots[26].Locked and
    (Id.Slots[26].ProfileId = BobId) and not Id.Slots[27].Locked and (Id.Slots[27].ProfileId <> BobId));
  Knows(BobId, 'HW-Q');
  { failed logins far apart do not add up to a lock }
  for k := 1 to 4 do
  begin
    Advance(3);
    Cmd(27, Format('/login wrong%dxx', [k]));
    RunJobs;
  end;
  Advance(20 * 60);
  Cmd(27, '/login wrong5xx');
  RunJobs;
  Check('failures older than the lock time do not count', (ById(BobId)^.LoginFailCount = 1) and
    (ById(BobId)^.LoginLockUntil < LocalToUtc(T)));
  Advance(3);
  Cmd(26, '/login resetpw99');
  Cmd(27, '/login resetpw99');
  RunJobs;
  Check('only one of two logins at once gets the account', not Id.Slots[26].Locked and
    (Id.Slots[26].ProfileId = BobId) and (Id.Slots[27].ProfileId <> BobId) and Said(27, 'already playing'));
  Id.Leave(27);

  { the service queue refuses the mail: nothing is claimed and nothing counts }
  Advance(11 * 60);
  Host.Messages.Clear;
  k := ById(BobId)^.MailSentToday;
  Host.RefuseJobs := True;
  Cmd(26, '/setemail other@example.com');
  Host.RefuseJobs := False;
  Check('a refused mail is not reported as sent', Said(26, 'busy') and not Said(26, 'Code sent') and
    (ById(BobId)^.EmailPending = '') and (ById(BobId)^.MailSentToday = k));
  Advance(3);
  Host.Messages.Clear;
  Cmd(26, '/setemail retry@example.com');
  RunJobs(False);
  Check('worker refusal reports failure without a success notice',
    Said(26, 'Sending the e-mail failed') and not Said(26, 'Mail service accepted'));
  { A failed delivery still consumes the daily mail allowance. }
  Advance(86400);
  Cmd(26, '/setemail retry@example.com');
  Check('another verification is waiting before slot reuse', Length(Host.Jobs) = 1);
  Id.Leave(26);
  Id.Join(26, 'New arrival', '', 'HW-NEW-MAIL', '', True);
  Host.Messages.Clear;
  RunJobs;
  Check('a late result cannot reach the next player in the same slot', not Said(26, 'Mail service accepted'));
  Id.Leave(26);

  Id.Join(17, 'Bot', '', '', '', False);
  Check('bots get no account', (Id.ProfileIndex(17) = -1) and (Id.StatsIndex(17) = -1));
  Id.Leave(17);

  Host.Messages.Clear;
  Id.Join(18, 'NoId', '', '', '2.2.2.2', True);
  Advance(9);
  Check('no HWID and no Steam: statistics off', (Id.Slots[18].ProfileId = 0) and Said(18, 'no computer ID'));
  Id.Leave(18);

  Host.Messages.Clear;
  Id.Join(19, 'Carol', '', 'HW-C', '1.2.3.4', True);
  Advance(9);
  Cmd(19, '/register 123456 123456');
  Cmd(19, '/register abc abc');
  Cmd(19, '/register goodpass1 goodpass2');
  Check('password rules', Said(19, 'too easy') and Said(19, 'must have') and Said(19, 'do not match') and
    (Length(Host.Jobs) = 0));
  Id.Leave(19);

  Id.Join(20, 'Bob', '', 'HW-R', '6.6.6.6', True);
  Advance(9);
  Check('locked before unregister', Id.Slots[20].Locked);
  Id.AdminUnregister(DB.IndexOfId(BobId));
  Check('unregister unlocks sessions', not Id.Slots[20].Locked and (ById(BobId)^.PassHash = '') and
    not ById(BobId)^.EmailVerified);
  Id.Leave(20);

  Live := DB.LiveProfiles;
  Id.Join(21, 'Visitor', '', 'HW-V', '1.1.1.1', True);
  Advance(9);
  Id.Leave(21);
  Check('an empty short visit leaves no account', DB.LiveProfiles = Live);

  { a climb server counts no kills and no TimePlayed: a new account with attempts stays when the player leaves, and
    he comes back to it }
  Live := DB.LiveProfiles;
  Id.Join(21, 'Beginner', '', 'HW-BG', '1.1.1.3', True);
  Advance(9);
  k := Id.Slots[21].ProfileId;
  Climbed(k, 8, 50);
  Id.Leave(21);
  Check('eight attempts without a finish: the account stays', (DB.LiveProfiles = Live + 1) and (ById(k) <> nil));
  Id.Join(21, 'Beginner', '', 'HW-BG', '1.1.1.3', True);
  Advance(9);
  Check('and the player comes back to it and its attempts', (Id.Slots[21].ProfileId = k) and (Prof(21)^.ClimbAttempts = 8) and
    (DB.LiveProfiles = Live + 1));
  Id.Leave(21);
  Id.Join(21, 'Walker', '', 'HW-WK', '1.1.1.4', True);
  Advance(9);
  k := Id.Slots[21].ProfileId;
  Climbed(k, 0, 61);
  Id.Leave(21);
  Check('a minute on the map without an attempt: the account stays', (ById(k) <> nil) and (DB.LiveProfiles = Live + 2));
  Id.Join(21, 'Passer-by', '', 'HW-PB', '1.1.1.5', True);
  Advance(9);
  k := Id.Slots[21].ProfileId;
  Climbed(k, 0, 40);
  Id.Leave(21);
  Check('a short look without an attempt leaves no account', (ById(k) = nil) and (DB.LiveProfiles = Live + 2));

  { a finish keeps the account and its time }
  Live := DB.LiveProfiles;
  Id.Join(21, 'Climber', '', 'HW-CL', '1.1.1.2', True);
  Advance(9);
  k := Id.Slots[21].ProfileId;
  ClimbPlace := DB.Climb.Obtain(k, 0, 'climb_test');
  DB.Climb[ClimbPlace]^.Finishes := 1;
  DB.Climb[ClimbPlace]^.BestTicks := 1439;
  DB.Climb.Touch(ClimbPlace, True);
  Id.Leave(21);
  Check('a short visit that finished a climb map keeps its account and time', (DB.LiveProfiles = Live + 1) and
    (ById(k) <> nil) and (DB.Climb.Find(k, 0, 'climb_test') >= 0) and DB.Climb.HasAccount(k));

  { the rounds of the password hash change in the settings: /changepass checks the old password
    with the account's rounds, hashes the new one with the new rounds and stores those }
  Id.Join(28, 'Eve', '', 'HW-E', '7.1.1.1', True);
  Advance(9);
  EveId := Id.Slots[28].ProfileId;
  Cmd(28, '/register evepass1 evepass1');
  RunJobs;
  Check('register stores the rounds of its hash', (EveId > 0) and (ById(EveId)^.PassIter = 500));
  Cfg.PasswordIterations := 700;
  Advance(3);
  Host.Messages.Clear;
  Cmd(28, '/changepass evepass1 evepass22 evepass22');
  RunJobs;
  Check('the password changed with other rounds in the settings', Said(28, 'Password changed') and
    (ById(EveId)^.PassIter = 700));
  Id.Leave(28);
  Id.Join(29, 'Eve', '', 'HW-E2', '7.2.2.2', True);
  Advance(9);
  Host.Messages.Clear;
  Knows(EveId, 'HW-E2');
  Cmd(29, '/login evepass22');
  RunJobs;
  Check('the new password logs in after the rounds changed', (Id.Slots[29].ProfileId = EveId) and
    not Id.Slots[29].Locked and Said(29, 'Logged in'));
  Id.Leave(29);

  { settings reloaded while a hash is made: the account keeps the rounds its hash was made with }
  Id.Join(30, 'Finn', '', 'HW-F', '7.3.3.3', True);
  Advance(9);
  FinnId := Id.Slots[30].ProfileId;
  Cfg.PasswordIterations := 600;
  Cmd(30, '/register finnpass1 finnpass1');
  Cfg.PasswordIterations := 800;
  RunJobs;
  Check('register keeps the rounds its hash was made with', (FinnId > 0) and (ById(FinnId)^.PassIter = 600));
  Id.Leave(30);
  Id.Join(30, 'Finn', '', 'HW-F2', '7.3.3.9', True);
  Advance(9);
  Knows(FinnId, 'HW-F2');
  Cmd(30, '/login finnpass1');
  RunJobs;
  Check('and its password logs in', (Id.Slots[30].ProfileId = FinnId) and not Id.Slots[30].Locked);
  Id.Leave(30);

  { without trusted computers the registration promises no days without a password }
  Cfg.TrustedDevicesEnabled := False;
  Id.Join(31, 'Gil', '', 'HW-G', '7.4.4.4', True);
  Advance(9);
  Host.Messages.Clear;
  Cmd(31, '/register gilpass1 gilpass1');
  RunJobs;
  Check('register without trusted computers says the password is needed every time', Said(31, 'Registered') and
    not Said(31, 'stays logged in') and Said(31, 'every time'));
  Id.Leave(31);
  Cfg.TrustedDevicesEnabled := True;

  { the service thread answers the webhooks too: one that did not arrive reaches the console }
  Host.Messages.Clear;
  WR.Kind := svHttpPost;
  WR.Tag := 0;
  WR.Slot := 0;
  WR.ProfileId := 0;
  WR.Op := 0;
  WR.Ok := False;
  WR.Hash := '';
  WR.Hash2 := '';
  WR.Message := 'curl: (22) The requested URL returned error: 404';
  WR.ElapsedMs := 0;
  Id.HandleServiceResult(WR);
  Check('a webhook that did not arrive is written to the console', Said(0, 'webhook not delivered') and
    Said(0, 'error: 404'));

  { 7.7.0 review: the security notices have limits of their own - five a day for one account, the next ones only in
    audit.log - and they leave the e-mails of the codes alone (a new day and a new account, after everything else) }
  Advance(2 * 86400);
  Id.Join(32, 'Hana', '', 'HW-H', '7.5.5.5', True);
  Advance(9);
  Cmd(32, '/register hanapass1 hanapass1');
  RunJobs;
  Prof(32)^.Email := 'hana@example.com';
  Prof(32)^.EmailVerified := True;
  Host.MailLog.Clear;
  Host.Audits.Clear;
  Cfg.MailMaxPerDayServer := 3;
  for k := 1 to 7 do
  begin
    Advance(3);
    if Odd(k) then
      Cmd(32, '/changepass hanapass1 hanapass2 hanapass2')
    else
      Cmd(32, '/changepass hanapass2 hanapass1 hanapass1');
    RunJobs;
  end;
  { the server's limit of notices (3 here) stops them before the account's five }
  Check('the notices stop at the limit of the server, said once in audit.log', (Host.MailLog.Count = 3) and
    (AuditsWith('security notices today') = 1) and (AuditsWith('MaxPerDayServer') = 1));
  Cfg.MailMaxPerDayServer := 50;
  for k := 8 to 11 do
  begin
    Advance(3);
    if Odd(k) then
      Cmd(32, '/changepass hanapass1 hanapass2 hanapass2')
    else
      Cmd(32, '/changepass hanapass2 hanapass1 hanapass1');
    RunJobs;
  end;
  Check('five notices a day for one account, then only audit.log', (Host.MailLog.Count = 5) and
    (AuditsWith('security notices today') = 2) and
    (AuditsWith('account #' + IntToStr(Prof(32)^.ID) + ' had 5 security notices today') = 1));
  Cfg.MailMaxPerDayServer := 3;
  Host.MailLog.Clear;
  Host.Messages.Clear;
  Advance(3);
  Cmd(32, '/forgotpass');
  RunJobs;
  Check('the notices use up no e-mail of the codes', (Host.MailLog.Count = 1) and
    (Copy(Host.MailLog[0], 1, Length('reset|hana@example.com|')) = 'reset|hana@example.com|') and not Said(32, 'all its e-mails'));
  Cfg.MailMaxPerDayServer := 50;
  Id.Leave(32);

  { 7.8.0: the button of the verification e-mail (WebVerifyEmail, the website's p=mail&op=verify): the code of the
    account without its player; a wrong code counts (the fifth ends the code, a new code counts from nothing), a
    verified account answers 'none', an unknown one 'unknown', an old code 'expired'; a player of the account hears it }
  Advance(2 * 86400);
  Id.Join(32, 'Iga', '', 'HW-I', '7.6.6.6', True);
  Advance(9);
  Cmd(32, '/register igapass11 igapass11');
  RunJobs;
  Advance(3);
  Cmd(32, '/setemail iga@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Live := Prof(32)^.ID;
  Check('the button: an unknown account', (Id.WebVerifyEmail(999999, Code) = 'unknown') and (Id.WebVerifyEmail(0, Code) = 'unknown'));
  Check('the button: a wrong code', (Id.WebVerifyEmail(Live, 'WRONG1234567') = 'wrong') and not ById(Live)^.EmailVerified);
  Host.Messages.Clear;
  Check('the button: the right code verifies, the player in the game hears it', (Id.WebVerifyEmail(Live, Code) = 'verified') and
    ById(Live)^.EmailVerified and (ById(Live)^.Email = 'iga@example.com') and (ById(Live)^.EmailPending = '') and
    Said(32, 'verified on the website'));
  Check('the button again: no address waits', Id.WebVerifyEmail(Live, Code) = 'none');
  Advance(11 * 60);
  Cmd(32, '/setemail iga.two@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  for k := 1 to 4 do
    Id.WebVerifyEmail(Live, 'WRONG1234567');
  { anybody may open the website: its fifth wrong code locks the button for this code, not the code itself }
  Check('the fifth wrong code from the website locks the button, even for the right code',
    (Id.WebVerifyEmail(Live, 'WRONG1234567') = 'locked') and (Id.WebVerifyEmail(Live, Code) = 'locked') and
    (ById(Live)^.EmailCodeHash <> '') and (ById(Live)^.Email = 'iga@example.com'));
  Host.MailLog.Clear;
  Cmd(32, '/verifyemail ' + Code);
  Check('the owner still types the code in the game', ById(Live)^.EmailVerified and (ById(Live)^.Email = 'iga.two@example.com'));
  RunJobs;
  Check('the old address hears of the new one', (Host.MailLog.Count = 1) and
    (Copy(Host.MailLog[0], 1, Length('mail_changed|iga@example.com|')) = 'mail_changed|iga@example.com|'));
  Advance(11 * 60);
  Cmd(32, '/setemail iga.three@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Host.MailLog.Clear;
  Check('a new code: the wrong codes of the old one count no more', (Id.WebVerifyEmail(Live, 'WRONG1234567') = 'wrong') and
    (Id.WebVerifyEmail(Live, Code) = 'verified') and (ById(Live)^.Email = 'iga.three@example.com'));
  RunJobs;
  Check('the old address hears of the new one, as with /verifyemail', (Host.MailLog.Count = 1) and
    (Copy(Host.MailLog[0], 1, Length('mail_changed|iga.two@example.com|')) = 'mail_changed|iga.two@example.com|'));
  Advance(86400);
  Cmd(32, '/setemail iga.four@example.com');
  RunJobs;
  Code := ExtractCode(Host.LastMail);
  Advance(16 * 60);
  Check('an old code', (Length(Code) = 12) and (Id.WebVerifyEmail(Live, Code) = 'expired') and
    (ById(Live)^.EmailCodeHash = '') and (ById(Live)^.Email = 'iga.three@example.com'));
  Id.Leave(32);

  { 7.24.0: a friend logs in to an account of his own on the computer of a player without a password: that player's
    account stays. 7.26.0: the computer is hers again as soon as he plays on his own, or after /account untrust }
  Id.Leave(30);
  Id.Leave(31);
  Id.Join(30, 'Olga', '', 'HW-O', '9.9.1.1', True);
  Advance(9);
  GhostId := Id.Slots[30].ProfileId;
  Prof(30)^.Kills := 5;
  Id.Leave(30);
  Id.Join(31, 'Piotr', '', 'HW-P', '9.9.2.2', True);
  Advance(9);
  Live := Id.Slots[31].ProfileId;
  Cmd(31, '/register piotrpw11 piotrpw11');
  RunJobs;
  Id.Leave(31);
  Advance(3600);
  Id.Join(30, 'Piotr', '', 'HW-O', '9.9.1.1', True);
  Advance(9);
  Knows(Live, 'HW-O');
  Cmd(30, '/login piotrpw11');
  RunJobs;
  Check('a friend logs in on the computer of a player', (Id.Slots[30].ProfileId = Live) and not Id.Slots[30].Locked);
  Check('the account of that player stays as it was', (ById(GhostId) <> nil) and (ById(GhostId)^.Kills = 5) and (ById(Live)^.Kills = 0));
  Id.Leave(30);
  Advance(3600);
  Id.Join(31, 'Piotr', '', 'HW-P', '9.9.2.2', True);
  Advance(9);
  Check('he plays at home again', (Id.Slots[31].ProfileId = Live) and not Id.Slots[31].Locked);
  Id.Leave(31);
  Advance(3600);
  Id.Join(30, 'Olga', '', 'HW-O', '9.9.1.1', True);
  Advance(9);
  Check('the computer opens the account of its player again', (Id.Slots[30].ProfileId = GhostId) and not Id.Slots[30].Locked);
  Cmd(30, '/login piotrpw11');
  RunJobs;
  Check('he is there once more', (Id.Slots[30].ProfileId = Live) and (ById(GhostId) <> nil));
  Cmd(30, '/account untrust');
  Id.Leave(30);
  Advance(3600);
  Id.Join(30, 'Olga', '', 'HW-O', '9.9.1.1', True);
  Advance(9);
  Check('/account untrust gives the computer back too', (Id.Slots[30].ProfileId = GhostId) and not Id.Slots[30].Locked);
  Id.Leave(30);
  { a copy of the hardware ID of a registered player, from another network: his account stays closed }
  Id.Join(32, 'Copy', '', 'HW-P', '7.7.1.1', True);
  Advance(9);
  Check('a copied hardware ID opens no account with a password', (Id.Slots[32].ProfileId <> Live) or Id.Slots[32].Locked);
  Id.Leave(32);

  Id.Free; DB.Free;
  TestSteamLate;
  TestChosenOnWebsite;
  TestForgotByAddress;
  TestPasswordOnWebsite;
  TestLogout;
  TestHints;
  TestLostAccount;
  TestMailRule;
  TestSharedLogin;
  Host.Free;
  Svc.Free;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
    WriteLn(Failures, ' TEST(S) FAILED');
  Halt(Failures);
end.
