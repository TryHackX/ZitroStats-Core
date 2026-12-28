unit zs_testengine;

{ The engine of a test and the events it is given; a test without an engine needs zs_testkit only }

{$mode objfpc}{$H+}

interface

uses
  zs_types, zs_engine;

var
  Engine: TZSEngine;
  Pushed: LongInt;     { the events given to Engine }
  CurTick: LongInt;    { the tick they carry }

{ False: not ready after 20 seconds }
function WaitReady: Boolean;
procedure Push(Ev: TZSEvent);

implementation

uses
  SysUtils, zs_util;

function WaitReady: Boolean;
var
  T0: Int64;
begin
  T0 := MonoMs;
  while not Engine.IsReady do
  begin
    if MonoMs - T0 > 20000 then
      Exit(False);
    Sleep(5);
  end;
  Result := True;
end;

procedure Push(Ev: TZSEvent);
begin
  Ev.Tick := CurTick;
  Engine.PushEvent(Ev);
  Inc(Pushed);
end;

end.
