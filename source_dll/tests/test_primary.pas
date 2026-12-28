program test_primary;

{ A game server in small for tests/primary_store.py: it opens the store of a ServerID in the database
  zs_primary_fixture, says its profiles ("profile <id> <name>") and "ready", and keeps every name it reads as
  the one of profile 7 ("durable": the change is on the disk). "quit" or the end of the input ends it.
    test_primary <ServerID> [ms]    ms: the server stops that long after it began to start ("stopped") }

{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} Classes, SysUtils, zs_types, zs_fields, zs_config, zs_store, zs_primary;
type
  TStopper=class(TThread)
  protected
    procedure Execute; override;
  end;
var Cfg:TZSConfig; Store:TPrimaryStore; St:TStoreState; P:PPlayerProfile;
  Line,Dir:AnsiString; I:LongInt; Stopping:Boolean=False;

procedure TStopper.Execute;
begin
  Sleep(StrToInt(ParamStr(2)));
  Stopping:=True;
end;

begin
  Dir:=GetEnvironmentVariable('ZS_TEST_DIR');
  if (Dir='') or (GetEnvironmentVariable('ZS_TEST_DB')<>'zs_primary_fixture') then Halt(2);
  Cfg.MySQLHost:='127.0.0.1'; Cfg.MySQLPort:=StrToInt(GetEnvironmentVariable('ZS_TEST_PORT'));
  Cfg.MySQLUser:='root'; Cfg.MySQLPassword:=GetEnvironmentVariable('ZS_TEST_PASSWORD');
  Cfg.MySQLServerID:=StrToInt(ParamStr(1)); Cfg.MySQLDatabase:='zs_primary_fixture';
  Cfg.SnapshotFile:='fixture.zsdb'; Cfg.JournalFile:='fixture.zsjl';
  if ParamCount>1 then TStopper.Create(False);
  Store:=TPrimaryStore.Create(Dir,Cfg);
  try
    try Store.Open(St,Dir,Cfg,@Stopping);
    except on EAbort do begin WriteLn('stopped'); Exit; end; end;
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
