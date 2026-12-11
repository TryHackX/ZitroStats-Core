program test_mail_outbox;
{ 7.7.0: [Mail] Method = website against a disposable MariaDB. The service thread of the game puts an e-mail into
  the outbox of the website (zs_web_mail; the table made when missing): the kind and the values the website writes
  it from, the server, 'game' as its source, nothing sent by the game itself. A plain e-mail without a kind goes as
  'text' with its subject and body; a database that cannot be reached is a failure with a reason, never a send.

    test_mail_outbox <host> <port> zs_test_mail_<name> <user> [password] }
{$mode objfpc}{$H+}
uses
  {$ifdef unix}cthreads,{$endif} SysUtils, Sockets, zs_service, mysqlwire;

var
  Failures: LongInt = 0;

procedure Check(Ok: Boolean; const What: AnsiString);
begin
  if Ok then
    WriteLn('  ok   ', What)
  else
  begin
    WriteLn('  FAIL ', What);
    Inc(Failures);
  end;
end;

{ a socket on 127.0.0.1 that takes connections (the system does, from its backlog) and never answers: a database that
  hangs; its port in Port }
function SilentListener(out Port: Word): LongInt;
var
  A: TInetSockAddr;
  Len: TSockLen;
begin
  Result := fpSocket(AF_INET, SOCK_STREAM, 0);
  FillChar(A, SizeOf(A), 0);
  A.sin_family := AF_INET;
  A.sin_port := 0;
  A.sin_addr := StrToNetAddr('127.0.0.1');
  if (Result < 0) or (fpBind(Result, @A, SizeOf(A)) <> 0) or (fpListen(Result, 4) <> 0) then
    raise Exception.Create('no listening socket for the test');
  Len := SizeOf(A);
  fpGetSockName(Result, @A, @Len);
  Port := NToHs(A.sin_port);
end;

function RunOne(S: TServiceThread; const Job: TServiceJob): TServiceResult;
var
  Until_: Int64;
begin
  if not S.Enqueue(Job) then
    raise Exception.Create('the service queue refused the job');
  Until_ := GetTickCount64 + 20000;
  while GetTickCount64 < Until_ do
  begin
    if S.PollResult(Result) then
      Exit;
    Sleep(20);
  end;
  raise Exception.Create('no answer of the service thread in 20 s');
end;

var
  M: TMailSettings;
  S: TServiceThread;
  Job: TServiceJob;
  R: TServiceResult;
  C: TMyConnection;
  Q: TMyResult;
  Silent: LongInt;
  SilentPort: Word;
  Began: Int64;
