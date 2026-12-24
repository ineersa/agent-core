# Tools and MCP

[Architecture](README.md) · [Usage](../docs/tools.md) · [Scheduling](scheduling.md)

## Catalog and boundaries

Built-ins provide `ToolDefinitionDTO` through `HatfieldToolProviderInterface`.
Enabled extensions register public `ToolRegistrationDTO`s; connected MCP servers
contribute runtime schemas through the session MCP catalog. `ToolRegistry` and
`CodingAgentToolSetResolver` form the active per-turn toolset after allowlists,
exclusions and child policy. Registration owns execution mode; the default is
sequential, and file mutation tools (`write`, `edit`) declare it explicitly.

Typed built-ins expose flat argument DTO fields through Symfony AI argument
resolution and Symfony Validator. Dynamic MCP/extension tools use runtime schemas
and raw argument maps rather than the built-in DTO path. Schemas describe inputs;
they are not authorization rules.

## Tool surface

`ToolSurfaceToolSetResolver` (the outermost tool set resolver) narrows a `cli` run that has bash to
`ToolSurfaceToolSetResolver::CLI_DIRECT_TOOLS` and keeps `allowListNames`
unchanged, so the hatfield CLI (see [processes and queues](processes-and-queues.md))
reaches every other tool. Each request resolves its tool set with the run id, so a
run's MCP tools follow its catalog, server availability and, for a child, its grant;
children resolve through the same chain.

A run's system prompt carries guidelines for exactly the tools its requests
declare, MCP tools aside (they have none); the built-in template lists no tool
lines, since the tool schemas declare the tools. The prompt is built before the run exists,
and before discovery registers any MCP tool,
so `SubagentToolSetResolver::resolveForLaunch()` gives the set from the launch
scope (none for a top-level run, the child's allowed tools and extensions for a
child) with the rules `resolve()` applies later, and
`ToolSurfaceToolSetResolver::narrow()` applies the surface. Tool
guidelines, and prompt lines for a custom template's `{available_tools_list}`,
come from that set's `toolNames`.

### Interpreting CLI results in session history

A Bash `tool_execution_end` records the outer call, not a separate result for
each CLI request inside it. A pipeline can succeed despite a parser error, or
fail after a tool has already made a change. For example, `update_task` omits
the issue body from its receipt. A filter expecting that body can fail even
when the edit succeeded. When available, `cli_tool_call.completed` logs the
CLI handler's exit code, not the outcome of downstream filters.

For an offline check, count each execution end once in its own run. Group child
runs under the parent when counting affected sessions. Treat large or repeated
results as leads, not proof of waste. A stronger signal is the same correction
across independent sessions, such as switching from a JSON parser to a text
reader for `hatfield_docs` after moving from `list` (JSON) to `read` (Markdown).

## Execution

Tool-call hooks run inside the worker, in `RegistryBackedToolbox`, not in
`run_control` before routing.

```mermaid
flowchart TD
    Model["Assistant tool calls"] --> Batch["run_control: commit assistant message and tool batch"]
    Batch -->|"Dispatch eligible calls with ordering barriers"| Route{"Routing middleware"}
    Route -->|"subagent, agent_resume"| AgentQ[("agent")]
    Route -->|"MCP-backed"| McpQ[("mcp")]
    Route -->|"Other tools"| ToolQ[("tool")]
    AgentQ --> Worker["ExecuteToolCallWorker + ToolExecutor"]
    ToolQ --> Worker
    McpQ --> Worker
    Worker --> Reuse{"Stored result for this run and call?"}
    Reuse -->|Yes| Result["ToolCallResult to run_control"]
    Reuse -->|No| Allow{"In active allowlist?"}
    Allow -->|No| Result
    Allow -->|Yes| Toolbox["RegistryBackedToolbox: rewrite hooks, tool-call hooks, resolve, validate, invoke"]
    Toolbox -->|"Hook blocks or replaces"| Result
    Toolbox -->|"Hook requires approval"| Suspend["Human-input suspension"]
    Toolbox -->|"Deferred outcome"| Deferred["Register deferred correlation, emit DeferredToolCompletionRegisteredEvent"]
    Toolbox -->|"Terminal result"| Process["Result processors, including output cap"]
    Process --> Result
    Suspend --> Wait["run_control: WaitingHuman + human_input.requested"]
    Wait -->|"Answer requeues the exact ExecuteToolCall"| Route
    Deferred -.->|"Later CompleteDeferredToolCall"| Collect
    Result --> Collect["run_control: validate identity, collect in invocation order"]
    Collect --> Continue["Commit tool messages, AdvanceRun"]
```

