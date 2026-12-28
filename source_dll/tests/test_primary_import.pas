program test_primary_import;

{ The files of a server that changes to Engine = mysql-primary arrive whole in the database, and the game starts
  from it (with a settings.ini in the folder). tests/primary_store.py runs it: ZS_TEST_DIR is the folder of the
  files, ZS_TEST_DB (zs_check_...), ZS_TEST_USER (the same name), ZS_TEST_PASSWORD and ZS_TEST_PORT the database.
    test_primary_import make          files of a made-up server in the folder
    test_primary_import <ServerID> }

{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} Classes, SysUtils, zs_config, zs_types, zs_fields,
  zs_climbrec, zs_store, zs_primary, zs_util, zs_engine;

{ a record of every kind and more, one part in the snapshot, the rest in the journal behind it }
procedure MakeFiles(const Dir: AnsiString);
var IO:TStoreIO; W:TStoreWriter; R:TStoreResult; P:PPlayerProfile; M:TMapProfile; S:TServerRecords;
    A:TSeasonArchive; PM:PPlayerMapStats; CT:TClimbTime; CR:TClimbRunRec; I:LongInt;
begin
  IO:=TStoreIO.Create(Dir,'zitrostats.zsdb','zitrostats.journal');
  W:=TStoreWriter.Create(IO,0);
  W.BeginSnapshot(30,4,1);
  ClearServer(S);
  S.NextProfileID:=61; S.PeakOnlineCount:=9; S.Matchups[3,2]:=5;
  W.SnapshotServer(S);
  A:=Default(TSeasonArchive);
  A.Id:=1; A.StartDate:=46000; A.EndDate:=46030;
  SetLength(A.Entries,1);
  A.Entries[0].Place:=1; A.Entries[0].ProfileId:=3; A.Entries[0].Name:='Player 3';
  W.SnapshotSeason(A);
  for I:=1 to 8 do begin
    ClearMap(M);
    M.ID:=I; M.MapName:='test_map_'+IntToStr(I); M.Kills:=I*10;
    SetLength(M.Heat,1); M.Heat[0].Cell:=I; M.Heat[0].Kills:=I;
    if I<=4 then W.SnapshotMap(M);
  end;
  for I:=1 to 60 do begin
    if I=31 then begin
      W.CommitSnapshot(1,'');
      repeat Sleep(5) until IO.PollResult(R) and (R.Kind=sjSnapshotCommit);
      if not R.Ok then raise Exception.Create(R.Message);
      W.JournalMap(M);
    end;
    P:=NewProfile;
    P^.ID:=I; P^.ActiveName:='Player '+IntToStr(I); P^.Kills:=I*3; P^.Points:=1000+I;
    P^.Weapons[I mod WSLOT_COUNT].Kills:=I;
    if I<=30 then W.SnapshotProfile(P^) else W.JournalProfile(P^);
    FreeProfile(P);
  end;
  W.JournalDeleteProfile(5);
  PM:=NewPlayerMap;
  PM^.AccountId:=3; PM^.MapName:='test_map_1'; PM^.Kills:=9; PM^.TimePlayed:=600;
  W.JournalPlayerMap(PM^);
  Dispose(PM);
  ClearClimbTime(CT);
  CT.AccountId:=3; CT.MapName:='test_map_2'; CT.BestTicks:=2400; CT.BestRun:=1; CT.Finishes:=1; CT.Attempts:=4;
  W.JournalClimbTime(CT);
  ClearClimbRun(CR);
  CR.RunId:=1; CR.AccountId:=3; CR.MapName:='test_map_2'; CR.Ticks:=2400; CR.PlayerName:='Player 3';
  W.JournalClimbRun(CR);
  W.Flush;
  while not IO.Idle do Sleep(5);
  W.Free; IO.Free;
end;

function Manifest(const St: TStoreState): TStringList;
var I: LongInt;
  procedure Add(Kind: Byte; const Data: AnsiString);
  begin
    Result.Add(IntToStr(Kind)+' '+BytesToHex(DigestToStr(Sha256Str(Data))));
  end;
