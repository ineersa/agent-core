# Code mode and scheduling

[Architecture](README.md) · [Tool usage](../docs/tools.md) · [Recurring-work usage](../docs/background-processes.md)

## Code mode

`CodeModeTool` is an opt-in (`tools.code_mode.enabled`, default `false`) ordinary
parallel tool, not a new worker role or an LLM-generated-response adapter.
`CodeModeHostBridge` launches an owned PHP CLI subprocess. For canonical
invocations in the session runtime, the shared tool consumer launches PHP and
returns a deferred outcome. `run_control` manages state transitions; it does not
execute scripts or nested tools.

The shared tool consumer reads the `tool`, `agent` and `code_mode_requests`
transports. Script requests, the post-exit wakeup and controller recovery reports
all arrive on `code_mode_requests`; replies go to a per-invocation broker queue
`code_mode_reply.<invocationId>`.

```mermaid
sequenceDiagram
    participant RC as run_control
    participant Worker as Shared tool consumer
    participant Store as Process catalog and sidecars
    participant PHP as PHP subprocess
    participant Broker as Session broker queues
    participant Poller as Controller completion poller
    RC->>Worker: ExecuteToolCall code_mode
    Worker->>Store: Insert code_mode row, then mark deferred row ready
    Worker->>PHP: Launch bootstrap under native wrapper
    Worker-->>RC: Deferred outcome, slot released
    opt backgrounded true
        Worker->>RC: BackgroundCodeModeInvocationDTO
        RC->>RC: Commit acknowledgement, mark backgroundedAt
    end
    PHP->>Broker: admit request on code_mode_requests
    Broker->>Worker: Reject if launch is fenced or interrupted
    Worker->>Broker: Reply on code_mode_reply.{invocationId}
    loop Each function or mcp_tool() call
        PHP->>Broker: CodeModeCallRequestDTO with call ID
        Broker->>Worker: CodeModeCallRequestHandler
        Worker->>Worker: Check deadline, direct names, allowlist, reach rule, then run toolbox
        Worker->>Broker: Write reply body, send CodeModeReplyDTO reference
        Broker-->>PHP: Reply matching call ID
    end
    PHP->>PHP: Retain terminal result in payload store
    PHP-->>Store: Exit, wrapper writes status file
    Store->>Broker: Wrapper sends CodeModeTerminalReportDTO
    Broker->>Worker: CodeModeTerminalReportHandler verifies exit
    Worker->>RC: ToolCallResult for the deferred correlation
    Poller->>Broker: Resend report after 60 s exited and pending, or at once on timeout or unknown launch
```

The reply envelope carries a reference, not the result payload. Delivery may
repeat; individual tools own idempotency if needed. The worker does not persist
claims or replies in application state. The call ID correlates replies; it does
not suppress execution on redelivery. `notify_owner()` uses the same request queue
with a `notice` operation; the worker dispatches `DeliverBackgroundCompletionDTO`
to `run_control` under its own notice identity, separate from terminal completion.

Nested reply bodies belong to the script workspace. Each publication gets its own
body; PHP deletes a body after acknowledging its delivery. The process owner
removes remaining bodies once the script exits and refuses new bodies for a fenced
or retired workspace. Terminal reports and standalone terminal replies use separate
storage.

`CodeModeTerminalObserver` runs inside `BackgroundProcessCompletionPoller`. It
supervises native processes and may resend a terminal report after confirmed exit,
or immediately for a timeout, interruption or unknown launch outcome; it does not
process normal success. For canonical calls only the shared worker delivers
completion to `run_control`.

### Tool surface and script functions

When `code_mode` is in a tool set, `McpDiscoveryToolSetResolver` (the outermost
tool set resolver) narrows the provider-facing `toolNames` to the direct tools in
`CodeModeUnsupportedTools::DIRECT`, plus `DIRECT_AND_SCRIPT` (`bash`), which
stays a script function too; `allowListNames` is unchanged, so every other
tool stays executable from scripts. Children resolve through the same chain, so a
child whose tool set includes `code_mode` switches too. `McpContextBuilder`
lists every enabled MCP server whatever its `discovery` setting.

