program bench_climb;

{ Compare the native marker/HUD path without a client, physics, SC3 or disk I/O.
  Run against each source tree with the same compiler options. Times are microseconds per tick. }
{$mode objfpc}{$H+}

uses
  SysUtils, Math, zs_climb_replay, zs_climb_show, zs_util;

const
  SAMPLES = 7200;

procedure Measure(Players: LongInt; Trail: Boolean);
var
  F: TTapeFrameArray;
  Path, Dots, Empty: TRacePath;
  Tick, Slot, k, Bucket, Peak, Marks: LongInt;
  Started: Int64;
  Histogram: array[0..65535] of LongInt;

  function Percentile(Pct: LongInt): LongInt;
  var
    i, Seen: LongInt;
  begin
    Seen := 0;
    for i := 0 to High(Histogram) do
    begin
      Inc(Seen, Histogram[i]);
      if Seen * 100 >= SAMPLES * Pct then Exit(i);
    end;
    Result := Peak;
  end;

begin
  ShowForgetAll;
  Empty := Default(TRacePath);
  for Slot := 1 to 32 do ShowForget(Slot);
  SetLength(F, 3600);
  for k := 0 to High(F) do
  begin
    F[k].Tick := 1000 + k;
    F[k].X := k * 2;
    F[k].Y := 100 * Sin(k / 120);
  end;
  Path := ClimbRacePath(F, 1, 1);
  Dots := ClimbTrailDots(Path, 8);
  ShowSetGhost(F);
  for Slot := 1 to Players do
  begin
    ShowSetHud(Slot, True, True, 0, 0, 'PURE', 'PB 0:59.983');
    ShowSetRace(Slot, MARK_WR, Path);
    if Trail then ShowSetTrail(Slot, MARK_WR, Dots)
    else ShowSetTrail(Slot, 0, Empty);
  end;
  FillChar(Histogram, SizeOf(Histogram), 0);
  Peak := 0;
  Marks := 0;
  for Tick := 1 to SAMPLES + 120 do
  begin
    Started := MicroNow;
    ShowTick(Tick);
    for Slot := 1 to Players do
    begin
      k := (Tick + Slot * 29) mod Length(F);
      ShowFrame(Slot, Tick, F[k].X, F[k].Y, True, True, 0);
    end;
    Bucket := Max(Int64(0), MicroNow - Started);
    if Tick > 120 then
    begin
      Inc(Histogram[Min(Bucket, High(Histogram))]);
      Peak := Max(Peak, Bucket);
      Inc(Marks, ShowMarkCount);
    end;
  end;
  WriteLn(Format('%d,%d,%d,%d,%d,%d,%d', [Players, Ord(Trail), Percentile(50), Percentile(95), Percentile(99), Peak, Marks]));
end;

var
  Slots: LongInt;
begin
  WriteLn('slots,trail,p50_us,p95_us,p99_us,max_us,marks');
  for Slots in [1, 16, 32] do
  begin
    Measure(Slots, False);
    Measure(Slots, True);
  end;
end.