Neither parallel tool batches nor the shared tool worker have a numeric admission
cap. Registered Sequential and Interrupt calls remain exclusive ordering barriers.
`McpExecuteToolCallRoutingMiddleware` stamps
calls whose name is in the session MCP catalog for `mcp`, consumed by a single
`mcp` consumer. See [processes](processes-and-queues.md).

Stored-result reuse is not concurrent exclusion or exactly-once execution. A
redelivery can repeat an external effect before a result has been recorded.
Handlers with critical effects need their own same-intent idempotency contract.
Deferred outcomes register correlation and settle later through
`CompleteDeferredToolCall` instead of returning a final result immediately; result
processors and the post-execution cancellation rewrite skip them.

There is no global executor timeout that rewrites a successful late result.
Bash and deferred child supervision own their deadlines. Registration
can declare a tool budget; supported handlers check cancellation cooperatively.
Oversized output becomes bounded text plus an inspection-file notice. Artifacts
are transient; replay does not require their continued existence.

## Questions versus approvals

- `ask_human` creates a model question. Its answer settles the waiting call;
  cancellation returns `Cancelled by user`, never implied approval.
- Approval hooks suspend an exact existing call. When the human answers,
  `ApplyCommandHandler` requeues that `ExecuteToolCall` with a typed answer; the
  originating hook's answer handler chooses allow, block or replacement, then the
  remaining hooks run. Allow runs the stored call without an extra model turn.
- Noninteractive contexts (scheduled and other standalone invocations,
  noninteractive child runs) auto-deny approval instead of suspending.
- Parent/child questions retain the owning run and request identity. Attaching a
  session cancels obsolete waits; a late answer cannot reopen them.

Public contracts: [question usage](../docs/human-input.md),
[approval policy](../docs/approvals.md),
[extension tool API](../.hatfield/extensions/extension-api/docs/extension-api-tools.md).

## MCP lifecycle

All MCP connections live in the single `mcp` consumer process; discovery and calls
are serialized there. Other processes see MCP tools only through the session
catalog file.

```mermaid
sequenceDiagram
    participant Runtime as Session runtime
    participant MCP as mcp consumer
    participant Manager as McpConnectionManager
    participant Server as STDIO / HTTP server
    participant Catalog as Session MCP catalog
    Runtime->>Catalog: Empty snapshot with startup deadline
    Runtime->>MCP: McpInitializeSessionCommand on start_run or attach
    MCP->>Manager: discover(runId)
    Manager->>Server: Connect, negotiate, list tools
    Server-->>Manager: Tool schemas
    Manager-->>Catalog: Partial catalog per server, then final snapshot
    Note over Runtime,Catalog: Toolset resolution registers filtered, namespaced tools from the catalog
    Runtime->>MCP: MCP-backed ExecuteToolCall
    MCP->>Manager: callTool with run cancellation token and deadline
    Manager->>Server: Tool request
    Server-->>Manager: Result or protocol error
    MCP-->>Runtime: ToolCallResult to run_control
    opt /mcp reconnect [server] while no run is active
        Runtime->>MCP: McpRefreshCatalogCommand
        MCP->>Manager: Rediscover named server or reconnect all
        Manager-->>Catalog: Replace one entry in place or publish a full snapshot
    end
    Runtime->>MCP: Stop consumer
    MCP->>Manager: WorkerStoppedEvent: McpWorkerShutdownSubscriber disconnectAll
```

