# Processes and queues

[Architecture](README.md) · [Runtime supervision](runtime.md)

## Startup

1. `ExtensionLoaderSubscriber` loads enabled registrations on
   `ConsoleEvents::COMMAND` in every console process, including consumers.
2. `AgentCommand` prepares configuration and startup databases. The TUI creates
   its `AgentSessionClient`; process mode starts `agent --controller` over JSONL
   and waits up to 15 seconds for `runtime.ready`.
3. `HeadlessController` runs the sequence below. `runtime.ready` means the
   transport is usable, not that a provider request succeeded or a resumed
   transcript is attached. `session.ready` marks attach completion.

```mermaid
sequenceDiagram
    participant Client as JsonlProcessAgentSessionClient
    participant Controller as HeadlessController
    participant Broker as Session broker
    participant Listeners as Session lifecycle listeners
    participant Consumers as ConsumerSupervisor
    Client->>Controller: Spawn agent --controller
    Controller->>Controller: Acquire session-owner lock (held elsewhere: exit before ready)
    Controller->>Controller: Reap orphaned consumers of this session
    Controller->>Broker: Start session broker
    Controller->>Listeners: ControllerSessionStartingEvent
    Note over Listeners: Clear disposable parent/child projections, owned output-cap scopes, other session cleanup
    Controller->>Consumers: Launch run_control, llm, tool, scheduler_default, mcp
    opt Extension-agent handlers registered
        Controller->>Consumers: Launch extension_agent
    end
    Controller-->>Client: runtime.ready
    Note over Controller: Start stdin reader, consumer stdout poller and 5-second supervision timer
```

Orphan reaping only stops processes whose parent is init, whose UID is ours,
whose environment carries this exact `HATFIELD_SESSION_ID`, and whose CWD is this
project. A broker or listener failure before consumer launch stops the broker and
releases the lock; a consumer launch failure also stops started consumers and
dispatches `ControllerSessionShutdownEvent` before rethrowing.

The broker and its asynchronous SQLite driver process are distinct from the application DB
connection to `.hatfield/state.sqlite`.

## Routing and owners

| Consumer process | Queues / responsibility |
|---|---|
| `run_control` | Serialized commands, results, canonical transitions and lifecycle metadata |
| `llm` | `ExecuteLlmStepReference`, `ExecuteLlmStep` and `ExecuteCompactionStep`; internal admission limit of **10** |
| Shared `tool` | `tool` and `agent` queues: tools, direct shell, `hatfield` CLI requests, child launch/resume, recurring extension jobs |
| `mcp` | MCP initialize/refresh/disconnect and MCP-backed tool calls; one consumer per session, serialized |
| `extension_agent` | Ordinary extension-agent job dispatch; launched only if handlers are registered |
| `scheduler_default` | Symfony Scheduler recurring messages, not a durable broker queue |

Messages routed to `run_control` in `config/packages/messenger.yaml`:

| Group | Messages |
|---|---|
| Run transitions and results | `StartRun`, `ApplyCommand`, `ApplyShellCommand`, `AdvanceRun`, `CompactRun`, `LlmStepResult`, `CompactionStepResult`, `CommitSubagentProgress` |
| Session maintenance | `AttachRun`, `SelectHistoryEntry`, `RepairSession` |
| Background work | `RequestBashBackgroundDTO`, `BackgroundChildInvocationDTO`, `DeliverBackgroundCompletionDTO` |
| Agent communication | `AcceptSubmissionDTO`, `CompleteSubmissionDTO`, `DeliverSubmissionDTO` |
| Deferred subagent batches | Observe child turn, deliver lifecycle, interrupt and recover lifecycle messages |

Tool results and deferred completions have no YAML route; `ToolPayloadMiddleware`
stamps them for `run_control`.

### LLM input references

`AdvanceRunHandler` records an `llm_input` digest on the step's `turn_advanced`
record when every value in the prepared input is of a kind committed replay
reproduces exactly (`LlmInputDigestCodec`), and then issues an
`ExecuteLlmStepReference` instead of `ExecuteLlmStep`. It does not replay
history to confirm this; the replay-equivalence tests do, and an input that
still differs fails closed on the consumer. The digest covers
its version, the operation identity, `toolsRef` and the ordered typed messages; the
record carries only the version, digest and `tools_ref`, never history. Input that
is not provably lossless records why it is ineligible and still travels as a full
`ExecuteLlmStep`. That choice is made once, while preparing the step; a reference is
never replaced by a full step later.

- **Binding.** `JsonlAppendJournal` binds the reference to the staged start record:
  identity, type, digest, sequence and end offset. A reference that matches no
  staged record, or more than one, is refused before the work file is written, and
  `StepDispatcher` refuses a batch holding an unbound one: it sends nothing, logs the
  reason and reports the batch through the failed-send notification. Other effects,
  their order and envelope stamps are unchanged.
