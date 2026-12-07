program test_demo_run;

{ test_demo_run <demo.sdm> <tape.txt> <out.sdm>: a run's demo cut by its tape (zs_demo.CutRunDemo), the tape
  given as lines "tick x y" (the server's ticks) and made a .zrep first }

{$mode objfpc}{$H+}

uses
  SysUtils, Classes, zs_demo, zs_fileio, zs_climb_replay;

var
  Demo, Zrep, Cut, Why: AnsiString;
  L, Parts: TStringList;
  F: TTapeFrameArray;
  Info: TZrepInfo;
  i, n: LongInt;
  FS: TFormatSettings;
begin
  if ParamCount < 3 then
  begin
    WriteLn('test_demo_run <demo.sdm> <tape.txt> <out.sdm>');
    Halt(2);
  end;
  if not ReadWholeFile(ParamStr(1), Demo) then
    Halt(1);
  FS := DefaultFormatSettings;
  FS.DecimalSeparator := '.';
  L := TStringList.Create;
  Parts := TStringList.Create;
  try
    L.LoadFromFile(ParamStr(2));
    SetLength(F, L.Count);
    n := 0;
    for i := 0 to L.Count - 1 do
    begin
      Parts.Delimiter := ' ';
      Parts.StrictDelimiter := True;
      Parts.DelimitedText := Trim(L[i]);
      if Parts.Count < 3 then
        Continue;
      FillChar(F[n], SizeOf(F[n]), 0);
      F[n].Tick := StrToInt(Parts[0]);
      F[n].X := StrToFloat(Parts[1], FS);
      F[n].Y := StrToFloat(Parts[2], FS);
      Inc(n);
    end;
    SetLength(F, n);
  finally
    Parts.Free;
    L.Free;
  end;
  FillChar(Info, SizeOf(Info), 0);
  Info.RunId := 17;
  Info.Ticks := F[High(F)].Tick - F[0].Tick;
  Info.StartTick := F[0].Tick;
  Info.MapName := 'test';
  Info.PlayerName := 'test';
  Zrep := ZrepEncode(Info, F);
  if not CutRunDemo(Demo, Zrep, Cut, Why) then
  begin
    WriteLn('no cut: ', Why);
    Halt(1);
  end;
  WriteFileAtomic(ParamStr(3), Cut, False);
  WriteLn('tape ', n, ' frames (ticks ', F[0].Tick, '-', F[High(F)].Tick, '), cut ', Length(Cut), ' bytes');
end.
