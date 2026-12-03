program db_smoke;
{ Minimal host for the released native library. Used by installer_database.py. }
{$mode objfpc}{$H+}
uses {$ifdef unix}cthreads,{$endif} SysUtils, DynLibs;

type
  TIntFunc = function: LongInt; cdecl;
  TInit = function(Dir: PChar; Version: LongInt): LongInt; cdecl;
  TShutdown = procedure; cdecl;
  TFrame = function(Tick: LongInt): LongInt; cdecl;
  TMap = procedure(Name: PChar; Style, Score, Time, Flags, Tick: LongInt); cdecl;
  TJoin = procedure(Slot: LongInt; Name, Steam, Hwid, IP: PChar; Team, Human, Admin, Tick: LongInt); cdecl;

var
  Lib: TLibHandle;
  Version, Ready: TIntFunc;
  Init: TInit;
  Shutdown: TShutdown;
  Frame: TFrame;
  Map: TMap;
  Join: TJoin;
  N: LongInt;
  Dir: AnsiString;
begin
  Dir := ExpandFileName(ParamStr(1));
  Lib := LoadLibrary(Dir + PathDelim + 'zitrostats_dll.' + SharedSuffix);
  if Lib = NilHandle then Halt(2);
  Version := TIntFunc(GetProcedureAddress(Lib, 'ZS_Get_Api_Version'));
  Init := TInit(GetProcedureAddress(Lib, 'ZS_Init'));
  Ready := TIntFunc(GetProcedureAddress(Lib, 'ZS_Is_Ready'));
  Shutdown := TShutdown(GetProcedureAddress(Lib, 'ZS_Shutdown'));
  Frame := TFrame(GetProcedureAddress(Lib, 'ZS_Frame'));
  Map := TMap(GetProcedureAddress(Lib, 'ZS_Ev_Map_After'));
  Join := TJoin(GetProcedureAddress(Lib, 'ZS_Ev_Join'));
  if Init(PChar(Dir), Version()) <> Version() then Halt(3);
  for N := 1 to 1000 do
  begin
    if Ready() = 1 then Break;
    Sleep(10);
  end;
  if Ready() <> 1 then Halt(4);
  Map('ctf_InstallerTest', 3, 10, 15, 0, 0);
  Join(1, 'InstallerTest', 'S112233', 'HWFixture', '127.0.0.1', 1, 1, 1, 0);
  for N := 1 to 960 do
  begin
    Frame(N);
    Sleep(12);
  end;
  Shutdown();
  UnloadLibrary(Lib);
end.
