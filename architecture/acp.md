# ACP agent

[Architecture](README.md) · [Processes and queues](processes-and-queues.md) · [TUI](tui.md) · [ACP usage](../docs/acp.md)

`hatfield acp` is the second front-end on `AgentSessionClient`. The TUI renders
runtime events on a terminal; the ACP process translates them into Agent Client
Protocol (ACP) session updates for an editor or another client, on its standard
streams.

## Process topology

```mermaid
flowchart TB
    Client["ACP client: an editor"] <-->|"JSON-RPC on stdin/stdout"| ACP["ACP process: hatfield acp"]
    ACP -->|"session A: its own JsonlProcessAgentSessionClient"| CA["Session controller A: agent --controller"]
    ACP -->|"session B: its own JsonlProcessAgentSessionClient"| CB["Session controller B: agent --controller"]
    CA -->|Supervises| QA["Consumers of session A"]
    CB -->|Supervises| QB["Consumers of session B"]
```

- One process serves one connection. The SDK's `AgentConnection` reads the
  client's requests on the Revolt loop; `HatfieldAcpAgent` routes each method to
  the session the `AcpSessionRegistry` holds under its id.
- Each ACP session gets its own `JsonlProcessAgentSessionClient` and its own
  `ExtensionSessionEventPublisher`, which holds one selected session
  (`AcpSessionFactory`). Controller spawning, acknowledge and reject handling,
  fatal-error delivery and shutdown are those of the TUI's client. The ACP
  process never speaks controller JSONL and adds no coordinator.
- `session/new` stores a draft and starts no process. The first prompt promotes
  the draft and calls `start()`; `session/load` calls `attach()`. Both block in
  their handler's fiber while the controller boots, as they do for the TUI.

## One loop

The session client blocks while it boots a controller and otherwise yields
nothing on its own: `events()` is a non-blocking read. Every prompted or loaded
session therefore owns a 20 ms `EventLoop::repeat` that reads `events()` and
maps what arrived (`AcpSession::drain()`); it is cancelled when the session
fails or shuts down.

Session state changes only from loop fibers: the repeater, the prompt and load
handlers, and the question fibers. They never run at the same time. A
controller boots inside the blocking calls of the handlers. The client restarts
a controller that crashed inside `events()`, so that restart happens in the
read of the repeater and stalls the loop for the time it takes; the session
then acknowledges the history view the runtime offers again (`bootstrap.*`),
as it does while loading, and the turn continues from where the run was
resumed.

The runtime of a session that failed stops right after the error of its turn
was answered, deferred out of the read that found the failure: that stop
blocks the loop for as long as the controller takes to exit.

## A turn

`session/prompt` sends the first prompt of a session through `start()` and a
later one as a follow-up message, the next message of an idle run as the TUI
sends it. The call awaits a future that the terminal runtime event completes:

| Runtime event | ACP result |
|---|---|
| `run.completed` | `stopReason: end_turn` |
| `run.cancelled` | `stopReason: cancelled` |
| `run.failed` | A JSON-RPC error carrying the original message; the runtime of the session stops and the session refuses further prompts until `session/load` replaces it |

`turn.completed` and `turn.failed` have no producer in the runtime, and
`turn.cancelled` only reports the aborted LLM step before `run.cancelled`, so
none of them ends a turn.

`session/cancel` is the cancel of the session client, for a running turn only.

## Runtime events to session updates

`AcpEventUpdateMapper` maps one event at a time; `AcpToolCallTracker` announces
each tool call of the turn once and accumulates its arguments and output.

| Runtime event | Session update |
|---|---|
| `assistant.text_started`, `assistant.text_delta` | `agent_message_chunk` |
| `assistant.thinking_delta` | `agent_thought_chunk` |
| `assistant.message_failed` | `notice` (error) with the original text |
| `tool_call.started` | `tool_call`, titled with the tool name or the command or path it acts on |
| `tool_call.arguments_completed` | `tool_call_update`: the raw input and the final title |
| `tool_execution.started` | `tool_call_update`: `in_progress` |
| `tool_execution.output_delta` | `tool_call_update`: the output accumulated so far |
| `tool_execution.completed`, `failed`, `cancelled`, `tool_call.acknowledged` | `tool_call_update`: the result and the final status |
| `human_input.answered` | `tool_call_update`: the answer completes the call that asked |
| `llm.request_retrying` | `notice` (warning) with the provider's reason |
| `protocol.error` | A `notice`, or the failure of the turn when the error is fatal |
| `status.updated` carrying a rejected follow-up | The failure of the prompt turn with the rejection reason |
| Compaction, model notifications, child runs, background work, other status traffic | Nothing |

## Questions and approvals

A `human_input.requested` event is answered through the client from its own
fiber, so the other events of the run keep flowing (`AcpQuestionMapper`):

| The event carries | The client is asked | The answer sent to the runtime |
|---|---|---|
| `continuation_kind: tool_call`, a tool approval | `session/request_permission`, one option per approval wording | The chosen option, or `Cancelled by user` |
| Any other question, from `ask_human` | `elicitation/create` with mode `form` and one required `answer` property | The accepted value, or `Cancelled by user` |

The runtime must not wait for an answer that is never asked for: a question no
ACP request can carry, an approval without options or an answer schema of
another type than boolean and string, is answered `Cancelled by user` without
asking the client.

`initialize` reads whether the client advertises form elicitation. When it does
not, `ask_human` is added to `ToolFilterRuntimeConfig` before the first session
client spawns, so the controllers of the connection and their child runs hide
the tool through the tool filter's argv and environment.

## History

`session/load` attaches a resumable session and replays its conversation once
`session.ready` reports it attached: `transcriptAtPosition(id, null)` reads the
current history through `TranscriptProjector`, and `AcpHistoryReplayer` maps
user and assistant messages, thinking and tool calls to updates. Questions,
approvals and notices belong to the moment and are not replayed; a tool call
that ended by asking the user is replayed without a result.

## Shutdown

`run()` ends when the client disconnects, after the SDK answered the handlers
still running. `AcpAgentProcess` then shuts every session down: one that was
never prompted has its draft deleted, the others stop their controller through
the session client, which waits for its exit. Sessions, controllers and
consumers are children of the ACP process, so nothing outlives it.

Sources: [AcpAgentProcess](../src/CodingAgent/Acp/AcpAgentProcess.php),
[HatfieldAcpAgent](../src/CodingAgent/Acp/HatfieldAcpAgent.php),
[AcpSession](../src/CodingAgent/Acp/AcpSession.php),
[AcpEventUpdateMapper](../src/CodingAgent/Acp/AcpEventUpdateMapper.php),
[AcpQuestionMapper](../src/CodingAgent/Acp/AcpQuestionMapper.php).