- **Resolution.** On the `llm` consumer, `CommittedLlmInputResolver` rebuilds the
  input from the archive up to the record's end offset and checks the digest before
  any provider request. A cold replay reads the archive twice:
  `HistoryAnchorReplayPlan` derives, from records up to the cut only, the selection
  startup recovery would make at that cut, then the reducer replays it. A later
  `/history` branch or tail discard does not change what an issued reference
  rebuilds. A small in-process cache (`LlmInputReplayCache`, 32 MiB, 8 entries,
  16 MiB per entry, provisional) lets the next step of the same run replay only the
  appended suffix when nothing navigated history; the start record is checked on a
  cache hit too, and must end exactly at the referenced offset. Every pass must read
  its whole range. Replay yields to sibling Fibers every 256 KiB.
- **Trust in the cached prefix.** Warm replay checks the archive identity, the cached
  start record, the suffix and the digest. It does not read earlier records again, so
  it does not notice a prefix edited in place at the same inode; the input it returns
  is still the one the owner prepared, as the digest proves. No reliable signal tells
  such an edit from an ordinary append without reading the prefix. Redelivery at an
  already cached cut therefore replays cold, at the cost of reading the archive twice.
- **Failure.** A missing, altered or mismatched archive, or a record replay cannot
  decode or apply, refuses the reference: the worker returns a terminal
  `LlmStepResult` with `llm_input_reference_refused` and the refusal message.
  A failed or incomplete archive read, or an archive replaced during replay, is
  transient (`CanonicalHistoryReadException`): the delivery is retried. When retries
  run out, `EffectDispatchFailureSubscriber` shows the read error once and points to
  `/repair`; no result is sent, so the operation stays interrupted.
  Records of an incompatible schema major version are skipped, as startup replay
  skips them.
- **Repair.** `/repair` redrives the original bound reference with its recorded
  `tools_ref`. It rebuilds full input only for a start record that names its
  ineligibility, or that predates recorded input: it has no `llm_input` and neither has
  an earlier start in the session. A damaged input record, a missing or repeated start,
  or an incomplete read is refused and nothing is sent.

### LLM envelope compression

Full `llm` requests carry the complete prepared history, so only that transport uses
`ZstdEnvelopeSerializer` around the native PHP serializer. Other transports store
native envelopes. The native envelope, its stamps, retries and redelivery are
unchanged; only the stored bytes differ:

- A native body of at least 16 KiB and within `hatfield.sqlite_queue.max_payload`
  is stored as one Zstd level 3 frame with `Content-Encoding: zstd` when that is
  smaller. A body over the budget stays native so the broker refuses it as before.
- `zstd` is optional for system PHP. Without it, every body is written native, and
  native deliveries are read with or without it.
- A compressed delivery read without `zstd` fails closed. `ZstdCodecUnavailableException`
  leaves the claim unsettled, so the durable message is redelivered after its 60-second
  reservation expires. The llm consumer exits with
  `LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE`, and `ConsumerSupervisor`
  abandons it at once instead of restarting: a restart would claim the message again
  only after the reservation expired, so crashes would never reach the restart limit.
  The controller emits the exception's fixed message, with resume guidance, as a
  protocol error, and both processes log it. Resume with a runtime that has `zstd`.
  Handlers already running in that consumer are cancelled like any worker failure;
  their deliveries are redelivered later, which can repeat a provider request.
- Decompression must declare its size in the frame header, within the payload
  budget; libzstd refuses output beyond the declared size. Unsupported encodings,
  oversized or truncated frames and codec errors are ordinary Messenger decoding
  failures carrying the original envelope and error.
- The PHP extension writes no Zstd content checksum, so, as with a native body,
  in-place corruption that still decodes is not detected.

`StepDispatcher` sends coordination actions and non-execution effects such as
`AdvanceRun` and `CompactRun` to `agent.command.bus`, and `Execute*` effects to
`agent.execution.bus`. Tool calls are routed by middleware, in this order:

```mermaid
flowchart TD
    Call["ExecuteToolCall on agent.execution.bus"] --> Sub{"Tool is subagent or agent_resume?"}
    Sub -->|Yes| Agent["Stamp agent"]
    Sub -->|No| Mcp{"In session MCP catalog?"}
    Mcp -->|Yes| McpQ["Stamp mcp"]
    Agent --> Payload["ToolPayloadMiddleware: seal body, send bounded reference"]
    Mcp -->|No| Payload
    McpQ --> Payload
    Payload --> Stamp{"Transport stamp present?"}
    Stamp -->|Yes| Keep["Keep agent or mcp"]
    Stamp -->|No| ToolQ["Stamp tool"]
```

