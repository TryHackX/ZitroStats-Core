program test_audit770;

{ 7.7.0: the regressions of the audit of 2026-12-11 that need no server and no database.
    B-17  a reset of an account or a map, and a merge of two accounts, reach the journal: read back after a
          restart (snapshot + journal) they stay
    B-18  two resets of one record on two servers of a shared database add up from nothing (not below zero),
          one reset still takes the other server's changes; a reset of the server statistics keeps the
          bookkeeping (numbers of climb runs, the mark of /zs_fixpoints, the base of the exchange)
    B-19  a merge of two accounts keeps the newer season, day, week and month of the two
    B-20  a merge does not take the recovery e-mail of the other account (it belongs to its password)
    G-13  the climb board orders a few thousand times as ClimbBetter does (merge sort)
    B-10  the climb times and runs copied into a store state are copies (CopyToState), squads included
    mail  [Mail] Method = website is the default and needs the website's database; SecurityNotices
  Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_fields, zs_fileio, zs_store, zs_rank, zs_db, zs_climbrec, zs_climb, zs_config;

var
  Failures: Integer = 0;

procedure Check(const Name: string; Ok: Boolean);
begin
  if Ok then
    WriteLn('[ OK ] ', Name)
  else
  begin
    WriteLn('[FAIL] ', Name);
    Inc(Failures);
  end;
end;

function WaitCommit(IO: TStoreIO; Tag: LongInt): Boolean;
var
  R: TStoreResult;
  T0: Int64;
begin
  T0 := MonoMs;
  repeat
    while IO.PollResult(R) do
    begin
      if R.Message <> '' then
        WriteLn('       io: ', R.Message);
      if (R.Kind = sjSnapshotCommit) and (R.Tag = Tag) then
        Exit(R.Ok);
    end;
    Sleep(2);
  until MonoMs - T0 > 30000;
  Result := False;
end;

procedure CleanDir(const Dir: AnsiString);
var
  L: TStringList;
  i: LongInt;
begin
  EnsureDir(Dir);
  L := ListFiles(Dir, '*');
  for i := 0 to L.Count - 1 do
    DeleteFile(IncludeTrailingPathDelimiter(Dir) + L[i]);
  L.Free;
end;

{ ---------------- B-17 ---------------- }

procedure TestJournal;
var
  Dir: AnsiString;
  DB: TStatsDB;
  IO: TStoreIO;
  W: TStoreWriter;
  St: TStoreState;
  Info: TStoreLoadInfo;
  Res: TStoreLoadResult;
  a, b, c, m, i, Ka, Kb, Kc, Km: LongInt;
begin
  Dir := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'audit770_tmp');
  CleanDir(Dir);
  DB := TStatsDB.Create;
  DB.SetNow(Now);
  a := DB.CreateProfile('Alpha', 'S7650001', 'HWA', '10.0.0.1', 1000);
  b := DB.CreateProfile('Bravo', 'S7650002', 'HWB', '10.0.0.2', 1000);
  c := DB.CreateProfile('Charlie', 'S7650003', 'HWC', '10.0.0.3', 1000);
  DB.Profiles[a]^.Kills := 40;
  DB.Profiles[b]^.Kills := 7;
  DB.Profiles[c]^.Kills := 20;
  m := DB.FindMap('ctf_Ash', True);
  DB.Maps[m].Kills := 90;
  IO := TStoreIO.Create(Dir, 'audit.zsdb', 'audit.journal');
  W := TStoreWriter.Create(IO, 0);
  DB.BeginSnapshot(W);
  while not DB.ContinueSnapshot(W, 64) do ;
  W.CommitSnapshot(1, '');
  Check('B-17: the snapshot is written', WaitCommit(IO, 1));
  { what the admin operations do: the reset, then Touch }
  ResetProfileStats(DB.Profiles[a]^);
  DB.Touch(a);
  ResetProfileStats(DB.Profiles[c]^);
  DB.Touch(c);
  ResetMapStats(DB.Maps[m]);
  DB.TouchMap(m);
  Check('B-18: a reset gives the account a mark', DB.Profiles[a]^.StatsResetStamp <> 0);
  DB.MergeProfile(b, a, 1000);
  DB.FlushJournal(W, True);
  while not IO.Idle do
    Sleep(2);
  W.Free;
  IO.Free;
  DB.Free;

  Res := StoreLoad(Dir, 'audit.zsdb', 'audit.journal', St, Info);
  Check('B-17: snapshot and journal load', Res = slLoaded);
  Check('B-17: the journal holds the changes', Info.JournalRecords > 0);
  DB := TStatsDB.Create;
  DB.TakeState(St);
  Ka := -1;
  Kb := -1;
  Kc := -1;
  Km := -1;
  for i := 0 to DB.ProfileCount - 1 do
    if DB.Valid(i) then
    begin
      if DB.Profiles[i]^.ActiveName = 'Alpha' then Ka := DB.Profiles[i]^.Kills;
      if DB.Profiles[i]^.ActiveName = 'Bravo' then Kb := DB.Profiles[i]^.Kills;
      if DB.Profiles[i]^.ActiveName = 'Charlie' then Kc := DB.Profiles[i]^.Kills;
    end;
  m := DB.FindMap('ctf_Ash', False);
  if m >= 0 then
    Km := DB.Maps[m].Kills;
  WriteLn(Format('       after the restart: Alpha %d kills (merged away), Bravo %d, Charlie %d, the map %d',
    [Ka, Kb, Kc, Km]));
  Check('B-17: the reset of an account stays after a restart (Charlie 20 -> 0)', Kc = 0);
  Check('B-17: the merged-away account is gone after a restart', Ka = -1);
  Check('B-17: the reset of the map stays after a restart', Km = 0);
  Check('B-17: the merged account keeps its own kills after a restart (the reset one had none left)', Kb = 7);
  DB.Free;
  ClearStoreState(St);
  CleanDir(Dir);
