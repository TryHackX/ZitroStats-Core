unit zs_climb_kits;
{$mode objfpc}{$H+}
interface

{ Game-thread calls only. A point is the original PMS spawn index, also when two
  spawns share coordinates. The slot of a collected kit survives Soldat's respawn. }
const
  K_RESET = 0; K_POINT = 1; K_SCAN = 2; K_OBJECT = 3;
  K_PLAN = 4; K_PLACED = 5; K_PICKUP = 6; K_REMOVED = 7;
function KitControl(Op, Id, Value, X, Y: LongInt): LongInt;

implementation
const
  Nade = 17; Med = 16; Slots = 90; MaxPoints = 255; SpareSlots = 2;
type
  TPoint = record Style, X, Y: LongInt end;
  TSlot = record Style, X, Y, Origin, StockStyle: LongInt; Picked: Boolean end;
var
  Points: array[1..MaxPoints] of TPoint;
  Objects: array[1..Slots] of TSlot;
  HasNades, FirstScan: Boolean;
  Cursor: LongInt;

function Plan: LongInt;
var
  Count: array[1..MaxPoints] of LongInt;
  i, p, j, nearest, free, level, target, donor, maxCount: LongInt;
  dx, dy, distance, best: Int64;
begin
  Result := 0;
  if not HasNades then Exit;
  FillChar(Count, SizeOf(Count), 0);
  free := 0;
  for i := 1 to Slots do
    with Objects[i] do begin
      if Style = 0 then Inc(free);
      if StockStyle <> Style then StockStyle := 0;
      if (Origin <> 0) and (Points[Origin].Style <> Style) then begin
        Origin := 0;
        Picked := False;
      end;
      if Origin <> 0 then Inc(Count[Origin]);
    end;
  for i := 1 to Slots do
    with Objects[i] do begin
      if not (Style in [Med,Nade]) then Continue;
      if Origin = 0 then begin
        { Adopt existing stock close to its marker, allowing for the engine's
          spawn jitter. Never guess the origin from the collecting player. }
        best := High(Int64);
        nearest := 0;
        for p := 1 to MaxPoints do
          if Points[p].Style = Style then begin
            dx := Int64(X) - Points[p].X;
            dy := Int64(Y) - Points[p].Y;
            if (Abs(dx) > 16) or (Abs(dy) > 16) then Continue;
            distance := dx*dx + dy*dy;
            if (distance < best) or ((distance = best) and (Count[p] < Count[nearest])) then begin
              nearest := p;
              best := distance;
            end;
          end;
        Origin := nearest;
        if Origin <> 0 then Inc(Count[Origin]);
      end;
      if Picked and (Origin <> 0) then begin
        { Stock Respawn chose a fresh random marker before OnKitPickup. Move
          that very slot back, unless Soldat already put it at its own origin. }
        if (Abs(Int64(X)-Points[Origin].X) > 8) or (Abs(Int64(Y)-Points[Origin].Y) > 8) then
          Exit(Origin + 256*i + 65536*Style);
        Picked := False;
      end;
    end;
  for level := 1 to 3 do begin
    target := 0;
    for j := 0 to MaxPoints-1 do begin
      p := 1 + (Cursor+j) mod MaxPoints;
      if ((Points[p].Style = Nade) or ((level = 1) and (Points[p].Style = Med))) and
         (Count[p] < level) then begin target := p; Break end;
    end;
    if target = 0 then Continue;
    { When SC3 starts mid-map, stock can already have fallen away from a
      marker. Rehome initial unassigned kits before consuming free slots.
      Items introduced by other scripts after the first snapshot stay alone. }
    for i := 1 to Slots do
      if (Objects[i].Origin = 0) and (Objects[i].StockStyle = Points[target].Style) then
        Exit(target + 256*i + 65536*Objects[i].Style);
    if (level = 1) and (free = 0) then
      for i := 1 to Slots do
        if (Objects[i].Origin = 0) and (Objects[i].StockStyle <> 0) then
          Exit(target + 256*i + 65536*Objects[i].Style);
    if (free > SpareSlots) or ((level = 1) and (free > 0)) then Exit(target);
    { Rebalance surplus across existing sources even when no slot is free. }
    donor := 0;
    maxCount := level;
    for i := 1 to Slots do begin
      p := Objects[i].Origin;
      if p = 0 then Continue;
      if Count[p] > maxCount then begin donor := i; maxCount := Count[p] end;
    end;
    if donor <> 0 then Exit(target + 256*donor + 65536*Objects[donor].Style);
    Exit;
  end;
end;

function KitControl(Op, Id, Value, X, Y: LongInt): LongInt;
var i: LongInt;
begin
  Result := 0;
  case Op of
    K_RESET: begin
      FillChar(Points, SizeOf(Points), 0);
      FillChar(Objects, SizeOf(Objects), 0);
      Cursor := 0; HasNades := False; FirstScan := True;
    end;
    K_POINT: if (Id in [1..MaxPoints]) and (Value in [Med,Nade]) then begin
      Points[Id].Style := Value; Points[Id].X := X; Points[Id].Y := Y;
      HasNades := HasNades or (Value = Nade);
    end;
    K_SCAN: for i := 1 to Slots do Objects[i].Style := 0;
    K_OBJECT: if Id in [1..Slots] then begin
      Objects[Id].Style := Value; Objects[Id].X := X; Objects[Id].Y := Y;
      if FirstScan and (Value in [Med,Nade]) then Objects[Id].StockStyle := Value;
    end;
    K_PLAN: begin FirstScan := False; Result := Plan end;
    K_PLACED: if (Id in [1..Slots]) and (Value in [1..MaxPoints]) then begin
      Objects[Id].Origin := Value;
      Objects[Id].Style := Points[Value].Style;
      Objects[Id].X := Points[Value].X; Objects[Id].Y := Points[Value].Y;
      Objects[Id].Picked := False;
      Cursor := Value;
    end;
    K_PICKUP: if Id in [1..Slots] then
      if Objects[Id].Origin <> 0 then begin
        Objects[Id].Picked := Points[Objects[Id].Origin].Style = Value;
        Objects[Id].X := X; Objects[Id].Y := Y;
        if Objects[Id].Picked then Result := Objects[Id].Origin;
      end;
    K_REMOVED: if Id in [1..Slots] then FillChar(Objects[Id], SizeOf(TSlot), 0);
  end;
end;
end.
