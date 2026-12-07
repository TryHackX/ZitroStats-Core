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
  P1,P2,Independent:PPlayerProfile;
  First,Remote,Changed,Other:TAccountAuth;
  Idx:LongInt;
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
  finally
    B.Free; A.Free; D2.Free; D1.Free;
  end;
end.
