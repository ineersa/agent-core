# Background execution ownership

[Architecture](README.md) · [Usage](../docs/background-processes.md) · [Code mode](code-mode-and-scheduling.md)

## Bash: one launch, ownership transfer

`BashTool` starts one supervised shell process group. Foreground supervision is
private; accepted background work is visible through `/bg` and `bg_status`.
The same record/process changes ownership—backgrounding never launches a copy.

```mermaid
stateDiagram-v2
    [*] --> PrivateRunning: Bash launch
    PrivateRunning --> PrivateFinished: Exit / timeout / cancel
    PrivateRunning --> AcceptedRunning: Background request accepted
    PrivateFinished --> RetainedEvidence: Release handle with session + tool-call identity
    PrivateFinished --> Removed: Unscoped invocation cleanup
    RetainedEvidence --> Removed: One-day retention / permanent session deletion
    AcceptedRunning --> AcceptedFinished: Exit / explicit stop / deadline
    AcceptedRunning --> AcceptedFinished: Controller startup / shutdown stop
    AcceptedFinished --> Removed: One-day retention after receipt consumption / permanent deletion
    Removed --> [*]
```

Each record also carries a persisted `BackgroundProcessStatusEnum` value.
`ProcessStore` updates it as it observes the native process:

```mermaid
stateDiagram-v2
    state "running" as Running
    state "finished" as Finished
    state "finished (unclean)" as FinishedUnclean
    state "stopped" as Stopped
    [*] --> Running: Row inserted at launch
    Running --> Finished: Native exit, status read, log writer exited 0
    Running --> FinishedUnclean: Native exit, status unreadable or log writer failed
    Running --> Stopped: Stop request, or accepted job past its deadline
    Stopped --> Stopped: Exit observed, finished_at set
```

`stopped` without `finished_at` is shown as `stopping` by `bg_status`, and
`finished` with a non-zero exit code as `finished (exit code N)`; neither is a
stored value.

