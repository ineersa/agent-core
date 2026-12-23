# State and recovery

[Architecture](README.md) · [Session runtime details](session-runtime.md)

## Application database startup

Startup uses `ApplicationMigrationExecutor` to apply an explicit, ordered list
of application migrations before session catalog recovery. It avoids runtime
filesystem discovery and the Doctrine console command in packaged builds.
Session queue databases are owned separately by the broker.

Runtime schema evolution is forward-only. Removing tool batch/deferred concurrency
columns preserves existing rows and indexes through a generated rebuild. Its generated
down SQL is not a supported populated-database rollback: the former non-null batch cap
has no recoverable value or default. Roll back deployment with a matching database
backup instead of invoking migration down on live data.

Doctrine's `DependencyFactory::fromConnection()` with
`Configuration::addMigrationClass()` can use the application's existing DBAL
connection and load the application migration classes from both a Box PHAR and its
fused Linux x86-64 binary. A replacement must normalize existing bare version entries
to fully qualified class names; qualified entries take precedence over duplicate bare
ones, and unrelated versions stay intact.

The custom executor remains in use: a migration runner swap also has to cover
the metadata transition and concurrent startup. The current executor takes no
cross-process lock: it checks `doctrine_migration_versions` for each migration and runs
each in its own transaction, so two processes starting on the same database are not
serialized. Two independently computed Doctrine plans attempted the same DDL;
the second failed even though execution was ordered. Serializing planning and
execution with a per-database lock let
the contender plan after the first commit and skip the already-applied
migration. A replacement must also protect metadata initialization and
normalization with that lock. In SQLite, Doctrine's per-migration transactions
preserved earlier DDL and version records after a later migration failed, as
the custom executor does. `all_or_nothing` instead rolled back both migrations;
the separately initialized metadata table remained. A replacement should
retain per-migration commits unless that behavior change is intentional.
The CLI configuration in `config/packages/doctrine_migrations.yaml` sets
`all_or_nothing: true`; a runtime replacement must explicitly request
per-migration transactions rather than inherit that setting, unless it
intentionally adopts all-or-nothing rollback.

## Commit order and authority

`events.jsonl` is canonical. `RunState` is the run-control owner's reconstructed
working state; operational database rows are bounded coordination projections,
not a second conversation store. There is no `state.json` authority.

```mermaid
sequenceDiagram
    participant Owner as run_control
    participant Processor as RunMessageProcessor
    participant Handler as Run message handler
    participant Commit as RunCommit
    participant Log as events.jsonl + transition journal
    participant Projection as Operational projection / owner memory
    participant Final as TransitionFinalizer
    participant Bus as Message buses
    Owner->>Processor: Command or result (pending transition already recovered)
    Processor->>Processor: Run lock, assert no unfinished transition
    Processor->>Handler: handle(message, state)
    alt Stale or already completed
        Handler-->>Processor: No next state (no-op)
    else Valid transition
        Handler-->>Processor: Next state, events, effects, actions
        Processor->>Commit: commit
        Commit->>Log: Stage exact sequenced JSONL suffix (if any)
        Commit->>Final: Complete in-memory plan
        Final->>Projection: Commit metadata, projection and append identity in SQLite
        alt Transaction fails
            Projection-->>Commit: Release owner state, rethrow
            Note over Log,Projection: Discard uncommitted stage on recovery; retry input
        else Transaction commits
            Final->>Log: Complete exact append and publish cut
            Commit->>Commit: Release a terminal child from memory, run after-turn hooks
            Final->>Bus: Wakeups and effects after run-lock release
            Note over Final,Bus: Send failure does not roll back history
        end
    end
```

The owner holds the run lock through publication. `JsonlAppendJournal` stages
only the new JSONL bytes and a manifest with the allocated sequences, run,
predecessor, archive boundary and digests. Readers stop at that boundary while
the manifest exists. The manifest digest is the transition identity. The
application transaction commits it in `run_transition` with the corresponding
mailbox, batch, approval, child and projection changes. This is one last decision
per run, not an execution ledger. It survives controller startup and is removed
on permanent deletion. Event-free commits advance the same revision without
staging, only after the owner has ruled out a pending append. Manual repair checks
the revision captured at submission under the owner lock so an unacknowledged
delivery cannot replan work after its own commit or a newer turn.

`PendingTransitionRecovery` checks SQLite under the owner lock. A different or
absent decision means rollback: discard the stage only if the predecessor is
unchanged and no suffix exists. A database read error leaves the evidence in
place. A matching decision means finish the exact suffix, first checking any
partial bytes against the stage. Removing the manifest publishes the complete
cut; a leftover stage can be overwritten. Repeated recovery never reapplies SQL,
replays callbacks or sends messages. This handles process crashes, not power
loss or an atomic commit across files and SQLite.

At `run_control` startup, reconcile one ownership snapshot before deferred
recovery reads child cursors. Idle ticks check one run at a time. A still-pending
child append blocks the cursor read and uses normal Messenger failure handling;
retries are finite. Parent cancellation persists the first interruption intent
and child backgrounding detaches the caller in the metadata transaction. Existing
lifecycle recovery can resume from those rows and the child cursor.

