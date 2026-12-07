program test_demo;

{ test_demo <demo.sdm> <run.zrep> <out.sdm>: the run's demo cut out (zs_demo.CutRunDemo);
  test_demo <demo.sdm> <num> <from> <to> <out.sdm>: one player of a stretch (CutDemoPlayer) }

{$mode objfpc}{$H+}

uses
  SysUtils, Classes, zs_demo, zs_fileio;

var
  Demo, Zrep, Cut, Why: AnsiString;
  Ok: Boolean;
  Outp: AnsiString;
begin
  if ParamCount < 3 then
  begin
    WriteLn('test_demo <demo.sdm> <run.zrep> <out.sdm> | <demo.sdm> <num> <from> <to> <out.sdm>');
    Halt(2);
  end;
  if not ReadWholeFile(ParamStr(1), Demo) then
  begin
    WriteLn('cannot read ', ParamStr(1));
    Halt(1);
  end;
  if ParamCount >= 5 then
  begin
    Ok := CutDemoPlayer(Demo, StrToInt(ParamStr(2)), StrToInt(ParamStr(3)), StrToInt(ParamStr(4)), Cut, Why);
    Outp := ParamStr(5);
  end
  else
  begin
    if not ReadWholeFile(ParamStr(2), Zrep) then
    begin
      WriteLn('cannot read ', ParamStr(2));
      Halt(1);
    end;
    Ok := CutRunDemo(Demo, Zrep, Cut, Why);
    Outp := ParamStr(3);
  end;
  if not Ok then
  begin
    WriteLn('no cut: ', Why);
    Halt(1);
  end;
  if not WriteFileAtomic(Outp, Cut, False) then
  begin
    WriteLn('cannot write ', Outp);
    Halt(1);
  end;
  WriteLn('cut ', Length(Cut), ' bytes -> ', Outp);
end.