`McpSessionStartup` publishes the deadline before dispatching the run. Each partial
snapshot preserves it; the final snapshot, including an empty one on failure,
clears it. Generation alone cannot distinguish those writes. `McpStartupPlatform`
yields in the LLM worker before tool resolution until discovery finishes, the
turn is cancelled or the deadline expires. The controller and the ACP loop stay
responsive. A reconnect does not start a new wait. The queue survives a controller
restart, so the MCP worker ignores an initialize sent for an earlier broker endpoint.

The `/mcp` overlay reads through `McpStatusSnapshotProvider` on opening and at
most every 2.5 seconds while open, matching the compact header cadence. It compares
visible contents as well as catalog generation because partial writes can share a
generation. Read failures are logged and shown in the manager.

Reconnect requests go to the session's MCP consumer; the picker never owns
connections. Before touching clients or the catalog, the consumer reads the fresh
operational projection and refuses active or missing runs. This is an admission
check, not a lock held through discovery: a run can still start after the check.
A targeted reconnect preserves other entries and clients and keeps the target's
position so unchanged tools do not reorder model declarations. Without a catalog,
discovery builds a full snapshot. Targeted failures report the original diagnostic
and are not retried; all-server failures invalidate stale catalog entries and report
the diagnostic.

User/project `mcp.json` merge by server name, with whole-entry project replacement.
Server availability and agent selectors constrain the child toolset; see
[MCP configuration](../docs/mcp.md).

