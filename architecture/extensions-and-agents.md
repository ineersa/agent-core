# Extensions and child agents

[Architecture map](README.md) · [Tools](tools-and-mcp.md) · [Background commands](backgrounding.md)

## Interactive startup update gate

`ExtensionUpdateStartupSubscriber` handles `ConsoleEvents::COMMAND` at priority
256, before `ExtensionLoaderSubscriber` at priority 0. Only the owning interactive
`agent` invocation participates; controller/worker/child and noninteractive
commands do not. `extensions.auto_update: false` skips this phase. A process-local completion flag also excludes same-process
`/reload`, whose already-declared classes cannot be replaced.

`ExtensionUpdateService` reuses installation scope resolution and runs Composer
with `COMPOSER` pointing at disposable manifests/lockfiles under the kernel cache,
but with the installation as working directory to preserve relative repository
semantics. Update resolution uses `--no-install`; both stages disable scripts and
plugins. Serializer/Validator DTOs validate the resulting package metadata.
The plan compares the complete installed/target package sets, not just direct
extensions. Existing dev-dependency mode is retained.

Installation-local `auth.json` is copied beside the disposable manifest, where
Composer looks for local authentication. Planning directories are owner-only
(`0700`) and credential copies are `0600`; normal success/failure cleanup removes
them without changing the original or displaying credentials.

Discovery and Composer resolution do not hold installation locks. The updater
acquires exclusive locks for the canonical roots in a stable order and validates
all scope aliases and manifest/lock/auth/installed/autoloader hashes before any
writes. It installs from the resolved lock and verifies the installed package
set. Resolution and pre-write validation failures warn and degrade to the
installed versions; installation failures or lock timeouts abort startup. A
partially failed update is not rolled back or treated as atomic.

`ExtensionManager` holds shared locks only while loading installed extensions,
whether or not the updater ran. Every lock is released explicitly when its
operation ends, so running sessions and their children hold none. Both paths use a 60-second acquisition budget and the
same dedicated Symfony flock store under `~/.hatfield/tmp/extension-update-locks`,
shared across projects and source/PHAR installations for the same user. This
coordinates startup loading, not later lazy class loads or external Composer
commands.

## Extension registration is process-local

```mermaid
%%{init: {"sequence": {"wrap": true, "width": 160, "actorMargin": 30, "diagramMarginX": 10, "messageMargin": 30}}}%%
sequenceDiagram
    participant Console
    participant Loader as Command loader
    participant Manager as Extension manager
    participant Autoload as Extension autoloaders
    participant Extension as Enabled extension class
    participant API as Public API adapter
    participant Registry as Registrations

    Console->>Loader: Console command event
    Loader->>Manager: Load enabled classes
    Manager->>Autoload: Require project, then user, extension autoloaders
    loop Configured extensions
        Manager->>Extension: Construct extension and inject logger when supported
        Extension->>API: register(...)
        API->>Registry: Register public contracts through host adapters
        Manager->>Registry: Attach event subscriber when applicable
    end
    Note over Manager,Extension: Load failures are logged, other extensions continue<br/>Partial registrations are not rolled back
    Note over Console,Registry: Every console process builds its own registrations<br/>No shared PHP registry across consumers
```

Public ExtensionApi remains independent of AgentCore, CodingAgent, and in-repo TUI
classes. Packages use public contracts. The host owns adapters and runtime execution.
`ExtensionManager::loadSingle()` catches failures in construction, logger injection,
registration and subscriber attachment, records the failure and continues loading
other extensions. Partial registrations are not rolled back.