`hatfield` CLI requests are not tool calls and skip this routing. A bash call of a
model turn on the `cli` surface gets its owner (run, and the turn, step and call
of its invocation), the broker endpoint and a per-launch `hatfield` shim, named by
`HATFIELD_CLI` and put first on `PATH` (a launch without `PATH` keeps the shell's
default one); all are session-internal variables. The shim runs `hatfield mcp …` and `hatfield tools …`, the `mcp` and `tools`
commands (`McpCommand`, `ToolsCommand`, thin wrappers over `HatfieldCliClient`),
through the app's own launch command, with `--no-ansi`, `--cwd` set to the
session's project and `--` before the model's tokens; any other `hatfield` command
runs that launch command unchanged, so `hatfield` in a session is always its own
build. The `--` stays because Symfony Console answers `--help`/`-h` itself before
any command runs, takes its application options (`--version`, `-q`, `-v`, `-n`,
`--env`, `--no-debug`, `--profile`, `--ansi`) anywhere in argv, and rejects
undeclared options: a tool's own flags would otherwise never reach the command. The CLI
sends one `CliToolCallDTO` straight to the `tool` queue. `CliToolCallHandler` runs in the shared tool consumer, beside the
bash call it serves: it checks on every request that the bash wrapper still runs
(its PID sidecar, which exists before the bash row) and that the canonical call is
that bash call while its batch exists, applies the reach rule and the run's
allowlist, and runs the tool through `NestedToolExecutor` without human input. The
reply goes on a per-request `cli_reply.<id>` queue. The ACP agent selects the
`direct` surface, which bash gets no owner on and the handler refuses.

The surface comes from the `tools.surface` setting, which the DI container passes to
`ToolFilterRuntimeConfig`; the controller and workers of a launch take its
`HATFIELD_TOOL_SURFACE` instead (the ACP agent forces `direct`), and any other
command keeps the setting, whatever environment it inherited. On the `cli` surface,
`ToolSurfaceToolSetResolver` offers a run that has bash only
`CLI_DIRECT_TOOLS` and keeps every other tool in its execution allowlist, which is
what the CLI reaches, except `read`, `write` and `edit`, which leave both lists: bash
does their work. `ProviderToolSurfaceSubscriber` refuses a model call to a tool the
run was not offered; a CLI call runs nested, below the bash call, and is not checked
against the offered set.

The model learns the CLI only on the `cli` surface and only with bash in its tool
set. `HatfieldToolsContextBuilder` writes the system prompt's `<hatfield_cli>`
section: `HatfieldCliClient::PROMPT_GUIDELINES`, then the rows of
`CliToolCallHandler::toolRows()`, the reach rule `hatfield tools` applies, over the
narrowed launch tool set's `allowListNames`: the parent's in
`InProcessAgentSessionClient`, rebuilt on every attach, and a child's in
`SubagentChildLaunchInputFactory`. A name outside that rule is an unknown tool
(exit 2). With bash on the `cli` surface, `McpContextBuilder` writes the
`<mcp_servers>` section from configuration alone, every configured server in scope;
otherwise it is empty, as every MCP tool is declared. `hatfield mcp servers` adds
the catalog state of each server in the same scope.

Direct shell (`ExecuteShellToolCall`) uses the ordinary tool route.
`ToolPayloadMiddleware` replaces large bodies with validated immutable file
references while retaining routing. Scheduler-generated extension jobs are
redispatched to the `tool` transport; `ExtensionAgentJobDispatcher` sends
ordinary jobs to `extension_agent` and refuses a `sync://` transport.

## Cooperative execution

The LLM and shared tool roles run `hatfield:messenger:consume-llm --transport=llm|tool`.
Other consumers run stock `messenger:consume <transport>`. All use
`--memory-limit=256M`; broker-backed consumers add `--keepalive=5`.
`LlmFiberConsumeCommand` builds a Messenger `Worker` using
`FiberMessageExecutionStrategy`; it is not Messenger's child-process parallelism.

```mermaid
flowchart TB
    Controller["Controller process"] -->|Starts and supervises| Consumer
    Queue[("llm queue, or tool + agent queues")] --> Worker
    subgraph Consumer["One consumer OS process"]
        Worker["Messenger Worker"] --> Admission{"Capacity available?"}
        Admission -->|Yes| A["Handler Fiber A"]
        Admission -->|Yes| B["Handler Fiber B"]
        Admission -->|"LLM full: pause consumption"| Loop["Amp / Revolt event loop"]
        A <-->|Await / resume| Loop
        B <-->|Await / resume| Loop
        Keepalive["Revolt keepalive timer, 5 s"] --> Loop
        A --> Done["Settled envelope"]
        B --> Done
        Done -->|"ACK or failure; release slot"| Worker
    end
```

- LLM capacity counts active handlers, not child runs or HTTP connections. The
  LLM fetch size equals that limit.
- The shared tool consumer and parallel batches have no numeric admission cap.
  Sequential and Interrupt calls retain exclusive ordering barriers.
