unit zs_replay_reader;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, zs_climb_replay, zs_climb_show;

type
  TReplayRead = record
    Run, Epoch, TrailSpacing, RunTicks, Mode: LongInt;
    FileName, DemoName, MapName: AnsiString;
  end;

  TReplayData = record
    Job: TReplayRead;
    Frames: TTapeFrameArray;
    Path, Dots: TRacePath;
    Mode: LongInt;
  end;

  { A single outstanding read bounds memory. The engine retains the latest requests
    for each consumer and chooses which run to submit once the result is collected. }
  TReplayReader = class(TThread)
  private
    FLock: TRTLCriticalSection;
    FWake: PRTLEvent;
    FJob: TReplayRead;
    FData: TReplayData;
    FReady: Boolean;
  protected
    procedure Execute; override;
  public
    constructor Create;
    destructor Destroy; override;
    procedure Submit(const Job: TReplayRead);
    function Take(out Data: TReplayData): Boolean;
  end;

implementation

uses
  zs_fileio, zs_util, zs_demo;

procedure LoadReplay(const Job: TReplayRead; var Data: TReplayData);
var
  Raw: AnsiString;
  Info: TZrepInfo;
  Frames, Motion: TTapeFrameArray;
  Step: LongInt;
begin
  if ReadWholeFile(Job.FileName, Raw, ZREP_MAX_BYTES) and
     ZrepDecode(Raw, Info, Frames) and (Length(Frames) >= 2) and
     (Info.RunId = Job.Run) and SameText(Info.MapName, Job.MapName) then
    Data.Mode := Info.Mode
  else
  begin
    Frames := nil;
    Data.Mode := Job.Mode;
  end;
  Raw := '';
  if (Length(Frames) > 1) and (Job.RunTicks > 0) and
     ((Info.Mode <> Job.Mode) or (Info.Ticks <> Job.RunTicks)) then Exit;
  if (Job.DemoName <> '') and ReadWholeFile(Job.DemoName, Raw, ZREP_MAX_BYTES) then
    try
      DemoRunMotion(Raw, Job.MapName, Job.RunTicks, Frames, Motion);
    except
      Motion := nil;
    end;
  Raw := '';
  if Length(Frames) >= 2 then Data.Frames := TapeSmoothed(Frames)
  else Data.Frames := Motion;
  if Length(Data.Frames) < 2 then Exit;
  { Keep ordinary tracks at one point per tick. Long gaps need no dense allocation. }
  Step := 1 + (Data.Frames[High(Data.Frames)].Tick - Data.Frames[0].Tick) div ZREP_MAX_FRAMES;
  Data.Path := ClimbRacePath(Data.Frames, Step, Job.Run);
  if Job.TrailSpacing > 0 then Data.Dots := ClimbTrailDots(Data.Path, Job.TrailSpacing);
  if Length(Motion) >= 2 then Data.Frames := Motion;
end;

constructor TReplayReader.Create;
begin
  inherited Create(True);
  InitCriticalSection(FLock);
  FWake := RTLEventCreate;
  Start;
end;

destructor TReplayReader.Destroy;
begin
  Terminate;
  RTLEventSetEvent(FWake);
  WaitFor;
  RTLEventDestroy(FWake);
  DoneCriticalSection(FLock);
  inherited Destroy;
end;

procedure TReplayReader.Submit(const Job: TReplayRead);
begin
  EnterCriticalSection(FLock);
  try
    FJob := Job;
  finally
    LeaveCriticalSection(FLock);
  end;
  RTLEventSetEvent(FWake);
end;

function TReplayReader.Take(out Data: TReplayData): Boolean;
begin
  EnterCriticalSection(FLock);
  try
    Result := FReady;
    if Result then
    begin
      Data := FData;
      FData := Default(TReplayData);
      FReady := False;
    end;
  finally
    LeaveCriticalSection(FLock);
  end;
end;

procedure TReplayReader.Execute;
var
  Data: TReplayData;
begin
  GuardWorkerThread;
  while not Terminated do
  begin
    RTLEventWaitFor(FWake);
    if Terminated then Exit;
    EnterCriticalSection(FLock);
    try
      Data.Job := FJob;
    finally
      LeaveCriticalSection(FLock);
    end;
    try
      LoadReplay(Data.Job, Data);
    except
      Data.Frames := nil;
      Data.Path.P := nil;
    end;
    EnterCriticalSection(FLock);
    try
      FData := Data;
      FReady := True;
    finally
      LeaveCriticalSection(FLock);
    end;
    Data := Default(TReplayData);
  end;
end;

end.