A run's system prompt carries guidelines for exactly the tools its requests
declare, MCP tools aside (they have none); the built-in template lists no tool
lines, since the tool schemas declare the tools. The prompt is built before the run exists,
so `SubagentToolSetResolver::resolveForLaunch()` gives the set from the launch
scope (none for a top-level run, the child's allowed tools and extensions for a
child) with the rules `resolve()` applies later, and
`McpDiscoveryToolSetResolver::surface()` applies the code-mode switch. Tool
guidelines, and prompt lines for a custom template's `{available_tools_list}`,
come from that set's `toolNames`.

Code mode is effectively off when no PHP CLI can run scripts:
`CodeModePhpBinary::effectiveConfig()` is the DI factory for `CodeModeConfig`,
so `code_mode` is excluded from the registry like a disabled tool, a structured
warning is logged, and `LoadedResourcesSummaryBuilder` shows a startup notice.

A tool has a script function when its `ToolDefinitionDTO::runtimeDefinition`
(for extensions, `ToolRegistrationDTO::runtimeDefinition`) holds a declaration: a
docblock and a `function name(...)` line without body or return type. Built-in and
extension tools carry a hand-written one, not generated from their schemas or
checked against them; the author keeps it in step with the tool. MCP tools of
`direct` servers are the exception: `McpToolRegistrar` generates theirs from the
input schema at registration (`McpFunctionDeclarationGenerator`), with a hyphen or
other non-identifier character turned into `_`. Taking the whole arguments object
(`name(array $arguments = [])`) is the fallback for schemas it cannot map, and
the `function` operation unwraps that `arguments` key. A name collision (another
MCP tool, a bootstrap helper, an internal PHP function, an existing tool) is
logged as `tool.function_collision` and leaves the tool reachable only through
`mcp_tool()`. The bootstrap takes the PHP name from the declaration, not from the
tool name. `scriptOnly` tools (`replace`,
`replace_all`) have a definition but no provider schema at all.

- The `admit` reply carries the definitions of the invocation's allowlisted,
  non-direct tools. The bootstrap writes each one with a generated body into the
  workspace and `require`s it on its own, so a taken name only loses that
  function, and a declaration that fails to compile is replaced by a function
  that throws the compile error (both reported on stderr). A compile error
  that PHP raises as a fatal error rather than an exception still ends the script.
- The generated body refuses more arguments than declared, drops `null`
  arguments and sends a `function` operation. `CodeModeCallRequestHandler` runs
  it like `tool`, after checking that the tool has a definition.
- The `tool` operation, sent by the bootstrap's `mcp_tool()`, accepts MCP tools
  only (`McpToolHandler`). Others are refused with a hint to call the function
  when the tool has one. `McpDiscoveryToolSetResolver` also drops from the
  execution allowlist every built-in tool that is neither direct, a function nor
  MCP (`edit`); extension tools stay in it for their extensions' own calls.
- `CodeModeRuntimeContextBuilder` renders the declarations of the parent's or
  child's tool set as generated `code_mode_runtime` context. The `code_mode`
  guidelines describe the runtime and name no functions, so the system prompt
  does not change with the tool set.
- MCP declarations appear only after discovery writes the catalog, so the parent's
  block is refreshed. `McpInitializeSessionHandler` dispatches
  `RefreshCodeModeRuntimeContextDTO` after every final catalog write (never a
  partial one), and `CodeModeRuntimeContextRefreshHookSubscriber` dispatches it
  after each turn end through `DeferredAfterTurnCoordinationDTO`.
  `SessionMaintenanceHandler::refreshCodeModeRuntimeContext()` runs under the owner
  lock. It skips agent children (their block is built at launch) and runs that are
  not between turns. It rebuilds the block from the resolved `registered` tool set
  and commits `RefreshRunContext` without after-turn hooks only when the text
  differs, so each real change breaks the prompt cache once and an unchanged set
  writes nothing. The turn-end check costs one tool-set resolve and one rebuild of
  the block, with no write.

### Budgets

The script budget defaults to **1,800 seconds** with no tool-specific cap; memory
defaults to **256 MiB** (maximum **1,024**). Until background acceptance, the
parent's remaining tool budget can shorten the script budget. After acceptance
only an explicit `timeout_seconds` applies, measured from launch.

