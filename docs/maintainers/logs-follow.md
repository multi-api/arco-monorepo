Decision: LIVE_TAIL

# `arco logs --follow`: Live Tail or polling

- Date: 2026-10-15
- AWS SDK for PHP: 3.401.1
- Spike: `tests/Unit/Logs/LiveTailSpikeTest.php` (milestone 2, Task 1)

## Evidence

- Recorded session parsed into sessionStart / sessionUpdate (2 events) / heartbeat: PASS
- First event yielded before the stream ends (incremental reading): PASS
- Short reads (3-byte chunks) parsed through FullReadStream: PASS
- Short reads without FullReadStream: FAIL with "Message checksum mismatch" (the wrapper is required)
  - Later (SDK 3.416.0, 2026-12-28): the SDK reads short reads in full by itself, so the wrapper is no longer needed
    for the checksum; Arco keeps it for its stop callback and idle deadline.
- SessionTimeoutException surfaces as EventStreamDataException: PASS
- Live check against AWS: NOT RUN (pending a controller-run check, ruling R14)

## Consequences

- LIVE_TAIL: `arco logs --follow` uses StartLiveTail through `FullReadStream::wrap()` on the existing log
  groups and falls back to polling FilterLogEvents every 2 s on AccessDenied, LimitExceeded,
  InvalidOperation or ResourceNotFound.
