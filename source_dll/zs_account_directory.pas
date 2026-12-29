unit zs_account_directory;

{ The login identity is shared. The local profile number remains the foreign key
  for runs, seasons and results on its own server. Only the engine worker uses
  this connection, on joins and account operations. }
{$mode objfpc}{$H+}
interface
uses SysUtils, zs_types, zs_db, zs_config, mysqlwire;
const
  { between two tries to connect: no reason of its own }
  DIRECTORY_WAITS = 'account directory is reconnecting';

type
  TAccountAuth = record
    Id, Revision: Int64;
    Hash, Salt, Email: AnsiString;
    Iterations, Codepage: LongInt;
  end;
  TAccountDirectory = class
  private
    Conn:TMyConnection;
    Server:AnsiString;
    Codepage:LongInt;
    RetryAt:Int64;
    Fails:LongInt;
    Imported:Boolean;
    LocalDB:TStatsDB;
    procedure Connect;
    function MemberKey(const P:TPlayerProfile):AnsiString;
    function MemberKeyOf(ProfileId:LongInt; const Born:TDateTime):AnsiString;
    function PlayedHere(Id:Int64):Boolean;
    function PlayedLast(R:TMyResult):LongInt;
    function ResolveLocked(const P:TPlayerProfile; Bootstrap:Boolean):Int64;
    function GetAuth(Id:Int64):TAccountAuth;
    function VoteKey(const P:TPlayerProfile):AnsiString;
  public
    constructor Create(const C:TZSConfig);
    destructor Destroy; override;
    procedure Bootstrap(DB:TStatsDB; const Epoch:AnsiString);
    function Resolve(const P:TPlayerProfile):TAccountAuth; virtual;
    function Change(const P:TPlayerProfile; const Expected:TAccountAuth; const Hash,Salt:AnsiString;
      Iterations:LongInt; const Email:AnsiString; Administrator:Boolean=False):Boolean; virtual;
    { the day (seconds since 1970, UTC) the password of account Id goes unless an e-mail address is confirmed before
      it, the same on every server: the first one that asks sets it to Fresh, and a day before Oldest, which nobody
      kept, starts again }
    function MailDue(Id,Fresh,Oldest:Int64):Int64; virtual;
    { somebody logged in to the account of P with its password on this computer and network: a player who comes to
      another server from there for the first time is asked for that password instead of starting from nothing. The
      network is part of it: a copy of the computer's ID from somewhere else leads nowhere. }
    procedure NoteComputer(const P:TPlayerProfile; const Hwid,Net:AnsiString); virtual;
    { the owner asked on a computer that it opens no account of theirs any more (/logout, /account untrust) }
    procedure ForgetComputer(const Hwid:AnsiString); virtual;
    { The trust in a computer belongs to one server, the wish to end it to the account: NoteLogout keeps when the owner
      asked for the password again on a computer (Hwid '' = on every one), Logouts says it at a join on any server.
      Here, All: seconds since 1970, 0 = never. Ask: 1 = the password every time, on every computer (/account trust
      off), 2 = not any more, 0 = nothing was said; NoteLogout with 2 ends no trust. }
    procedure NoteLogout(const P:TPlayerProfile; const Hwid:AnsiString; Ask:LongInt); virtual;
    procedure Logouts(const P:TPlayerProfile; const Hwid:AnsiString; out Here,All:Int64; out Ask:LongInt); virtual;
    { the profile of this server that plays the account last logged in to there, -1 = none; Id: the account, 0 = none }
    function OnComputer(const Hwid,Net:AnsiString; out Id:Int64):LongInt; virtual;
    { the profile of this server that plays an account with a password and this confirmed e-mail address, the one played
      last; -1 = none }
    function ByMail(const Addr:AnsiString):LongInt; virtual;
    { a new profile of this server plays account Id from its start }
    procedure Adopt(const P:TPlayerProfile; Id:Int64); virtual;
    { the profile was merged into another one of this server and is gone. Its computer leads to its shared
      account no more, unless somebody else still plays that account, here or on another server: a new account
      made on that computer later would open with the password of the one that is gone. }
    procedure Merged(ProfileId:LongInt; const Born:TDateTime); virtual;
  end;

implementation
uses zs_util;

constructor TAccountDirectory.Create(const C:TZSConfig);
begin
  inherited Create;
  Server:=IntToStr(C.MySQLServerID);Codepage:=C.SourceCodepage;
  Conn:=TMyConnection.Create;Conn.Host:=C.MySQLHost;Conn.Port:=C.MySQLPort;
  Conn.User:=C.MySQLUser;Conn.Password:=C.MySQLPassword;Conn.Database:=C.MySQLDatabase;
  Conn.ServerPublicKey:=C.MySQLServerPublicKey;
  Conn.ConnectTimeoutMs:=800;Conn.IOTimeoutMs:=1500;
end;

destructor TAccountDirectory.Destroy;
begin
  Conn.Free;inherited Destroy;
end;

procedure TAccountDirectory.Connect;
begin
  if Conn.Usable then Exit;
  if MonoMs<RetryAt then raise Exception.Create(DIRECTORY_WAITS);
  { the engine waits for this connection: while the database is away, the attempts thin out
    (2 s, 4 s ... about a minute) instead of costing up to 0.8 s of every 2 s }
  RetryAt:=MonoMs+(Int64(2000) shl Fails);
  if Fails<5 then Inc(Fails);
  Conn.Close;Conn.Connect;
  { a wait for a row lock ends with error 1205 after 1 s, before the 1.5 s answer limit of
    the connection would cut it }
  Conn.Exec('SET SESSION innodb_lock_wait_timeout=1');
  RetryAt:=0;Fails:=0;
end;

function TAccountDirectory.MemberKeyOf(ProfileId:LongInt; const Born:TDateTime):AnsiString;
begin
  Result:=Server+','+IntToStr(ProfileId)+','+MyStr(IntToHex(PQWord(@Born)^,16));
end;

function TAccountDirectory.MemberKey(const P:TPlayerProfile):AnsiString;
begin
  Result:=MemberKeyOf(P.ID,P.RegisterTime);
end;

{ A profile of this server that still exists plays this shared account. The rows of deleted and merged
  profiles stay in the table and do not count: whoever comes back to such an account finds it again. }
function TAccountDirectory.PlayedHere(Id:Int64):Boolean;
var R:TMyResult; I,Idx:LongInt;
begin
  Result:=False;
  if LocalDB=nil then Exit;
  R:=Conn.Query('SELECT profile_id,born FROM zs_account_members WHERE account_id='+IntToStr(Id)+' AND server_id='+Server);
  try
    for I:=0 to R.RowCount-1 do begin
      Idx:=LocalDB.IndexOfId(R.Int(I,0));
      if LocalDB.Valid(Idx) and
         SameText(IntToHex(PQWord(@LocalDB.Profiles[Idx]^.RegisterTime)^,16),R.Str(I,1)) then Exit(True);
    end;
  finally R.Free; end;
end;

function TAccountDirectory.VoteKey(const P:TPlayerProfile):AnsiString;
var Stamp:AnsiString;
begin
  if P.RegisterTime>0 then Stamp:=IntToHex(PQWord(@P.RegisterTime)^,16)
  else Stamp:=LowerCase(P.PassSalt);
  Result:='game:'+Server+':'+IntToStr(P.ID)+':'+BytesToHex(DigestToStr(Sha256Str(Stamp)));
end;

function TAccountDirectory.ResolveLocked(const P:TPlayerProfile; Bootstrap:Boolean):Int64;
var Key,AliasKey,Hash,Salt,Email:AnsiString; R:TMyResult; Existing,Protected:Boolean;
begin
  Key:=MemberKey(P);
  R:=Conn.Query('SELECT account_id FROM zs_account_members WHERE (server_id,profile_id,born)=('+Key+')');
  try if R.RowCount=1 then Exit(R.Int(0,0)); finally R.Free; end;
  { a registered profile the table does not know (an older backup brought it back): entered as at the import }
  if P.PassHash<>'' then Bootstrap:=True;
  if IsRealSteam(P.ActiveSteam) then AliasKey:='steam:'+UpperCase(P.ActiveSteam)
  else if Trim(P.ActiveHWID)<>'' then AliasKey:='hw:'+UpperCase(Trim(P.ActiveHWID))
  else AliasKey:='local:'+Key;
  AliasKey:=MyStr(BytesToHex(DigestToStr(Sha256Str(AliasKey))));
  Conn.Exec('INSERT INTO zs_account_aliases(alias_key) VALUES('+AliasKey+') ON DUPLICATE KEY UPDATE alias_key=VALUES(alias_key)');
  R:=Conn.Query('SELECT account_id FROM zs_account_aliases WHERE alias_key='+AliasKey+' FOR UPDATE');
  try Result:=R.Int(0,0); finally R.Free; end;
  Existing:=Result<>0;
  Hash:='';Salt:='';Email:='';
  if Bootstrap and (not IsRealSteam(P.ActiveSteam)) and (P.PassHash<>'') then begin
    Hash:=LowerCase(P.PassHash);Salt:=LowerCase(P.PassSalt);
    if P.EmailVerified then Email:=P.Email;
  end;
  if Existing then begin
    R:=Conn.Query('SELECT EXISTS(SELECT 1 FROM zs_account_members WHERE account_id='+IntToStr(Result)+
      ' AND server_id='+Server+'), hash_value<>'''' FROM zs_accounts WHERE id='+IntToStr(Result)+' FOR UPDATE');
    try
      if R.RowCount<>1 then raise Exception.Create('missing shared account');
      Protected:=R.Int(0,1)<>0;
      { A second protected historical account has its own owner. A second local
        profile for one computer must also retain its own stats and credentials. }
      if Bootstrap and ((R.Int(0,0)<>0) or ((Hash<>'') and Protected)) then Result:=0;
    finally R.Free; end;
    { somebody else on the computer an account of this server was made on (its owner plays on another one
      now): an account of their own, without the password of that one. The computer still leads to the old
      account, for its owner on the other servers. }
    if (not Bootstrap) and (Result<>0) and PlayedHere(Result) then Result:=0;
  end;
  if Result=0 then begin
    Conn.Exec('INSERT INTO zs_accounts(hash_value,salt,iterations,email,codepage) VALUES('+
      MyStr(Hash)+','+MyStr(Salt)+','+IntToStr(P.PassIter)+','+MyStr(Email)+','+IntToStr(Codepage)+')');
    R:=Conn.Query('SELECT LAST_INSERT_ID()');
    try Result:=R.Int(0,0); finally R.Free; end;
    if not Existing then Conn.Exec('UPDATE zs_account_aliases SET account_id='+IntToStr(Result)+' WHERE alias_key='+AliasKey);
  end else if Hash<>'' then
    Conn.Exec('UPDATE zs_accounts SET hash_value='+MyStr(Hash)+',salt='+MyStr(Salt)+',iterations='+IntToStr(P.PassIter)+
      ',email='+MyStr(Email)+',codepage='+IntToStr(Codepage)+',revision=revision+1 WHERE id='+IntToStr(Result)+' AND hash_value=''''');
  if Hash<>'' then Conn.Exec('UPDATE zs_accounts SET vote_key='+MyStr(VoteKey(P))+
    ' WHERE id='+IntToStr(Result)+' AND vote_key=''''');
  Conn.Exec('INSERT INTO zs_account_members(server_id,profile_id,born,account_id) VALUES('+Key+','+IntToStr(Result)+')');
end;

procedure TAccountDirectory.Bootstrap(DB:TStatsDB;const Epoch:AnsiString);
var R:TMyResult;I:LongInt;
begin
  Imported:=False;
  LocalDB:=DB;
  Connect;
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_accounts(id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,revision BIGINT UNSIGNED NOT NULL DEFAULT 1,'+
    'hash_value CHAR(64) BINARY NOT NULL,salt CHAR(32) BINARY NOT NULL,iterations INT NOT NULL,email VARBINARY(256) NOT NULL,codepage INT NOT NULL,'+
    'vote_key VARCHAR(110) CHARACTER SET ascii NOT NULL DEFAULT '''') ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_aliases(alias_key CHAR(64) BINARY PRIMARY KEY,account_id BIGINT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_members(server_id INT UNSIGNED NOT NULL,profile_id INT NOT NULL,born CHAR(16) BINARY NOT NULL,'+
    'account_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(server_id,profile_id,born),KEY by_account(account_id,server_id)) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_imports(server_id INT UNSIGNED NOT NULL,epoch CHAR(32) BINARY NOT NULL,'+
    'PRIMARY KEY(server_id,epoch)) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_policy(id TINYINT PRIMARY KEY,server_admin_reset TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_mail(account_id BIGINT UNSIGNED PRIMARY KEY,due BIGINT NOT NULL) ENGINE=InnoDB');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_computers(computer CHAR(64) BINARY NOT NULL,net VARCHAR(48) CHARACTER SET ascii NOT NULL,'+
    'account_id BIGINT UNSIGNED NOT NULL,seen BIGINT NOT NULL,PRIMARY KEY(computer,net),KEY by_account(account_id)) ENGINE=InnoDB');
  Conn.Exec('DELETE FROM zs_account_computers WHERE seen<UNIX_TIMESTAMP()-400*86400');
  Conn.Exec('CREATE TABLE IF NOT EXISTS zs_account_logouts(account_id BIGINT UNSIGNED NOT NULL,computer CHAR(64) BINARY NOT NULL,'+
    'at BIGINT NOT NULL,ask TINYINT NOT NULL DEFAULT 0,PRIMARY KEY(account_id,computer)) ENGINE=InnoDB');
  Conn.Exec('INSERT IGNORE INTO zs_account_policy(id) VALUES(1)');
  R:=Conn.Query('SELECT 1 FROM zs_account_imports WHERE server_id='+Server+' AND epoch='+MyStr(Epoch));
  try if R.RowCount=1 then begin Imported:=True; Exit; end; finally R.Free; end;
  Conn.Exec('START TRANSACTION');
  try
    for I:=0 to DB.ProfileCount-1 do if DB.Valid(I) and not IsRealSteam(DB.Profiles[I]^.ActiveSteam) then
      ResolveLocked(DB.Profiles[I]^,True);
    Conn.Exec('INSERT INTO zs_account_imports VALUES('+Server+','+MyStr(Epoch)+')');Conn.Exec('COMMIT');
    Imported:=True;
  except Conn.Close;raise; end;
end;

function TAccountDirectory.GetAuth(Id:Int64):TAccountAuth;
var R:TMyResult;
begin
  R:=Conn.Query('SELECT revision,hash_value,salt,iterations,email,codepage FROM zs_accounts WHERE id='+IntToStr(Id));
  try
    if R.RowCount<>1 then raise Exception.Create('missing shared login');
    Result.Id:=Id;Result.Revision:=R.Int(0,0);Result.Hash:=R.Str(0,1);Result.Salt:=R.Str(0,2);
    Result.Iterations:=R.Int(0,3);Result.Email:=R.Str(0,4);Result.Codepage:=R.Int(0,5);
    if (Result.Hash<>'') and (Result.Codepage<>Codepage) then
      raise Exception.Create('the linked game servers use different password encodings');
  finally R.Free;end;
end;

function TAccountDirectory.Resolve(const P:TPlayerProfile):TAccountAuth;
begin
  if not Imported then raise Exception.Create('account import has not completed');
  Connect; Conn.Exec('START TRANSACTION');
  try Result:=GetAuth(ResolveLocked(P,False));Conn.Exec('COMMIT');
  except Conn.Close;raise;end;
end;

function TAccountDirectory.MailDue(Id,Fresh,Oldest:Int64):Int64;
var R:TMyResult;
begin
  if not Imported then raise Exception.Create('account import has not completed');
  Result:=Fresh;
  Connect;
  try
    Conn.Exec('INSERT INTO zs_account_mail(account_id,due) VALUES('+IntToStr(Id)+','+IntToStr(Fresh)+
      ') ON DUPLICATE KEY UPDATE due=IF(due<'+IntToStr(Oldest)+',VALUES(due),due)');
    R:=Conn.Query('SELECT due FROM zs_account_mail WHERE account_id='+IntToStr(Id));
    try if R.RowCount=1 then Result:=R.Int(0,0); finally R.Free; end;
  except Conn.Close;raise;end;
end;

function ComputerKey(const Hwid:AnsiString):AnsiString;
begin
  Result:=MyStr(BytesToHex(DigestToStr(Sha256Str('hw:'+UpperCase(Trim(Hwid))))));
end;

procedure TAccountDirectory.NoteComputer(const P:TPlayerProfile; const Hwid,Net:AnsiString);
var Id:Int64;
begin
  Id:=Resolve(P).Id;
  if (Id=0) or (Trim(Hwid)='') or (Net='') then Exit;
  try Conn.Exec('INSERT INTO zs_account_computers(computer,net,account_id,seen) VALUES('+ComputerKey(Hwid)+','+MyStr(Copy(Net,1,48))+','+
    IntToStr(Id)+',UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),seen=VALUES(seen)');
  except Conn.Close;raise;end;
end;

procedure TAccountDirectory.ForgetComputer(const Hwid:AnsiString);
begin
  if not Imported then raise Exception.Create('account import has not completed');
  Connect;
  try Conn.Exec('DELETE FROM zs_account_computers WHERE computer='+ComputerKey(Hwid));
  except Conn.Close;raise;end;
end;

procedure TAccountDirectory.NoteLogout(const P:TPlayerProfile; const Hwid:AnsiString; Ask:LongInt);
var Id:Int64; Key,At:AnsiString;
begin
  Id:=Resolve(P).Id;
  if Id=0 then Exit;
  if Trim(Hwid)='' then Key:='''''' else Key:=ComputerKey(Hwid);
  if Ask=2 then At:='0' else At:='UNIX_TIMESTAMP()';
  try Conn.Exec('INSERT INTO zs_account_logouts(account_id,computer,at,ask) VALUES('+IntToStr(Id)+','+Key+','+At+','+IntToStr(Ask)+
    ') ON DUPLICATE KEY UPDATE at=GREATEST(at,VALUES(at)),ask=IF(VALUES(ask)=0,ask,VALUES(ask))');
  except Conn.Close;raise;end;
end;

procedure TAccountDirectory.Logouts(const P:TPlayerProfile; const Hwid:AnsiString; out Here,All:Int64; out Ask:LongInt);
var R:TMyResult; I:LongInt;
begin
  Here:=0;All:=0;Ask:=0;
  if not Imported then raise Exception.Create('account import has not completed');
  Connect;
  try
    R:=Conn.Query('SELECT l.computer,l.at,l.ask FROM zs_account_members m JOIN zs_account_logouts l ON l.account_id=m.account_id'+
      ' AND l.computer IN ('''','+ComputerKey(Hwid)+') WHERE (m.server_id,m.profile_id,m.born)=('+MemberKey(P)+')');
    try
      for I:=0 to R.RowCount-1 do
        if R.Str(I,0)='' then begin All:=R.Int(I,1);Ask:=R.Int(I,2); end
        else Here:=R.Int(I,1);
    finally R.Free; end;
  except Conn.Close;raise;end;
end;

{ of the members of this server in R (profile_id, born) the one played last; -1 = none of them is here any more }
function TAccountDirectory.PlayedLast(R:TMyResult):LongInt;
var I,Idx:LongInt;
begin
  Result:=-1;
  for I:=0 to R.RowCount-1 do begin
    Idx:=LocalDB.IndexOfId(R.Int(I,0));
    if LocalDB.Valid(Idx) and SameText(IntToHex(PQWord(@LocalDB.Profiles[Idx]^.RegisterTime)^,16),R.Str(I,1)) and
       ((Result<0) or (LocalDB.Profiles[Idx]^.LastPlayedTime>LocalDB.Profiles[Result]^.LastPlayedTime)) then Result:=Idx;
  end;
end;

function TAccountDirectory.ByMail(const Addr:AnsiString):LongInt;
var R:TMyResult;
begin
  Result:=-1;
  if not Imported then raise Exception.Create('account import has not completed');
  Connect;
  try
    R:=Conn.Query('SELECT m.profile_id,m.born FROM zs_accounts a JOIN zs_account_members m ON m.account_id=a.id AND m.server_id='+Server+
      ' WHERE a.hash_value<>'''' AND LOWER(CONVERT(a.email USING utf8mb4))='+MyStr(LowerCase(Addr)));
    try if LocalDB<>nil then Result:=PlayedLast(R); finally R.Free; end;
  except Conn.Close;raise;end;
end;

function TAccountDirectory.OnComputer(const Hwid,Net:AnsiString; out Id:Int64):LongInt;
var R:TMyResult;
begin
  Result:=-1;Id:=0;
  if not Imported then raise Exception.Create('account import has not completed');
  if (Trim(Hwid)='') or (Net='') then Exit;
  Connect;
  try
    R:=Conn.Query('SELECT c.account_id FROM zs_account_computers c JOIN zs_accounts a ON a.id=c.account_id AND a.hash_value<>'''' WHERE c.computer='+
      ComputerKey(Hwid)+' AND c.net='+MyStr(Copy(Net,1,48)));
    try if R.RowCount=1 then Id:=R.Int(0,0); finally R.Free; end;
    if (Id=0) or (LocalDB=nil) then Exit;
    R:=Conn.Query('SELECT profile_id,born FROM zs_account_members WHERE account_id='+IntToStr(Id)+' AND server_id='+Server);
    try Result:=PlayedLast(R); finally R.Free; end;
  except Conn.Close;raise;end;
end;

procedure TAccountDirectory.Adopt(const P:TPlayerProfile; Id:Int64);
begin
  if not Imported then raise Exception.Create('account import has not completed');
  Connect;
  try Conn.Exec('INSERT INTO zs_account_members(server_id,profile_id,born,account_id) VALUES('+MemberKey(P)+','+IntToStr(Id)+
    ') ON DUPLICATE KEY UPDATE account_id=account_id');
  except Conn.Close;raise;end;
end;

procedure TAccountDirectory.Merged(ProfileId:LongInt; const Born:TDateTime);
var R:TMyResult; Id:Int64; Used:Boolean;
begin
  if not Imported then Exit;
  Connect;Conn.Exec('START TRANSACTION');
  try
    Id:=0;
    R:=Conn.Query('SELECT account_id FROM zs_account_members WHERE (server_id,profile_id,born)=('+
      MemberKeyOf(ProfileId,Born)+') FOR UPDATE');
    try if R.RowCount=1 then Id:=R.Int(0,0); finally R.Free; end;
    if Id<>0 then begin
      Conn.Exec('DELETE FROM zs_account_members WHERE (server_id,profile_id,born)=('+MemberKeyOf(ProfileId,Born)+')');
      R:=Conn.Query('SELECT EXISTS(SELECT 1 FROM zs_account_members WHERE account_id='+IntToStr(Id)+
        ' AND server_id<>'+Server+')');
      try Used:=R.Int(0,0)<>0; finally R.Free; end;
      if not Used and not PlayedHere(Id) then
        Conn.Exec('UPDATE zs_account_aliases SET account_id=0 WHERE account_id='+IntToStr(Id));
    end;
    Conn.Exec('COMMIT');
  except Conn.Close;raise;end;
end;

function TAccountDirectory.Change(const P:TPlayerProfile; const Expected:TAccountAuth; const Hash,Salt:AnsiString;
  Iterations:LongInt;const Email:AnsiString; Administrator:Boolean):Boolean;
var Id:Int64; R:TMyResult;
begin
  if not Imported then raise Exception.Create('account import has not completed');
  Result:=False;
  Connect;Conn.Exec('START TRANSACTION');
  try
    if Administrator then begin
      R:=Conn.Query('SELECT server_admin_reset FROM zs_account_policy WHERE id=1 LOCK IN SHARE MODE');
      try
        if (R.RowCount<>1) or (R.Int(0,0)<>1) then begin Conn.Exec('ROLLBACK'); Exit; end;
      finally R.Free; end;
    end;
    Id:=ResolveLocked(P,False);
    if Id=Expected.Id then begin
      Conn.Exec('UPDATE zs_accounts SET hash_value='+MyStr(LowerCase(Hash))+',salt='+MyStr(LowerCase(Salt))+
      ',iterations='+IntToStr(Iterations)+',email='+MyStr(Email)+',codepage='+IntToStr(Codepage)+
      ',vote_key=IF(vote_key='''''+ ' AND '+MyStr(Hash)+'<>'''','+MyStr(VoteKey(P))+',vote_key)'+
      ',revision=revision+1 WHERE id='+IntToStr(Id)+' AND revision='+IntToStr(Expected.Revision));
      Result:=Conn.AffectedRows=1;
      { an address was confirmed, the password went, or this is the first one: its day (MailDue) is over or begins }
      if Result and ((Email<>'') or (Hash='') or (Expected.Hash='') or Administrator) then
        Conn.Exec('DELETE FROM zs_account_mail WHERE account_id='+IntToStr(Id));
      { the password went, or an admin gave the account to somebody: no computer leads to it any more }
      if Result and ((Hash='') or Administrator) then begin
        Conn.Exec('DELETE FROM zs_account_computers WHERE account_id='+IntToStr(Id));
        Conn.Exec('DELETE FROM zs_account_logouts WHERE account_id='+IntToStr(Id));
      end;
    end;
    Conn.Exec('COMMIT');
  except Conn.Close;raise;end;
end;
end.
