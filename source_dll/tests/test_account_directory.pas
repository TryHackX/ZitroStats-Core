program test_account_directory;
{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} SysUtils, zs_types, zs_config, zs_db, zs_account_directory;

procedure Check(Ok:Boolean; const MessageText:AnsiString);
begin
  if not Ok then raise Exception.Create(MessageText);
  WriteLn('[ OK ] ',MessageText);
end;

var
  C:TZSConfig;
  A,B:TAccountDirectory;
  D1,D2:TStatsDB;
  P1,P2,Independent,Solo,Joined:PPlayerProfile;
  First,Remote,Changed,Other,Own:TAccountAuth;
  Idx:LongInt;
  Found:Int64;
  LegacyHash,NewHash,Salt:AnsiString;
begin
  C.MySQLDatabase:=GetEnvironmentVariable('ZS_TEST_DB');
  if C.MySQLDatabase<>'zs_directory_fixture' then Halt(2);
  C.MySQLHost:='127.0.0.1';
  C.MySQLUser:='root';
  C.MySQLPassword:=GetEnvironmentVariable('ZS_TEST_PASSWORD');
  C.MySQLPort:=StrToInt(GetEnvironmentVariable('ZS_TEST_PORT'));
  C.SourceCodepage:=1250;
  C.MySQLServerID:=1; A:=TAccountDirectory.Create(C);
  C.MySQLServerID:=2; B:=TAccountDirectory.Create(C);
  D1:=TStatsDB.Create; D2:=TStatsDB.Create;
  try
    LegacyHash:=StringOfChar('a',64); NewHash:=StringOfChar('b',64);
    Salt:=StringOfChar('1',32);
    Idx:=D1.CreateProfile('Player','S0','device-a','',0); P1:=D1.Profiles[Idx];
    P1^.PassHash:=LegacyHash; P1^.PassSalt:=Salt; P1^.PassIter:=10000;
    Idx:=D2.CreateProfile('Player','S0','device-b','',0); Independent:=D2.Profiles[Idx];
    A.Bootstrap(D1,StringOfChar('1',32));
    B.Bootstrap(D2,StringOfChar('2',32));
    First:=A.Resolve(P1^); Other:=B.Resolve(Independent^);
    Check((First.Id<>Other.Id) and (First.Hash=LegacyHash) and (Other.Hash=''),
      'Same nickname and local ID on different devices stay independent');
    Idx:=D2.CreateProfile('Different name','S0','device-a','',0); P2:=D2.Profiles[Idx];
    Remote:=B.Resolve(P2^);
    Check((First.Id=Remote.Id) and (Remote.Hash=LegacyHash) and (P1^.ID<>P2^.ID),
      'An imported registration is returned on another server with its own profile ID');
    Check(B.Change(P2^,Remote,NewHash,StringOfChar('2',32),12000,''),'New password revision committed');
    Check(not A.Change(P1^,First,LegacyHash,Salt,10000,''),'A stale concurrent password change is refused');
    Check(not B.Change(Independent^,Remote,NewHash,Salt,10000,''),'Matching revision for another identity is refused');
    A.Bootstrap(D1,StringOfChar('1',32));
    Changed:=A.Resolve(P1^);
    Check((Changed.Id=Remote.Id) and (Changed.Revision>Remote.Revision) and (Changed.Hash=NewHash),
      'Restart does not import an obsolete password over the updated registration');
    { 7.26.0: a computer somebody logged in on is known on the other server too, together with its network only }
    A.NoteComputer(P1^,'new-pc','10.0.0');
    Idx:=B.OnComputer('NEW-PC','10.0.0',Found);
    Check((Found=Changed.Id) and (Idx=D2.IndexOfId(P2^.ID)),'The computer of a login is known on the other server, with the profile played there');
    Check((B.OnComputer('new-pc','10.0.1',Found)<0) and (Found=0),'... and never from another network');
    Check((B.OnComputer('device-a','10.0.0',Found)<0) and (Found=0),'... nor another computer from this one');
    { an account that has no profile on the other server yet }
    Idx:=D1.CreateProfile('Solo','S0','device-c','',0); Solo:=D1.Profiles[Idx];
    Own:=A.Resolve(Solo^);
    A.NoteComputer(Solo^,'device-d','10.0.2');
    Check((B.OnComputer('device-d','10.0.2',Found)<0) and (Found=0),'An account without a password is not looked for');
    Check(A.Change(Solo^,Own,LegacyHash,Salt,10000,''),'The account of the first server gets a password');
    Check((B.OnComputer('device-d','10.0.2',Found)<0) and (Found=Own.Id),'An account without a profile on this server is found by its number');
    Idx:=D2.CreateProfile('Solo','S0','device-d','',0); Joined:=D2.Profiles[Idx];
    B.Adopt(Joined^,Found);
    Check((B.Resolve(Joined^).Id=Own.Id) and (B.Resolve(Joined^).Hash=LegacyHash) and (B.OnComputer('device-d','10.0.2',Found)=Idx),
      '... and the profile made for it belongs to it from then on');
    A.ForgetComputer('new-pc');
    Check((B.OnComputer('new-pc','10.0.0',Found)<0) and (Found=0),'A computer the owner forgets is forgotten on every server');
  finally
    B.Free; A.Free; D2.Free; D1.Free;
  end;
end.
