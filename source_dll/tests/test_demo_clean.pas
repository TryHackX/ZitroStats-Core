program test_demo_clean;

{ [Climb] DeleteDemosWithoutRuns (5.8): at a map start only a demo of the server the engine saw from its
  start to its end without a capture is deleted. A demo with a capture stays with a run or without one
  (a run deleted or lost takes no demo with it), a demo the engine never saw stays, the demo the server
  records now stays, and the list of the demos seen (nickreg/climb/demo_caps.txt) holds over a restart.
  Run from source_dll. }

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  SysUtils, Classes, Math, zs_types, zs_util, zs_engine;

var
  Failures: Integer = 0;
  Engine: TZSEngine;
  Pushed: LongInt;
  CurTick: LongInt;
  Root, Demos: AnsiString;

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

procedure DeleteTree(const Dir: AnsiString);
var
  SR: TSearchRec;
  P: AnsiString;
begin
  if not DirectoryExists(Dir) then
    Exit;
  if FindFirst(IncludeTrailingPathDelimiter(Dir) + '*', faAnyFile, SR) = 0 then
  try
    repeat
      if (SR.Name = '.') or (SR.Name = '..') then
        Continue;
      P := IncludeTrailingPathDelimiter(Dir) + SR.Name;
      if (SR.Attr and faDirectory) <> 0 then
        DeleteTree(P)
      else
        DeleteFile(P);
    until FindNext(SR) <> 0;
  finally
    FindClose(SR);
  end;
  RemoveDir(Dir);
end;

procedure Push(Ev: TZSEvent);
begin
  Ev.Tick := CurTick;
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

procedure Settle;
var
  T0: Int64;
  A: TZSAction;
begin
  T0 := MonoMs;
  while (Engine.Processed < Pushed) and (MonoMs - T0 < 20000) do
    Sleep(5);
  { the deletes and the list go through the thread of the files }
  Sleep(400);
  while Engine.PopAction(A) do
    ;
end;

function WaitReady: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while not Engine.IsReady do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(10);
  end;
  Result := True;
end;

procedure MapAfter(const Name: AnsiString);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeMapAfter);
  Ev.S1 := Name;
  Ev.I[0] := GS_CTF;
  Ev.I[1] := 99;
  Push(Ev);
end;

procedure Join(Slot: LongInt; const Name, Steam: AnsiString; Team: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeJoin);
  Ev.Slot := Slot;
  Ev.S1 := Name;
  Ev.S2 := Steam;
  Ev.S3 := 'HW' + Steam;
  Ev.S4 := '10.0.0.' + IntToStr(Slot);
  Ev.I[0] := Team;
  Ev.I[1] := 1;
  Push(Ev);
end;

procedure Spawn(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeSpawn);
  Ev.Slot := Slot;
  Ev.I[0] := 255;
  Ev.I[1] := 255;
  Push(Ev);
end;

procedure Cap(Slot: LongInt);
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeFlag);
  Ev.Slot := Slot;
  Ev.I[0] := FLAG_SCORE;
  Ev.I[1] := TEAM_BRAVO;
  Push(Ev);
end;

procedure TickEv;
var
  Ev: TZSEvent;
begin
  Ev := NewEvent(zeTick);
  Ev.I[4] := 600;
  Ev.I[5] := GS_CTF;
  Ev.I[6] := 0;
  Push(Ev);
end;

{ a demo of the server as AutoRecord names it, begun Ago seconds before now }
function MakeDemo(const Map: AnsiString; Ago: LongInt): AnsiString;
var
  F: TFileStream;
  B: Byte;
begin
  Result := FormatDateTime('yyyy-mm-dd_hh-nn-ss', Now - Ago / 86400) + '_' + Map + '.sdm';
  F := TFileStream.Create(Demos + Result, fmCreate);
  try
    B := 0;
    F.WriteBuffer(B, 1);
  finally
    F.Free;
  end;
end;

function Has(const Name: AnsiString): Boolean;
begin
  Result := FileExists(Demos + Name);
end;

function ListText: AnsiString;
var
  L: TStringList;
begin
  Result := '';
  if not FileExists(Root + PathDelim + 'nickreg' + PathDelim + 'climb' + PathDelim + 'demo_caps.txt') then
    Exit;
  L := TStringList.Create;
  try
    L.LoadFromFile(Root + PathDelim + 'nickreg' + PathDelim + 'climb' + PathDelim + 'demo_caps.txt');
    Result := L.Text;
  finally
    L.Free;
  end;
end;

procedure StartEngine;
begin
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  Check('engine ready and writable', WaitReady and not Engine.IsReadOnly);
end;

{ a map starts, its demo is there, a second passes: the engine finds the demo }
procedure MapWithDemo(const Map, Demo: AnsiString);
begin
  MapAfter(Map);
  Settle;
  Sleep(2300);
  Inc(CurTick, 60);
  TickEv;
  Settle;
end;

var
  L: TStringList;
  Old, D1, D2, D3, D4, D5, Before: AnsiString;