Nested calls run with `timeoutSeconds: null` and observe the current script
deadline through a live cancellation token (`CodeModeCancellationToken`).
Detaching releases the inherited limit even for a nested call already running; an
explicit script timeout still applies. A synchronously blocking handler can
overrun until it returns. Scripts yield at host-side I/O, not by turning arbitrary
PHP filesystem/process calls into async toolbox calls.

### Isolation and refused tools

Direct PHP bypasses hooks and approvals. Code mode inherits the launcher's
sandbox, if any; it creates none. Source/PHAR builds reuse their launching PHP
CLI; fused static builds need `php` on PATH. `CodeModeRuntimeMaterializer` copies
the locked dependency closure it needs (from `composer.lock` and `vendor/`) plus a
fixed set of host source files into the script workspace before starting PHP. The
script process does not load the application kernel or open the state database.

Nested calls are refused at two layers:

| Layer | Refused names |
|---|---|
| PHP bootstrap `mcp_tool()`, before any broker request | `CodeModeUnsupportedTools::DIRECT` (the tools the model calls directly) |
| Host `CodeModeCallRequestHandler` | The same list, then the reach rule above |

Standalone extension invocations refuse `subagent`, `agent_resume` and
`ask_human` (`CodeModeUnsupportedTools::contains()`).

The host also rejects names outside the invocation's active allowlist and any
nested result that is a deferred outcome or human-input suspension.
A nested Bash call may still set `backgrounded: true` under a model turn; the
job becomes a session-owned background record ([backgrounding](backgrounding.md)).

### Background and launch evidence

Direct `backgrounded: true` uses the existing deferred completion lifecycle.
`CodeModeProcessOwner` reserves a `code_mode` row in the Doctrine
background-process catalog under the sidecar lock before launch, then runs PHP in
a separate native process group with invocation-keyed PID and status sidecars.
Controller start and shutdown (`CodeModeProcessSessionLifecycleListener`) fence
each launch, stop a live group and clean its workspace, including when no PID was
published. A reservation abandoned before native startup is fenced and reported as
an unknown launch, never replayed. PHP asks for admission at startup. `bg_status`
controls Bash jobs, not PHP scripts.

### Standalone calls

A live session broker is required. Standalone calls (for example a scheduled
`code_mode` through `ExtensionToolInvoker`) have no step ID and no agent-turn
batch; they must be foreground. `CodeModeStandaloneRepliesService` registers a
waiter on the worker's slot-addressed reply receiver, and
`CodeModeTerminalReportHandler` sends the processed result there as
`CodeModeStandaloneReplyDTO`. The waiter resolves only when the process
incarnation matches. The sequential `extension_agent` worker runs a scoped Symfony
Worker for that reply receiver only; it does not reserve another extension job.
Processes without a reply receiver, such as the controller itself, cannot run
standalone code mode.

```mermaid
flowchart TD
    Report["CodeModeTerminalReportDTO"] --> Handler["CodeModeTerminalReportHandler"]
    Handler --> Kind{"Deferred correlation?"}
    Kind -->|"Yes: canonical call"| Result["ToolCallResult to run_control"]
    Kind -->|"No: standalone call"| Address{"Reply address recorded?"}
    Address -->|Yes| Reply["CodeModeStandaloneReplyDTO to worker reply queue"]
    Address -->|No| Retire["Fence launch, no reply"]
    Reply --> Waiter["Waiting invocation resolves if incarnation matches"]
```

Native Bash returns plain text for the model and its structured outcome for
scripts in one result; `bash()` receives the outcome through the
nested toolbox. A known nonzero exit stays a result the script can branch on;
supervision, log-writer, timeout and cancellation failures still surface as
exceptions. Before constructing the result, Bash bounds the inlined command
output in both the text and the outcome for the model cap or the broker reply
budget, whichever applies to the invocation. Retained references point to native
command logs, not serialized results.

`CodeModeNestedToolExecutor::returnsStructuredContent()` is the single rule that
chooses a typed result's script value: structured content when the value is
present, or when the tool declares an output schema and the call succeeded (a
declared `null` stays `null`); otherwise the tool's text. MCP calls always provide structured
content: the complete result envelope, with server-declared output schemas
validated before the script transport's associative-array normalization.

## Scheduling