Servers a client gives a session over ACP arrive in `McpInitializeSessionCommand`.
`McpInitializeSessionHandler` validates them as configured ones and adds them to the
run's servers, and `McpConnectionManager::discover()` connects them after the
configured ones through the same loop, so they get the same partial catalogs,
failure reporting and shutdown ([ACP agent](acp.md#mcp-servers-of-the-client)).
They are kept nowhere beyond the command that hands them to this process, which the
queue deletes once it has taken it; none of them is read from `mcp.json`, and
`McpConnectionManager` keeps their definitions per run for `reconnectServer()`.
`/mcp` reconnect, a terminal command no ACP session receives, rediscovers the
configured servers alone.

Calls use the run cancellation token and the shorter of server `timeoutMs` and
remaining tool budget. Interrupted connected clients can be reused; disconnected
clients and clients that fail otherwise are evicted for reconnect. Cancellation
itself is implemented in the vendored MCP SDK: STDIO and HTTP protocols through
`2025-11-25` send a best-effort `notifications/cancelled`; `2026-07-28` HTTP
relies on closing the response stream, which happens after every request. Blocking
HTTP requests/body reads or that notification delay checks: this is not a hard
wall-clock limit or a guarantee the server stopped/rolled back work.

The SDK adapter keeps the server's JSON object/list shape for output-schema
validation. `McpResultMapper` then produces a native `ToolResult`: the model
gets text and processed image references; its structured content is the normalized MCP
result envelope without `_meta`, with binary fields replaced by original-file
references. Without text, the model gets the server’s structured value as JSON
when present. MCP `isError` is a result flag, not a
transport exception. Binary sources are owned by the existing session payload
store, including attachments from nested calls. The ordinary output cap still
applies to both the native presentation and the retained structured value.

Worker shutdown attempts graceful disconnect; it does not run after SIGKILL or an
OOM kill. Unmanaged STDIO grandchildren can escape cleanup; MCP is a
process/network trust boundary, not a sandbox.

Sources: [ToolExecutor](../src/AgentCore/Application/Handler/ToolExecutor.php),
[tool worker](../src/AgentCore/Application/Handler/ExecuteToolCallWorker.php),
[RegistryBackedToolbox](../src/CodingAgent/Tool/RegistryBackedToolbox.php),
[tool hooks](../src/CodingAgent/Extension/ExtensionToolHookEventSubscriber.php),
[ToolRegistry](../src/CodingAgent/Tool/ToolRegistry.php),
[MCP routing](../src/CodingAgent/Mcp/Messenger/McpExecuteToolCallRoutingMiddleware.php),
[MCP lifecycle handler](../src/CodingAgent/Mcp/Handler/McpInitializeSessionHandler.php),
[MCP manager](../src/CodingAgent/Mcp/Client/McpConnectionManager.php),
[MCP shutdown](../src/CodingAgent/Mcp/Messenger/McpWorkerShutdownSubscriber.php),
[MCP tool registrar](../src/CodingAgent/Mcp/Tool/McpToolRegistrar.php),
[tool surface resolver](../src/CodingAgent/Tool/ToolSurfaceToolSetResolver.php),
[MCP context builder](../src/CodingAgent/Mcp/Context/McpContextBuilder.php),
[MCP config loader](../src/CodingAgent/Mcp/Config/McpConfigLoader.php),
[Messenger routes](../config/packages/messenger.yaml).

The tool surface projects provider-visible names only after main/child permission
resolution. `ToolSurfaceToolSetResolver` only selects declarations; `ActiveToolSet`
carries no prompt text. `McpDiscoveryService` exposes typed search, tool-description
and server-description methods over one permission-scoped catalog view;
`CliToolCallHandler` normalizes their data-only DTOs for `hatfield mcp`.

`McpContextBuilder` reads configuration, not a live catalog. On the `cli` surface,
with bash in the run's tool set, it renders the system prompt's `<mcp_servers>`
section: eligible server aliases with their configured descriptions, or the bare
alias when no description is configured; otherwise it renders nothing, as every MCP
tool is declared. `hatfield mcp servers` lists the same scope with each server's
catalog state, a server without a catalog entry as `connecting`. The
parent uses global server availability and the existing runtime tool filters: an
explicit allowlist must contain an active MCP-owned tool for the server. Without
an allowlist, a denylist touching a server namespace conservatively suppresses its
introduction: config alone cannot prove that another permitted tool remains. No
catalog is loaded or connection initiated to make this decision.
Children use their final MCP scope and their own bash grant. Shared runtime
name mapping avoids inventing a second namespace format. Ambiguous scoped names
cannot establish a server grant and are omitted rather than guessed.

The channel is ordinary generated user-context in the prologue alongside skills
and agents. Session attach/resume and `/reload` rebuild it through the existing
`ContextRefreshed` / `GeneratedContext::replace()` path. Compaction retains it as
part of the existing prologue. No asynchronous context message, mailbox mode,
per-turn contribution, withdrawal, special compaction extraction or child replay
is involved. MCP connection readiness is independent of the configured listing;
reconnect updates the live catalog, while `/reload` refreshes generated guidance.
Invalid MCP configuration is logged as optional-context degradation, not a launch
failure. Protocol server descriptions are not propagated into context or catalogs.

Changing generated context on resume/reload has the ordinary prefix-cache cost;
there is no separate cache guarantee. `hatfield mcp` discovery still uses the
run's final allowlist and registered catalog snapshot. Context never grants
permissions, activates declarations or changes the nested execution path.

The registrar owns the catalog snapshot for each toolset resolution. It reads
the invoking run's catalog once and, only when absent, reads its parent's catalog.
Parent availability filters against the registered snapshot using current server
configuration. Child scope intersects the resulting toolset with the stored
launch policy; it does not resolve selectors again. Declaration projection and
CLI discovery use the same registered snapshot and final allowlist. Failed
registration clears MCP-owned entries before the resolver delegates.

## HTTP MCP OAuth

HTTP transports without a configured Authorization header use the SDK OAuth
client. The CLI runs SDK metadata discovery, registration and loopback login;
the consumer uses a noninteractive authorization handler and delegates silent
refresh to the SDK. Without a per-server credential file, 401 and 403
`insufficient_scope` challenges raise `needs_auth` before discovery or
registration. A plain 403 remains a failure. A file left by an abandoned CLI
login can contain just registration data; it admits SDK discovery, but the
consumer still refuses any interactive authorization. Discovery and refresh
HTTP requests are bounded by the server timeouts.

The SDK store writes owner-only credential files below `~/.hatfield/mcp-auth/`
keyed by a hash of the server name and URL. The catalog contains status and
sanitized diagnostics, not credentials or the browser authorization URL.

The MCP picker owns one credential-operation subprocess slot per TUI session and
keeps ownership until the child exits. Forced parent death cannot guarantee
cleanup: the SDK callback timeout starts only when the child begins waiting for
the browser, and a child waiting on the credential lock has no owner deadline.