begin
  Root := ExpandFileName('build' + PathDelim + 'test' + PathDelim + 'demo_clean_tmp');
  DeleteTree(Root);
  ForceDirectories(Root + PathDelim + 'script');
  Demos := Root + PathDelim + 'demos' + PathDelim;
  ForceDirectories(Demos);
  L := TStringList.Create;
  try
    L.Add('[Climb]');
    L.Add('Enabled = 1');
    L.Add('StartRadius = 0');
    L.Add('LinkServerDemos = 1');
    L.Add('DemoPath = demos/');
    L.Add('DemoKeepDays = 0');
    L.Add('DeleteDemosWithoutRuns = 1');
    L.Add('[Ranking]');
    L.Add('MinHumansForStats = 1');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  SetCurrentDir(Root);

  { a demo from before (the engine never saw it): it stays, however old and empty }
  Old := FormatDateTime('yyyy-mm-dd_hh-nn-ss', Now - 40) + '_climb_old.sdm';
  with TFileStream.Create(Demos + Old, fmCreate) do
    Free;
  StartEngine;
  CurTick := 0;

  { map 1: a capture without a timed run (no run names the demo) }
  D1 := MakeDemo('climb_one', 100);
  MapWithDemo('climb_one', D1);
  Join(1, 'Alice', 'S3001', TEAM_ALPHA);
  Spawn(1);
  Settle;
  Inc(CurTick, 100);
  Cap(1);
  Settle;
  Check('map 1: the capture is in the list of the demos seen', Pos(D1 + #9'1', ListText) > 0);

  { map 2: nobody captures; map 1's demo stays at the start of map 2 }
  D2 := MakeDemo('climb_two', 60);
  MapWithDemo('climb_two', D2);
  Check('map 2 starts: the demo of map 1 with a capture but no run stays', Has(D1));
  Check('map 2 starts: the demo nobody saw stays', Has(Old));
  Check('map 2: its demo is in the list without a capture', Pos(D2 + #9'0', ListText) > 0);

  { map 3: map 2's demo, seen whole without a capture, goes; the current one stays }
  D3 := MakeDemo('climb_three', 50);
  MapWithDemo('climb_three', D3);
  Check('map 3 starts: the demo of map 2, seen without a capture, is deleted', not Has(D2));
  Check('map 3 starts: the demo of map 1 with a capture and the one nobody saw stay', Has(D1) and Has(Old));
  Check('map 3: the demo the server records now stays', Has(D3));

  { a restart: the list holds; map 3's demo (seen, no capture) goes at the first map start }
  Engine.Free;
  Pushed := 0;
  StartEngine;
  D4 := MakeDemo('climb_four', 5);
  MapWithDemo('climb_four', D4);
  Check('after a restart: the demo of the last map before it, seen without a capture, is deleted', not Has(D3));
  Check('after a restart: the demo with a capture and the one nobody saw stay', Has(D1) and Has(Old) and Has(D4));
  Check('after a restart: the list forgot the deleted demos and kept the capture',
    (Pos(D2, ListText) = 0) and (Pos(D1 + #9'1', ListText) > 0));

  { a capture right after the map start, before the demo was found: the demo still counts it }
  D5 := MakeDemo('climb_five', 1);
  MapAfter('climb_five');
  Join(1, 'Alice', 'S3001', TEAM_ALPHA);
  Spawn(1);
  Inc(CurTick, 100);
  Cap(1);
  Settle;
  Check('a capture at once after the map start: the demo is found and has it', Pos(D5 + #9'1', ListText) > 0);

  { the demos folder cannot be read for a while: a map start in that time forgets no capture (GAME-07) }
  Check('the demos folder moved away', RenameFile(ExcludeTrailingPathDelimiter(Demos), Root + PathDelim + 'demos_away'));
  MapWithDemo('climb_six', '');
  RenameFile(Root + PathDelim + 'demos_away', ExcludeTrailingPathDelimiter(Demos));
  Check('a demos folder gone for a while: the list kept the captures', (Pos(D1 + #9'1', ListText) > 0) and
    (Pos(D5 + #9'1', ListText) > 0) and Has(D1));
  Engine.Free;

  { a server that saves nothing (its [MySQL] Engine is no engine) sees a demo from its start as well }
  L := TStringList.Create;
  try
    L.LoadFromFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
    L.Add('[MySQL]');
    L.Add('Engine = mysqll');
    L.SaveToFile(Root + PathDelim + 'script' + PathDelim + 'settings.ini');
  finally
    L.Free;
  end;
  Before := ListText;
  Pushed := 0;
  Engine := TZSEngine.Create(Root + PathDelim + 'script');
  Engine.Start;
  WaitReady;
  MapWithDemo('climb_seven', MakeDemo('climb_seven', 5));
  Check('nothing is saved: the list of the demos seen stays as it was', Engine.IsReadOnly and (Before <> '') and
    (ListText = Before));
  Engine.Free;

  if Failures > 0 then
  begin
    WriteLn(Failures, ' TEST(S) FAILED');
    Halt(1);
  end;
  WriteLn('ALL TESTS PASSED');
end.