Prepared model requests remain in memory. An interrupted send may require
explicit `/repair`; compaction retains `worker_request` in its canonical start
event. Missing or corrupt committed staging blocks publication and cannot be
reconstructed by `/repair`. After-turn observer failures are logged locally.

## Run status

`RunStatus` lives in `RunState` and is rebuilt from canonical events on replay.

```mermaid
stateDiagram-v2
    [*] --> queued
    queued --> running: StartRun
    running --> completed: Final answer, no queued input
    running --> failed: LLM step failure or permanent worker failure
    running --> waiting_human: ask_human result or human-input request
    waiting_human --> running: Answer or applied follow-up
    running --> compacting: CompactRun before an LLM turn
    completed --> compacting: Manual or after-turn compaction
    compacting --> running: Settled, pending turn continues
    compacting --> completed: Maintenance compaction settled
    running --> cancelling: Cancel with active work
    compacting --> cancelling: Cancel
    running --> cancelled: Cancel with no active work
    waiting_human --> cancelled: Cancel with no active work
    cancelling --> cancelled: Result, AdvanceRun or compaction result settles
    completed --> running: Applied follow-up or continue
    failed --> running: Applied follow-up or continue
    cancelled --> running: Applied follow-up or continue
```

Active work means streaming, a current operation or an unresolved tool call.
Cancel is rejected on `completed` and `failed` runs. A failed compaction settles
the same way as a successful one but keeps the original messages.

## Persistence map

| Store | Purpose / recovery limit |
|---|---|
| Session `events.jsonl` | Conversation, lifecycle and operation identities; canonical replay |
| `sequence.cursor` | Sequence allocation only; holes are valid, not proof of committed tail |
| `history-index.sqlite` | Disposable record locations, turn anchors and previews; rebuildable |
| Application `state.sqlite` | Session catalog, operational projections, pending commands/batches, child/background coordination |
| Session broker database | At-least-once work delivery; separate from application DB |
| Private runtime payload files | Immutable call/result bodies referenced by bounded SQL/transport records |
| Tool-output artifacts | Temporary inspection files; historical notices can outlive them |

`session_id === run_id`; children have distinct identities. Session events cannot
recover SQLite-only pending queues, renames, questions or supervision records.
WAL `synchronous=NORMAL` protects database consistency but can lose recent commits
on machine/power failure; a disposable index rebuild does not restore those commits.

## Resume is owner-led, not a second TUI replay

```mermaid
sequenceDiagram
    participant UI as TUI process client
    participant Ctl as Controller (ResumeHandler, bootstrap delivery)
    participant RC as run_control (SessionMaintenanceHandler)
    participant Log as Canonical history + index
    UI->>Ctl: resume (runId)
    Ctl-->>UI: command.ack
    Ctl->>Ctl: Begin bootstrap gate, 60-second timeout
    Ctl->>RC: AttachRun with freshly built context messages
    Ctl-->>UI: run.resumed
    RC->>Log: Under run lock, recover state and spool bounded transcript
    opt Waiting human or pending questions
        RC->>Log: Cancel outstanding human questions
    end
    RC->>Log: RefreshRunContext
    RC->>RC: Seal spool
    RC-->>Ctl: bootstrap.available, after lock release
    Ctl-->>UI: bootstrap.available, bootstrap.frame..., bootstrap.end
    UI->>UI: Validate transfer, mount transcript
    UI->>Ctl: bootstrap.applied with exact cut
    Ctl->>Ctl: Remove private bootstrap spool
    Ctl-->>UI: bootstrap.suffix events after the cut, then session.ready
```

If the canonical archive grew while `session.ready` waited on the pipe, the
controller streams the extra suffix before finishing; a shrunk archive fails the
attach. Controller startup and shutdown also remove any leftover spool.

A failed/cancelled/corrupt bootstrap leaves the TUI visibly unattached. The client
must not enable execution with an empty fallback transcript. Fresh instructions
replace generated context, not conversation messages or compaction summaries.

## Explicit repair

The terminal **`/repair` applies repair and accepts no arguments**. Protocol
clients can request a preview with `apply=false`; there is no `/repair --apply`.
Repair executes through the owning runtime, never directly from the process-mode
TUI's local stores.

Repair runs through `RepairSession` on `run_control`: it first finishes any
pending transition, checks integrity, then plans repair and applies it unless
the request is a preview. Repair preserves current operation identities and
refuses unsafe reconstruction.
It can redrive current LLM/shell/tool work, deliver collected sibling results,
settle abandoned deferred child waits, reconcile child lifecycle projections, or
close unmatched terminal tool-call history with synthetic errors. It does not
promise exactly-once effects, erase claimed queue rows or roll back external work.
Check external effects before retrying. Human-input waits are not redispatched;
compaction requires its matching durable prepared request.

### Incomplete log tail

