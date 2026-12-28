program test_demo_cutter;

{ The thread that cuts the runs' demos (zs_demo) when a file is missing or cannot be read yet: how often it looks, what
  it says, and which runs it takes again. No demo of the server is needed (the cut itself: test_demo, test_demo_run).
  Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, zs_demo, zs_fileio, zs_util;

var
  Failures: Integer = 0;
  Dir: AnsiString;
  Said: TStringList;
  Dummy: LongInt = 9000;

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

function DemoOf(RunId: LongInt): AnsiString;
begin
  Result := Dir + 'server' + IntToStr(RunId) + '.sdm';
end;

function ZrepOf(RunId: LongInt): AnsiString;
begin
  Result := Dir + IntToStr(RunId) + '.zrep';
end;

procedure Add(RunId: LongInt);
begin
  DemoCutterAdd(RunId, DemoOf(RunId), ZrepOf(RunId), Dir + 'cut' + PathDelim + IntToStr(RunId) + '.sdm');
end;

{ how many lines the thread has said about the run }
function Lines(RunId: LongInt; const Part: AnsiString = ''): LongInt;
var
  Msg: AnsiString;
  k: LongInt;
begin
  while DemoCutterTake(Msg) do
    Said.Add(Msg);
  Result := 0;
  for k := 0 to Said.Count - 1 do
    if (Pos(Format('run #%d:', [RunId]), Said[k]) > 0) and ((Part = '') or (Pos(Part, Said[k]) > 0)) then
      Inc(Result);
end;

function WaitLine(RunId: LongInt; Ms: LongInt = 5000): Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while (Lines(RunId) = 0) and (MonoMs - T0 < Ms) do
    Sleep(5);
  Result := Lines(RunId) > 0;
end;

{ the thread looks through its list once more: a run without a demo is given up at once and says so }
procedure Look;
begin
  Inc(Dummy);
  Add(Dummy);
  if not WaitLine(Dummy) then
    Check('the thread answers', False);
  Sleep(30);
end;

var
  k: LongInt;
  {$IFDEF WINDOWS}
  Held: TFileStream;
  {$ENDIF}
begin
  Dir := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'demo_cutter_tmp') + PathDelim;
  ForceDirectories(Dir);
  Said := TStringList.Create;
  DemoCutterStart;

  { no replay: three more looks, each of them when the thread wakes up next }
  DemoRetryMs := 1;
  WriteFileAtomic(DemoOf(1), 'no demo at all', False);
  Add(1);
  Sleep(50);
  Look;
  Look;
  k := Lines(1);
  Look;
  Check('a run without its replay is looked for four times', (k = 0) and WaitLine(1, 1000));
  Check('then it is given up with one line', (Lines(1) = 1) and (Lines(1, 'no replay file') = 1) and (Lines(1, 'given up') = 1));
  WriteFileAtomic(ZrepOf(1), 'no replay at all', False);
  Add(1);
  Look;
  Check('and not taken again before a restart', Lines(1) = 1);

  { the replay of a run just finished comes a moment later }
  WriteFileAtomic(DemoOf(2), 'no demo at all', False);
  Add(2);
  Sleep(50);
  k := Lines(2);
  WriteFileAtomic(ZrepOf(2), 'no replay at all', False);
  Look;
  Check('a replay that comes later is taken: the thread goes on to the cut', (k = 0) and WaitLine(2, 1000) and
    (Lines(2, 'no replay file') = 0) and (Lines(2) = 1));

  Add(3);
  Check('a demo that is gone is given up at once', WaitLine(3) and (Lines(3, 'file not found') = 1));

  {$IFDEF WINDOWS}
  { the server holds the demo of a map that never ends }
  DemoRetryMs := 0;
  WriteFileAtomic(DemoOf(4), 'no demo at all', False);
  WriteFileAtomic(ZrepOf(4), 'no replay at all', False);
  Held := TFileStream.Create(DemoOf(4), fmOpenReadWrite or fmShareExclusive);
  Add(4);
  Check('a demo the server keeps for hours: said once', WaitLine(4, 20000) and (Lines(4) = 1) and
    (Lines(4, 'the next map start tries again') = 1));
  Held.Free;
  Add(4);
  Look;
  Check('and the next map start does try it again', Lines(4) = 2);
  {$ENDIF}

  DemoCutterStop;
  Said.Free;
  for k := 1 to 4 do
  begin
    DeleteFile(DemoOf(k));
    DeleteFile(ZrepOf(k));
  end;
  RemoveDir(Dir);
  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