Prompt contributors registered with `registerPromptContributor()` are drained into the
system message by `SystemPromptBuilder`; see
[system prompt and initial context](context-and-projection.md#system-prompt-and-initial-context).

## Live session events

Public `Session\Event` classes reach subscribers only in the interactive process.
`JsonlProcessAgentSessionClient` decodes the controller stream in one place and
passes each event of the selected session's main run to
`ExtensionSessionEventPublisher`, which maps it with `ExtensionSessionEventMapper`
and dispatches it on the host dispatcher before the TUI reads the batch. The
client selects the session on `start()`, `attach()` and a first shell command, and
clears it on `shutdown()`. `AgentCommand` publishes the graceful close after the interactive loop returns,
or a failure close on an uncaught interactive exception. The process client
closes on the first fatal runtime protocol event; reload and switch already clear
the selection through `shutdown()`. Signals and abrupt exits are not guaranteed
to produce a close.

An attach publishes nothing until its `session.ready`, so bootstrap frames and the
catch-up suffix are not replayed; a recovery bootstrap suspends publishing again.
Canonical events below the published sequence are skipped after a controller
restart. Changes that bypass the controller, such as `/rename`, call the publisher
directly (`titleChanged()`), which publishes only for the selected session.
The TUI hands accepted local follow-ups to the publisher using the attached
run ID before transport dispatch or local queuing. Prompt-backed starts carry
the original local text on the startup request so the process client can publish
it immediately after selecting the canonical session, before starting transport.
Injected messages do not use either path. Extensions use the TUI context for UI
and read the selected session through `ExtensionSessionContext`. The
controller's `InProcessAgentSessionClient` does not publish runtime events.

## Subagent and resume entry points

```mermaid
flowchart TD
    Parent[Parent model tool call] --> Kind{Tool name}
    Kind -->|subagent| Definition[Resolve named definition and task]
    Kind -->|agent_resume| Existing[Resolve parent-owned child by agent_id]
    Definition --> Policy[Model, reasoning, tools, MCP, skills, extensions]
    Existing --> Resume[Continue existing child run]
    Policy --> Create[Create distinct child session and run identity]
    Create --> Deferred[Deferred batch supervision]
    Resume --> Deferred
    Deferred --> Execute[Child runs on shared controller pools]
    Execute --> Artifact[Write the handoff file and store the outcome]
    Artifact --> Settle[Settle waiting parent tool call]
    Retrieve[agent_retrieve] -->|Read only| Artifact
    Cancel[agent_cancel] -->|"Main-only: active direct child"| Stop[Request child run cancellation]
    Stop --> Execute
```

`agent_cancel` runs as an ordinary tool, only as a top-level call in an active main
run, for a direct child of the current parent lifetime whose originating call is
still on the parent's current branch. It returns `cancellation_requested`, not
proof that the child stopped. Steering and child notices use `agent_steer` and
`notify_parent`; see [agent communication](agent-communication.md).

| Property | Named subagent | Resume |
|---|---|---|
| Starting context | Agent definition, task, configured project context | Existing child's retained context plus follow-up |
| Identity | New child | Existing child |
| Role configuration | Named definition | Existing child configuration |
| Completion | Deferred handoff | New handoff for continued child |

Launch and resume are ordinary `tool` calls and share that consumer's capacity.

A subagent is not a Git branch or worktree operation. Filesystem isolation must be chosen
by the implementation owner. Separate child identities alone do not prevent concurrent
writers from editing the same checkout.

## Durable supervision, not one controller per child

All supervision messages below route to `run_control`, the session's single state
owner, which handles parent and child runs alike.

```mermaid
%%{init: {"sequence": {"wrap": true, "width": 160, "actorMargin": 30, "diagramMarginX": 10, "messageMargin": 30}}}%%
sequenceDiagram
    participant RC as run_control
    participant Tool as Shared tool consumer
    participant Batch as Deferred batch records
    participant Child as Child run on shared queues
    participant Artifact as Handoff artifacts

    RC->>Tool: ExecuteToolCall for subagent or agent_resume
    Tool->>Batch: Validate, resolve policy, persist batch and child rows
    Tool->>Child: Start child or continue existing child
    Tool-->>RC: Deferred outcome, not final handoff
    Tool->>RC: DeferredToolCompletionRegisteredEvent sends DeliverDeferredSubagentBatchLifecycleMessage
    opt Batch has a deadline
        Tool->>RC: The same message with DelayStamp, due at the deadline
    end
    opt backgrounded true
        Tool->>RC: BackgroundChildInvocationDTO
    end
    loop Each child commit, after its events are published
        Child->>RC: DeliverDeferredSubagentBatchLifecycleMessage
        RC->>Batch: Read the child's event log from the stored cursor, store the projection
        opt Parent tool call is not settled
            RC-->>RC: Progress delivery shows the parent card a transient snapshot
        end
    end
    opt Parent cancellation
        RC->>Batch: Claim the interruption in the parent's commit transaction
        RC->>RC: DeliverDeferredSubagentBatchLifecycleMessage
    end
    alt Child ended before an interruption was claimed
        RC->>Artifact: Write the invocation's handoff file
        RC->>RC: CompleteDeferredToolCall, or DeliverBackgroundCompletionDTO if backgrounded
    else Claimed cancellation, or deadline passed
        RC->>Batch: Claim the timeout if nothing is claimed
        RC->>Child: Request cancellation
        RC->>RC: Settle deferred parent call
    end
    Note over RC,Batch: After an interruption settles the call, later wake-ups only follow the child's log until the child stops.
```

Launch is idempotent. Every identity derives from the parent run and tool call, the
reservation accepts the same child again, and the child ignores a second
`StartRun`. A redelivered call therefore continues where the first attempt died. A
committed child event also proves the launch when the tool worker could not record it.

The child keeps one database row, owned by the call that launched it. That row holds
its `agent_id`; no file repeats it. The only files besides the child's event log are
one immutable handoff per invocation and the parent's `lifetimes.json`, which records
the children that the current parent lifetime launched or resumed. An `agent_resume`
adds an invocation that names the child, its own task and the event sequence it starts
after; the child row changes only when the child's log does. A child's current
invocation is its latest resume that did not fail, or its launch. A resume that cannot
reach its child therefore only marks its own invocation as failed. A child cannot be
resumed until the result of its current invocation is sent, because that result is
built from the child row.

A resume never takes an earlier end of the child for its own. Only the latest invocation
can write the child's row, which the write itself checks, and the reservation starts from
the row as it is in that transaction. In the child's log, the resume counts events only
from the one that gives the child its task. A child that is stopped before that rejects
the task. The call then ends as cancelled with the child, and takes nothing else from it.

A command can reach the child late: a continuation can still wait in the mailbox when its
call times out or is cancelled, and a cancel can arrive after the child ended and was
resumed. Each command therefore names the invocation it was sent for, and
`SubagentCommandPolicy` lets it count only while that is the child's current one. A
continuation also needs a call that was not interrupted, a cancel one that was. The
mailbox asks the policy about continuations. A cancel takes effect on receipt, so
`OwnerRunInitializationMiddleware` asks about it there and logs a dropped one. Cancels
from the user or `agent_cancel` name no invocation and always count.

Parent cancellation interrupts only the children whose calls still wait. A backgrounded
child's call already has its result, so the child keeps its own deadline.

The claim runs inside the transaction that commits the parent's cancel. It takes every
foreground invocation without a sent result, also when its child has already ended, and
reads no child log. AgentCore can still replace a result that was already sent: it keeps
the first result that reaches a cancelling run and answers the other calls itself. The
child then keeps its own outcome.

A tool worker that passed its cancellation check earlier can still be about to reserve one. The
reservation therefore checks in its own transaction that the parent is not cancelled
and that the call's tool batch is still open. SQLite serializes the two transactions,
so an invocation is either claimed by the cancel or never reserved.

When the child's event log cannot be read, a call that is interrupted or past its
deadline ends from the stored projection, and the read error is logged. Without an
interruption the error is raised, because the log may still say that the child ended.

A call whose worker died can get a result without ever registering, for example the
ordinary cancelled result of its parent. So can a call whose registration failed. Once
the call has a result, or is no longer part of the parent's current step, the invocation
only records its outcome, so the child can be resumed again.

A call that fails before it reaches its child marks its invocation as failed. If that
write fails as well, the reservation is marked failed later, by the next resume of the
child or at start-up, once the call has its result.

Every trigger sends the same `DeliverDeferredSubagentBatchLifecycleMessage`: a child
commit, the registration of the waiting call, the deadline and run_control start-up.
It carries only the invocation id. `DeferredSubagentBatchLifecycleService::advance()`
decides from stored facts what is due, so a repeated, early or late message is
harmless; `/repair` calls the same method. The child's event log is the only source of
the stored projection. Whichever is recorded first on the invocation wins, its outcome
or an interruption. A timeout is claimed only after the child's log was read, so a child
that ended before its deadline normally keeps its result.

The path survives one fault at any point: one crash, one cancel or one timeout. For a
crash combined with storage that cannot be read it promises only that nothing is
silently corrupted, and that a parent cancel or `/repair` gets the user out. Do not add
recovery for such double faults.

Live progress is a transient `tool_execution.output_delta` event and is never stored.
The final snapshot travels in the details of the tool result, so a replayed card takes
its last state from there. A cancelled run ends with the first result and answers its
other calls itself, without a snapshot. After a reopen such a call shows its arguments
and "Cancelled", without the state of its child.

A screen that is still attaching drops transient events, the start-up one included. So
the view sealed for an attach (`SessionBootstrapProducer`) gives the card of each call
whose launch is recorded a snapshot built from its rows, while the call still runs.
Settled cards are never looked up. A snapshot that cannot be built is logged and never
stops the attach.

Start-up also wakes a settled invocation whose child was not seen to end. An interrupted
call gets its result before its child stops, and the cancel or the last wake-up can be
lost.

Queued deadlines survive a restart in the session queue. Start-up sends them again,
because a release before this one queued them as a message that no longer exists.

Recovery uses durable child event cursors and reads the unseen event-log suffix.
Sequence allocation can leave holes, so `sequence.cursor` is not proof of a committed
event tail. Parallel batches wait for their required child outcomes; an initial
accepted launch is not a completed child turn.

## Child tool policy and live views

```mermaid
flowchart LR
    Role[Agent definition] --> Tools[Non-MCP tool allowlist]
    Global["Global MCP tools"] -->|"tools omitted or mcp:*"| MCP[Child MCP selection]
    Selectors["mcp selectors; mcp:- denies"] --> MCP
    Tools --> Merge[Merged candidate toolset]
    MCP --> Merge
    Merge --> Deny["Strip launch, resume, steer and main-only tools; apply exclusions"]
    Deny --> Child[Child's actual toolset]
    Always["agents.extensions.always_on"] --> Extensions[Child extension set]
    Explicit[Definition extensions] --> Extensions
    ChildEvents[(Child events.jsonl)] --> Open[Open /agents-live]
    Open --> Rebuild[Rebuild selected child transcript]
    Rebuild --> Live[Poll selected child; route input and questions to child ID]
    Live --> Return["/agents-main or Ctrl+backslash"]
```

An omitted `tools` field inherits eligible tools. An explicit list, including `[]`,
starts with no grants. The launch records both the merged allowlist and the MCP
selection in `tools_scope`. A registered MCP handler must appear in both sets:
a raw tool name recorded before discovery cannot become an MCP grant later.
The CLI and direct surfaces narrow this same child scope.

Optional parent extensions do not automatically propagate. Child answers must target
the child run, never whichever parent question happens to be latest. Artifacts cannot
be retrieved or resumed from an unrelated parent session.

## Extension agent jobs are a separate pipeline

```mermaid
%%{init: {"sequence": {"wrap": true, "width": 160, "actorMargin": 30, "diagramMarginX": 10, "messageMargin": 30}}}%%
sequenceDiagram
    participant Hook as Extension hook
    participant Dispatcher as ExtensionAgentJobDispatcher
    participant Queue as extension_agent transport
    participant Worker as ExtensionAgentJobWorker
    participant Handler as Registered job handler
    participant UI as Runtime event stream

    Hook->>Dispatcher: Submit extension job payload
    Dispatcher->>Queue: Enqueue ExtensionAgentJobMessage
    Note over Dispatcher,Queue: sync:// transport is refused<br/>Model work must not run inline in the hook
    Queue->>Worker: Consume job
    Worker->>Worker: Skip if a child run's extension allowlist excludes the owner
    Worker->>Handler: handle(ExtensionApiInterface, payload, jobId, correlationId)
    Handler->>Handler: Extension-owned work and storage
    opt Job fails after Messenger retries
        Worker-->>UI: ExtensionAgentJobFailedEventSubscriber emits exhausted-job event
    end
```

The controller launches the `extension_agent` consumer only when at least one job
handler is registered. Recurring jobs from `registerRecurringJobSource()` take a
different route: `ExtensionRecurringJobRegistry` redispatches them to the `tool`
transport, where the shared tool consumer runs the same `ExtensionAgentJobWorker`.
See [scheduling](scheduling.md).

Observational memory is one such package: an after-turn hook enqueues its observer
job handler. Its jobs are not named subagents, and their results do not return as
`ToolCallResult` to the parent conversation.

Sources: [agents](../docs/agents.md), [agent settings](../docs/settings-agents.md),
[ExtensionManager](../src/CodingAgent/Extension/ExtensionManager.php),
[update service](../src/CodingAgent/Extension/ExtensionUpdateService.php),
[agent_cancel](../src/CodingAgent/Agent/Tool/AgentCancelTool.php),
[deferred batch supervision](../src/CodingAgent/Agent/Execution/Subagent/Batch/Deferred),
[child tool policy](../src/CodingAgent/Agent/Execution/AgentToolPolicyResolver.php),
[extension job worker](../src/CodingAgent/Extension/Agent/ExtensionAgentJobWorker.php),
[public Extension API](../.hatfield/extensions/extension-api/docs/extension-api.md),
[Messenger configuration](../config/packages/messenger.yaml).