Appends flush but do not fsync, so an unclean machine shutdown can leave
`events.jsonl` ending in bytes after the last newline: a zero-filled block or a
partial record. Every history read refuses such a log. Ordinary attach never
truncates it; it fails, and the attach reply carries the original error, which
names the incomplete record and `/repair`. That reply disarms the controller's
pending bootstrap transfer, so no later timeout replaces the cause. Repair
replies pass the bootstrap output filter. The TUI accepts `/repair` while it is
not attached. A failed repair reply carries the original error message to the
client, the TUI and its log.

`/repair` handles the tail first, under the run lock and only when no prepared
append journal exists. It copies the bytes after the last newline to
`events.jsonl.incomplete-tail-<offset>`, then cuts the log at that offset. Only
such a tail is cut. If the last complete record is invalid, repair fails and
changes nothing; an invalid record earlier in the log still fails the later
integrity check. A `sequence.cursor` ahead of the log is kept: its unused
sequences are holes, which replay allows. A zero-filled cursor is left for the
allocator to bootstrap from the log, and a cursor behind the log is reset to the
last kept sequence, so the next append never repeats one. Ordinary repair then
continues on the shortened log and redrives the interrupted operation, normally
the lost model step. The reply reports the bytes cut, where they were saved, the
last kept sequence and the next sequence.

Manual parent repair plans interrupt, settle or cancel operations in memory.
Each child commits independently. If interrupted, another explicit `/repair`
checks what remains against the current parent turn and child generation.
Completed children and artifacts remain; repair does not launch replacements.
The correlated result is emitted only after release callbacks return.

## Recovery-relevant events

| Canonical `RunEventTypeEnum` | Recovery meaning |
|---|---|
| `run_started`, `turn_advanced`, `history_position_set` | Turn and operation identity; selected history position |
| `llm_step_completed`, `llm_step_failed`, `llm_step_aborted` | Model step outcome; aborted output never enters prompt history |
| `tool_execution_start`, `tool_execution_end`, `tool_call_acknowledged`, `tool_batch_committed` | Batch membership and completion; repair can append synthetic results |
| `waiting_human` | Human wait; not redispatched by repair |
| `agent_command_queued`, `agent_command_applied`, `agent_command_rejected` | Mailbox admission and outcome; events cannot recreate a lost pending row |
| `context_compaction_requested`, `context_compaction_started`, `context_compacted`, `context_compaction_failed` | Prepared compaction request and outcome |
| `context_refreshed`, `history_tail_discarded`, `agent_end` | Context refresh, discarded forward history, terminal reason |

Protocol-only runtime events cover attachment and transport: `runtime.ready`,
`bootstrap.available`, `bootstrap.frame`, `bootstrap.end`, `bootstrap.suffix`,
`session.ready`, `canonical.high_water`, `run.resumed`, `session.restoring`
(process client replaced the controller), `session.repair.completed` and
`protocol.error`.

## Compaction and cancellation

Successful compaction replaces eligible older model context while retaining a raw
tail and canonical history. A failed summary keeps original messages. If the run
is cancelling, cancellation wins; otherwise an interrupted active turn continues,
or a maintenance compaction completes without another model turn. A run that ends
this way is woken once, so messages queued during compaction are handled.

A cancelled `agent_end` clears pending tool calls in execution replay and history
presentation, and clears current tool calls in execution state. It does not drop
staged completed results; a later batch commit can still project them. A cancel
command that terminalizes the run records its message in `agent_end.error_message`
so replay can restore it even after queued-command rejections. The event's
lifecycle `reason` remains `cancelled`.

Cancellation is a request, not rollback. Supported workers observe narrow
operational cancellation state; filesystem writes and remote effects already
completed remain. Escape in a child live view targets that child. Exiting the
TUI instead initiates owned-process shutdown. MCP cancellation remains cooperative.

Sources: [RunCommit](../src/AgentCore/Application/Pipeline/RunCommit.php),
[RunMessageProcessor](../src/AgentCore/Application/Pipeline/RunMessageProcessor.php),
[TransitionFinalizer](../src/AgentCore/Application/Pipeline/TransitionFinalizer.php),
[PendingTransitionRecovery](../src/AgentCore/Application/Pipeline/PendingTransitionRecovery.php),
[RunStatus](../src/AgentCore/Domain/Run/RunStatus.php),
[AdvanceRunHandler](../src/AgentCore/Application/Pipeline/AdvanceRunHandler.php),
[CompactionStepResultHandler](../src/CodingAgent/Application/Pipeline/CompactionStepResultHandler.php),
[ResumeHandler](../src/CodingAgent/Runtime/Controller/CommandHandler/ResumeHandler.php),
[SessionMaintenanceHandler](../src/CodingAgent/Application/Pipeline/SessionMaintenanceHandler.php),
[SessionBootstrapDelivery](../src/CodingAgent/Runtime/Controller/SessionBootstrapDelivery.php),
[RepairDeferredChildrenHandler](../src/CodingAgent/Application/Pipeline/RepairDeferredChildrenHandler.php),
[repair command](../src/Tui/Listener/RepairCommandHandler.php),
[session usage](../docs/session-storage.md), [compaction](../docs/compaction.md).
