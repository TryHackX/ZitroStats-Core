unit zs_eventqueue;

{$mode objfpc}{$H+}

interface

uses zs_types;

type
  PEventNode = ^TEventNode;
  TEventNode = record
    Next: Pointer;
    Event: TZSEvent;
  end;

  { Multiple producers, one consumer. The head is an empty sentinel owned by
    the consumer. Each producer alone publishes the link from its predecessor. }
  TEventQueue = class
  private
    FHead: PEventNode;
    FTail: Pointer;
    FCount: LongInt;
    {$ifdef linux}FWakeFD: LongInt;{$else}FWake: PRTLEvent;{$endif}
  public
    constructor Create;
    destructor Destroy; override;
    procedure Push(const E: TZSEvent);
    function Pop(out E: TZSEvent): Boolean;
    function Pending: LongInt;
    procedure Wake;
    procedure Wait(TimeoutMs: LongInt);
  end;

implementation

uses SysUtils, zs_service{$ifdef linux}, BaseUnix{$endif};

{$ifdef linux}
const EFD_CLOEXEC = $80000;  { Linux i386 eventfd ABI; absent from FPC 3.2.2 BaseUnix }
function eventfd(Initial: LongWord; Flags: LongInt): LongInt; cdecl; external 'c' name 'eventfd';
{$endif}

constructor TEventQueue.Create;
begin
  inherited Create;
  {$ifdef linux}
  FWakeFD := eventfd(0, O_NONBLOCK or EFD_CLOEXEC);
  if FWakeFD < 0 then raise EOSError.Create('Cannot create event queue notification');
  {$else}
  FWake := RTLEventCreate;
  {$endif}
  New(FHead);
  FHead^.Next := nil;
  FTail := FHead;
end;

destructor TEventQueue.Destroy;
var
  E: TZSEvent;
begin
  { All producers and the consumer have stopped. Also release records queued
    before a cancelled startup, without applying them to a partial database. }
  if FHead <> nil then begin
    while Pop(E) do
      if E.Kind = zeCommand then WipeString(E.S1);
    Dispose(FHead);
  end;
  {$ifdef linux}
  if FWakeFD >= 0 then fpClose(FWakeFD);
  {$else}
  if FWake <> nil then RTLEventDestroy(FWake);
  {$endif}
  inherited Destroy;
end;

procedure TEventQueue.Push(const E: TZSEvent);
var
  Node, Previous: PEventNode;
  WasEmpty: Boolean;
begin
  New(Node);
  Node^.Next := nil;
  Node^.Event := E;
  WasEmpty := InterlockedIncrement(FCount) = 1;
  Previous := InterlockedExchange(FTail, Pointer(Node));
  InterlockedExchange(Previous^.Next, Pointer(Node));
  { The consumer can reclaim Previous as soon as its link is visible. }
  if WasEmpty then Wake;
end;

function TEventQueue.Pop(out E: TZSEvent): Boolean;
var
  Node: PEventNode;
begin
  Node := InterlockedCompareExchange(FHead^.Next, nil, nil);
  if Node = nil then Exit(False);
  E := Node^.Event;
  Node^.Event := Default(TZSEvent);
  Dispose(FHead);
  FHead := Node;
  InterlockedDecrement(FCount);
  Result := True;
end;

function TEventQueue.Pending: LongInt;
begin
  Result := InterlockedCompareExchange(FCount, 0, 0);
end;

procedure TEventQueue.Wake;
{$ifdef linux}
var One: QWord;
{$endif}
begin
  {$ifdef linux}
  { A nonblocking notification avoids taking the pthread mutex of an RTL
    event on the game thread. An already signalled descriptor is sufficient. }
  One := 1;
  fpWrite(FWakeFD, One, SizeOf(One));
  {$else}
  RTLEventSetEvent(FWake);
  {$endif}
end;

procedure TEventQueue.Wait(TimeoutMs: LongInt);
{$ifdef linux}
var FD: TPollFD; Signals: QWord;
{$endif}
begin
  { Only the consumer reads FHead. New input between this check and the wait
    leaves a notification pending; timers also cover an interrupted signal. }
  if InterlockedCompareExchange(FHead^.Next, nil, nil) <> nil then Exit;
  {$ifdef linux}
  FD.fd := FWakeFD;
  FD.events := POLLIN;
  FD.revents := 0;
  if fpPoll(@FD, 1, TimeoutMs) > 0 then fpRead(FWakeFD, Signals, SizeOf(Signals));
  {$else}
  RTLEventWaitFor(FWake, TimeoutMs);
  {$endif}
end;

end.