begin
  if (ParamCount < 4) or (Pos('zs_test_mail_', ParamStr(3)) <> 1) then
  begin
    WriteLn('Usage: test_mail_outbox <host> <port> zs_test_mail_<name> <user> [password]');
    Halt(2);
  end;
  FillChar(M, SizeOf(M), 0);
  M.Method := 'website';
  M.TimeoutSeconds := 10;
  M.SqlHost := ParamStr(1);
  M.SqlPort := StrToInt(ParamStr(2));
  M.SqlDatabase := ParamStr(3);
  M.SqlUser := ParamStr(4);
  M.SqlPassword := ParamStr(5);
  M.ServerId := 7;

  C := TMyConnection.Create;
  C.Host := M.SqlHost;
  C.Port := M.SqlPort;
  C.Database := M.SqlDatabase;
  C.User := M.SqlUser;
  C.Password := M.SqlPassword;
  C.Connect;
  C.Exec('DROP TABLE IF EXISTS zs_web_mail');

  S := TServiceThread.Create;
  try
    S.SetMailSettings(M);
    WriteLn('the code of /setemail (the table is made)');
    Job := NewServiceJob(svMail);
    Job.Tag := 11;
    Job.MailTo := 'player@example.com';
    Job.MailKind := 'verify';
    Job.MailData := '{"account":42,"server":"Climb <EU> Zażółć","code":"AbC123xyZ789","minutes":15}';
    Job.Subject := 'not used';
    Job.Body := 'not used';
    R := RunOne(S, Job);
    Check(R.Ok and (R.Message = 'queued') and (R.Tag = 11), 'queued for the website: ' + R.Message);
    Q := C.Query('SELECT server_id, source, kind, recipient, data, state, owner IS NULL AS no_owner, created > UNIX_TIMESTAMP() - 60 AS fresh FROM zs_web_mail');
    try
      Check(Q.RowCount = 1, 'one row in zs_web_mail');
      if Q.RowCount = 1 then
      begin
        Check((Q.Int(0, 0) = 7) and (Q.Str(0, 1) = 'game') and (Q.Str(0, 2) = 'verify'), 'server 7, source game, kind verify');
        Check(Q.Str(0, 3) = 'player@example.com', 'the recipient');
        Check(Q.Str(0, 4) = Job.MailData, 'the values as the game wrote them (UTF-8 kept)');
        Check((Q.Int(0, 5) = 0) and (Q.Int(0, 6) = 1) and (Q.Int(0, 7) = 1), 'waiting, no member, created now');
      end;
    finally
      Q.Free;
    end;

    WriteLn('a plain e-mail of the game (no kind)');
    Job := NewServiceJob(svMail);
    Job.Tag := 12;
    Job.MailTo := 'other@example.com';
    Job.Subject := 'Line "one"';
    Job.Body := 'First' + #10 + 'second \ third';
    R := RunOne(S, Job);
    Check(R.Ok and (R.Message = 'queued'), 'queued: ' + R.Message);
    Q := C.Query('SELECT kind, data FROM zs_web_mail WHERE recipient = ''other@example.com''');
    try
      Check((Q.RowCount = 1) and (Q.Str(0, 0) = 'text'), 'kind text');
      if Q.RowCount = 1 then
        Check(Q.Str(0, 1) = '{"subject":"Line \"one\"","body":"First\nsecond \\ third"}', 'subject and body as JSON: ' + Q.Str(0, 1));
    finally
      Q.Free;
    end;

    WriteLn('quotes in the values cannot break the statement');
    Job := NewServiceJob(svMail);
    Job.Tag := 13;
    Job.MailTo := 'third@example.com';
    Job.MailKind := 'reset';
    Job.MailData := '{"account":1,"server":"O''Neil''); DROP TABLE zs_web_mail; -- \\"}';
    R := RunOne(S, Job);
    Q := C.Query('SELECT data FROM zs_web_mail WHERE recipient = ''third@example.com''');
    try
      Check(R.Ok and (Q.RowCount = 1) and (Q.Str(0, 0) = Job.MailData), 'stored as a value, exactly');
    finally
      Q.Free;
    end;

    WriteLn('an address that is no address');
    Job.Tag := 16;
    Job.MailTo := 'x''); DROP TABLE zs_web_mail; --@example.com';
    R := RunOne(S, Job);
    Q := C.Query('SELECT COUNT(*) FROM zs_web_mail');
    try
      Check((not R.Ok) and (R.Message = 'invalid recipient address') and (Q.Int(0, 0) = 3), 'refused before the database: ' + R.Message);
    finally
      Q.Free;
    end;

    WriteLn('a database that cannot be reached');
    M.SqlPort := 1;
    S.SetMailSettings(M);
    Job := NewServiceJob(svMail);
    Job.Tag := 14;
    Job.MailTo := 'player@example.com';
    Job.MailKind := 'verify';
    Job.MailData := '{"account":42}';
    R := RunOne(S, Job);
    Check((not R.Ok) and (Pos('the outbox of the website (zs_web_mail)', R.Message) = 1), 'a failure with its reason: ' + R.Message);

    WriteLn('no database at all');
    M.SqlHost := '';
    S.SetMailSettings(M);
    Job.Tag := 15;
    R := RunOne(S, Job);
    Check((not R.Ok) and (Pos('needs the database of the website', R.Message) > 0), 'refused: ' + R.Message);
  finally
    S.StopAndWait;
    S.Free;
  end;
  C.Exec('DROP TABLE IF EXISTS zs_web_mail');
  C.Free;

  WriteLn('a database that takes the connection and never answers, while the server stops');
  Silent := SilentListener(SilentPort);
  M.SqlHost := '127.0.0.1';
  M.SqlPort := SilentPort;
  M.TimeoutSeconds := 30;
  S := TServiceThread.Create;
  try
    S.SetMailSettings(M);
    Job := NewServiceJob(svMail);
    Job.Tag := 21;
    Job.MailTo := 'player@example.com';
    Job.MailKind := 'verify';
    Job.MailData := '{"account":42}';
    if not S.Enqueue(Job) then
      raise Exception.Create('the service queue refused the job');
    { the thread is waiting for the greeting of the database now }
    Sleep(1500);
    Began := GetTickCount64;
    S.StopAndWait;
    Check(GetTickCount64 - Began < 3000, Format('the stop does not wait for the answer time (%d ms)', [GetTickCount64 - Began]));
  finally
    S.Free;
    CloseSocket(Silent);
  end;

  if Failures = 0 then
    WriteLn('ALL TESTS PASSED')
  else
  begin
    WriteLn(Failures, ' FAILED');
    Halt(1);
  end;
end.