- Deferred child launch returns before child completion. Later child LLM/tool
  work uses the same consumers.
- Amp HTTP, retry delays and subprocess supervision yield. Synchronous CPU,
  filesystem/database calls or blocking extensions still stall peers in that
  consumer. Fibers are not CPU parallelism.
- Idle receive uses cooperative broker WAIT integration
  (`LlmFiberConsumeWaitSubscriber`). A Revolt timer, not `SIGALRM`, renews leases
  every five seconds while the event loop can run. Stock consumers use Messenger's
  native keepalive.

### Admission and consumer policy

The shared tool consumer reads both `tool` and `agent` queues, including retained
agent messages after a controller restart.

The shared tool process sends Bash and child lifecycle metadata writes to
`run_control` and reads scalar snapshots. It is not recycled after a fixed number of
messages. Metadata redelivery does not repeat an external launch or resume action; it
does not guarantee exactly-once external tool effects. Permission refusals do not
allocate execution metadata.

## Shared services and persistence

Per-message service reset is disabled in Fiber consumers: resetting a shared
service after one handler would invalidate suspended siblings. Instead, tool
context stacks, logging/tracing scopes and reentrant run-lock ownership are
Fiber-local. Managed ORM entities must not escape an owner transaction into a
suspended handler; use scalar snapshots for execution reads.

`run_control` commits transitions and dispatches immutable execution intents.
Execution handlers own same-intent idempotency:

- Bash records native launch/background evidence locally and returns an ordinary
  result. Matching replay evidence is reused; unverifiable evidence fails closed.
- Agent handlers reserve/reuse the child locally; communication handlers create
  their submission locally. The worker registers returned deferred correlation,
  without a lifecycle-registration RPC handshake.

A query is an observation, not permission to signal a process. Bash validates
exact native evidence and process-group ownership before stopping anything.

## Shutdown and failure

`ConsumerSupervisor::supervise()` runs on the controller's 5-second timer, after
the broker check:

```mermaid
flowchart TD
    Tick["Supervision tick, every 5 s"] --> BrokerUp{"Broker running?"}
    BrokerUp -->|No| Fatal["Fatal protocol.error, controller shutdown"]
    BrokerUp -->|Yes| Alive{"Consumer running?"}
    Alive -->|Yes| Tick
    Alive -->|"No, exit code 0"| Recycle["Relaunch now, reset restart counters"]
    Alive -->|"No, non-zero exit"| Budget{"3 restarts already in 60 s window?"}
    Budget -->|No| Backoff["Relaunch after 1 s, 2 s, then 4 s"]
    Budget -->|Yes| Abandon["Abandon consumer key; non-fatal protocol.error"]
```

Exit code 0 is the graceful memory-recycle path and is not rate-limited.
Restarting a worker is not repair of a stranded effect. Broker death is terminal
for the session; there is no transparent queue reconnect. Delivery remains
at-least-once. See [state and recovery](state-and-recovery.md).

Stdin EOF (parent disconnected), `SIGTERM`, `SIGINT`, a failed stdout write and
broker exit all enter the same idempotent `shutdown()`:

```mermaid
sequenceDiagram
    participant Controller as HeadlessController
    participant Consumers as ConsumerSupervisor
    participant Listeners as Session lifecycle listeners
    participant Broker as Broker supervisor
    Controller->>Controller: One 5-second deadline, drain terminal output
    Controller->>Consumers: SIGTERM all, wait, then SIGKILL survivors
    Controller->>Listeners: ControllerSessionShutdownEvent
    Note over Listeners: Scoped background jobs, output-cap scopes, bootstrap spool
    Controller->>Broker: Stop broker and helper
    Controller->>Controller: Release session-owner lock, stop event loop
```

The parent client's stop grace is 7 seconds, longer than the controller's shared
deadline. On later startup a controller must acquire the same session-owner lock
before reaping matching leftovers. Accepted background Bash survives worker
recycling, not controller shutdown.

Sources: [HeadlessController](../src/CodingAgent/Runtime/Controller/HeadlessController.php),
[ConsumerSupervisor](../src/CodingAgent/Runtime/Controller/ConsumerSupervisor.php),
[Fiber strategy](../src/CodingAgent/Runtime/Messenger/FiberMessageExecutionStrategy.php),
[consumer command](../src/CodingAgent/Runtime/Messenger/LlmFiberConsumeCommand.php),
[StepDispatcher](../src/AgentCore/Application/Handler/StepDispatcher.php),
[Messenger routes](../config/packages/messenger.yaml),
[ToolPayloadMiddleware](../src/CodingAgent/Runtime/Messenger/ToolPayloadMiddleware.php),
[recurring extension jobs](../src/CodingAgent/Extension/ExtensionRecurringJobMessageProvider.php).
