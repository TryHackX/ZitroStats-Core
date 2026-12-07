program test_climb_kits;
{$mode objfpc}{$H+}{$R+}
uses SysUtils, zs_climb_kits;
const med = 16; nade = 17;
var i, plan: LongInt;
procedure Check(const name: string; ok: Boolean);
begin
  if not ok then begin Writeln('FAIL ',name); Halt(1) end;
  Writeln('ok ',name);
end;
function Next: LongInt;
begin Result := KitControl(K_PLAN,0,0,0,0) end;
procedure Place(slot, origin: LongInt);
begin KitControl(K_PLACED,slot,origin,0,0) end;
procedure Point(id, style, x: LongInt);
begin KitControl(K_POINT,id,style,x,0) end;
procedure ObjectAt(id, style, x: LongInt);
begin KitControl(K_OBJECT,id,style,x,0) end;
begin
  KitControl(K_RESET,0,0,0,0);
  Point(12,med,120);
  Check('medical-only map keeps normal game supply',Next=0);
  Point(10,nade,100); Point(11,nade,110);
  ObjectAt(1,1,0); ObjectAt(2,2,0);
  Check('first grenade source',Next=10); Place(3,10);
  Check('second grenade source before extra copies',Next=11); Place(4,11);
  Check('medical source before extra copies',Next=12); Place(5,12);
  for i:=6 to 9 do begin plan:=Next; Check('extra at a grenade source',(plan=10) or (plan=11)); Place(i,plan) end;
  Check('three grenade kits and one medical kit are sufficient',Next=0);
  KitControl(K_PICKUP,3,nade,110,0);
  Check('displaced stock respawn goes back to its own point/slot',Next=10+256*3+65536*nade);
  KitControl(K_REMOVED,3,0,0,0); Place(3,10);
  KitControl(K_PICKUP,3,nade,98,0);
  Check('native respawn at its source needs no extra object',Next=0);
  KitControl(K_SCAN,0,0,0,0);
  for i:=1 to 90 do ObjectAt(i,1,0);
  Check('unrelated objects and recycled slots are protected',Next=0);
  KitControl(K_RESET,0,0,0,0);
  Point(1,nade,0); Point(2,med,100);
  for i:=1 to 88 do ObjectAt(i,2,0);
  Check('scarce slots: first grenade',Next=1); Place(89,1);
  Check('scarce slots: first medkit',Next=2); Place(90,2);
  Check('full server stops supplying extras',Next=0);
  KitControl(K_RESET,0,0,0,0);
  Point(1,nade,0); Point(2,med,100);
  for i:=1 to 88 do ObjectAt(i,2,0);
  ObjectAt(89,nade,0); ObjectAt(90,nade,0);
  plan:=Next;
  Check('full server can replace a surplus kit to supply the missing medkit',
    (plan mod 256=2) and ((plan div 256) mod 256 in [89,90]) and (plan div 65536=nade));
  KitControl(K_RESET,0,0,0,0);
  Point(4,nade,4); Point(5,nade,4);
  ObjectAt(1,nade,4); ObjectAt(2,nade,4);
  for i:=3 to 88 do ObjectAt(i,2,0);
  Check('overlapping map points each get a stock kit; two slots kept for gameplay',Next=0);
  KitControl(K_PICKUP,2,nade,300,0);
  Check('overlapping sources retain separate identities',Next=5+2*256+nade*65536);
  KitControl(K_RESET,0,0,0,0);
  Check('no stale kit or marker after a map change',Next=0);
  KitControl(K_RESET,0,0,0,0);
  Point(8,nade,20);
  for i:=1 to 89 do ObjectAt(i,1,0);
  ObjectAt(90,nade,800);
  Check('reload on a full map can rehome initial stock that fell from a ledge',
    Next=8+90*256+nade*65536);
end.