The optional built-in `SchedulingExtension` registers the main-only `schedule`
tool (`create`, `list`, `cancel`; target `bash` or `code_mode`), the `/schedule`
picker, a session-start hook, the `scheduling` recurring source and the
`scheduling.execute` extension-job handler. It is not in the default
`extensions.enabled` list; no Composer package is needed.

```mermaid
flowchart TB
    Tool["schedule create / cancel"] --> Store["SessionScheduleRepository: filesystem cache + lock"]
    Start["onAfterSessionStart"] -->|"New controller ID, clear definitions"| Store
    Scheduler["Symfony Scheduler: scheduler_default consumer"] -->|"RefreshExtensionRecurringJobs every 1 s"| Registry["ExtensionRecurringJobRegistry::refresh()"]
    Store -->|"jobs(runId)"| Registry
    Registry -->|"Add, replace or remove RecurringMessage"| Scheduler
    Registry -->|"First eligible run: dispatch now"| Queue[("tool queue")]
    Scheduler -->|"Later runs: RedispatchMessage to tool"| Queue
    Queue --> Job["ExtensionAgentJobWorker: scheduling.execute"]
    Job -->|"Exists, same controller ID, not expired"| Invoke["ExtensionToolInvoker: noninteractive bash or code_mode"]
    Invoke --> Notice["notifyOwner: result to owning session"]
```

Definitions live in a filesystem cache under `.hatfield/cache`, written under a
Symfony lock and filtered by the current controller identity. They are not a
durable restoration contract: the session-start hook issues a new controller ID
and clears them.

The registry refreshes every second. A job enters the schedule only once it is
eligible; Symfony starts new triggers strictly after first observation, so the
registry dispatches the first execution itself with `TransportNamesStamp('tool')`.
Subsequent occurrences use `RecurringMessage::every()` semantics. Optional
lifetime (`for_seconds`) bounds future dispatch. Cancellation removes the
definition; the next refresh removes its trigger. It does not stop an invocation
already running. Job execution rechecks that its definition still exists, belongs
to the same controller and has not expired.

Scheduled tool invocation is noninteractive: the tool context disallows human
input, so approval-required calls are auto-denied and nothing can wait for a human
answer. A scheduled invocation cannot detach (`backgrounded: true` fails
validation). Notifications use the existing owner-message flow; no polling loop or
extra coordinator is required. Recurring occurrences explicitly redispatch to
`tool`, reusing the extension-job handler. Ordinary extension-agent dispatch
instead uses `extension_agent`.

### Other clocks are separate

- File-completion index refresh (`CompletionFileIndexRefreshCommand`, every 30
  seconds) and the session resource sampler are built-in tasks on the same
  `default` schedule, not user `schedule` definitions.
- Deferred child-batch deadlines use **durable `run_control` messages with
  `DelayStamp`**, not the in-memory recurring schedule.
- Code-mode and Bash timeouts belong to their invocation; recurring cancellation
  does not replace those execution deadlines.

Sources: [CodeModeHostBridge](../src/CodingAgent/Tool/CodeMode/CodeModeHostBridge.php),
[CodeModeCallRequestHandler](../src/CodingAgent/Tool/CodeMode/CodeModeCallRequestHandler.php),
[CodeModeTerminalReportHandler](../src/CodingAgent/Tool/CodeMode/CodeModeTerminalReportHandler.php),
[CodeModeProcessOwner](../src/CodingAgent/Tool/CodeMode/CodeModeProcessOwner.php),
[CodeModeTerminalObserver](../src/CodingAgent/Runtime/Controller/CodeModeTerminalObserver.php),
[standalone replies](../src/CodingAgent/Tool/CodeMode/CodeModeStandaloneRepliesService.php),
[PHP bootstrap](../src/CodingAgent/Tool/CodeMode/Resources/bootstrap.php.inc),
[argument limits](../src/CodingAgent/Tool/Arguments/CodeModeArgumentsDTO.php),
[SchedulingExtension](../src/CodingAgent/Extension/Builtin/Scheduling/SchedulingExtension.php),
[schedule repository](../src/CodingAgent/Extension/Builtin/Scheduling/SessionScheduleRepository.php),
[recurring registry](../src/CodingAgent/Extension/ExtensionRecurringJobRegistry.php),
[ExtensionToolInvoker](../src/CodingAgent/Extension/ExtensionToolInvoker.php).