A direct model call can set `backgrounded: true`; the user can request backgrounding
of an eligible foreground call with Ctrl+B. Ctrl+B also offers eligible child-agent
and code-mode calls; those use the `BackgroundChild` and `BackgroundCodeMode`
commands, which the controller's `BackgroundBashHandler` routes to the child and
code-mode services instead of this Bash record path (see
[child agents](extensions-and-agents.md) and
[code mode](code-mode-and-scheduling.md#background-and-launch-evidence)). Both Bash
forms set the record's background request; the running `BashTool` loop then resolves and accepts it. The manager
validates the exact run, record and tool-call identity and rechecks completion and
cancellation before acceptance. If the process already finished, its ordinary
foreground result wins. Acceptance persists before returning the original call's
acknowledgement; the background deadline (explicit `timeout`, otherwise the
configured Bash maximum, if any) still applies. There is no `bg_start` tool. Child/direct
shell eligibility follows the native supervision policy rather than PID alone.

A code mode script's nested Bash may set `backgrounded: true` when the script
runs under a model turn. The nested context (depth 2, `programmaticOutput`) has
the script's run ID, the `code_mode` call's step ID and a deterministic call ID
derived from the invocation and its call ID. That call ID scopes the catalog
row, so the job is an ordinary session-owned record: acceptance, `bg_status`,
`/bg`, completion polling, the receipt keyed by record ID, session shutdown and
retention apply unchanged. The worker launches the job in its own process
group, so script exit, cancellation, timeout and workspace cleanup do not stop
it. A standalone or scheduled script has no step ID and is refused before
launch. Other nested contexts keep the top-level-only refusal.

Known gap: if the worker dies after a nested background launch but before
acceptance, broker redelivery of the same call recovers the same native process
from its sidecars only while the script is still alive. Once the script has
exited or timed out, `CodeModeCallRequestHandler` refuses the redelivered request
before Bash runs, so the unaccepted job is invisible to `bg_status` and runs
until the configured Bash maximum or session shutdown stops it. A top-level call
is replayed by its tool batch instead.

```mermaid
sequenceDiagram
    participant TUI as TUI Ctrl+B
    participant Ctl as Controller BackgroundBashHandler
    participant RC as run_control
    participant Bash as BashTool on tool consumer
    participant Store as ProcessStore row + sidecars
    participant Poller as Controller completion poller
    Bash->>Store: start(): launch once, insert row
    alt backgrounded true
        Bash->>Store: Row inserted with background_requested
    else Ctrl+B on a foreground call
        TUI->>Ctl: UserCommand BackgroundBash with record and tool-call IDs
        Ctl->>RC: RequestBashBackgroundDTO
        RC->>Store: RequestBashBackgroundHandler sets request under run lock
    end
    Bash->>Store: Poll sees request, accept under sidecar lock
    Bash-->>RC: PID / log acknowledgement as the call result
    Store->>Store: Wrapper writes exit status and output
    Poller->>Store: Observe accepted completion
    Poller->>RC: DeliverBackgroundCompletionDTO
    RC->>RC: BackgroundCompletionRunHandler queues completion message for the owner
```

If the controller rejects the request, or `RequestBashBackgroundHandler` finds the
call ineligible, the TUI receives a protocol error on the runtime event
stream instead of a second reply channel. A completion for a child run that has
already finished is forwarded to the root session's mailbox.

`bg_status` resolves accepted Bash records for the current session. It cannot list
or stop private foreground supervision or arbitrary host PIDs. Stop validates owned
process-group evidence before TERM, then escalates after the configured grace if
still necessary. Missing/unverifiable evidence is not permission to signal.

## Cleanup owners

Sidecar locks hash the canonical parent directory plus the exact native basename,
not a raw project-path spelling and not the possibly absent file's realpath.
Canonical callers retain the same key bytes as older versions. Native wrapper
ownership markers and persisted-path lookups use that canonical location too;
duplicate persisted identities refuse ownership rather than choosing a row.

The cleanup and recovery passes process their bounded candidates in chunks of at most 64
keys to limit simultaneously held lock-file descriptors. Each chunk acquires
its available subset, rechecks eligibility by candidate IDs, and streams one
catalog-reference snapshot under those locks. Only that locked subset may be
processed; the locks remain held through file removal and bulk metadata writes
and are released before the next chunk. Busy candidates do not block free ones.
Chunks without acquired locks skip the catalog read.

- Invocation cleanup releases the local native handle. When session and tool-call
  identity exist, foreground PID/status/log sidecars remain as replay evidence;
  release does not delete them or expose private work through `bg_status`.
  Unscoped launches instead delete their exact owned sidecars.
- Controller startup (after acquiring its session owner lock) and shutdown clean
  recorded parent/child scopes by stopping owned groups
  (`BackgroundProcessControllerSessionLifecycleListener`). Scoped rows and native
  sidecars remain as replay evidence until retention or permanent session deletion.
- `BackgroundProcessCleanupTask` runs every 300 seconds, passively selecting at
  most 500 terminal Bash records older than one day. Accepted jobs additionally
  require consumed completion receipts. It rechecks eligibility under the exact
  nonblocking sidecar lock and deletes PID, status, log, then row; it never probes
  PIDs or changes status. Code-mode rows, orphan files and running rows are excluded.
  Bounded evidence intentionally permits same-intent re-execution if a result was
  not committed before a crash and the session is repaired only after retention.
- `BackgroundProcessRecoveryTask` separately examines at most 500 rows (unfinished
  Bash and code-mode share the budget) and 500 unsorted directory entries every
  300 seconds. Exact Bash identities
  and normal two-field drained-writer markers are mandatory; every existing
  sidecar must be older than one day. Under the project-local sidecar lock it
  rechecks each row, records positive Bash exits without PID observation, and
  leaves deletion to retention. Rowless exact sets are deleted only when no row
  references any sibling. Recovery and retention conservatively keep sets whose
  native sibling basenames appear in another row, including aliased directory
  spellings, without resolving symlinks. Carried positions affect progress only;
  busy locks, unknown files and ambiguous evidence remain. Database contention
  aborts the page rather than multiplying busy waits across all candidates.
- Native sidecar locks keep their canonical keys and dedicated project FlockStore,
  with exclusive removal on release. The Symfony lock mode validates the inode after
  acquisition, so a waiter cannot keep a holder's unlinked inode. `NativeSidecarLockPruneTask` scans at
  most 500 direct entries of `.hatfield/locks/bash-sidecars` every 300 seconds.
  It acquires at most one lock at a time and unlinks while holding it after
  rechecking inode, type, size and age (at least one day). Symfony's truncated,
  hashed filenames cannot be mapped back to a job, so pruning cannot check for
  catalog rows or process sidecars. This cooperates with new lock acquirers; it
  does not protect against arbitrary filesystem mutation.
- Accepted Bash jobs can outlive a turn and worker recycling. They do not survive
  session-controller shutdown as a supported service.
- Code-mode scripts are separate native processes with their own catalog rows,
  independent of the worker that launched them; nested calls reach any shared tool
  slot over the session broker. Backgrounding a script changes its deferred
  metadata, not the process. `CodeModeProcessSessionLifecycleListener` fences and
  stops them at controller start and shutdown. `ProcessStore` classifies observed
  foreground exits as terminal without inventing background-start/end events;
  `started_at` remains a notification claim and `finished_at` a launch fence.
  The recovery pass silently classifies unclaimed foreground exits, regardless of
  marker age. Its guarded write excludes claimed starts and deferred background
  admissions; only the owner publishes background observations. The host bridge uses `exec` for PHP, so the wrapper's
  one-field wait marker (canonical decimal 0–127 followed by LF) proves the
  immediate PHP process exited, not that inherited output descriptors drained.
  Maintenance never probes or signals a PID. Once status-file mtime is strictly
  older than seven days, it can remove the exact `code-mode-<run hash>-<invocation hash>` native
  siblings and the catalog row. It removes PID, log, catalog row, then status so
  interrupted retirement retains the native proof. Deferred calls need matching Completed
  metadata and, if backgrounded there, a consumed receipt keyed by deferred ID;
  standalone launches need their retirement fence and no contradictory deferred metadata. Rowless exact sets need no
  metadata but cannot have any sibling references. Recovery shares the bounded
  row and directory scans and rechecks under the nonblocking sidecar lock.
  Descendant writes do not extend retention and late output may be lost. Deferred
  metadata, receipts, workspaces, replies, attachments and canonical results are
  outside this deletion. To avoid permanent dead-owner backlog, retirement does
  not wait for an owner to observe an exit after completion and receipt
  consumption; in that rare case a live owner may retain a stale running indicator.
  Existing owner lifecycle handles workspace cleanup; once a catalog row is removed,
  any leftover temporary workspace is subject to the host’s temporary-file policy
  (for example, a 30-day age policy that activity may defer). See
  [code mode](code-mode-and-scheduling.md#background-and-launch-evidence).
- Background child calls use durable deferred supervision and later handoff
  delivery, not Bash process records. See [child agents](extensions-and-agents.md).

Cancel before Bash background acceptance stops foreground work; acceptance first
releases foreground ownership and preserves the accepted job. These checks do not
promise exactly-once signals or rollback. Never clean unrelated/root-owned
processes or manually signal active `HATFIELD_SESSION_ID` workers.

Sources: [BashTool](../src/CodingAgent/Tool/BashTool.php),
[BackgroundProcessManager](../src/CodingAgent/Tool/BackgroundProcessManager.php),
[ProcessStore](../src/CodingAgent/Tool/BackgroundProcess/ProcessStore.php),
[BackgroundProcessCleanupTask](../src/CodingAgent/Tool/BackgroundProcessCleanupTask.php),
[BackgroundProcessRecoveryTask](../src/CodingAgent/Tool/BackgroundProcessRecoveryTask.php),
[status enum](../src/CodingAgent/Entity/BackgroundProcessStatusEnum.php),
[background request handler](../src/CodingAgent/Application/BackgroundProcess/RequestBashBackgroundHandler.php),
[Ctrl+B listener](../src/Tui/Listener/BackgroundBashInputListener.php),
[completion poller](../src/CodingAgent/Runtime/Controller/BackgroundProcessCompletionPoller.php),
[completion delivery](../src/CodingAgent/Application/BackgroundCompletion/BackgroundCompletionRunHandler.php),
[lifecycle cleanup](../src/CodingAgent/Runtime/Controller/BackgroundProcessControllerSessionLifecycleListener.php),
[controller background command handler](../src/CodingAgent/Runtime/Controller/CommandHandler/BackgroundBashHandler.php),
[background request service](../src/CodingAgent/Tool/BashBackgroundRequestService.php).