begin
  Result:=TStringList.Create;
  Add(REC_SERVER,EncodeServer(St.Server));
  for I:=0 to St.ProfileCount-1 do if St.Profiles[I]<>nil then Add(REC_PROFILE,EncodeProfile(St.Profiles[I]^));
  for I:=0 to St.MapCount-1 do if St.Maps[I].ID>0 then Add(REC_MAP,EncodeMap(St.Maps[I]));
  for I:=0 to High(St.Seasons) do if St.Seasons[I].Id>0 then Add(REC_SEASON,EncodeSeason(St.Seasons[I]));
  for I:=0 to St.PlayerMapCount-1 do if St.PlayerMaps[I]<>nil then Add(REC_PLAYERMAP,EncodePlayerMap(St.PlayerMaps[I]^));
  for I:=0 to St.ClimbCount-1 do if St.ClimbTimes[I].AccountId>0 then Add(REC_CLIMB_TIME,EncodeClimbTime(St.ClimbTimes[I]));
  for I:=0 to St.ClimbRunCount-1 do if St.ClimbRuns[I].RunId>0 then Add(REC_CLIMB_RUN,EncodeClimbRun(St.ClimbRuns[I]));
  Result.Sort;
end;

var Cfg:TZSConfig; Dir:AnsiString; Store:TPrimaryStore; St:TStoreState; Info:TStoreLoadInfo;
    Before,After:TStringList; Engine:TZSEngine; Deadline:Int64; Profiles,Maps:LongInt;
begin
  Dir:=GetEnvironmentVariable('ZS_TEST_DIR');
  if (Dir<>'') and (ParamStr(1)='make') then begin MakeFiles(Dir); Exit; end;
  Cfg.MySQLHost:='127.0.0.1'; Cfg.MySQLPort:=StrToIntDef(GetEnvironmentVariable('ZS_TEST_PORT'),3306);
  Cfg.MySQLDatabase:=GetEnvironmentVariable('ZS_TEST_DB');
  Cfg.MySQLUser:=GetEnvironmentVariable('ZS_TEST_USER');
  Cfg.MySQLPassword:=GetEnvironmentVariable('ZS_TEST_PASSWORD');
  if (Pos('zs_check_',Cfg.MySQLDatabase)<>1) or (Dir='') or (Cfg.MySQLUser<>Cfg.MySQLDatabase) then Halt(2);
  Cfg.MySQLServerID:=StrToInt(ParamStr(1));
  Cfg.SnapshotFile:='zitrostats.zsdb'; Cfg.JournalFile:='zitrostats.journal';
  if StoreLoad(Dir,Cfg.SnapshotFile,Cfg.JournalFile,St,Info)<>slLoaded then Halt(3);
  Before:=Manifest(St);
  ClearStoreState(St);
  Store:=TPrimaryStore.Create(Dir,Cfg);
  try
    { A caller may reuse a state, including counters for records removed in SQL. }
    St.ProfileCount:=37; St.MapCount:=53; St.ClimbRunCount:=71;
    Store.Open(St,Dir,Cfg);
    After:=Manifest(St);
    try
      if not Before.Equals(After) then raise Exception.Create('SQL reload differs from input');
      WriteLn('PASS ServerID ',Cfg.MySQLServerID,': identical ',Before.Count,' records; ',
        St.ProfileCount,' profiles, ',St.MapCount,' maps, ',St.ClimbRunCount,' runs.');
      Profiles:=St.ProfileCount; Maps:=St.MapCount;
    finally After.Free; end;
  finally Store.Free; ClearStoreState(St); Before.Free; end;
  if FileExists(Dir+PathDelim+'settings.ini') then begin
    if not SetCurrentDir(Dir) then Halt(4);
    Engine:=TZSEngine.Create(Dir);
    try
      Engine.Start;
      Deadline:=MonoMs+30000;
      while not Engine.IsReady and (MonoMs<Deadline) do Sleep(10);
      if not Engine.IsReady or Engine.IsReadOnly then raise Exception.Create('game worker did not start');
      EnterCriticalSection(Engine.StateLock);
      try
        if (Engine.DB.LiveProfiles<>Profiles) or (Engine.DB.MapCount<>Maps) then raise Exception.Create('game worker lost records');
      finally LeaveCriticalSection(Engine.StateLock); end;
      Engine.Shutdown;
      WriteLn('PASS game worker startup and shutdown for ServerID ',Cfg.MySQLServerID);
    finally Engine.Free; end;
  end;
end.
