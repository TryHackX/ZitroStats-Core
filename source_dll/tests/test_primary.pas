program test_primary;
{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} SysUtils, zs_types, zs_fields, zs_config, zs_store, zs_primary;
var Cfg:TZSConfig; Store:TPrimaryStore; St:TStoreState; P:PPlayerProfile;
  Line,Dir:AnsiString; I:LongInt;
begin
  Dir:=GetEnvironmentVariable('ZS_TEST_DIR');
  if (Dir='') or (GetEnvironmentVariable('ZS_TEST_DB')<>'zs_primary_fixture') then Halt(2);
  Cfg.MySQLHost:='127.0.0.1'; Cfg.MySQLPort:=StrToInt(GetEnvironmentVariable('ZS_TEST_PORT'));
  Cfg.MySQLUser:='root'; Cfg.MySQLPassword:=GetEnvironmentVariable('ZS_TEST_PASSWORD');
  Cfg.MySQLServerID:=StrToInt(ParamStr(1)); Cfg.MySQLDatabase:='zs_primary_fixture';
  Cfg.SnapshotFile:='fixture.zsdb'; Cfg.JournalFile:='fixture.zsjl';
  Store:=TPrimaryStore.Create(Dir,Cfg);
  try
    Store.Open(St,Dir,Cfg);
    for I:=0 to St.ProfileCount-1 do
      WriteLn('profile ',St.Profiles[I]^.ID,' ',St.Profiles[I]^.ActiveName);
    WriteLn('ready'); Flush(Output);
    while not EOF(Input) do begin
      ReadLn(Line); if Line='quit' then Break;
      P:=NewProfile;
      try
        P^.ID:=7; P^.ActiveName:=Line;
        Store.Queue(FrameRecord(REC_PROFILE,EncodeProfile(P^)));
      finally FreeProfile(P); end;
      WriteLn('durable'); Flush(Output);
    end;
  finally ClearStoreState(St); Store.Free; end;
end.
