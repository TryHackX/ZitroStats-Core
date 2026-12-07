program test_primary_import;
{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} Classes, SysUtils, zs_config, zs_types, zs_fields,
  zs_climbrec, zs_store, zs_primary, zs_util, zs_engine;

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