end;

{ ---------------- B-18 ---------------- }

procedure TestDoubleReset;
var
  Base, Cur, Remote: TPlayerProfile;
  MB, MC, MR: TMapProfile;
  SB, SC, SR: TServerRecords;
begin
  FillChar(Base, SizeOf(Base), 0);
  Base.ID := 5;
  Base.Kills := 7;
  Base.Deaths := 3;
  Base.StatsResetStamp := 0;
  { two servers reset the account at the same time, then one kill each }
  Cur := Base;
  ResetProfileStats(Cur);
  Inc(Cur.Kills, 1);
  Remote := Base;
  ResetProfileStats(Remote);
  Remote.StatsResetStamp := Cur.StatsResetStamp + 1;
  Inc(Remote.Kills, 2);
  Merge3Profile(Cur, Base, Remote);
  WriteLn(Format('       two resets of 7 kills, then 1 and 2 kills: %d kills, %d deaths', [Cur.Kills, Cur.Deaths]));
  Check('B-18: two resets at once add up from nothing (1 + 2 = 3, before -7 + 3)', (Cur.Kills = 3) and (Cur.Deaths = 0));
  Check('B-18: the newer mark stays', Cur.StatsResetStamp = Remote.StatsResetStamp);

  { one reset here, a kill on the other server: the other server's kill counts }
  Cur := Base;
  ResetProfileStats(Cur);
  Remote := Base;
  Inc(Remote.Kills, 1);
  Merge3Profile(Cur, Base, Remote);
  Check('B-18: one reset takes the other server''s kill since the base (1)', Cur.Kills = 1);

  { no reset: as before }
  Cur := Base;
  Inc(Cur.Kills, 2);
  Remote := Base;
  Inc(Remote.Kills, 3);
  Merge3Profile(Cur, Base, Remote);
  Check('B-18: no reset - the changes of both add up (7 + 2 + 3)', Cur.Kills = 12);

  { the map }
  FillChar(MB, SizeOf(MB), 0);
  MB.MapName := 'ctf_Ash';
  MB.Kills := 7;
  MC := MB;
  ResetMapStats(MC);
  MR := MB;
  ResetMapStats(MR);
  MR.StatsResetStamp := MC.StatsResetStamp + 1;
  Inc(MR.Kills, 4);
  Merge3Map(MC, MB, MR);
  Check('B-18: a map reset on two servers at once: 4 kills (before -3)', MC.Kills = 4);

  { the server }
  FillChar(SB, SizeOf(SB), 0);
  SB.TotalMatches := 7;
  SB.NextProfileID := 50;
  SB.ClimbNextRun := 33;
  SB.PointsFixedAt := 46000;
  SB.SyncBase := 'base';
  SC := SB;
  ClearServerStats(SC, NewResetStamp);
  Check('B-18: a server reset keeps the numbering, the climb run numbers, the /zs_fixpoints mark and the exchange base',
    (SC.TotalMatches = 0) and (SC.NextProfileID = 50) and (SC.ClimbNextRun = 33) and (SC.PointsFixedAt = 46000) and
    (SC.SyncBase = 'base') and (SC.StatsResetStamp <> 0));
  Inc(SC.TotalMatches, 1);
  SR := SB;
  ClearServerStats(SR, SC.StatsResetStamp + 1);
  Inc(SR.TotalMatches, 2);
  Merge3Server(SC, SB, SR);
  Check('B-18: a server reset on two servers at once: 3 matches (before -4)', SC.TotalMatches = 3);
  Check('B-18: the server keeps its exchange base through the merge', SC.SyncBase = 'base');
end;

{ ---------------- B-19, B-20 ---------------- }

procedure TestMerge;
var
  DB: TStatsDB;
  a, b: LongInt;
begin
  DB := TStatsDB.Create;
  DB.SetNow(Now);
  a := DB.CreateProfile('Old', 'S7650011', 'HW1', '10.0.0.1', 1000);
  b := DB.CreateProfile('New', 'S7650012', 'HW2', '10.0.0.2', 1000);
  { the account that goes (a) played in season 4 and today; the one that stays (b) last in season 3, a day before }
  DB.Profiles[a]^.SeasonId := 4;
  DB.Profiles[a]^.SeasonKills := 5;
  DB.Profiles[a]^.Period[0].Key := 20000;
  DB.Profiles[a]^.Period[0].Kills := 6;
  DB.Profiles[a]^.Email := 'old@example.invalid';
  DB.Profiles[a]^.EmailVerified := True;
  DB.Profiles[b]^.SeasonId := 3;
  DB.Profiles[b]^.SeasonKills := 9;
  DB.Profiles[b]^.Period[0].Key := 19999;
  DB.Profiles[b]^.Period[0].Kills := 2;
  DB.MergeProfile(b, a, 1000);
  b := DB.IndexOfId(DB.Profiles[b]^.ID);
  WriteLn(Format('       after the merge: season %d with %d kills, day %d with %d kills', [DB.Profiles[b]^.SeasonId,
    DB.Profiles[b]^.SeasonKills, DB.Profiles[b]^.Period[0].Key, DB.Profiles[b]^.Period[0].Kills]));
  Check('B-19: the newer season of the two is the merged account''s (season 4, its 5 kills)',
    (DB.Profiles[b]^.SeasonId = 4) and (DB.Profiles[b]^.SeasonKills = 5));
  Check('B-19: the newer day of the two (its 6 kills)', (DB.Profiles[b]^.Period[0].Key = 20000) and
    (DB.Profiles[b]^.Period[0].Kills = 6));
  Check('B-20: the recovery e-mail of the other account is not taken', DB.Profiles[b]^.Email = '');
  DB.Free;
end;

{ ---------------- G-13 ---------------- }

procedure TestBoard;
var
  T: TClimbTable;
  k, p, n: LongInt;
  B: TIntArray;
  Ok: Boolean;
begin
  T := TClimbTable.Create;
  RandSeed := 7700;
  n := 3000;
  for k := 1 to n do
  begin
    p := T.Obtain(k, CLIMB_PURE, 'climb_sort');
    T[p]^.BestTicks := 1000 + Random(400);
    T[p]^.BestDate := 46000 + Random(20);
    T[p]^.Status := CLIMB_APPROVED;
  end;
  B := T.Board('climb_sort', CLIMB_PURE);
  Ok := Length(B) = n;
  for k := 1 to High(B) do
    if not ClimbBetter(T[B[k - 1]]^, T[B[k]]^) then
      Ok := False;
  Check(Format('G-13: the board of %d times is in the order of ClimbBetter', [n]), Ok);
  T.Free;
end;

{ ---------------- B-10 ---------------- }

procedure TestCopyToState;
var
  T: TClimbTable;
  St: TStoreState;
  R: TClimbRunRec;
  p, Id: LongInt;
begin
  T := TClimbTable.Create;
  p := T.Obtain(11, CLIMB_COOP, 'climb_copy');
  T[p]^.BestTicks := 1200;
  ClearClimbRun(R);
  R.AccountId := 11;
  R.Mode := CLIMB_COOP;
  R.MapName := 'climb_copy';
  R.Ticks := 1200;
  SetLength(R.Squad, 2);
  R.Squad[0].AccountId := 11;
  R.Squad[1].AccountId := 12;
  Id := T.AddRun(R);
  FillChar(St, SizeOf(St), 0);
  T.CopyToState(St);
  Check('B-10: the times and runs go into the state', (St.ClimbCount = 1) and (St.ClimbRunCount = 1));
  if St.ClimbRunCount = 1 then
  begin
    St.ClimbRuns[0].Squad[1].AccountId := 99;
    Check('B-10: the squad in the state is a copy (the table keeps member 12)', T.Run(Id)^.Squad[1].AccountId = 12);
  end;
  ClearStoreState(St);
  T.Free;
end;

{ 7.7.0: [Mail] Method = website is the default and needs the website's database; an older setup that sends by
  curl with a login and without the line Method keeps curl; SecurityNotices }
function MailConfig(const Lines: array of AnsiString; out C: TZSConfig; out Warned: AnsiString): Boolean;
var
  F, W: TStringList;
  Path: AnsiString;
  k: LongInt;
begin
  Path := 'build' + PathDelim + 'test' + PathDelim + 'audit770-mail.ini';
  F := TStringList.Create;
  W := TStringList.Create;
  try
    for k := 0 to High(Lines) do
      F.Add(Lines[k]);
    F.SaveToFile(Path);
    SetConfigDefaults(C);
    Result := LoadConfigFile(Path, C, W);
    Warned := W.Text;
  finally
    F.Free;
    W.Free;
    DeleteFile(Path);
  end;
end;

procedure TestMailConfig;
var
  C: TZSConfig;
  Warned: AnsiString;
begin
  Check('mail: a file without [Mail] reads', MailConfig(['[Ranking]', 'StartingPoints = 1000'], C, Warned));
  Check('mail: website is the default method, security notices on', (C.MailMethod = 'website') and C.MailSecurityNotices and
    not C.MailEnabled);
  MailConfig(['[MySQL]', 'Engine = mirror', 'Host = 127.0.0.1', '[Mail]', 'Enabled = 1'], C, Warned);
  Check('mail: website with the website''s database needs no sender address', C.MailEnabled and (C.MailMethod = 'website') and
    (Pos('[Mail]', Warned) = 0));
  MailConfig(['[Mail]', 'Enabled = 1', 'FromAddress = noreply@example.com'], C, Warned);
  Check('mail: website without the website''s database is switched off and said', not C.MailEnabled and
    (Pos('Method = website needs', Warned) > 0));
  MailConfig(['[Mail]', 'Enabled = 1', 'SmtpUrl = smtps://smtp.example.com:465', 'SmtpUser = me', 'SmtpPassword = x',
    'FromAddress = noreply@example.com'], C, Warned);
  Check('mail: an older curl setup without Method keeps curl', C.MailEnabled and (C.MailMethod = 'curl'));
  MailConfig(['[Mail]', 'Enabled = 1', 'SmtpUrl = smtp://127.0.0.1:587', 'FromAddress = noreply@example.com'], C, Warned);
  Check('mail: an older curl setup with its own server and no login keeps curl', C.MailEnabled and (C.MailMethod = 'curl'));
  MailConfig(['[Mail]', 'Enabled = 1', 'Method = sendmail', 'FromAddress = noreply@example.com', 'SecurityNotices = 0'], C, Warned);
  Check('mail: Method and SecurityNotices are read', C.MailEnabled and (C.MailMethod = 'sendmail') and not C.MailSecurityNotices);
  MailConfig(['[Mail]', 'Enabled = 1', 'Method = sendmail'], C, Warned);
  Check('mail: sendmail still needs a sender address', not C.MailEnabled and (Pos('FromAddress', Warned) > 0));
end;

begin
  Randomize;
  TestJournal;
  TestDoubleReset;
  TestMerge;
  TestBoard;
  TestCopyToState;
  TestMailConfig;
  WriteLn;
  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
end.
