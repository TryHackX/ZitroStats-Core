program test_demo_motion;

{$mode objfpc}{$H+}

uses SysUtils, zs_demo, zs_climb_replay;

function Packet(M: AnsiString): AnsiString;
var
  W: Word;
begin
  W := DemoCheck(M);
  Move(W, M[2], 2);
  W := Length(M);
  Result := AnsiChar(W and 255) + AnsiChar(W shr 8) + M;
end;

function Delta(Slot: Byte; X: Single): AnsiString;
var
  M: AnsiString;
  V: Single;
begin
  M := StringOfChar(#0, 27);
  M[1] := #$15;
  M[4] := AnsiChar(Slot);
  Move(X, M[5], 4);
  V := 2.5;
  Move(V, M[13], 4);
  M[21] := #2;
  M[23] := #128;
  Result := Packet(M);
end;

function Major(Slot, Stance: Byte): AnsiString;
var
  M: AnsiString;
begin
  M := StringOfChar(#0, 32);
  M[1] := #$29;
  M[4] := AnsiChar(Slot);
  M[26] := AnsiChar(Stance);
  Result := Packet(M);
end;

procedure Check(Ok: Boolean; const What: string);
begin
  if not Ok then begin WriteLn('FAIL ', What); Halt(1); end;
end;

var
  Source, List: AnsiString;
  F: TTapeFrameArray;
  T: Integer;
begin
  List := #$10#0#0 + 'ctf_test' + StringOfChar(#0, 16);
  Source := #0#0#0 + Packet(List) + Packet(#$2B#0#0#2);
  for T := 0 to 94 do
  begin
    case T of
      30: Source := Source + Delta(2, 10) + Delta(1, 1000);
      32: Source := Source + Major(2, 4) + Delta(2, 20) + Delta(2, 21);
      34: Source := Source + Major(2, 1) + Delta(2, 30);
    end;
    if T < 94 then Source := Source + #1#0;
  end;
  Check(DemoRunMotion(Source, 'ctf_test', 4, nil, F), 'native cut without a tape');
  Check(Length(F) = 5, 'timing');
  Check((F[0].Pad = SDM_UPDATE) and (F[0].X = 10) and (F[0].VX = 2.5) and
    (F[0].Keys = 2) and (F[0].AimX = 110), 'first recorded state and selected runner');
  Check((F[1].Pad = SDM_PREDICT) and (F[1].Tick = 1), 'no synthetic update');
  Check((F[2].Pad = SDM_UPDATE) and (F[2].X = 21), 'order within a tick');
  Check((F[2].State and (TF_SDM_STANCE or TF_PRONE)) = (TF_SDM_STANCE or TF_PRONE), 'prone snapshot before delta in the same tick');
  Check((F[3].State and TF_SDM_STANCE = 0) and (F[4].State and TF_SDM_STANCE <> 0) and (F[4].State and TF_PRONE = 0), 'only a new stance snapshot reconciles posture');
  Check((F[4].Tick = 4) and (F[4].X = 30), 'last original sample');
  Check(not DemoRunMotion(Source, 'ctf_other', 4, nil, F), 'wrong map');
  Check(not DemoRunMotion(Source + Packet(#$2B#0#0#1), 'ctf_test', 4, nil, F), 'ambiguous camera');
  WriteLn('OK native demo motion');
end.
